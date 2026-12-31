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
 * CSV export endpoint for the filtered Early Warning student roster.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_early_warning\dashboard_manager;

$courseid = required_param('courseid', PARAM_INT);
$risk = optional_param('risk', dashboard_manager::FILTER_ALL, PARAM_ALPHA);
$search = optional_param('search', '', PARAM_TEXT);

if ($courseid === SITEID) {
    throw new moodle_exception('invalidcourseid');
}

$course = get_course($courseid);
require_login($course);

$context = context_course::instance($course->id);
require_capability('local/early_warning:view', $context);

$normalizedrisk = dashboard_manager::normalize_filter($risk);
$rows = dashboard_manager::get_export_rows($course, $context, $normalizedrisk, trim($search));

$safeshort = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$course->shortname);
$filename = sprintf('early_warning_%s_%s_%s.csv', $safeshort, $normalizedrisk, date('Ymd_His'));

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
// UTF-8 BOM for proper Vietnamese rendering in Excel.
fwrite($out, "\xEF\xBB\xBF");

fputcsv($out, [
    'Student Name',
    'Student ID',
    'Risk Level',
    'Risk Score',
    'Week',
    'Max Inactivity (days)',
    'Top Factor 1',
    'Top Factor 2',
    'Top Factor 3',
    'Intervention Status',
]);

foreach ($rows as $row) {
    fputcsv($out, $row);
}

fclose($out);
exit;
