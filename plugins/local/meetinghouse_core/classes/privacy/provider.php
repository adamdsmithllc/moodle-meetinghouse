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

namespace local_meetinghouse_core\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_meetinghouse_core.
 *
 * The one table that names a user is the division role table: which role a
 * user holds at which division. Divisions belong to the site as a whole, so
 * the rows live in the system context.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string The table that holds division roles. */
    private const TABLE = 'local_meetinghouse_core_division_users';

    /**
     * Describe the stored personal data.
     *
     * @param collection $collection the collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(self::TABLE, [
            'division_id' => 'privacy:metadata:division_users:division_id',
            'userid' => 'privacy:metadata:division_users:userid',
            'roleid' => 'privacy:metadata:division_users:roleid',
            'timeassigned' => 'privacy:metadata:division_users:timeassigned',
        ], 'privacy:metadata:division_users');
        return $collection;
    }

    /**
     * The contexts that hold data of a user: the system context, when the user has a division role.
     *
     * @param int $userid the user to look for
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {context} ctx
              WHERE ctx.contextlevel = :level
                AND EXISTS (SELECT 1 FROM {" . self::TABLE . "} du WHERE du.userid = :userid)",
            ['level' => CONTEXT_SYSTEM, 'userid' => $userid]
        );
        return $contextlist;
    }

    /**
     * The users with data in a context.
     *
     * @param userlist $userlist the list to add users to
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userlist->add_from_sql('userid', "SELECT du.userid FROM {" . self::TABLE . "} du", []);
    }

    /**
     * Export the division roles of a user.
     *
     * @param approved_contextlist $contextlist the approved contexts
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_system) {
                continue;
            }
            $rows = $DB->get_records_sql(
                "SELECT du.id, du.roleid, du.timeassigned, d.name AS divisionname
                   FROM {" . self::TABLE . "} du
              LEFT JOIN {local_meetinghouse_core_divisions} d ON d.id = du.division_id
                  WHERE du.userid = :userid
               ORDER BY du.timeassigned, du.id",
                ['userid' => $userid]
            );
            if (!$rows) {
                continue;
            }
            $rolenames = role_get_names($context, ROLENAME_ORIGINAL, true);
            $data = [];
            foreach ($rows as $row) {
                $data[] = (object) [
                    'division' => format_string((string) $row->divisionname, true, ['context' => $context]),
                    'role' => $rolenames[$row->roleid] ?? (string) $row->roleid,
                    'timeassigned' => transform::datetime($row->timeassigned),
                ];
            }
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_meetinghouse_core'),
                    get_string('privacy:path:divisionroles', 'local_meetinghouse_core')],
                (object) ['divisionroles' => $data]
            );
        }
    }

    /**
     * Delete every user's division roles in a context.
     *
     * @param \context $context the context to clear
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if ($context instanceof \context_system) {
            $DB->delete_records(self::TABLE);
        }
    }

    /**
     * Delete the division roles of one user.
     *
     * @param approved_contextlist $contextlist the approved contexts
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_system) {
                $DB->delete_records(self::TABLE, ['userid' => (int) $contextlist->get_user()->id]);
            }
        }
    }

    /**
     * Delete the division roles of several users.
     *
     * @param approved_userlist $userlist the approved users of one context
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if (!$userlist->get_context() instanceof \context_system || !$userlist->get_userids()) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userlist->get_userids(), SQL_PARAMS_NAMED);
        $DB->delete_records_select(self::TABLE, "userid $insql", $params);
    }
}
