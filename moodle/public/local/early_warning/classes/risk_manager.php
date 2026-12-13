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
 * Risk evaluation orchestrator and database persistence manager.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Coordinates feature extraction, FastAPI CatBoost+TreeSHAP inference, explanation generation, and DB persistence.
 */
class risk_manager {
    /** @var string Low-risk classification label. */
    public const RISK_SAFE = 'safe';

    /** @var string Medium-risk classification label. */
    public const RISK_BORDERLINE = 'borderline';

    /** @var string High-risk classification label. */
    public const RISK_AT_RISK = 'at_risk';

    /**
     * Load course-level configuration from local_early_warning_configs, or return defaults.
     *
     * @param int $courseid Course ID.
     * @return \stdClass
     */
    public static function get_course_config(int $courseid): \stdClass {
        global $DB;

        $record = $DB->get_record('local_early_warning_configs', ['course_id' => $courseid]);
        if ($record) {
            return $record;
        }

        return (object)[
            'course_id' => $courseid,
            'total_weeks' => 15,
            'risk_threshold' => 0.5000,
            'inactivity_days_threshold' => 7,
            'quiz_drop_pct_threshold' => 20.0000,
            'missed_assign_threshold' => 2,
        ];
    }

    /**
     * Build the JSON payload expected by FastAPI /early-warning/predict from a feature vector/snapshot.
     *
     * @param \stdClass $f Feature vector or snapshot record.
     * @param \stdClass $config Course configuration record.
     * @return array
     */
    public static function build_prediction_payload(\stdClass $f, \stdClass $config): array {
        $currentweek = max(1, (int)($f->current_week ?? 1));
        $totalweeks = max(1, (int)($f->total_weeks ?? ($config->total_weeks ?? 15)));
        $progress = isset($f->course_progress)
            ? (float)$f->course_progress
            : round(min(1.0, $currentweek / $totalweeks), 4);

        return [
            'user_id' => (int)$f->user_id,
            'course_id' => (int)$f->course_id,
            'current_week' => $currentweek,
            'total_weeks' => $totalweeks,
            'course_progress' => $progress,
            'max_consecutive_days_without_access' => (int)($f->max_consecutive_days_without_access ?? 0),
            'days_with_logs_avg' => round((float)($f->days_with_logs_avg ?? 0.0), 4),
            'first_log_days_diff' => (int)($f->first_log_days_diff ?? 0),
            'missed_assigns' => (int)($f->missed_assigns ?? 0),
            'delay_avg' => round((float)($f->delay_avg ?? 0.0), 4),
            'quiz_avg_score' => round((float)($f->quiz_avg_score ?? 0.0), 4),
            'quiz_drop_pct' => round((float)($f->quiz_drop_pct ?? 0.0), 4),
            'risk_threshold' => round((float)($config->risk_threshold ?? 0.5), 4),
        ];
    }

