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
 * High-order behavioral and academic feature extractor for early warning.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Extracts student log, assignment, quiz, and relative progress features.
 */
class feature_extractor {
    /** @var int Seconds in one day. */
    private const DAY_SECONDS = 86400;

    /** @var int Seconds in one week. */
    private const WEEK_SECONDS = 604800;

    /**
     * Extract log interaction metrics from mdl_logstore_standard_log.
     *
     * Computes max_consecutive_days_without_access, days_with_logs_avg,
     * and first_log_days_diff within [windowstart, windowend].
     *
     * @param int $userid Student user ID.
     * @param int $courseid Course ID.
     * @param int $windowstart Course or window start timestamp.
     * @param int $windowend Evaluation cutoff timestamp.
     * @return array{max_consecutive_days_without_access:int,days_with_logs_avg:float,first_log_days_diff:int,active_days:int}
     */
    public static function extract_log_metrics(int $userid, int $courseid, int $windowstart, int $windowend): array {
        global $DB;

        $windowend = max($windowstart + self::DAY_SECONDS, $windowend);
        $totaldays = max(1, (int)floor(($windowend - $windowstart) / self::DAY_SECONDS));
        $elapsedweeks = max(1.0, ($windowend - $windowstart) / self::WEEK_SECONDS);

        $sql = "SELECT id, timecreated
                  FROM {logstore_standard_log}
                 WHERE userid = :userid
                   AND courseid = :courseid
                   AND timecreated >= :wstart
                   AND timecreated <= :wend
              ORDER BY timecreated ASC";
        $records = $DB->get_records_sql($sql, [
            'userid' => $userid,
            'courseid' => $courseid,
            'wstart' => $windowstart,
            'wend' => $windowend,
        ]);

        if (empty($records)) {
            return [
                'max_consecutive_days_without_access' => $totaldays,
                'days_with_logs_avg' => 0.0,
                'first_log_days_diff' => $totaldays,
                'active_days' => 0,
            ];
        }

        $activedayindices = [];
        $firstlogtime = null;
        foreach ($records as $rec) {
            $ts = (int)$rec->timecreated;
            if ($firstlogtime === null) {
                $firstlogtime = $ts;
            }
            $dayindex = (int)floor(($ts - $windowstart) / self::DAY_SECONDS);
            $activedayindices[$dayindex] = true;
        }

        $days = array_keys($activedayindices);
        sort($days);

        $firstlogdiff = max(0, (int)floor(($firstlogtime - $windowstart) / self::DAY_SECONDS));
        $maxgap = $days[0]; // Gap before first access.

        for ($i = 1, $n = count($days); $i < $n; $i++) {
            $gap = max(0, $days[$i] - $days[$i - 1] - 1);
            if ($gap > $maxgap) {
                $maxgap = $gap;
            }
        }

        // Trailing inactivity gap from last active day up to evaluation time.
        $enddayindex = (int)floor(($windowend - $windowstart) / self::DAY_SECONDS);
        $trailinggap = max(0, $enddayindex - end($days));
        if ($trailinggap > $maxgap) {
            $maxgap = $trailinggap;
        }

        $activedayscount = count($days);
        $dayswithlogsavg = round($activedayscount / $elapsedweeks, 4);

        return [
            'max_consecutive_days_without_access' => $maxgap,
            'days_with_logs_avg' => $dayswithlogsavg,
            'first_log_days_diff' => $firstlogdiff,
            'active_days' => $activedayscount,
        ];
    }

