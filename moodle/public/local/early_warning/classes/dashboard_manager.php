<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Data access and view-model manager for the Lecturer Early Warning Dashboard.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Queries persisted course-level risk insights and snapshots for the lecturer dashboard.
 *
 * All queries strictly read from Moodle's database and never contact FastAPI directly.
 */
class dashboard_manager {
    /** @var int Default number of students displayed per page. */
    public const PER_PAGE = 10;

    /** @var string Filter value for all evaluated students. */
    public const FILTER_ALL = 'all';

    /** @var string Filter value for high-risk (at_risk) students. */
    public const FILTER_HIGH = 'high';

    /** @var string Filter value for medium-risk (borderline) students. */
    public const FILTER_MED = 'med';

    /** @var string Filter value for low-risk (safe) students. */
    public const FILTER_LOW = 'low';

    /** @var string Capability used to identify enrolled students (matches feature_extractor). */
    private const STUDENT_CAPABILITY = 'mod/assign:submit';

    /**
     * Normalize a requested severity filter key.
     *
     * @param string $filter Raw filter string.
     * @return string One of FILTER_ALL, FILTER_HIGH, FILTER_MED, FILTER_LOW.
     */
    public static function normalize_filter(string $filter): string {
        $normalized = strtolower(trim($filter));
        $allowed = [self::FILTER_ALL, self::FILTER_HIGH, self::FILTER_MED, self::FILTER_LOW];
        return in_array($normalized, $allowed, true) ? $normalized : self::FILTER_ALL;
    }

    /**
     * Map a UI severity filter key to the stored DB risk_level value.
     *
     * @param string $filter Normalized or raw filter string.
     * @return string|null DB risk_level string, or null for all levels.
     */
    public static function map_filter_to_risk_level(string $filter): ?string {
        return match (self::normalize_filter($filter)) {
            self::FILTER_HIGH => risk_manager::RISK_AT_RISK,
            self::FILTER_MED => risk_manager::RISK_BORDERLINE,
            self::FILTER_LOW => risk_manager::RISK_SAFE,
            default => null,
        };
    }

    /**
     * Map a stored DB risk_level value to UI display metadata.
     *
     * @param string $risklevel Raw risk_level from local_early_warning_insights.
     * @return array{key:string,label:string,badge_label:string,pill_class:string,avatar_class:string}
     */
    public static function map_risk_level(string $risklevel): array {
        return match ($risklevel) {
            risk_manager::RISK_AT_RISK => [
                'key' => self::FILTER_HIGH,
                'label' => get_string('risk_high', 'local_early_warning'),
                'badge_label' => get_string('risk_high_badge', 'local_early_warning'),
                'pill_class' => 'is-high',
                'avatar_class' => 'is-high',
            ],
            risk_manager::RISK_BORDERLINE => [
                'key' => self::FILTER_MED,
                'label' => get_string('risk_med', 'local_early_warning'),
                'badge_label' => get_string('risk_med_badge', 'local_early_warning'),
                'pill_class' => 'is-med',
                'avatar_class' => 'is-med',
            ],
            risk_manager::RISK_SAFE => [
                'key' => self::FILTER_LOW,
                'label' => get_string('risk_low', 'local_early_warning'),
                'badge_label' => get_string('risk_low_badge', 'local_early_warning'),
                'pill_class' => 'is-low',
                'avatar_class' => 'is-low',
            ],
            default => [
                'key' => 'unknown',
                'label' => get_string('risk_unknown', 'local_early_warning'),
                'badge_label' => get_string('risk_unknown_badge', 'local_early_warning'),
                'pill_class' => 'is-neutral',
                'avatar_class' => 'is-neutral',
            ],
        };
    }

    /**
     * Build the full Lecturer Early Warning Dashboard dataset for a course.
     *
     * @param \stdClass $course Course record.
     * @param \context_course $context Course context (caller must enforce capability).
     * @param string $filter Severity filter ('all', 'high', 'med', 'low').
     * @param string $search Optional search text matching name, idnumber, or username.
     * @param int $page 1-based page number.
     * @param int $perpage Number of rows per page (defaults to self::PER_PAGE).
     * @return \stdClass Structured dashboard data ready for template rendering.
     */
    public static function get_course_dashboard_data(
        \stdClass $course,
        \context_course $context,
        string $filter = self::FILTER_ALL,
        string $search = '',
        int $page = 1,
        int $perpage = self::PER_PAGE
    ): \stdClass {
        $courseid = (int)$course->id;
        $normalizedfilter = self::normalize_filter($filter);
        $cleansearch = trim($search);
        $perpage = max(1, $perpage);
        $requestedpage = max(1, $page);

        $config = risk_manager::get_course_config($courseid);
        $totalenrolled = self::count_active_enrolled_students($context);

        // Fetch all latest insight+snapshot pairs for active enrolled students to compute exact
        // course-wide counts, timeline, and inactivity statistics.
        $alllatest = self::fetch_latest_insights($courseid, $context);
        $counts = [
            self::FILTER_ALL => count($alllatest),
            self::FILTER_HIGH => 0,
            self::FILTER_MED => 0,
            self::FILTER_LOW => 0,
        ];

        $inactivityvalues = [];
        $timelineweek = 0;
        $timelinetotalweeks = max(1, (int)($config->total_weeks ?? 15));
        $latesttimelineeval = 0;
        $lastevaluatedat = 0;

        foreach ($alllatest as $row) {
            if ($row->risk_level === risk_manager::RISK_AT_RISK) {
                $counts[self::FILTER_HIGH]++;
            } else if ($row->risk_level === risk_manager::RISK_BORDERLINE) {
                $counts[self::FILTER_MED]++;
            } else if ($row->risk_level === risk_manager::RISK_SAFE) {
                $counts[self::FILTER_LOW]++;
            }

            $evalat = (int)$row->evaluated_at;
            if ($evalat > $lastevaluatedat) {
                $lastevaluatedat = $evalat;
            }

            if ($row->snapshot_id !== null && $row->max_consecutive_days_without_access !== null) {
                $inactivityvalues[] = (int)$row->max_consecutive_days_without_access;
            }

            if ($row->snapshot_id !== null && $row->current_week !== null) {
                $snapweek = (int)$row->current_week;
                if ($evalat > $latesttimelineeval || ($evalat === $latesttimelineeval && $snapweek > $timelineweek)) {
                    $latesttimelineeval = $evalat;
                    $timelineweek = $snapweek;
                    if (!empty($row->total_weeks)) {
                        $timelinetotalweeks = max(1, (int)$row->total_weeks);
                    }
                }
            }
        }

        $hasevaluations = $counts[self::FILTER_ALL] > 0;
        $highpct = $totalenrolled > 0
            ? round(($counts[self::FILTER_HIGH] / $totalenrolled) * 100, 1)
            : 0.0;
        $inactivitystats = self::compute_inactivity_stats($inactivityvalues);
        $timelinepct = $hasevaluations && $timelineweek > 0
            ? (int)min(100, max(0, round(($timelineweek / $timelinetotalweeks) * 100)))
            : 0;

        // Fetch filtered count and paginated slice using parameterized SQL.
        $filteredtotal = self::count_filtered_latest_insights(
            $courseid,
            $context,
            $normalizedfilter,
            $cleansearch
        );
        $totalpages = max(1, (int)ceil($filteredtotal / $perpage));
        $currentpage = min($requestedpage, $totalpages);
        $offset = ($currentpage - 1) * $perpage;

        $pagerecords = [];
        if ($filteredtotal > 0) {
            $pagerecords = self::fetch_latest_insights(
                $courseid,
                $context,
                $normalizedfilter,
                $cleansearch,
                $offset,
                $perpage
            );
        }

        $students = [];
        foreach ($pagerecords as $record) {
            $students[] = self::format_student_row($record);
        }

        $showingfrom = $filteredtotal > 0 ? $offset + 1 : 0;
        $showingto = $filteredtotal > 0 ? min($offset + count($students), $filteredtotal) : 0;

        return (object)[
            'course_id' => $courseid,
            'course_fullname' => (string)$course->fullname,
            'course_shortname' => (string)$course->shortname,
            'has_evaluations' => $hasevaluations,
            'filter' => $normalizedfilter,
            'search' => $cleansearch,
            'last_evaluated_at' => $lastevaluatedat,
            'timeline' => (object)[
                'current_week' => $timelineweek,
                'total_weeks' => $timelinetotalweeks,
                'progress_pct' => $timelinepct,
            ],
            'counts' => (object)$counts,
            'kpis' => (object)[
                'total_enrolled' => $totalenrolled,
                'total_evaluated' => $counts[self::FILTER_ALL],
                'high_risk_count' => $counts[self::FILTER_HIGH],
                'high_risk_pct' => $highpct,
                'med_risk_count' => $counts[self::FILTER_MED],
                'low_risk_count' => $counts[self::FILTER_LOW],
                'has_inactivity_data' => $inactivitystats['has_data'],
                'avg_max_inactivity' => $inactivitystats['avg'],
                'median_max_inactivity' => $inactivitystats['median'],
            ],
            'students' => $students,
            'has_students' => !empty($students),
            'pagination' => self::build_pagination($currentpage, $totalpages, $perpage, $filteredtotal, $showingfrom, $showingto),
        ];
    }

