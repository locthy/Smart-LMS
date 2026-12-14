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
 * Lecturer detail and decision page for a single deadline extension request.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use core\output\notification;
use local_deadline_extension\extension_manager;
use local_deadline_extension\form\review_form;

$courseid = required_param('courseid', PARAM_INT);
$requestid = required_param('id', PARAM_INT);

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/deadline_extension:review', $context);

$request = extension_manager::get_request($requestid);
if ((int) $request->courseid !== (int) $course->id) {
    throw new moodle_exception('error_request_not_found', 'local_deadline_extension');
}

$PAGE->set_url(new moodle_url('/local/deadline_extension/review.php', ['courseid' => $course->id, 'id' => $request->id]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('page_review_title', 'local_deadline_extension'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$manageurl = new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id]);

$opendate = 0;
if ($request->cmid > 0) {
    try {
        $actinfo = extension_manager::get_activity_info($course->id, (int) $request->cmid, (int) $request->userid);
        $opendate = (int) $actinfo->opendate;
    } catch (Throwable $e) {
        $opendate = 0;
    }
}

$mform = null;
if ($request->status === extension_manager::STATUS_PENDING) {
    $mform = new review_form(null, [
        'courseid' => $course->id,
        'request' => $request,
        'opendate' => $opendate,
    ]);

    if ($mform->is_cancelled()) {
        redirect($manageurl);
    } else if ($data = $mform->get_data()) {
        $decision = (string) $data->decision;
        $approveddeadline = $decision === 'approve' ? (int) $data->approved_deadline : null;
        $updated = extension_manager::review_request(
            (int) $request->id,
            (int) $USER->id,
            $decision,
            $approveddeadline,
            (string) ($data->review_note ?? '')
        );

        if ($decision === 'approve') {
            $msg = get_string('msg_request_approved', 'local_deadline_extension', (object) [
                'overrideid' => $updated->overrideid,
                'deadline' => userdate($updated->approved_deadline),
            ]);
        } else {
            $msg = get_string('msg_request_rejected', 'local_deadline_extension');
        }
        redirect($manageurl, $msg, null, notification::NOTIFY_SUCCESS);
    }
}

$badgeclasses = [
    extension_manager::STATUS_PENDING => 'bg-warning text-dark',
    extension_manager::STATUS_APPROVED => 'bg-success text-white',
    extension_manager::STATUS_REJECTED => 'bg-danger text-white',
];

echo $OUTPUT->header();
echo html_writer::start_div('local-de-page');
echo $OUTPUT->heading(get_string('page_review_title', 'local_deadline_extension'));

echo html_writer::div(
    html_writer::link($manageurl, get_string('btn_back_to_queue', 'local_deadline_extension'), ['class' => 'btn local-de-btn-outline btn-sm']),
    'mb-3'
);

echo $OUTPUT->render_from_template('local_deadline_extension/review_detail', [
    'activityname' => $request->activityname,
    'typelabel' => get_string('type_' . $request->moduletype, 'local_deadline_extension'),
    'statusbadge' => $badgeclasses[$request->status] ?? 'bg-secondary text-white',
    'statuspill' => extension_manager::get_status_pill_class((string) $request->status),
    'statuslabel' => get_string('status_' . $request->status, 'local_deadline_extension'),
    'initials' => extension_manager::get_user_initials((string) $request->studentname),
    'studentname' => $request->studentname,
    'studentemail' => $request->studentemail,
    'submittedstr' => userdate($request->timecreated),
    'originalstr' => $request->original_deadline ? userdate($request->original_deadline) : get_string('no_deadline', 'local_deadline_extension'),
    'requestedstr' => userdate($request->requested_deadline),
    'approvedstr' => $request->approved_deadline ? userdate($request->approved_deadline) : '—',
    'reason' => $request->reason,
    'attachments' => $request->attachments,
    'hasattachments' => $request->hasattachments,
    'hasreviewinfo' => $request->status !== extension_manager::STATUS_PENDING,
    'reviewername' => $request->reviewername,
    'reviewedstr' => $request->timereviewed ? userdate($request->timereviewed) : '',
    'reviewnote' => trim((string) $request->review_note) !== '' ? $request->review_note : '—',
]);

if ($mform !== null) {
    echo html_writer::start_div('local-de-form-card');
    $mform->display();
    echo html_writer::end_div();
}

echo html_writer::end_div();
echo $OUTPUT->footer();
