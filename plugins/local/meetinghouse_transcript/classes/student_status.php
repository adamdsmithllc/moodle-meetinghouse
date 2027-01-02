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
 * The one reading of whether a student is still in a class.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * The one reading of whether a student is still in a class.
 *
 * Group membership cannot answer it: a student who leaves keeps their group,
 * enrolment and grades, because that is what keeps the finished level on the
 * transcript. Leaving is recorded in three other places, and every roster
 * reads them here so that a register, a class list and a grade sheet agree:
 *
 *  - Former: every enrolment in the course set to Former Student on Manage
 *    Enrollments, or the former-student role from a promotion.
 *  - Dismissed: an open row on the Dismissals page.
 *  - Suspended: the account itself, from Suspend cohort.
 *
 * Nothing here changes any of them; a reinstated student reads as active again.
 */
class student_status {
    /**
     * Students dismissed from the given cohort, or from any cohort they belong to.
     *
     * Asked about any cohort, a dismissal no longer speaks for a student who was
     * brought back into another program after it: they would be missing from the
     * register of the class they sit in now.
     *
     * @param int[] $userids
     * @param int $cohortid 0 for any of their cohorts
     * @return array<int,bool> userid => true
     */
    public static function dismissed(array $userids, int $cohortid = 0): array {
        global $DB;
        if (!$userids) {
            return [];
        }
        [$uin, $params] = $DB->get_in_or_equal(array_values($userids), SQL_PARAMS_NAMED, 'dsu');
        $sql = "SELECT DISTINCT d.userid
                  FROM {local_meetinghouse_transcript_dismissals} d
                  JOIN {cohort_members} cm ON cm.cohortid = d.cohortid AND cm.userid = d.userid
                 WHERE d.userid $uin AND d.timeundismissed IS NULL";
        if ($cohortid) {
            $sql .= " AND d.cohortid = :dscohort";
            $params['dscohort'] = $cohortid;
        } else {
            $sql .= " AND NOT EXISTS (SELECT 1
                                        FROM {" . return_engine::TABLE . "} r
                                       WHERE r.userid = d.userid AND r.tocohortid <> d.cohortid
                                         AND r.timeplaced >= d.timedismissed)";
        }
        return array_fill_keys(array_map('intval', $DB->get_fieldset_sql($sql, $params)), true);
    }

    /**
     * Students who have left this course as a Former Student or by the former-student role.
     *
     * A second, live enrolment in the course still counts as being there.
     *
     * @param int $courseid
     * @param int[] $userids
     * @return array<int,bool> userid => true
     */
    public static function former_in_course(int $courseid, array $userids): array {
        global $DB;
        if (!$userids) {
            return [];
        }
        [$uin, $params] = $DB->get_in_or_equal(array_values($userids), SQL_PARAMS_NAMED, 'fsu');
        $params['fscourse'] = $courseid;
        $byenrol = $DB->get_fieldset_sql(
            "SELECT ue.userid
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :fscourse AND ue.userid $uin
           GROUP BY ue.userid
             HAVING MIN(ue.status) = " . ENROL_USER_SUSPENDED,
            $params
        );

        // The role each promotion used counts as well as today's setting, so
        // changing the setting never puts earlier leavers back on a roster.
        $params['fsctx'] = CONTEXT_COURSE;
        $params['fsrole'] = promotion_engine::get_completed_roleid();
        $byrole = $DB->get_fieldset_sql(
            "SELECT DISTINCT ra.userid
               FROM {role_assignments} ra
               JOIN {context} ctx ON ctx.id = ra.contextid
                                 AND ctx.contextlevel = :fsctx
                                 AND ctx.instanceid = :fscourse
              WHERE ra.userid $uin
                AND (ra.roleid = :fsrole
                     OR EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_promotions} p
                                 WHERE p.userid = ra.userid
                                   AND p.sourcecourseid = ctx.instanceid
                                   AND p.completedroleid = ra.roleid))",
            $params
        );

        return array_fill_keys(array_map('intval', array_merge($byenrol, $byrole)), true);
    }

    /**
     * Students no roster of this course should list: Former, dismissed or suspended.
     *
     * @param int $courseid
     * @param int[] $userids
     * @param int $cohortid Limits the dismissal test to one cohort; 0 for any of theirs
     * @return array<int,bool> userid => true
     */
    public static function inactive_in_course(int $courseid, array $userids, int $cohortid = 0): array {
        return self::former_in_course($courseid, $userids) + self::dismissed($userids, $cohortid)
            + self::suspended($userids);
    }

    /**
     * Active enrolments only, for averages. Documents read data_collector::get_enrolled_course_ids(), which
     * keeps a course the student was set to Former in.
     *
     * @param int $userid
     * @return int[]
     */
    public static function current_course_ids(int $userid): array {
        return array_keys(enrol_get_users_courses($userid, true, 'id'));
    }

    /**
     * Members a cohort's figures should count: not dismissed from it, not suspended, and not set to Former
     * Student in every class course they joined: one with a register, or with a class whose marks go to the
     * program's. The completed role does not count as leaving here, or a cohort
     * that finished its last level would empty out of the dashboard and outcomes at closeout. The cohort-synced
     * Transcript course and the placement course are not class courses: nobody can leave the first as Former,
     * and the second has no register.
     *
     * @param int $cohortid
     * @return int[]
     */
    public static function active_cohort_members(int $cohortid): array {
        global $DB;

        $members = array_map('intval', $DB->get_fieldset_select(
            'cohort_members',
            'userid',
            'cohortid = ?',
            [$cohortid]
        ));
        if (!$members) {
            return [];
        }
        $gone = self::dismissed($members, $cohortid) + self::suspended($members);
        $rest = array_values(array_diff($members, array_keys($gone)));
        if ($rest) {
            [$uin, $params] = $DB->get_in_or_equal($rest, SQL_PARAMS_NAMED, 'acm');
            $former = $DB->get_fieldset_sql(
                "SELECT ue.userid
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE ue.userid $uin
                    AND e.enrol <> 'cohort'
                    AND (EXISTS (SELECT 1 FROM {mhattendance} a WHERE a.course = e.courseid)
                         OR EXISTS (SELECT 1
                                      FROM {local_meetinghouse_transcript_course_classes} l
                                      JOIN {groups} g ON g.id = l.classgroupid
                                     WHERE g.courseid = e.courseid))
               GROUP BY ue.userid
                 HAVING MIN(ue.status) = " . ENROL_USER_SUSPENDED,
                $params
            );
            $gone += array_fill_keys(array_map('intval', $former), true);
        }
        return array_values(array_diff($members, array_keys($gone)));
    }

    /**
     * Students whose account is suspended.
     *
     * @param int[] $userids
     * @return array<int,bool> userid => true
     */
    public static function suspended(array $userids): array {
        global $DB;
        if (!$userids) {
            return [];
        }
        [$uin, $params] = $DB->get_in_or_equal(array_values($userids), SQL_PARAMS_NAMED, 'ssu');
        $ids = $DB->get_fieldset_select('user', 'id', "suspended = 1 AND id $uin", $params);
        return array_fill_keys(array_map('intval', $ids), true);
    }
}
