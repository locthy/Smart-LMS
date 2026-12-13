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

namespace local_deadline_extension;

defined('MOODLE_INTERNAL') || die();

/**
 * Event observers for cleaning up extension requests and stored attachments.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * Clean up all requests and stored files when a course is deleted.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;

        $courseid = (int) $event->objectid;
        $fs = get_file_storage();
        if (!empty($event->contextid)) {
            $fs->delete_area_files($event->contextid, 'local_deadline_extension', 'attachment');
        }
        $DB->delete_records('local_deadline_extension', ['courseid' => $courseid]);
    }

    /**
     * Clean up requests owned by a deleted user and clear reviewer references.
     *
     * @param \core\event\user_deleted $event
     */
    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;

        $userid = (int) $event->objectid;
        $records = $DB->get_records('local_deadline_extension', ['userid' => $userid], '', 'id, courseid, attachment_itemid');
        if ($records) {
            $fs = get_file_storage();
            foreach ($records as $record) {
                $coursecontext = \context_course::instance($record->courseid, IGNORE_MISSING);
                if ($coursecontext && $record->attachment_itemid) {
                    $fs->delete_area_files(
                        $coursecontext->id,
                        'local_deadline_extension',
                        'attachment',
                        $record->attachment_itemid
                    );
                }
            }
            $DB->delete_records('local_deadline_extension', ['userid' => $userid]);
        }

        // Preserve request records if only the reviewing teacher account was deleted.
        $DB->set_field('local_deadline_extension', 'reviewed_by', null, ['reviewed_by' => $userid]);
    }

    /**
     * Clean up requests linked to a deleted activity module.
     *
     * @param \core\event\course_module_deleted $event
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;

        $cmid = (int) $event->objectid;
        $modname = $event->other['modulename'] ?? '';
        $instanceid = (int) ($event->other['instanceid'] ?? 0);

        $records = [];
        if ($cmid > 0) {
            $records = $DB->get_records('local_deadline_extension', ['cmid' => $cmid]);
        }
        if (empty($records) && $modname && $instanceid > 0) {
            $records = $DB->get_records('local_deadline_extension', [
                'moduletype' => $modname,
                'instanceid' => $instanceid,
            ]);
        }

        if ($records) {
            $fs = get_file_storage();
            foreach ($records as $record) {
                $coursecontext = \context_course::instance($record->courseid, IGNORE_MISSING);
                if ($coursecontext && $record->attachment_itemid) {
                    $fs->delete_area_files(
                        $coursecontext->id,
                        'local_deadline_extension',
                        'attachment',
                        $record->attachment_itemid
                    );
                }
                $DB->delete_records('local_deadline_extension', ['id' => $record->id]);
            }
        }
    }
}
