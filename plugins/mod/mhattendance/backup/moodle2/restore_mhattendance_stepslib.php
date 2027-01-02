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
 * Restore structure steps for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Restore structure step for an mhattendance activity.
 */
class restore_mhattendance_activity_structure_step extends restore_activity_structure_step {
    /**
     * Defines the paths to restore; marks and incidents only with user data.
     *
     * @return restore_path_element[]
     */
    protected function define_structure(): array {
        $userinfo = $this->get_setting_value('userinfo');

        $paths = [];
        $paths[] = new restore_path_element('mhattendance', '/activity/mhattendance');
        $paths[] = new restore_path_element(
            'mhattendance_class',
            '/activity/mhattendance/classes/class'
        );
        $paths[] = new restore_path_element(
            'mhattendance_session',
            '/activity/mhattendance/sessions/session'
        );

        if ($userinfo) {
            $paths[] = new restore_path_element(
                'mhattendance_records',
                '/activity/mhattendance/attendances/attendance'
            );
            $paths[] = new restore_path_element(
                'mhattendance_behavior',
                '/activity/mhattendance/behaviors/behavior'
            );
        }

        // Adds the element that maps the activity's context; without it no course with a register restores.
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restores the activity instance.
     *
     * @param array $data
     */
    protected function process_mhattendance($data): void {
        global $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->course = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();

        // The group id belongs to the source course. Use the restored group; a copy made inside the
        // same course without its groups keeps the group it already points at; otherwise the register
        // covers the whole course.
        if (!empty($data->groupid)) {
            $newgroupid = $this->get_mappingid('group', $data->groupid);
            if (
                !$newgroupid && $this->task->is_samesite()
                    && $DB->record_exists('groups', ['id' => $data->groupid, 'courseid' => $data->course])
            ) {
                $newgroupid = $data->groupid;
            }
            $data->groupid = $newgroupid ?: null;
        }

        // Cohorts are not part of a backup, so the id only means something on the site it came from.
        if (
            !empty($data->cohortid)
                && (!$this->task->is_samesite() || !$DB->record_exists('cohort', ['id' => $data->cohortid]))
        ) {
            $data->cohortid = null;
        }

        $newid = $DB->insert_record('mhattendance', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restores one class of a shared register.
     *
     * @param array $data
     */
    protected function process_mhattendance_class($data): void {
        global $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->instanceid = $this->get_new_parentid('mhattendance');
        $data->groupid = (int) $this->get_mappingid('group', $data->groupid);
        if (!$data->groupid) {
            // Without its group there is no class to show; its marks come back without one.
            return;
        }
        $this->set_mapping('mhattendance_class', $oldid, $DB->insert_record('mhattendance_classes', $data));
    }

    /**
     * Restores one session time row.
     *
     * @param array $data
     */
    protected function process_mhattendance_session($data): void {
        global $DB;
        $data = (object) $data;
        $data->instanceid = $this->get_new_parentid('mhattendance');
        if (!empty($data->regclassid)) {
            $data->regclassid = (int) $this->get_mappingid('mhattendance_class', $data->regclassid);
            if (!$data->regclassid) {
                return;
            }
        }
        $DB->insert_record('mhattendance_sessions', $data);
    }

    /**
     * Restores one attendance mark.
     *
     * @param array $data
     */
    protected function process_mhattendance_records($data): void {
        global $DB;
        $data = (object) $data;
        $data->instanceid = $this->get_new_parentid('mhattendance');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$data->userid) {
            // A mark with no student cannot be shown, and several of them would collide on the unique index.
            return;
        }
        $data->takenby = (int) $this->get_mappingid('user', $data->takenby);
        $data->groupid = empty($data->groupid) ? 0 : (int) $this->get_mappingid('group', $data->groupid);

        // Backups made before these fields were included held final marks only.
        if (!isset($data->finalized)) {
            $data->finalized = 1;
        }
        if (!isset($data->timefinalized)) {
            $data->timefinalized = $data->finalized ? (int) $data->timecreated : 0;
        }

        $DB->insert_record('mhattendance_records', $data);
    }

    /**
     * Restores one behavior incident.
     *
     * @param array $data
     */
    protected function process_mhattendance_behavior($data): void {
        global $DB;
        $data = (object) $data;
        $data->instanceid = $this->get_new_parentid('mhattendance');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!$data->userid) {
            return;
        }
        $data->createdby = (int) $this->get_mappingid('user', $data->createdby);

        $typeid = $this->resolve_behavior_type($data);
        if (!$typeid) {
            // An incident whose type cannot be found or rebuilt has no deduction and no name to show.
            return;
        }
        $data->typeid = $typeid;
        unset($data->typename, $data->typededuction, $data->typecompound);

        $DB->insert_record('mhattendance_behaviors', $data);
    }

    /**
     * The behavior type id to store for a restored incident on this site.
     *
     * Types are site-wide and are not part of the activity, so the id in the backup is only right on
     * the site it came from. Elsewhere the type is matched by name, and made (inactive, so it does not
     * join the list teachers pick from uninvited) when the site has none of that name.
     *
     * @param \stdClass $data The incident, with typename, typededuction and typecompound when the backup has them.
     * @return int 0 when the type cannot be resolved.
     */
    private function resolve_behavior_type(\stdClass $data): int {
        global $DB;
        static $made = [];

        $name = trim((string) ($data->typename ?? ''));

        if ($this->task->is_samesite()) {
            // Ids are never reused, so on its own site the id is still the type, renamed or not.
            if ($DB->record_exists('mhattendance_beh_types', ['id' => $data->typeid])) {
                return (int) $data->typeid;
            }
        }
        if ($name === '') {
            return 0;
        }
        if (isset($made[$name])) {
            return $made[$name];
        }

        $existing = $DB->get_records('mhattendance_beh_types', ['name' => $name], 'id ASC', 'id', 0, 1);
        if ($existing) {
            return $made[$name] = (int) reset($existing)->id;
        }

        $maxsort = (int) $DB->get_field_sql('SELECT MAX(sortorder) FROM {mhattendance_beh_types}');
        return $made[$name] = (int) $DB->insert_record('mhattendance_beh_types', (object) [
            'name' => $name,
            'deduction' => (float) ($data->typededuction ?? 1),
            'compound' => (int) ($data->typecompound ?? 0),
            'active' => 0,
            'sortorder' => $maxsort + 1,
            'timecreated' => time(),
        ]);
    }

    /**
     * Restores the intro files.
     */
    protected function after_execute(): void {
        $this->add_related_files('mod_mhattendance', 'intro', null);
    }
}
