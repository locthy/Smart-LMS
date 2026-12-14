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

namespace local_deadline_extension;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/filelib.php');

/**
 * Core business logic for deadline extension requests, File API evidence,
 * Moodle 5.2 assign/quiz user overrides, and notifications.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class extension_manager {
    /** @var string Pending status. */
    public const STATUS_PENDING = 'pending';

    /** @var string Approved status. */
    public const STATUS_APPROVED = 'approved';

    /** @var string Rejected status. */
    public const STATUS_REJECTED = 'rejected';

    /** @var string Supported module types. */
    public const SUPPORTED_MODULES = ['assign', 'quiz'];

    /** @var string File area for student supporting evidence. */
    public const FILEAREA_ATTACHMENT = 'attachment';

    /**
     * Filemanager / File API options for supporting evidence uploads.
     *
     * @param \stdClass $course
     * @return array
     */
    public static function get_file_options(\stdClass $course): array {
        global $CFG;

        $maxbytes = get_max_upload_file_size($CFG->maxbytes, $course->maxbytes ?? 0, 10485760);
        return [
            'subdirs' => 0,
            'maxbytes' => $maxbytes,
            'areamaxbytes' => $maxbytes * 3,
            'maxfiles' => 3,
            'accepted_types' => ['.pdf', '.png', '.jpg', '.jpeg', '.webp', '.gif'],
        ];
    }

    /**
     * List visible assign and quiz activities in a course with effective deadlines for a user.
     *
     * @param int $courseid Course ID.
     * @param int $userid User ID (0 skips user-specific override/visibility filtering).
     * @return array Keyed by cmid.
     */
    public static function get_course_activities(int $courseid, int $userid = 0): array {
        global $DB;

        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course, $userid > 0 ? $userid : 0);

        $assignids = [];
        $quizids = [];
        $cms = [];

        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->deletioninprogress || !in_array($cm->modname, self::SUPPORTED_MODULES, true)) {
                continue;
            }
            if ($userid > 0 && !$cm->uservisible) {
                continue;
            }
            $cms[$cm->id] = $cm;
            if ($cm->modname === 'assign') {
                $assignids[] = (int) $cm->instance;
            } else if ($cm->modname === 'quiz') {
                $quizids[] = (int) $cm->instance;
            }
        }

        if (empty($cms)) {
            return [];
        }

        $assigns = $assignids ? $DB->get_records_list('assign', 'id', $assignids, '', 'id, name, allowsubmissionsfromdate, duedate, cutoffdate') : [];
        $quizzes = $quizids ? $DB->get_records_list('quiz', 'id', $quizids, '', 'id, name, timeopen, timeclose') : [];

        $assignoverrides = [];
        $quizoverrides = [];
        if ($userid > 0) {
            if ($assignids) {
                [$insql, $inparams] = $DB->get_in_or_equal($assignids, SQL_PARAMS_NAMED);
                $inparams['userid'] = $userid;
                $rows = $DB->get_records_select('assign_overrides', "assignid {$insql} AND userid = :userid", $inparams);
                foreach ($rows as $row) {
                    $assignoverrides[$row->assignid] = $row;
                }
            }
            if ($quizids) {
                [$insql, $inparams] = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED);
                $inparams['userid'] = $userid;
                $rows = $DB->get_records_select('quiz_overrides', "quiz {$insql} AND userid = :userid", $inparams);
                foreach ($rows as $row) {
                    $quizoverrides[$row->quiz] = $row;
                }
            }
        }

        $activities = [];
        foreach ($cms as $cm) {
            if ($cm->modname === 'assign' && isset($assigns[$cm->instance])) {
                $inst = $assigns[$cm->instance];
                $ov = $assignoverrides[$cm->instance] ?? null;
                $duedate = $ov && !is_null($ov->duedate) ? (int) $ov->duedate : (int) $inst->duedate;
                if ($duedate === 0 && !empty($inst->cutoffdate)) {
                    $duedate = (int) $inst->cutoffdate;
                }
                $opendate = $ov && !is_null($ov->allowsubmissionsfromdate)
                    ? (int) $ov->allowsubmissionsfromdate
                    : (int) $inst->allowsubmissionsfromdate;
                $activities[$cm->id] = (object) [
                    'cmid' => (int) $cm->id,
                    'moduletype' => 'assign',
                    'instanceid' => (int) $cm->instance,
                    'name' => format_string($inst->name, true, ['context' => $cm->context]),
                    'opendate' => $opendate,
                    'deadline' => $duedate,
                ];
            } else if ($cm->modname === 'quiz' && isset($quizzes[$cm->instance])) {
                $inst = $quizzes[$cm->instance];
                $ov = $quizoverrides[$cm->instance] ?? null;
                $timeclose = $ov && !is_null($ov->timeclose) ? (int) $ov->timeclose : (int) $inst->timeclose;
                $timeopen = $ov && !is_null($ov->timeopen) ? (int) $ov->timeopen : (int) $inst->timeopen;
                $activities[$cm->id] = (object) [
                    'cmid' => (int) $cm->id,
                    'moduletype' => 'quiz',
                    'instanceid' => (int) $cm->instance,
                    'name' => format_string($inst->name, true, ['context' => $cm->context]),
                    'opendate' => $timeopen,
                    'deadline' => $timeclose,
                ];
            }
        }

        return $activities;
    }

    /**
     * Resolve activity metadata for a specific course module ID.
     *
     * @param int $courseid Course ID.
     * @param int $cmid Course module ID.
     * @param int $userid Optional user ID for effective override lookup.
     * @return \stdClass
     */
    public static function get_activity_info(int $courseid, int $cmid, int $userid = 0): \stdClass {
        $cm = get_coursemodule_from_id('', $cmid, $courseid, false, IGNORE_MISSING);
        if (!$cm || !in_array($cm->modname, self::SUPPORTED_MODULES, true)) {
            throw new \moodle_exception('error_invalid_activity', 'local_deadline_extension');
        }
        $activities = self::get_course_activities($courseid, $userid);
        if (!isset($activities[$cmid])) {
            throw new \moodle_exception('error_invalid_activity', 'local_deadline_extension');
        }
        return $activities[$cmid];
    }

    /**
     * Check whether a student already has an active pending request for a module.
     *
     * @param int $courseid
     * @param int $userid
     * @param string $moduletype
     * @param int $instanceid
     * @return bool
     */
    public static function has_pending_request(int $courseid, int $userid, string $moduletype, int $instanceid): bool {
        global $DB;

        return $DB->record_exists('local_deadline_extension', [
            'courseid' => $courseid,
            'userid' => $userid,
            'moduletype' => $moduletype,
            'instanceid' => $instanceid,
            'status' => self::STATUS_PENDING,
        ]);
    }

    /**
     * Validate a requested or approved deadline timestamp against activity constraints.
     *
     * @param int $newdeadline
     * @param int $originaldeadline
     * @param int $opendate
     */
    public static function validate_deadline(int $newdeadline, int $originaldeadline, int $opendate = 0): void {
        if ($originaldeadline > 0 && $newdeadline <= $originaldeadline) {
            throw new \moodle_exception('error_deadline_not_extended', 'local_deadline_extension', '', userdate($originaldeadline));
        }
        if ($originaldeadline === 0 && $newdeadline <= time()) {
            throw new \moodle_exception('error_deadline_not_extended', 'local_deadline_extension', '', userdate(time()));
        }
        if ($opendate > 0 && $newdeadline <= $opendate) {
            throw new \moodle_exception('error_deadline_before_open', 'local_deadline_extension', '', userdate($opendate));
        }
    }

    /**
     * Submit a new student deadline extension request and notify course teachers.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $cmid
     * @param int $requesteddeadline
     * @param string $reason
     * @param int $draftitemid
     * @return \stdClass Created request record.
     */
    public static function create_request(
        int $courseid,
        int $userid,
        int $cmid,
        int $requesteddeadline,
        string $reason,
        int $draftitemid = 0
    ): \stdClass {
        global $DB;

        $course = get_course($courseid);
        $coursecontext = \context_course::instance($courseid);

        if (!is_enrolled($coursecontext, $userid, 'local/deadline_extension:request', true)) {
            throw new \moodle_exception('error_not_enrolled', 'local_deadline_extension');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw new \moodle_exception('error_empty_reason', 'local_deadline_extension');
        }

        $activity = self::get_activity_info($courseid, $cmid, $userid);
        self::validate_deadline($requesteddeadline, (int) $activity->deadline, (int) $activity->opendate);

        if (self::has_pending_request($courseid, $userid, $activity->moduletype, $activity->instanceid)) {
            throw new \moodle_exception('error_duplicate_pending', 'local_deadline_extension');
        }

        $now = time();
        $record = (object) [
            'userid' => $userid,
            'courseid' => $courseid,
            'cmid' => $activity->cmid,
            'moduletype' => $activity->moduletype,
            'instanceid' => $activity->instanceid,
            'original_deadline' => (int) $activity->deadline,
            'requested_deadline' => $requesteddeadline,
            'approved_deadline' => null,
            'reason' => $reason,
            'attachment_itemid' => 0,
            'status' => self::STATUS_PENDING,
            'reviewed_by' => null,
            'review_note' => null,
            'overrideid' => null,
            'timecreated' => $now,
            'timemodified' => $now,
            'timereviewed' => null,
        ];

        $record->id = $DB->insert_record('local_deadline_extension', $record);

        if ($draftitemid > 0) {
            file_save_draft_area_files(
                $draftitemid,
                $coursecontext->id,
                'local_deadline_extension',
                self::FILEAREA_ATTACHMENT,
                $record->id,
                self::get_file_options($course)
            );
            $fs = get_file_storage();
            $files = $fs->get_area_files(
                $coursecontext->id,
                'local_deadline_extension',
                self::FILEAREA_ATTACHMENT,
                $record->id,
                'id',
                false
            );
            if (!empty($files)) {
                $record->attachment_itemid = $record->id;
                $DB->set_field('local_deadline_extension', 'attachment_itemid', $record->id, ['id' => $record->id]);
            }
        }

        self::notify_teachers_on_request($record, $course, $coursecontext, $activity->name);

        return $record;
    }

    /**
     * Review a pending request: either approve (creating/updating Moodle override) or reject.
     *
     * @param int $requestid
     * @param int $reviewerid
     * @param string $decision 'approve' or 'reject'
     * @param int|null $approveddeadline Optional adjusted deadline when approving.
     * @param string $note Optional reviewer note.
     * @return \stdClass Updated request record.
     */
    public static function review_request(
        int $requestid,
        int $reviewerid,
        string $decision,
        ?int $approveddeadline = null,
        string $note = ''
    ): \stdClass {
        global $DB;

        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new \moodle_exception('error_invalid_decision', 'local_deadline_extension');
        }

        $record = $DB->get_record('local_deadline_extension', ['id' => $requestid], '*', MUST_EXIST);
        if ($record->status !== self::STATUS_PENDING) {
            throw new \moodle_exception('error_already_reviewed', 'local_deadline_extension');
        }

        $course = get_course($record->courseid);
        $coursecontext = \context_course::instance($record->courseid);
        require_capability('local/deadline_extension:review', $coursecontext, $reviewerid);

        $note = trim($note);
        $now = time();

        if ($decision === 'approve') {
            $finaldeadline = $approveddeadline ?? (int) $record->requested_deadline;
            $opendate = self::get_activity_opendate($record->moduletype, (int) $record->instanceid, (int) $record->userid);
            self::validate_deadline($finaldeadline, (int) $record->original_deadline, $opendate);

            $overrideid = self::apply_core_override($record, $finaldeadline, $note);

            $record->status = self::STATUS_APPROVED;
            $record->approved_deadline = $finaldeadline;
            $record->overrideid = $overrideid;
        } else {
            $record->status = self::STATUS_REJECTED;
            $record->approved_deadline = null;
            $record->overrideid = null;
        }

        $record->reviewed_by = $reviewerid;
        $record->review_note = $note;
        $record->timereviewed = $now;
        $record->timemodified = $now;

        $DB->update_record('local_deadline_extension', $record);

        $activityname = self::get_activity_name($record->moduletype, (int) $record->instanceid);
        self::notify_student_on_decision($record, $course, $activityname, $reviewerid);

        return $record;
    }

    /**
     * Apply or update a Moodle 5.2 user override in assign_overrides or quiz_overrides.
     *
     * @param \stdClass $record Extension request record.
     * @param int $newdeadline Approved deadline timestamp.
     * @param string $note Optional reviewer note stored in override reason.
     * @return int Override ID in assign_overrides or quiz_overrides.
     */
    protected static function apply_core_override(\stdClass $record, int $newdeadline, string $note = ''): int {
        $reason = $note !== '' ? $note : get_string('pluginname', 'local_deadline_extension');

        if ($record->moduletype === 'assign') {
            return self::apply_assign_override($record, $newdeadline, $reason);
        }
        if ($record->moduletype === 'quiz') {
            return self::apply_quiz_override($record, $newdeadline, $reason);
        }

        throw new \moodle_exception('error_invalid_activity', 'local_deadline_extension');
    }

    /**
     * Create or update a user override for mod_assign using Moodle 5.2 assign conventions.
     *
     * @param \stdClass $record
     * @param int $newdeadline
     * @param string $reason
     * @return int assign_overrides.id
     */
    protected static function apply_assign_override(\stdClass $record, int $newdeadline, string $reason): int {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/assign/lib.php');
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        [$course, $cm] = get_course_and_cm_from_instance((int) $record->instanceid, 'assign', (int) $record->courseid);
        $modcontext = \context_module::instance($cm->id);
        $assign = new \assign($modcontext, $cm, $course);
        $assigninstance = $assign->get_instance();

        $existing = $DB->get_record('assign_overrides', [
            'assignid' => $assigninstance->id,
            'userid' => $record->userid,
        ]);

        $override = new \stdClass();
        $override->assignid = $assigninstance->id;
        $override->userid = (int) $record->userid;
        $override->groupid = null;
        $override->duedate = $newdeadline;
        $override->allowsubmissionsfromdate = $existing ? $existing->allowsubmissionsfromdate : null;
        $override->timelimit = $existing ? $existing->timelimit : null;
        $override->reason = $reason;
        $override->reasonformat = FORMAT_PLAIN;

        // Extend cutoffdate if the activity or existing override enforces an earlier cutoff.
        $cutoff = $existing && !is_null($existing->cutoffdate)
            ? (int) $existing->cutoffdate
            : (int) $assigninstance->cutoffdate;
        if ($cutoff > 0 && $cutoff < $newdeadline) {
            $override->cutoffdate = $newdeadline;
        } else {
            $override->cutoffdate = $existing ? $existing->cutoffdate : null;
        }

        $params = [
            'context' => $modcontext,
            'relateduserid' => (int) $record->userid,
            'other' => ['assignid' => $assigninstance->id],
        ];

        if ($existing) {
            $override->id = $existing->id;
            $DB->update_record('assign_overrides', $override);
            $overrideid = (int) $existing->id;
            $params['objectid'] = $overrideid;
            $event = \mod_assign\event\user_override_updated::create($params);
        } else {
            $overrideid = (int) $DB->insert_record('assign_overrides', $override);
            $override->id = $overrideid;
            $params['objectid'] = $overrideid;
            $event = \mod_assign\event\user_override_created::create($params);
        }

        \cache::make('mod_assign', 'overrides')->delete("{$assigninstance->id}_u_{$record->userid}");
        $event->trigger();
        assign_update_events($assign, $override);

        return $overrideid;
    }

    /**
     * Create or update a user override for mod_quiz using Moodle 5.2 override_manager.
     *
     * @param \stdClass $record
     * @param int $newdeadline
     * @param string $reason
     * @return int quiz_overrides.id
     */
    protected static function apply_quiz_override(\stdClass $record, int $newdeadline, string $reason): int {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        [$course, $cm] = get_course_and_cm_from_instance((int) $record->instanceid, 'quiz', (int) $record->courseid);
        $modcontext = \context_module::instance($cm->id);
        $quiz = $DB->get_record('quiz', ['id' => $record->instanceid], '*', MUST_EXIST);
        $quiz->cmid = $cm->id;

        $manager = new \mod_quiz\local\override_manager($quiz, $modcontext);
        $existing = $DB->get_record('quiz_overrides', [
            'quiz' => $quiz->id,
            'userid' => $record->userid,
        ]);

        $overridedata = [
            'quiz' => $quiz->id,
            'userid' => (int) $record->userid,
            'timeclose' => $newdeadline,
            'reason' => $reason,
            'reasonformat' => FORMAT_PLAIN,
        ];

        if ($existing) {
            $overridedata['id'] = $existing->id;
            foreach (['timeopen', 'timelimit', 'attempts', 'password'] as $field) {
                if (!is_null($existing->$field)) {
                    $overridedata[$field] = $existing->$field;
                }
            }
        }

        return (int) $manager->save_override($overridedata);
    }

    /**
     * Get activity open timestamp including existing user override if present.
     *
     * @param string $moduletype
     * @param int $instanceid
     * @param int $userid
     * @return int
     */
    protected static function get_activity_opendate(string $moduletype, int $instanceid, int $userid): int {
        global $DB;

        if ($moduletype === 'assign') {
            $inst = $DB->get_record('assign', ['id' => $instanceid], 'id, allowsubmissionsfromdate');
            $ov = $DB->get_record('assign_overrides', ['assignid' => $instanceid, 'userid' => $userid], 'id, allowsubmissionsfromdate');
            if ($ov && !is_null($ov->allowsubmissionsfromdate)) {
                return (int) $ov->allowsubmissionsfromdate;
            }
            return $inst ? (int) $inst->allowsubmissionsfromdate : 0;
        }
        if ($moduletype === 'quiz') {
            $inst = $DB->get_record('quiz', ['id' => $instanceid], 'id, timeopen');
            $ov = $DB->get_record('quiz_overrides', ['quiz' => $instanceid, 'userid' => $userid], 'id, timeopen');
            if ($ov && !is_null($ov->timeopen)) {
                return (int) $ov->timeopen;
            }
            return $inst ? (int) $inst->timeopen : 0;
        }
        return 0;
    }

    /**
     * Resolve display name of an assign or quiz instance.
     *
     * @param string $moduletype
     * @param int $instanceid
     * @return string
     */
    public static function get_activity_name(string $moduletype, int $instanceid): string {
        global $DB;

        if ($moduletype === 'assign') {
            $name = $DB->get_field('assign', 'name', ['id' => $instanceid]);
            return $name !== false ? format_string($name) : ('Assignment #' . $instanceid);
        }
        if ($moduletype === 'quiz') {
            $name = $DB->get_field('quiz', 'name', ['id' => $instanceid]);
            return $name !== false ? format_string($name) : ('Quiz #' . $instanceid);
        }
        return $moduletype . ' #' . $instanceid;
    }

    /**
     * Retrieve a single request enriched with user, activity, and attachment data.
     *
     * @param int $requestid
     * @return \stdClass
     */
    public static function get_request(int $requestid): \stdClass {
        global $DB;

        $record = $DB->get_record('local_deadline_extension', ['id' => $requestid]);
        if (!$record) {
            throw new \moodle_exception('error_request_not_found', 'local_deadline_extension');
        }

        $enriched = self::enrich_requests([$record], (int) $record->courseid);
        return reset($enriched);
    }

    /**
     * List requests submitted by a specific student in a course.
     *
     * @param int $courseid
     * @param int $userid
     * @return array
     */
    public static function get_student_requests(int $courseid, int $userid): array {
        global $DB;

        $records = $DB->get_records(
            'local_deadline_extension',
            ['courseid' => $courseid, 'userid' => $userid],
            'timecreated DESC, id DESC'
        );
        return self::enrich_requests($records, $courseid);
    }

    /**
     * List all requests in a course, optionally filtered by status.
     *
     * @param int $courseid
     * @param string $status Empty for all, or pending/approved/rejected.
     * @return array
     */
    public static function get_course_requests(int $courseid, string $status = ''): array {
        global $DB;

        $params = ['courseid' => $courseid];
        if (in_array($status, [self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_REJECTED], true)) {
            $params['status'] = $status;
        }
        $records = $DB->get_records('local_deadline_extension', $params, 'timecreated DESC, id DESC');
        return self::enrich_requests($records, $courseid);
    }

    /**
     * Count requests per status in a course.
     *
     * @param int $courseid
     * @return array{pending:int, approved:int, rejected:int, total:int}
     */
    public static function get_course_counts(int $courseid): array {
        global $DB;

        $sql = "SELECT status, COUNT(id) AS cnt
                  FROM {local_deadline_extension}
                 WHERE courseid = :courseid
              GROUP BY status";
        $rows = $DB->get_records_sql($sql, ['courseid' => $courseid]);

        $counts = [
            'pending' => (int) ($rows[self::STATUS_PENDING]->cnt ?? 0),
            'approved' => (int) ($rows[self::STATUS_APPROVED]->cnt ?? 0),
            'rejected' => (int) ($rows[self::STATUS_REJECTED]->cnt ?? 0),
        ];
        $counts['total'] = $counts['pending'] + $counts['approved'] + $counts['rejected'];
        return $counts;
    }

    /**
     * Count pending extension requests for a course.
     *
     * @param int $courseid
     * @return int
     */
    public static function count_pending_requests(int $courseid): int {
        global $DB;

        return $DB->count_records('local_deadline_extension', [
            'courseid' => $courseid,
            'status' => self::STATUS_PENDING,
        ]);
    }

    /**
     * Get pending extension counts grouped by course for all courses a teacher can review.
     *
     * @param int $userid Teacher user ID.
     * @return array<int, array{courseid:int, shortname:string, fullname:string, count:int}>
     */
    public static function get_pending_counts_for_teacher(int $userid): array {
        global $DB;

        $courses = enrol_get_users_courses($userid, true, 'id, shortname, fullname');
        if (empty($courses)) {
            return [];
        }

        $reviewable = [];
        foreach ($courses as $course) {
            $ctx = \context_course::instance((int) $course->id);
            if (has_capability('local/deadline_extension:review', $ctx, $userid)) {
                $reviewable[(int) $course->id] = $course;
            }
        }
        if (empty($reviewable)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($reviewable), SQL_PARAMS_NAMED);
        $inparams['status'] = self::STATUS_PENDING;
        $sql = "SELECT courseid, COUNT(id) AS cnt
                  FROM {local_deadline_extension}
                 WHERE courseid {$insql} AND status = :status
              GROUP BY courseid";
        $rows = $DB->get_records_sql($sql, $inparams);

        $result = [];
        foreach ($rows as $row) {
            $cid = (int) $row->courseid;
            $cnt = (int) $row->cnt;
            if ($cnt <= 0 || !isset($reviewable[$cid])) {
                continue;
            }
            $c = $reviewable[$cid];
            $result[$cid] = [
                'courseid' => $cid,
                'shortname' => format_string($c->shortname),
                'fullname' => format_string($c->fullname),
                'count' => $cnt,
            ];
        }
        return $result;
    }

    /**
     * Enrich request records with student/reviewer names, activity titles, and File API links.
     *
     * @param array $records
     * @param int $courseid
     * @return array
     */
    protected static function enrich_requests(array $records, int $courseid): array {
        global $DB;

        if (empty($records)) {
            return [];
        }

        $coursecontext = \context_course::instance($courseid);
        $userids = [];
        $assignids = [];
        $quizids = [];

        foreach ($records as $r) {
            $userids[(int) $r->userid] = (int) $r->userid;
            if (!empty($r->reviewed_by)) {
                $userids[(int) $r->reviewed_by] = (int) $r->reviewed_by;
            }
            if ($r->moduletype === 'assign') {
                $assignids[(int) $r->instanceid] = (int) $r->instanceid;
            } else if ($r->moduletype === 'quiz') {
                $quizids[(int) $r->instanceid] = (int) $r->instanceid;
            }
        }

        $users = $userids ? $DB->get_records_list('user', 'id', $userids) : [];
        $assigns = $assignids ? $DB->get_records_list('assign', 'id', $assignids, '', 'id, name') : [];
        $quizzes = $quizids ? $DB->get_records_list('quiz', 'id', $quizids, '', 'id, name') : [];
        $fs = get_file_storage();

        $result = [];
        foreach ($records as $r) {
            $item = clone $r;
            $student = $users[$r->userid] ?? null;
            $reviewer = !empty($r->reviewed_by) ? ($users[$r->reviewed_by] ?? null) : null;

            $item->studentname = $student ? fullname($student) : ('User #' . $r->userid);
            $item->studentemail = $student ? $student->email : '';
            $item->reviewername = $reviewer ? fullname($reviewer) : '';

            if ($r->moduletype === 'assign' && isset($assigns[$r->instanceid])) {
                $item->activityname = format_string($assigns[$r->instanceid]->name);
            } else if ($r->moduletype === 'quiz' && isset($quizzes[$r->instanceid])) {
                $item->activityname = format_string($quizzes[$r->instanceid]->name);
            } else {
                $item->activityname = ucfirst($r->moduletype) . ' #' . $r->instanceid;
            }

            $item->attachments = [];
            if (!empty($r->attachment_itemid)) {
                $files = $fs->get_area_files(
                    $coursecontext->id,
                    'local_deadline_extension',
                    self::FILEAREA_ATTACHMENT,
                    (int) $r->attachment_itemid,
                    'filename ASC',
                    false
                );
                foreach ($files as $file) {
                    $url = \moodle_url::make_pluginfile_url(
                        $coursecontext->id,
                        'local_deadline_extension',
                        self::FILEAREA_ATTACHMENT,
                        (int) $r->attachment_itemid,
                        '/',
                        $file->get_filename(),
                        true
                    );
                    $item->attachments[] = [
                        'filename' => $file->get_filename(),
                        'filesize' => display_size($file->get_filesize()),
                        'url' => $url->out(false),
                    ];
                }
            }
            $item->hasattachments = !empty($item->attachments);
            $result[] = $item;
        }

        return $result;
    }

    /**
     * Notify course teachers/managers when a student submits an extension request.
     *
     * @param \stdClass $record
     * @param \stdClass $course
     * @param \context_course $coursecontext
     * @param string $activityname
     */
    protected static function notify_teachers_on_request(
        \stdClass $record,
        \stdClass $course,
        \context_course $coursecontext,
        string $activityname
    ): void {
        global $DB;

        $student = $DB->get_record('user', ['id' => $record->userid]);
        if (!$student) {
            return;
        }

        $teachers = get_enrolled_users($coursecontext, 'local/deadline_extension:review', 0, 'u.*', null, 0, 0, true);
        if (empty($teachers)) {
            return;
        }

        $reviewurl = new \moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id]);

        foreach ($teachers as $teacher) {
            $a = (object) [
                'course' => format_string($course->shortname),
                'activity' => $activityname,
                'moduletype' => get_string('type_' . $record->moduletype, 'local_deadline_extension'),
                'student' => fullname($student),
                'teacher' => fullname($teacher),
                'original' => $record->original_deadline ? userdate($record->original_deadline) : get_string('no_deadline', 'local_deadline_extension'),
                'requested' => userdate($record->requested_deadline),
                'reason' => $record->reason,
                'url' => $reviewurl->out(false),
            ];

            $message = new \core\message\message();
            $message->component = 'local_deadline_extension';
            $message->name = 'extension_requested';
            $message->userfrom = $student;
            $message->userto = $teacher;
            $message->subject = get_string('notif_requested_subject', 'local_deadline_extension', $a);
            $message->fullmessage = get_string('notif_requested_body', 'local_deadline_extension', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = nl2br(s($message->fullmessage));
            $message->smallmessage = get_string('notif_small_requested', 'local_deadline_extension', $a);
            $message->notification = 1;
            $message->contexturl = $reviewurl;
            $message->contexturlname = get_string('page_manage_title', 'local_deadline_extension');
            $message->courseid = $course->id;

            try {
                message_send($message);
            } catch (\Throwable $e) {
                debugging('local_deadline_extension: failed sending teacher notification: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /**
     * Notify the requesting student of an approval or rejection decision.
     *
     * @param \stdClass $record
     * @param \stdClass $course
     * @param string $activityname
     * @param int $reviewerid
     */
    protected static function notify_student_on_decision(
        \stdClass $record,
        \stdClass $course,
        string $activityname,
        int $reviewerid
    ): void {
        global $DB;

        $student = $DB->get_record('user', ['id' => $record->userid]);
        $reviewer = $DB->get_record('user', ['id' => $reviewerid]);
        if (!$student || !$reviewer) {
            return;
        }

        $myurl = new \moodle_url('/local/deadline_extension/myrequests.php', ['courseid' => $course->id]);
        $approvedstr = $record->approved_deadline ? userdate($record->approved_deadline) : '';

        $a = (object) [
            'course' => format_string($course->shortname),
            'activity' => $activityname,
            'student' => fullname($student),
            'reviewer' => fullname($reviewer),
            'original' => $record->original_deadline ? userdate($record->original_deadline) : get_string('no_deadline', 'local_deadline_extension'),
            'requested' => userdate($record->requested_deadline),
            'approved' => $approvedstr,
            'note' => trim((string) $record->review_note) !== '' ? $record->review_note : get_string('no_attachment', 'local_deadline_extension'),
            'url' => $myurl->out(false),
        ];

        $isapproved = $record->status === self::STATUS_APPROVED;
        $subject = get_string($isapproved ? 'notif_approved_subject' : 'notif_rejected_subject', 'local_deadline_extension', $a);
        $body = get_string($isapproved ? 'notif_approved_body' : 'notif_rejected_body', 'local_deadline_extension', $a);
        $small = get_string($isapproved ? 'notif_small_approved' : 'notif_small_rejected', 'local_deadline_extension', $a);

        $message = new \core\message\message();
        $message->component = 'local_deadline_extension';
        $message->name = 'extension_decision';
        $message->userfrom = $reviewer;
        $message->userto = $student;
        $message->subject = $subject;
        $message->fullmessage = $body;
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = nl2br(s($body));
        $message->smallmessage = $small;
        $message->notification = 1;
        $message->contexturl = $myurl;
        $message->contexturlname = get_string('page_myrequests_title', 'local_deadline_extension');
        $message->courseid = $course->id;

        try {
            message_send($message);
        } catch (\Throwable $e) {
            debugging('local_deadline_extension: failed sending student notification: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Build two-letter uppercase initials for avatar circles in request queues.
     *
     * @param string $fullname
     * @return string
     */
    public static function get_user_initials(string $fullname): string {
        $parts = preg_split('/\s+/u', trim($fullname)) ?: [];
        $parts = array_values(array_filter($parts, static fn(string $p): bool => $p !== ''));
        if (empty($parts)) {
            return '?';
        }
        $first = \core_text::substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? \core_text::substr($parts[count($parts) - 1], 0, 1) : '';
        return \core_text::strtoupper($first . $last);
    }

    /**
     * Map workflow status to Figma pill CSS modifier class.
     *
     * @param string $status
     * @return string
     */
    public static function get_status_pill_class(string $status): string {
        $map = [
            self::STATUS_PENDING => 'is-pending',
            self::STATUS_APPROVED => 'is-approved',
            self::STATUS_REJECTED => 'is-rejected',
        ];
        return $map[$status] ?? 'is-neutral';
    }
}