    /**
     * Extract assignment timeliness and quiz/assessment score metrics.
     *
     * @param int $userid Student user ID.
     * @param int $courseid Course ID.
     * @param int $windowend Evaluation cutoff timestamp.
     * @return array{missed_assigns:int,delay_avg:float,quiz_avg_score:float,quiz_drop_pct:float}
     */
    public static function extract_academic_metrics(int $userid, int $courseid, int $windowend): array {
        global $DB;

        $assigns = $DB->get_records('assign', ['course' => $courseid], 'duedate ASC');
        $missedassigns = 0;
        $delays = [];

        foreach ($assigns as $assign) {
            $duedate = (int)$assign->duedate;
            if ($duedate > 0 && $duedate > $windowend) {
                continue;
            }

            // Check native assign_submission first.
            $submission = $DB->get_record('assign_submission', [
                'assignment' => $assign->id,
                'userid' => $userid,
                'latest' => 1,
            ]);

            $submitted = ($submission && $submission->status === 'submitted');
            $subtime = $submitted ? (int)$submission->timemodified : 0;

            // Fall back to gradebook entry (supports seeded/external grades).
            if (!$submitted) {
                $gradesql = "SELECT gg.finalgrade, gg.rawgrade, gg.timemodified
                               FROM {grade_grades} gg
                               JOIN {grade_items} gi ON gi.id = gg.itemid
                              WHERE gi.courseid = :courseid
                                AND gi.itemtype = 'mod'
                                AND gi.itemmodule = 'assign'
                                AND gi.iteminstance = :assignid
                                AND gg.userid = :userid";
                $graderec = $DB->get_record_sql($gradesql, [
                    'courseid' => $courseid,
                    'assignid' => $assign->id,
                    'userid' => $userid,
                ]);
                if ($graderec && ($graderec->finalgrade !== null || $graderec->rawgrade !== null)) {
                    $submitted = true;
                    $subtime = (int)$graderec->timemodified;
                }
            }

            if (!$submitted) {
                $missedassigns++;
            } else if ($duedate > 0 && $subtime > $duedate) {
                $delays[] = ($subtime - $duedate) / 3600.0;
            } else {
                $delays[] = 0.0;
            }
        }

        $delayavg = !empty($delays) ? round(array_sum($delays) / count($delays), 4) : 0.0;

        // Prefer quiz grades; fall back to all module grades when course has no quizzes.
        $quizscores = self::fetch_normalized_scores($userid, $courseid, 'quiz', $windowend);
        if (empty($quizscores)) {
            $quizscores = self::fetch_normalized_scores($userid, $courseid, null, $windowend);
        }

        $quizavgscore = 0.0;
        $quizdroppct = 0.0;
        if (!empty($quizscores)) {
            $quizavgscore = round(array_sum($quizscores) / count($quizscores), 4);
            if (count($quizscores) >= 2) {
                $latest = end($quizscores);
                $prior = array_slice($quizscores, 0, -1);
                $prioravg = array_sum($prior) / count($prior);
                if ($prioravg > 0.0 && $latest < $prioravg) {
                    $quizdroppct = round((($prioravg - $latest) / $prioravg) * 100.0, 4);
                }
            }
        }

        return [
            'missed_assigns' => $missedassigns,
            'delay_avg' => $delayavg,
            'quiz_avg_score' => $quizavgscore,
            'quiz_drop_pct' => $quizdroppct,
        ];
    }

    /**
     * Fetch normalized 0-100 scores for a student in a course ordered chronologically.
     *
     * @param int $userid Student user ID.
     * @param int $courseid Course ID.
     * @param string|null $itemmodule Optional module filter (e.g. 'quiz').
     * @param int $windowend Cutoff timestamp.
     * @return float[]
     */
    private static function fetch_normalized_scores(
        int $userid,
        int $courseid,
        ?string $itemmodule,
        int $windowend
    ): array {
        global $DB;

        $params = [
            'courseid' => $courseid,
            'userid' => $userid,
            'wend' => $windowend,
        ];
        $moduleclause = '';
        if ($itemmodule !== null) {
            $moduleclause = ' AND gi.itemmodule = :itemmodule';
            $params['itemmodule'] = $itemmodule;
        }

        $sql = "SELECT gg.id, gg.finalgrade, gg.rawgrade, gi.grademax, gi.grademin
                  FROM {grade_grades} gg
                  JOIN {grade_items} gi ON gi.id = gg.itemid
                 WHERE gi.courseid = :courseid
                   AND gi.itemtype = 'mod'
                   AND gg.userid = :userid
                   AND (gg.timemodified = 0 OR gg.timemodified <= :wend)
                   {$moduleclause}
              ORDER BY gi.sortorder ASC, gg.timemodified ASC";

        $rows = $DB->get_records_sql($sql, $params);
        $scores = [];
        foreach ($rows as $row) {
            $grade = $row->finalgrade !== null ? (float)$row->finalgrade : ($row->rawgrade !== null ? (float)$row->rawgrade : null);
            if ($grade === null) {
                continue;
            }
            $max = (float)$row->grademax;
            $min = (float)$row->grademin;
            $range = $max - $min;
            if ($range <= 0.0) {
                continue;
            }
            $normalized = (($grade - $min) / $range) * 100.0;
            $scores[] = max(0.0, min(100.0, $normalized));
        }

        return $scores;
    }

    /**
     * Compute relative course progress (current_week / total_weeks).
     *
     * @param \stdClass $course Course record.
     * @param int $totalweeks Configured total weeks.
     * @param int|null $now Optional evaluation timestamp.
     * @return array{current_week:int,total_weeks:int,course_progress:float}
     */
    public static function compute_course_progress(\stdClass $course, int $totalweeks = 15, ?int $now = null): array {
        $now = $now ?? time();
        $startdate = (int)($course->startdate ?? 0);
        if ($startdate <= 0) {
            $startdate = $now - self::WEEK_SECONDS;
        }

        $totalweeks = max(1, $totalweeks);
        $elapsedweeks = (int)floor(max(0, $now - $startdate) / self::WEEK_SECONDS) + 1;
        $currentweek = min($totalweeks, max(1, $elapsedweeks));
        $progress = round($currentweek / $totalweeks, 4);

        return [
            'current_week' => $currentweek,
            'total_weeks' => $totalweeks,
            'course_progress' => $progress,
        ];
    }

