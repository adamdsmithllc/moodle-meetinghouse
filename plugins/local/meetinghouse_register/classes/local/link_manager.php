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
 * CRUD helpers for B2B partner registration links.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\local;

/**
 * CRUD helpers for B2B partner registration links.
 */
class link_manager {
    /** Table that holds the links. */
    const TABLE = 'local_meetinghouse_register_links';

    /**
     * Generate a unique URL-safe token.
     *
     * @return string
     */
    public static function generate_token() {
        global $DB;
        do {
            $token = substr(md5(random_string(32) . microtime(true)), 0, 16);
        } while ($DB->record_exists(self::TABLE, ['token' => $token]));
        return $token;
    }

    /**
     * Create a link, returning the new record id.
     *
     * @param string $name Partner name
     * @param int $courseid
     * @param int $cohortid
     * @return int
     */
    public static function create($name, $courseid, $cohortid) {
        global $DB, $USER;
        $now = time();
        $record = (object) [
            'token'        => self::generate_token(),
            'name'         => $name,
            'courseid'     => (int) $courseid,
            'cohortid'     => (int) $cohortid,
            'enabled'      => 1,
            'regcount'     => 0,
            'usercreated'  => (int) $USER->id,
            'timecreated'  => $now,
            'timemodified' => $now,
        ];
        return $DB->insert_record(self::TABLE, $record);
    }

    /**
     * Fetch an enabled link by its public token, or false.
     *
     * @param string|null $token
     * @return \stdClass|false
     */
    public static function get_by_token($token) {
        global $DB;
        if ($token === '' || $token === null) {
            return false;
        }
        return $DB->get_record(self::TABLE, ['token' => $token, 'enabled' => 1]);
    }

    /**
     * All links, alphabetized by partner name.
     *
     * @return \stdClass[]
     */
    public static function get_all() {
        global $DB;
        return $DB->get_records(self::TABLE, null, 'name ASC');
    }

    /**
     * Toggle enabled state.
     *
     * @param int $id
     * @param bool $enabled
     * @return void
     */
    public static function set_enabled($id, $enabled) {
        global $DB;
        $DB->update_record(self::TABLE, (object) [
            'id' => (int) $id,
            'enabled' => $enabled ? 1 : 0,
            'timemodified' => time(),
        ]);
    }

    /**
     * Delete a link (does not affect already-created accounts).
     *
     * @param int $id
     * @return void
     */
    public static function delete($id) {
        global $DB;
        $DB->delete_records(self::TABLE, ['id' => (int) $id]);
    }

    /**
     * Increment the registration counter for a link.
     *
     * @param int $id
     * @return void
     */
    public static function bump_count($id) {
        global $DB;
        $DB->execute(
            'UPDATE {' . self::TABLE . '} SET regcount = regcount + 1, timemodified = ? WHERE id = ?',
            [time(), (int) $id]
        );
    }

    /**
     * Build the shareable public URL for a link.
     *
     * @param string $token
     * @return \moodle_url
     */
    public static function public_url($token) {
        return new \moodle_url('/local/meetinghouse_register/index.php', ['b' => $token]);
    }
}
