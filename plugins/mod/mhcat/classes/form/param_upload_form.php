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
 * Upload form for a CSV file of item parameters.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhcat\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Upload form for a CSV file of item parameters. The file goes through the file picker and the
 * draft area, so the page never reads the request's files itself.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class param_upload_form extends \moodleform {
    /**
     * Form fields: the file and the action the items page dispatches on.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'action', 'uploadparams');
        $mform->setType('action', PARAM_ALPHA);

        $mform->addElement(
            'filepicker',
            'paramcsv',
            get_string('uploadparams', 'mhcat'),
            null,
            ['accepted_types' => ['.csv'], 'maxfiles' => 1]
        );
        $mform->addHelpButton('paramcsv', 'uploadparams', 'mhcat');
        $mform->addRule('paramcsv', null, 'required', null, 'client');

        $this->add_action_buttons(false, get_string('uploadparams_preview', 'mhcat'));
    }
}
