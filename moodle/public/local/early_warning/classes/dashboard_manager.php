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
            'i.evaluated_at = (
                SELECT MAX(i2.evaluated_at)
                  FROM {local_early_warning_insights} i2
                 WHERE i2.course_id = i.course_id
                   AND i2.user_id = i.user_id
            )',
            'i.id = (
                SELECT MAX(i3.id)
                  FROM {local_early_warning_insights} i3
                 WHERE i3.course_id = i.course_id
                   AND i3.user_id = i.user_id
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

        $shapstr = sprintf('%+.3f', $shap);
        $impact = $shap > 0
            ? get_string('factor_shap_increases', 'local_early_warning', $shapstr)
            : get_string('factor_shap_reduces', 'local_early_warning', $shapstr);

        return "{$label} ({$impact})";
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
}
