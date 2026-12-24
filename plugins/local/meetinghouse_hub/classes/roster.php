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
 * Canonical answer to what a teacher currently teaches.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Canonical answer to "what does this teacher currently teach?".
 *
 * The teacher-to-class assignment in local_meetinghouse_hub_schedule is the anchor. Course
 * enrolment, role assignment and group membership are all downstream of it
 * and all outlive it: a teacher stays enrolled in a level shell and stays
 * in finished cohorts' groups long after they stop teaching them. Anything
 * scoping a view to a teacher's current work resolves it here so the answer
 * cannot diverge between callers.
 */
class roster {
    /** @var array Per-request cache, keyed "userid:activeonly". */
    private static $cache = [];

    /**
     * Classes this teacher is assigned to, keyed by class id.
     *
     * Each row carries courseid, groupid, attendanceid, attendancecmid,
     * shiftid, shiftname, courseshortname, groupname, cohortid, cohortname,
     * startdate, enddate and ismock.
     *
     * @param int  $userid
     * @param bool $activeonly Limit to assignments in force today.
     */
    public static function get_classes(int $userid, bool $activeonly = true): array {
        global $DB;

        $key = $userid . ':' . (int) $activeonly;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        if (
            !$DB->get_manager()->table_exists('local_meetinghouse_hub_schedule')
                || !$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')
        ) {
            self::$cache[$key] = [];
            return [];
        }

        $now = time();
        $params = ['uid' => $userid];
        $where = '';
        if ($activeonly) {
            $where = "AND sc.effectivefrom <= :n1
                      AND (sc.effectiveto IS NULL OR sc.effectiveto = 0
                           OR sc.effectiveto >= :n2)
                      AND cl.status = 'active'";
            $params['n1'] = $now;
            $params['n2'] = \local_meetinghouse_core\schedule_day::today();
        }

        $rows = $DB->get_records_sql(
            "SELECT DISTINCT cl.id, cl.courseid, cl.groupid, cl.attendanceid,
                    cl.shiftid, cl.startdate, cl.enddate, cl.ismock,
                    c.shortname AS courseshortname, c.fullname AS coursefullname,
                    g.name AS groupname,
                    sh.name AS shiftname, sh.shortname AS shiftshortname
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid
          LEFT JOIN {course} c ON c.id = cl.courseid
          LEFT JOIN {groups} g ON g.id = cl.groupid
          LEFT JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
              WHERE sc.userid = :uid
                $where
           ORDER BY g.name ASC, c.shortname ASC",
            $params
        );

        self::hydrate_cohorts($rows);
        self::hydrate_attendance_cmids($rows);

        self::$cache[$key] = $rows;
        return $rows;
    }

