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
 * Class coverage helpers: grant and revoke a covering teacher's temporary access.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Helpers for class coverage: grant temporary teaching access on the
 * coverage day, revoke it after the day passes, and enumerate the groups a
 * user can access via coverage on a given date.
 */
class coverage {
    /** Component tag used on role_assignments and groups_members rows so we can revoke them later. */
    const COMPONENT = 'local_meetinghouse_hub';

    /**
     * Grant the covering teacher the 'teacher' (non-editing teacher
     * archetype) role at the course context, and a place in the class
     * group, for every class the requester is scheduled to teach on the
     * coverage date. Both are tagged with component='local_meetinghouse_hub'
     * and itemid=coverage.id so the scheduled task can revoke the exact set
     * when the coverage date passes.
     *
     * Nothing opens before the day: a coverage dated tomorrow or later
     * returns 0 and waits for the daily task, which calls this again on the
     * morning of the date. Approval on the day itself opens access at once.
     *
     * Course-context (not module-context) because the covering teacher
     * is actually teaching the class, not just taking attendance: they
     * need the roster, materials, gradebook view, and forum access for
     * the day. Course-context roles inherit down to every module, so
     * attendance-take still works without an extra module-level grant.
     * The group membership is what puts the class's students in front of
     * them on a course run in separate groups; a role alone shows an
     * empty roster there.
     *
     * Safe to call more than once for the same coverage row: the role
     * tuple and the group membership are each checked before writing.
     *
     * @param int $coverageid Row id in local_meetinghouse_hub_coverage.
     * @return int Number of course contexts newly granted.
     */
    public static function grant(int $coverageid): int {
        global $DB, $CFG;
        require_once($CFG->libdir . '/accesslib.php');
        require_once($CFG->dirroot . '/group/lib.php');

        $cov = $DB->get_record('local_meetinghouse_hub_coverage', ['id' => $coverageid]);
        if (!$cov) {
            return 0;
        }
        // Tomorrow or later waits for the task on the morning of the day.
        if ((int) $cov->coveragedate >= usergetmidnight(time()) + DAYSECS) {
            return 0;
        }

        // Role to assign: the non-editing 'teacher' archetype has the
        // standard sub-teacher surface (view course, view grades,
        // takeattendance, view participants) without editing rights.
        $role = $DB->get_record('role', ['shortname' => 'teacher'], 'id', IGNORE_MISSING);
        if (!$role) {
            debugging('local_meetinghouse_hub coverage: teacher role missing', DEBUG_DEVELOPER);
            return 0;
        }

        // Distinct courses and class groups the requester is scheduled to
        // teach on the coverage date. local_meetinghouse_hub_schedule is the canonical
        // source of who teaches what when (the same data the Manage
        // Schedule UI and the teacher panel "Sessions to cover today"
        // section read).
        //
        // Narrowing to the coverage date's dayofweek keeps the grant
        // scoped to the classes the covering teacher actually needs that
        // day rather than every class the covered teacher teaches across
        // the week.
        $covdow = (int) date('w', (int) $cov->coveragedate);
        // A recordset, not records keyed by course: two class groups of one
        // course on the same day are two memberships, not one.
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT sc.courseid, sc.groupid
               FROM {local_meetinghouse_hub_schedule} sc
              WHERE sc.userid = :reqid
                AND sc.dayofweek = :dow
                AND sc.effectivefrom <= :covdate
                AND (sc.effectiveto IS NULL OR sc.effectiveto = 0
                     OR sc.effectiveto >= :covdate2)
                AND sc.courseid IS NOT NULL AND sc.courseid > 0",
            [
                'reqid'    => $cov->requesterid,
                'dow'      => $covdow,
                'covdate'  => (int) $cov->coveragedate,
                'covdate2' => (int) $cov->coveragedate,
            ]
        );
        $courseids = [];
        $groupids = [];
        foreach ($rs as $row) {
            $courseids[(int) $row->courseid] = true;
            if (!empty($row->groupid)) {
                $groupids[(int) $row->groupid] = (int) $row->courseid;
            }
        }
        $rs->close();

