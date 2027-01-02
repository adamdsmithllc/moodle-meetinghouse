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
 * Privacy API implementation for mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Marks on the parts of an exam belong to the exam scheme and to no one activity, so they sit in the system context,
 * as the exam scores of the scheme do, and follow the same rules: a student's rows are deleted with the student, and
 * a member of staff comes off the rows of others.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var array Table => the columns that name staff, with the value that blanks them. */
    private const STAFF = [
        'mhgradebook_scores' => ['gradedby' => 0, 'flaggedby' => null],
        'mhgradebook_history' => ['changedby' => 0],
    ];

    /**
     * Describe what is stored.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'mhgradebook_scores' => ['partid', 'userid', 'score', 'origin', 'timesat', 'gradedby', 'timegraded', 'flagged',
                'flaggedby', 'timeflagged', 'flagnote'],
            'mhgradebook_history' => ['label', 'userid', 'action', 'oldscore', 'newscore', 'note', 'changedby', 'timechanged'],
        ];
        foreach ($tables as $table => $fields) {
            $described = [];
            foreach ($fields as $field) {
                $described[$field] = "privacy:metadata:{$table}:{$field}";
            }
            $collection->add_database_table($table, $described, "privacy:metadata:{$table}");
        }
        return $collection;
    }

    /**
     * Contexts that hold anything about a user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;

        $list = new contextlist();
        foreach (self::STAFF as $table => $columns) {
            foreach (array_merge(['userid'], array_keys($columns)) as $column) {
                if ($DB->record_exists($table, [$column => $userid])) {
                    $list->add_system_context();
                    return $list;
                }
            }
        }
        return $list;
    }

    /**
     * Users with data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        foreach (self::STAFF as $table => $columns) {
            foreach (array_merge(['userid'], array_keys($columns)) as $column) {
                $userlist->add_from_sql($column, "SELECT $column FROM {{$table}} WHERE $column > 0", []);
            }
        }
    }

    /**
     * Export a user's data.
     *
     * Of a row about somebody else the export names only the row and what the user did to it.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel != CONTEXT_SYSTEM) {
                continue;
            }
            $marks = $DB->get_records_sql(
                "SELECT s.*, p.name AS partname, e.name AS examname
                   FROM {mhgradebook_scores} s
                   JOIN {mhgradebook_parts} p ON p.id = s.partid
              LEFT JOIN {local_meetinghouse_transcript_exams} e ON e.id = p.examid
                  WHERE s.userid = ?
               ORDER BY s.id",
                [$userid]
            );
            $data = [
                'mhgradebook_scores' => $marks,
                'mhgradebook_history' => $DB->get_records('mhgradebook_history', ['userid' => $userid], 'id'),
            ];
            foreach (self::STAFF as $table => $columns) {
                $acted = [];
                foreach (array_keys($columns) as $column) {
                    $others = "$column = ? AND (userid IS NULL OR userid <> ?)";
                    $ids = $DB->get_fieldset_select($table, 'id', $others, [$userid, $userid]);
                    foreach ($ids as $id) {
                        $acted[] = (object) ['id' => (int) $id, 'as' => $column];
                    }
                }
                if ($data[$table] || $acted) {
                    writer::with_context($context)->export_data(
                        [get_string('pluginname', 'mhgradebook'), get_string("privacy:export:{$table}", 'mhgradebook')],
                        (object) ['records' => array_values($data[$table]), 'actedon' => $acted]
                    );
                }
            }
        }
    }

    /**
     * Delete everybody's data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if ($context->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        $DB->delete_records('mhgradebook_scores');
        $DB->delete_records_select('mhgradebook_history', 'userid IS NOT NULL');
        $DB->set_field('mhgradebook_history', 'changedby', 0);
    }

    /**
     * Delete one user's data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                self::delete_users([(int) $contextlist->get_user()->id]);
            }
        }
    }

    /**
     * Delete the data of several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context()->contextlevel == CONTEXT_SYSTEM) {
            self::delete_users(array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * The one way any user's data is deleted.
     *
     * @param int[] $userids
     */
    private static function delete_users(array $userids): void {
        global $DB;

        if (!$userids) {
            return;
        }
        [$sql, $params] = $DB->get_in_or_equal($userids);
        foreach (self::STAFF as $table => $columns) {
            $DB->delete_records_select($table, "userid $sql", $params);
            foreach ($columns as $column => $blank) {
                $DB->set_field_select($table, $column, $blank, "$column $sql", $params);
            }
        }
    }
}
