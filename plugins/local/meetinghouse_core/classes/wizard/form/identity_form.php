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
 * Wizard step: institution identity.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\wizard\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for wizard step: institution name, shortname, colors, timezone.
 */
class identity_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;

        $mform->addElement(
            'text',
            'name',
            get_string('institution_name', 'local_meetinghouse_core'),
            ['size' => 60]
        );
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', null, 'maxlength', 255, 'client');

        $mform->addElement(
            'text',
            'shortname',
            get_string('institution_shortname', 'local_meetinghouse_core'),
            ['size' => 20]
        );
        $mform->setType('shortname', PARAM_TEXT);
        $mform->addRule('shortname', null, 'required', null, 'client');
        $mform->addRule('shortname', null, 'maxlength', 50, 'client');
        $mform->addHelpButton(
            'shortname',
            'institution_shortname',
            'local_meetinghouse_core'
        );

        $mform->addElement(
            'text',
            'primary_color',
            get_string('institution_primarycolor', 'local_meetinghouse_core'),
            ['size' => 10, 'placeholder' => '#1a5490']
        );
        $mform->setType('primary_color', PARAM_TEXT);
        $mform->setDefault('primary_color', '#1a5490');

        // Timezone dropdown.
        $timezones = \core_date::get_list_of_timezones(null, true);
        $mform->addElement(
            'select',
            'timezone',
            get_string('institution_timezone', 'local_meetinghouse_core'),
            $timezones
        );
        $mform->setDefault('timezone', \core_date::get_server_timezone());

        // Default UI language.
        $translations = get_string_manager()->get_list_of_translations();
        $mform->addElement(
            'select',
            'default_language',
            get_string('institution_defaultlanguage', 'local_meetinghouse_core'),
            $translations
        );
        $mform->setDefault('default_language', 'en');

        // Default native language (student-facing).
        $mform->addElement(
            'text',
            'default_native_language',
            get_string('institution_defaultnativelanguage', 'local_meetinghouse_core'),
            ['size' => 5, 'placeholder' => 'en']
        );
        $mform->setType('default_native_language', PARAM_ALPHA);
        $mform->setDefault('default_native_language', 'en');
        $mform->addHelpButton(
            'default_native_language',
            'institution_defaultnativelanguage',
            'local_meetinghouse_core'
        );

        $mform->addElement(
            'advcheckbox',
            'show_native_name_field',
            get_string('institution_shownativenamefield', 'local_meetinghouse_core')
        );
        $mform->setDefault('show_native_name_field', 1);

        $mform->addElement(
            'text',
            'placement_course_shortname',
            get_string('institution_placementcourse', 'local_meetinghouse_core'),
            ['size' => 30]
        );
        $mform->setType('placement_course_shortname', PARAM_TEXT);
        $mform->setDefault(
            'placement_course_shortname',
            \local_meetinghouse_core\institution::DEFAULT_PLACEMENT_SHORTNAME
        );
        $mform->addHelpButton(
            'placement_course_shortname',
            'institution_placementcourse',
            'local_meetinghouse_core'
        );

        $this->add_action_buttons(true, get_string(
            'setupwizard_continue',
            'local_meetinghouse_core'
        ));
    }

    /**
     * Form validation.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        // Primary color should be a valid hex color.
        if (!empty($data['primary_color'])) {
            if (!preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $data['primary_color'])) {
                $errors['primary_color'] = get_string(
                    'invalidhexcolor',
                    'local_meetinghouse_core'
                );
            }
        }

        return $errors;
    }
}