        $count = 0;
        $coveredby = (int) $cov->coveredby;
        foreach (array_keys($courseids) as $courseid) {
            // Course must still exist: schedules can outlive courses
            // briefly during cleanup.
            if (!$DB->record_exists('course', ['id' => $courseid])) {
                unset($courseids[$courseid]);
                continue;
            }
            $ctx = \context_course::instance((int) $courseid);
            // A group membership needs an enrolment, and a teacher covering
            // a course they never taught has none. The enrolment carries no
            // role of its own and stays behind, as closeout leaves it.
            if (!is_enrolled($ctx, $coveredby)) {
                self::enrol((int) $courseid, $coveredby);
            }
            // The role_assign call is idempotent-ish: repeated calls produce dup
            // rows only if the contextid/roleid/userid/component/itemid
            // tuple differs, so we self-check first.
            $exists = $DB->record_exists('role_assignments', [
                'contextid' => $ctx->id,
                'roleid' => $role->id,
                'userid' => $coveredby,
                'component' => self::COMPONENT,
                'itemid' => $cov->id,
            ]);
            if ($exists) {
                continue;
            }
            role_assign(
                $role->id,
                $coveredby,
                $ctx->id,
                self::COMPONENT,
                $cov->id
            );
            $count++;
        }
        foreach ($groupids as $groupid => $courseid) {
            // A teacher already in the group (the other shift of the same
            // class) keeps their own membership; only ours is tagged.
            if (
                !isset($courseids[$courseid]) || groups_is_member($groupid, $coveredby)
                    || !$DB->record_exists('groups', ['id' => $groupid])
            ) {
                continue;
            }
            groups_add_member($groupid, $coveredby, self::COMPONENT, (int) $cov->id);
        }
        return $count;
    }

    /**
     * Revoke the role assignments and group memberships tagged to this
     * coverage row. Used by the cleanup scheduled task and by the
     * request-cancellation path.
     *
     * A membership the covering teacher has since come to need for a class
     * of their own (a schedule row on a class of that group still in force)
     * is theirs for good: it loses the coverage tag and stays. Only a
     * membership that exists for the coverage alone goes.
     *
     * @param int $coverageid
     * @return int Number of role_assignments rows removed.
     */
    public static function revoke(int $coverageid): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');

        foreach ($DB->get_records('groups_members', ['component' => self::COMPONENT, 'itemid' => $coverageid]) as $gm) {
            $assigned = $DB->record_exists_sql(
                "SELECT 1
                   FROM {local_meetinghouse_hub_schedule} s
                   JOIN {local_meetinghouse_hub_classes} c ON c.id = s.classid
                  WHERE s.userid = :userid AND c.groupid = :groupid
                    AND (s.effectiveto IS NULL OR s.effectiveto = 0 OR s.effectiveto >= :now)",
                ['userid' => $gm->userid, 'groupid' => $gm->groupid, 'now' => time()]
            );
            if ($assigned) {
                $DB->update_record('groups_members', (object) ['id' => $gm->id, 'component' => '', 'itemid' => 0]);
                continue;
            }
            groups_remove_member((int) $gm->groupid, (int) $gm->userid);
        }

        $role = $DB->get_record('role', ['shortname' => 'teacher'], 'id', IGNORE_MISSING);
        if (!$role) {
            return 0;
        }

        $assignments = $DB->get_records('role_assignments', [
            'roleid' => $role->id,
            'component' => self::COMPONENT,
            'itemid' => $coverageid,
        ]);
        foreach ($assignments as $a) {
            role_unassign(
                $a->roleid,
                $a->userid,
                $a->contextid,
                self::COMPONENT,
                $a->itemid
            );
        }
        return count($assignments);
    }

    /**
     * Enrol a covering teacher through the course's enabled manual method,
     * with no role. Nothing happens when the course has none enabled.
     *
     * @param int $courseid
     * @param int $userid
     */
    private static function enrol(int $courseid, int $userid): void {
        global $DB;
        $plugin = enrol_get_plugin('manual');
        $instance = $DB->get_record(
            'enrol',
            ['courseid' => $courseid, 'enrol' => 'manual', 'status' => ENROL_INSTANCE_ENABLED],
            '*',
            IGNORE_MULTIPLE
        );
        if ($plugin && $instance) {
            $plugin->enrol_user($instance, $userid);
        }
    }

    /**
     * Groups that the given user can access via coverage on a given date.
     * Used by the teacher panel to show coverage-accessible classes
     * alongside their own assignments.
     *
     * @param int $userid
     * @param int $date Midnight timestamp.
     * @return int[] groupids
     */
    public static function get_groups_covered_by(int $userid, int $date): array {
        global $DB;
        return $DB->get_fieldset_sql(
            "SELECT DISTINCT gm.groupid
               FROM {local_meetinghouse_hub_coverage} c
               JOIN {groups_members} gm ON gm.userid = c.requesterid
              WHERE c.coveredby = :uid AND c.coveragedate = :day",
            ['uid' => $userid, 'day' => $date]
        );
    }
}
