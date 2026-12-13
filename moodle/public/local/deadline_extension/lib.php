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
 * Library callbacks and File API serving for local_deadline_extension.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Serve supporting evidence files uploaded with deadline extension requests.
 *
 * @param stdClass $course Course object
 * @param stdClass|null $cm Course module object
 * @param context $context Context object
 * @param string $filearea File area name
 * @param array $args Extra arguments (itemid, path, filename)
 * @param bool $forcedownload Force download
 * @param array $options Additional options
 * @return bool False if file not found or access denied
 */
function local_deadline_extension_pluginfile(
    $course,
    $cm,
    $context,
    $filearea,
    $args,
    $forcedownload,
    array $options = []
): bool {
    global $DB, $USER;

    if ($context->contextlevel !== CONTEXT_COURSE) {
        return false;
    }
    if ($filearea !== \local_deadline_extension\extension_manager::FILEAREA_ATTACHMENT) {
        return false;
    }

    require_login($course, false);

    $itemid = (int) array_shift($args);
    $record = $DB->get_record('local_deadline_extension', ['id' => $itemid, 'courseid' => $course->id]);
    if (!$record) {
        return false;
    }

    $canreview = has_capability('local/deadline_extension:review', $context);
    $canviewown = has_capability('local/deadline_extension:viewown', $context) && ((int) $record->userid === (int) $USER->id);
    if (!$canreview && !$canviewown) {
        return false;
    }

    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_deadline_extension', $filearea, $itemid, $filepath, $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }

    send_stored_file($file, 0, 0, true, $options);
    return true;
}

/**
 * Add fallback course settings navigation links for deadline extensions.
 *
 * @param navigation_node $navigation
 * @param stdClass $course
 * @param context_course $context
 */
function local_deadline_extension_extend_navigation_course(
    navigation_node $navigation,
    stdClass $course,
    context_course $context
): void {
    if ((int) $course->id === SITEID) {
        return;
    }

    if (has_capability('local/deadline_extension:request', $context)) {
        $navigation->add(
            get_string('nav_request', 'local_deadline_extension'),
            new moodle_url('/local/deadline_extension/request.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'local_de_request_admin',
            new pix_icon('i/calendar', '')
        );
    }

    if (has_capability('local/deadline_extension:review', $context)) {
        $pending = \local_deadline_extension\extension_manager::count_pending_requests((int) $course->id);
        $label = $pending > 0
            ? get_string('nav_manage_count', 'local_deadline_extension', $pending)
            : get_string('nav_manage', 'local_deadline_extension');
        $navigation->add(
            $label,
            new moodle_url('/local/deadline_extension/manage.php', ['courseid' => $course->id]),
            navigation_node::TYPE_CUSTOM,
            null,
            'local_de_manage_admin',
            new pix_icon('i/checked', '')
        );
    }
}
