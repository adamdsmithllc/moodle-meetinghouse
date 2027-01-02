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
 * The form that flags an exam score for an academic integrity breach, or lifts the flag.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

use local_meetinghouse_transcript\exam_integrity;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * A note, the evidence, and the buttons that fit the score's state.
 *
 * Custom data: examid, userid, flagged.
 */
class exam_integrity_form extends \moodleform {
    /**
     * Build the form.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $flagged = $this->_customdata['flagged'];
        $component = 'local_meetinghouse_transcript';

        foreach (['examid', 'userid'] as $field) {
            $mform->addElement('hidden', $field, $this->_customdata[$field]);
            $mform->setType($field, PARAM_INT);
        }
        $mform->addElement(
            'filemanager',
            'evidence',
            get_string('es_int_evidence', $component),
            null,
            exam_integrity::FILE_OPTIONS
        );
        $mform->addHelpButton('evidence', 'es_int_evidence', $component);
        if ($flagged) {
            $mform->addElement('submit', 'savefiles', get_string('es_int_savefiles', $component));
        }

        $note = $flagged ? 'es_int_liftnote' : 'es_int_note';
        $mform->addElement('textarea', 'note', get_string($note, $component), ['rows' => 4, 'cols' => 70]);
        $mform->setType('note', PARAM_TEXT);
        $mform->addHelpButton('note', $note, $component);

        $mform->addGroup([
            $flagged
                ? $mform->createElement('submit', 'lift', get_string('es_int_lift', $component))
                : $mform->createElement('submit', 'flag', get_string('es_int_flag', $component)),
            $mform->createElement('cancel'),
        ], 'buttons', '', ' ', false);
    }

    /**
     * Flagging and lifting both need a note.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if ((!empty($data['flag']) || !empty($data['lift'])) && trim($data['note']) === '') {
            $errors['note'] = get_string('es_err_flag_note', 'local_meetinghouse_transcript');
        }
        return $errors;
    }
}
