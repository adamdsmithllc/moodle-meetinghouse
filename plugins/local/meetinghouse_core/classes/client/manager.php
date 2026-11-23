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
 * Client manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\client;

/**
 * CRUD for clients (contract/service entities attached to a division,
 * with assigned learner type).
 */
class manager {
    /**
     * Create a client.
     *
     * @param array $data Must include: division_id, learner_type_id, name, shortname
     * @return int New client id
     */
    public static function create(array $data): int {
        global $DB;

        foreach (['division_id', 'learner_type_id', 'name', 'shortname'] as $required) {
            if (empty($data[$required])) {
                throw new \coding_exception("Missing required field: $required");
            }
        }

        if ($DB->record_exists('local_meetinghouse_core_clients', ['shortname' => $data['shortname']])) {
            throw new \moodle_exception('clientshortnameexists', 'local_meetinghouse_core');
        }

        $now = time();
        $record = (object) $data;
        $record->status = $data['status'] ?? 'active';
        $record->timecreated = $now;
        $record->timemodified = $now;

        return $DB->insert_record('local_meetinghouse_core_clients', $record);
    }

    /**
     * Update a client.
     *
     * @param int $id
     * @param array $data
     */
    public static function update(int $id, array $data): void {
        global $DB;

        unset($data['timecreated']);
        $data['id'] = $id;
        $data['timemodified'] = time();
        $DB->update_record('local_meetinghouse_core_clients', (object) $data);
    }

    /**
     * Delete (archive) a client. Hard delete requires no dependent cohorts.
     *
     * @param int $id
     * @param bool $hard If true, attempt hard delete; fails if cohorts reference this client
     */
    public static function delete(int $id, bool $hard = false): void {
        global $DB;

        if ($hard) {
            if ($DB->record_exists('local_meetinghouse_core_cohorts', ['client_id' => $id])) {
                throw new \moodle_exception('clienthascohorts', 'local_meetinghouse_core');
            }
            $DB->delete_records('local_meetinghouse_core_clients', ['id' => $id]);
            return;
        }

        self::update($id, ['status' => 'archived']);
    }

    /**
     * Get a client by id.
     *
     * @param int $id
     * @return \stdClass|null
     */
    public static function get(int $id): ?\stdClass {
        global $DB;
        $record = $DB->get_record('local_meetinghouse_core_clients', ['id' => $id]);
        return $record ?: null;
    }

    /**
     * Get all clients at a specific division (not descendants).
     *
     * @param int $divisionid
     * @param string|null $status Filter by status, or null for all
     * @return \stdClass[]
     */
    public static function get_at_division(int $divisionid, ?string $status = 'active'): array {
        global $DB;

        $conditions = ['division_id' => $divisionid];
        if ($status !== null) {
            $conditions['status'] = $status;
        }
        return $DB->get_records('local_meetinghouse_core_clients', $conditions, 'name ASC');
    }

    /**
     * Get all clients under a division subtree (descendants inclusive).
     *
     * @param int $divisionid
     * @param string|null $status
     * @return \stdClass[]
     */
    public static function get_under_division(int $divisionid, ?string $status = 'active'): array {
        global $DB;

        $division = $DB->get_record('local_meetinghouse_core_divisions', ['id' => $divisionid], 'id, path', MUST_EXIST);
        $likepattern = $DB->sql_like_escape($division->path) . '%';

        $sql = "SELECT c.*
                  FROM {local_meetinghouse_core_clients} c
                  JOIN {local_meetinghouse_core_divisions} d ON d.id = c.division_id
                 WHERE " . $DB->sql_like('d.path', '?');
        $params = [$likepattern];

        if ($status !== null) {
            $sql .= " AND c.status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY c.name ASC";

        return $DB->get_records_sql($sql, $params);
    }

    /**
     * Get the effective native language default for a client: the client's
     * own default if set, else the institution's default.
     *
     * @param int $clientid
     * @return string ISO 639-1 code
     */
    public static function effective_native_language(int $clientid): string {
        global $DB;

        $client = self::get($clientid);
        if ($client && !empty($client->default_native_language)) {
            return $client->default_native_language;
        }

        $institution = \local_meetinghouse_core\institution::get();
        return $institution && !empty($institution->default_native_language)
            ? $institution->default_native_language
            : 'en';
    }
}
