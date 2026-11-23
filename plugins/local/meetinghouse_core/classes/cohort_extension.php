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
 * Cohort extension manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * Manages the local_meetinghouse_core_cohorts extension table: per-cohort client reference,
 * program metadata, and grade category linking.
 *
 * Each record in local_meetinghouse_core_cohorts is tied 1:1 to a standard Moodle cohort in mdl_cohort.
 */
class cohort_extension {
    /**
     * Attach extension data to an existing Moodle cohort.
     *
     * @param int $cohortid Moodle cohort id
     * @param int $clientid
     * @param array $data Optional: program_key, program_label, start_date,
     *                    end_date, linked_grade_category_id,
     *                    fallback_to_course_total, settings_json
     * @return int local_meetinghouse_core_cohorts record id
     */
    public static function attach(int $cohortid, int $clientid, array $data = []): int {
        global $DB;

        if ($DB->record_exists('local_meetinghouse_core_cohorts', ['cohortid' => $cohortid])) {
            throw new \moodle_exception('cohortalreadyextended', 'local_meetinghouse_core');
        }

        $now = time();
        $record = (object) array_merge([
            'cohortid' => $cohortid,
            'client_id' => $clientid,
            'fallback_to_course_total' => 1,
        ], $data);
        $record->timecreated = $now;
        $record->timemodified = $now;

        return $DB->insert_record('local_meetinghouse_core_cohorts', $record);
    }

    /**
     * Update extension data for a cohort.
     *
     * @param int $cohortid Moodle cohort id
     * @param array $data
     */
    public static function update(int $cohortid, array $data): void {
        global $DB;

        $record = $DB->get_record('local_meetinghouse_core_cohorts', ['cohortid' => $cohortid], '*', MUST_EXIST);

        unset($data['id'], $data['cohortid'], $data['timecreated']);
        $data['id'] = $record->id;
        $data['timemodified'] = time();
        $DB->update_record('local_meetinghouse_core_cohorts', (object) $data);
    }

    /**
     * Remove extension data for a cohort (does not delete the Moodle cohort).
     *
     * @param int $cohortid
     */
    public static function detach(int $cohortid): void {
        global $DB;
        $DB->delete_records('local_meetinghouse_core_cohorts', ['cohortid' => $cohortid]);
    }

    /**
     * Get extension data for a cohort, or null if not extended.
     *
     * @param int $cohortid
     * @return \stdClass|null
     */
    public static function get(int $cohortid): ?\stdClass {
        global $DB;
        $record = $DB->get_record('local_meetinghouse_core_cohorts', ['cohortid' => $cohortid]);
        return $record ?: null;
    }

    /**
     * Get all cohorts for a client.
     *
     * @param int $clientid
     * @return \stdClass[] Joined with mdl_cohort for name/description
     */
    public static function get_for_client(int $clientid): array {
        global $DB;

        $sql = "SELECT mhc.*, c.name AS cohort_name, c.idnumber AS cohort_idnumber,
                       c.description AS cohort_description
                  FROM {local_meetinghouse_core_cohorts} mhc
                  JOIN {cohort} c ON c.id = mhc.cohortid
                 WHERE mhc.client_id = ?
              ORDER BY mhc.start_date DESC, c.name ASC";
        return $DB->get_records_sql($sql, [$clientid]);
    }

    /**
     * Get the effective grade source for a cohort.
     *
     * @param int $cohortid
     * @return array{source: string, category_id: ?int, fallback: bool}
     *         source is 'linked_category', 'course_total', or 'none'
     */
    public static function get_grade_source(int $cohortid): array {
        $ext = self::get($cohortid);
        if (!$ext) {
            return ['source' => 'course_total', 'category_id' => null, 'fallback' => false];
        }

        if (!empty($ext->linked_grade_category_id)) {
            return [
                'source' => 'linked_category',
                'category_id' => (int) $ext->linked_grade_category_id,
                'fallback' => (bool) $ext->fallback_to_course_total,
            ];
        }

        if ((int) $ext->fallback_to_course_total === 1) {
            return ['source' => 'course_total', 'category_id' => null, 'fallback' => false];
        }

        return ['source' => 'none', 'category_id' => null, 'fallback' => false];
    }
}
