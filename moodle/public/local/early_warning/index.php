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
 * Lecturer Early Warning Dashboard page entry point.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\dashboard_manager;
use local_early_warning\output\lecturer_dashboard;

$courseid = required_param('courseid', PARAM_INT);
$risk = optional_param('risk', dashboard_manager::FILTER_ALL, PARAM_ALPHA);
$search = optional_param('search', '', PARAM_TEXT);
$page = optional_param('page', 1, PARAM_INT);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:view', $context);

$normalizedrisk = dashboard_manager::normalize_filter($risk);
$cleansearch = trim($search);
$currentpage = max(1, $page);

$urlparams = ['courseid' => $course->id];
if ($normalizedrisk !== dashboard_manager::FILTER_ALL) {
    $urlparams['risk'] = $normalizedrisk;
}
if ($cleansearch !== '') {
    $urlparams['search'] = $cleansearch;
}
if ($currentpage > 1) {
    $urlparams['page'] = $currentpage;
}

$pageurl = new moodle_url('/local/early_warning/index.php', $urlparams);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(
    format_string($course->shortname, true, ['context' => $context])
    . ': '
    . get_string('dashboard_title', 'local_early_warning')
);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->add_body_class('local-ew-page-body');

$dashboarddata = dashboard_manager::get_course_dashboard_data(
    $course,
    $context,
    $normalizedrisk,
    $cleansearch,
    $currentpage,
    dashboard_manager::PER_PAGE
);
$renderable = new lecturer_dashboard($dashboarddata, $context);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template(
    'local_early_warning/lecturer_dashboard',
    $renderable->export_for_template($OUTPUT)
);
echo $OUTPUT->footer();
