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
 * CLI script to extract Moodle features, call FastAPI CatBoost+TreeSHAP, and store snapshots/insights.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

if (isset($argv) && (in_array('--help', $argv, true) || in_array('-h', $argv, true))) {
    $help = <<<HELP
Run AI Early Warning Risk Evaluation (FastAPI CatBoost + TreeSHAP)

Extracts behavioral and academic features via feature_extractor, calls the FastAPI
/early-warning/predict-batch endpoint, translates Top-3 TreeSHAP contributions into localized
pedagogical explanations + intervention email drafts, and saves results into
mdl_local_early_warning_snapshots and mdl_local_early_warning_insights.

Options:
  -h, --help            Show this help message.
  --courseid=ID         Target course ID (if omitted, resolves courses matching --prefix).
  --prefix=TEXT         Course shortname prefix to evaluate (default: AISEED).
  --week=N              Current evaluation week number (optional; auto-detected if omitted).
  --all-weeks           Evaluate every week from week 1 up to the current week (or --week=N).
  --lang=CODE           Output language for advice/email drafts: en or vi (default: auto from course).
  --serviceurl=URL      Override FastAPI base URL (default: AI_SERVICE_URL or http://ai-service:8001).

Example:
  php moodle/public/local/early_warning/cli/evaluate_risks.php --prefix=AISEED --serviceurl=http://localhost:8001
  php moodle/public/local/early_warning/cli/evaluate_risks.php --courseid=2 --lang=en
HELP;
    echo $help . PHP_EOL;
    exit(0);
}

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_early_warning\ai_client;
use local_early_warning\feature_extractor;
use local_early_warning\risk_manager;

global $DB;

[$options, $unrecognized] = cli_get_params(
    [
        'help' => false,
        'courseid' => 0,
        'prefix' => 'AISEED',
        'week' => 0,
        'all-weeks' => false,
        'lang' => '',
        'serviceurl' => '',
    ],
    ['h' => 'help']
);

$courseid = (int)$options['courseid'];
$prefix = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string)$options['prefix']));
$week = (int)$options['week'] > 0 ? (int)$options['week'] : null;
$allweeks = !empty($options['all-weeks']);
$lang = trim((string)$options['lang']);
$lang = $lang !== '' ? $lang : null;
$serviceurl = trim((string)$options['serviceurl']);
$client = new ai_client($serviceurl !== '' ? $serviceurl : null);

if ($courseid > 0) {
    $courses = $DB->get_records('course', ['id' => $courseid]);
} else {
    $like = $DB->sql_like('shortname', ':prefix', false);
    $courses = $DB->get_records_sql(
        "SELECT * FROM {course} WHERE {$like} ORDER BY id ASC",
        ['prefix' => $DB->sql_like_escape($prefix) . '%']
    );
}

if (empty($courses)) {
    fwrite(STDERR, "No matching courses found.\n");
    exit(1);
}

$haserror = false;

foreach ($courses as $course) {
    echo "\n=== Evaluating Course via FastAPI: {$course->shortname} (ID: {$course->id}) ===\n";

    $weekstoeval = [$week];
    if ($allweeks) {
        $config = risk_manager::get_course_config((int)$course->id);
        $totalweeks = max(1, (int)($config->total_weeks ?? 15));
        $progress = feature_extractor::compute_course_progress($course, $totalweeks, time());
        $maxweek = $week !== null ? max(1, min($totalweeks, $week)) : max(1, (int)$progress['current_week']);
        $weekstoeval = range(1, $maxweek);
        echo "Evaluating historical weeks 1..{$maxweek} (cutoff applied per week, no future leakage).\n";
    }

    foreach ($weekstoeval as $evalweek) {
        if ($allweeks) {
            echo "\n--- Week {$evalweek} ---\n";
        }

        try {
            $results = risk_manager::evaluate_course((int)$course->id, $evalweek, $lang, $client);
        } catch (\Throwable $e) {
            fwrite(STDERR, "ERROR evaluating course {$course->id}" . ($evalweek !== null ? " week {$evalweek}" : '') . ": {$e->getMessage()}\n");
            $haserror = true;
            continue;
        }

        if (empty($results)) {
            echo "No enrolled students found for course {$course->shortname}.\n";
            break;
        }

        $counts = [
            risk_manager::RISK_SAFE => 0,
            risk_manager::RISK_BORDERLINE => 0,
            risk_manager::RISK_AT_RISK => 0,
        ];

        foreach ($results as $res) {
            $level = (string)$res->evaluation->risk_level;
            $counts[$level] = ($counts[$level] ?? 0) + 1;
            if (!$allweeks) {
                $student = $DB->get_record('user', ['id' => $res->user_id], 'id,username,firstname,lastname');
                echo sprintf(
                    "- %-22s | %-10s | score=%.4f | snapshot=%d | insight=%d\n  Advice: %s\n  Email:  %s\n",
                    $student->username ?? $res->user_id,
                    $level,
                    (float)$res->evaluation->risk_score,
                    $res->snapshot_id,
                    $res->insight_id,
                    str_replace("\n", "\n          ", $res->advice),
                    $res->email_draft->subject
                );
            }
        }

        echo sprintf(
            "Summary%s: SAFE=%d, BORDERLINE=%d, AT_RISK=%d (Total=%d)\n",
            $evalweek !== null ? " (Wk {$evalweek})" : '',
            $counts[risk_manager::RISK_SAFE],
            $counts[risk_manager::RISK_BORDERLINE],
            $counts[risk_manager::RISK_AT_RISK],
            count($results)
        );
    }
}

exit($haserror ? 1 : 0);
