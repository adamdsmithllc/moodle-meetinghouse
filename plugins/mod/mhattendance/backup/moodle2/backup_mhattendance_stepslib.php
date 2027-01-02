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
 * Backup structure steps for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Backup structure step for an mhattendance activity.
 */
class backup_mhattendance_activity_structure_step extends backup_activity_structure_step {
    /**
     * Defines the backup structure: sessions, attendance marks and behavior incidents.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        // Define elements.
        $activity = new backup_nested_element('mhattendance', ['id'], [
            'name', 'intro', 'introformat', 'cohortid', 'groupid',
            'startdate', 'enddate', 'sessions_per_day', 'days_of_week',
            'grade', 'timecreated', 'timemodified',
        ]);

        // The classes of a shared register. Which class of which course each one is stays behind: a copy of the
        // register is nobody's register until a class is put on it.
        $classes = new backup_nested_element('classes');
        $class = new backup_nested_element('class', ['id'], [
            'groupid', 'startdate', 'enddate', 'sessions_per_day', 'days_of_week', 'timecreated', 'timemodified',
        ]);

        $sessions = new backup_nested_element('sessions');
        $session = new backup_nested_element('session', ['id'], [
            'regclassid', 'sessionnumber', 'starttime', 'endtime',
        ]);

        $attendances = new backup_nested_element('attendances');
        // Without finalized and timefinalized a restored draft would come back as a final, locked mark.
        $attendance = new backup_nested_element('attendance', ['id'], [
            'userid', 'sessionnumber', 'sessdate', 'status',
            'remarks', 'takenby', 'finalized', 'timecreated', 'timefinalized', 'groupid',
        ]);

        $behaviors = new backup_nested_element('behaviors');
        // Behavior types are site-wide, so each incident carries its type's definition: the restore
        // finds the type by name on another site, or makes it there.
        $behavior = new backup_nested_element('behavior', ['id'], [
            'userid', 'typeid', 'sessdate', 'sessionnumber',
            'notes', 'createdby', 'timecreated',
            'typename', 'typededuction', 'typecompound',
        ]);

        // Build tree.
        $activity->add_child($classes);
        $classes->add_child($class);

        $activity->add_child($sessions);
        $sessions->add_child($session);

        $activity->add_child($attendances);
        $attendances->add_child($attendance);

        $activity->add_child($behaviors);
        $behaviors->add_child($behavior);

        // Data sources.
        $activity->set_source_table('mhattendance', ['id' => backup::VAR_ACTIVITYID]);
        $class->set_source_table('mhattendance_classes', ['instanceid' => backup::VAR_PARENTID], 'id ASC');
        $session->set_source_table('mhattendance_sessions', ['instanceid' => backup::VAR_PARENTID]);

        if ($userinfo) {
            $attendance->set_source_table('mhattendance_records', ['instanceid' => backup::VAR_PARENTID]);
            $behavior->set_source_sql(
                "SELECT b.*, bt.name AS typename, bt.deduction AS typededuction, bt.compound AS typecompound
                   FROM {mhattendance_behaviors} b
              LEFT JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
                  WHERE b.instanceid = ?",
                [backup::VAR_PARENTID]
            );
        }

        // The register's own group travels with the course's groups, so the restore can map it.
        $activity->annotate_ids('group', 'groupid');
        $class->annotate_ids('group', 'groupid');

        // User ID annotations.
        $attendance->annotate_ids('user', 'userid');
        $attendance->annotate_ids('user', 'takenby');
        $behavior->annotate_ids('user', 'userid');
        $behavior->annotate_ids('user', 'createdby');

        $activity->annotate_files('mod_mhattendance', 'intro', null);

        return $this->prepare_activity_structure($activity);
    }
}
