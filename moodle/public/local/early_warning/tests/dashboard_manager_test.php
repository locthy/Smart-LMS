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
 * PHPUnit tests for local_early_warning\dashboard_manager.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Unit tests covering deduplication, snapshot pairing, filtering, search, pagination, and KPIs.
 *
 * @covers \local_early_warning\dashboard_manager
 */
final class dashboard_manager_test extends \advanced_testcase {
    /**
     * Helper to insert a snapshot and matching insight for a student in a course.
     *
     * @param int $userid User ID.
     * @param int $courseid Course ID.
     * @param int $week Evaluation week.
     * @param string $risklevel Risk level ('safe', 'borderline', 'at_risk').
     * @param float $riskscore Risk probability 0.0-1.0.
     * @param int $maxinactivity max_consecutive_days_without_access value.
     * @param int $evaluatedat Unix timestamp.
     * @param string|null $shapjson Optional JSON string.
     * @param string|null $explanations Optional plain-text fallback.
     * @param int $totalweeks Total course weeks.
     * @return array{snapshot_id:int,insight_id:int}
     */
    private function create_evaluation(
        int $userid,
        int $courseid,
        int $week,
        string $risklevel,
        float $riskscore,
        int $maxinactivity,
        int $evaluatedat,
        ?string $shapjson = null,
        ?string $explanations = null,
        int $totalweeks = 15
    ): array {
        global $DB;

        $snapshotid = (int)$DB->insert_record('local_early_warning_snapshots', (object)[
            'user_id' => $userid,
            'course_id' => $courseid,
            'current_week' => $week,
            'total_weeks' => $totalweeks,
            'max_consecutive_days_without_access' => $maxinactivity,
            'days_with_logs_avg' => 1.5,
            'first_log_days_diff' => 1,
            'missed_assigns' => 0,
            'delay_avg' => 0.0,
            'quiz_avg_score' => 70.0,
            'snapshot_date' => $evaluatedat,
        ]);

        $insightid = (int)$DB->insert_record('local_early_warning_insights', (object)[
            'snapshot_id' => $snapshotid,
            'user_id' => $userid,
            'course_id' => $courseid,
            'risk_level' => $risklevel,
            'risk_score' => $riskscore,
            'top_explanations' => $explanations,
            'shap_values' => $shapjson,
            'evaluated_at' => $evaluatedat,
        ]);

        return ['snapshot_id' => $snapshotid, 'insight_id' => $insightid];
    }

    /**
     * Verify empty course returns zero KPIs, null inactivity stats, and no evaluations.
     */
    public function test_empty_course_dashboard_data(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['shortname' => 'EWEMPTY']);
        $context = \context_course::instance($course->id);
        $s1 = $this->getDataGenerator()->create_and_enrol($course, 'student');

        $this->assertNotEmpty($s1->id);

        $data = dashboard_manager::get_course_dashboard_data($course, $context);

