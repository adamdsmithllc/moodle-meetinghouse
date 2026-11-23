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
 * Client create/edit form.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for creating or editing a client.
 */
class client_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        global $DB;

        $mform = $this->_form;
        $customdata = $this->_customdata;
        $institutionid = $customdata['institution_id'];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        // Name.
        $mform->addElement(
            'text',
            'name',
            get_string('clientname', 'local_meetinghouse_core'),
            ['size' => 60]
        );
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', null, 'maxlength', 255, 'client');

        // Short name.
        $mform->addElement(
            'text',
            'shortname',
            get_string('clientshortname', 'local_meetinghouse_core'),
            ['size' => 30]
        );
        $mform->setType('shortname', PARAM_TEXT);
        $mform->addRule('shortname', null, 'required', null, 'client');

        // Division dropdown (flat list with depth indicators).
        $divisions = $DB->get_records(
            'local_meetinghouse_core_divisions',
            ['institution_id' => $institutionid],
            'path ASC, sortorder ASC, name ASC'
        );
        $divisionoptions = [];
        foreach ($divisions as $d) {
            $indent = str_repeat('- ', (int) $d->depth);
            $divisionoptions[$d->id] = $indent . $d->name;
        }
        $mform->addElement(
            'select',
            'division_id',
            get_string('clientdivision', 'local_meetinghouse_core'),
            $divisionoptions
        );
        $mform->addRule('division_id', null, 'required', null, 'client');

        // Learner type dropdown.
        $learnertypes = \local_meetinghouse_core\learner\manager::get_all($institutionid);
        $ltoptions = [];
        foreach ($learnertypes as $lt) {
            $ltoptions[$lt->id] = $lt->label;
        }
        $mform->addElement(
            'select',
            'learner_type_id',
            get_string('clientlearnertype', 'local_meetinghouse_core'),
            $ltoptions
        );
        $mform->addRule('learner_type_id', null, 'required', null, 'client');

        // Status.
        $statusoptions = [
            'active' => get_string('clientstatus_active', 'local_meetinghouse_core'),
            'inactive' => get_string('clientstatus_inactive', 'local_meetinghouse_core'),
            'archived' => get_string('clientstatus_archived', 'local_meetinghouse_core'),
        ];
        $mform->addElement(
            'select',
            'status',
            get_string('clientstatus', 'local_meetinghouse_core'),
            $statusoptions
        );
        $mform->setDefault('status', 'active');

        // Optional idnumber.
        $mform->addElement('text', 'idnumber', get_string('idnumber'), ['size' => 30]);
        $mform->setType('idnumber', PARAM_TEXT);

        // Description.
        $mform->addElement(
            'textarea',
            'description',
            get_string('description'),
            ['rows' => 4, 'cols' => 60]
        );
        $mform->setType('description', PARAM_TEXT);

        // Contract dates.
        $mform->addElement(
            'date_selector',
            'contract_start',
            get_string('startdate'),
            ['optional' => true]
        );
        $mform->addElement(
            'date_selector',
            'contract_end',
            get_string('enddate'),
            ['optional' => true]
        );

        // Optional native language override.
        $mform->addElement(
            'text',
            'default_native_language',
            get_string('institution_defaultnativelanguage', 'local_meetinghouse_core'),
            ['size' => 5, 'placeholder' => 'en']
        );
        $mform->setType('default_native_language', PARAM_ALPHA);

        $this->add_action_buttons();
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

        global $DB;
        $existing = $DB->get_record('local_meetinghouse_core_clients', ['shortname' => $data['shortname']]);
        if ($existing && (int) $existing->id !== (int) ($data['id'] ?? 0)) {
            $errors['shortname'] = get_string('clientshortnameexists', 'local_meetinghouse_core');
        }

        if (
            !empty($data['contract_start']) && !empty($data['contract_end'])
                && $data['contract_end'] < $data['contract_start']
        ) {
            $errors['contract_end'] = get_string(
                'enddatebeforestart',
                'core_form',
                userdate($data['contract_start'])
            );
        }

        return $errors;
    }
}
