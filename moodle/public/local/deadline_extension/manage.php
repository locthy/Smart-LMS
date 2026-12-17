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
 * Lecturer approval queue for course deadline extension requests.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_deadline_extension\extension_manager;

$courseid = required_param('courseid', PARAM_INT);
$status = optional_param('status', '', PARAM_ALPHA);

if (!in_array($status, ['', extension_manager::STATUS_PENDING, extension_manager::STATUS_APPROVED, extension_manager::STATUS_REJECTED], true)) {
    $status = '';
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/deadline_extension:review', $context);

$urlparams = ['courseid' => $course->id];
if ($status !== '') {
    $urlparams['status'] = $status;
}
$PAGE->set_url(new moodle_url('/local/deadline_extension/manage.php', $urlparams));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('page_manage_title', 'local_deadline_extension'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$counts = extension_manager::get_course_counts($course->id);
$records = extension_manager::get_course_requests($course->id, $status);

$badgeclasses = [
    extension_manager::STATUS_PENDING => 'bg-warning text-dark',
    extension_manager::STATUS_APPROVED => 'bg-success text-white',
    extension_manager::STATUS_REJECTED => 'bg-danger text-white',
];

$filters = [
    [
        'label' => get_string('status_all', 'local_deadline_extension'),
        'count' => $counts['total'],
        'active' => $status === '',
        'url' => (new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id]))->out(false),
    ],
    [
        'label' => get_string('status_pending', 'local_deadline_extension'),
        'count' => $counts['pending'],
        'active' => $status === extension_manager::STATUS_PENDING,
        'url' => (new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id, 'status' => extension_manager::STATUS_PENDING]))->out(false),
    ],
    [
        'label' => get_string('status_approved', 'local_deadline_extension'),
        'count' => $counts['approved'],
        'active' => $status === extension_manager::STATUS_APPROVED,
        'url' => (new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id, 'status' => extension_manager::STATUS_APPROVED]))->out(false),
    ],
    [
        'label' => get_string('status_rejected', 'local_deadline_extension'),
        'count' => $counts['rejected'],
        'active' => $status === extension_manager::STATUS_REJECTED,
        'url' => (new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id, 'status' => extension_manager::STATUS_REJECTED]))->out(false),
    ],
];

$dateformat = get_string('strftimedatetimeshort', 'langconfig');
$rows = [];
foreach ($records as $r) {
    $rows[] = [
        'studentname' => $r->studentname,
        'studentemail' => $r->studentemail,
        'initials' => extension_manager::get_user_initials((string) $r->studentname),
        'activityname' => $r->activityname,
        'typelabel' => get_string('type_' . $r->moduletype, 'local_deadline_extension'),
        'searchtext' => trim($r->studentname . ' ' . $r->studentemail . ' ' . $r->activityname),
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
        'ispending' => $r->status === extension_manager::STATUS_PENDING,
        'reviewurl' => (new moodle_url('/local/deadline_extension/review.php', ['courseid' => $course->id, 'id' => $r->id]))->out(false),
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('page_manage_title', 'local_deadline_extension'));
echo $OUTPUT->render_from_template('local_deadline_extension/manage_requests', [
    'uniqid' => uniqid(),
    'counts' => $counts,
    'filters' => $filters,
    'courseurl' => (new moodle_url('/course/view.php', ['id' => $course->id]))->out(false),
    'hasrequests' => !empty($rows),
    'requests' => $rows,
]);
echo $OUTPUT->footer();
