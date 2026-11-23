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
 * Division type vocabulary manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\division;

/**
 * Manages the division-type vocabulary for an institution.
 */
class type_manager {
    /**
     * Seed the division-type vocabulary for an institution from defaults.
     *
     * @param int $institutionid
     * @param array $vocabulary List of entries with typekey, label, label_plural, sortorder
     */
    public static function seed(int $institutionid, array $vocabulary): void {
        global $DB;

        $now = time();
        foreach ($vocabulary as $entry) {
            $record = (object) [
                'institution_id' => $institutionid,
                'typekey' => $entry['typekey'],
                'label' => $entry['label'],
                'label_plural' => $entry['label_plural'],
                'sortorder' => $entry['sortorder'] ?? 0,
                'timecreated' => $now,
            ];
            $DB->insert_record('local_meetinghouse_core_division_types', $record);
        }
    }

    /**
     * Get all division types for an institution, ordered by sortorder.
     *
     * @param int $institutionid
     * @return \stdClass[]
     */
    public static function get_all(int $institutionid): array {
        global $DB;
        return $DB->get_records(
            'local_meetinghouse_core_division_types',
            ['institution_id' => $institutionid],
            'sortorder ASC, label ASC'
        );
    }

    /**
     * Create a new division type.
     *
     * @param int $institutionid
     * @param string $typekey Machine identifier
     * @param string $label
     * @param string $labelplural
     * @param int $sortorder
     * @return int New id
     */
    public static function create(
        int $institutionid,
        string $typekey,
        string $label,
        string $labelplural,
        int $sortorder = 0
    ): int {
        global $DB;

        if (
            $DB->record_exists(
                'local_meetinghouse_core_division_types',
                ['institution_id' => $institutionid, 'typekey' => $typekey]
            )
        ) {
            throw new \moodle_exception('divisiontypekeyexists', 'local_meetinghouse_core');
        }

        return $DB->insert_record('local_meetinghouse_core_division_types', (object) [
            'institution_id' => $institutionid,
            'typekey' => $typekey,
            'label' => $label,
            'label_plural' => $labelplural,
            'sortorder' => $sortorder,
            'timecreated' => time(),
        ]);
    }

    /**
     * Update an existing division type.
     *
     * @param int $id
     * @param array $data Fields to update
     */
    public static function update(int $id, array $data): void {
        global $DB;
        unset($data['id'], $data['institution_id'], $data['typekey'], $data['timecreated']);
        $data['id'] = $id;
        $DB->update_record('local_meetinghouse_core_division_types', (object) $data);
    }

    /**
     * Delete a division type. Fails if any division is using it.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;
        if ($DB->record_exists('local_meetinghouse_core_divisions', ['type_id' => $id])) {
            throw new \moodle_exception('divisiontypeinuse', 'local_meetinghouse_core');
        }
        $DB->delete_records('local_meetinghouse_core_division_types', ['id' => $id]);
    }

    /**
     * Get a division type by typekey.
     *
     * @param int $institutionid
     * @param string $typekey
     * @return \stdClass|null
     */
    public static function get_by_key(int $institutionid, string $typekey): ?\stdClass {
        global $DB;
        $record = $DB->get_record(
            'local_meetinghouse_core_division_types',
            ['institution_id' => $institutionid, 'typekey' => $typekey]
        );
        return $record ?: null;
    }
}
