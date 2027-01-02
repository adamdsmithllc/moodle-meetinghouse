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
 * Cohort setup wizard form.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Cohort setup wizard form.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class setup_form extends \moodleform {
    /**
     * What a new transcript course is made with. The custom data has settings (see
     * transcript_course_builder::plan()) and state, the mark of the plan shown above the form.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $settings = $this->_customdata['settings'];

        $mform->addElement('hidden', 'cohortid', $settings->cohortid);
        $mform->setType('cohortid', PARAM_INT);
        $mform->addElement('hidden', 'state', $this->_customdata['state']);
        $mform->setType('state', PARAM_ALPHANUM);

        // Course settings.
        $mform->addElement('header', 'course_header', get_string('course_settings', 'local_meetinghouse_transcript'));

        $mform->addElement(
            'text',
            'coursename',
            get_string('course_name', 'local_meetinghouse_transcript'),
            ['size' => 60]
        );
        $mform->setType('coursename', PARAM_TEXT);
        $mform->addHelpButton('coursename', 'course_name', 'local_meetinghouse_transcript');
        $mform->setDefault('coursename', $settings->coursename);

        // Category for the new course.
        $categories = \local_meetinghouse_transcript\school_scope::course_categories();
        $mform->addElement(
            'select',
            'categoryid',
            get_string('course_category', 'local_meetinghouse_transcript'),
            $categories
        );
        $mform->setDefault('categoryid', $settings->categoryid);

        // Schedule.
        $mform->addElement('header', 'schedule_header', get_string('schedule', 'local_meetinghouse_transcript'));

        $mform->addElement(
            'date_selector',
            'startdate',
            get_string('program_start', 'local_meetinghouse_transcript')
        );
        $mform->addElement(
            'date_selector',
            'enddate',
            get_string('program_end', 'local_meetinghouse_transcript')
        );
        $mform->setDefault('startdate', $settings->startdate);
        $mform->setDefault('enddate', $settings->enddate);

        // Days of week.
        $daynames = [
            0 => get_string('sun', 'local_meetinghouse_transcript'),
            1 => get_string('mon', 'local_meetinghouse_transcript'),
            2 => get_string('tue', 'local_meetinghouse_transcript'),
            3 => get_string('wed', 'local_meetinghouse_transcript'),
            4 => get_string('thu', 'local_meetinghouse_transcript'),
            5 => get_string('fri', 'local_meetinghouse_transcript'),
            6 => get_string('sat', 'local_meetinghouse_transcript'),
        ];
        $daychecks = [];
        foreach ($daynames as $num => $label) {
            $daychecks[] = $mform->createElement('advcheckbox', $num, '', $label);
        }
        $mform->addGroup(
            $daychecks,
            'days',
            get_string('active_days', 'local_meetinghouse_transcript'),
            '&nbsp;&nbsp;',
            true
        );
        foreach (array_keys($settings->days) as $d) {
            $mform->setDefault("days[{$d}]", 1);
        }

        $sessionopts = array_combine(range(1, 8), range(1, 8));
        $mform->addElement(
            'select',
            'sessions_per_day',
            get_string('sessions_per_day', 'local_meetinghouse_transcript'),
            $sessionopts
        );
        $mform->setDefault('sessions_per_day', $settings->sessions_per_day);

        // A session left without a time gets the usual one when the register is made.
        for ($i = 1; $i <= max(3, $settings->sessions_per_day); $i++) {
            $mform->addElement(
                'text',
                "session_{$i}_start",
                get_string('session_n_start', 'local_meetinghouse_transcript', $i),
                ['size' => 5]
            );
            $mform->setType("session_{$i}_start", PARAM_TEXT);
            $mform->setDefault("session_{$i}_start", $settings->{"session_{$i}_start"} ?? '');

            $mform->addElement(
                'text',
                "session_{$i}_end",
                get_string('session_n_end', 'local_meetinghouse_transcript', $i),
                ['size' => 5]
            );
            $mform->setType("session_{$i}_end", PARAM_TEXT);
            $mform->setDefault("session_{$i}_end", $settings->{"session_{$i}_end"} ?? '');
        }

        $this->add_action_buttons(false, get_string('create_hub_course', 'local_meetinghouse_transcript'));
    }

    /**
     * Check that the dates are in order and a day is chosen.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = [];
        if ($data['startdate'] >= $data['enddate']) {
            $errors['enddate'] = get_string('error_endbeforestart', 'local_meetinghouse_transcript');
        }
        // The register's own message: this form builds that register.
        if (!array_filter($data['days'] ?? [])) {
            $errors['days'] = get_string('error_no_days', 'mhattendance');
        }
        return $errors;
    }
}
