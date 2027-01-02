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
 * Restore structure steps for mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Restore structure step for an Exam gradebook activity.
 */
class restore_mhgradebook_activity_structure_step extends restore_activity_structure_step {
    /**
     * Defines the paths to restore.
     *
     * @return restore_path_element[]
     */
    protected function define_structure(): array {
        return $this->prepare_activity_structure([new restore_path_element('mhgradebook', '/activity/mhgradebook')]);
    }

    /**
     * Restores the activity instance.
     *
     * @param array $data
     */
    protected function process_mhgradebook($data): void {
        global $DB;

        $data = (object) $data;
        $data->course = $this->get_courseid();

        // The restored group; for a copy inside the same course without its groups, the group it already points at.
        $groupid = (int) $data->groupid;
        $data->groupid = (int) $this->get_mappingid('group', $groupid);
        if (
            !$data->groupid && $groupid && $this->task->is_samesite()
                && $DB->record_exists('groups', ['id' => $groupid, 'courseid' => $data->course])
        ) {
            $data->groupid = $groupid;
        }
        // Cohorts are in no backup, so the id means something only on the site it came from.
        if (!$this->task->is_samesite() || !$DB->record_exists('cohort', ['id' => (int) $data->cohortid])) {
            $data->cohortid = 0;
        }
        $this->apply_activity_instance($DB->insert_record('mhgradebook', $data));
    }

    /**
     * Restores the intro files.
     */
    protected function after_execute(): void {
        $this->add_related_files('mod_mhgradebook', 'intro', null);
    }
}
