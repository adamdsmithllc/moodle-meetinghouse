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

namespace mod_mhcat\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for mod_mhcat.
 *
 * A candidate owns their attempts, with the answers and strand rows under them, and the new sittings
 * staff allowed them. A member of staff is named on the sittings they allowed: those rows are exported
 * to them without the candidate's identity, and on deletion they stay with the staff id cleared.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider
{
    /** @var string[] Personal fields of mhcat_attempts. */
    private const ATTEMPT_FIELDS = ['userid', 'currenttheta', 'currentse', 'itemsadministered', 'itemscorrect',
        'currentitemid', 'currentoptions', 'timeserved', 'quotas', 'calibrated', 'purpose', 'effortlevel',
        'effortflags', 'rapidcount', 'grantid', 'confidence', 'integrityflags', 'cefrlevel', 'gselevel',
        'stopreason', 'status', 'timestarted', 'timefinished', 'timecreated', 'timemodified'];

    /** @var string[] Personal fields of mhcat_responses. */
    private const RESPONSE_FIELDS = ['attemptid', 'itemid', 'questionid', 'strand', 'correct', 'answerid',
        'optionorder', 'theta_before', 'se_before', 'theta_after', 'se_after', 'answerposition', 'responsetime',
        'timeserved', 'rapid', 'scored', 'sequencenumber', 'timecreated'];

    /** @var string[] Fields exported as a date and time, in every table. */
    private const TIME_FIELDS = ['timeserved', 'timestarted', 'timefinished', 'timecreated', 'timemodified'];

    /**
     * Personal data stored by the plugin.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'mhcat_attempts' => self::ATTEMPT_FIELDS,
            'mhcat_responses' => self::RESPONSE_FIELDS,
            'mhcat_attempt_strands' => ['attemptid', 'strand', 'answered', 'correct', 'expected', 'variance',
                'zscore', 'checkflag', 'theta', 'se', 'timecreated'],
            'mhcat_grants' => ['catquizid', 'userid', 'grantedby', 'reason', 'setaside', 'attemptid', 'timecreated'],
        ];
        foreach ($tables as $table => $names) {
            $fields = [];
            foreach ($names as $name) {
                $fields[$name] = "privacy:metadata:{$table}:{$name}";
            }
            $collection->add_database_table($table, $fields, "privacy:metadata:{$table}");
        }

        $collection->add_subsystem_link('core_grades', [], 'privacy:metadata:core_grades');
        $collection->add_user_preference('mod_mhcat_results_changed', 'privacy:metadata:preference:results_changed');

        return $collection;
    }

    /**
     * Export the one preference the plugin keeps for a user.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid): void {
        $changed = get_user_preferences('mod_mhcat_results_changed', null, $userid);
        if ($changed !== null) {
            writer::export_user_preference(
                'mod_mhcat',
                'mod_mhcat_results_changed',
                transform::datetime((int) $changed),
                get_string('privacy:metadata:preference:results_changed', 'mhcat')
            );
        }
    }

    /**
     * Finished sittings kept after their activity was deleted sit on instance rows with course 0 that belong to no
     * module context, so they are reached through the system context.
     *
     * @return int[] mhcat ids
     */
    protected static function kept_instance_ids(): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('mhcat', 'id', 'course = 0'));
    }

    /**
     * Contexts that hold data about a user, as a candidate or as the member of staff who allowed a sitting.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'mhcat'
                  JOIN {mhcat} cq ON cq.id = cm.instance
                  JOIN {mhcat_attempts} ca ON ca.catquizid = cq.id
                 WHERE ca.userid = :userid";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
        ]);
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'mhcat'
                  JOIN {mhcat_grants} g ON g.catquizid = cm.instance
                 WHERE g.userid = :userid OR g.grantedby = :grantedby";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'userid' => $userid,
            'grantedby' => $userid,
        ]);
        if (
            $DB->record_exists_sql(
                "SELECT 1
                   FROM {mhcat_attempts} a
                   JOIN {mhcat} q ON q.id = a.catquizid
                  WHERE a.userid = :userid AND q.course = 0",
                ['userid' => $userid]
            )
        ) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Users with data in a context: candidates, and the staff named on the sittings they allowed.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof \context_system) {
            $userlist->add_from_sql(
                'userid',
                "SELECT a.userid FROM {mhcat_attempts} a JOIN {mhcat} q ON q.id = a.catquizid WHERE q.course = 0",
                []
            );
            return;
        }
        if (!$context instanceof \context_module) {
            return;
        }
        $sql = "SELECT ca.userid
                  FROM {mhcat_attempts} ca
                  JOIN {mhcat} cq ON cq.id = ca.catquizid
                  JOIN {course_modules} cm ON cm.instance = cq.id
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'mhcat'
                 WHERE cm.id = :cmid";
        $userlist->add_from_sql('userid', $sql, ['cmid' => $context->instanceid]);
        foreach (['userid', 'grantedby'] as $column) {
            // A cleared staff id is stored as 0, which is nobody.
            $sql = "SELECT g.{$column}
                      FROM {mhcat_grants} g
                      JOIN {course_modules} cm ON cm.instance = g.catquizid
                      JOIN {modules} m ON m.id = cm.module AND m.name = 'mhcat'
                     WHERE cm.id = :cmid AND g.{$column} > 0";
            $userlist->add_from_sql($column, $sql, ['cmid' => $context->instanceid]);
        }
    }

    /**
     * A database row with its time fields made readable.
     *
     * @param \stdClass $row
     * @return \stdClass
     */
    private static function readable(\stdClass $row): \stdClass {
        foreach (self::TIME_FIELDS as $field) {
            if (property_exists($row, $field)) {
                $row->$field = $row->$field ? transform::datetime((int) $row->$field) : '';
            }
        }
        return $row;
    }

    /**
     * One user's attempts on the given activities, each with its answers and strand rows.
     *
     * @param int[] $catquizids
     * @param int $userid
     * @return \stdClass[]
     */
    private static function attempts_for_export(array $catquizids, int $userid): array {
        global $DB;
        if (!$catquizids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($catquizids, SQL_PARAMS_NAMED, 'cq');
        $attempts = $DB->get_records_select(
            'mhcat_attempts',
            "userid = :userid AND catquizid {$insql}",
            $params + ['userid' => $userid],
            'id'
        );
        foreach ($attempts as $attempt) {
            $attempt->responses = array_values(array_map(
                [self::class, 'readable'],
                $DB->get_records('mhcat_responses', ['attemptid' => $attempt->id], 'sequencenumber')
            ));
            $attempt->strands = array_values(array_map(
                [self::class, 'readable'],
                $DB->get_records('mhcat_attempt_strands', ['attemptid' => $attempt->id], 'id')
            ));
            self::readable($attempt);
        }
        return array_values($attempts);
    }

    /**
     * Export the user's attempts with their responses and strand rows, the
     * grants made for them and the grants they made.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $user = $contextlist->get_user();
        $userid = (int) $user->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                $attempts = self::attempts_for_export(self::kept_instance_ids(), $userid);
                if ($attempts) {
                    writer::with_context($context)->export_data(
                        [get_string('privacy:keptsittings', 'mhcat')],
                        (object) ['attempts' => $attempts]
                    );
                }
                continue;
            }
            if ($context->contextlevel != CONTEXT_MODULE) {
                continue;
            }
            $cm = get_coursemodule_from_id('mhcat', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $attempts = self::attempts_for_export([(int) $cm->instance], $userid);
            $grants = $DB->get_records('mhcat_grants', ['catquizid' => $cm->instance, 'userid' => $userid], 'id');
            $made = $DB->get_records_select(
                'mhcat_grants',
                'catquizid = :cq AND grantedby = :by AND userid <> :self',
                ['cq' => $cm->instance, 'by' => $userid, 'self' => $userid],
                'id',
                'id, reason, timecreated'
            );
            if (!$attempts && !$grants && !$made) {
                continue;
            }

            $writer = writer::with_context($context);
            $writer->export_data([], helper::get_context_data($context, $user));
            helper::export_context_files($context, $user);

            if ($attempts) {
                $writer->export_data([get_string('privacy:path:attempts', 'mhcat')], (object) ['attempts' => $attempts]);
            }
            if ($grants) {
                foreach ($grants as $grant) {
                    // Who allowed the sitting is that member of staff's data.
                    unset($grant->grantedby);
                    self::readable($grant);
                }
                $writer->export_data(
                    [get_string('privacy:path:grants', 'mhcat')],
                    (object) ['grants' => array_values($grants)]
                );
            }
            if ($made) {
                // No candidate on these rows: who the sitting was for is the candidate's data.
                $writer->export_data(
                    [get_string('privacy:path:grantsmade', 'mhcat')],
                    (object) ['grants' => array_values(array_map([self::class, 'readable'], $made))]
                );
            }
        }
    }

    /**
     * Delete one user's rows (or everyone's when $userid is null) in an activity, and bring its grades in line.
     *
     * A member of staff's id is cleared from the sittings they allowed; the rows stay, because they are
     * the candidates' record.
     *
     * @param int $catquizid
     * @param int|null $userid
     */
    protected static function delete_rows(int $catquizid, ?int $userid): void {
        global $CFG, $DB;
        $where = ['catquizid' => $catquizid];
        if ($userid !== null) {
            $where['userid'] = $userid;
        }
        $attempts = $DB->get_records('mhcat_attempts', $where, '', 'id');
        foreach ($attempts as $attempt) {
            $DB->delete_records('mhcat_responses', ['attemptid' => $attempt->id]);
            $DB->delete_records('mhcat_attempt_strands', ['attemptid' => $attempt->id]);
        }
        $DB->delete_records('mhcat_attempts', $where);
        $DB->delete_records('mhcat_grants', $where);
        if ($userid !== null) {
            $DB->set_field('mhcat_grants', 'grantedby', 0, ['catquizid' => $catquizid, 'grantedby' => $userid]);
        }

        // A kept sitting's instance has course 0 and no grade item to refresh.
        $mhcat = $DB->get_record('mhcat', ['id' => $catquizid]);
        if (!$mhcat || !$mhcat->course) {
            return;
        }
        require_once($CFG->dirroot . '/mod/mhcat/lib.php');
        if ($userid === null) {
            mhcat_grade_item_update($mhcat, 'reset');
        } else if ($attempts) {
            mhcat_update_grades($mhcat, $userid);
            // The nightly transcript run reads this to redo a stored document; a deleted account has none.
            if ($DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
                set_user_preference('mod_mhcat_results_changed', time(), $userid);
            }
        }
    }

    /**
     * Delete everyone's data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            foreach (self::kept_instance_ids() as $id) {
                self::delete_rows($id, null);
            }
            return;
        }
        if ($context->contextlevel != CONTEXT_MODULE) {
            return;
        }
        $cm = get_coursemodule_from_id('mhcat', $context->instanceid);
        if ($cm) {
            self::delete_rows((int) $cm->instance, null);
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
            if ($context->contextlevel == CONTEXT_SYSTEM) {
                foreach (self::kept_instance_ids() as $id) {
                    self::delete_rows($id, $userid);
                }
                continue;
            }
            if ($context->contextlevel != CONTEXT_MODULE) {
                continue;
            }
            $cm = get_coursemodule_from_id('mhcat', $context->instanceid);
            if ($cm) {
                self::delete_rows((int) $cm->instance, $userid);
            }
        }
    }

    /**
     * Delete several users' data in one context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            foreach (self::kept_instance_ids() as $id) {
                foreach ($userlist->get_userids() as $userid) {
                    self::delete_rows($id, (int) $userid);
                }
            }
            return;
        }
        if ($context->contextlevel != CONTEXT_MODULE) {
            return;
        }
        $cm = get_coursemodule_from_id('mhcat', $context->instanceid);
        if (!$cm) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::delete_rows((int) $cm->instance, (int) $userid);
        }
    }
}
