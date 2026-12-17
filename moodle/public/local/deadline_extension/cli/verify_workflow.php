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
 * End-to-end CLI verification suite for local_deadline_extension.
 *
 * Tests:
 * - Course activity discovery (assign and quiz)
 * - Validation (deadline <= original, empty reason, cross-course cmid, duplicate pending)
 * - Authorization (non-enrolled user cannot request; student cannot review)
 * - File API evidence upload and storage
 * - Teacher approval writing into assign_overrides and quiz_overrides + calendar events
 * - Teacher rejection workflow
 * - Notifications delivered to teachers and students
 * - Cleanup observer on course deletion
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');

use local_deadline_extension\extension_manager;

global $DB, $USER;

$passed = 0;
$failed = 0;

/**
 * Simple assertion helper for CLI verification.
 *
 * @param bool $condition
 * @param string $label
 */
function de_assert(bool $condition, string $label): void {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

/**
 * Assert that a callable throws an exception matching expected errorcode or class.
 *
 * @param callable $fn
 * @param string $expected
 * @param string $label
 */
function de_assert_throws(callable $fn, string $expected, string $label): void {
    try {
        $fn();
        de_assert(false, "{$label} (did not throw)");
    } catch (\Throwable $e) {
        $match = ($e instanceof $expected) || (property_exists($e, 'errorcode') && $e->errorcode === $expected)
            || strpos($e->getMessage(), $expected) !== false;
        de_assert($match, "{$label} (caught: " . ($e->errorcode ?? get_class($e)) . ")");
    }
}

/**
 * Helper to create a test user cleanly.
 *
 * @param string $username
 * @param string $firstname
 * @param string $lastname
 * @return \stdClass
 */
function de_create_user(string $username, string $firstname, string $lastname): \stdClass {
    global $CFG, $DB;
    $u = (object) [
        'auth' => 'manual',
        'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id,
        'username' => $username,
        'password' => 'TestPass_2026!',
        'firstname' => $firstname,
        'lastname' => $lastname,
        'email' => $username . '@example.local',
    ];
    $u->id = user_create_user($u, true, false);
    return $DB->get_record('user', ['id' => $u->id], '*', MUST_EXIST);
}

$suffix = (string) time() . '_' . rand(100, 999);
$createdcourses = [];
$createdusers = [];

try {
    echo "=== local_deadline_extension CLI Verification Suite ===\n";

    // Switch to admin user for setup.
    $admin = get_admin();
    \core\session\manager::set_user($admin);

    // 1. Create test courses and users.
    $course1 = create_course((object) [
        'fullname' => "DE Test Course {$suffix}",
        'shortname' => "DETEST1_{$suffix}",
        'category' => 1,
        'startdate' => time() - 7 * DAYSECS,
        'enddate' => time() + 60 * DAYSECS,
    ]);
    $createdcourses[] = $course1;

    $course2 = create_course((object) [
        'fullname' => "DE Other Course {$suffix}",
        'shortname' => "DETEST2_{$suffix}",
        'category' => 1,
    ]);
    $createdcourses[] = $course2;

    $student1 = de_create_user("de_stu1_{$suffix}", 'Student', 'One');
    $student2 = de_create_user("de_stu2_{$suffix}", 'Student', 'Two');
    $outsider = de_create_user("de_out_{$suffix}", 'Outsider', 'User');
    $teacher = de_create_user("de_tea_{$suffix}", 'Teacher', 'Reviewer');
    $createdusers = [$student1, $student2, $outsider, $teacher];

    $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
    $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);

    $manual = enrol_get_plugin('manual');
    $enrol1 = $DB->get_record('enrol', ['courseid' => $course1->id, 'enrol' => 'manual'], '*', MUST_EXIST);
    $enrol2 = $DB->get_record('enrol', ['courseid' => $course2->id, 'enrol' => 'manual'], '*', MUST_EXIST);

    $manual->enrol_user($enrol1, $student1->id, $studentrole);
    $manual->enrol_user($enrol1, $student2->id, $studentrole);
    $manual->enrol_user($enrol1, $teacher->id, $teacherrole);
    $manual->enrol_user($enrol2, $outsider->id, $studentrole);

    // 2. Create an Assignment and a Quiz in course1, and an Assignment in course2.
    $now = time();
    $origassigndue = $now + 2 * DAYSECS;
    $origassigncutoff = $now + 3 * DAYSECS;
    $origquizopen = $now - DAYSECS;
    $origquizclose = $now + 2 * DAYSECS;

    $generator = new testing_data_generator();

    $assignrec1 = $generator->create_module('assign', [
        'course' => $course1->id,
        'name' => "Midterm Assignment {$suffix}",
        'allowsubmissionsfromdate' => $now - DAYSECS,
        'duedate' => $origassigndue,
        'cutoffdate' => $origassigncutoff,
    ]);
    $assigninfo1 = (object) ['coursemodule' => (int) $assignrec1->cmid, 'instance' => (int) $assignrec1->id];

    $quizrec1 = $generator->create_module('quiz', [
        'course' => $course1->id,
        'name' => "Midterm Quiz {$suffix}",
        'timeopen' => $origquizopen,
        'timeclose' => $origquizclose,
        'timelimit' => 1800,
    ]);
    $quizinfo1 = (object) ['coursemodule' => (int) $quizrec1->cmid, 'instance' => (int) $quizrec1->id];

    $assignrec2 = $generator->create_module('assign', [
        'course' => $course2->id,
        'name' => "Other Course Assign {$suffix}",
        'allowsubmissionsfromdate' => $now - DAYSECS,
        'duedate' => $origassigndue,
    ]);
    $assigninfo2 = (object) ['coursemodule' => (int) $assignrec2->cmid, 'instance' => (int) $assignrec2->id];

    $activities = extension_manager::get_course_activities($course1->id, $student1->id);
    de_assert(isset($activities[$assigninfo1->coursemodule]), 'Discovered course1 assignment activity');
    de_assert(isset($activities[$quizinfo1->coursemodule]), 'Discovered course1 quiz activity');
    de_assert(!isset($activities[$assigninfo2->coursemodule]), 'Excluded course2 activity from course1 list');

    // 3. Authorization & validation checks.
    de_assert_throws(function() use ($course1, $outsider, $assigninfo1, $origassigndue) {
        extension_manager::create_request($course1->id, $outsider->id, $assigninfo1->coursemodule, $origassigndue + DAYSECS, 'Please');
    }, 'error_not_enrolled', 'Reject non-enrolled outsider student request');

    de_assert_throws(function() use ($course1, $student1, $assigninfo2, $origassigndue) {
        extension_manager::create_request($course1->id, $student1->id, $assigninfo2->coursemodule, $origassigndue + DAYSECS, 'Wrong course');
    }, 'error_invalid_activity', 'Reject cross-course module ID');

    de_assert_throws(function() use ($course1, $student1, $assigninfo1, $origassigndue) {
        extension_manager::create_request($course1->id, $student1->id, $assigninfo1->coursemodule, $origassigndue - 3600, 'Earlier date');
    }, 'error_deadline_not_extended', 'Reject requested deadline <= original deadline');

    de_assert_throws(function() use ($course1, $student1, $assigninfo1, $origassigndue) {
        extension_manager::create_request($course1->id, $student1->id, $assigninfo1->coursemodule, $origassigndue + DAYSECS, '   ');
    }, 'error_empty_reason', 'Reject empty reason');

    // 4. Student submits Assignment extension request with File API attachment.
    \core\session\manager::set_user($student1);
    $draftitemid = file_get_unused_draft_itemid();
    $usercontext = context_user::instance($student1->id);
    $fs = get_file_storage();
    $fs->create_file_from_string([
        'contextid' => $usercontext->id,
        'component' => 'user',
        'filearea' => 'draft',
        'itemid' => $draftitemid,
        'filepath' => '/',
        'filename' => 'medical_certificate.pdf',
    ], '%PDF-1.4 mock evidence content');

    $requestedassigndue = $origassigndue + 4 * DAYSECS;
    $reqassign = extension_manager::create_request(
        $course1->id,
        $student1->id,
        $assigninfo1->coursemodule,
        $requestedassigndue,
        'Medical emergency documented in attachment.',
        $draftitemid
    );

    de_assert($reqassign->id > 0 && $reqassign->status === extension_manager::STATUS_PENDING, 'Created pending assign request');
    de_assert((int) $reqassign->attachment_itemid === (int) $reqassign->id, 'Saved File API attachment itemid');
    de_assert(extension_manager::count_pending_requests($course1->id) === 1, 'Pending count incremented to 1');

    $enriched = extension_manager::get_request($reqassign->id);
    de_assert($enriched->hasattachments && $enriched->attachments[0]['filename'] === 'medical_certificate.pdf', 'Enriched attachment metadata returned');

    // Verify teacher received notification.
    $teachernotif = $DB->count_records_select(
        'notifications',
        'useridto = :uid AND component = :comp AND eventtype = :etype',
        ['uid' => $teacher->id, 'comp' => 'local_deadline_extension', 'etype' => 'extension_requested']
    );
    de_assert($teachernotif >= 1, 'Teacher received extension_requested notification');

    // Duplicate pending request check.
    de_assert_throws(function() use ($course1, $student1, $assigninfo1, $requestedassigndue) {
        extension_manager::create_request($course1->id, $student1->id, $assigninfo1->coursemodule, $requestedassigndue + DAYSECS, 'Duplicate');
    }, 'error_duplicate_pending', 'Reject duplicate pending request for same activity');

    // Student cannot approve/review requests.
    de_assert_throws(function() use ($reqassign, $student1) {
        extension_manager::review_request($reqassign->id, $student1->id, 'approve');
    }, required_capability_exception::class, 'Block student from reviewing requests');

    // 5. Teacher approves Assignment request with custom adjusted deadline (beyond cutoffdate).
    \core\session\manager::set_user($teacher);
    $approvedassigndue = $origassigndue + 5 * DAYSECS;
    $updatedassign = extension_manager::review_request(
        $reqassign->id,
        $teacher->id,
        'approve',
        $approvedassigndue,
        'Approved for 5 extra days.'
    );

    de_assert($updatedassign->status === extension_manager::STATUS_APPROVED, 'Assign request status set to approved');
    de_assert((int) $updatedassign->approved_deadline === $approvedassigndue, 'Adjusted approved_deadline stored');
    de_assert(!empty($updatedassign->overrideid), 'Assign overrideid recorded');

    $assignoverride = $DB->get_record('assign_overrides', ['id' => $updatedassign->overrideid]);
    de_assert(
        $assignoverride && (int) $assignoverride->userid === (int) $student1->id
        && (int) $assignoverride->duedate === $approvedassigndue
        && (int) $assignoverride->cutoffdate === $approvedassigndue,
        'assign_overrides row created with extended duedate and cutoffdate'
    );

    $assignevent = $DB->get_record('event', [
        'modulename' => 'assign',
        'instance' => $assigninfo1->instance,
        'userid' => $student1->id,
    ]);
    de_assert($assignevent && (int) $assignevent->timestart === $approvedassigndue, 'Calendar event updated for assign user override');

    // Prevent re-reviewing already reviewed request.
    de_assert_throws(function() use ($reqassign, $teacher) {
        extension_manager::review_request($reqassign->id, $teacher->id, 'reject', null, 'Changed mind');
    }, 'error_already_reviewed', 'Reject re-reviewing already reviewed request');

    // 6. Student submits Quiz request -> Teacher approves -> verify quiz_overrides via override_manager.
    \core\session\manager::set_user($student1);
    $requestedquizclose = $origquizclose + 3 * DAYSECS;
    $reqquiz = extension_manager::create_request(
        $course1->id,
        $student1->id,
        $quizinfo1->coursemodule,
        $requestedquizclose,
        'Hospital appointment overlaps quiz window.'
    );

    \core\session\manager::set_user($teacher);
    $updatedquiz = extension_manager::review_request(
        $reqquiz->id,
        $teacher->id,
        'approve',
        $requestedquizclose,
        'Quiz window extended.'
    );
    de_assert($updatedquiz->status === extension_manager::STATUS_APPROVED && !empty($updatedquiz->overrideid), 'Quiz request approved with overrideid');

    $quizoverride = $DB->get_record('quiz_overrides', ['id' => $updatedquiz->overrideid]);
    de_assert(
        $quizoverride && (int) $quizoverride->userid === (int) $student1->id
        && (int) $quizoverride->timeclose === $requestedquizclose,
        'quiz_overrides row created with extended timeclose'
    );

    $quizevent = $DB->get_record('event', [
        'modulename' => 'quiz',
        'instance' => $quizinfo1->instance,
        'userid' => $student1->id,
        'eventtype' => 'close',
    ]);
    de_assert($quizevent && (int) $quizevent->timestart === $requestedquizclose, 'Calendar event updated for quiz user override');

    // 7. Student 2 submits Quiz request -> Teacher rejects -> verify no override created.
    \core\session\manager::set_user($student2);
    $reqreject = extension_manager::create_request(
        $course1->id,
        $student2->id,
        $quizinfo1->coursemodule,
        $origquizclose + 2 * DAYSECS,
        'Forgot about the quiz.'
    );

    \core\session\manager::set_user($teacher);
    $rejected = extension_manager::review_request(
        $reqreject->id,
        $teacher->id,
        'reject',
        null,
        'Please attach valid documentation.'
    );
    de_assert($rejected->status === extension_manager::STATUS_REJECTED && empty($rejected->overrideid), 'Rejected request has status=rejected and no overrideid');
    de_assert(!$DB->record_exists('quiz_overrides', ['quiz' => $quizinfo1->instance, 'userid' => $student2->id]), 'No quiz_overrides created on rejection');

    $studentnotifs = $DB->count_records_select(
        'notifications',
        'useridto = :uid AND component = :comp AND eventtype = :etype',
        ['uid' => $student1->id, 'comp' => 'local_deadline_extension', 'etype' => 'extension_decision']
    );
    de_assert($studentnotifs >= 2, 'Student1 received extension_decision notifications');

    // 8. Course deletion cleanup observer check.
    \core\session\manager::set_user($admin);
    $coursecontext1 = context_course::instance($course1->id);
    delete_course($course1, false);
    $createdcourses = array_filter($createdcourses, fn($c) => (int) $c->id !== (int) $course1->id);

    $remaining = $DB->count_records('local_deadline_extension', ['courseid' => $course1->id]);
    $remainingfiles = $fs->get_area_files($coursecontext1->id, 'local_deadline_extension', 'attachment', false, 'id', false);
    de_assert($remaining === 0 && empty($remainingfiles), 'Course deletion observer cleaned up extension rows and File API files');

} catch (\Throwable $e) {
    $failed++;
    echo "[ERROR] Unhandled exception: " . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    if ($DB->is_transaction_started()) {
        $DB->force_transaction_rollback();
    }
} finally {
    \core\session\manager::set_user(get_admin());
    foreach ($createdcourses as $c) {
        try {
            delete_course($c, false);
        } catch (\Throwable $ignore) {
        }
    }
    foreach ($createdusers as $u) {
        try {
            delete_user($u);
        } catch (\Throwable $ignore) {
        }
    }
}

echo "\n=== Summary: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
