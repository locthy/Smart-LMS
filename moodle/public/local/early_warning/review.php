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
 * Detailed student risk review page for lecturers (FR-RISK-06).
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\dashboard_manager;

$courseid = required_param('courseid', PARAM_INT);
$userid = required_param('userid', PARAM_INT);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:view', $context);

$data = dashboard_manager::get_student_review_data($course, $context, $userid);
$canmanage = has_capability('local/early_warning:manage', $context);

$pageurl = new moodle_url('/local/early_warning/review.php', [
    'courseid' => $course->id,
    'userid' => $userid,
]);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(
    format_string($course->shortname, true, ['context' => $context])
    . ': '
    . get_string('review_page_title', 'local_early_warning', $data->fullname)
);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->add_body_class('local-ew-page-body');

$latest = $data->latest;
$reasons = [];
foreach ($data->reasons as $reason) {
    $reasons[] = [
        'text' => (string)$reason->text,
        'tooltip' => (string)($reason->tooltip ?? ''),
        'isprimary' => (bool)$reason->is_primary,
        'isriskincreasing' => (bool)$reason->is_risk_increasing,
    ];
}

$history = [];
foreach ($data->history as $item) {
    $history[] = [
        'weeklabel' => $item->week_label,
        'riskpct' => $item->risk_pct,
        'barheightpct' => $item->bar_height_pct,
        'pillclass' => $item->pill_class,
        'riskbadge' => get_string('risk_badge_with_pct', 'local_early_warning', [
            'label' => $item->risk_badge_label,
            'pct' => $item->risk_pct,
        ]),
        'inactivity' => $item->max_inactivity !== null ? $item->max_inactivity . ' d' : '—',
        'activeavg' => $item->days_active_avg !== null ? number_format($item->days_active_avg, 2) : '—',
        'missed' => $item->missed_assigns !== null ? (string)$item->missed_assigns : '—',
        'quizavg' => $item->quiz_avg_score !== null ? number_format($item->quiz_avg_score, 1) . '/100' : '—',
        'evaluateddate' => userdate($item->evaluated_at, get_string('strftimedatetimeshort', 'langconfig')),
    ];
}

$interventions = [];
foreach ($data->interventions as $iv) {
    $interventions[] = [
        'subject' => $iv->subject,
        'body' => $iv->body,
        'note' => $iv->note,
        'hasnote' => ($iv->note !== ''),
        'sendername' => $iv->sender_name,
        'statuslabel' => $iv->status === 'sent'
            ? get_string('intervention_status_sent', 'local_early_warning')
            : get_string('intervention_status_failed', 'local_early_warning'),
        'statusclass' => $iv->status === 'sent' ? 'is-low' : 'is-high',
        'riskpct' => $iv->risk_pct !== null ? ($iv->risk_pct . '%') : '—',
        'sentdate' => userdate($iv->sent_at, get_string('strftimedatetimeshort', 'langconfig')),
    ];
}

$contextdata = [
    'backurl' => (new moodle_url('/local/early_warning/index.php', ['courseid' => $course->id]))->out(false),
    'interveneurl' => (new moodle_url('/local/early_warning/intervene.php', [
        'courseid' => $course->id,
        'userid' => $userid,
    ]))->out(false),
    'canmanage' => $canmanage,
    'courseshortname' => format_string($course->shortname, true, ['context' => $context]),
    'student' => [
        'fullname' => $data->fullname,
        'initials' => $data->initials,
        'identifier' => get_string('student_id_prefix', 'local_early_warning', $data->identifier),
        'avatarclass' => $data->risk->avatar_class,
        'pillclass' => $data->risk->pill_class,
        'riskbadge' => get_string('risk_badge_with_pct', 'local_early_warning', [
            'label' => $data->risk->badge_label,
            'pct' => $data->risk->pct,
        ]),
    ],
    'hasevaluation' => $data->has_evaluation,
    'kpis' => [
        'riskpct' => $data->risk->pct . '%',
        'riskclass' => $data->risk->pill_class,
        'risksub' => $data->has_evaluation
            ? get_string('review_kpi_eval_date', 'local_early_warning', userdate((int)$latest->evaluated_at, get_string('strftimedatetimeshort', 'langconfig')))
            : get_string('review_no_evaluation', 'local_early_warning'),
        'inactivity' => ($latest && $latest->max_consecutive_days_without_access !== null)
            ? (string)(int)$latest->max_consecutive_days_without_access
            : '—',
        'inactivitysub' => $data->cohort->inactivity_median !== null
            ? get_string('review_cohort_median', 'local_early_warning', number_format($data->cohort->inactivity_median, 1))
            : get_string('review_cohort_unavailable', 'local_early_warning'),
        'missed' => ($latest && $latest->missed_assigns !== null)
            ? (string)(int)$latest->missed_assigns
            : '—',
        'missedsub' => $data->cohort->missed_median !== null
            ? get_string('review_cohort_median', 'local_early_warning', number_format($data->cohort->missed_median, 1))
            : get_string('review_cohort_unavailable', 'local_early_warning'),
        'quizavg' => ($latest && $latest->quiz_avg_score !== null)
            ? number_format((float)$latest->quiz_avg_score, 1) . '/100'
            : '—',
        'quizsub' => $data->cohort->quiz_median !== null
            ? get_string('review_cohort_median', 'local_early_warning', number_format($data->cohort->quiz_median, 1))
            : get_string('review_cohort_unavailable', 'local_early_warning'),
    ],
    'hasreasons' => !empty($reasons),
    'reasons' => $reasons,
    'hashistory' => !empty($history),
    'history' => $history,
    'hasinterventions' => !empty($interventions),
    'interventions' => $interventions,
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_early_warning/student_review', $contextdata);
echo $OUTPUT->footer();
