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

namespace local_meetinghouse_transcript\form;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Upload of a school's rating scales from a file.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class rating_scale_import_form extends \moodleform {
    /**
     * The fields.
     */
    protected function definition() {
        $mform = $this->_form;
        $component = 'local_meetinghouse_transcript';
        $mform->addElement('hidden', 'school', $this->_customdata['school']);
        $mform->setType('school', PARAM_INT);
        $mform->addElement(
            'filepicker',
            'scalefile',
            get_string('rscale_import_file', $component),
            null,
            ['accepted_types' => ['.json'], 'maxbytes' => 1048576]
        );
        $mform->addRule('scalefile', null, 'required', null, 'client');
        $mform->addElement('advcheckbox', 'replace', '', get_string('rscale_import_replace', $component));
        $this->add_action_buttons(false, get_string('rscale_import_go', $component));
    }
}
