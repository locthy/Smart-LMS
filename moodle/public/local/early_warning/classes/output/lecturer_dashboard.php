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
 * Renderable view model for the Lecturer Early Warning Dashboard.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning\output;

use local_early_warning\dashboard_manager;
use renderable;
use renderer_base;
use templatable;

defined('MOODLE_INTERNAL') || die();

/**
 * Adapts dashboard_manager data into the Mustache context for lecturer_dashboard.mustache.
 */
class lecturer_dashboard implements renderable, templatable {
    /** @var \stdClass Dataset produced by dashboard_manager::get_course_dashboard_data(). */
    private \stdClass $data;

    /** @var \context_course Course context for string formatting. */
    private \context_course $context;

    /** @var string|null Optional genuine backend AI service error message. */
    private ?string $aierror;

    /**
     * Constructor.
     *
     * @param \stdClass $data Dashboard dataset from dashboard_manager.
     * @param \context_course $context Course context.
     * @param string|null $aierror Optional real AI service error message (null when none).
     */
    public function __construct(\stdClass $data, \context_course $context, ?string $aierror = null) {
        $this->data = $data;
        $this->context = $context;
        $this->aierror = ($aierror !== null && trim($aierror) !== '') ? trim($aierror) : null;
    }

    /**
     * Build a dashboard URL preserving active filter/search parameters.
     *
     * @param string $filter Severity filter key.
     * @param string $search Search text.
     * @param int $page 1-based page number.
     * @return \moodle_url
     */
    private function build_url(string $filter, string $search, int $page = 1): \moodle_url {
        $params = ['courseid' => (int)$this->data->course_id];
        if ($filter !== dashboard_manager::FILTER_ALL) {
            $params['risk'] = $filter;
        }
        if ($search !== '') {
            $params['search'] = $search;
        }
        if ($page > 1) {
            $params['page'] = $page;
        }
        return new \moodle_url('/local/early_warning/index.php', $params);
    }

