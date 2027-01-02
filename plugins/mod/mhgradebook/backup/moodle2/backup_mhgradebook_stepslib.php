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
 * Backup structure steps for mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Backup structure step for an Exam gradebook activity.
 */
class backup_mhgradebook_activity_structure_step extends backup_activity_structure_step {
    /**
     * Defines the backup structure: the settings only. The marks belong to the exam scheme, which no course backup holds.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $activity = new backup_nested_element('mhgradebook', ['id'], [
            'name', 'intro', 'introformat', 'groupid', 'cohortid', 'timecreated', 'timemodified',
        ]);
        $activity->set_source_table('mhgradebook', ['id' => backup::VAR_ACTIVITYID]);
        // The class group travels with the course's groups, so that the restore can find it.
        $activity->annotate_ids('group', 'groupid');
        $activity->annotate_files('mod_mhgradebook', 'intro', null);
        return $this->prepare_activity_structure($activity);
    }
}