    /**
     * Upsert a student feature snapshot into local_early_warning_snapshots.
     *
     * @param object|array $features Snapshot data matching local_early_warning_snapshots columns.
     * @return int The snapshot record ID.
     */
    public static function save_snapshot($features): int {
        global $DB;

        $f = (object)$features;
        $now = time();
        $currentweek = max(1, (int)($f->current_week ?? 1));

        $record = (object)[
            'user_id' => (int)$f->user_id,
            'course_id' => (int)$f->course_id,
            'current_week' => $currentweek,
            'total_weeks' => max(1, (int)($f->total_weeks ?? 15)),
            'max_consecutive_days_without_access' => (int)($f->max_consecutive_days_without_access ?? 0),
            'days_with_logs_avg' => round((float)($f->days_with_logs_avg ?? 0.0), 4),
            'first_log_days_diff' => (int)($f->first_log_days_diff ?? 0),
            'missed_assigns' => (int)($f->missed_assigns ?? 0),
            'delay_avg' => round((float)($f->delay_avg ?? 0.0), 4),
            'quiz_avg_score' => round((float)($f->quiz_avg_score ?? 0.0), 4),
            'snapshot_date' => (int)($f->snapshot_date ?? $now),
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

    /**
     * Record a real FastAPI CatBoost + TreeSHAP risk insight into local_early_warning_insights.
     *
     * @param int $snapshotid Snapshot ID in local_early_warning_snapshots.
     * @param int $userid Student user ID.
     * @param int $courseid Course ID.
     * @param \stdClass $evaluation Prediction response from FastAPI (/risk/predict).
     * @param string $advice Pedagogical explanation text.
     * @param \stdClass|null $emaildraft Optional email draft with subject and body.
     * @return int The insight record ID.
     */
    public static function save_insight(
        int $snapshotid,
        int $userid,
        int $courseid,
        \stdClass $evaluation,
        string $advice,
        ?\stdClass $emaildraft = null
    ): int {
        global $DB;

        $shapdata = [
            'model_version' => $evaluation->model_version ?? 'catboost_treeshaP_v1',
            'shap_base_value' => $evaluation->shap_base_value ?? 0.0,
            'shap_contributions' => $evaluation->shap_contributions ?? [],
            'top_features' => $evaluation->top_features ?? [],
        ];
        if ($emaildraft !== null) {
            $shapdata['email_draft'] = [
                'subject' => $emaildraft->subject ?? '',
                'body' => $emaildraft->body ?? '',
            ];
        }

        $record = (object)[
            'snapshot_id' => $snapshotid,
            'user_id' => $userid,
            'course_id' => $courseid,
            'risk_level' => (string)$evaluation->risk_level,
            'risk_score' => round((float)$evaluation->risk_score, 4),
            'top_explanations' => $advice,
            'shap_values' => json_encode($shapdata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'evaluated_at' => time(),
        ];

        $existing = $DB->get_record('local_early_warning_insights', [
            'snapshot_id' => $snapshotid,
            'user_id' => $userid,
            'course_id' => $courseid,
        ]);

        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_early_warning_insights', $record);
            return (int)$existing->id;
        }

        return (int)$DB->insert_record('local_early_warning_insights', $record);
    }

    /**
     * Evaluate a single student feature vector via FastAPI and persist both snapshot and insight.
     *
     * @param \stdClass $student Student user record.
     * @param \stdClass $course Course record.
     * @param object|array $features Feature snapshot.
     * @param \stdClass|null $config Optional course config override.
     * @param string|null $lang Optional explicit language ('en' or 'vi').
     * @param ai_client|null $client Optional AI HTTP client.
     * @return \stdClass Summary object with snapshot_id, insight_id, evaluation, advice, email_draft.
     * @throws \moodle_exception When FastAPI is unreachable or returns an error.
     */
    public static function evaluate_student(
        \stdClass $student,
        \stdClass $course,
        $features,
        ?\stdClass $config = null,
        ?string $lang = null,
        ?ai_client $client = null
    ): \stdClass {
        $f = (object)$features;
        $f->user_id = (int)$student->id;
        $f->course_id = (int)$course->id;

        if ($config === null) {
            $config = self::get_course_config((int)$course->id);
        }
        if (empty($f->total_weeks)) {
            $f->total_weeks = (int)$config->total_weeks;
        }

        $client = $client ?? new ai_client();
        $payload = self::build_prediction_payload($f, $config);
        $evaluation = $client->predict($payload);

        $advice = intervention_advisor::generateAdvice($evaluation, $f, $lang, $course);
        $emaildraft = intervention_advisor::draftInterventionEmail($student, $course, $evaluation, $advice, $lang);

        $snapshotid = self::save_snapshot($f);
        $insightid = self::save_insight(
            $snapshotid,
            (int)$student->id,
            (int)$course->id,
            $evaluation,
            $advice,
            $emaildraft
        );

        return (object)[
            'snapshot_id' => $snapshotid,
            'insight_id' => $insightid,
            'user_id' => (int)$student->id,
            'course_id' => (int)$course->id,
            'evaluation' => $evaluation,
            'advice' => $advice,
            'email_draft' => $emaildraft,
        ];
    }

    /**
     * Extract features for all enrolled students in a course, score them via FastAPI batch inference,
     * and persist snapshots + TreeSHAP insights.
     *
     * @param int $courseid Course ID.
     * @param int|null $currentweek Optional specific week to evaluate.
     * @param string|null $lang Optional explicit language ('en' or 'vi').
     * @param ai_client|null $client Optional AI HTTP client.
     * @return array List of evaluation result objects.
     * @throws \moodle_exception When FastAPI is unreachable or returns an error.
     */
    public static function evaluate_course(
        int $courseid,
        ?int $currentweek = null,
        ?string $lang = null,
        ?ai_client $client = null
    ): array {
        global $DB;

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $config = self::get_course_config($courseid);

        // Extract fresh behavioral & academic feature vectors (and upsert snapshots).
        $vectors = feature_extractor::extract_course_snapshots($courseid, $currentweek, true);
        if (empty($vectors)) {
            return [];
        }

        $items = [];
        $payloads = [];
        foreach ($vectors as $vector) {
            $student = $DB->get_record('user', ['id' => $vector->user_id, 'deleted' => 0]);
            if (!$student) {
                continue;
            }
            $snapshot = $DB->get_record('local_early_warning_snapshots', [
                'user_id' => (int)$vector->user_id,
                'course_id' => $courseid,
                'current_week' => (int)$vector->current_week,
            ]);
            if (!$snapshot) {
                continue;
            }
            $items[] = (object)[
                'student' => $student,
                'vector' => $vector,
                'snapshot_id' => (int)$snapshot->id,
            ];
            $payloads[] = self::build_prediction_payload($vector, $config);
        }

        if (empty($payloads)) {
            return [];
        }

        $client = $client ?? new ai_client();
        $predictions = $client->predict_batch($payloads);

        $results = [];
        foreach ($items as $idx => $item) {
            if (!isset($predictions[$idx])) {
                throw new \moodle_exception(
                    'invalidresponse',
                    'local_early_warning',
                    '',
                    200,
                    "Missing prediction at batch index {$idx}."
                );
            }

            $evaluation = $predictions[$idx];
            $advice = intervention_advisor::generateAdvice($evaluation, $item->vector, $lang, $course);
            $emaildraft = intervention_advisor::draftInterventionEmail(
                $item->student,
                $course,
                $evaluation,
                $advice,
                $lang
            );
            $insightid = self::save_insight(
                $item->snapshot_id,
                (int)$item->student->id,
                $courseid,
                $evaluation,
                $advice,
                $emaildraft
            );

            $results[] = (object)[
                'snapshot_id' => $item->snapshot_id,
                'insight_id' => $insightid,
                'user_id' => (int)$item->student->id,
                'course_id' => $courseid,
                'evaluation' => $evaluation,
                'advice' => $advice,
                'email_draft' => $emaildraft,
            ];
        }

        return $results;
    }
}