    /**
     * Export dashboard context for Mustache rendering.
     *
     * @param renderer_base $output Renderer instance.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $d = $this->data;
        $filter = (string)$d->filter;
        $search = (string)$d->search;

        $filters = [];
        $filterdefs = [
            dashboard_manager::FILTER_ALL => ['str' => 'filter_all', 'count' => (int)$d->counts->all],
            dashboard_manager::FILTER_HIGH => ['str' => 'filter_high', 'count' => (int)$d->counts->high],
            dashboard_manager::FILTER_MED => ['str' => 'filter_med', 'count' => (int)$d->counts->med],
            dashboard_manager::FILTER_LOW => ['str' => 'filter_low', 'count' => (int)$d->counts->low],
        ];
        foreach ($filterdefs as $key => $meta) {
            $label = get_string($meta['str'], 'local_early_warning');
            $filters[] = [
                'key' => $key,
                'label' => get_string('filter_item_label', 'local_early_warning', [
                    'label' => $label,
                    'count' => $meta['count'],
                ]),
                'active' => ($filter === $key),
                'url' => $this->build_url($key, $search, 1)->out(false),
            ];
        }

        $timelinebadge = $d->has_evaluations && (int)$d->timeline->current_week > 0
            ? get_string('timeline_week_badge', 'local_early_warning', [
                'current' => (int)$d->timeline->current_week,
                'total' => (int)$d->timeline->total_weeks,
            ])
            : get_string('timeline_none_badge', 'local_early_warning');

        $userids = array_map(static fn($r): int => (int)$r->user_id, $d->students);
        $interventions = dashboard_manager::get_latest_interventions_map((int)$d->course_id, $userids);
        $canmanage = has_capability('local/early_warning:manage', $this->context);
        $canconfigure = has_capability('local/early_warning:configure', $this->context);

        $students = [];
        foreach ($d->students as $row) {
            $reasons = [];
            foreach ($row->reasons as $reason) {
                $reasons[] = [
                    'text' => (string)$reason->text,
                    'tooltip' => (string)($reason->tooltip ?? ''),
                    'isprimary' => (bool)$reason->is_primary,
                    'isriskincreasing' => (bool)$reason->is_risk_increasing,
                ];
            }

            $iv = $interventions[(int)$row->user_id] ?? null;
            $hascontacted = ($iv !== null && $iv->status === 'sent');
            $reviewurl = (new \moodle_url('/local/early_warning/review.php', [
                'courseid' => (int)$d->course_id,
                'userid' => (int)$row->user_id,
            ]))->out(false);
            $interveneurl = (new \moodle_url('/local/early_warning/intervene.php', [
                'courseid' => (int)$d->course_id,
                'userid' => (int)$row->user_id,
            ]))->out(false);

            $students[] = [
                'fullname' => $row->fullname,
                'initials' => $row->initials,
                'identifier' => get_string('student_id_prefix', 'local_early_warning', $row->identifier),
                'avatarclass' => $row->avatar_class,
                'pillclass' => $row->pill_class,
                'riskbadge' => get_string('risk_badge_with_pct', 'local_early_warning', [
                    'label' => $row->risk_badge_label,
                    'pct' => (int)$row->risk_pct,
                ]),
                'hascontacted' => $hascontacted,
                'contactedlabel' => $hascontacted
                    ? get_string('roster_contacted_badge', 'local_early_warning')
                    : '',
                'contactedtooltip' => $hascontacted
                    ? get_string('roster_contacted_tooltip', 'local_early_warning', userdate((int)$iv->sent_at, get_string('strftimedatetimeshort', 'langconfig')))
                    : '',
                'reviewurl' => $reviewurl,
                'interveneurl' => $interveneurl,
                'canmanage' => $canmanage,
                'hasreasons' => !empty($reasons),
                'reasons' => $reasons,
            ];
        }

        $p = $d->pagination;
        $rangekey = match ($filter) {
            dashboard_manager::FILTER_HIGH => 'showing_range_high',
            dashboard_manager::FILTER_MED => 'showing_range_med',
            dashboard_manager::FILTER_LOW => 'showing_range_low',
            default => 'showing_range_all',
        };
        $showingrange = get_string($rangekey, 'local_early_warning', [
            'from' => (int)$p->showing_from,
            'to' => (int)$p->showing_to,
            'total' => (int)$p->total_items,
        ]);

        $pages = [];
        foreach ($p->pages as $pageitem) {
            $pages[] = [
                'number' => (int)$pageitem->number,
                'active' => (bool)$pageitem->active,
                'url' => $this->build_url($filter, $search, (int)$pageitem->number)->out(false),
            ];
        }

        $exportparams = ['courseid' => (int)$d->course_id];
        if ($filter !== dashboard_manager::FILTER_ALL) {
            $exportparams['risk'] = $filter;
        }
        if ($search !== '') {
            $exportparams['search'] = $search;
        }

        return [
            'uniqid' => uniqid(),
            'courseid' => (int)$d->course_id,
            'courseshortname' => format_string($d->course_shortname, true, ['context' => $this->context]),
            'hasevaluations' => (bool)$d->has_evaluations,
            'hasaierror' => ($this->aierror !== null),
            'aierror' => $this->aierror ?? '',
            'filter' => $filter,
            'search' => $search,
            'hassearch' => ($search !== ''),
            'canconfigure' => $canconfigure,
            'canmanage' => $canmanage,
            'sesskey' => sesskey(),
            'evaluateurl' => (new \moodle_url('/local/early_warning/evaluate.php', ['courseid' => (int)$d->course_id]))->out(false),
            'settingsurl' => (new \moodle_url('/local/early_warning/course_settings.php', ['courseid' => (int)$d->course_id]))->out(false),
            'exporturl' => (new \moodle_url('/local/early_warning/export.php', $exportparams))->out(false),
            'formaction' => (new \moodle_url('/local/early_warning/index.php'))->out(false),
            'clearsearchurl' => $this->build_url($filter, '', 1)->out(false),
            'clearfiltersurl' => $this->build_url(dashboard_manager::FILTER_ALL, '', 1)->out(false),
            'timeline' => [
                'badge' => $timelinebadge,
                'currentweek' => (int)$d->timeline->current_week,
                'totalweeks' => (int)$d->timeline->total_weeks,
                'progresspct' => (int)$d->timeline->progress_pct,
                'endlabel' => get_string('timeline_end', 'local_early_warning', (int)$d->timeline->total_weeks),
                'arialabel' => get_string('timeline_aria', 'local_early_warning', [
                    'current' => (int)$d->timeline->current_week,
                    'total' => (int)$d->timeline->total_weeks,
                ]),
            ],
            'filters' => $filters,
            'kpis' => [
                'totalenrolled' => (int)$d->kpis->total_enrolled,
                'highriskcount' => (int)$d->kpis->high_risk_count,
                'highriskpct' => get_string(
                    'kpi_high_risk_pct',
                    'local_early_warning',
                    number_format((float)$d->kpis->high_risk_pct, 1)
                ),
                'medriskcount' => (int)$d->kpis->med_risk_count,
                'hasinactivitydata' => (bool)$d->kpis->has_inactivity_data,
                'avgmaxinactivity' => $d->kpis->has_inactivity_data
                    ? number_format((float)$d->kpis->avg_max_inactivity, 1)
                    : '',
                'medianmaxinactivity' => $d->kpis->has_inactivity_data
                    ? get_string(
                        'kpi_avg_max_inactivity_sub',
                        'local_early_warning',
                        number_format((float)$d->kpis->median_max_inactivity, 1)
                    )
                    : get_string('kpi_avg_max_inactivity_none', 'local_early_warning'),
            ],
            'rosterhighpill' => get_string('roster_pill_high', 'local_early_warning', (int)$d->counts->high),
            'rostermedpill' => get_string('roster_pill_med', 'local_early_warning', (int)$d->counts->med),
            'hasstudents' => (bool)$d->has_students,
            'students' => $students,
            'pagination' => [
                'showingrange' => $showingrange,
                'showcontrols' => ((int)$p->total_pages > 1),
                'hasprev' => (bool)$p->has_prev,
                'hasnext' => (bool)$p->has_next,
                'prevurl' => $this->build_url($filter, $search, (int)$p->prev_page)->out(false),
                'nexturl' => $this->build_url($filter, $search, (int)$p->next_page)->out(false),
                'pages' => $pages,
            ],
        ];
    }
}
