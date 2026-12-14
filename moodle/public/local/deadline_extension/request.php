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
 * Student page for submitting a deadline extension request.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use core\output\notification;
use local_deadline_extension\extension_manager;
use local_deadline_extension\form\request_form;

$courseid = required_param('courseid', PARAM_INT);
$cmid = optional_param('cmid', 0, PARAM_INT);

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/deadline_extension:request', $context);

$urlparams = ['courseid' => $course->id];
if ($cmid > 0) {
    $urlparams['cmid'] = $cmid;
}
$PAGE->set_url(new moodle_url('/local/deadline_extension/request.php', $urlparams));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('page_request_title', 'local_deadline_extension'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$activities = extension_manager::get_course_activities($course->id, (int) $USER->id);
$courseurl = new moodle_url('/course/view.php', ['id' => $course->id]);
$myrequestsurl = new moodle_url('/local/deadline_extension/myrequests.php', ['courseid' => $course->id]);

if (empty($activities)) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('page_request_title', 'local_deadline_extension'));
    echo $OUTPUT->notification(get_string('no_activities', 'local_deadline_extension'), notification::NOTIFY_INFO);
    echo html_writer::link($courseurl, get_string('btn_back_to_course', 'local_deadline_extension'), ['class' => 'btn btn-secondary']);
    echo $OUTPUT->footer();
    exit;
}

$fileoptions = extension_manager::get_file_options($course);
$draftitemid = file_get_submitted_draft_itemid('attachment_filemanager');
file_prepare_draft_area($draftitemid, $context->id, 'local_deadline_extension', extension_manager::FILEAREA_ATTACHMENT, 0, $fileoptions);

$mform = new request_form(null, [
    'courseid' => $course->id,
    'activities' => $activities,
    'preselectcmid' => $cmid,
    'fileoptions' => $fileoptions,
]);
$mform->set_data(['attachment_filemanager' => $draftitemid]);

if ($mform->is_cancelled()) {
    redirect($courseurl);
} else if ($data = $mform->get_data()) {
    extension_manager::create_request(
        $course->id,
        (int) $USER->id,
        (int) $data->cmid,
        (int) $data->requested_deadline,
        (string) $data->reason,
        (int) ($data->attachment_filemanager ?? 0)
    );
    redirect(
        $myrequestsurl,
        get_string('msg_request_submitted', 'local_deadline_extension'),
        null,
        notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo html_writer::start_div('local-de-page');
echo $OUTPUT->heading(get_string('page_request_title', 'local_deadline_extension'));
echo html_writer::div(
    html_writer::link($myrequestsurl, get_string('btn_my_requests', 'local_deadline_extension'), ['class' => 'btn local-de-btn-outline btn-sm me-2']) .
    html_writer::link($courseurl, get_string('btn_back_to_course', 'local_deadline_extension'), ['class' => 'btn local-de-btn-outline btn-sm']),
    'mb-3'
);
echo html_writer::start_div('local-de-form-card');
$mform->display();
echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