    /**
     * Attach cohortid and cohortname to each class row from the cohort its
     * group members sit in. A group whose members span cohorts, or whose
     * members have been removed, gets nulls rather than a guess.
     *
     * @param \stdClass[] $rows Class rows, changed in place
     * @return void
     */
    private static function hydrate_cohorts(array &$rows): void {
        global $DB;

        foreach ($rows as $r) {
            $r->cohortid = null;
            $r->cohortname = null;
        }

        $groupids = [];
        foreach ($rows as $r) {
            if (!empty($r->groupid)) {
                $groupids[(int) $r->groupid] = true;
            }
        }
        if (empty($groupids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal(
            array_keys($groupids),
            SQL_PARAMS_NAMED,
            'g'
        );

        // One aggregate for every group rather than a query per class. A
        // recordset rather than get_records_sql because that keys on the
        // first column and would collapse a group spanning two cohorts to
        // one arbitrary row; ordering by size lets the largest win.
        $best = [];
        $recs = $DB->get_recordset_sql(
            "SELECT gm.groupid, co.id AS cohortid, co.name AS cohortname,
                    COUNT(DISTINCT gm.userid) AS members
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {cohort} co ON co.id = cm.cohortid
              WHERE gm.groupid $insql
                AND co.name <> :staffcohort
           GROUP BY gm.groupid, co.id, co.name
           ORDER BY gm.groupid ASC, members DESC, co.name ASC",
            $params + ['staffcohort' => \local_meetinghouse_core\staff_cohort::name()]
        );
        foreach ($recs as $rec) {
            $gid = (int) $rec->groupid;
            if (!isset($best[$gid])) {
                $best[$gid] = $rec;
            }
        }
        $recs->close();

        foreach ($rows as $r) {
            $gid = (int) ($r->groupid ?? 0);
            if ($gid && isset($best[$gid])) {
                $r->cohortid = (int) $best[$gid]->cohortid;
                $r->cohortname = $best[$gid]->cohortname;
            }
        }
    }

    /**
     * Attach the course-module id of each class's attendance activity.
     * Classes created before mod_mhattendance existed, or whose creation hit
     * the activity-creation failure path, carry a null attendanceid and get
     * a null cmid rather than being dropped.
     *
     * @param \stdClass[] $rows Class rows, changed in place
     * @return void
     */
    private static function hydrate_attendance_cmids(array &$rows): void {
        global $DB;

        foreach ($rows as $r) {
            $r->attendancecmid = null;
        }

        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return;
        }

        $attids = [];
        foreach ($rows as $r) {
            if (!empty($r->attendanceid)) {
                $attids[(int) $r->attendanceid] = true;
            }
        }
        if (empty($attids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal(
            array_keys($attids),
            SQL_PARAMS_NAMED,
            'a'
        );
        $cms = $DB->get_records_sql(
            "SELECT ca.id, cm.id AS cmid
               FROM {mhattendance} ca
               JOIN {course_modules} cm ON cm.instance = ca.id
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
              WHERE ca.id $insql",
            $params
        );

        foreach ($rows as $r) {
            $aid = (int) ($r->attendanceid ?? 0);
            if ($aid && isset($cms[$aid])) {
                $r->attendancecmid = (int) $cms[$aid]->cmid;
            }
        }
    }

    /**
     * Course ids this teacher is assigned to teach in.
     *
     * @param int $userid
     * @param bool $activeonly Active classes only
     * @return int[]
     */
    public static function get_course_ids(int $userid, bool $activeonly = true): array {
        $ids = [];
        foreach (self::get_classes($userid, $activeonly) as $c) {
            if (!empty($c->courseid)) {
                $ids[(int) $c->courseid] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Group ids this teacher is assigned to teach.
     *
     * @param int $userid
     * @param bool $activeonly Active classes only
     * @return int[]
     */
    public static function get_group_ids(int $userid, bool $activeonly = true): array {
        $ids = [];
        foreach (self::get_classes($userid, $activeonly) as $c) {
            if (!empty($c->groupid)) {
                $ids[(int) $c->groupid] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Cohort ids this teacher currently has classes in.
     *
     * @param int $userid
     * @param bool $activeonly Active classes only
     * @return int[]
     */
    public static function get_cohort_ids(int $userid, bool $activeonly = true): array {
        $ids = [];
        foreach (self::get_classes($userid, $activeonly) as $c) {
            if (!empty($c->cohortid)) {
                $ids[(int) $c->cohortid] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Whether the hub holds any assignment at all for this user.
     *
     * Callers use this to decide whether the roster is authoritative for
     * them. A teacher with no assignment is not "teaching nothing", more
     * often they predate the rostering system or were enrolled by hand, so
     * callers fall back to role assignment rather than showing an empty
     * dashboard.
     *
     * @param int $userid
     * @return bool
     */
    public static function has_roster(int $userid): bool {
        return !empty(self::get_classes($userid, true));
    }

    /**
     * Drop the per-request cache. Test and cron use.
     *
     * @return void
     */
    public static function reset_cache(): void {
        self::$cache = [];
    }
}
