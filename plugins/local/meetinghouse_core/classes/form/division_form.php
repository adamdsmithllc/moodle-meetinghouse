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
 * Division create/edit form.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * Form for creating or editing a division node.
 */
class division_form extends \moodleform {
    /**
     * Form definition.
     */
    protected function definition() {
        $mform = $this->_form;
        $customdata = $this->_customdata;
        $institutionid = $customdata['institution_id'];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);

        $mform->addElement('hidden', 'institution_id', $institutionid);
        $mform->setType('institution_id', PARAM_INT);

        // Division type (from vocabulary).
        $types = \local_meetinghouse_core\division\type_manager::get_all($institutionid);
        $typeoptions = [];
        foreach ($types as $t) {
            $typeoptions[$t->id] = $t->label;
        }
        $mform->addElement(
            'select',
            'type_id',
            get_string('divisiontype', 'local_meetinghouse_core'),
            $typeoptions
        );
        $mform->addRule('type_id', null, 'required', null, 'client');

        // Name.
        $mform->addElement(
            'text',
            'name',
            get_string('divisionname', 'local_meetinghouse_core'),
            ['size' => 60]
        );
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', null, 'maxlength', 255, 'client');

        // Short name.
        $mform->addElement(
            'text',
            'shortname',
            get_string('divisionshortname', 'local_meetinghouse_core'),
            ['size' => 30]
        );
        $mform->setType('shortname', PARAM_TEXT);
        $mform->addRule('shortname', null, 'required', null, 'client');
        $mform->addRule('shortname', null, 'maxlength', 100, 'client');

        // Parent division (tree dropdown).
        $parentoptions = [0 => get_string('divisionnoparent', 'local_meetinghouse_core')];
        $alldivisions = self::build_division_tree_options(
            $institutionid,
            $customdata['id'] ?? null
        );
        $parentoptions = $parentoptions + $alldivisions;
        $mform->addElement(
            'select',
            'parent_id',
            get_string('divisionparent', 'local_meetinghouse_core'),
            $parentoptions
        );
        $mform->setType('parent_id', PARAM_INT);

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

        $this->add_action_buttons();
    }

    /**
     * Build a list of division options for the parent dropdown, indented
     * by depth, excluding the current division and its descendants (to
     * prevent selecting a parent that would create a cycle).
     *
     * @param int $institutionid
     * @param int|null $excludeid Division id to exclude (current edit target)
     * @return array id => indented label
     */
    private static function build_division_tree_options(
        int $institutionid,
        ?int $excludeid
    ): array {
        global $DB;

        $divisions = $DB->get_records(
            'local_meetinghouse_core_divisions',
            ['institution_id' => $institutionid],
            'path ASC, sortorder ASC, name ASC'
        );

        $excludepaths = [];
        if ($excludeid !== null && isset($divisions[$excludeid])) {
            $excludepaths[] = $divisions[$excludeid]->path;
        }

        $options = [];
        foreach ($divisions as $d) {
            // Skip self and descendants.
            $skip = false;
            foreach ($excludepaths as $ep) {
                if ($d->path === $ep || strpos($d->path, $ep . '/') === 0) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            $indent = str_repeat('- ', (int) $d->depth);
            $options[$d->id] = $indent . $d->name;
        }
        return $options;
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

        // Shortname uniqueness within institution.
        global $DB;
        $conditions = [
            'institution_id' => $data['institution_id'],
            'shortname' => $data['shortname'],
        ];
        $existing = $DB->get_record('local_meetinghouse_core_divisions', $conditions);
        if ($existing && (int) $existing->id !== (int) ($data['id'] ?? 0)) {
            $errors['shortname'] = get_string('shortnametaken', 'core');
        }

        return $errors;
    }
}