        $this->assertFalse($data->has_evaluations);
        $this->assertFalse($data->has_students);
        $this->assertSame('EWEMPTY', $data->course_shortname);
        $this->assertSame(1, $data->kpis->total_enrolled);
        $this->assertSame(0, $data->kpis->total_evaluated);
        $this->assertSame(0, $data->kpis->high_risk_count);
        $this->assertSame(0.0, $data->kpis->high_risk_pct);
        $this->assertFalse($data->kpis->has_inactivity_data);
        $this->assertNull($data->kpis->avg_max_inactivity);
        $this->assertNull($data->kpis->median_max_inactivity);
        $this->assertSame(0, $data->timeline->current_week);
        $this->assertSame(15, $data->timeline->total_weeks);
        $this->assertSame(0, $data->pagination->showing_from);
        $this->assertSame(0, $data->pagination->showing_to);
        $this->assertSame(0, $data->pagination->total_items);
    }

    /**
     * Verify latest insight is paired strictly with its own snapshot (never cross-week).
     */
    public function test_latest_insight_matches_its_own_snapshot_and_tie_breaks(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student', [
            'idnumber' => 'SV1001',
            'firstname' => 'Alice',
            'lastname' => 'Nguyen',
        ]);

        // Older week 2 snapshot + insight.
        $this->create_evaluation($student->id, $course->id, 2, risk_manager::RISK_SAFE, 0.12, 1, 1700000100);
        // Newer week 5 snapshot + insight.
        $week5 = $this->create_evaluation($student->id, $course->id, 5, risk_manager::RISK_BORDERLINE, 0.55, 8, 1700000500);
        // Same evaluated_at tie-break: higher insight ID wins, keeping its linked snapshot (week 5).
        $tiedinsightid = (int)$DB->insert_record('local_early_warning_insights', (object)[
            'snapshot_id' => $week5['snapshot_id'],
            'user_id' => $student->id,
            'course_id' => $course->id,
            'risk_level' => risk_manager::RISK_AT_RISK,
            'risk_score' => 0.88,
            'top_explanations' => '- Missed assignments: 2',
            'shap_values' => null,
            'evaluated_at' => 1700000500,
        ]);

        $data = dashboard_manager::get_course_dashboard_data($course, $context);

        $this->assertSame(1, $data->counts->all);
        $this->assertCount(1, $data->students);
        $row = $data->students[0];
        $this->assertSame($tiedinsightid, $row->insight_id);
        $this->assertSame($week5['snapshot_id'], $row->snapshot_id);
        $this->assertSame(5, $row->current_week);
        $this->assertSame(8, $row->max_consecutive_days_without_access);
        $this->assertSame('at_risk', $row->risk_level);
        $this->assertSame('high', $row->risk_key);
        $this->assertSame(88, $row->risk_pct);
        $this->assertSame('SV1001', $row->identifier);
    }

    /**
     * Verify deleted, suspended, suspended-enrolment, unenrolled users, and teachers are excluded.
     */
    public function test_excludes_inactive_deleted_and_non_student_users(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $othercourse = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);

        $active = $this->getDataGenerator()->create_and_enrol($course, 'student', ['username' => 'stu_active']);
        $suspendeduser = $this->getDataGenerator()->create_and_enrol($course, 'student', ['suspended' => 1]);
        $deleteduser = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $DB->set_field('user', 'deleted', 1, ['id' => $deleteduser->id]);

        $suspendedenrol = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $enrol = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $DB->set_field('user_enrolments', 'status', ENROL_USER_SUSPENDED, [
            'enrolid' => $enrol->id,
            'userid' => $suspendedenrol->id,
        ]);

        $otherstudent = $this->getDataGenerator()->create_and_enrol($othercourse, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        foreach ([$active, $suspendeduser, $deleteduser, $suspendedenrol, $otherstudent, $teacher] as $u) {
            $this->create_evaluation($u->id, $course->id, 4, risk_manager::RISK_AT_RISK, 0.9, 10, 1700000400);
        }

        $data = dashboard_manager::get_course_dashboard_data($course, $context);

        $this->assertSame(1, $data->kpis->total_enrolled);
        $this->assertSame(1, $data->counts->all);
        $this->assertCount(1, $data->students);
        $this->assertSame((int)$active->id, $data->students[0]->user_id);
        $this->assertSame('stu_active', $data->students[0]->identifier);
    }

    /**
     * Verify sorting, filtering, search, pagination, and KPI math.
     */
    public function test_filtering_search_sorting_pagination_and_kpis(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);

        // Create 12 active students: 4 high, 4 borderline, 4 safe.
        $students = [];
        for ($i = 1; $i <= 12; $i++) {
            $students[$i] = $this->getDataGenerator()->create_and_enrol($course, 'student', [
                'firstname' => sprintf('Student%02d', $i),
                'lastname' => ($i <= 2) ? 'Alpha' : sprintf('Last%02d', $i),
                'idnumber' => ($i === 1) ? 'SV9901' : '',
                'username' => sprintf('ew_user_%02d', $i),
            ]);
        }

        // High risk (equal score 0.85 on students 1 and 2 to test deterministic tie-break).
        $this->create_evaluation($students[1]->id, $course->id, 5, risk_manager::RISK_AT_RISK, 0.85, 10, 1700000500);
        $this->create_evaluation($students[2]->id, $course->id, 5, risk_manager::RISK_AT_RISK, 0.85, 8, 1700000500);
        $this->create_evaluation($students[3]->id, $course->id, 5, risk_manager::RISK_AT_RISK, 0.92, 12, 1700000500);
        $this->create_evaluation($students[4]->id, $course->id, 5, risk_manager::RISK_AT_RISK, 0.70, 6, 1700000500);

        for ($i = 5; $i <= 8; $i++) {
            $this->create_evaluation($students[$i]->id, $course->id, 5, risk_manager::RISK_BORDERLINE, 0.45, 4, 1700000500);
        }
        for ($i = 9; $i <= 12; $i++) {
            $this->create_evaluation($students[$i]->id, $course->id, 5, risk_manager::RISK_SAFE, 0.15, 2, 1700000500);
        }

        // Page 1 (default filter = all, perpage = 10).
        $page1 = dashboard_manager::get_course_dashboard_data($course, $context);
        $this->assertSame(12, $page1->kpis->total_enrolled);
        $this->assertSame(4, $page1->counts->high);
        $this->assertSame(4, $page1->counts->med);
        $this->assertSame(4, $page1->counts->low);
        $this->assertSame(33.3, $page1->kpis->high_risk_pct);
        $this->assertSame(5.0, $page1->kpis->avg_max_inactivity);
        $this->assertSame(4.0, $page1->kpis->median_max_inactivity);
        $this->assertCount(10, $page1->students);
        $this->assertSame(1, $page1->pagination->showing_from);
        $this->assertSame(10, $page1->pagination->showing_to);
        $this->assertSame(12, $page1->pagination->total_items);
        $this->assertSame((int)$students[3]->id, $page1->students[0]->user_id); // 0.92 first.
        $this->assertSame((int)$students[1]->id, $page1->students[1]->user_id); // 0.85 Alpha Student01.
        $this->assertSame((int)$students[2]->id, $page1->students[2]->user_id); // 0.85 Alpha Student02.

        // Page 2.
        $page2 = dashboard_manager::get_course_dashboard_data($course, $context, 'all', '', 2);
        $this->assertCount(2, $page2->students);
        $this->assertSame(11, $page2->pagination->showing_from);
        $this->assertSame(12, $page2->pagination->showing_to);

        // Out-of-range page clamps cleanly to last page.
        $clamped = dashboard_manager::get_course_dashboard_data($course, $context, 'all', '', 99);
        $this->assertSame(2, $clamped->pagination->current_page);

        // Filter high risk.
        $high = dashboard_manager::get_course_dashboard_data($course, $context, 'high');
        $this->assertCount(4, $high->students);
        $this->assertSame(4, $high->pagination->total_items);
        $this->assertSame(1, $high->pagination->showing_from);
        $this->assertSame(4, $high->pagination->showing_to);

        // Search by idnumber and username fallback.
        $byid = dashboard_manager::get_course_dashboard_data($course, $context, 'all', 'sv9901');
        $this->assertCount(1, $byid->students);
        $this->assertSame('SV9901', $byid->students[0]->identifier);

        $byuser = dashboard_manager::get_course_dashboard_data($course, $context, 'all', 'ew_user_06');
        $this->assertCount(1, $byuser->students);
        $this->assertSame('ew_user_06', $byuser->students[0]->identifier);
    }

    /**
     * Verify shap_values JSON parsing and malformed JSON fallback to top_explanations.
     */
    public function test_parse_reasons_handles_valid_and_malformed_json(): void {
        $json = json_encode([
            'top_features' => [
                ['feature' => 'max_consecutive_days_without_access', 'value' => 14, 'shap_value' => 1.2345],
                ['feature' => 'missed_assigns', 'value' => 2, 'shap_value' => 0.5678],
                ['feature' => 'quiz_avg_score', 'value' => 88.5, 'shap_value' => -0.3210],
                ['feature' => 'delay_avg', 'value' => 1.0, 'shap_value' => 0.1],
            ],
        ]);
        $reasons = dashboard_manager::parse_reasons($json, null);
        $this->assertCount(3, $reasons);
        $this->assertTrue($reasons[0]->is_primary);
        $this->assertTrue($reasons[0]->is_risk_increasing);
        $this->assertFalse($reasons[2]->is_risk_increasing);
        $this->assertStringContainsString('14', $reasons[0]->text);
        $this->assertStringContainsString('high impact, increases risk', $reasons[0]->text);
        $this->assertStringContainsString('medium impact, increases risk', $reasons[1]->text);
        $this->assertStringContainsString('low impact, reduces risk', $reasons[2]->text);
        $this->assertStringNotContainsString('SHAP', $reasons[0]->text);
        $this->assertStringContainsString('SHAP contribution +1.235', $reasons[0]->tooltip);
        $this->assertStringContainsString('SHAP contribution -0.321', $reasons[2]->tooltip);

        // Malformed JSON falls back to plain-text top_explanations.
        $fallback = dashboard_manager::parse_reasons('{bad-json', "- Reason one\n- Reason two\n- Reason three\n- Reason four");
        $this->assertCount(3, $fallback);
        $this->assertSame('Reason one', $fallback[0]->text);
        $this->assertTrue($fallback[0]->is_primary);
        $this->assertSame('Reason three', $fallback[2]->text);

        // Both empty returns empty array.
        $this->assertSame([], dashboard_manager::parse_reasons(null, ''));
    }

    /**
     * Verify inactivity stats handle empty, odd, and even arrays accurately.
     */
    public function test_compute_inactivity_stats(): void {
        $empty = dashboard_manager::compute_inactivity_stats([]);
        $this->assertFalse($empty['has_data']);
        $this->assertNull($empty['avg']);
        $this->assertNull($empty['median']);

        $odd = dashboard_manager::compute_inactivity_stats([10, 2, 4]);
        $this->assertTrue($odd['has_data']);
        $this->assertSame(5.3, $odd['avg']);
        $this->assertSame(4.0, $odd['median']);

        $even = dashboard_manager::compute_inactivity_stats([1, 3, 5, 9]);
        $this->assertTrue($even['has_data']);
        $this->assertSame(4.5, $even['avg']);
        $this->assertSame(4.0, $even['median']);
    }
}
