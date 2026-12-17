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
 * Student view of their own deadline extension requests within a course.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_deadline_extension\extension_manager;

$courseid = required_param('courseid', PARAM_INT);

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/deadline_extension:viewown', $context);

$PAGE->set_url(new moodle_url('/local/deadline_extension/myrequests.php', ['courseid' => $course->id]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('page_myrequests_title', 'local_deadline_extension'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$records = extension_manager::get_student_requests($course->id, (int) $USER->id);
$badgeclasses = [
    extension_manager::STATUS_PENDING => 'bg-warning text-dark',
    extension_manager::STATUS_APPROVED => 'bg-success text-white',
    extension_manager::STATUS_REJECTED => 'bg-danger text-white',
];

$dateformat = get_string('strftimedatetimeshort', 'langconfig');
$rows = [];
$counts = [
    'total' => 0,
    'pending' => 0,
    'approved' => 0,
    'rejected' => 0,
];
foreach ($records as $r) {
    $counts['total']++;
    if (isset($counts[$r->status])) {
        $counts[$r->status]++;
    }
    $rows[] = [
        'activityname' => $r->activityname,
        'typelabel' => get_string('type_' . $r->moduletype, 'local_deadline_extension'),
        'originalstr' => $r->original_deadline ? userdate($r->original_deadline, $dateformat) : get_string('no_deadline', 'local_deadline_extension'),
        'requestedstr' => userdate($r->requested_deadline, $dateformat),
        'approvedstr' => $r->approved_deadline ? userdate($r->approved_deadline, $dateformat) : '—',
        'reason' => $r->reason,
        'attachments' => $r->attachments,
        'hasattachments' => $r->hasattachments,
        'statusbadge' => $badgeclasses[$r->status] ?? 'bg-secondary text-white',
        'statuspill' => extension_manager::get_status_pill_class((string) $r->status),
        'statuslabel' => get_string('status_' . $r->status, 'local_deadline_extension'),
        'reviewername' => $r->reviewername,
        'reviewnote' => trim((string) $r->review_note) !== '' ? $r->review_note : '—',
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_myrequests_title', 'local_deadline_extension'));
echo $OUTPUT->render_from_template('local_deadline_extension/my_requests', [
    'counts' => $counts,
    'canrequest' => has_capability('local/deadline_extension:request', $context),
    'requesturl' => (new moodle_url('/local/deadline_extension/request.php', ['courseid' => $course->id]))->out(false),
    'courseurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    'hasrequests' => !empty($rows),
    'requests' => $rows,
]);
echo $OUTPUT->footer();
