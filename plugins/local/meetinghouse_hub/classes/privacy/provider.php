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
 * Privacy API provider for local_meetinghouse_hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy API provider for local_meetinghouse_hub.
 *
 * Everything the hub stores sits at the system context. A teacher owns their roster row, schedule,
 * availability, leave, professional development and the requests they filed. A coverage or
 * substitution row pairs two teachers, so erasing either removes the row. A reviewer or creator
 * is only named on someone else's row: that row stays for its owner and the name is cleared.
 * A student is the subject of an attendance or behavior request through the record it targets,
 * or through the student id the request's snapshot keeps once that record is gone; their name
 * is taken out of the snapshot and the request itself stays the teacher's.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** Component the hub's files and settings are stored under. */
    private const COMPONENT = 'local_meetinghouse_hub';

    /** File area of PD certificates; the item id is the PD row id. */
    private const CERTIFICATES = 'pd_certificate';

    /** Tables whose rows belong to the one person the column names; erasure deletes the row. */
    private const OWNED = [
        'local_meetinghouse_hub_contracts' => 'userid',
        'local_meetinghouse_hub_roster' => 'userid',
        'local_meetinghouse_hub_leave' => 'userid',
        'local_meetinghouse_hub_schedule' => 'userid',
        'local_meetinghouse_hub_availability' => 'userid',
        'local_meetinghouse_hub_pd' => 'userid',
        'local_meetinghouse_hub_requests' => 'userid',
    ];

    /** Tables whose rows pair two people; erasing either one deletes the row. */
    private const PAIRED = [
        'local_meetinghouse_hub_coverage' => ['requesterid', 'coveredby'],
        'local_meetinghouse_hub_substitutions' => ['originaluserid', 'substituserid'],
    ];

    /** Columns naming who reviewed or created another person's row; erasure writes 0 and keeps the row. */
    private const ACTORS = [
        'local_meetinghouse_hub_leave' => 'reviewedby',
        'local_meetinghouse_hub_pd' => 'reviewedby',
        'local_meetinghouse_hub_requests' => 'reviewedby',
        'local_meetinghouse_hub_substitutions' => 'createdby',
        'local_meetinghouse_hub_classes' => 'createdby',
        'local_meetinghouse_hub_programs' => 'createdby',
    ];

    /** Request types whose target is a record about a student: type => [table, student column]. */
    private const SUBJECTS = [
        'attendance_adjust' => ['mhattendance_records', 'userid'],
        'behavior_remove' => ['mhattendance_behaviors', 'userid'],
    ];

    /**
     * Describe the personal data this plugin stores.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_meetinghouse_hub_roster', [
            'userid' => 'privacy:metadata:roster:userid',
            'department' => 'privacy:metadata:roster:department',
            'status' => 'privacy:metadata:roster:status',
            'notes' => 'privacy:metadata:roster:notes',
            'timecreated' => 'privacy:metadata:roster:timecreated',
            'timemodified' => 'privacy:metadata:roster:timemodified',
        ], 'privacy:metadata:roster');

        $collection->add_database_table('local_meetinghouse_hub_contracts', [
            'userid' => 'privacy:metadata:contracts:userid',
            'contracttype' => 'privacy:metadata:contracts:contracttype',
            'weekhours' => 'privacy:metadata:contracts:weekhours',
            'startdate' => 'privacy:metadata:contracts:startdate',
            'enddate' => 'privacy:metadata:contracts:enddate',
            'notes' => 'privacy:metadata:contracts:notes',
            'status' => 'privacy:metadata:contracts:status',
        ], 'privacy:metadata:contracts');

        $collection->add_database_table('local_meetinghouse_hub_leave', [
            'userid' => 'privacy:metadata:leave:userid',
            'leavetype' => 'privacy:metadata:leave:leavetype',
            'startdate' => 'privacy:metadata:leave:startdate',
            'enddate' => 'privacy:metadata:leave:enddate',
            'reason' => 'privacy:metadata:leave:reason',
            'status' => 'privacy:metadata:leave:status',
            'reviewedby' => 'privacy:metadata:leave:reviewedby',
            'reviewedon' => 'privacy:metadata:leave:reviewedon',
            'reviewnotes' => 'privacy:metadata:leave:reviewnotes',
            'timecreated' => 'privacy:metadata:leave:timecreated',
        ], 'privacy:metadata:leave');

        $collection->add_database_table('local_meetinghouse_hub_schedule', [
            'userid' => 'privacy:metadata:schedule:userid',
            'timeslotid' => 'privacy:metadata:schedule:timeslotid',
            'dayofweek' => 'privacy:metadata:schedule:dayofweek',
            'courseid' => 'privacy:metadata:schedule:courseid',
            'groupid' => 'privacy:metadata:schedule:groupid',
            'classid' => 'privacy:metadata:schedule:classid',
            'building' => 'privacy:metadata:schedule:building',
            'floor' => 'privacy:metadata:schedule:floor',
            'classroom' => 'privacy:metadata:schedule:classroom',
            'effectivefrom' => 'privacy:metadata:schedule:effectivefrom',
            'effectiveto' => 'privacy:metadata:schedule:effectiveto',
            'iscore' => 'privacy:metadata:schedule:iscore',
        ], 'privacy:metadata:schedule');

        $collection->add_database_table('local_meetinghouse_hub_availability', [
            'userid' => 'privacy:metadata:availability:userid',
            'timeslotid' => 'privacy:metadata:availability:timeslotid',
            'dayofweek' => 'privacy:metadata:availability:dayofweek',
            'status' => 'privacy:metadata:availability:status',
            'timemodified' => 'privacy:metadata:availability:timemodified',
        ], 'privacy:metadata:availability');

        $collection->add_database_table('local_meetinghouse_hub_substitutions', [
            'originaluserid' => 'privacy:metadata:substitutions:originaluserid',
            'substituserid' => 'privacy:metadata:substitutions:substituserid',
            'subdate' => 'privacy:metadata:substitutions:subdate',
            'reason' => 'privacy:metadata:substitutions:reason',
            'createdby' => 'privacy:metadata:substitutions:createdby',
            'timecreated' => 'privacy:metadata:substitutions:timecreated',
        ], 'privacy:metadata:substitutions');

        $collection->add_database_table('local_meetinghouse_hub_pd', [
            'userid' => 'privacy:metadata:pd:userid',
            'title' => 'privacy:metadata:pd:title',
            'pdtype' => 'privacy:metadata:pd:pdtype',
            'provider' => 'privacy:metadata:pd:provider',
            'description' => 'privacy:metadata:pd:description',
            'hours' => 'privacy:metadata:pd:hours',
            'startdate' => 'privacy:metadata:pd:startdate',
            'enddate' => 'privacy:metadata:pd:enddate',
            'status' => 'privacy:metadata:pd:status',
            'reviewedby' => 'privacy:metadata:pd:reviewedby',
            'reviewedon' => 'privacy:metadata:pd:reviewedon',
            'certfileid' => 'privacy:metadata:pd:certfileid',
            'externalurl' => 'privacy:metadata:pd:externalurl',
            'timecreated' => 'privacy:metadata:pd:timecreated',
        ], 'privacy:metadata:pd');

        $collection->add_database_table('local_meetinghouse_hub_requests', [
            'userid' => 'privacy:metadata:requests:userid',
            'requesttype' => 'privacy:metadata:requests:requesttype',
            'targetid' => 'privacy:metadata:requests:targetid',
            'targetcontext' => 'privacy:metadata:requests:targetcontext',
            'requestedchange' => 'privacy:metadata:requests:requestedchange',
            'reason' => 'privacy:metadata:requests:reason',
            'status' => 'privacy:metadata:requests:status',
            'reviewedby' => 'privacy:metadata:requests:reviewedby',
            'reviewedon' => 'privacy:metadata:requests:reviewedon',
            'reviewnotes' => 'privacy:metadata:requests:reviewnotes',
            'appliedat' => 'privacy:metadata:requests:appliedat',
            'timecreated' => 'privacy:metadata:requests:timecreated',
        ], 'privacy:metadata:requests');

        $collection->add_database_table('local_meetinghouse_hub_coverage', [
            'requesterid' => 'privacy:metadata:coverage:requesterid',
            'coveredby' => 'privacy:metadata:coverage:coveredby',
            'coveragedate' => 'privacy:metadata:coverage:coveragedate',
            'requestid' => 'privacy:metadata:coverage:requestid',
            'leaveid' => 'privacy:metadata:coverage:leaveid',
            'timecreated' => 'privacy:metadata:coverage:timecreated',
        ], 'privacy:metadata:coverage');

        $collection->add_database_table('local_meetinghouse_hub_classes', [
            'createdby' => 'privacy:metadata:classes:createdby',
            'timecreated' => 'privacy:metadata:classes:timecreated',
        ], 'privacy:metadata:classes');

        $collection->add_database_table('local_meetinghouse_hub_programs', [
            'createdby' => 'privacy:metadata:programs:createdby',
            'timecreated' => 'privacy:metadata:programs:timecreated',
        ], 'privacy:metadata:programs');

        $collection->add_database_table('local_meetinghouse_hub_clients', [
            'contactname' => 'privacy:metadata:clients:contactname',
            'contactemail' => 'privacy:metadata:clients:contactemail',
            'notes' => 'privacy:metadata:clients:notes',
        ], 'privacy:metadata:clients');

        // The ids of the teachers whose On leave status came from an approved leave
        // are kept in one plugin setting, not a table of the hub's own.
        $collection->add_database_table('config_plugins', [
            'value' => 'privacy:metadata:onleave:value',
        ], 'privacy:metadata:onleave');

        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');

        return $collection;
    }

    /**
     * Every [table, column] pair that names a user.
     *
     * @return array[]
     */
    private static function user_columns(): array {
        $columns = [];
        foreach (self::OWNED as $table => $column) {
            $columns[] = [$table, $column];
        }
        foreach (self::PAIRED as $table => $pair) {
            foreach ($pair as $column) {
                $columns[] = [$table, $column];
            }
        }
        foreach (self::ACTORS as $table => $column) {
            $columns[] = [$table, $column];
        }
        return $columns;
    }

    /**
     * The student id a request's snapshot carries, or 0 when it carries none.
     *
     * @param string|null $targetcontext The stored JSON snapshot.
     * @return int
     */
    private static function snapshot_student(?string $targetcontext): int {
        $snapshot = json_decode((string) $targetcontext);
        return (is_object($snapshot) && isset($snapshot->studentid)) ? (int) $snapshot->studentid : 0;
    }

    /**
     * Requests about this student. The target record is one link, but it does not last:
     * the attendance module erases its rows before the hub is asked, an approved removal
     * deletes the behavior entry, and the module may be absent. The student id kept in the
     * snapshot is the link that survives, so both are checked.
     *
     * @param int $userid
     * @return \stdClass[] Request rows keyed by id.
     */
    private static function subject_requests(int $userid): array {
        global $DB;
        $dbman = $DB->get_manager();
        $rows = [];
        foreach (self::SUBJECTS as $type => [$table, $column]) {
            if (!$dbman->table_exists($table)) {
                continue;
            }
            $rows += $DB->get_records_sql(
                "SELECT r.*
                   FROM {local_meetinghouse_hub_requests} r
                   JOIN {" . $table . "} t ON t.id = r.targetid
                  WHERE r.requesttype = :type AND t.$column = :userid",
                ['type' => $type, 'userid' => $userid]
            );
        }
        // The pattern also matches a longer id that starts with this one, so the decoded value decides.
        [$typesql, $params] = $DB->get_in_or_equal(array_keys(self::SUBJECTS), SQL_PARAMS_NAMED, 'subj');
        $params['pattern'] = '%"studentid":' . $userid . '%';
        $candidates = $DB->get_records_select(
            'local_meetinghouse_hub_requests',
            "requesttype $typesql AND " . $DB->sql_like('targetcontext', ':pattern'),
            $params
        );
        foreach ($candidates as $request) {
            if (self::snapshot_student($request->targetcontext) === $userid) {
                $rows[$request->id] = $request;
            }
        }
        return $rows;
    }

    /**
     * The system context, when the hub holds anything about this user.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;

        $contextlist = new contextlist();
        foreach (self::user_columns() as [$table, $column]) {
            if ($DB->record_exists($table, [$column => $userid])) {
                $contextlist->add_system_context();
                return $contextlist;
            }
        }
        if (\local_meetinghouse_hub\leave_status::set_by_leave($userid) || self::subject_requests($userid)) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Everyone the hub holds data about, when asked for the system context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;

        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        foreach (self::user_columns() as [$table, $column]) {
            $userlist->add_from_sql(
                $column,
                "SELECT $column FROM {" . $table . "} WHERE $column IS NOT NULL AND $column > 0",
                []
            );
        }
        $dbman = $DB->get_manager();
        foreach (self::SUBJECTS as $type => [$table, $column]) {
            if (!$dbman->table_exists($table)) {
                continue;
            }
            $userlist->add_from_sql(
                $column,
                "SELECT t.$column
                   FROM {local_meetinghouse_hub_requests} r
                   JOIN {" . $table . "} t ON t.id = r.targetid
                  WHERE r.requesttype = :type",
                ['type' => $type]
            );
        }
        $studentids = [];
        $snapshots = $DB->get_recordset_list(
            'local_meetinghouse_hub_requests',
            'requesttype',
            array_keys(self::SUBJECTS),
            '',
            'id, targetcontext'
        );
        foreach ($snapshots as $request) {
            $studentid = self::snapshot_student($request->targetcontext);
            if ($studentid > 0) {
                $studentids[$studentid] = true;
            }
        }
        $snapshots->close();
        if ($studentids) {
            $userlist->add_users(array_keys($studentids));
        }
        $tracked = array_filter(array_map('intval', explode(
            ',',
            (string) get_config(self::COMPONENT, \local_meetinghouse_hub\leave_status::SETTING)
        )));
        if ($tracked) {
            $userlist->add_users($tracked);
        }
    }

    /**
     * Copy the named fields of each row, with timestamps made readable.
     *
     * @param \stdClass[] $rows
     * @param string[] $fields Fields copied as stored.
     * @param string[] $times Fields holding a timestamp.
     * @return \stdClass[]
     */
    private static function shape(array $rows, array $fields, array $times = []): array {
        $out = [];
        foreach ($rows as $row) {
            $item = new \stdClass();
            foreach ($fields as $field) {
                $item->$field = $row->$field ?? null;
            }
            foreach ($times as $field) {
                $item->$field = empty($row->$field) ? null : transform::datetime((int) $row->$field);
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * Export everything the hub holds about the user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        $system = \context_system::instance();
        if (!in_array((int) $system->id, array_map('intval', $contextlist->get_contextids()), true)) {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;
        $root = get_string('pluginname', self::COMPONENT);
        $writer = writer::with_context($system);
        $write = static function (string $pathkey, array $records) use ($writer, $root): void {
            if ($records) {
                $writer->export_data(
                    [$root, get_string($pathkey, self::COMPONENT)],
                    (object) ['records' => array_values($records)]
                );
            }
        };

        $write('privacy:path:roster', self::shape(
            $DB->get_records('local_meetinghouse_hub_roster', ['userid' => $userid]),
            ['department', 'status', 'notes'],
            ['timecreated', 'timemodified']
        ));

        $write('privacy:path:contracts', self::shape(
            $DB->get_records('local_meetinghouse_hub_contracts', ['userid' => $userid], 'startdate ASC'),
            ['contracttype', 'weekhours', 'notes', 'status'],
            ['startdate', 'enddate']
        ));

        $write('privacy:path:leave', self::shape(
            $DB->get_records('local_meetinghouse_hub_leave', ['userid' => $userid], 'startdate ASC'),
            ['leavetype', 'reason', 'status', 'reviewnotes'],
            ['startdate', 'enddate', 'reviewedon', 'timecreated']
        ));

        $write('privacy:path:schedule', self::shape(
            $DB->get_records_sql(
                "SELECT sc.id, sc.dayofweek, sc.courseid, sc.groupid, sc.classid, sc.building, sc.floor,
                        sc.classroom, sc.effectivefrom, sc.effectiveto, sc.iscore,
                        ts.name AS timeslot, ts.starttime, ts.endtime
                   FROM {local_meetinghouse_hub_schedule} sc
              LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
                  WHERE sc.userid = :userid
               ORDER BY sc.effectivefrom ASC, sc.id ASC",
                ['userid' => $userid]
            ),
            ['dayofweek', 'timeslot', 'starttime', 'endtime', 'courseid', 'groupid', 'classid', 'building',
             'floor', 'classroom', 'iscore'],
            ['effectivefrom', 'effectiveto']
        ));

        $write('privacy:path:availability', self::shape(
            $DB->get_records_sql(
                "SELECT a.id, a.dayofweek, a.status, a.timemodified,
                        ts.name AS timeslot, ts.starttime, ts.endtime
                   FROM {local_meetinghouse_hub_availability} a
              LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = a.timeslotid
                  WHERE a.userid = :userid
               ORDER BY a.dayofweek ASC, a.id ASC",
                ['userid' => $userid]
            ),
            ['dayofweek', 'timeslot', 'starttime', 'endtime', 'status'],
            ['timemodified']
        ));

        $pdrows = $DB->get_records('local_meetinghouse_hub_pd', ['userid' => $userid], 'startdate ASC');
        $pdpath = [$root, get_string('privacy:path:pd', self::COMPONENT)];
        $write('privacy:path:pd', self::shape(
            $pdrows,
            ['title', 'pdtype', 'provider', 'description', 'hours', 'status', 'externalurl'],
            ['startdate', 'enddate', 'reviewedon', 'timecreated']
        ));
        foreach ($pdrows as $pd) {
            $writer->export_area_files($pdpath, self::COMPONENT, self::CERTIFICATES, $pd->id);
        }

        $requests = $DB->get_records('local_meetinghouse_hub_requests', ['userid' => $userid], 'timecreated ASC');
        foreach ($requests as $request) {
            // The snapshot names the student the request is about; that name is the student's, not the teacher's.
            $snapshot = json_decode((string) $request->targetcontext);
            if (is_object($snapshot)) {
                unset($snapshot->student, $snapshot->studentid);
                $request->targetcontext = json_encode($snapshot);
            }
        }
        $write('privacy:path:requests', self::shape(
            $requests,
            ['requesttype', 'targetcontext', 'requestedchange', 'reason', 'status', 'reviewnotes'],
            ['reviewedon', 'appliedat', 'timecreated']
        ));

        // A request about the user as a student is the filing teacher's row,
        // so only what describes the student goes out, not the teacher's reason.
        $write('privacy:path:requestsabout', self::shape(
            self::subject_requests($userid),
            ['requesttype', 'targetcontext', 'requestedchange', 'status'],
            ['reviewedon', 'timecreated']
        ));

        $coverage = $DB->get_records_select(
            'local_meetinghouse_hub_coverage',
            'requesterid = :u1 OR coveredby = :u2',
            ['u1' => $userid, 'u2' => $userid],
            'coveragedate ASC'
        );
        foreach ($coverage as $row) {
            // The other teacher's identity is theirs, so only the user's side is named.
            $row->role = ((int) $row->coveredby === $userid) ? 'coveredby' : 'requester';
            // The absence behind a cover row is the covered teacher's own leave,
            // so it goes out to them and not to the teacher who covers.
            $row->absence = ($row->role === 'requester' && !empty($row->leaveid)) ? (int) $row->leaveid : null;
        }
        $write('privacy:path:coverage', self::shape($coverage, ['role', 'absence'], ['coveragedate', 'timecreated']));

        $substitutions = $DB->get_records_select(
            'local_meetinghouse_hub_substitutions',
            'originaluserid = :u1 OR substituserid = :u2',
            ['u1' => $userid, 'u2' => $userid],
            'subdate ASC'
        );
        foreach ($substitutions as $row) {
            $row->role = ((int) $row->substituserid === $userid) ? 'substitute' : 'original';
        }
        $write('privacy:path:substitutions', self::shape($substitutions, ['role', 'reason'], ['subdate', 'timecreated']));

        // Decisions the user made on other people's requests: the decision is
        // theirs, the request is not, so the requester and the reason stay out.
        $reviews = [];
        foreach (
            ['leave' => 'local_meetinghouse_hub_leave', 'pd' => 'local_meetinghouse_hub_pd',
                'request' => 'local_meetinghouse_hub_requests'] as $kind => $table
        ) {
            foreach ($DB->get_records($table, ['reviewedby' => $userid], 'reviewedon ASC') as $row) {
                $row->kind = $kind;
                $reviews[] = $row;
            }
        }
        $write('privacy:path:reviews', self::shape($reviews, ['kind', 'status', 'reviewnotes'], ['reviewedon']));

        $created = [];
        foreach (
            ['class' => 'local_meetinghouse_hub_classes', 'program' => 'local_meetinghouse_hub_programs',
                'substitution' => 'local_meetinghouse_hub_substitutions'] as $kind => $table
        ) {
            foreach ($DB->get_records($table, ['createdby' => $userid], 'timecreated ASC') as $row) {
                $row->kind = $kind;
                $created[] = $row;
            }
        }
        $write('privacy:path:created', self::shape($created, ['kind', 'id'], ['timecreated']));

        if (\local_meetinghouse_hub\leave_status::set_by_leave($userid)) {
            $write('privacy:path:onleave', [(object) ['onleavefromleave' => transform::yesno(true)]]);
        }
    }

    /**
     * Delete all personal data the hub holds, when asked for the system context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;

        if (!$context instanceof \context_system) {
            return;
        }

        // A coverage row holds a role and a group membership open; they go with it.
        foreach ($DB->get_records('local_meetinghouse_hub_coverage', null, '', 'id') as $coverage) {
            \local_meetinghouse_hub\coverage::revoke((int) $coverage->id);
        }
        // The schedule rows are what closeout reads, so the teaching access
        // they justify is withdrawn before they go.
        $classids = $DB->get_fieldset_sql("SELECT DISTINCT classid FROM {local_meetinghouse_hub_schedule}");
        foreach ($classids as $classid) {
            \local_meetinghouse_hub\closeout::run((int) $classid);
        }

        foreach (array_keys(self::PAIRED) as $table) {
            $DB->delete_records($table);
        }
        foreach (array_keys(self::OWNED) as $table) {
            $DB->delete_records($table);
        }
        get_file_storage()->delete_area_files($context->id, self::COMPONENT, self::CERTIFICATES);
        foreach (self::ACTORS as $table => $column) {
            $DB->set_field_select($table, $column, 0, "$column IS NOT NULL AND $column <> 0");
        }
        unset_config(\local_meetinghouse_hub\leave_status::SETTING, self::COMPONENT);
    }

    /**
     * Delete the user's data, when the system context is among those approved.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        $system = \context_system::instance();
        if (in_array((int) $system->id, array_map('intval', $contextlist->get_contextids()), true)) {
            self::delete_user((int) $contextlist->get_user()->id);
        }
    }

    /**
     * Delete the data of several users, when asked for the system context.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::delete_user((int) $userid);
        }
    }

    /**
     * Remove one person from the hub.
     *
     * @param int $userid
     */
    private static function delete_user(int $userid): void {
        global $DB;

        $system = \context_system::instance();

        $coverage = $DB->get_records_select(
            'local_meetinghouse_hub_coverage',
            'requesterid = :u1 OR coveredby = :u2',
            ['u1' => $userid, 'u2' => $userid],
            '',
            'id'
        );
        foreach ($coverage as $row) {
            // The grant is tagged with the row id; without the row nothing would ever revoke it.
            \local_meetinghouse_hub\coverage::revoke((int) $row->id);
            $DB->delete_records('local_meetinghouse_hub_coverage', ['id' => $row->id]);
        }
        $DB->delete_records_select(
            'local_meetinghouse_hub_substitutions',
            'originaluserid = :u1 OR substituserid = :u2',
            ['u1' => $userid, 'u2' => $userid]
        );

        $fs = get_file_storage();
        foreach ($DB->get_records('local_meetinghouse_hub_pd', ['userid' => $userid], '', 'id') as $pd) {
            $fs->delete_area_files($system->id, self::COMPONENT, self::CERTIFICATES, $pd->id);
        }

        // With the schedule rows gone nothing can find the class group and
        // teaching role they held open, so each class is closed out for this teacher.
        $classids = $DB->get_fieldset_sql(
            "SELECT DISTINCT classid FROM {local_meetinghouse_hub_schedule} WHERE userid = :userid",
            ['userid' => $userid]
        );
        $DB->delete_records('local_meetinghouse_hub_schedule', ['userid' => $userid]);
        foreach ($classids as $classid) {
            \local_meetinghouse_hub\closeout::release($userid, (int) $classid);
        }

        foreach (self::OWNED as $table => $column) {
            $DB->delete_records($table, [$column => $userid]);
        }
        foreach (self::ACTORS as $table => $column) {
            $DB->set_field($table, $column, 0, [$column => $userid]);
        }
        if (\local_meetinghouse_hub\leave_status::set_by_leave($userid)) {
            \local_meetinghouse_hub\leave_status::forget($userid);
        }

        // What is left names the user only as a student, inside the snapshot a
        // teacher's request took of their record.
        foreach (self::subject_requests($userid) as $request) {
            $snapshot = json_decode((string) $request->targetcontext);
            if (!is_object($snapshot)) {
                continue;
            }
            unset($snapshot->student, $snapshot->studentid, $snapshot->notes);
            $DB->set_field(
                'local_meetinghouse_hub_requests',
                'targetcontext',
                json_encode($snapshot),
                ['id' => $request->id]
            );
        }
    }
}
