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

namespace local_meetinghouse_register\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_meetinghouse_register.
 *
 * Two tables name a user, both in the system context: the registration log
 * (the person who registered) and the partner links (the staff member who
 * created the link). A link belongs to the partner, not to its creator, so
 * deleting the creator's data blanks the creator and keeps the link.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string The registration log. */
    private const SIGNUPS = 'local_meetinghouse_register_signups';

    /** @var string The partner links. */
    private const LINKS = 'local_meetinghouse_register_links';

    /**
     * Describe the stored personal data.
     *
     * @param collection $collection the collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(self::SIGNUPS, [
            'userid'      => 'privacy:metadata:signups:userid',
            'linkid'      => 'privacy:metadata:signups:linkid',
            'source'      => 'privacy:metadata:signups:source',
            'nativelang'  => 'privacy:metadata:signups:nativelang',
            'ip'          => 'privacy:metadata:signups:ip',
            'timecreated' => 'privacy:metadata:signups:timecreated',
            'completed'   => 'privacy:metadata:signups:completed',
        ], 'privacy:metadata:signups');
        $collection->add_database_table(self::LINKS, [
            'usercreated' => 'privacy:metadata:links:usercreated',
            'name'        => 'privacy:metadata:links:name',
            'timecreated' => 'privacy:metadata:links:timecreated',
        ], 'privacy:metadata:links');
        return $collection;
    }

    /**
     * The system context, when the user registered here or created a partner link.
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
                AND (EXISTS (SELECT 1 FROM {" . self::SIGNUPS . "} s WHERE s.userid = :signupuser)
                     OR EXISTS (SELECT 1 FROM {" . self::LINKS . "} l WHERE l.usercreated = :linkuser))",
            ['level' => CONTEXT_SYSTEM, 'signupuser' => $userid, 'linkuser' => $userid]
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
        $userlist->add_from_sql('userid', "SELECT userid FROM {" . self::SIGNUPS . "}", []);
        $userlist->add_from_sql(
            'usercreated',
            "SELECT usercreated FROM {" . self::LINKS . "} WHERE usercreated > 0",
            []
        );
    }

    /**
     * Export a user's registration log rows and the partner links they created.
     *
     * @param approved_contextlist $contextlist the approved contexts
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $system = \context_system::instance();
        if (!in_array($system->id, $contextlist->get_contextids())) {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;
        $root = get_string('pluginname', 'local_meetinghouse_register');

        $signups = [];
        foreach ($DB->get_records(self::SIGNUPS, ['userid' => $userid], 'timecreated, id') as $r) {
            $signups[] = (object) [
                'source'      => $r->source,
                'nativelang'  => $r->nativelang,
                'ip'          => $r->ip,
                'timecreated' => transform::datetime($r->timecreated),
                'completed'   => transform::yesno($r->completed),
            ];
        }
        if ($signups) {
            writer::with_context($system)->export_data(
                [$root, get_string('privacy:path:signups', 'local_meetinghouse_register')],
                (object) ['signups' => $signups]
            );
        }

        $links = [];
        foreach ($DB->get_records(self::LINKS, ['usercreated' => $userid], 'timecreated, id') as $r) {
            $links[] = (object) [
                'name'        => format_string($r->name, true, ['context' => $system]),
                'timecreated' => transform::datetime($r->timecreated),
            ];
        }
        if ($links) {
            writer::with_context($system)->export_data(
                [$root, get_string('privacy:path:links', 'local_meetinghouse_register')],
                (object) ['links' => $links]
            );
        }
    }

    /**
     * Delete every user's data in a context.
     *
     * @param \context $context the context to clear
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_system) {
            return;
        }
        $DB->delete_records(self::SIGNUPS);
        $DB->set_field(self::LINKS, 'usercreated', 0);
    }

    /**
     * Delete one user's data.
     *
     * @param approved_contextlist $contextlist the approved contexts
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        global $DB;
        if (!in_array(\context_system::instance()->id, $contextlist->get_contextids())) {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;
        $DB->delete_records(self::SIGNUPS, ['userid' => $userid]);
        $DB->set_field(self::LINKS, 'usercreated', 0, ['usercreated' => $userid]);
    }

    /**
     * Delete the data of several users.
     *
     * @param approved_userlist $userlist the approved users of one context
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userids = $userlist->get_userids();
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select(self::SIGNUPS, "userid $insql", $params);
        $DB->set_field_select(self::LINKS, 'usercreated', 0, "usercreated $insql", $params);
    }
}
