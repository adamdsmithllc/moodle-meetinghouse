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
 * Wizard step: institution type selection.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\wizard\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use local_meetinghouse_core\institution_type;

/**
 * Form for wizard step: institution type.
 */
class institution_type_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('html', \html_writer::tag(
            'p',
            get_string('wizard_institutiontype_help', 'local_meetinghouse_core')
        ));

        $radiogroup = [];
        foreach (institution_type::all_keys() as $key) {
            $radiogroup[] = $mform->createElement(
                'radio',
                'type_key',
                '',
                institution_type::get_label($key),
                $key
            );
        }
        $mform->addGroup(
            $radiogroup,
            'type_key_group',
            get_string('setupwizard_institutiontype', 'local_meetinghouse_core'),
            '<br>',
            false
        );
        $mform->addRule('type_key_group', null, 'required', null, 'client');

        $this->add_action_buttons(true, get_string(
            'setupwizard_continue',
            'local_meetinghouse_core'
        ));
    }
}
