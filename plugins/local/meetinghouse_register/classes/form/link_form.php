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

        $this->add_action_buttons(true, get_string('link_create', 'local_meetinghouse_register'));
    }
}
