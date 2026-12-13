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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Lecturer review form for approving or rejecting a deadline extension request.
 *
 * @package    local_deadline_extension
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_form extends \moodleform {
    /**
     * Define review form elements.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $courseid = (int) $this->_customdata['courseid'];
        $request = $this->_customdata['request'];

        $mform->addElement('hidden', 'courseid', $courseid);
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('hidden', 'id', (int) $request->id);
        $mform->setType('id', PARAM_INT);

        $decisions = [
            'approve' => get_string('decision_approve', 'local_deadline_extension'),
            'reject' => get_string('decision_reject', 'local_deadline_extension'),
        ];
        $mform->addElement('select', 'decision', get_string('field_decision', 'local_deadline_extension'), $decisions);
        $mform->setType('decision', PARAM_ALPHA);
        $mform->setDefault('decision', 'approve');

        $mform->addElement('date_time_selector', 'approved_deadline', get_string('field_approved_deadline', 'local_deadline_extension'));
        $mform->setDefault('approved_deadline', (int) $request->requested_deadline);
        $mform->hideIf('approved_deadline', 'decision', 'eq', 'reject');

        $mform->addElement('textarea', 'review_note', get_string('field_review_note', 'local_deadline_extension'), ['rows' => 4, 'cols' => 60]);
        $mform->setType('review_note', PARAM_TEXT);
        $mform->addHelpButton('review_note', 'field_review_note', 'local_deadline_extension');

        $this->add_action_buttons(true, get_string('submit_review', 'local_deadline_extension'));
    }

    /**
     * Validate review submission.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $request = $this->_customdata['request'];
        $opendate = (int) ($this->_customdata['opendate'] ?? 0);
        $decision = $data['decision'] ?? '';

        if (!in_array($decision, ['approve', 'reject'], true)) {
            $errors['decision'] = get_string('error_invalid_decision', 'local_deadline_extension');
            return $errors;
        }

        if ($decision === 'approve') {
            $approved = (int) ($data['approved_deadline'] ?? 0);
            $original = (int) $request->original_deadline;

            if ($original > 0 && $approved <= $original) {
                $errors['approved_deadline'] = get_string(
                    'error_deadline_not_extended',
                    'local_deadline_extension',
                    userdate($original)
                );
            } else if ($original === 0 && $approved <= time()) {
                $errors['approved_deadline'] = get_string(
                    'error_deadline_not_extended',
                    'local_deadline_extension',
                    userdate(time())
                );
            } else if ($opendate > 0 && $approved <= $opendate) {
                $errors['approved_deadline'] = get_string(
                    'error_deadline_before_open',
                    'local_deadline_extension',
                    userdate($opendate)
                );
            }
        }

        return $errors;
    }
}
