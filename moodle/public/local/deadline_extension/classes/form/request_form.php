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

namespace local_deadline_extension\form;

use local_deadline_extension\extension_manager;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Student deadline extension request form.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_form extends \moodleform {
    /**
     * Define form fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $courseid = (int) $this->_customdata['courseid'];
        $activities = $this->_customdata['activities'] ?? [];
        $preselectcmid = (int) ($this->_customdata['preselectcmid'] ?? 0);
        $fileoptions = $this->_customdata['fileoptions'] ?? [];

        $mform->addElement('hidden', 'courseid', $courseid);
        $mform->setType('courseid', PARAM_INT);

        $options = [];
        $defaultcmid = 0;
        $defaultdeadline = time() + DAYSECS;

        foreach ($activities as $cmid => $act) {
            $typelabel = get_string('type_' . $act->moduletype, 'local_deadline_extension');
            $duelabel = $act->deadline > 0
                ? userdate($act->deadline)
                : get_string('no_deadline', 'local_deadline_extension');
            $options[$cmid] = "[{$typelabel}] {$act->name} — {$duelabel}";
            if ($defaultcmid === 0) {
                $defaultcmid = (int) $cmid;
            }
        }

        if ($preselectcmid > 0 && isset($activities[$preselectcmid])) {
            $defaultcmid = $preselectcmid;
        }
        if ($defaultcmid > 0 && $activities[$defaultcmid]->deadline > 0) {
            $defaultdeadline = $activities[$defaultcmid]->deadline + (2 * DAYSECS);
        }

        $mform->addElement('select', 'cmid', get_string('field_activity', 'local_deadline_extension'), $options);
        $mform->setType('cmid', PARAM_INT);
        $mform->addRule('cmid', null, 'required', null, 'client');
        if ($defaultcmid > 0) {
            $mform->setDefault('cmid', $defaultcmid);
        }

        $mform->addElement('date_time_selector', 'requested_deadline', get_string('field_requested_deadline', 'local_deadline_extension'));
        $mform->setDefault('requested_deadline', $defaultdeadline);
        $mform->addRule('requested_deadline', null, 'required', null, 'client');

        $mform->addElement('textarea', 'reason', get_string('field_reason', 'local_deadline_extension'), ['rows' => 5, 'cols' => 60]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->addRule('reason', null, 'required', null, 'client');
        $mform->addHelpButton('reason', 'field_reason', 'local_deadline_extension');

        $mform->addElement('filemanager', 'attachment_filemanager', get_string('field_attachment', 'local_deadline_extension'), null, $fileoptions);
        $mform->addHelpButton('attachment_filemanager', 'field_attachment', 'local_deadline_extension');

        $this->add_action_buttons(true, get_string('submit_request', 'local_deadline_extension'));
    }

    /**
     * Validate submitted form data.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        global $USER;

        $errors = parent::validation($data, $files);
        $courseid = (int) $this->_customdata['courseid'];
        $activities = $this->_customdata['activities'] ?? [];
        $cmid = (int) ($data['cmid'] ?? 0);

        if (!isset($activities[$cmid])) {
            $errors['cmid'] = get_string('error_invalid_activity', 'local_deadline_extension');
            return $errors;
        }

        $activity = $activities[$cmid];
        $requested = (int) ($data['requested_deadline'] ?? 0);

        if ($activity->deadline > 0 && $requested <= $activity->deadline) {
            $errors['requested_deadline'] = get_string(
                'error_deadline_not_extended',
                'local_deadline_extension',
                userdate($activity->deadline)
            );
        } else if ($activity->deadline === 0 && $requested <= time()) {
            $errors['requested_deadline'] = get_string(
                'error_deadline_not_extended',
                'local_deadline_extension',
                userdate(time())
            );
        } else if ($activity->opendate > 0 && $requested <= $activity->opendate) {
            $errors['requested_deadline'] = get_string(
                'error_deadline_before_open',
                'local_deadline_extension',
                userdate($activity->opendate)
            );
        }

        if (trim((string) ($data['reason'] ?? '')) === '') {
            $errors['reason'] = get_string('error_empty_reason', 'local_deadline_extension');
        }

        if (extension_manager::has_pending_request($courseid, (int) $USER->id, $activity->moduletype, (int) $activity->instanceid)) {
            $errors['cmid'] = get_string('error_duplicate_pending', 'local_deadline_extension');
        }

        return $errors;
    }
}
