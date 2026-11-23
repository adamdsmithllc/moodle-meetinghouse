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
 * Learner type manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\learner;

/**
 * Manages learner type templates (built-in + custom).
 */
class manager {
    /**
     * Get all learner types visible to the given institution. Returns
     * built-in types (institution_id IS NULL) plus any custom types
     * for this institution.
     *
     * @param int|null $institutionid If null, returns only built-in types
     * @return \stdClass[]
     */
    public static function get_all(?int $institutionid = null): array {
        global $DB;

        if ($institutionid === null) {
            return $DB->get_records(
                'local_meetinghouse_core_learner_types',
                ['institution_id' => null, 'is_system' => 1],
                'sortorder ASC, label ASC'
            );
        }

        // System types + custom types for this institution.
        $sql = "SELECT * FROM {local_meetinghouse_core_learner_types}
                 WHERE institution_id IS NULL OR institution_id = ?
              ORDER BY sortorder ASC, label ASC";
        return $DB->get_records_sql($sql, [$institutionid]);
    }

    /**
     * Get a learner type by its typekey.
     *
     * @param string $typekey
     * @param int|null $institutionid For disambiguating custom types with
     *                                the same key across institutions
     * @return \stdClass|null
     */
    public static function get_by_key(string $typekey, ?int $institutionid = null): ?\stdClass {
        global $DB;

        if ($institutionid === null) {
            $record = $DB->get_record(
                'local_meetinghouse_core_learner_types',
                ['typekey' => $typekey, 'institution_id' => null]
            );
            return $record ?: null;
        }

        // Prefer custom type for this institution, fall back to system.
        $record = $DB->get_record(
            'local_meetinghouse_core_learner_types',
            ['typekey' => $typekey, 'institution_id' => $institutionid]
        );
        if ($record) {
            return $record;
        }
        $record = $DB->get_record(
            'local_meetinghouse_core_learner_types',
            ['typekey' => $typekey, 'institution_id' => null]
        );
        return $record ?: null;
    }

    /**
     * Get a learner type by id.
     *
     * @param int $id
     * @return \stdClass|null
     */
    public static function get(int $id): ?\stdClass {
        global $DB;
        $record = $DB->get_record('local_meetinghouse_core_learner_types', ['id' => $id]);
        return $record ?: null;
    }

    /**
     * Decode the profile_field_template_json for a learner type.
     *
     * @param \stdClass $learnertype
     * @return array
     */
    public static function get_profile_fields(\stdClass $learnertype): array {
        if (empty($learnertype->profile_field_template_json)) {
            return [];
        }
        $decoded = json_decode($learnertype->profile_field_template_json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Decode the sub_classification_rules_json for a learner type.
     *
     * @param \stdClass $learnertype
     * @return array|null Null if no rules defined
     */
    public static function get_sub_classification_rules(\stdClass $learnertype): ?array {
        if (empty($learnertype->sub_classification_rules_json)) {
            return null;
        }
        $decoded = json_decode($learnertype->sub_classification_rules_json, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Create a custom learner type for an institution.
     *
     * @param int $institutionid
     * @param string $typekey
     * @param string $label
     * @param string $description
     * @param array $profilefields
     * @param array|null $subclassificationrules
     * @return int New id
     */
    public static function create_custom(
        int $institutionid,
        string $typekey,
        string $label,
        string $description,
        array $profilefields,
        ?array $subclassificationrules = null
    ): int {
        global $DB;

        $now = time();
        return $DB->insert_record('local_meetinghouse_core_learner_types', (object) [
            'institution_id' => $institutionid,
            'typekey' => $typekey,
            'label' => $label,
            'description' => $description,
            'profile_field_template_json' => json_encode($profilefields),
            'sub_classification_rules_json' => $subclassificationrules === null
                ? null : json_encode($subclassificationrules),
            'is_system' => 0,
            'sortorder' => 1000,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    /**
     * Update a learner type. System types can have sub_classification_rules
     * and profile_field_template updated but not typekey or is_system.
     *
     * @param int $id
     * @param array $data
     */
    public static function update(int $id, array $data): void {
        global $DB;

        unset(
            $data['id'],
            $data['typekey'],
            $data['is_system'],
            $data['timecreated'],
            $data['institution_id']
        );

        $data['id'] = $id;
        $data['timemodified'] = time();

        // Re-encode arrays if passed.
        if (isset($data['profile_fields']) && is_array($data['profile_fields'])) {
            $data['profile_field_template_json'] = json_encode($data['profile_fields']);
            unset($data['profile_fields']);
        }
        if (isset($data['sub_classification_rules']) && is_array($data['sub_classification_rules'])) {
            $data['sub_classification_rules_json'] = json_encode($data['sub_classification_rules']);
            unset($data['sub_classification_rules']);
        }

        $DB->update_record('local_meetinghouse_core_learner_types', (object) $data);
    }

    /**
     * Delete a custom learner type. System types cannot be deleted.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;

        $record = $DB->get_record('local_meetinghouse_core_learner_types', ['id' => $id], '*', MUST_EXIST);
        if ((int) $record->is_system === 1) {
            throw new \moodle_exception('cannotdeletesystemlearnertype', 'local_meetinghouse_core');
        }

        if ($DB->record_exists('local_meetinghouse_core_clients', ['learner_type_id' => $id])) {
            throw new \moodle_exception('learnertypeinuse', 'local_meetinghouse_core');
        }

        $DB->delete_records('local_meetinghouse_core_learner_types', ['id' => $id]);
    }
}
