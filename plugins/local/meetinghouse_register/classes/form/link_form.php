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
 * Admin form to create a B2B partner registration link.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\form;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Admin form to create a B2B partner registration link.
 */
class link_form extends \moodleform {
    /**
     * Form elements: partner name, course and cohort.
     */
    protected function definition() {
        global $DB;
        $mform = $this->_form;

        $mform->addElement(
            'text',
            'name',
            get_string('link_partnername', 'local_meetinghouse_register'),
            ['size' => 50]
        );
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', get_string('required'), 'required', null, 'client');

        $mform->addElement(
            'course',
            'courseid',
            get_string('link_course', 'local_meetinghouse_register'),
            ['multiple' => false]
        );
        $mform->addHelpButton('courseid', 'link_course', 'local_meetinghouse_register');
        $default = (int) (get_config('local_meetinghouse_register', 'defaultcourseid') ?: 0);
        if ($default) {
            $mform->setDefault('courseid', $default);
        }

        $mform->addElement(
            'course',
            'extracourses',
            get_string('link_extracourses', 'local_meetinghouse_register'),
            ['multiple' => true]
        );
        $mform->addHelpButton('extracourses', 'link_extracourses', 'local_meetinghouse_register');

        // Existing cohorts, or create a fresh one named after the partner.
        // The page passes the cohorts the viewer's school may use; the
        // whole list is only for a caller that has not partitioned them.
        $cohorts = ['' => get_string('link_newcohort', 'local_meetinghouse_register')];
        $records = $this->_customdata['cohorts'] ?? $DB->get_records('cohort', null, 'name ASC', 'id, name');
        foreach ($records as $c) {
            $cohorts[$c->id] = format_string($c->name);
        }
        $mform->addElement(
            'select',
            'cohortid',
            get_string('link_cohort', 'local_meetinghouse_register'),
            $cohorts
        );
        $mform->addHelpButton('cohortid', 'link_cohort', 'local_meetinghouse_register');

        // Which school a fresh cohort belongs to, for a viewer of every school.
        $schools = $this->_customdata['schools'] ?? [];
        if ($schools) {
            $mform->addElement(
                'select',
                'tenantid',
                get_string('link_school', 'local_meetinghouse_register'),
                [0 => get_string('link_school_none', 'local_meetinghouse_register')] + $schools
            );
            $mform->addHelpButton('tenantid', 'link_school', 'local_meetinghouse_register');
        }

        $mform->addElement('advcheckbox', 'leadform', get_string('link_leadform', 'local_meetinghouse_register'));
        $mform->addHelpButton('leadform', 'link_leadform', 'local_meetinghouse_register');
        $mform->addElement(
            'textarea',
            'intro',
            get_string('link_intro', 'local_meetinghouse_register'),
            ['rows' => 4, 'cols' => 60]
        );
        $mform->setType('intro', PARAM_TEXT);
        $mform->addHelpButton('intro', 'link_intro', 'local_meetinghouse_register');
        $mform->hideIf('intro', 'leadform', 'eq', 0);

        $this->add_action_buttons(true, get_string('link_create', 'local_meetinghouse_register'));
    }

    /**
     * A link for leads, and a link into more courses, name the course to start in:
     * the site default is the course of the open registration, often a placement test.
     *
     * @param array $data
     * @param array $files
     * @return array Errors by field name
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $more = array_filter((array) ($data['extracourses'] ?? []));
        if (empty($data['courseid']) && (!empty($data['leadform']) || $more)) {
            $errors['courseid'] = get_string('link_needcourse', 'local_meetinghouse_register');
        }
        return $errors;
    }
}
