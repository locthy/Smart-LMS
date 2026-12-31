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
 * 1-Click Intervention page allowing lecturers to review/edit a drafted outreach message and send it (FR-RISK-08).
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\dashboard_manager;
use local_early_warning\intervention_advisor;

$courseid = required_param('courseid', PARAM_INT);
$userid = required_param('userid', PARAM_INT);
$submit = optional_param('submitintervention', 0, PARAM_BOOL);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:manage', $context);

$data = dashboard_manager::get_student_review_data($course, $context, $userid);
$returnurl = new moodle_url('/local/early_warning/review.php', [
    'courseid' => $course->id,
    'userid' => $userid,
]);
$dashboardurl = new moodle_url('/local/early_warning/index.php', [
    'courseid' => $course->id,
]);

$pageurl = new moodle_url('/local/early_warning/intervene.php', [
    'courseid' => $course->id,
    'userid' => $userid,
]);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(
    format_string($course->shortname, true, ['context' => $context])
    . ': '
    . get_string('intervene_page_title', 'local_early_warning', $data->fullname)
);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->add_body_class('local-ew-page-body');

// Build teacher-friendly default draft from top risk factors.
$latest = $data->latest;
$reasonlines = [];
foreach ($data->reasons as $r) {
    $reasonlines[] = '- ' . (string)$r->text;
}
$plainadvice = !empty($reasonlines)
    ? implode("\n", $reasonlines)
    : get_string('no_reasons', 'local_early_warning');

$evalobj = (object)[
    'risk_level' => $latest ? (string)$latest->risk_level : 'borderline',
    'risk_score' => $latest ? (float)$latest->risk_score : 0.0,
];
$draft = intervention_advisor::draftInterventionEmail($data->student, $course, $evalobj, $plainadvice);

$error = '';
$subject = $draft->subject;
$body = $draft->body;
$note = '';

if ($submit && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $subject = trim(optional_param('subject', '', PARAM_TEXT));
    $body = trim(optional_param('body', '', PARAM_RAW_TRIMMED));
    $note = trim(optional_param('note', '', PARAM_TEXT));

    if ($subject === '' || $body === '') {
        $error = get_string('intervene_validation_required', 'local_early_warning');
    } else {
        dashboard_manager::send_intervention(
            $course,
            $data->student,
            $USER,
            $subject,
            $body,
            $note,
            $latest ?: null
        );
        redirect(
            $returnurl,
            get_string('intervene_sent_success', 'local_early_warning', $data->fullname),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

$reasons = [];
foreach ($data->reasons as $r) {
    $reasons[] = [
        'text' => (string)$r->text,
        'tooltip' => (string)($r->tooltip ?? ''),
        'isprimary' => (bool)$r->is_primary,
        'isriskincreasing' => (bool)$r->is_risk_increasing,
    ];
}

$contextdata = [
    'formaction' => $pageurl->out(false),
    'sesskey' => sesskey(),
    'backurl' => $dashboardurl->out(false),
    'reviewurl' => $returnurl->out(false),
    'haserror' => ($error !== ''),
    'error' => $error,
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
    'hasreasons' => !empty($reasons),
    'reasons' => $reasons,
    'subject' => $subject,
    'body' => $body,
    'note' => $note,
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_early_warning/intervene_form', $contextdata);
echo $OUTPUT->footer();
