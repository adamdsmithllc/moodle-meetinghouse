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
 * Privacy API provider for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_meetinghouse_transcript\exam_integrity;

/**
 * Privacy API implementation.
 *
 * Everything the plugin holds about a person sits in the system context.
 * A student's own rows and files are deleted with the student. A row that
 * only names a staff member as the person who did something keeps its
 * history and loses the name. The transcript issue record keeps its
 * verification code and loses the link to the student.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var string Prefix of every table this plugin owns. */
    private const PREFIX = 'local_meetinghouse_transcript_';

    /** @var string The one user preference the plugin sets. */
    private const PREFERENCE = 'local_meetinghouse_transcript_extexam_migdismissed';

    /** @var string[] File areas filed under the student's user id. */
    private const USER_FILEAREAS = ['generated', 'certificates', 'issued'];

    /**
     * The tables handled by one shared set of rules, by short name.
     *
     * user:   the column naming the person the row is about; their rows are
     *         exported to them and deleted with them. Null when the row is
     *         about no one person.
     * staff:  columns naming who did something, mapped to the value that
     *         blanks them (0 where the column is NOT NULL).
     * fields: the columns declared in the metadata.
     */
    private const TABLES = [
        'absences' => [
            'user' => 'userid',
            'staff' => ['reviewedby' => null],
            'fields' => ['userid', 'absencedate', 'reason', 'details', 'status', 'reviewedby', 'reviewnote',
                'timecreated'],
        ],
        'info_changes' => [
            'user' => 'userid',
            'staff' => ['reviewedby' => null],
            'fields' => ['userid', 'field_key', 'old_value', 'new_value', 'reason', 'status', 'reviewedby',
                'reviewnote', 'timecreated'],
        ],
        'dismissals' => [
            'user' => 'userid',
            'staff' => ['dismissedby' => 0, 'undismissedby' => null],
            'fields' => ['userid', 'cohortid', 'reason', 'notes', 'dismissedby', 'timedismissed', 'undismissedby',
                'timeundismissed', 'undismissnote'],
        ],
        'promotions' => [
            'user' => 'userid',
            'staff' => ['promotedby' => 0],
            'fields' => ['userid', 'sourcecourseid', 'destcourseid', 'sourceaction', 'promotedby', 'timepromoted'],
        ],
        'exam_grades' => [
            'user' => 'userid',
            'staff' => ['gradedby' => 0, 'flaggedby' => null],
            'fields' => ['examid', 'userid', 'score', 'gradedby', 'timegraded', 'flagged', 'flaggedby', 'timeflagged', 'flagnote'],
        ],
        'exam_makeups' => [
            'user' => 'userid',
            'staff' => ['invigilatorid' => null, 'usermodified' => 0],
            'fields' => ['examid', 'userid', 'mode', 'sittingdate', 'starttime', 'duration', 'invigilatorid', 'notes', 'status',
                'usermodified'],
        ],
        'returns' => [
            'user' => 'userid',
            'staff' => ['createdby' => 0, 'placedby' => 0],
            'fields' => ['userid', 'route', 'fromcohortid', 'tocohortid', 'leftclass', 'classname', 'result', 'note', 'createdby',
                'timecreated', 'placedby', 'timeplaced', 'placenote'],
        ],
        'reissues' => [
            'user' => 'userid',
            'staff' => ['doneby' => 0],
            'fields' => ['issueid', 'newissueid', 'userid', 'reason', 'doneby', 'timecreated'],
        ],
        'exam_grade_history' => [
            'user' => 'userid',
            'staff' => ['changedby' => 0],
            'fields' => ['examid', 'userid', 'action', 'oldscore', 'newscore', 'changedby', 'note', 'timechanged'],
        ],
        'class_ratings' => [
            'user' => 'userid',
            'staff' => ['teacherid' => null],
            'fields' => ['groupid', 'userid', 'teacherid', 'labelid', 'note', 'timemodified'],
        ],
        'class_rating_answers' => [
            'user' => 'teacherid',
            'staff' => [],
            'fields' => ['requestid', 'teacherid', 'timecreated'],
        ],
        'examrev_attempt' => [
            'user' => 'userid',
            'staff' => [],
            'fields' => ['quizid', 'userid', 'attemptid', 'totalscore', 'totalmax', 'sectionsjson', 'subskillsjson',
                'durationsec'],
        ],
        'cohort_coords' => [
            'user' => 'userid',
            'staff' => [],
            'fields' => ['cohortid', 'userid', 'coord_type', 'timecreated'],
        ],
        'tenant_users' => [
            'user' => 'userid',
            'staff' => [],
            'fields' => ['tenantid', 'userid', 'role', 'timecreated'],
        ],
        'profiles' => [
            'user' => null,
            'staff' => ['createdby' => 0],
            'fields' => ['name', 'createdby', 'timecreated'],
        ],
        'schedules' => [
            'user' => null,
            'staff' => ['createdby' => 0],
            'fields' => ['cohortid', 'createdby', 'timecreated'],
        ],
        'scale_versions' => [
            'user' => null,
            'staff' => ['createdby' => 0, 'publishedby' => 0],
            'fields' => ['createdby', 'timecreated', 'publishedby', 'timepublished'],
        ],
        'exam_schemes' => [
            'user' => null,
            'staff' => ['createdby' => 0, 'releasedby' => null],
            'fields' => ['cohortid', 'createdby', 'releasedby', 'releasedat'],
        ],
        'class_rating_requests' => [
            'user' => null,
            'staff' => ['requestedby' => 0],
            'fields' => ['groupid', 'requestedby', 'note', 'timecreated'],
        ],
        'report_notes' => [
            'user' => null,
            'staff' => ['usermodified' => 0],
            'fields' => ['cohortid', 'groupid', 'note', 'usermodified', 'timemodified'],
        ],
        'examrev_flagged' => [
            'user' => null,
            'staff' => ['flaggedby' => 0],
            'fields' => ['quizid', 'flaggedby', 'timeflagged'],
        ],
    ];

    /**
     * Describe the personal data the plugin stores and where it sends any.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        foreach (self::TABLES as $short => $spec) {
            $fields = [];
            foreach ($spec['fields'] as $field) {
                $fields[$field] = "privacy:metadata:{$short}:{$field}";
            }
            $collection->add_database_table(self::PREFIX . $short, $fields, "privacy:metadata:{$short}");
        }

        // Scope 'student' rows are keyed by the student's user id.
        $collection->add_database_table(self::PREFIX . 'examrev_commentary', [
            'scopeid'       => 'privacy:metadata:examrev_commentary:scopeid',
            'bodyjson'      => 'privacy:metadata:examrev_commentary:bodyjson',
            'model'         => 'privacy:metadata:examrev_commentary:model',
            'timegenerated' => 'privacy:metadata:examrev_commentary:timegenerated',
        ], 'privacy:metadata:examrev_commentary');

        // A school's contact is typed in by staff and is tied to no account,
        // so it is declared here and cleared only when everything is.
        $collection->add_database_table(self::PREFIX . 'tenants', [
            'contactname'  => 'privacy:metadata:tenants:contactname',
            'contactemail' => 'privacy:metadata:tenants:contactemail',
        ], 'privacy:metadata:tenants');

        $collection->add_database_table('local_meetinghouse_transcript_issues', [
            'studentid'   => 'privacy:metadata:issues:studentid',
            'userid'      => 'privacy:metadata:issues:userid',
            'verifycode'  => 'privacy:metadata:issues:verifycode',
            'format'      => 'privacy:metadata:issues:format',
            'generatedby' => 'privacy:metadata:issues:generatedby',
            'timecreated' => 'privacy:metadata:issues:timecreated',
            'docname'     => 'privacy:metadata:issues:docname',
            'docissuer'   => 'privacy:metadata:issues:docissuer',
            'tenantid'    => 'privacy:metadata:issues:tenantid',
            'coursesjson' => 'privacy:metadata:issues:coursesjson',
            'supersededat' => 'privacy:metadata:issues:supersededat',
            'reissueof'   => 'privacy:metadata:issues:reissueof',
        ], 'privacy:metadata:issues');

        $collection->add_database_table('local_meetinghouse_transcript_exam_sittings', [
            'gradeentryid' => 'privacy:metadata:local_meetinghouse_transcript_exam_sittings:gradeentryid',
            'gradecheckid' => 'privacy:metadata:local_meetinghouse_transcript_exam_sittings:gradecheckid',
            'sittingdate'  => 'privacy:metadata:local_meetinghouse_transcript_exam_sittings:sittingdate',
        ], 'privacy:metadata:local_meetinghouse_transcript_exam_sittings');

        $collection->add_database_table('local_meetinghouse_transcript_exam_invigilators', [
            'userid'      => 'privacy:metadata:local_meetinghouse_transcript_exam_invigilators:userid',
            'role'        => 'privacy:metadata:local_meetinghouse_transcript_exam_invigilators:role',
            'timecreated' => 'privacy:metadata:local_meetinghouse_transcript_exam_invigilators:timecreated',
        ], 'privacy:metadata:local_meetinghouse_transcript_exam_invigilators');

        $collection->add_database_table('local_meetinghouse_transcript_exam_applylog', [
            'userid'      => 'privacy:metadata:local_meetinghouse_transcript_exam_applylog:userid',
            'cmid'        => 'privacy:metadata:local_meetinghouse_transcript_exam_applylog:cmid',
            'action'      => 'privacy:metadata:local_meetinghouse_transcript_exam_applylog:action',
            'timeapplied' => 'privacy:metadata:local_meetinghouse_transcript_exam_applylog:timeapplied',
        ], 'privacy:metadata:local_meetinghouse_transcript_exam_applylog');

        $collection->add_database_table('local_meetinghouse_transcript_exam_quizmap', [
            'usermodified' => 'privacy:metadata:local_meetinghouse_transcript_exam_quizmap:usermodified',
            'timemodified' => 'privacy:metadata:local_meetinghouse_transcript_exam_quizmap:timemodified',
        ], 'privacy:metadata:local_meetinghouse_transcript_exam_quizmap');

        $collection->add_database_table('local_meetinghouse_transcript_grade_carry', [
            'userid'      => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:userid',
            'srcscore'    => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:srcscore',
            'dstscore'    => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:dstscore',
            'outcome'     => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:outcome',
            'carriedby'   => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:carriedby',
            'timecarried' => 'privacy:metadata:local_meetinghouse_transcript_grade_carry:timecarried',
        ], 'privacy:metadata:local_meetinghouse_transcript_grade_carry');

        $fields = [];
        foreach (
            ['userid', 'cohortid', 'examcode', 'testdate', 'overall', 'scores', 'cefr', 'reportref',
                'centerverifiedby', 'netverifiedby', 'notes', 'enteredby', 'modifiedby', 'timecreated'] as $f
        ) {
            $fields[$f] = 'privacy:metadata:local_meetinghouse_transcript_extexam:' . $f;
        }
        $collection->add_database_table(
            'local_meetinghouse_transcript_extexam',
            $fields,
            'privacy:metadata:local_meetinghouse_transcript_extexam'
        );

        $fields = [];
        foreach (['examid', 'userid', 'action', 'detail', 'actorid', 'timecreated'] as $f) {
            $fields[$f] = 'privacy:metadata:local_meetinghouse_transcript_extexam_log:' . $f;
        }
        $collection->add_database_table(
            'local_meetinghouse_transcript_extexam_log',
            $fields,
            'privacy:metadata:local_meetinghouse_transcript_extexam_log'
        );

        $fields = [];
        foreach (['userid', 'testdate', 'listening', 'reading', 'writing', 'speaking', 'notes', 'recordedby'] as $f) {
            $fields[$f] = 'privacy:metadata:local_meetinghouse_transcript_ielts_results:' . $f;
        }
        $collection->add_database_table(
            'local_meetinghouse_transcript_ielts_results',
            $fields,
            'privacy:metadata:local_meetinghouse_transcript_ielts_results'
        );

        // Stored transcripts and certificates, absence documents, and score
        // reports uploaded with English exam results.
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:files');

        // Absence, dismissal, grade release and completion notices.
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');

        $collection->add_user_preference(self::PREFERENCE, 'privacy:metadata:preference:extexam_migdismissed');

        // AI exam commentary: off unless a site admin turns it on and enters
        // the school's own key. Students leave the site as per-exam codes.
        $collection->add_external_location_link('anthropic', [
            'studentcode' => 'privacy:metadata:anthropic:studentcode',
            'score'       => 'privacy:metadata:anthropic:score',
            'cohortclass' => 'privacy:metadata:anthropic:cohortclass',
        ], 'privacy:metadata:anthropic');

        return $collection;
    }

    /**
     * Whether the tables in TABLES, the student commentary or the stored
     * documents hold anything about a user.
     *
     * @param int $userid
     * @return bool
     */
    private static function has_shared_rule_data(int $userid): bool {
        global $DB;
        foreach (self::TABLES as $short => $spec) {
            $columns = array_keys($spec['staff']);
            if ($spec['user'] !== null) {
                $columns[] = $spec['user'];
            }
            foreach ($columns as $column) {
                if ($DB->record_exists(self::PREFIX . $short, [$column => $userid])) {
                    return true;
                }
            }
        }
        if ($DB->record_exists(self::PREFIX . 'examrev_commentary', ['scope' => 'student', 'scopeid' => $userid])) {
            return true;
        }
        foreach (self::outlier_commentary_students() as $students) {
            if (in_array($userid, $students)) {
                return true;
            }
        }
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        foreach (self::USER_FILEAREAS as $area) {
            if (!$fs->is_area_empty($contextid, 'local_meetinghouse_transcript', $area, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The students each stored outliers commentary refers to by code. The
     * list sits inside the commentary body, so it cannot be read with SQL.
     *
     * @return array commentary row id => int[] user ids
     */
    private static function outlier_commentary_students(): array {
        global $DB;
        $out = [];
        $rows = $DB->get_records(self::PREFIX . 'examrev_commentary', ['scope' => 'admin_aberrant'], '', 'id, bodyjson');
        foreach ($rows as $row) {
            $students = array_values(\local_meetinghouse_transcript\examreview\commentary::student_codes_in(
                $row->bodyjson === null ? null : (string) $row->bodyjson
            ));
            if ($students) {
                $out[(int) $row->id] = $students;
            }
        }
        return $out;
    }

    /**
     * The contexts that hold a user's data: the system context or none.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::has_shared_rule_data($userid)) {
            $contextlist->add_system_context();
        }
        $contextlist->add_from_sql(
            "SELECT DISTINCT ctx.id
             FROM {local_meetinghouse_transcript_issues} i
             JOIN {context} ctx ON ctx.contextlevel = :level AND ctx.instanceid = 0
             WHERE i.userid = :userid OR i.generatedby = :generatedby",
            ['level' => CONTEXT_SYSTEM, 'userid' => $userid, 'generatedby' => $userid]
        );
        $contextlist->add_from_sql(
            "SELECT ctx.id
             FROM {context} ctx
             WHERE ctx.contextlevel = :level AND ctx.instanceid = 0
               AND (EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_sittings} st
                             WHERE st.gradeentryid = :u1 OR st.gradecheckid = :u2)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_invigilators} iv
                                WHERE iv.userid = :u3)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_applylog} al
                                WHERE al.userid = :u4)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_quizmap} qm
                                WHERE qm.usermodified = :u5)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_grade_carry} gc
                                WHERE gc.userid = :u6 OR gc.carriedby = :u7))",
            ['level' => CONTEXT_SYSTEM, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid,
                'u4' => $userid, 'u5' => $userid, 'u6' => $userid, 'u7' => $userid]
        );
        $contextlist->add_from_sql(
            "SELECT ctx.id
             FROM {context} ctx
             WHERE ctx.contextlevel = :level AND ctx.instanceid = 0
               AND (EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_extexam} x
                             WHERE x.userid = :u1 OR x.enteredby = :u2 OR x.modifiedby = :u3
                                   OR x.centerverifiedby = :u4 OR x.netverifiedby = :u5)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_extexam_log} xl
                                WHERE xl.userid = :u6 OR xl.actorid = :u7)
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_ielts_results} ir
                                WHERE ir.userid = :u8 OR ir.recordedby = :u9))",
            ['level' => CONTEXT_SYSTEM, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid, 'u4' => $userid,
                'u5' => $userid, 'u6' => $userid, 'u7' => $userid, 'u8' => $userid, 'u9' => $userid]
        );
        return $contextlist;
    }

    /**
     * Everyone the plugin holds data about, in the system context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        foreach (self::TABLES as $short => $spec) {
            $columns = array_keys($spec['staff']);
            if ($spec['user'] !== null) {
                $columns[] = $spec['user'];
            }
            foreach ($columns as $column) {
                $userlist->add_from_sql(
                    $column,
                    "SELECT {$column} FROM {" . self::PREFIX . $short . "} WHERE {$column} > 0",
                    []
                );
            }
        }
        $userlist->add_from_sql(
            'scopeid',
            "SELECT scopeid FROM {local_meetinghouse_transcript_examrev_commentary}
              WHERE scope = :scope AND scopeid > 0",
            ['scope' => 'student']
        );
        foreach (self::outlier_commentary_students() as $students) {
            $userlist->add_users($students);
        }
        foreach (self::USER_FILEAREAS as $i => $area) {
            $userlist->add_from_sql(
                'itemid',
                "SELECT itemid FROM {files}
                  WHERE contextid = :ctx{$i} AND component = :comp{$i} AND filearea = :area{$i} AND itemid > 0",
                ["ctx{$i}" => $context->id, "comp{$i}" => 'local_meetinghouse_transcript', "area{$i}" => $area]
            );
        }
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {local_meetinghouse_transcript_issues} WHERE userid IS NOT NULL",
            []
        );
        $userlist->add_from_sql(
            'generatedby',
            "SELECT generatedby FROM {local_meetinghouse_transcript_issues}",
            []
        );
        $userlist->add_from_sql(
            'gradeentryid',
            "SELECT gradeentryid FROM {local_meetinghouse_transcript_exam_sittings} WHERE gradeentryid IS NOT NULL",
            []
        );
        $userlist->add_from_sql(
            'gradecheckid',
            "SELECT gradecheckid FROM {local_meetinghouse_transcript_exam_sittings} WHERE gradecheckid IS NOT NULL",
            []
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {local_meetinghouse_transcript_exam_invigilators}",
            []
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {local_meetinghouse_transcript_exam_applylog} WHERE userid > 0",
            []
        );
        $userlist->add_from_sql(
            'usermodified',
            "SELECT usermodified FROM {local_meetinghouse_transcript_exam_quizmap} WHERE usermodified > 0",
            []
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT userid FROM {local_meetinghouse_transcript_grade_carry}",
            []
        );
        $userlist->add_from_sql(
            'carriedby',
            "SELECT carriedby FROM {local_meetinghouse_transcript_grade_carry} WHERE carriedby > 0",
            []
        );
        foreach (['userid', 'enteredby', 'modifiedby', 'centerverifiedby', 'netverifiedby'] as $field) {
            $userlist->add_from_sql($field, "SELECT {$field} FROM {local_meetinghouse_transcript_extexam} WHERE {$field} > 0", []);
        }
        foreach (['userid', 'actorid'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT {$field} FROM {local_meetinghouse_transcript_extexam_log} WHERE {$field} > 0",
                []
            );
        }
        foreach (['userid', 'recordedby'] as $field) {
            $userlist->add_from_sql(
                $field,
                "SELECT {$field} FROM {local_meetinghouse_transcript_ielts_results} WHERE {$field} > 0",
                []
            );
        }
    }

    /**
     * Export everything held about the user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = $contextlist->get_user()->id;
        $insystem = false;
        foreach ($contextlist->get_contexts() as $context) {
            $insystem = $insystem || $context->contextlevel == CONTEXT_SYSTEM;
        }
        if (!$insystem) {
            return;
        }

        $issues = $DB->get_records_select(
            'local_meetinghouse_transcript_issues',
            'userid = :uid OR generatedby = :gid',
            ['uid' => $userid, 'gid' => $userid]
        );

        // A document that this person made for somebody else has that person's name on it.
        foreach ($issues as $issue) {
            if ((int) $issue->userid !== (int) $userid) {
                unset($issue->docname);
            }
        }

        if ($issues) {
            $context = \context_system::instance();
            writer::with_context($context)->export_data(
                [get_string('pluginname', 'local_meetinghouse_transcript')],
                (object) ['issues' => array_values($issues)]
            );
        }

        $sittings = $DB->get_records_select(
            'local_meetinghouse_transcript_exam_sittings',
            'gradeentryid = :u1 OR gradecheckid = :u2',
            ['u1' => $userid, 'u2' => $userid],
            'sittingdate',
            'id, examid, groupid, part, component, sittingdate, starttime, gradeentryid, gradecheckid'
        );
        $invigilating = $DB->get_records_sql(
            "SELECT iv.id, iv.role, iv.timecreated, st.examid, st.groupid, st.component, st.sittingdate
               FROM {local_meetinghouse_transcript_exam_invigilators} iv
               JOIN {local_meetinghouse_transcript_exam_sittings} st ON st.id = iv.sittingid
              WHERE iv.userid = :uid",
            ['uid' => $userid]
        );
        if ($sittings || $invigilating) {
            writer::with_context(\context_system::instance())->export_data(
                [get_string('pluginname', 'local_meetinghouse_transcript'),
                    get_string('examschedule', 'local_meetinghouse_transcript')],
                (object) ['gradestaff' => array_values($sittings), 'invigilating' => array_values($invigilating)]
            );
        }

        $applied = $DB->get_records(
            'local_meetinghouse_transcript_exam_applylog',
            ['userid' => $userid],
            'timeapplied',
            'id, cmid, quizid, groupid, action, timeopen, timeclose, timelimit, passwordset, timeapplied'
        );
        $bindings = $DB->get_records(
            'local_meetinghouse_transcript_exam_quizmap',
            ['usermodified' => $userid],
            'timemodified',
            'id, courseid, examnumber, part, component, cmid, active, timemodified'
        );
        if ($applied || $bindings) {
            writer::with_context(\context_system::instance())->export_data(
                [get_string('pluginname', 'local_meetinghouse_transcript'),
                    get_string('examsettings_title', 'local_meetinghouse_transcript')],
                (object) ['applied' => array_values($applied), 'quizmap' => array_values($bindings)]
            );
        }

        $carried = $DB->get_records(
            'local_meetinghouse_transcript_grade_carry',
            ['userid' => $userid],
            'timecarried',
            'id, action, fromgroupid, togroupid, srcexamid, srcexamname, srcscore, srcmax, dstexamid,'
            . ' dstexamname, dstscore, outcome, timecarried'
        );
        $carriedfor = $DB->get_records(
            'local_meetinghouse_transcript_grade_carry',
            ['carriedby' => $userid],
            'timecarried',
            'id, action, userid, srcexamid, dstexamid, outcome, timecarried'
        );
        if ($carried || $carriedfor) {
            writer::with_context(\context_system::instance())->export_data(
                [get_string('pluginname', 'local_meetinghouse_transcript'),
                    get_string('carry_log_title', 'local_meetinghouse_transcript')],
                (object) ['mygrades' => array_values($carried), 'carriedbyme' => array_values($carriedfor)]
            );
        }

        self::export_extexams((int)$userid);
        self::export_shared_rule_data((int)$userid);
    }

    /**
     * Export the tables in TABLES, the student's own commentary and the
     * stored documents.
     *
     * A row about the user is exported whole. A row about someone else that
     * only names the user as staff is exported as its id and the part the
     * user played, so one person's export never carries another's record.
     *
     * @param int $userid
     */
    private static function export_shared_rule_data(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        $root = get_string('pluginname', 'local_meetinghouse_transcript');

        foreach (self::TABLES as $short => $spec) {
            $table = self::PREFIX . $short;
            $own = $spec['user'] !== null ? $DB->get_records($table, [$spec['user'] => $userid], 'id') : [];
            $acted = [];
            foreach (array_keys($spec['staff']) as $column) {
                foreach ($DB->get_fieldset_select($table, 'id', "{$column} = :uid", ['uid' => $userid]) as $id) {
                    if (!isset($own[$id])) {
                        $acted[] = (object) ['id' => (int) $id, 'as' => $column];
                    }
                }
            }
            if (!$own && !$acted) {
                continue;
            }
            $subcontext = [$root, get_string("privacy:export:{$short}", 'local_meetinghouse_transcript')];
            writer::with_context($context)->export_data(
                $subcontext,
                (object) ['records' => array_values($own), 'actedon' => $acted]
            );
            $area = ['absences' => 'absence_documentation', 'exam_grades' => exam_integrity::FILEAREA][$short] ?? null;
            foreach ($area ? $own : [] as $record) {
                writer::with_context($context)->export_area_files(
                    array_merge($subcontext, [(string) $record->id]),
                    'local_meetinghouse_transcript',
                    $area,
                    (int) $record->id
                );
            }
        }

        $commentary = $DB->get_records(
            self::PREFIX . 'examrev_commentary',
            ['scope' => 'student', 'scopeid' => $userid],
            'id',
            'id, quizid, tier, bodyjson, model, timegenerated'
        );
        if ($commentary) {
            writer::with_context($context)->export_data(
                [$root, get_string('privacy:export:examrev_commentary', 'local_meetinghouse_transcript')],
                (object) ['records' => array_values($commentary)]
            );
        }

        $fs = get_file_storage();
        foreach (self::USER_FILEAREAS as $area) {
            if (!$fs->is_area_empty($context->id, 'local_meetinghouse_transcript', $area, $userid)) {
                writer::with_context($context)->export_area_files(
                    [$root, get_string("privacy:export:{$area}", 'local_meetinghouse_transcript')],
                    'local_meetinghouse_transcript',
                    $area,
                    $userid
                );
            }
        }
    }

    /**
     * Export the one preference the plugin keeps for a user.
     *
     * @param int $userid
     */
    public static function export_user_preferences(int $userid): void {
        $value = get_user_preferences(self::PREFERENCE, null, $userid);
        if ($value !== null) {
            writer::export_user_preference(
                'local_meetinghouse_transcript',
                self::PREFERENCE,
                $value,
                get_string('privacy:metadata:preference:extexam_migdismissed', 'local_meetinghouse_transcript')
            );
        }
    }

    /**
     * Delete the students' rows and files under the shared rules, and take
     * the same people's names off rows they only acted on.
     *
     * @param int[] $userids
     */
    private static function delete_shared_rule_data(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        $fs = get_file_storage();
        $contextid = \context_system::instance()->id;
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pu');

        // The documents first, while the rows that name them still exist.
        $absenceids = $DB->get_fieldset_select(self::PREFIX . 'absences', 'id', "userid {$insql}", $params);
        foreach ($absenceids as $id) {
            $fs->delete_area_files($contextid, 'local_meetinghouse_transcript', 'absence_documentation', (int) $id);
        }
        exam_integrity::delete_evidence("userid {$insql}", $params);
        foreach ($userids as $userid) {
            foreach (self::USER_FILEAREAS as $area) {
                $fs->delete_area_files($contextid, 'local_meetinghouse_transcript', $area, (int) $userid);
            }
        }

        // The outliers commentary of an exam can describe one of its
        // candidates, so it goes too; staff can generate it again.
        $quizids = $DB->get_fieldset_select(self::PREFIX . 'examrev_attempt', 'DISTINCT quizid', "userid {$insql}", $params);
        if ($quizids) {
            [$qsql, $qparams] = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'pq');
            $DB->delete_records_select(
                self::PREFIX . 'examrev_commentary',
                "scope = :scope AND quizid {$qsql}",
                ['scope' => 'admin_aberrant'] + $qparams
            );
        }
        // A student whose attempt was purged after the commentary was written
        // is no longer found through the attempt rows, but the commentary
        // still records which code in its text stands for them.
        foreach (self::outlier_commentary_students() as $rowid => $students) {
            if (array_intersect($students, array_map('intval', $userids))) {
                $DB->delete_records(self::PREFIX . 'examrev_commentary', ['id' => $rowid]);
            }
        }
        $DB->delete_records_select(
            self::PREFIX . 'examrev_commentary',
            "scope = :scope AND scopeid {$insql}",
            ['scope' => 'student'] + $params
        );

        foreach (self::TABLES as $short => $spec) {
            if ($spec['user'] !== null) {
                $DB->delete_records_select(self::PREFIX . $short, "{$spec['user']} {$insql}", $params);
            }
        }
        foreach (self::TABLES as $short => $spec) {
            foreach ($spec['staff'] as $column => $blank) {
                $DB->set_field_select(self::PREFIX . $short, $column, $blank, "{$column} {$insql}", $params);
            }
        }

        // The issue record keeps its verification code and loses the people.
        $DB->execute("UPDATE {local_meetinghouse_transcript_issues}
                         SET userid = NULL, studentid = 0, docname = NULL
                       WHERE userid {$insql}", $params);
        $DB->set_field_select(self::PREFIX . 'issues', 'generatedby', 0, "generatedby {$insql}", $params);
    }

    /**
     * Export a person's English exam results, their history and score
     * reports, the legacy IELTS rows, and what they did to others' rows.
     *
     * @param int $userid
     */
    private static function export_extexams(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        $base = [get_string('pluginname', 'local_meetinghouse_transcript'),
            get_string('privacy:metadata:local_meetinghouse_transcript_extexam', 'local_meetinghouse_transcript')];
        $rows = $DB->get_records('local_meetinghouse_transcript_extexam', ['userid' => $userid], 'id');
        $log = $DB->get_records('local_meetinghouse_transcript_extexam_log', ['userid' => $userid], 'id');
        $legacy = $DB->get_records('local_meetinghouse_transcript_ielts_results', ['userid' => $userid], 'id');
        $actions = $DB->get_records_select(
            'local_meetinghouse_transcript_extexam_log',
            'actorid = :uid AND userid <> :uid2',
            ['uid' => $userid, 'uid2' => $userid],
            'id',
            'id, examid, action, timecreated'
        );
        if (!$rows && !$log && !$legacy && !$actions) {
            return;
        }
        writer::with_context($context)->export_data($base, (object)[
            'results' => array_values($rows),
            'history' => array_values($log),
            'legacyielts' => array_values($legacy),
            'actionsonothers' => array_values($actions),
        ]);
        foreach ($rows as $row) {
            writer::with_context($context)->export_area_files(
                array_merge($base, [(string)$row->id]),
                'local_meetinghouse_transcript',
                'extexam_report',
                (int)$row->id
            );
        }
    }

    /**
     * Delete students' English exam data, files included, and blank
     * staff ids so a student's record keeps its history and its marks.
     *
     * @param int[] $userids
     */
    private static function delete_extexams(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        $fs = get_file_storage();
        $context = \context_system::instance();
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'xu');
        $ids = $DB->get_fieldset_select('local_meetinghouse_transcript_extexam', 'id', "userid {$insql}", $params);
        foreach ($ids as $id) {
            $fs->delete_area_files($context->id, 'local_meetinghouse_transcript', 'extexam_report', (int)$id);
        }
        $DB->delete_records_select('local_meetinghouse_transcript_extexam', "userid {$insql}", $params);
        $DB->delete_records_select('local_meetinghouse_transcript_extexam_log', "userid {$insql}", $params);
        $DB->delete_records_select('local_meetinghouse_transcript_ielts_results', "userid {$insql}", $params);
        foreach (['enteredby', 'modifiedby', 'centerverifiedby', 'netverifiedby'] as $field) {
            $DB->execute("UPDATE {local_meetinghouse_transcript_extexam} SET {$field} = 0 WHERE {$field} {$insql}", $params);
        }
        $DB->execute("UPDATE {local_meetinghouse_transcript_extexam_log} SET actorid = 0 WHERE actorid {$insql}", $params);
        $DB->execute("UPDATE {local_meetinghouse_transcript_ielts_results} SET recordedby = 0 WHERE recordedby {$insql}", $params);
    }

    /**
     * Take a set of users off the exam schedule. Sittings stay, because
     * they belong to the class, not to the staff member.
     *
     * @param int[] $userids
     */
    private static function delete_exam_schedule_staff(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $DB->delete_records_select('local_meetinghouse_transcript_exam_invigilators', "userid {$insql}", $params);
        $DB->execute(
            "UPDATE {local_meetinghouse_transcript_exam_sittings} SET gradeentryid = NULL WHERE gradeentryid {$insql}",
            $params
        );
        $DB->execute(
            "UPDATE {local_meetinghouse_transcript_exam_sittings} SET gradecheckid = NULL WHERE gradecheckid {$insql}",
            $params
        );
        // The audit rows and bindings stay, because they record what was
        // done to a quiz; only who did it is removed.
        $DB->execute("UPDATE {local_meetinghouse_transcript_exam_applylog} SET userid = 0 WHERE userid {$insql}", $params);
        $DB->execute(
            "UPDATE {local_meetinghouse_transcript_exam_quizmap} SET usermodified = 0 WHERE usermodified {$insql}",
            $params
        );
        // The student's own carry rows go; rows they made for others only
        // lose the actor.
        $DB->delete_records_select('local_meetinghouse_transcript_grade_carry', "userid {$insql}", $params);
        $DB->execute("UPDATE {local_meetinghouse_transcript_grade_carry} SET carriedby = 0 WHERE carriedby {$insql}", $params);
    }

    /**
     * Delete everyone's data in the system context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        // Anonymize rather than delete to preserve verification records.
        $DB->execute("UPDATE {local_meetinghouse_transcript_issues}
                         SET userid = NULL, studentid = 0, generatedby = 0, docname = NULL");

        $fs = get_file_storage();
        foreach (array_merge(self::USER_FILEAREAS, ['absence_documentation', exam_integrity::FILEAREA]) as $area) {
            $fs->delete_area_files($context->id, 'local_meetinghouse_transcript', $area);
        }
        foreach (self::TABLES as $short => $spec) {
            if ($spec['user'] !== null) {
                $DB->delete_records(self::PREFIX . $short);
                continue;
            }
            foreach ($spec['staff'] as $column => $blank) {
                $DB->set_field(self::PREFIX . $short, $column, $blank);
            }
        }
        // Commentary about one student, and the outliers commentary that can describe one.
        $DB->delete_records(self::PREFIX . 'examrev_commentary', ['scope' => 'student']);
        $DB->delete_records(self::PREFIX . 'examrev_commentary', ['scope' => 'admin_aberrant']);
        $DB->execute("UPDATE {local_meetinghouse_transcript_tenants} SET contactname = NULL, contactemail = NULL");
        $DB->delete_records('local_meetinghouse_transcript_exam_invigilators');
        $DB->execute("UPDATE {local_meetinghouse_transcript_exam_sittings} SET gradeentryid = NULL, gradecheckid = NULL");
        $DB->execute("UPDATE {local_meetinghouse_transcript_exam_applylog} SET userid = 0");
        $DB->execute("UPDATE {local_meetinghouse_transcript_exam_quizmap} SET usermodified = 0");
        $DB->delete_records('local_meetinghouse_transcript_grade_carry');
        get_file_storage()->delete_area_files($context->id, 'local_meetinghouse_transcript', 'extexam_report');
        $DB->delete_records('local_meetinghouse_transcript_extexam');
        $DB->delete_records('local_meetinghouse_transcript_extexam_log');
        $DB->delete_records('local_meetinghouse_transcript_ielts_results');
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
                return;
            }
        }
    }

    /**
     * Delete the data of several users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        if ($userlist->get_context()->contextlevel != CONTEXT_SYSTEM) {
            return;
        }
        self::delete_users(array_map('intval', $userlist->get_userids()));
    }

    /**
     * The one deletion path both single and multiple user requests take.
     *
     * @param int[] $userids
     */
    private static function delete_users(array $userids): void {
        if (!$userids) {
            return;
        }
        self::delete_shared_rule_data($userids);
        self::delete_exam_schedule_staff($userids);
        self::delete_extexams($userids);
    }
}
