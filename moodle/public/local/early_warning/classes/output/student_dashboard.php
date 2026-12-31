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
 * Renderable view model for the Student Early Warning Dashboard.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning\output;

use renderable;
use renderer_base;
use templatable;

defined('MOODLE_INTERNAL') || die();

/**
 * Adapts privacy-filtered student early warning data for student_dashboard.mustache.
 */
class student_dashboard implements renderable, templatable {
    /** @var \stdClass Student dashboard dataset from dashboard_manager::get_student_dashboard_data(). */
    private \stdClass $data;

    /** @var \context_course Course context. */
    private \context_course $context;

    /** @var \stdClass Course record. */
    private \stdClass $course;

    /**
     * Constructor.
     *
     * @param \stdClass $data Student dashboard dataset.
     * @param \context_course $context Course context.
     * @param \stdClass $course Course record.
     */
    public function __construct(\stdClass $data, \context_course $context, \stdClass $course) {
        $this->data = $data;
        $this->context = $context;
        $this->course = $course;
    }

    /**
     * Export student dashboard context for Mustache rendering.
     *
     * @param renderer_base $output Renderer instance.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $d = $this->data;
        $riskkey = (string)$d->risk->key;
        $pct = (int)$d->risk->pct;

        $risktitle = match ($riskkey) {
            'high' => get_string('student_risk_high_title', 'local_early_warning', $pct),
            'med' => get_string('student_risk_med_title', 'local_early_warning', $pct),
            'low' => get_string('student_risk_low_title', 'local_early_warning', $pct),
            default => get_string('student_risk_unknown_title', 'local_early_warning'),
        };
        $riskstatusbadge = match ($riskkey) {
            'high' => get_string('student_risk_high_badge', 'local_early_warning'),
            'med' => get_string('student_risk_med_badge', 'local_early_warning'),
            default => get_string('student_risk_low_badge', 'local_early_warning'),
        };
        $risksub = match ($riskkey) {
            'high' => get_string('student_risk_high_sub', 'local_early_warning'),
            'med' => get_string('student_risk_med_sub', 'local_early_warning'),
            default => get_string('student_risk_low_sub', 'local_early_warning'),
        };
        $nextsteps = match ($riskkey) {
            'high' => get_string('student_next_steps_high', 'local_early_warning'),
            'med' => get_string('student_next_steps_med', 'local_early_warning'),
            default => get_string('student_next_steps_low', 'local_early_warning'),
        };

        $timelinebadge = $d->has_evaluation && (int)$d->timeline->current_week > 0
            ? get_string('timeline_week_badge', 'local_early_warning', [
                'current' => (int)$d->timeline->current_week,
                'total' => (int)$d->timeline->total_weeks,
            ])
            : get_string('timeline_none_badge', 'local_early_warning');

        $reasons = [];
        foreach ($d->reasons as $reason) {
            $reasons[] = [
                'text' => (string)$reason->text,
                'tooltip' => (string)($reason->tooltip ?? ''),
                'isprimary' => (bool)$reason->is_primary,
                'isriskincreasing' => (bool)$reason->is_risk_increasing,
            ];
        }

        $nextduetext = $d->kpis->next_due !== null
            ? get_string('student_kpi_next_due', 'local_early_warning', userdate((int)$d->kpis->next_due, get_string('strftimedatetimeshort', 'langconfig')))
            : get_string('student_kpi_no_upcoming_due', 'local_early_warning');

        $hasquizavg = ($d->kpis->quiz_avg !== null);
        $reviewurl = $d->can_show_grades_link
            ? new \moodle_url('/grade/report/user/index.php', ['id' => (int)$d->course_id])
            : new \moodle_url('/course/view.php', ['id' => (int)$d->course_id]);

        $forumurl = new \moodle_url('/course/view.php', ['id' => (int)$d->course_id]);
        $modinfo = get_fast_modinfo($this->course);
        $forums = $modinfo->instances['forum'] ?? [];
        foreach ($forums as $forumcm) {
            if ($forumcm->uservisible && !$forumcm->deletioninprogress) {
                $forumurl = new \moodle_url('/mod/forum/view.php', ['id' => (int)$forumcm->id]);
                break;
            }
        }

        return [
            'uniqid' => uniqid(),
            'courseid' => (int)$d->course_id,
            'courseshortname' => format_string($d->course_shortname, true, ['context' => $this->context]),
            'hasevaluation' => (bool)$d->has_evaluation,
            'timeline' => [
                'badge' => $timelinebadge,
                'progresspct' => (int)$d->timeline->progress_pct,
                'endlabel' => get_string('timeline_end', 'local_early_warning', (int)$d->timeline->total_weeks),
                'arialabel' => get_string('timeline_aria', 'local_early_warning', [
                    'current' => (int)$d->timeline->current_week,
                    'total' => (int)$d->timeline->total_weeks,
                ]),
            ],
            'user' => [
                'fullname' => $d->user->fullname,
                'initials' => $d->user->initials,
                'identifier' => get_string('student_id_prefix', 'local_early_warning', $d->user->identifier),
            ],
            'risk' => [
                'title' => $risktitle,
                'statusbadge' => $riskstatusbadge,
                'sub' => $risksub,
                'pillclass' => $d->risk->pill_class,
                'avatarclass' => $d->risk->avatar_class,
                'badge' => get_string('risk_badge_with_pct', 'local_early_warning', [
                    'label' => $d->risk->badge_label,
                    'pct' => $pct,
                ]),
                'cardclass' => ($riskkey === 'high') ? 'is-high-alert' : (($riskkey === 'med') ? 'is-med-alert' : 'is-low-alert'),
            ],
            'kpis' => [
                'hasdaysinactive' => ($d->kpis->days_inactive !== null),
                'daysinactive' => ($d->kpis->days_inactive !== null) ? (int)$d->kpis->days_inactive : '',
                'cohortmedian' => ($d->kpis->cohort_median !== null)
                    ? get_string('student_kpi_cohort_median', 'local_early_warning', number_format((float)$d->kpis->cohort_median, 1))
                    : get_string('student_kpi_cohort_unavailable', 'local_early_warning'),
                'assignmentsof' => get_string('student_kpi_assignments_of', 'local_early_warning', [
                    'done' => (int)$d->kpis->assignments_done,
                    'total' => (int)$d->kpis->assignments_total,
                ]),
                'nextduetext' => $nextduetext,
                'hasquizavg' => $hasquizavg,
                'quizavg' => $hasquizavg ? number_format((float)$d->kpis->quiz_avg, 1) . '%' : get_string('student_kpi_quiz_hidden', 'local_early_warning'),
                'quizsub' => $hasquizavg
                    ? get_string('student_kpi_quiz_visible_sub', 'local_early_warning')
                    : get_string('student_kpi_quiz_hidden_sub', 'local_early_warning'),
            ],
            'evalasof' => get_string('student_eval_as_of', 'local_early_warning', (int)$d->timeline->current_week),
            'hasreasons' => !empty($reasons),
            'reasons' => $reasons,
            'hasredactedhidden' => (bool)$d->has_redacted_hidden_factor,
            'nextsteps' => $nextsteps,
            'reviewurl' => $reviewurl->out(false),
            'forumurl' => $forumurl->out(false),
            'messageurl' => (new \moodle_url('/message/index.php'))->out(false),
        ];
    }
}
