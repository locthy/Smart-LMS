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
 * Course-level Early Warning threshold and policy settings page (FR-RISK-02).
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\dashboard_manager;
use local_early_warning\risk_manager;

$courseid = required_param('courseid', PARAM_INT);
$save = optional_param('saveconfig', 0, PARAM_BOOL);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:configure', $context);

$pageurl = new moodle_url('/local/early_warning/course_settings.php', ['courseid' => $course->id]);
$dashboardurl = new moodle_url('/local/early_warning/index.php', ['courseid' => $course->id]);

$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(
    format_string($course->shortname, true, ['context' => $context])
    . ': '
    . get_string('settings_page_title', 'local_early_warning')
);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->add_body_class('local-ew-page-body');

if ($save && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $totalweeks = optional_param('total_weeks', 15, PARAM_INT);
    $riskpct = optional_param('risk_threshold_pct', 50, PARAM_INT);
    $inactivitydays = optional_param('inactivity_days_threshold', 7, PARAM_INT);
    $missedassigns = optional_param('missed_assign_threshold', 2, PARAM_INT);
    $quizdroppct = optional_param('quiz_drop_pct_threshold', 20.0, PARAM_FLOAT);

    dashboard_manager::save_course_config(
        (int)$course->id,
        $totalweeks,
        $riskpct / 100.0,
        $inactivitydays,
        $missedassigns,
        $quizdroppct
    );

    redirect(
        $dashboardurl,
        get_string('settings_saved_success', 'local_early_warning'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$config = risk_manager::get_course_config((int)$course->id);

$contextdata = [
    'formaction' => $pageurl->out(false),
    'sesskey' => sesskey(),
    'backurl' => $dashboardurl->out(false),
    'courseshortname' => format_string($course->shortname, true, ['context' => $context]),
    'totalweeks' => (int)($config->total_weeks ?? 15),
    'riskthresholdpct' => (int)round(((float)($config->risk_threshold ?? 0.5)) * 100),
    'inactivitydays' => (int)($config->inactivity_days_threshold ?? 7),
    'missedassigns' => (int)($config->missed_assign_threshold ?? 2),
    'quizdroppct' => number_format((float)($config->quiz_drop_pct_threshold ?? 20.0), 1, '.', ''),
    'hasupdatedat' => !empty($config->updated_at),
    'updatedat' => !empty($config->updated_at)
        ? userdate((int)$config->updated_at, get_string('strftimedatetimeshort', 'langconfig'))
        : '',
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_early_warning/course_settings', $contextdata);
echo $OUTPUT->footer();
