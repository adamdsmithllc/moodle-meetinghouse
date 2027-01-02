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
 * Privacy API provider for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhattendance\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API provider for mod_mhattendance.
 *
 * A student owns the marks and incidents recorded about them. A teacher is named on the marks they
 * took and the incidents they logged: those rows are exported to the teacher without the student's
 * identity, and on deletion they stay for the student with the teacher's id cleared.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider
{
    /**
     * Describe the personal data this plugin stores.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('mhattendance_records', [
            'userid' => 'privacy:metadata:attendance:userid',
            'sessionnumber' => 'privacy:metadata:attendance:sessionnumber',
            'sessdate' => 'privacy:metadata:attendance:sessdate',
            'status' => 'privacy:metadata:attendance:status',
            'remarks' => 'privacy:metadata:attendance:remarks',
            'takenby' => 'privacy:metadata:attendance:takenby',
            'finalized' => 'privacy:metadata:attendance:finalized',
            'groupid' => 'privacy:metadata:attendance:groupid',
            'timecreated' => 'privacy:metadata:attendance:timecreated',
            'timefinalized' => 'privacy:metadata:attendance:timefinalized',
        ], 'privacy:metadata:attendance');

        $collection->add_database_table('mhattendance_behaviors', [
            'userid' => 'privacy:metadata:behaviors:userid',
            'typeid' => 'privacy:metadata:behaviors:typeid',
            'sessdate' => 'privacy:metadata:behaviors:sessdate',
            'sessionnumber' => 'privacy:metadata:behaviors:sessionnumber',
            'notes' => 'privacy:metadata:behaviors:notes',
            'createdby' => 'privacy:metadata:behaviors:createdby',
            'timecreated' => 'privacy:metadata:behaviors:timecreated',
        ], 'privacy:metadata:behaviors');

        $collection->add_subsystem_link('core_grades', [], 'privacy:metadata:core_grades');

        return $collection;
    }

    /**
     * SQL that finds the module contexts holding rows of one table for a user.
     *
     * @param string $table Table name without prefix.
     * @param string $where Condition on the table alias t, using :userid1 and :userid2.
     * @return string
     */
    private static function context_sql(string $table, string $where): string {
        return "SELECT DISTINCT ctx.id
                  FROM {{$table}} t
                  JOIN {course_modules} cm ON cm.instance = t.instanceid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
                  JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
                 WHERE {$where}";
    }

    /**
     * Contexts that hold data about a user, as a student or as the member of staff who recorded it.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $params = ['level' => CONTEXT_MODULE, 'userid1' => $userid, 'userid2' => $userid];
        $contextlist->add_from_sql(
            self::context_sql('mhattendance_records', 't.userid = :userid1 OR t.takenby = :userid2'),
            $params
        );
        $contextlist->add_from_sql(
            self::context_sql('mhattendance_behaviors', 't.userid = :userid1 OR t.createdby = :userid2'),
            $params
        );
        return $contextlist;
    }

    /**
     * Users with data in one module context: students, and the staff named on their rows.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel != CONTEXT_MODULE) {
            return;
        }
        $params = ['cmid' => $context->instanceid];
        $fields = [
            'mhattendance_records' => ['userid', 'takenby'],
            'mhattendance_behaviors' => ['userid', 'createdby'],
        ];
        foreach ($fields as $table => $columns) {
            foreach ($columns as $column) {
                // A cleared staff id is stored as 0, which is nobody.
                $userlist->add_from_sql(
                    $column,
                    "SELECT t.{$column}
                       FROM {{$table}} t
                       JOIN {course_modules} cm ON cm.instance = t.instanceid
                       JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
                      WHERE cm.id = :cmid AND t.{$column} > 0",
                    $params
                );
            }
        }
    }

    /**
     * Readable form of one attendance mark.
     *
     * @param \stdClass $record Row of mhattendance_records.
     * @return array
     */
    private static function export_mark(\stdClass $record): array {
        $key = 'status_' . strtolower((string) $record->status);
        $status = get_string_manager()->string_exists($key, 'mhattendance')
            ? get_string($key, 'mhattendance') : (string) $record->status;
        return [
            'date' => transform::date($record->sessdate),
            'session' => (int) $record->sessionnumber,
            'status' => $status,
            'remarks' => (string) ($record->remarks ?? ''),
            'final' => transform::yesno($record->finalized),
            'class' => empty($record->groupid) ? '' : format_string((string) groups_get_group_name($record->groupid)),
            'timecreated' => transform::datetime($record->timecreated),
            'timefinalized' => $record->timefinalized ? transform::datetime($record->timefinalized) : '',
        ];
    }

    /**
     * Readable form of one behavior incident.
     *
     * @param \stdClass $record Row of mhattendance_behaviors with typename.
     * @return array
     */
    private static function export_incident(\stdClass $record): array {
        return [
            'date' => transform::date($record->sessdate),
            'session' => $record->sessionnumber === null ? '' : (int) $record->sessionnumber,
            'type' => (string) ($record->typename ?? ''),
            'notes' => (string) ($record->notes ?? ''),
            'timecreated' => transform::datetime($record->timecreated),
        ];
    }

    /**
     * Export everything held about a user in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $user = $contextlist->get_user();
        $userid = (int) $user->id;

        $incidentsql = "SELECT b.*, bt.name AS typename
                          FROM {mhattendance_behaviors} b
                     LEFT JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
                         WHERE b.instanceid = :iid AND %s
                      ORDER BY b.sessdate, b.id";

        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel != CONTEXT_MODULE) {
                continue;
            }
            $cm = get_coursemodule_from_id('mhattendance', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $params = ['iid' => $cm->instance, 'uid' => $userid];

            $own = $DB->get_records_select(
                'mhattendance_records',
                'instanceid = :iid AND userid = :uid',
                $params,
                'sessdate, sessionnumber'
            );
            $taken = $DB->get_records_select(
                'mhattendance_records',
                'instanceid = :iid AND takenby = :uid AND userid <> :self',
                $params + ['self' => $userid],
                'sessdate, sessionnumber, id'
            );
            $incidents = $DB->get_records_sql(sprintf($incidentsql, 'b.userid = :uid'), $params);
            $logged = $DB->get_records_sql(
                sprintf($incidentsql, 'b.createdby = :uid AND b.userid <> :self'),
                $params + ['self' => $userid]
            );

            if (!$own && !$taken && !$incidents && !$logged) {
                continue;
            }

            $writer = writer::with_context($context);
            $writer->export_data([], helper::get_context_data($context, $user));
            helper::export_context_files($context, $user);

            if ($own) {
                $writer->export_data(
                    [get_string('privacy:path:attendance', 'mhattendance')],
                    (object) ['marks' => array_values(array_map([self::class, 'export_mark'], $own))]
                );
            }
            if ($incidents) {
                $writer->export_data(
                    [get_string('privacy:path:behaviors', 'mhattendance')],
                    (object) ['incidents' => array_values(array_map([self::class, 'export_incident'], $incidents))]
                );
            }
            // Rows about other people carry no student identity: that is the student's data, not the teacher's.
            if ($taken) {
                $writer->export_data(
                    [get_string('privacy:path:attendance_recorded', 'mhattendance')],
                    (object) ['marks' => array_values(array_map([self::class, 'export_mark'], $taken))]
                );
            }
            if ($logged) {
                $writer->export_data(
                    [get_string('privacy:path:behaviors_recorded', 'mhattendance')],
                    (object) ['incidents' => array_values(array_map([self::class, 'export_incident'], $logged))]
                );
            }
        }
    }

    /**
     * The register behind a module context, or null when the context is not one of ours.
     *
     * @param \context $context
     * @return \stdClass|null Row of mhattendance.
     */
    private static function instance_for_context(\context $context): ?\stdClass {
        global $DB;
        if ($context->contextlevel != CONTEXT_MODULE) {
            return null;
        }
        $cm = get_coursemodule_from_id('mhattendance', $context->instanceid);
        if (!$cm) {
            return null;
        }
        return $DB->get_record('mhattendance', ['id' => $cm->instance]) ?: null;
    }

    /**
     * Delete every mark and incident on a register and reset its grades.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $CFG, $DB;
        $instance = self::instance_for_context($context);
        if (!$instance) {
            return;
        }

        $DB->delete_records('mhattendance_records', ['instanceid' => $instance->id]);
        $DB->delete_records('mhattendance_behaviors', ['instanceid' => $instance->id]);

        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
        mhattendance_grade_item_update($instance, 'reset');
    }

    /**
     * Remove a set of users from one register.
     *
     * Their own marks and incidents are deleted and their attendance grade is cleared. Rows they
     * recorded about students stay, with the staff id cleared, because those rows are the students'
     * record.
     *
     * @param \stdClass $instance Row of mhattendance.
     * @param int[] $userids
     */
    private static function delete_users_from_instance(\stdClass $instance, array $userids): void {
        global $CFG, $DB;
        if (!$userids) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params = $inparams + ['iid' => $instance->id];

        $marked = $DB->get_fieldset_select(
            'mhattendance_records',
            'DISTINCT userid',
            "instanceid = :iid AND userid {$insql}",
            $params
        );

        $DB->delete_records_select('mhattendance_records', "instanceid = :iid AND userid {$insql}", $params);
        $DB->delete_records_select('mhattendance_behaviors', "instanceid = :iid AND userid {$insql}", $params);
        $DB->set_field_select('mhattendance_records', 'takenby', 0, "instanceid = :iid AND takenby {$insql}", $params);
        $DB->set_field_select(
            'mhattendance_behaviors',
            'createdby',
            0,
            "instanceid = :iid AND createdby {$insql}",
            $params
        );

        if ($marked) {
            // With the marks gone there is nothing to grade, so the grade is cleared, not recalculated.
            $grades = [];
            foreach ($marked as $uid) {
                $grades[(int) $uid] = (object) ['userid' => (int) $uid, 'rawgrade' => null];
            }
            require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
            mhattendance_grade_item_update($instance, $grades);
        }
    }

    /**
     * Delete one user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $instance = self::instance_for_context($context);
            if ($instance) {
                self::delete_users_from_instance($instance, [$userid]);
            }
        }
    }

    /**
     * Delete several users' data in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $instance = self::instance_for_context($userlist->get_context());
        if ($instance) {
            self::delete_users_from_instance($instance, array_map('intval', $userlist->get_userids()));
        }
    }
}
