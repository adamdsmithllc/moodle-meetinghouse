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

namespace block_meetinghouse_admin\local;

use local_meetinghouse_transcript\school_scope;

/**
 * The school checks the delegated feature pages share.
 *
 * A person is in the viewer's school when they are a student of one of the
 * viewer's cohorts or listed as staff of one of the viewer's active schools,
 * the same rule the Activity and Reports page applies to log rows. A site
 * admin sees everyone. Anything a scoped viewer may not see is answered
 * exactly as if it did not exist.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class school {
    /**
     * Whether the viewer is held to a school; only a site admin is not.
     *
     * @return bool
     */
    public static function is_scoped(): bool {
        return school_scope::is_scoped();
    }

    /**
     * Prints the no-school notice and ends the page when a scoped viewer has
     * no cohort to work on. The page's context and URL must already be set.
     */
    public static function stop_if_empty(): void {
        if (school_scope::is_empty()) {
            self::stop();
        }
    }

    /**
     * Same as stop_if_empty() for a page that can start a school's first
     * cohort, so membership of an active school is enough.
     */
    public static function stop_if_no_school(): void {
        if (self::is_scoped() && !school_scope::context()->get_tenant_ids()) {
            self::stop();
        }
    }

    /**
     * Ids of the active schools the viewer belongs to. Empty for a site admin,
     * who is not held to any.
     *
     * @return int[]
     */
    public static function tenant_ids(): array {
        if (!self::is_scoped()) {
            return [];
        }
        return array_map('intval', school_scope::context()->get_tenant_ids());
    }

    /**
     * Is this person listed as staff of one of the viewer's schools?
     *
     * @param int $userid User id
     * @return bool
     */
    public static function can_see_staff(int $userid): bool {
        global $DB;
        if (!self::is_scoped()) {
            return true;
        }
        $tenantids = self::tenant_ids();
        if ($userid <= 0 || !$tenantids) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($tenantids, SQL_PARAMS_NAMED, 'cst');
        $params['cstuserid'] = $userid;
        return $DB->record_exists_select(
            'local_meetinghouse_transcript_tenant_users',
            "userid = :cstuserid AND tenantid $insql",
            $params
        );
    }

    /**
     * Is this person a student or a staff member of the viewer's school?
     *
     * @param int $userid User id
     * @return bool
     */
    public static function can_see_person(int $userid): bool {
        global $DB;
        if (!self::is_scoped()) {
            return true;
        }
        if ($userid <= 0) {
            return false;
        }
        [$sql, $params] = self::person_in_sql('u.id', 'csp');
        $params['cspuserid'] = $userid;
        return $DB->record_exists_sql("SELECT 1 FROM {user} u WHERE u.id = :cspuserid AND $sql", $params);
    }

    /**
     * SQL holding a user id column to the viewer's students and staff.
     *
     * @param string $usercolumn Column holding the user id, e.g. "u.id"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params], $sql '' for a site admin
     */
    public static function person_in_sql(string $usercolumn, string $prefix): array {
        if (!self::is_scoped()) {
            return ['', []];
        }
        [$studentsql, $params] = school_scope::user_in_sql($usercolumn, $prefix . 'u');
        [$staffsql, $staffparams] = school_scope::staff_in_sql($usercolumn, $prefix . 's');
        return ["($studentsql OR $staffsql)", $params + $staffparams];
    }

    /**
     * Same as person_in_sql() but ready to append to a WHERE clause.
     *
     * @param string $usercolumn Column holding the user id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params], $sql '' or starting with " AND "
     */
    public static function and_person(string $usercolumn, string $prefix): array {
        [$sql, $params] = self::person_in_sql($usercolumn, $prefix);
        return [$sql === '' ? '' : " AND $sql", $params];
    }

    /**
     * The ids from the list that are people of the viewer's school, in the
     * order given. Every id for a site admin.
     *
     * @param int[] $userids
     * @return int[]
     */
    public static function filter_people(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (!self::is_scoped() || !$userids) {
            return $userids;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'fpu');
        [$sql, $scopeparams] = self::person_in_sql('u.id', 'fpp');
        $seen = array_flip(array_map('intval', $DB->get_fieldset_sql(
            "SELECT u.id FROM {user} u WHERE u.id $insql AND $sql",
            $params + $scopeparams
        )));
        return array_values(array_filter($userids, fn($id) => isset($seen[$id])));
    }

    /**
     * May the viewer read this appraisal period? A period tied to a cohort
     * belongs to that cohort's school; one tied to none is site-wide and
     * readable by any school member.
     *
     * @param \stdClass|false|null $period block_meetinghouse_admin_appraisal_periods row
     */
    public static function can_read_period($period): bool {
        if (!$period) {
            return false;
        }
        if (!self::is_scoped()) {
            return true;
        }
        $cohortid = (int) ($period->cohortid ?? 0);
        return $cohortid === 0 ? (bool) self::tenant_ids() : school_scope::can_see_cohort($cohortid);
    }

    /**
     * May the viewer create, edit or delete this period? A site-wide period
     * stays with site admins.
     *
     * @param \stdClass|false|null $period block_meetinghouse_admin_appraisal_periods row
     */
    public static function can_write_period($period): bool {
        if (!$period) {
            return false;
        }
        if (!self::is_scoped()) {
            return true;
        }
        $cohortid = (int) ($period->cohortid ?? 0);
        return $cohortid > 0 && school_scope::can_see_cohort($cohortid);
    }

    /**
     * SQL holding a period's cohort column to the periods the viewer may read.
     *
     * @param string $cohortcolumn Column holding the period's cohort id, e.g. "cohortid"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params], $sql '1=1' for a site admin
     */
    public static function period_sql(string $cohortcolumn, string $prefix = 'prd'): array {
        if (!self::is_scoped()) {
            return ['1=1', []];
        }
        if (!self::tenant_ids()) {
            return ['1=0', []];
        }
        [$sql, $params] = school_scope::cohort_in_sql($cohortcolumn, $prefix);
        if ($sql === '1=0') {
            return ["$cohortcolumn = 0", []];
        }
        return ["($cohortcolumn = 0 OR $sql)", $params];
    }

    /**
     * SQL holding a course id column to the courses the viewer may use. A
     * course carries no school of its own, so it is read from who is enrolled:
     * usable when one of the viewer's students is in it, or when no student of
     * another school is and its staff are the viewer's or nobody's. A shared
     * course and a new empty course pass; a course only another school's
     * students or teachers are in reads as if it did not exist, also when one
     * of its teachers is listed for the viewer's school as well. The placement
     * course named in the setup wizard is shared by design and always passes,
     * or a school's first intake could never reach it.
     *
     * @param string $coursecolumn Column holding the course id, e.g. "c.id"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params], $sql '' for a site admin
     */
    public static function course_usable_sql(string $coursecolumn, string $prefix = 'cu'): array {
        global $DB;
        if (!self::is_scoped()) {
            return ['', []];
        }
        $tenantids = self::tenant_ids();
        if (!$tenantids) {
            return ['1=0', []];
        }
        $enrolled = fn(string $a) => "FROM {enrol} {$prefix}{$a}e
                                      JOIN {user_enrolments} {$prefix}{$a}ue ON {$prefix}{$a}ue.enrolid = {$prefix}{$a}e.id";

        // Another school's students, and its listed staff.
        [$notminesql, $params] = $DB->get_in_or_equal($tenantids, SQL_PARAMS_NAMED, $prefix . 't', false);
        [$notminestaffsql, $staffparams] = $DB->get_in_or_equal($tenantids, SQL_PARAMS_NAMED, $prefix . 'u', false);
        $params += $staffparams;
        $foreignstudents = "EXISTS (SELECT 1 {$enrolled('f')}
                               JOIN {cohort_members} {$prefix}fcm ON {$prefix}fcm.userid = {$prefix}fue.userid
                               JOIN {local_meetinghouse_transcript_tenant_cohorts} {$prefix}ftc
                                    ON {$prefix}ftc.cohortid = {$prefix}fcm.cohortid
                              WHERE {$prefix}fe.courseid = {$coursecolumn} AND {$prefix}ftc.tenantid {$notminesql})";
        $foreignstaff = "EXISTS (SELECT 1 {$enrolled('g')}
                               JOIN {local_meetinghouse_transcript_tenant_users} {$prefix}gtu
                                    ON {$prefix}gtu.userid = {$prefix}gue.userid
                              WHERE {$prefix}ge.courseid = {$coursecolumn} AND {$prefix}gtu.tenantid {$notminestaffsql})";

        // The viewer's own listed staff, and their own students.
        [$minestaffsql, $staffparams] = $DB->get_in_or_equal($tenantids, SQL_PARAMS_NAMED, $prefix . 'v');
        $params += $staffparams;
        $ownstaff = "EXISTS (SELECT 1 {$enrolled('p')}
                          JOIN {local_meetinghouse_transcript_tenant_users} {$prefix}ptu
                               ON {$prefix}ptu.userid = {$prefix}pue.userid
                         WHERE {$prefix}pe.courseid = {$coursecolumn} AND {$prefix}ptu.tenantid {$minestaffsql})";
        $ownstudents = '';
        $mine = school_scope::cohort_ids();
        if ($mine) {
            [$minesql, $mineparams] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, $prefix . 'c');
            $params += $mineparams;
            $ownstudents = "EXISTS (SELECT 1 {$enrolled('o')}
                                   JOIN {cohort_members} {$prefix}ocm ON {$prefix}ocm.userid = {$prefix}oue.userid
                                  WHERE {$prefix}oe.courseid = {$coursecolumn} AND {$prefix}ocm.cohortid {$minesql}) OR ";
        }

        $placement = '';
        $placementid = \local_meetinghouse_core\institution::placement_course_id();
        if ($placementid > 0) {
            $placement = "{$coursecolumn} = :{$prefix}pl OR ";
            $params[$prefix . 'pl'] = $placementid;
        }
        return ["({$placement}{$ownstudents}(NOT {$foreignstudents} AND ({$ownstaff} OR NOT {$foreignstaff})))", $params];
    }

    /**
     * May the viewer read or change this observation? Its teacher must be one
     * of the school's people and its period one the school may read: a teacher
     * listed for two schools has sheets that belong to the other one.
     *
     * @param \stdClass|false|null $obs block_meetinghouse_admin_observations row
     */
    public static function can_see_observation($obs): bool {
        global $DB;
        if (!$obs) {
            return false;
        }
        if (!self::is_scoped()) {
            return true;
        }
        return self::can_see_person((int) $obs->teacherid) && self::can_read_period(
            $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => (int) $obs->periodid])
        );
    }

    /**
     * Does this group hold a person of a school the viewer is not in: a member
     * of that school's cohort, or someone listed as its staff and not as the
     * viewer's own? A class another school has set up may hold only its
     * teacher so far, so students alone are not enough to tell.
     *
     * @param int $groupid
     * @return bool False for a site admin, who is not held to a school.
     */
    public static function group_is_elsewhere(int $groupid): bool {
        global $DB;
        $mine = self::tenant_ids();
        if (!self::is_scoped() || !$mine) {
            return false;
        }
        [$notmine, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'gec', false);
        $params['gecgroup'] = $groupid;
        if (
            $DB->record_exists_sql(
                "SELECT 1
                   FROM {groups_members} gm
                   JOIN {cohort_members} cm ON cm.userid = gm.userid
                   JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
                  WHERE gm.groupid = :gecgroup AND tc.tenantid $notmine",
                $params
            )
        ) {
            return true;
        }
        [$notmine, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'ges', false);
        [$minesql, $mineparams] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'gem');
        $params['gesgroup'] = $groupid;
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {groups_members} gm
               JOIN {local_meetinghouse_transcript_tenant_users} tu ON tu.userid = gm.userid
              WHERE gm.groupid = :gesgroup AND tu.tenantid $notmine
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_tenant_users} own
                                 WHERE own.userid = gm.userid AND own.tenantid $minesql)",
            $params + $mineparams
        );
    }

    /**
     * May the viewer use this course? A course that does not exist may not be used.
     *
     * @param int $courseid Course id
     * @return bool
     */
    public static function can_use_course(int $courseid): bool {
        global $DB;
        if ($courseid <= 0) {
            return false;
        }
        [$sql, $params] = self::course_usable_sql('c.id', 'cuc');
        $params['cucid'] = $courseid;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {course} c WHERE c.id = :cucid" . ($sql === '' ? '' : " AND $sql"),
            $params
        );
    }

    /**
     * May the viewer read their own appraisal in this period? A site-wide
     * period, a period of a cohort they are in, or one holding a score or
     * feedback of theirs, as the My appraisal tab lists.
     *
     * @param \stdClass|false|null $period block_meetinghouse_admin_appraisal_periods row
     * @param int $userid The teacher reading their own sheet
     */
    public static function can_read_own_period($period, int $userid): bool {
        global $DB;
        if (!$period) {
            return false;
        }
        if (!self::is_scoped()) {
            return true;
        }
        // A draft period is not offered on the My appraisal tab, so its sheet
        // is not readable by its teacher yet either.
        if (!in_array((int) $period->status, [1, 2], true)) {
            return false;
        }
        if ((int) $period->cohortid === 0) {
            return true;
        }
        $params = ['pid' => $period->id, 'uid' => $userid];
        return $DB->record_exists('cohort_members', ['cohortid' => $period->cohortid, 'userid' => $userid])
            || $DB->record_exists_select(
                'block_meetinghouse_admin_appraisal_scores',
                'periodid = :pid AND teacherid = :uid',
                $params
            )
            || $DB->record_exists_select(
                'block_meetinghouse_admin_appraisal_feedback',
                'periodid = :pid AND teacherid = :uid',
                $params
            );
    }

    /**
     * The notice and the end of the page.
     */
    private static function stop(): void {
        global $OUTPUT;
        if (!$OUTPUT->has_started()) {
            echo $OUTPUT->header();
        }
        echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
        echo $OUTPUT->footer();
        exit;
    }
}
