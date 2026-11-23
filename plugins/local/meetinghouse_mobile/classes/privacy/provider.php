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

namespace local_meetinghouse_mobile\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for local_meetinghouse_mobile.
 *
 * The plugin stores one personal fact: which teacher last set a class's
 * page, and when. A class page lives in the course context of its class.
 * The meeting server receives the user's full name inside the join token.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * The data this plugin stores and sends out.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_meetinghouse_mobile_classpage', [
            'classid' => 'privacy:metadata:classpage:classid',
            'url' => 'privacy:metadata:classpage:url',
            'changed' => 'privacy:metadata:classpage:changed',
            'changedby' => 'privacy:metadata:classpage:changedby',
        ], 'privacy:metadata:classpage');
        $collection->add_external_location_link('meetingserver', [
            'fullname' => 'privacy:metadata:meetingserver:fullname',
        ], 'privacy:metadata:meetingserver');
        return $collection;
    }

    /**
     * Course contexts of the class pages the user last set.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $contextlist->add_from_sql(
            "SELECT ctx.id
               FROM {local_meetinghouse_mobile_classpage} p
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = p.classid
               JOIN {context} ctx ON ctx.instanceid = cl.courseid AND ctx.contextlevel = :level
              WHERE p.changedby = :userid",
            ['level' => CONTEXT_COURSE, 'userid' => $userid]
        );
        return $contextlist;
    }

    /**
     * Users who last set a class page in the context.
     *
     * @param userlist $userlist
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if (!$context instanceof \context_course) {
            return;
        }
        $userlist->add_from_sql(
            'changedby',
            "SELECT p.changedby
               FROM {local_meetinghouse_mobile_classpage} p
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = p.classid
              WHERE cl.courseid = :courseid",
            ['courseid' => $context->instanceid]
        );
    }

    /**
     * Export the class pages the user last set.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }
            $rows = $DB->get_records_sql(
                "SELECT p.id, p.classid, p.url, p.changed
                   FROM {local_meetinghouse_mobile_classpage} p
                   JOIN {local_meetinghouse_hub_classes} cl ON cl.id = p.classid
                  WHERE cl.courseid = :courseid AND p.changedby = :userid
               ORDER BY p.classid",
                ['courseid' => $context->instanceid, 'userid' => $userid]
            );
            if (!$rows) {
                continue;
            }
            $data = array_values(array_map(static fn($r) => (object) [
                'classid' => (int) $r->classid,
                'url' => $r->url,
                'changed' => transform::datetime($r->changed),
            ], $rows));
            writer::with_context($context)->export_data(
                [get_string('privacy:path', 'local_meetinghouse_mobile')],
                (object) ['classpages' => $data]
            );
        }
    }

    /**
     * Delete the class page data in the context.
     *
     * @param \context $context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        if ($context instanceof \context_course) {
            self::delete_in_course((int) $context->instanceid, null);
        }
    }

    /**
     * Delete the class page data the user left in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                self::delete_in_course((int) $context->instanceid, [$userid]);
            }
        }
    }

    /**
     * Delete the class page data the approved users left in the context.
     *
     * @param approved_userlist $userlist
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof \context_course && $userlist->get_userids()) {
            self::delete_in_course((int) $context->instanceid, array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * Remove class pages in one course, all of them or those the given users set.
     * The class then falls back to its course page, as before anyone set one.
     *
     * @param int $courseid
     * @param int[]|null $userids
     */
    private static function delete_in_course(int $courseid, ?array $userids): void {
        global $DB;
        $classids = $DB->get_fieldset_select(
            'local_meetinghouse_hub_classes',
            'id',
            'courseid = :courseid',
            ['courseid' => $courseid]
        );
        if (!$classids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($classids, SQL_PARAMS_NAMED, 'cl');
        $select = "classid $insql";
        if ($userids !== null) {
            [$usql, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $select .= " AND changedby $usql";
            $params += $uparams;
        }
        $DB->delete_records_select('local_meetinghouse_mobile_classpage', $select, $params);
    }
}
