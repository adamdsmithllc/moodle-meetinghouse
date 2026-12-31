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
     * @param int[] $extracourses More courses to enrol into
     * @param bool $leadform Whether the link opens the short form for leads
     * @param string $intro Text over the short form
     * @return int
     */
    public static function create($name, $courseid, $cohortid, array $extracourses = [], $leadform = false, $intro = '') {
        global $DB, $USER;
        $now = time();
        $record = (object) [
            'token'        => self::generate_token(),
            'name'         => $name,
            'courseid'     => (int) $courseid,
            'cohortid'     => (int) $cohortid,
            'extracourses' => implode(',', array_map('intval', $extracourses)),
            'leadform'     => $leadform ? 1 : 0,
            'intro'        => $intro,
            'enabled'      => 1,
            'regcount'     => 0,
            'usercreated'  => (int) $USER->id,
            'timecreated'  => $now,
            'timemodified' => $now,
        ];
        return $DB->insert_record(self::TABLE, $record);
    }

    /**
     * The courses a link enrols into, the first one first; none means the site default.
     *
     * @param \stdClass $link
     * @return int[]
     */
    public static function course_ids(\stdClass $link): array {
        $ids = array_merge([(int) $link->courseid], array_map('intval', explode(',', (string) ($link->extracourses ?? ''))));
        return array_values(array_unique(array_filter($ids)));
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
     * The link of a public page, or false when the page was opened without one.
     * A link that was switched off or deleted is closed: its visitors must not
     * end up in the open registration, which asks for other things and enrols elsewhere.
     *
     * @param string $token
     * @return \stdClass|false
     * @throws \moodle_exception when the link is closed
     */
    public static function require_by_token($token) {
        $link = self::get_by_token($token);
        if (!$link && $token !== '') {
            throw new \moodle_exception('link_closed', 'local_meetinghouse_register');
        }
        return $link;
    }

    /**
     * Take a deleted course out of the lists of more courses.
     *
     * @param int $courseid
     * @return void
     */
    public static function forget_extra_course(int $courseid): void {
        global $DB;
        foreach ($DB->get_records_select(self::TABLE, $DB->sql_isnotempty(self::TABLE, 'extracourses', true, true)) as $link) {
            $ids = explode(',', $link->extracourses);
            if (in_array((string) $courseid, $ids, true)) {
                $DB->update_record(self::TABLE, (object) [
                    'id' => (int) $link->id,
                    'extracourses' => implode(',', array_diff($ids, [(string) $courseid])),
                    'timemodified' => time(),
                ]);
            }
        }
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
     * A link with the short form opens it at once; the others start at the language picker.
     *
     * @param string $token
     * @param bool $leadform
     * @return \moodle_url
     */
    public static function public_url($token, $leadform = false) {
        if ($leadform) {
            return new \moodle_url('/local/meetinghouse_register/register.php', ['b' => $token]);
        }
        return new \moodle_url('/local/meetinghouse_register/index.php', ['b' => $token]);
    }
}
