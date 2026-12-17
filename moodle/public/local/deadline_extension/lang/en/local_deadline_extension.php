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
 * English language strings for local_deadline_extension.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Deadline Extension';
$string['deadline_extension:request'] = 'Request a deadline extension';
$string['deadline_extension:viewown'] = 'View own deadline extension requests';
$string['deadline_extension:review'] = 'Review and approve deadline extension requests';

// Navigation & buttons.
$string['nav_request'] = 'Request Extension';
$string['nav_myrequests'] = 'My Extension Requests';
$string['nav_manage'] = 'Extension Requests';
$string['nav_manage_count'] = 'Extension Requests ({$a})';
$string['actionbar_title'] = 'Deadline Extension';
$string['actionbar_student_hint'] = 'Need extra time for an assignment or quiz? Submit an extension request with supporting evidence.';
$string['actionbar_teacher_hint'] = 'Review student deadline extension requests and apply Moodle activity overrides automatically.';
$string['actionbar_pending_badge'] = '{$a} pending';
$string['dashboard_pending_single'] = '1 pending extension';
$string['dashboard_pending_plural'] = '{$a} pending extensions';
$string['dashboard_summary_title'] = 'Pending deadline extensions:';
$string['btn_request_extension'] = 'Request Deadline Extension';
$string['btn_my_requests'] = 'My Extension Requests';
$string['btn_review_requests'] = 'Review Extension Requests';
$string['btn_back_to_course'] = 'Back to Course';
$string['btn_back_to_queue'] = 'Back to Approval Queue';

// Pages & headings.
$string['page_request_title'] = 'Request Deadline Extension';
$string['page_myrequests_title'] = 'My Extension Requests';
$string['page_manage_title'] = 'Deadline Extension Requests';
$string['page_review_title'] = 'Review Extension Request';

// Request form.
$string['field_activity'] = 'Activity (Assignment or Quiz)';
$string['field_current_deadline'] = 'Current Deadline';
$string['field_requested_deadline'] = 'Requested New Deadline';
$string['field_approved_deadline'] = 'Approved New Deadline';
$string['field_reason'] = 'Reason for Extension';
$string['field_reason_help'] = 'Explain clearly why you need an extension (e.g., medical issue, schedule conflict).';
$string['field_attachment'] = 'Supporting Evidence (PDF or Image)';
$string['field_attachment_help'] = 'Optional supporting document (PDF, PNG, JPG, JPEG, WEBP, or GIF, up to 10 MB).';
$string['field_decision'] = 'Decision';
$string['field_review_note'] = 'Reviewer Note';
$string['field_review_note_help'] = 'Optional feedback or conditions communicated to the student.';
$string['submit_request'] = 'Submit Extension Request';
$string['submit_review'] = 'Save Decision';
$string['decision_approve'] = 'Approve (create/update Moodle user override)';
$string['decision_reject'] = 'Reject request';

// Table & status labels.
$string['col_student'] = 'Student';
$string['col_activity'] = 'Activity';
$string['col_type'] = 'Type';
$string['col_original_deadline'] = 'Original Deadline';
$string['col_requested_deadline'] = 'Requested Deadline';
$string['col_final_deadline'] = 'Granted Deadline';
$string['col_reason'] = 'Reason';
$string['col_evidence'] = 'Evidence';
$string['col_status'] = 'Status';
$string['col_reviewer'] = 'Reviewed By';
$string['col_review_note'] = 'Reviewer Note';
$string['col_submitted'] = 'Submitted';
$string['col_actions'] = 'Actions';

$string['status_all'] = 'All';
$string['status_pending'] = 'Pending';
$string['status_approved'] = 'Approved';
$string['status_rejected'] = 'Rejected';
$string['type_assign'] = 'Assignment';
$string['type_quiz'] = 'Quiz';
$string['no_deadline'] = 'No due date set';
$string['no_attachment'] = 'None';
$string['no_activities'] = 'There are no assignments or quizzes with an eligible deadline in this course.';
$string['no_requests_student'] = 'You have not submitted any deadline extension requests in this course yet.';
$string['no_requests_teacher'] = 'No deadline extension requests found for the selected filter.';
$string['action_review'] = 'Review';
$string['action_view_override'] = 'View';
$string['summary_pending'] = 'Pending Review';
$string['summary_approved'] = 'Approved';
$string['summary_rejected'] = 'Rejected';
$string['summary_total'] = 'Total Requests';
$string['kpi_total_sub'] = 'All extension requests in course';
$string['kpi_pending_sub'] = 'Awaiting lecturer decision';
$string['kpi_approved_sub'] = 'Overrides synced to Moodle';
$string['kpi_rejected_sub'] = 'Declined with reviewer note';
$string['kpi_student_total_sub'] = 'Submitted in this course';
$string['kpi_student_pending_sub'] = 'Currently under review';
$string['kpi_student_approved_sub'] = 'Personal deadline extended';
$string['kpi_student_rejected_sub'] = 'See reviewer feedback below';
$string['filter_by_status'] = 'Filter by Status';
$string['queue_card_title'] = 'Extension Requests Roster';
$string['student_card_title'] = 'My Extension Requests & Decisions';
$string['student_record_badge'] = 'Student Record';
$string['search_placeholder'] = 'Search student or activity...';
$string['action_needed_badge'] = 'Action Needed';