    /**
     * Build the complete feature vector for a single student in a course.
     *
     * @param int $userid Student user ID.
     * @param \stdClass $course Course record.
     * @param int|null $currentweek Optional explicit week override.
     * @param int|null $now Optional evaluation timestamp.
     * @return \stdClass
     */
    public static function build_feature_vector(
        int $userid,
        \stdClass $course,
        ?int $currentweek = null,
        ?int $now = null
    ): \stdClass {
        global $DB;

        $now = $now ?? time();
        $config = $DB->get_record('local_early_warning_configs', ['course_id' => $course->id]);
        $totalweeks = $config ? max(1, (int)$config->total_weeks) : 15;

        $progress = self::compute_course_progress($course, $totalweeks, $now);
        if ($currentweek !== null) {
            $progress['current_week'] = max(1, min($totalweeks, $currentweek));
            $progress['course_progress'] = round($progress['current_week'] / $totalweeks, 4);
        }

        $windowstart = (int)($course->startdate ?? ($now - self::WEEK_SECONDS));
        if ($windowstart <= 0) {
            $windowstart = $now - self::WEEK_SECONDS;
        }

        // Prevent future data leakage when evaluating an explicit historical week.
        $cutoff = $now;
        if ($currentweek !== null) {
            $cutoff = min($now, $windowstart + ($progress['current_week'] * self::WEEK_SECONDS));
        }

        $logs = self::extract_log_metrics($userid, (int)$course->id, $windowstart, $cutoff);
        $academic = self::extract_academic_metrics($userid, (int)$course->id, $cutoff);

        return (object)[
            'user_id' => $userid,
            'course_id' => (int)$course->id,
            'current_week' => $progress['current_week'],
            'total_weeks' => $progress['total_weeks'],
            'course_progress' => $progress['course_progress'],
            'max_consecutive_days_without_access' => $logs['max_consecutive_days_without_access'],
            'days_with_logs_avg' => $logs['days_with_logs_avg'],
            'first_log_days_diff' => $logs['first_log_days_diff'],
            'missed_assigns' => $academic['missed_assigns'],
            'delay_avg' => $academic['delay_avg'],
            'quiz_avg_score' => $academic['quiz_avg_score'],
            'quiz_drop_pct' => $academic['quiz_drop_pct'],
            'snapshot_date' => $now,
        ];
    }

    /**
     * Extract feature vectors for all enrolled students in a course and optionally persist snapshots.
     *
     * @param int $courseid Course ID.
     * @param int|null $currentweek Optional explicit week override.
     * @param bool $persist Whether to upsert records into local_early_warning_snapshots.
     * @return \stdClass[] List of feature vectors.
     */
    public static function extract_course_snapshots(
        int $courseid,
        ?int $currentweek = null,
        bool $persist = true
    ): array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $context = \context_course::instance($courseid);
        $students = get_enrolled_users($context, 'mod/assign:submit', 0, 'u.*', 'u.username ASC');

        $now = time();
        $vectors = [];

        foreach ($students as $student) {
            if (!empty($student->deleted)) {
                continue;
            }
            $vector = self::build_feature_vector((int)$student->id, $course, $currentweek, $now);
            if ($persist) {
                self::upsert_snapshot($vector);
            }
            $vectors[] = $vector;
        }

        return $vectors;
    }

    /**
     * Upsert a feature vector into local_early_warning_snapshots.
     *
     * @param \stdClass $vector Feature vector from build_feature_vector().
     * @return int Snapshot record ID.
     */
    public static function upsert_snapshot(\stdClass $vector): int {
        global $DB;

        $record = (object)[
            'user_id' => (int)$vector->user_id,
            'course_id' => (int)$vector->course_id,
            'current_week' => (int)$vector->current_week,
            'total_weeks' => (int)$vector->total_weeks,
            'max_consecutive_days_without_access' => (int)$vector->max_consecutive_days_without_access,
            'days_with_logs_avg' => round((float)$vector->days_with_logs_avg, 4),
            'first_log_days_diff' => (int)$vector->first_log_days_diff,
            'missed_assigns' => (int)$vector->missed_assigns,
            'delay_avg' => round((float)$vector->delay_avg, 4),
            'quiz_avg_score' => round((float)$vector->quiz_avg_score, 4),
            'snapshot_date' => (int)$vector->snapshot_date,
        ];

        $existing = $DB->get_record('local_early_warning_snapshots', [
            'user_id' => $record->user_id,
            'course_id' => $record->course_id,
            'current_week' => $record->current_week,
        ]);

        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_early_warning_snapshots', $record);
            return (int)$existing->id;
        }

        return (int)$DB->insert_record('local_early_warning_snapshots', $record);
    }
}
