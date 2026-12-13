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
 * CLI test script for high-order student feature extraction.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

if (isset($argv) && (in_array('--help', $argv, true) || in_array('-h', $argv, true))) {
    echo <<<HELP
Feature Extraction Test CLI for local_early_warning

Options:
  -h, --help            Show this help message.
  --courseid=ID         Target course ID (defaults to first AISEED_COURSE_1 course).
  --week=N              Optional explicit current_week override.
  --persist=0|1         Whether to save snapshots to local_early_warning_snapshots (default: 1).

Example:
  php moodle/public/local/early_warning/cli/test_extraction.php --persist=1
HELP;
    echo PHP_EOL;
    exit(0);
}

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_early_warning\feature_extractor;

[$options, $unrecognized] = cli_get_params([
    'help' => false,
    'courseid' => 0,
    'week' => null,
    'persist' => 1,
], ['h' => 'help']);

$courseid = (int)$options['courseid'];
if ($courseid <= 0) {
    $course = $DB->get_record_sql(
        "SELECT id, shortname, fullname FROM {course} WHERE shortname LIKE :prefix ORDER BY id ASC",
        ['prefix' => 'AISEED_COURSE_%']
    );
    if (!$course) {
        cli_error("No seeded course found. Run cli/seed_analytics.php first or pass --courseid=<ID>.");
    }
    $courseid = (int)$course->id;
} else {
    $course = $DB->get_record('course', ['id' => $courseid], 'id, shortname, fullname', MUST_EXIST);
}

$week = $options['week'] !== null ? (int)$options['week'] : null;
$persist = (bool)(int)$options['persist'];

echo "=== Feature Extraction Test ===\n";
echo "Course: {$course->shortname} (ID: {$courseid}) | Persist: " . ($persist ? 'YES' : 'NO') . "\n\n";

$vectors = feature_extractor::extract_course_snapshots($courseid, $week, $persist);
if (empty($vectors)) {
    echo "No enrolled students found in course {$courseid}.\n";
    exit(0);
}

printf(
    "%-22s | %-5s | %-8s | %-11s | %-8s | %-6s | %-8s | %-9s\n",
    'Username',
    'Week',
    'Progress',
    'InactGap(d)',
    'Logs/Wk',
    'Missed',
    'Delay(h)',
    'Score(%)'
);
echo str_repeat('-', 96) . "\n";

foreach ($vectors as $v) {
    $user = $DB->get_record('user', ['id' => $v->user_id], 'id, username');
    $uname = $user ? $user->username : ('user_' . $v->user_id);
    printf(
        "%-22s | %2d/%-2d | %8.4f | %11d | %8.2f | %6d | %8.2f | %9.2f\n",
        substr($uname, 0, 22),
        $v->current_week,
        $v->total_weeks,
        $v->course_progress,
        $v->max_consecutive_days_without_access,
        $v->days_with_logs_avg,
        $v->missed_assigns,
        $v->delay_avg,
        $v->quiz_avg_score
    );
}

echo "\nExtracted " . count($vectors) . " student feature vectors.\n";
