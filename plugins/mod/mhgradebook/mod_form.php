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
 * Settings form of the Exam gradebook activity.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use local_meetinghouse_transcript\class_move_engine;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\transcript_course;

/**
 * Settings form: a name, and which class of which program the gradebook is for.
 */
class mod_mhgradebook_mod_form extends moodleform_mod {
    /**
     * Defines the form.
     */
    protected function definition(): void {
        global $COURSE, $DB;

        $mform = $this->_form;
        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->setDefault('name', get_string('modulename', 'mhgradebook'));
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();

        $mform->addElement('header', 'classheader', get_string('class', 'mhgradebook'));
        $context = context_course::instance($COURSE->id);
        $groups = [0 => get_string('choosedots')];
        foreach (self::classes((int) $COURSE->id) as $group) {
            $groups[(int) $group->id] = format_string($group->name, true, ['context' => $context]);
        }
        $cohorts = [0 => get_string('cohort_auto', 'mhgradebook')];
        foreach (school_scope::cohorts('id, name') as $cohort) {
            $cohorts[(int) $cohort->id] = format_string($cohort->name);
        }
        // A value the person may not pick is still shown, or saving the form would change it behind their back.
        $group = (int) ($this->current->groupid ?? 0);
        $groups[$group] ??= format_string((string) groups_get_group_name($group), true, ['context' => $context]);
        $cohort = (int) ($this->current->cohortid ?? 0);
        $cohorts[$cohort] ??= format_string((string) $DB->get_field('cohort', 'name', ['id' => $cohort]));
        $mform->addElement('select', 'groupid', get_string('class', 'mhgradebook'), $groups);
        $mform->addHelpButton('groupid', 'class', 'mhgradebook');
        $mform->addElement('select', 'cohortid', get_string('cohort', 'mhgradebook'), $cohorts);
        $mform->addHelpButton('cohortid', 'cohort', 'mhgradebook');
        // A teacher who may edit the course must not point the gradebook at another class.
        if (!has_capability('local/meetinghouse_transcript:manageexamschemes', context_system::instance())) {
            $mform->hardFreeze(['groupid', 'cohortid']);
        }

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * A class or a program the person may not pick is refused, unless it was there already.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        global $COURSE;

        $errors = parent::validation($data, $files);
        $group = (int) ($data['groupid'] ?? 0);
        $cohort = (int) ($data['cohortid'] ?? 0);
        $allowed = self::classes((int) $COURSE->id);
        if ($group && $group !== (int) ($this->current->groupid ?? 0) && !isset($allowed[$group])) {
            $errors['groupid'] = get_string('err_noaccess', 'mhgradebook');
        }
        if ($cohort && $cohort !== (int) ($this->current->cohortid ?? 0) && !school_scope::can_see_cohort($cohort)) {
            $errors['cohortid'] = get_string('err_noaccess', 'mhgradebook');
        }
        return $errors;
    }

    /**
     * The classes a gradebook of this course can be for: its class groups, and in a transcript course the
     * groups that stand for the classes of the program. Nobody is moved into or out of those by hand, so
     * the lists for moving students leave them out.
     *
     * @param int $courseid
     * @return \stdClass[] group id => group
     */
    private static function classes(int $courseid): array {
        $groups = class_move_engine::course_groups($courseid);
        $cohortid = transcript_course::cohorts_for_courses([$courseid])[$courseid] ?? 0;
        if ($cohortid && school_scope::can_see_cohort((int) $cohortid)) {
            $groups += array_intersect_key(groups_get_all_groups($courseid), transcript_course::record_groups($courseid));
        }
        return $groups;
    }
}
