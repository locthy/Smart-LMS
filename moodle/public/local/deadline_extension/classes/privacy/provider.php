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

namespace local_deadline_extension\privacy;

use core_privacy\local\metadata\collection;

defined('MOODLE_INTERNAL') || die();

/**
 * Privacy Subsystem implementation for local_deadline_extension.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\provider {
    /**
     * Describe personal data stored by local_deadline_extension.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_deadline_extension',
            [
                'userid' => 'privacy:metadata:local_deadline_extension:userid',
                'courseid' => 'privacy:metadata:local_deadline_extension:courseid',
                'moduletype' => 'privacy:metadata:local_deadline_extension:moduletype',
                'instanceid' => 'privacy:metadata:local_deadline_extension:instanceid',
                'requested_deadline' => 'privacy:metadata:local_deadline_extension:requested_deadline',
                'approved_deadline' => 'privacy:metadata:local_deadline_extension:approved_deadline',
                'reason' => 'privacy:metadata:local_deadline_extension:reason',
                'status' => 'privacy:metadata:local_deadline_extension:status',
                'reviewed_by' => 'privacy:metadata:local_deadline_extension:reviewed_by',
                'review_note' => 'privacy:metadata:local_deadline_extension:review_note',
                'timecreated' => 'privacy:metadata:local_deadline_extension:timecreated',
            ],
            'privacy:metadata:local_deadline_extension'
        );

        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        return $collection;
    }
}
