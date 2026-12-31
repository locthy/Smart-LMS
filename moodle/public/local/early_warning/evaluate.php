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
 * Manual course risk evaluation trigger for lecturers (matches Sequence Diagram).
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\ai_client;
use local_early_warning\risk_manager;

$courseid = required_param('courseid', PARAM_INT);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:manage', $context);

$returnurl = new moodle_url('/local/early_warning/index.php', ['courseid' => $course->id]);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect($returnurl);
}

require_sesskey();

try {
    $client = new ai_client();
    $results = risk_manager::evaluate_course((int)$course->id, null, null, $client);
} catch (\Throwable $e) {
    redirect(
        $returnurl,
        get_string('eval_run_failed', 'local_early_warning', $e->getMessage()),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

if (empty($results)) {
    redirect(
        $returnurl,
        get_string('eval_run_empty', 'local_early_warning'),
        null,
        \core\output\notification::NOTIFY_INFO
    );
}

$counts = [
    'total' => count($results),
    'high' => 0,
    'med' => 0,
    'low' => 0,
];
foreach ($results as $res) {
    $level = (string)($res->evaluation->risk_level ?? '');
    if ($level === risk_manager::RISK_AT_RISK) {
        $counts['high']++;
    } else if ($level === risk_manager::RISK_BORDERLINE) {
        $counts['med']++;
    } else {
        $counts['low']++;
    }
}

redirect(
    $returnurl,
    get_string('eval_run_success', 'local_early_warning', $counts),
    null,
    \core\output\notification::NOTIFY_SUCCESS
);