    /**
     * Count active, non-deleted enrolled students in the course.
     *
     * @param \context_course $context Course context.
     * @return int
     */
    public static function count_active_enrolled_students(\context_course $context): int {
        global $DB;

        [$enrolledsql, $params] = get_enrolled_sql($context, self::STUDENT_CAPABILITY, 0, true);
        $sql = "SELECT COUNT(u.id)
                  FROM {user} u
                  JOIN ({$enrolledsql}) je ON je.id = u.id
                 WHERE u.deleted = 0
                   AND u.suspended = 0";

        return (int)$DB->count_records_sql($sql, $params);
    }

    /**
     * Build the base SQL FROM/JOIN/WHERE clause selecting the single latest insight per student
     * joined to its exact matching snapshot record (never cross-matching weeks).
     *
     * @param int $courseid Course ID.
     * @param \context_course $context Course context.
     * @param string $filter Normalized severity filter key.
     * @param string $search Trimmed search query.
     * @return array{0:string,1:array} Tuple of SQL fragment and bound parameters.
     */
    private static function build_latest_insights_sql(
        int $courseid,
        \context_course $context,
        string $filter = self::FILTER_ALL,
        string $search = ''
    ): array {
        global $DB;

        [$enrolledsql, $params] = get_enrolled_sql($context, self::STUDENT_CAPABILITY, 0, true);
        $params['ew_courseid'] = $courseid;

        $whereclauses = [
            'i.course_id = :ew_courseid',
            'COALESCE(s.current_week, 0) = (
                SELECT MAX(COALESCE(s1.current_week, 0))
                  FROM {local_early_warning_insights} i1
             LEFT JOIN {local_early_warning_snapshots} s1 ON s1.id = i1.snapshot_id
                 WHERE i1.course_id = i.course_id
                   AND i1.user_id = i.user_id
            )',
            'i.evaluated_at = (
                SELECT MAX(i2.evaluated_at)
                  FROM {local_early_warning_insights} i2
             LEFT JOIN {local_early_warning_snapshots} s2 ON s2.id = i2.snapshot_id
                 WHERE i2.course_id = i.course_id
                   AND i2.user_id = i.user_id
                   AND COALESCE(s2.current_week, 0) = COALESCE(s.current_week, 0)
            )',
            'i.id = (
                SELECT MAX(i3.id)
                  FROM {local_early_warning_insights} i3
             LEFT JOIN {local_early_warning_snapshots} s3 ON s3.id = i3.snapshot_id
                 WHERE i3.course_id = i.course_id
                   AND i3.user_id = i.user_id
                   AND COALESCE(s3.current_week, 0) = COALESCE(s.current_week, 0)
                   AND i3.evaluated_at = i.evaluated_at
            )',
        ];

        $risklevel = self::map_filter_to_risk_level($filter);
        if ($risklevel !== null) {
            $whereclauses[] = 'i.risk_level = :ew_risklevel';
            $params['ew_risklevel'] = $risklevel;
        }

        if ($search !== '') {
            $escaped = '%' . $DB->sql_like_escape($search) . '%';
            $fullnameexpr = $DB->sql_concat('u.firstname', "' '", 'u.lastname');
            $searchclauses = [
                $DB->sql_like('u.firstname', ':ew_s_first', false),
                $DB->sql_like('u.lastname', ':ew_s_last', false),
                $DB->sql_like($fullnameexpr, ':ew_s_full', false),
                $DB->sql_like('u.idnumber', ':ew_s_idnum', false),
                $DB->sql_like('u.username', ':ew_s_user', false),
            ];
            $whereclauses[] = '(' . implode(' OR ', $searchclauses) . ')';
            $params['ew_s_first'] = $escaped;
            $params['ew_s_last'] = $escaped;
            $params['ew_s_full'] = $escaped;
            $params['ew_s_idnum'] = $escaped;
            $params['ew_s_user'] = $escaped;
        }

        $sqlfromwhere = " FROM {local_early_warning_insights} i
                          JOIN {user} u
                            ON u.id = i.user_id
                           AND u.deleted = 0
                           AND u.suspended = 0
                          JOIN ({$enrolledsql}) je
                            ON je.id = i.user_id
                     LEFT JOIN {local_early_warning_snapshots} s
                            ON s.id = i.snapshot_id
                           AND s.user_id = i.user_id
                           AND s.course_id = i.course_id
                         WHERE " . implode(' AND ', $whereclauses);

        return [$sqlfromwhere, $params];
    }

    /**
     * Count latest insights matching the active filter and search query.
     *
     * @param int $courseid Course ID.
     * @param \context_course $context Course context.
     * @param string $filter Severity filter key.
     * @param string $search Search query string.
     * @return int
     */
    private static function count_filtered_latest_insights(
        int $courseid,
        \context_course $context,
        string $filter,
        string $search
    ): int {
        global $DB;

        [$sqlfromwhere, $params] = self::build_latest_insights_sql($courseid, $context, $filter, $search);
        return (int)$DB->count_records_sql("SELECT COUNT(i.id){$sqlfromwhere}", $params);
    }

    /**
     * Fetch latest insight records paired with their exact snapshot and user metadata.
     *
     * Always ordered by risk_score DESC with deterministic tie-breaking.
     *
     * @param int $courseid Course ID.
     * @param \context_course $context Course context.
     * @param string $filter Severity filter key.
     * @param string $search Search query string.
     * @param int $limitfrom SQL offset.
     * @param int $limitnum SQL limit (0 means all rows).
     * @return \stdClass[]
     */
    private static function fetch_latest_insights(
        int $courseid,
        \context_course $context,
        string $filter = self::FILTER_ALL,
        string $search = '',
        int $limitfrom = 0,
        int $limitnum = 0
    ): array {
        global $DB;

        [$sqlfromwhere, $params] = self::build_latest_insights_sql($courseid, $context, $filter, $search);
        $sql = "SELECT i.id AS insight_id,
                       i.snapshot_id,
                       i.user_id,
                       i.course_id,
                       i.risk_level,
                       i.risk_score,
                       i.top_explanations,
                       i.shap_values,
                       i.evaluated_at,
                       s.current_week,
                       s.total_weeks,
                       s.max_consecutive_days_without_access,
                       s.days_with_logs_avg,
                       s.first_log_days_diff,
                       s.missed_assigns,
                       s.delay_avg,
                       s.quiz_avg_score,
                       s.snapshot_date,
                       u.username,
                       u.idnumber,
                       u.firstname,
                       u.lastname,
                       u.firstnamephonetic,
                       u.lastnamephonetic,
                       u.middlename,
                       u.alternatename
                {$sqlfromwhere}
              ORDER BY i.risk_score DESC, u.lastname ASC, u.firstname ASC, u.id ASC";

        return array_values($DB->get_records_sql($sql, $params, $limitfrom, $limitnum));
    }

    /**
     * Format a joined insight+snapshot+user database record into a template-ready student object.
     *
     * @param \stdClass $record Joined record from fetch_latest_insights().
     * @return \stdClass
     */
    private static function format_student_row(\stdClass $record): \stdClass {
        $riskmeta = self::map_risk_level((string)$record->risk_level);
        $riskscore = max(0.0, min(1.0, (float)$record->risk_score));
        $idnumber = trim((string)($record->idnumber ?? ''));
        $identifier = $idnumber !== '' ? $idnumber : (string)$record->username;
        $fullname = fullname($record);

        return (object)[
            'user_id' => (int)$record->user_id,
            'insight_id' => (int)$record->insight_id,
            'snapshot_id' => $record->snapshot_id !== null ? (int)$record->snapshot_id : null,
            'current_week' => $record->current_week !== null ? (int)$record->current_week : null,
            'total_weeks' => $record->total_weeks !== null ? (int)$record->total_weeks : null,
            'fullname' => $fullname,
            'username' => (string)$record->username,
            'idnumber' => $idnumber,
            'identifier' => $identifier,
            'initials' => self::compute_initials((string)$record->firstname, (string)$record->lastname, (string)$record->username),
            'risk_level' => (string)$record->risk_level,
            'risk_key' => $riskmeta['key'],
            'risk_label' => $riskmeta['label'],
            'risk_badge_label' => $riskmeta['badge_label'],
            'pill_class' => $riskmeta['pill_class'],
            'avatar_class' => $riskmeta['avatar_class'],
            'risk_score' => round($riskscore, 4),
            'risk_pct' => (int)round($riskscore * 100),
            'max_consecutive_days_without_access' => $record->max_consecutive_days_without_access !== null
                ? (int)$record->max_consecutive_days_without_access
                : null,
            'reasons' => self::parse_reasons($record->shap_values ?? null, $record->top_explanations ?? null),
            'evaluated_at' => (int)$record->evaluated_at,
        ];
    }

    /**
     * Compute mean and median from a list of max inactivity day values.
     *
     * @param int[] $values Values of max_consecutive_days_without_access.
     * @return array{has_data:bool,avg:float|null,median:float|null}
     */
    public static function compute_inactivity_stats(array $values): array {
        if (empty($values)) {
            return [
                'has_data' => false,
                'avg' => null,
                'median' => null,
            ];
        }

        sort($values, SORT_NUMERIC);
        $count = count($values);
        $avg = round(array_sum($values) / $count, 1);

        $mid = intdiv($count, 2);
        if ($count % 2 === 1) {
            $median = round((float)$values[$mid], 1);
        } else {
            $median = round(($values[$mid - 1] + $values[$mid]) / 2.0, 1);
        }

        return [
            'has_data' => true,
            'avg' => $avg,
            'median' => $median,
        ];
    }

    /**
     * Parse up to 3 contributing risk factors from shap_values JSON, falling back to top_explanations.
     *
     * @param string|null $shapjson Raw JSON string from local_early_warning_insights.shap_values.
     * @param string|null $topexplanations Plain-text fallback from local_early_warning_insights.top_explanations.
     * @return array List of stdClass{feature,value,shap_value,is_risk_increasing,text,is_primary}.
     */
    public static function parse_reasons(?string $shapjson, ?string $topexplanations): array {
        $reasons = [];

        if ($shapjson !== null && trim($shapjson) !== '') {
            $decoded = json_decode($shapjson, true);
            if (is_array($decoded) && !empty($decoded['top_features']) && is_array($decoded['top_features'])) {
                foreach (array_slice($decoded['top_features'], 0, 3) as $idx => $item) {
                    if (!is_array($item) || empty($item['feature'])) {
                        continue;
                    }
                    $feature = (string)$item['feature'];
                    $value = $item['value'] ?? 0;
                    $shap = (float)($item['shap_value'] ?? 0.0);
                    $reasons[] = (object)[
                        'feature' => $feature,
                        'value' => $value,
                        'shap_value' => round($shap, 4),
                        'is_risk_increasing' => $shap > 0,
                        'text' => self::format_feature_reason($feature, $value, $shap),
                        'tooltip' => self::format_feature_tooltip($shap),
                        'is_primary' => ($idx === 0),
                    ];
                }
            }
        }

        if (!empty($reasons)) {
            return $reasons;
        }

        // Fall back safely to pre-formatted localized lines in top_explanations.
        if ($topexplanations !== null && trim($topexplanations) !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $topexplanations) ?: [];
            $idx = 0;
            foreach ($lines as $line) {
                $clean = trim(preg_replace('/^\s*[-•*]\s*/u', '', $line) ?? '');
                if ($clean === '') {
                    continue;
                }
                $reasons[] = (object)[
                    'feature' => '',
                    'value' => null,
                    'shap_value' => null,
                    'is_risk_increasing' => false,
                    'text' => $clean,
                    'tooltip' => '',
                    'is_primary' => ($idx === 0),
                ];
                $idx++;
                if ($idx >= 3) {
                    break;
                }
            }
        }

        return $reasons;
    }

    /**
     * Format a single TreeSHAP top feature entry using plugin language strings.
     *
     * @param string $feature Feature identifier.
     * @param mixed $value Student metric value.
     * @param float $shap SHAP contribution value.
     * @return string
     */
    private static function format_feature_reason(string $feature, $value, float $shap): string {
        $formattedvalue = match ($feature) {
            'max_consecutive_days_without_access',
            'first_log_days_diff',
            'missed_assigns',
            'total_weeks' => (string)(int)$value,
            'days_with_logs_avg' => number_format((float)$value, 2),
            'delay_avg',
            'quiz_avg_score',
            'quiz_drop_pct' => number_format((float)$value, 1),
            'course_progress' => (string)(int)round(((float)$value) * 100),
            default => is_scalar($value) ? (string)$value : '',
        };

        $stringkey = 'factor_' . $feature;
        if (get_string_manager()->string_exists($stringkey, 'local_early_warning')) {
            $label = get_string($stringkey, 'local_early_warning', $formattedvalue);
        } else {
            $label = "{$feature}: {$formattedvalue}";
        }

        $abs = abs($shap);
        if ($abs >= 1.0) {
            $level = 'high';
        } else if ($abs >= 0.4) {
            $level = 'med';
        } else {
            $level = 'low';
        }
        $direction = $shap > 0 ? 'increases' : 'reduces';
        $impact = get_string("factor_impact_{$level}_{$direction}", 'local_early_warning');

        return "{$label} ({$impact})";
    }

    /**
     * Format the raw TreeSHAP value as a hover tooltip for technical inspection.
     *
     * @param float $shap SHAP contribution value.
     * @return string
     */
    private static function format_feature_tooltip(float $shap): string {
        $shapstr = sprintf('%+.3f', $shap);
        return get_string('factor_shap_tooltip', 'local_early_warning', $shapstr);
    }

    /**
     * Build UTF-8-safe two-letter initials for circular student avatars.
     *
     * @param string $firstname Student first name.
     * @param string $lastname Student last name.
     * @param string $username Fallback username.
     * @return string
     */
    private static function compute_initials(string $firstname, string $lastname, string $username): string {
        $first = trim($firstname);
        $last = trim($lastname);

        $initials = '';
        if ($first !== '') {
            $initials .= \core_text::substr($first, 0, 1);
        }
        if ($last !== '') {
            $initials .= \core_text::substr($last, 0, 1);
        }
        if ($initials === '' && trim($username) !== '') {
            $initials = \core_text::substr(trim($username), 0, 2);
        }

        return \core_text::strtoupper($initials);
    }

    /**
     * Build pagination metadata matching the active filtered dataset.
     *
     * @param int $currentpage 1-based current page.
     * @param int $totalpages Total available pages (>= 1).
     * @param int $perpage Rows per page.
     * @param int $totalitems Total filtered rows.
     * @param int $showingfrom 1-based start index (0 when empty).
     * @param int $showingto 1-based end index (0 when empty).
     * @return \stdClass
     */
    private static function build_pagination(
        int $currentpage,
        int $totalpages,
        int $perpage,
        int $totalitems,
        int $showingfrom,
        int $showingto
    ): \stdClass {
        $pages = [];
        for ($p = 1; $p <= $totalpages; $p++) {
            $pages[] = (object)[
                'number' => $p,
                'active' => ($p === $currentpage),
            ];
        }

        return (object)[
            'current_page' => $currentpage,
            'total_pages' => $totalpages,
            'per_page' => $perpage,
            'total_items' => $totalitems,
            'showing_from' => $showingfrom,
            'showing_to' => $showingto,
            'has_prev' => ($currentpage > 1),
            'has_next' => ($currentpage < $totalpages),
            'prev_page' => max(1, $currentpage - 1),
            'next_page' => min($totalpages, $currentpage + 1),
            'pages' => $pages,
        ];
    }

    /**
     * Determine whether quiz grades (aggregate or SHAP factors) are safe to expose to a student.
     *
     * Fail-closed anti-leak rule: if course grades are disabled OR ANY quiz grade item where
     * the student has a grade is hidden (either at the item level, user-grade level, or module
     * visibility level), aggregate quiz averages and quiz-drop factors MUST be hidden so the
     * student cannot back-calculate a hidden quiz score from the displayed average.
     *
     * @param \stdClass $course Course record.
     * @param int $userid Student user ID.
     * @return bool True only when all graded quiz items for this student are visible.
     */
    public static function can_show_quiz_grades(\stdClass $course, int $userid): bool {
        global $CFG, $DB;

        if (empty($course->showgrades)) {
            return false;
        }

        require_once($CFG->libdir . '/gradelib.php');

        $quizitems = $DB->get_records('grade_items', [
            'courseid' => (int)$course->id,
            'itemtype' => 'mod',
            'itemmodule' => 'quiz',
        ]);

        if (empty($quizitems)) {
            return false;
        }

        $modinfo = get_fast_modinfo($course, $userid);
        $hasvisiblegraded = false;

        foreach ($quizitems as $itemrow) {
            $gradeitem = \grade_item::fetch(['id' => $itemrow->id]);
            if (!$gradeitem) {
                continue;
            }

            $cmvisible = true;
            $cms = $modinfo->instances['quiz'][(int)$itemrow->iteminstance] ?? null;
            if ($cms !== null && !$cms->uservisible) {
                $cmvisible = false;
            }

            $gradegrade = \grade_grade::fetch([
                'itemid' => $itemrow->id,
                'userid' => $userid,
            ]);
            $hasgrade = ($gradegrade !== false && $gradegrade->finalgrade !== null);

            // If ANY graded quiz is hidden from this student, suppress aggregates to prevent back-calculation.
            if ($hasgrade) {
                if (!$cmvisible || $gradeitem->is_hidden() || $gradegrade->is_hidden()) {
                    return false;
                }
                $hasvisiblegraded = true;
            } else if (!$cmvisible || $gradeitem->is_hidden()) {
                // Hidden ungraded quiz: safe as long as it doesn't contribute to quiz_avg_score.
                continue;
            }
        }

        return $hasvisiblegraded;
    }

    /**
     * Gather assignment completion progress strictly across course-visible assignments.
     *
     * @param \stdClass $course Course record.
     * @param int $userid Student user ID.
     * @return array{total:int,done:int,next_due:int|null}
     */
    public static function get_student_assignment_summary(\stdClass $course, int $userid): array {
        global $DB;

        $modinfo = get_fast_modinfo($course, $userid);
        $assigncms = $modinfo->instances['assign'] ?? [];
        if (empty($assigncms)) {
            return ['total' => 0, 'done' => 0, 'next_due' => null];
        }

        $visibleids = [];
        foreach ($assigncms as $cm) {
            if ($cm->uservisible && !$cm->deletioninprogress) {
                $visibleids[] = (int)$cm->instance;
            }
        }

        if (empty($visibleids)) {
            return ['total' => 0, 'done' => 0, 'next_due' => null];
        }

        [$insql, $params] = $DB->get_in_or_equal($visibleids, SQL_PARAMS_NAMED, 'ewaid');
        $assigns = $DB->get_records_select('assign', "id {$insql}", $params, '', 'id, duedate');

        $submittedrecords = $DB->get_records_select(
            'assign_submission',
            "assignment {$insql} AND userid = :ew_uid AND latest = 1 AND status = :ew_status",
            array_merge($params, ['ew_uid' => $userid, 'ew_status' => 'submitted']),
            '',
            'id, assignment'
        );
        $submittedmap = [];
        foreach ($submittedrecords as $sub) {
            $submittedmap[(int)$sub->assignment] = true;
        }

        $now = time();
        $nextdue = null;
        foreach ($assigns as $assign) {
            $aid = (int)$assign->id;
            if (!empty($submittedmap[$aid])) {
                continue;
            }
            $due = (int)$assign->duedate;
            if ($due > $now && ($nextdue === null || $due < $nextdue)) {
                $nextdue = $due;
            }
        }

        return [
            'total' => count($assigns),
            'done' => count($submittedmap),
            'next_due' => $nextdue,
        ];
    }

    /**
     * Filter and format student-facing SHAP reasons in plain language, redacting hidden quiz factors.
     *
     * Never exposes raw SHAP float weights or hidden quiz numeric values to students.
     *
     * @param string|null $shapjson Raw JSON string from local_early_warning_insights.shap_values.
     * @param string|null $topexplanations Plain-text fallback string.
     * @param bool $canseeqgrades Whether quiz grade features may be shown to this student.
     * @return array{reasons:\stdClass[],has_redacted_hidden_factor:bool}
     */
    public static function parse_student_reasons(
        ?string $shapjson,
        ?string $topexplanations,
        bool $canseeqgrades
    ): array {
        $quizfeatures = ['quiz_avg_score', 'quiz_drop_pct'];
        $reasons = [];
        $redacted = false;

        if ($shapjson !== null && trim($shapjson) !== '') {
            $decoded = json_decode($shapjson, true);
            if (is_array($decoded) && !empty($decoded['top_features']) && is_array($decoded['top_features'])) {
                foreach (array_slice($decoded['top_features'], 0, 3) as $item) {
                    if (!is_array($item) || empty($item['feature'])) {
                        continue;
                    }
                    $feature = (string)$item['feature'];
                    if (!$canseeqgrades && in_array($feature, $quizfeatures, true)) {
                        $redacted = true;
                        continue;
                    }

                    $value = $item['value'] ?? 0;
                    $shap = (float)($item['shap_value'] ?? 0.0);
                    $formattedvalue = match ($feature) {
                        'max_consecutive_days_without_access',
                        'first_log_days_diff',
                        'missed_assigns',
                        'total_weeks' => (string)(int)$value,
                        'days_with_logs_avg' => number_format((float)$value, 2),
                        'delay_avg',
                        'quiz_avg_score',
                        'quiz_drop_pct' => number_format((float)$value, 1),
                        'course_progress' => (string)(int)round(((float)$value) * 100),
                        default => is_scalar($value) ? (string)$value : '',
                    };

                    $stringkey = 'factor_' . $feature;
                    $label = get_string_manager()->string_exists($stringkey, 'local_early_warning')
                        ? get_string($stringkey, 'local_early_warning', $formattedvalue)
                        : "{$feature}: {$formattedvalue}";

                    $reasons[] = (object)[
                        'feature' => $feature,
                        'is_risk_increasing' => ($shap > 0),
                        'text' => $label,
                        'is_primary' => empty($reasons),
                    ];
                }
            }
        }

        if (empty($reasons) && $topexplanations !== null && trim($topexplanations) !== '') {
            $lines = preg_split('/\r\n|\r|\n/', $topexplanations) ?: [];
            foreach ($lines as $line) {
                $clean = trim(preg_replace('/^\s*[-•*]\s*/u', '', $line) ?? '');
                if ($clean === '') {
                    continue;
                }
                if (!$canseeqgrades && preg_match('/\bquiz\b|\bscore\b|\bgrade\b/i', $clean)) {
                    $redacted = true;
                    continue;
                }
                // Strip any trailing "(increases/reduces risk (SHAP +0.123))" technical suffix for students.
                $clean = trim(preg_replace('/\s*\((?:increases|reduces)\s+risk\s+\(SHAP\s+[^)]+\)\)\s*$/i', '', $clean) ?? $clean);
                $reasons[] = (object)[
                    'feature' => '',
                    'is_risk_increasing' => false,
                    'text' => $clean,
                    'is_primary' => empty($reasons),
                ];
                if (count($reasons) >= 3) {
                    break;
                }
            }
        }

        return [
            'reasons' => $reasons,
            'has_redacted_hidden_factor' => $redacted,
        ];
    }

    /**
     * Build the privacy-filtered Early Warning dataset strictly for a single student.
     *
     * @param \stdClass $course Course record.
     * @param \context_course $context Course context.
     * @param int $userid Authenticated student's user ID ($USER->id).
     * @return \stdClass
     */
    public static function get_student_dashboard_data(
        \stdClass $course,
        \context_course $context,
        int $userid
    ): \stdClass {
        global $DB;

        $courseid = (int)$course->id;
        $config = risk_manager::get_course_config($courseid);
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);

        $sql = "SELECT i.id AS insight_id,
                       i.snapshot_id,
                       i.user_id,
                       i.course_id,
                       i.risk_level,
                       i.risk_score,
                       i.top_explanations,
                       i.shap_values,
                       i.evaluated_at,
                       s.current_week,
                       s.total_weeks,
                       s.max_consecutive_days_without_access,
                       s.days_with_logs_avg,
                       s.missed_assigns,
                       s.delay_avg,
                       s.quiz_avg_score
                  FROM {local_early_warning_insights} i
             LEFT JOIN {local_early_warning_snapshots} s
                    ON s.id = i.snapshot_id
                   AND s.user_id = i.user_id
                   AND s.course_id = i.course_id
                 WHERE i.course_id = :ew_courseid
                   AND i.user_id = :ew_userid
              ORDER BY COALESCE(s.current_week, 0) DESC, i.evaluated_at DESC, i.id DESC";
        $records = $DB->get_records_sql($sql, ['ew_courseid' => $courseid, 'ew_userid' => $userid], 0, 1);
        $record = !empty($records) ? reset($records) : null;

        $canseeqgrades = self::can_show_quiz_grades($course, $userid);
        $assignsummary = self::get_student_assignment_summary($course, $userid);

        // Compute anonymous cohort median inactivity ONLY when >= 5 students are evaluated.
        $alllatest = self::fetch_latest_insights($courseid, $context);
        $cohortmedian = null;
        if (count($alllatest) >= 5) {
            $invals = [];
            foreach ($alllatest as $row) {
                if ($row->snapshot_id !== null && $row->max_consecutive_days_without_access !== null) {
                    $invals[] = (int)$row->max_consecutive_days_without_access;
                }
            }
            $stats = self::compute_inactivity_stats($invals);
            if ($stats['has_data']) {
                $cohortmedian = $stats['median'];
            }
        }

        $totalweeks = max(1, (int)($record->total_weeks ?? ($config->total_weeks ?? 15)));
        $currentweek = $record && $record->current_week !== null ? (int)$record->current_week : 0;
        $progresspct = ($record && $currentweek > 0)
            ? (int)min(100, max(0, round(($currentweek / $totalweeks) * 100)))
            : 0;

        $riskmeta = $record
            ? self::map_risk_level((string)$record->risk_level)
            : self::map_risk_level('');
        $riskscore = $record ? max(0.0, min(1.0, (float)$record->risk_score)) : 0.0;

        $parsedreasons = $record
            ? self::parse_student_reasons($record->shap_values ?? null, $record->top_explanations ?? null, $canseeqgrades)
            : ['reasons' => [], 'has_redacted_hidden_factor' => false];

        $idnumber = trim((string)($user->idnumber ?? ''));
        $identifier = $idnumber !== '' ? $idnumber : (string)$user->username;

        // Strictly omit quiz average when any graded quiz is hidden from the student.
        $quizavg = ($canseeqgrades && $record && $record->quiz_avg_score !== null)
            ? round((float)$record->quiz_avg_score, 1)
            : null;

        return (object)[
            'course_id' => $courseid,
            'course_fullname' => (string)$course->fullname,
            'course_shortname' => (string)$course->shortname,
            'can_show_grades_link' => !empty($course->showgrades),
            'has_evaluation' => ($record !== null),
            'user' => (object)[
                'fullname' => fullname($user),
                'identifier' => $identifier,
                'initials' => self::compute_initials((string)$user->firstname, (string)$user->lastname, (string)$user->username),
            ],
            'timeline' => (object)[
                'current_week' => $currentweek,
                'total_weeks' => $totalweeks,
                'progress_pct' => $progresspct,
            ],
            'risk' => (object)[
                'level' => $record ? (string)$record->risk_level : '',
                'key' => $riskmeta['key'],
                'badge_label' => $riskmeta['badge_label'],
                'pill_class' => $riskmeta['pill_class'],
                'avatar_class' => $riskmeta['avatar_class'],
                'pct' => (int)round($riskscore * 100),
            ],
            'kpis' => (object)[
                'days_inactive' => ($record && $record->max_consecutive_days_without_access !== null)
                    ? (int)$record->max_consecutive_days_without_access
                    : null,
                'cohort_median' => $cohortmedian,
                'assignments_done' => $assignsummary['done'],
                'assignments_total' => $assignsummary['total'],
                'next_due' => $assignsummary['next_due'],
                'can_show_quiz_grades' => $canseeqgrades,
                'quiz_avg' => $quizavg,
            ],
            'reasons' => $parsedreasons['reasons'],
            'has_redacted_hidden_factor' => $parsedreasons['has_redacted_hidden_factor'],
        ];
    }

    /**
     * Fetch the latest intervention record per student ID in a course.
     * Gracefully returns an empty array if the interventions table has not been migrated yet.
     *
     * @param int $courseid Course ID.
     * @param int[] $userids Student user IDs.
     * @return array<int,\stdClass> Map of userid => latest intervention row.
     */
    public static function get_latest_interventions_map(int $courseid, array $userids): array {
        global $DB;

        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (empty($userids)) {
            return [];
        }

        if (!$DB->get_manager()->table_exists('local_early_warning_interventions')) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $params = array_merge(['courseid' => $courseid], $inparams);
        $sql = "SELECT *
                  FROM {local_early_warning_interventions}
                 WHERE course_id = :courseid
                   AND user_id {$insql}
              ORDER BY sent_at DESC, id DESC";

        $map = [];
        foreach ($DB->get_records_sql($sql, $params) as $rec) {
            $uid = (int)$rec->user_id;
            if (!isset($map[$uid])) {
                $map[$uid] = $rec;
            }
        }
        return $map;
    }

    /**
     * Build detailed lecturer review data for a single enrolled student (FR-RISK-06).
     *
     * @param \stdClass $course Course record.
     * @param \context_course $context Course context.
     * @param int $userid Student user ID.
     * @return \stdClass
     */
    public static function get_student_review_data(\stdClass $course, \context_course $context, int $userid): \stdClass {
        global $DB;

        $courseid = (int)$course->id;
        $student = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);
        $config = risk_manager::get_course_config($courseid);

        // Fetch full weekly history for this student in this course.
        $historysql = "SELECT i.id AS insight_id,
                              i.snapshot_id,
                              i.risk_level,
                              i.risk_score,
                              i.top_explanations,
                              i.shap_values,
                              i.evaluated_at,
                              s.current_week,
                              s.total_weeks,
                              s.max_consecutive_days_without_access,
                              s.days_with_logs_avg,
                              s.first_log_days_diff,
                              s.missed_assigns,
                              s.delay_avg,
                              s.quiz_avg_score
                         FROM {local_early_warning_insights} i
                    LEFT JOIN {local_early_warning_snapshots} s
                           ON s.id = i.snapshot_id
                        WHERE i.course_id = :courseid
                          AND i.user_id = :userid
                     ORDER BY COALESCE(s.current_week, 0) ASC, i.evaluated_at ASC, i.id ASC";
        $historyrecords = array_values($DB->get_records_sql($historysql, [
            'courseid' => $courseid,
            'userid' => $userid,
        ]));

        $latest = !empty($historyrecords) ? end($historyrecords) : null;

        // Cohort medians for quick comparison.
        $alllatest = self::fetch_latest_insights($courseid, $context);
        $cohortinactivity = [];
        $cohortquiz = [];
        $cohortmissed = [];
        foreach ($alllatest as $row) {
            if ($row->snapshot_id !== null) {
                if ($row->max_consecutive_days_without_access !== null) {
                    $cohortinactivity[] = (int)$row->max_consecutive_days_without_access;
                }
                if ($row->quiz_avg_score !== null) {
                    $cohortquiz[] = (float)$row->quiz_avg_score;
                }
                if ($row->missed_assigns !== null) {
                    $cohortmissed[] = (int)$row->missed_assigns;
                }
            }
        }
        $inactivitystats = self::compute_inactivity_stats($cohortinactivity);
        $quizstats = self::compute_inactivity_stats($cohortquiz);
        $missedstats = self::compute_inactivity_stats($cohortmissed);

        // Build weekly history rows + simple inline bar chart data.
        $history = [];
        foreach ($historyrecords as $rec) {
            $meta = self::map_risk_level((string)$rec->risk_level);
            $score = max(0.0, min(1.0, (float)$rec->risk_score));
            $pct = (int)round($score * 100);
            $history[] = (object)[
                'week' => $rec->current_week !== null ? (int)$rec->current_week : 0,
                'week_label' => 'Wk ' . ($rec->current_week !== null ? (int)$rec->current_week : '?'),
                'risk_level' => (string)$rec->risk_level,
                'risk_key' => $meta['key'],
                'risk_badge_label' => $meta['badge_label'],
                'pill_class' => $meta['pill_class'],
                'risk_pct' => $pct,
                'bar_height_pct' => max(6, $pct),
                'max_inactivity' => $rec->max_consecutive_days_without_access !== null
                    ? (int)$rec->max_consecutive_days_without_access
                    : null,
                'days_active_avg' => $rec->days_with_logs_avg !== null
                    ? round((float)$rec->days_with_logs_avg, 2)
                    : null,
                'missed_assigns' => $rec->missed_assigns !== null
                    ? (int)$rec->missed_assigns
                    : null,
                'quiz_avg_score' => $rec->quiz_avg_score !== null
                    ? round((float)$rec->quiz_avg_score, 1)
                    : null,
                'evaluated_at' => (int)$rec->evaluated_at,
            ];
        }

        // Intervention history log.
        $interventions = [];
        if ($DB->get_manager()->table_exists('local_early_warning_interventions')) {
            $intsql = "SELECT iv.*, u.firstname AS sender_first, u.lastname AS sender_last, u.username AS sender_username
                         FROM {local_early_warning_interventions} iv
                    LEFT JOIN {user} u ON u.id = iv.sent_by
                        WHERE iv.course_id = :courseid
                          AND iv.user_id = :userid
                     ORDER BY iv.sent_at DESC, iv.id DESC";
            foreach ($DB->get_records_sql($intsql, ['courseid' => $courseid, 'userid' => $userid]) as $iv) {
                $sendername = trim(($iv->sender_first ?? '') . ' ' . ($iv->sender_last ?? ''));
                if ($sendername === '') {
                    $sendername = (string)($iv->sender_username ?? '');
                }
                $interventions[] = (object)[
                    'id' => (int)$iv->id,
                    'subject' => (string)$iv->subject,
                    'body' => (string)$iv->body,
                    'note' => (string)($iv->note ?? ''),
                    'status' => (string)$iv->status,
                    'sender_name' => $sendername,
                    'risk_pct' => $iv->risk_score !== null ? (int)round(max(0.0, min(1.0, (float)$iv->risk_score)) * 100) : null,
                    'sent_at' => (int)$iv->sent_at,
                ];
            }
        }

        $latestmeta = $latest ? self::map_risk_level((string)$latest->risk_level) : self::map_risk_level('');
        $latestscore = $latest ? max(0.0, min(1.0, (float)$latest->risk_score)) : 0.0;
        $idnumber = trim((string)($student->idnumber ?? ''));
        $identifier = $idnumber !== '' ? $idnumber : (string)$student->username;

        return (object)[
            'course_id' => $courseid,
            'course_shortname' => (string)$course->shortname,
            'course_fullname' => (string)$course->fullname,
            'student' => $student,
            'user_id' => (int)$student->id,
            'fullname' => fullname($student),
            'identifier' => $identifier,
            'initials' => self::compute_initials((string)$student->firstname, (string)$student->lastname, (string)$student->username),
            'has_evaluation' => ($latest !== null),
            'latest' => $latest,
            'config' => $config,
            'risk' => (object)[
                'level' => $latest ? (string)$latest->risk_level : '',
                'key' => $latestmeta['key'],
                'badge_label' => $latestmeta['badge_label'],
                'pill_class' => $latestmeta['pill_class'],
                'avatar_class' => $latestmeta['avatar_class'],
                'pct' => (int)round($latestscore * 100),
            ],
            'reasons' => $latest ? self::parse_reasons($latest->shap_values ?? null, $latest->top_explanations ?? null) : [],
            'cohort' => (object)[
                'inactivity_median' => $inactivitystats['has_data'] ? $inactivitystats['median'] : null,
                'quiz_median' => $quizstats['has_data'] ? $quizstats['median'] : null,
                'missed_median' => $missedstats['has_data'] ? $missedstats['median'] : null,
            ],
            'history' => $history,
            'interventions' => $interventions,
        ];
    }

    /**
     * Send an intervention message via Moodle Messaging API and persist an audit log (FR-RISK-08).
     *
     * @param \stdClass $course Course record.
     * @param \stdClass $student Recipient student user record.
     * @param \stdClass $sender Sender lecturer user record.
     * @param string $subject Message subject.
     * @param string $body Plain-text message body.
     * @param string $note Optional private lecturer note.
     * @param \stdClass|null $insight Optional latest insight record.
     * @return int Inserted intervention record ID (0 if table missing).
     */
    public static function send_intervention(
        \stdClass $course,
        \stdClass $student,
        \stdClass $sender,
        string $subject,
        string $body,
        string $note = '',
        ?\stdClass $insight = null
    ): int {
        global $DB;

        $message = new \core\message\message();
        $message->component = 'moodle';
        $message->name = 'instantmessage';
        $message->userfrom = $sender;
        $message->userto = $student;
        $message->subject = $subject;
        $message->fullmessage = $body;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = nl2br(s($body));
        $message->smallmessage = $subject;
        $message->notification = 1;
        $message->courseid = (int)$course->id;
        $message->contexturl = (new \moodle_url('/local/early_warning/index.php', ['courseid' => (int)$course->id]))->out(false);
        $message->contexturlname = get_string('dashboard_title', 'local_early_warning');

        $sentok = false;
        try {
            $msgid = message_send($message);
            $sentok = ($msgid !== false && $msgid > 0);
        } catch (\Throwable $e) {
            debugging('Early Warning intervention message_send failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            $sentok = false;
        }

        if (!$DB->get_manager()->table_exists('local_early_warning_interventions')) {
            return 0;
        }

        $record = (object)[
            'course_id' => (int)$course->id,
            'user_id' => (int)$student->id,
            'insight_id' => ($insight && !empty($insight->insight_id)) ? (int)$insight->insight_id : null,
            'sent_by' => (int)$sender->id,
            'channel' => 'message',
            'subject' => \core_text::substr(trim($subject), 0, 255),
            'body' => trim($body),
            'risk_level' => ($insight && isset($insight->risk_level)) ? (string)$insight->risk_level : null,
            'risk_score' => ($insight && isset($insight->risk_score)) ? (float)$insight->risk_score : null,
            'status' => $sentok ? 'sent' : 'failed',
            'note' => trim($note) !== '' ? trim($note) : null,
            'sent_at' => time(),
        ];

        return (int)$DB->insert_record('local_early_warning_interventions', $record);
    }

    /**
     * Save validated course-level threshold rules to local_early_warning_configs (FR-RISK-02).
     *
     * @param int $courseid Course ID.
     * @param int $totalweeks Total course duration in weeks (1-52).
     * @param float $riskthreshold Probability threshold (0.10-0.95).
     * @param int $inactivitydays Days of inactivity threshold (1-180).
     * @param int $missedassigns Missed assignments threshold (1-50).
     * @param float $quizdroppct Quiz score drop percentage threshold (1-100).
     * @return \stdClass Saved configuration record.
     */
    public static function save_course_config(
        int $courseid,
        int $totalweeks,
        float $riskthreshold,
        int $inactivitydays,
        int $missedassigns,
        float $quizdroppct
    ): \stdClass {
        global $DB;

        $data = (object)[
            'course_id' => $courseid,
            'total_weeks' => max(1, min(52, $totalweeks)),
            'risk_threshold' => round(max(0.10, min(0.95, $riskthreshold)), 4),
            'inactivity_days_threshold' => max(1, min(180, $inactivitydays)),
            'missed_assign_threshold' => max(1, min(50, $missedassigns)),
            'quiz_drop_pct_threshold' => round(max(1.0, min(100.0, $quizdroppct)), 4),
            'updated_at' => time(),
        ];

        $existing = $DB->get_record('local_early_warning_configs', ['course_id' => $courseid]);
        if ($existing) {
            $data->id = $existing->id;
            $DB->update_record('local_early_warning_configs', $data);
        } else {
            $data->id = (int)$DB->insert_record('local_early_warning_configs', $data);
        }
        return $data;
    }

    /**
     * Fetch all filtered roster rows formatted for CSV export.
     *
     * @param \stdClass $course Course record.
     * @param \context_course $context Course context.
     * @param string $filter Severity filter key.
     * @param string $search Optional search string.
     * @return array<int,array<int,string>>
     */
    public static function get_export_rows(
        \stdClass $course,
        \context_course $context,
        string $filter = self::FILTER_ALL,
        string $search = ''
    ): array {
        $records = self::fetch_latest_insights(
            (int)$course->id,
            $context,
            self::normalize_filter($filter),
            trim($search)
        );
        $userids = array_map(static fn($r): int => (int)$r->user_id, $records);
        $interventions = self::get_latest_interventions_map((int)$course->id, $userids);

        $rows = [];
        foreach ($records as $record) {
            $formatted = self::format_student_row($record);
            $reasontexts = array_map(static fn($r): string => (string)$r->text, $formatted->reasons);
            $iv = $interventions[(int)$record->user_id] ?? null;
            $ivstatus = $iv
                ? ($iv->status === 'sent'
                    ? 'Sent (' . userdate((int)$iv->sent_at, '%Y-%m-%d %H:%M') . ')'
                    : 'Failed')
                : 'Not contacted';

            $rows[] = [
                $formatted->fullname,
                $formatted->identifier,
                $formatted->risk_badge_label,
                $formatted->risk_pct . '%',
                $formatted->current_week > 0 ? ('Wk ' . $formatted->current_week) : '',
                $formatted->max_consecutive_days_without_access !== null
                    ? (string)$formatted->max_consecutive_days_without_access
                    : '',
                $reasontexts[0] ?? '',
                $reasontexts[1] ?? '',
                $reasontexts[2] ?? '',
                $ivstatus,
            ];
        }
        return $rows;
    }
}
