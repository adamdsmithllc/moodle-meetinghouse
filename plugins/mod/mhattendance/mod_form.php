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
 * Activity settings form for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/course/moodleform_mod.php');

/**
 * Activity settings form.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class mod_mhattendance_mod_form extends moodleform_mod {
    /**
     * Defines the activity settings form.
     */
    protected function definition(): void {
        global $DB, $COURSE;
        $mform = $this->_form;

        // General settings.
        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $this->standard_intro_elements();

        // Enrollment scope.
        $mform->addElement(
            'header',
            'scope_header',
            get_string('enrollment_scope', 'mhattendance')
        );

        // Cohort selector. Schools are kept apart: a non-admin is offered
        // the cohorts of their own school only. A register already scoped to
        // another school's cohort keeps that value so a save does not
        // silently change it.
        $cohorts = \mod_mhattendance\school_guard::cohorts();
        $cohortopts = [0 => get_string('all')];
        foreach ($cohorts as $c) {
            $cohortopts[$c->id] = format_string($c->name);
        }
        $current = (int) ($this->current->cohortid ?? 0);
        if ($current && !isset($cohortopts[$current])) {
            $cohortopts[$current] = format_string(
                (string) $DB->get_field('cohort', 'name', ['id' => $current])
            );
        }
        $mform->addElement(
            'select',
            'cohortid',
            get_string('cohort', 'mhattendance'),
            $cohortopts
        );
        $mform->addHelpButton('cohortid', 'cohort', 'mhattendance');

        // Group selector (groups within this course).
        $groups = groups_get_all_groups($COURSE->id);
        $groupopts = [0 => get_string('allgroups', 'mhattendance')];
        foreach ($groups as $g) {
            $groupopts[$g->id] = format_string($g->name, true, ['context' => context_course::instance($COURSE->id)]);
        }
        $mform->addElement(
            'select',
            'groupid',
            get_string('group', 'mhattendance'),
            $groupopts
        );
        $mform->addHelpButton('groupid', 'group', 'mhattendance');

        // Schedule.
        $mform->addElement(
            'header',
            'schedule_header',
            get_string('schedule', 'mhattendance')
        );

        $mform->addElement(
            'date_selector',
            'startdate',
            get_string('startdate', 'mhattendance')
        );
        // Optional because a register the hub creates with no end date stores
        // 0, which a plain selector would show as today, so the first save
        // would end the register that day. A new register starts dated.
        $mform->addElement(
            'date_selector',
            'enddate',
            get_string('enddate', 'mhattendance'),
            ['optional' => true]
        );
        $mform->setDefault('enddate', time());

        // Days of week checkboxes.
        $daynames = [
            0 => get_string('sun', 'mhattendance'),
            1 => get_string('mon', 'mhattendance'),
            2 => get_string('tue', 'mhattendance'),
            3 => get_string('wed', 'mhattendance'),
            4 => get_string('thu', 'mhattendance'),
            5 => get_string('fri', 'mhattendance'),
            6 => get_string('sat', 'mhattendance'),
        ];
        $daychecks = [];
        foreach ($daynames as $num => $label) {
            $daychecks[] = $mform->createElement('advcheckbox', $num, '', $label);
        }
        $mform->addGroup(
            $daychecks,
            'days',
            get_string('days_of_week', 'mhattendance'),
            '&nbsp;&nbsp;',
            true
        );
        // Default: the site's teaching week from the core plugin's setting.
        foreach (\mod_mhattendance\api::default_days() as $d) {
            $mform->setDefault("days[{$d}]", 1);
        }

        // Number of sessions per day.
        $sessionopts = array_combine(range(1, 8), range(1, 8));
        $mform->addElement(
            'select',
            'sessions_per_day',
            get_string('sessions_per_day', 'mhattendance'),
            $sessionopts
        );
        $mform->setDefault('sessions_per_day', 3);

        // Session times.
        $mform->addElement(
            'header',
            'times_header',
            get_string('session_times', 'mhattendance')
        );

        // Generate time fields for up to 8 sessions.
        // JavaScript will show/hide based on sessions_per_day.
        $defaults = [
            1 => ['08:00', '09:30'],
            2 => ['09:45', '11:15'],
            3 => ['11:30', '13:00'],
            4 => ['13:30', '15:00'],
            5 => ['15:15', '16:45'],
            6 => ['17:00', '18:30'],
            7 => ['18:45', '20:15'],
            8 => ['20:30', '22:00'],
        ];

        for ($i = 1; $i <= 8; $i++) {
            $mform->addElement(
                'text',
                "session_{$i}_start",
                get_string('session_n_start', 'mhattendance', $i),
                ['size' => '5', 'placeholder' => get_string('time_placeholder', 'mhattendance')]
            );
            $mform->setType("session_{$i}_start", PARAM_TEXT);
            $mform->setDefault("session_{$i}_start", $defaults[$i][0]);

            $mform->addElement(
                'text',
                "session_{$i}_end",
                get_string('session_n_end', 'mhattendance', $i),
                ['size' => '5', 'placeholder' => get_string('time_placeholder', 'mhattendance')]
            );
            $mform->setType("session_{$i}_end", PARAM_TEXT);
            $mform->setDefault("session_{$i}_end", $defaults[$i][1]);

            // Hide if session count is less than this.
            if ($i > 1) {
                for ($j = 1; $j < $i; $j++) {
                    $mform->hideIf("session_{$i}_start", 'sessions_per_day', 'eq', $j);
                    $mform->hideIf("session_{$i}_end", 'sessions_per_day', 'eq', $j);
                }
            }
        }

        // Standard course module elements.
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Pre-process form data for editing.
     *
     * @param array $defaultvalues
     */
    public function data_preprocessing(&$defaultvalues): void {
        global $DB;

        // Every day is set either way, or the default days would
        // tick days the register has switched off.
        if (isset($defaultvalues['days_of_week'])) {
            $activedays = array_map(
                'intval',
                array_filter(array_map('trim', explode(',', $defaultvalues['days_of_week'])), 'strlen')
            );
            for ($d = 0; $d <= 6; $d++) {
                $defaultvalues["days[{$d}]"] = in_array($d, $activedays, true) ? 1 : 0;
            }
        }

        // Load session times.
        if (!empty($defaultvalues['id'])) {
            $sessions = $DB->get_records(
                'mhattendance_sessions',
                ['instanceid' => $defaultvalues['id']],
                'sessionnumber ASC'
            );
            foreach ($sessions as $s) {
                $defaultvalues["session_{$s->sessionnumber}_start"] = $s->starttime;
                $defaultvalues["session_{$s->sessionnumber}_end"] = $s->endtime;
            }
        }
    }

    /**
     * Validate form data.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);

        // A posted cohort id outside the viewer's school is refused, unless
        // it is the one the register already carries.
        $cohortid = (int) ($data['cohortid'] ?? 0);
        $current = (int) ($this->current->cohortid ?? 0);
        if (
            $cohortid && $cohortid !== $current
                && !\mod_mhattendance\school_guard::can_see_cohort($cohortid)
        ) {
            $errors['cohortid'] = get_string('cohort_notyours', 'mhattendance');
        }

        if ($data['enddate'] && $data['startdate'] >= $data['enddate']) {
            $errors['enddate'] = get_string('error_endbeforestart', 'mhattendance');
        }

        // Validate session times.
        $numperiods = (int) $data['sessions_per_day'];
        for ($i = 1; $i <= $numperiods; $i++) {
            $start = $data["session_{$i}_start"] ?? '';
            $end = $data["session_{$i}_end"] ?? '';

            if (!preg_match('/^\d{2}:\d{2}$/', $start)) {
                $errors["session_{$i}_start"] = get_string('error_invalid_time', 'mhattendance');
            }
            if (!preg_match('/^\d{2}:\d{2}$/', $end)) {
                $errors["session_{$i}_end"] = get_string('error_invalid_time', 'mhattendance');
            }
        }

        // Check at least one day selected.
        $hasday = false;
        foreach ($data['days'] ?? [] as $val) {
            if ($val) {
                $hasday = true;
                break;
            }
        }
        if (!$hasday) {
            $errors['days'] = get_string('error_no_days', 'mhattendance');
        }

        return $errors;
    }
}
