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

namespace block_meetinghouse_admin\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy provider for block_meetinghouse_admin.
 *
 * The block keeps faculty appraisal scores and feedback, classroom observations,
 * teacher employment details, the author of each appraisal period and holiday, and
 * (only when a site administrator turns it on) connection details of each login.
 * None of it belongs to a course, so all of it sits in the system context.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var string Preference naming the group the placement page last put a student in. */
    private const PREF_PLACEDGROUP = 'block_meetinghouse_admin_placedgroup';

    /** @var string Preference naming the cohort whose bulk suspension suspended an account. */
    private const PREF_SUSPENDEDBYCOHORT = 'block_meetinghouse_admin_suspendedbycohort';

    /**
     * Every table and user column that ties a row to a person.
     *
     * 'subject' columns name the person the row is about; 'author' columns name the
     * person who wrote a row about someone else or about the program.
     *
     * @return array table name => ['subject' => string[], 'author' => string[]]
     */
    private static function user_columns(): array {
        return [
            'block_meetinghouse_admin_appraisal_periods' => ['subject' => [], 'author' => ['createdby']],
            'block_meetinghouse_admin_appraisal_scores' => ['subject' => ['teacherid'], 'author' => ['scorerid']],
            'block_meetinghouse_admin_appraisal_feedback' => ['subject' => ['teacherid'], 'author' => ['scorerid']],
            'block_meetinghouse_admin_observations' => ['subject' => ['teacherid'], 'author' => ['observerid']],
            'block_meetinghouse_admin_teacher_profiles' => ['subject' => ['userid'], 'author' => []],
            'block_meetinghouse_admin_holidays' => ['subject' => [], 'author' => ['createdby']],
            'block_meetinghouse_admin_login_env' => ['subject' => ['userid'], 'author' => []],
        ];
    }

    /**
     * Describe the personal data the block stores.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'appraisal_periods' => ['createdby', 'name', 'timecreated'],
            'appraisal_scores' => ['periodid', 'teacherid', 'scorerid', 'kpi_key', 'score', 'comment',
                'timecreated', 'timemodified'],
            'appraisal_feedback' => ['periodid', 'teacherid', 'scorerid', 'additional_feedback',
                'training_recommendations', 'private_feedback', 'timecreated', 'timemodified'],
            'observations' => ['periodid', 'teacherid', 'observerid', 'observation_date', 'observation_time',
                'courseid', 'group_name', 'book', 'unit', 'lesson_topic', 'observation_data', 'strengths',
                'areas_for_improvement', 'action_items', 'overall_rating', 'notes', 'timecreated', 'timemodified'],
            'teacher_profiles' => ['userid', 'employee_id', 'join_date', 'timecreated', 'timemodified'],
            'holidays' => ['createdby', 'name', 'timecreated'],
            'login_env' => ['userid', 'remoteaddr', 'rawremote', 'xff', 'useragent', 'seat', 'device', 'timecreated'],
        ];
        foreach ($tables as $short => $fields) {
            $map = [];
            foreach ($fields as $field) {
                $map[$field] = 'privacy:metadata:' . $short . ':' . $field;
            }
            $collection->add_database_table('block_meetinghouse_admin_' . $short, $map, 'privacy:metadata:' . $short);
        }

        $collection->add_subsystem_link('core_calendar', [], 'privacy:metadata:core_calendar');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        $collection->add_user_preference(self::PREF_PLACEDGROUP, 'privacy:metadata:preference:placedgroup');
        $collection->add_user_preference(self::PREF_SUSPENDEDBYCOHORT, 'privacy:metadata:preference:suspendedbycohort');

        return $collection;
    }

    /**
     * The contexts that hold data for a user: the system context, when any table names them.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        foreach (self::user_columns() as $table => $columns) {
            foreach (array_merge($columns['subject'], $columns['author']) as $column) {
                if ($DB->record_exists($table, [$column => $userid])) {
                    $contextlist->add_system_context();
                    return $contextlist;
                }
            }
        }
        return $contextlist;
    }

    /**
     * The users with data in a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist) {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        foreach (self::user_columns() as $table => $columns) {
            foreach (array_merge($columns['subject'], $columns['author']) as $column) {
                $userlist->add_from_sql($column, "SELECT $column FROM {" . $table . "} WHERE $column <> 0", []);
            }
        }
    }

    /**
     * Export everything the block holds about, or written by, the user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $system = \context_system::instance();
        if (!in_array($system->id, $contextlist->get_contextids())) {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;
        $periods = $DB->get_records_menu('block_meetinghouse_admin_appraisal_periods', null, '', 'id, name');

        $profile = $DB->get_record('block_meetinghouse_admin_teacher_profiles', ['userid' => $userid]);
        if ($profile) {
            self::export_rows($system, 'privacy:path:teacherprofile', [(object) [
                'employee_id' => $profile->employee_id,
                'join_date' => $profile->join_date ? transform::date($profile->join_date) : '',
                'timecreated' => transform::datetime($profile->timecreated),
                'timemodified' => transform::datetime($profile->timemodified),
            ]]);
        }

        $score = function (\stdClass $r) use ($periods): \stdClass {
            return (object) [
                'period' => $periods[$r->periodid] ?? $r->periodid,
                'teacher' => transform::user($r->teacherid),
                'scorer' => transform::user($r->scorerid),
                'kpi' => $r->kpi_key,
                'score' => \block_meetinghouse_admin\appraisal_kpis::to_display((int) $r->score),
                'comment' => $r->comment,
                'timecreated' => transform::datetime($r->timecreated),
                'timemodified' => transform::datetime($r->timemodified),
            ];
        };
        self::export_rows($system, 'privacy:path:scoresreceived', array_map(
            $score,
            $DB->get_records('block_meetinghouse_admin_appraisal_scores', ['teacherid' => $userid], 'id')
        ));
        self::export_rows($system, 'privacy:path:scoresgiven', array_map(
            $score,
            $DB->get_records('block_meetinghouse_admin_appraisal_scores', ['scorerid' => $userid], 'id')
        ));

        $feedback = function (\stdClass $r) use ($periods): \stdClass {
            return (object) [
                'period' => $periods[$r->periodid] ?? $r->periodid,
                'teacher' => transform::user($r->teacherid),
                'scorer' => transform::user($r->scorerid),
                'additional_feedback' => $r->additional_feedback,
                'training_recommendations' => $r->training_recommendations,
                'private_feedback' => $r->private_feedback,
                'timecreated' => transform::datetime($r->timecreated),
                'timemodified' => transform::datetime($r->timemodified),
            ];
        };
        self::export_rows($system, 'privacy:path:feedbackreceived', array_map(
            $feedback,
            $DB->get_records('block_meetinghouse_admin_appraisal_feedback', ['teacherid' => $userid], 'id')
        ));
        self::export_rows($system, 'privacy:path:feedbackgiven', array_map(
            $feedback,
            $DB->get_records('block_meetinghouse_admin_appraisal_feedback', ['scorerid' => $userid], 'id')
        ));

        $observation = function (\stdClass $r) use ($periods): \stdClass {
            return (object) [
                'period' => $periods[$r->periodid] ?? $r->periodid,
                'teacher' => transform::user($r->teacherid),
                'observer' => transform::user($r->observerid),
                'observation_date' => transform::date($r->observation_date),
                'observation_time' => $r->observation_time,
                'courseid' => $r->courseid,
                'group_name' => $r->group_name,
                'book' => $r->book,
                'unit' => $r->unit,
                'lesson_topic' => $r->lesson_topic,
                'observation_data' => empty($r->observation_data) ? null : json_decode($r->observation_data),
                'strengths' => $r->strengths,
                'areas_for_improvement' => $r->areas_for_improvement,
                'action_items' => $r->action_items,
                'overall_rating' => $r->overall_rating,
                'notes' => $r->notes,
                'timecreated' => transform::datetime($r->timecreated),
                'timemodified' => transform::datetime($r->timemodified),
            ];
        };
        self::export_rows($system, 'privacy:path:observationsreceived', array_map(
            $observation,
            $DB->get_records('block_meetinghouse_admin_observations', ['teacherid' => $userid], 'id')
        ));
        self::export_rows($system, 'privacy:path:observationsgiven', array_map(
            $observation,
            $DB->get_records('block_meetinghouse_admin_observations', ['observerid' => $userid], 'id')
        ));

        self::export_rows($system, 'privacy:path:periodscreated', array_map(function (\stdClass $r): \stdClass {
            return (object) [
                'name' => $r->name,
                'timecreated' => transform::datetime($r->timecreated),
            ];
        }, $DB->get_records('block_meetinghouse_admin_appraisal_periods', ['createdby' => $userid], 'id')));

        self::export_rows($system, 'privacy:path:holidayscreated', array_map(function (\stdClass $r): \stdClass {
            return (object) [
                'cohortid' => $r->cohortid,
                'schoolid' => $r->tenantid,
                'classgroupid' => $r->classgroupid,
                'type' => $r->type,
                'name' => $r->name,
                'timestart' => transform::date($r->timestart),
                'timecreated' => transform::datetime($r->timecreated),
            ];
        }, $DB->get_records('block_meetinghouse_admin_holidays', ['createdby' => $userid], 'id')));

        self::export_rows($system, 'privacy:path:logins', array_map(function (\stdClass $r): \stdClass {
            return (object) [
                'remoteaddr' => $r->remoteaddr,
                'rawremote' => $r->rawremote,
                'xff' => $r->xff,
                'useragent' => $r->useragent,
                'seat' => $r->seat,
                'device' => $r->device,
                'timecreated' => transform::datetime($r->timecreated),
            ];
        }, $DB->get_records('block_meetinghouse_admin_login_env', ['userid' => $userid], 'id')));
    }

    /**
     * Write one set of rows under the block's folder in the export, when there are any.
     *
     * @param \context $context
     * @param string $pathkey String id of the folder name
     * @param \stdClass[] $rows
     */
    private static function export_rows(\context $context, string $pathkey, array $rows): void {
        if (!$rows) {
            return;
        }
        writer::with_context($context)->export_data(
            [get_string('pluginname', 'block_meetinghouse_admin'), get_string($pathkey, 'block_meetinghouse_admin')],
            (object) ['records' => array_values($rows)]
        );
    }

    /**
     * Export the two preferences the block sets on a user.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid) {
        $prefs = [
            self::PREF_PLACEDGROUP => 'privacy:export:placedgroup',
            self::PREF_SUSPENDEDBYCOHORT => 'privacy:export:suspendedbycohort',
        ];
        foreach ($prefs as $name => $description) {
            $value = get_user_preferences($name, null, $userid);
            if ($value !== null) {
                writer::export_user_preference(
                    'block_meetinghouse_admin',
                    $name,
                    (string) $value,
                    get_string($description, 'block_meetinghouse_admin', s($value))
                );
            }
        }
    }

    /**
     * Delete all personal data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_system) {
            return;
        }
        $DB->delete_records('block_meetinghouse_admin_appraisal_scores');
        $DB->delete_records('block_meetinghouse_admin_appraisal_feedback');
        $DB->delete_records('block_meetinghouse_admin_observations');
        $DB->delete_records('block_meetinghouse_admin_teacher_profiles');
        $DB->delete_records('block_meetinghouse_admin_login_env');
        // A period or a holiday is the program's record, not a person's: it stays, without its author.
        $DB->set_field_select('block_meetinghouse_admin_appraisal_periods', 'createdby', 0, 'createdby <> 0');
        $DB->set_field_select('block_meetinghouse_admin_holidays', 'createdby', 0, 'createdby <> 0');
    }

    /**
     * Delete one user's data.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if (!in_array(\context_system::instance()->id, $contextlist->get_contextids())) {
            return;
        }
        self::delete_users([(int) $contextlist->get_user()->id]);
    }

    /**
     * Delete several users' data in a context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        self::delete_users(array_map('intval', $userlist->get_userids()));
    }

    /**
     * Remove the rows that are about the given users, and their name from rows about the program.
     *
     * A score, feedback or observation the user wrote about another teacher is that teacher's
     * appraisal record, so it stays, in the way a grade stays when its grader is deleted.
     *
     * @param int[] $userids
     */
    private static function delete_users(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        foreach (self::user_columns() as $table => $columns) {
            foreach ($columns['subject'] as $column) {
                [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
                $DB->delete_records_select($table, "$column $insql", $params);
            }
        }
        foreach (['block_meetinghouse_admin_appraisal_periods', 'block_meetinghouse_admin_holidays'] as $table) {
            [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $DB->set_field_select($table, 'createdby', 0, "createdby $insql", $params);
        }
    }
}