// Feedback & validation errors.
$string['msg_request_submitted'] = 'Your deadline extension request has been submitted and is pending lecturer review.';
$string['msg_request_approved'] = 'Extension request approved. User override (#{$a->overrideid}) applied until {$a->deadline}.';
$string['msg_request_rejected'] = 'Extension request has been rejected and the student has been notified.';
$string['error_invalid_activity'] = 'The selected activity does not belong to this course or is not supported.';
$string['error_deadline_not_extended'] = 'The requested deadline must be strictly later than the current deadline ({$a}).';
$string['error_deadline_before_open'] = 'The new deadline must be later than the activity opening date ({$a}).';
$string['error_duplicate_pending'] = 'You already have a pending extension request for this activity.';
$string['error_empty_reason'] = 'Please provide a reason for your extension request.';
$string['error_already_reviewed'] = 'This extension request has already been reviewed.';
$string['error_invalid_decision'] = 'Invalid review decision specified.';
$string['error_request_not_found'] = 'Deadline extension request could not be found.';
$string['error_not_enrolled'] = 'You must be enrolled in this course to request a deadline extension.';

// Notifications / Emails.
$string['messageprovider:extension_requested'] = 'New deadline extension request submitted';
$string['messageprovider:extension_decision'] = 'Deadline extension request decision';
$string['notif_requested_subject'] = '[{$a->course}] New deadline extension request: {$a->activity}';
$string['notif_requested_body'] = "Hello {$a->teacher},\n\n{$a->student} has requested a deadline extension in {$a->course}.\n\nActivity: {$a->activity} ({$a->moduletype})\nCurrent deadline: {$a->original}\nRequested deadline: {$a->requested}\nReason: {$a->reason}\n\nReview the request here: {$a->url}\n";
$string['notif_approved_subject'] = '[{$a->course}] Deadline extension APPROVED: {$a->activity}';
$string['notif_approved_body'] = "Hello {$a->student},\n\nYour deadline extension request for \"{$a->activity}\" in {$a->course} has been APPROVED by {$a->reviewer}.\n\nOriginal deadline: {$a->original}\nNew personal deadline: {$a->approved}\nReviewer note: {$a->note}\n\nYour activity override has been updated in Moodle.\nView your requests: {$a->url}\n";
$string['notif_rejected_subject'] = '[{$a->course}] Deadline extension REJECTED: {$a->activity}';
$string['notif_rejected_body'] = "Hello {$a->student},\n\nYour deadline extension request for \"{$a->activity}\" in {$a->course} has been REJECTED by {$a->reviewer}.\n\nOriginal deadline: {$a->original}\nRequested deadline: {$a->requested}\nReviewer note: {$a->note}\n\nView your requests: {$a->url}\n";
$string['notif_small_requested'] = '{$a->student} requested an extension for {$a->activity}';
$string['notif_small_approved'] = 'Extension approved for {$a->activity} until {$a->approved}';
$string['notif_small_rejected'] = 'Extension rejected for {$a->activity}';

// Privacy API.
$string['privacy:metadata:local_deadline_extension'] = 'Stores student deadline extension requests, reasons, and lecturer review decisions.';
$string['privacy:metadata:local_deadline_extension:userid'] = 'The ID of the student requesting the extension.';
$string['privacy:metadata:local_deadline_extension:courseid'] = 'The ID of the course containing the activity.';
$string['privacy:metadata:local_deadline_extension:moduletype'] = 'The module type (assign or quiz).';
$string['privacy:metadata:local_deadline_extension:instanceid'] = 'The ID of the assignment or quiz instance.';
$string['privacy:metadata:local_deadline_extension:requested_deadline'] = 'The new deadline timestamp requested by the student.';
$string['privacy:metadata:local_deadline_extension:approved_deadline'] = 'The final deadline timestamp granted by the lecturer.';
$string['privacy:metadata:local_deadline_extension:reason'] = 'The explanation submitted by the student.';
$string['privacy:metadata:local_deadline_extension:status'] = 'The current approval status of the request.';
$string['privacy:metadata:local_deadline_extension:reviewed_by'] = 'The ID of the teacher who reviewed the request.';
$string['privacy:metadata:local_deadline_extension:review_note'] = 'The note left by the reviewing teacher.';
$string['privacy:metadata:local_deadline_extension:timecreated'] = 'The time the request was created.';
$string['privacy:metadata:core_files'] = 'Stores optional supporting evidence files uploaded by students.';
$string['privacy:metadata:core_message'] = 'Sends in-app notifications and emails when requests are submitted or reviewed.';
