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
 * Transcript generation form.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Transcript generation form.
 *
 * Selects students from Moodle's enrolled users, filtered by cohort or
 * course group. Courses are selected from the user's enrollments.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class generate_form extends \moodleform {
    /**
     * Build the transcript generation form.
     */
    protected function definition(): void {
        $mform = $this->_form;

        // Selection mode.
        $mform->addElement(
            'header',
            'selection_header',
            get_string('select_students', 'local_meetinghouse_transcript')
        );

        $modes = [
            'user'    => get_string('mode_student', 'local_meetinghouse_transcript'),
            'cohort'  => get_string('mode_cohort', 'local_meetinghouse_transcript'),
            'group'   => get_string('mode_group', 'local_meetinghouse_transcript'),
        ];
        $mform->addElement('select', 'mode', get_string('selection_mode', 'local_meetinghouse_transcript'), $modes);
        $mform->setDefault('mode', 'user');

        // User selector. A site admin searches the whole site through the
        // core AJAX selector; a school member gets a fixed list of their
        // own school's students, since the core selector cannot be told
        // about schools and would offer every user on the site.
        $useropts = ['multiple' => true,
                     'noselectionstring' => get_string('search_students', 'local_meetinghouse_transcript')];
        $userchoices = [];
        if (\local_meetinghouse_transcript\school_scope::is_scoped()) {
            $userchoices = $this->get_student_options();
        } else {
            $useropts['ajax'] = 'core_user/form_user_selector';
        }
        $mform->addElement(
            'autocomplete',
            'userids',
            get_string('select_students', 'local_meetinghouse_transcript'),
            $userchoices,
            $useropts
        );
        $mform->hideIf('userids', 'mode', 'neq', 'user');

        // Cohort selector.
        $cohorts = $this->get_cohort_options();
        $mform->addElement(
            'select',
            'cohortid',
            get_string('select_cohort', 'local_meetinghouse_transcript'),
            ['' => get_string('choosedots')] + $cohorts
        );
        $mform->hideIf('cohortid', 'mode', 'neq', 'cohort');

        // Group selector: every course group with a student of the
        // viewer's school in it, every group on the site for a site admin.
        $groups = $this->get_group_options();
        $mform->addElement(
            'select',
            'groupid',
            get_string('select_group', 'local_meetinghouse_transcript'),
            ['' => get_string('choosedots')] + $groups
        );
        $mform->hideIf('groupid', 'mode', 'neq', 'group');

        // Course scope.
        $mform->addElement(
            'header',
            'course_header',
            get_string('course_scope', 'local_meetinghouse_transcript')
        );

        $courses = $this->get_course_options();
        $mform->addElement(
            'autocomplete',
            'courseids',
            get_string('select_courses', 'local_meetinghouse_transcript'),
            $courses,
            ['multiple' => true, 'noselectionstring' => get_string('all_courses', 'local_meetinghouse_transcript')]
        );
        $mform->addHelpButton('courseids', 'select_courses', 'local_meetinghouse_transcript');

        // Field selection.
        $mform->addElement(
            'header',
            'fields_header',
            get_string('select_fields', 'local_meetinghouse_transcript')
        );

        $fieldmenu = \local_meetinghouse_transcript\field_manager::get_field_menu();
        $defaults = \local_meetinghouse_transcript\field_manager::get_default_fields();

        $fieldchecks = [];
        foreach ($fieldmenu as $key => $label) {
            $fieldchecks[] = $mform->createElement('advcheckbox', $key, '', $label);
        }
        $mform->addGroup(
            $fieldchecks,
            'fields',
            get_string('include_fields', 'local_meetinghouse_transcript'),
            '<br>',
            true
        );

        foreach ($defaults as $key) {
            $mform->setDefault("fields[{$key}]", 1);
        }

        // Output format.
        $mform->addElement(
            'header',
            'output_header',
            get_string('output_options', 'local_meetinghouse_transcript')
        );

        $formats = [
            'pdf'         => get_string('format_pdf', 'local_meetinghouse_transcript'),
            'certificate' => get_string('format_certificate', 'local_meetinghouse_transcript'),
            'screen'      => get_string('format_screen', 'local_meetinghouse_transcript'),
            'csv'         => get_string('format_csv', 'local_meetinghouse_transcript'),
        ];
        $mform->addElement('select', 'format', get_string('output_format', 'local_meetinghouse_transcript'), $formats);
        $mform->setDefault('format', 'pdf');

        $mform->addElement(
            'advcheckbox',
            'individual_pdfs',
            get_string('individual_pdfs', 'local_meetinghouse_transcript'),
            get_string('individual_pdfs_desc', 'local_meetinghouse_transcript')
        );
        $mform->setDefault('individual_pdfs', 1);
        $mform->hideIf('individual_pdfs', 'mode', 'eq', 'user');
        $mform->hideIf('individual_pdfs', 'format', 'neq', 'pdf');

        $this->add_action_buttons(true, get_string('generate', 'local_meetinghouse_transcript'));
    }

    /**
     * Check that the chosen mode has the selection it needs.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = [];

        switch ($data['mode']) {
            case 'user':
                if (empty($data['userids'])) {
                    $errors['userids'] = get_string('error_no_students', 'local_meetinghouse_transcript');
                }
                break;
            case 'cohort':
                if (empty($data['cohortid'])) {
                    $errors['cohortid'] = get_string('error_no_cohort', 'local_meetinghouse_transcript');
                }
                break;
            case 'group':
                if (empty($data['groupid'])) {
                    $errors['groupid'] = get_string('error_no_group', 'local_meetinghouse_transcript');
                }
                break;
        }

        $hasfield = false;
        foreach ($data['fields'] ?? [] as $val) {
            if ($val) {
                $hasfield = true;
                break;
            }
        }
        if (!$hasfield) {
            $errors['fields'] = get_string('error_no_fields', 'local_meetinghouse_transcript');
        }

        return $errors;
    }

    /**
     * Cohorts of the viewer's school, keyed by id.
     *
     * @return array
     */
    private function get_cohort_options(): array {
        // Cohort mode offers only the viewer's school; generate.php refuses
        // any other id on submit.
        $cohorts = \local_meetinghouse_transcript\school_scope::cohorts();
        // Core prints option text as it is given, so names are escaped here.
        $opts = [];
        foreach ($cohorts as $c) {
            $opts[$c->id] = format_string($c->name);
        }
        return $opts;
    }

    /**
     * Students of the viewer's school, keyed by id.
     *
     * @return array
     */
    private function get_student_options(): array {
        global $DB;
        [$scopesql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql('u.id', 'gs');
        $namefields = implode(', ', array_map(fn($f) => "u.$f", \core_user\fields::get_name_fields()));
        $users = $DB->get_records_sql(
            "SELECT u.id, $namefields
               FROM {user} u
              WHERE u.deleted = 0 AND $scopesql
           ORDER BY u.lastname, u.firstname",
            $params
        );
        $opts = [];
        foreach ($users as $u) {
            $opts[$u->id] = s(fullname($u));
        }
        return $opts;
    }

    /**
     * Groups that hold students of the viewer's school, keyed by id.
     *
     * @return array
     */
    private function get_group_options(): array {
        global $DB;
        // A group belongs to a school through the students in it, the same
        // way the hub derives a class's school from its group.
        [$scopesql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql('gm.userid', 'gg');
        $where = 'WHERE ' . \local_meetinghouse_transcript\transcript_course::not_record_group_sql('g.id');
        $where .= $scopesql === ''
            ? ''
            : " AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = g.id AND $scopesql)";
        $groups = $DB->get_records_sql(
            "SELECT g.id, g.name, c.shortname AS coursename
               FROM {groups} g
               JOIN {course} c ON c.id = g.courseid
             $where
           ORDER BY c.shortname, g.name",
            $params
        );
        $opts = [];
        foreach ($groups as $g) {
            $opts[$g->id] = format_string($g->coursename) . '  -  ' . format_string($g->name);
        }
        return $opts;
    }

    /**
     * Courses that the viewer's school's students are enrolled in, keyed by id.
     *
     * @return array
     */
    private function get_course_options(): array {
        global $DB;
        // A school member is offered the courses their school's students are enrolled in. The
        // whole list would print every other school's course names.
        [$scopesql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql('ue.userid', 'gc');
        $where = 'c.id <> :siteid';
        $params['siteid'] = SITEID;
        if ($scopesql !== '') {
            $where .= " AND EXISTS (SELECT 1
                                      FROM {enrol} e
                                      JOIN {user_enrolments} ue ON ue.enrolid = e.id
                                     WHERE e.courseid = c.id AND $scopesql)";
        }
        $courses = $DB->get_records_sql(
            "SELECT c.id, c.fullname
               FROM {course} c
              WHERE $where
           ORDER BY c.fullname ASC",
            $params
        );
        $opts = [];
        foreach ($courses as $c) {
            $opts[$c->id] = format_string($c->fullname);
        }
        return $opts;
    }
}
