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

namespace block_meetinghouse_admin\report;

/**
 * Queries behind the Activity and Reports page, read from the standard log.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class engine {
    /**
     * Log table the reports read.
     */
    const LOG = 'logstore_standard_log';

    /**
     * SQL holding a log row's user to the viewer's school: its students and
     * its staff. Schools live in local_meetinghouse_transcript; where its
     * school_scope class is missing the report stays site-wide, as it does
     * for a site admin. A scoped viewer in no school gets a never-true
     * fragment, so every figure reads zero.
     *
     * @param string $usercolumn Column holding the user id, e.g. "l.userid"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params] with $sql '' for site-wide
     */
    private static function school_sql(string $usercolumn, string $prefix): array {
        if (
            !class_exists('\\local_meetinghouse_transcript\\school_scope')
                || !\local_meetinghouse_transcript\school_scope::is_scoped()
        ) {
            return ['', []];
        }
        [$studentsql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql($usercolumn, $prefix . 'u');
        [$staffsql, $staffparams] = \local_meetinghouse_transcript\school_scope::staff_in_sql($usercolumn, $prefix . 's');
        return ["($studentsql OR $staffsql)", $params + $staffparams];
    }

    /**
     * Event totals, active users, top courses and events, and CRUD counts for a period.
     *
     * @param int $from Period start
     * @param int $to Period end
     * @return array
     */
    public static function overview(int $from, int $to): array {
        global $DB;

        $where = 'l.timecreated >= :from AND l.timecreated <= :to';
        $params = ['from' => $from, 'to' => $to];
        [$scopesql, $scopeparams] = self::school_sql('l.userid', 'ov');
        if ($scopesql !== '') {
            $where .= " AND $scopesql";
            $params += $scopeparams;
        }

        $totalevents = $DB->count_records_sql(
            "SELECT COUNT(*) FROM {" . self::LOG . "} l WHERE $where",
            $params
        );
        $activeusers = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT l.userid) FROM {" . self::LOG . "} l
              WHERE $where AND l.userid > 0",
            $params
        );

        $topcourses = $DB->get_records_sql(
            "SELECT l.courseid, COUNT(*) AS cnt
               FROM {" . self::LOG . "} l
              WHERE $where AND l.courseid > 1
           GROUP BY l.courseid
           ORDER BY cnt DESC",
            $params,
            0,
            10
        );

        $courseids = array_keys($topcourses);
        $coursenames = self::resolve_course_names($courseids);
        $topcourselist = [];
        foreach ($topcourses as $row) {
            $topcourselist[] = [
                'name' => $coursenames[$row->courseid] ?? ('#' . $row->courseid),
                'count' => (int) $row->cnt,
            ];
        }

        $topevents = $DB->get_records_sql(
            "SELECT l.eventname, COUNT(*) AS cnt
               FROM {" . self::LOG . "} l
              WHERE $where
           GROUP BY l.eventname
           ORDER BY cnt DESC",
            $params,
            0,
            15
        );
        $topeventlist = [];
        foreach ($topevents as $row) {
            $topeventlist[] = [
                'name' => self::friendly_event($row->eventname),
                'raw' => $row->eventname,
                'count' => (int) $row->cnt,
            ];
        }

        $crud = $DB->get_records_sql(
            "SELECT l.crud, COUNT(*) AS cnt
               FROM {" . self::LOG . "} l
              WHERE $where
           GROUP BY l.crud",
            $params
        );
        $crudmap = ['c' => 0, 'r' => 0, 'u' => 0, 'd' => 0];
        foreach ($crud as $row) {
            if (isset($crudmap[$row->crud])) {
                $crudmap[$row->crud] = (int) $row->cnt;
            }
        }

        return [
            'totalevents' => $totalevents,
            'activeusers' => $activeusers,
            'topcourses' => $topcourselist,
            'topevents' => $topeventlist,
            'crud' => $crudmap,
        ];
    }

    /**
     * Events and active users per cohort for a period.
     *
     * @param int $from Period start
     * @param int $to Period end
     * @return array List of rows with name, events and activeusers
     */
    public static function engagement_by_cohort(int $from, int $to): array {
        global $DB;

        $params = ['from' => $from, 'to' => $to];
        $where = '';
        if (class_exists('\\local_meetinghouse_transcript\\school_scope')) {
            [$cohortsql, $cohortparams] = \local_meetinghouse_transcript\school_scope::cohort_in_sql('co.id', 'ec');
            if ($cohortsql !== '') {
                $where = "WHERE $cohortsql";
                $params += $cohortparams;
            }
        }
        $sql = "SELECT co.id AS cohortid, co.name AS cohortname,
                       COUNT(l.id) AS events,
                       COUNT(DISTINCT l.userid) AS activeusers
                  FROM {cohort} co
                  JOIN {cohort_members} cm ON cm.cohortid = co.id
                  JOIN {" . self::LOG . "} l
                       ON l.userid = cm.userid
                      AND l.timecreated >= :from
                      AND l.timecreated <= :to
                 $where
              GROUP BY co.id, co.name
              ORDER BY co.name ASC";
        $rows = $DB->get_records_sql($sql, $params);

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'name' => $row->cohortname,
                'events' => (int) $row->events,
                'activeusers' => (int) $row->activeusers,
            ];
        }
        return $out;
    }

    /**
     * Events and active users per active class for a period.
     *
     * @param int $from Period start
     * @param int $to Period end
     * @return array List of rows with name, events and activeusers
     */
    public static function engagement_by_class(int $from, int $to): array {
        global $DB;

        // A class reaches a school through the students in its group, so a
        // class with none of the school's students drops out entirely.
        [$scopesql, $scopeparams] = self::school_sql('gm.userid', 'el');
        $classscope = $scopesql === '' ? '' : "AND $scopesql";
        $sql = "SELECT c.id AS classid, g.name AS classname,
                       COUNT(l.id) AS events,
                       COUNT(DISTINCT l.userid) AS activeusers
                  FROM {local_meetinghouse_hub_classes} c
                  JOIN {groups} g ON g.id = c.groupid
                  JOIN {groups_members} gm ON gm.groupid = c.groupid
                  JOIN {" . self::LOG . "} l
                       ON l.userid = gm.userid
                      AND l.timecreated >= :from
                      AND l.timecreated <= :to
                 WHERE c.status = :active $classscope
              GROUP BY c.id, g.name
              ORDER BY g.name ASC";
        $params = ['from' => $from, 'to' => $to, 'active' => 'active'] + $scopeparams;

        try {
            $rows = $DB->get_records_sql($sql, $params);
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'name' => $row->classname,
                'events' => (int) $row->events,
                'activeusers' => (int) $row->activeusers,
            ];
        }
        return $out;
    }

    /**
     * One page of log rows matching the filters.
     *
     * @param array $filters from, to, and optional userid, courseid and eventname
     * @param int $page Page number from 0
     * @param int $perpage Rows per page
     * @return array [array $rows, int $total]
     */
    public static function browse(array $filters, int $page, int $perpage): array {
        global $DB;

        [$where, $params] = self::browse_where($filters);

        $total = $DB->count_records_sql(
            "SELECT COUNT(*) FROM {" . self::LOG . "} l WHERE $where",
            $params
        );

        $rows = $DB->get_records_sql(
            "SELECT l.id, l.timecreated, l.userid, l.courseid,
                    l.eventname, l.action, l.crud
               FROM {" . self::LOG . "} l
              WHERE $where
           ORDER BY l.timecreated DESC",
            $params,
            $page * $perpage,
            $perpage
        );

        $rows = self::decorate_rows($rows);
        return [$rows, $total];
    }

    /**
     * Every log row matching the filters, up to 50000, for export.
     *
     * @param array $filters from, to, and optional userid, courseid and eventname
     * @return array Decorated rows
     */
    public static function browse_all(array $filters): array {
        global $DB;

        [$where, $params] = self::browse_where($filters);

        $rows = $DB->get_records_sql(
            "SELECT l.id, l.timecreated, l.userid, l.courseid,
                    l.eventname, l.action, l.crud
               FROM {" . self::LOG . "} l
              WHERE $where
           ORDER BY l.timecreated DESC",
            $params,
            0,
            50000
        );

        return self::decorate_rows($rows);
    }

    /**
     * WHERE clause and parameters for the browse filters.
     *
     * @param array $filters from, to, and optional userid, courseid and eventname
     * @return array [string $where, array $params]
     */
    private static function browse_where(array $filters): array {
        $where = 'l.timecreated >= :from AND l.timecreated <= :to';
        $params = ['from' => $filters['from'], 'to' => $filters['to']];
        [$scopesql, $scopeparams] = self::school_sql('l.userid', 'br');
        if ($scopesql !== '') {
            $where .= " AND $scopesql";
            $params += $scopeparams;
        }

        if (!empty($filters['userid'])) {
            $where .= ' AND l.userid = :userid';
            $params['userid'] = $filters['userid'];
        }
        if (!empty($filters['courseid'])) {
            $where .= ' AND l.courseid = :courseid';
            $params['courseid'] = $filters['courseid'];
        }
        if (!empty($filters['eventname'])) {
            $where .= ' AND l.eventname = :eventname';
            $params['eventname'] = $filters['eventname'];
        }
        return [$where, $params];
    }

    /**
     * Add user, course and readable event names to log rows.
     *
     * @param array $rows Log records
     * @return array List of row objects
     */
    private static function decorate_rows(array $rows): array {
        $userids = [];
        $courseids = [];
        foreach ($rows as $r) {
            if ($r->userid > 0) {
                $userids[$r->userid] = true;
            }
            if ($r->courseid > 1) {
                $courseids[$r->courseid] = true;
            }
        }
        $usernames = self::resolve_user_names(array_keys($userids));
        $coursenames = self::resolve_course_names(array_keys($courseids));

        $out = [];
        foreach ($rows as $r) {
            $out[] = (object) [
                'id' => $r->id,
                'timecreated' => $r->timecreated,
                'username' => $usernames[$r->userid] ?? '-',
                'coursename' => $coursenames[$r->courseid] ?? '-',
                'eventname' => $r->eventname,
                'friendlyname' => self::friendly_event($r->eventname),
                'action' => $r->action,
                'crud' => $r->crud,
            ];
        }
        return $out;
    }

    /**
     * Courses with log rows in a period, for the filter menu.
     *
     * @param int $from Period start
     * @param int $to Period end
     * @return array Course short names keyed by course id
     */
    public static function course_options(int $from, int $to): array {
        global $DB;

        // The menu lists only courses the viewer's own school was active in, as the table below it does.
        $where = "l.timecreated >= :from AND l.timecreated <= :to AND l.courseid > 1";
        $params = ['from' => $from, 'to' => $to];
        [$scopesql, $scopeparams] = self::school_sql('l.userid', 'co');
        if ($scopesql !== '') {
            $where .= " AND $scopesql";
            $params += $scopeparams;
        }
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT l.courseid
               FROM {" . self::LOG . "} l
              WHERE $where",
            $params
        );

        $names = self::resolve_course_names(array_keys($rows));
        asort($names);
        return $names;
    }

    /**
     * Event names with log rows in a period, for the filter menu.
     *
     * @param int $from Period start
     * @param int $to Period end
     * @return array Readable names keyed by event name
     */
    public static function event_options(int $from, int $to): array {
        global $DB;

        $where = "l.timecreated >= :from AND l.timecreated <= :to";
        $params = ['from' => $from, 'to' => $to];
        [$scopesql, $scopeparams] = self::school_sql('l.userid', 'eo');
        if ($scopesql !== '') {
            $where .= " AND $scopesql";
            $params += $scopeparams;
        }
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT l.eventname
               FROM {" . self::LOG . "} l
              WHERE $where",
            $params
        );

        $out = [];
        foreach ($rows as $r) {
            $out[$r->eventname] = self::friendly_event($r->eventname);
        }
        asort($out);
        return $out;
    }

    /**
     * Full names for a list of user ids.
     *
     * @param array $ids User ids
     * @return array Names keyed by user id
     */
    private static function resolve_user_names(array $ids): array {
        global $DB;
        if (empty($ids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT id, firstname, lastname FROM {user} WHERE id $insql",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r->id] = trim($r->firstname . ' ' . $r->lastname);
        }
        return $out;
    }

    /**
     * Short names for a list of course ids.
     *
     * @param array $ids Course ids
     * @return array Short names keyed by course id
     */
    private static function resolve_course_names(array $ids): array {
        global $DB;
        if (empty($ids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT id, shortname FROM {course} WHERE id $insql",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r->id] = $r->shortname;
        }
        return $out;
    }

    /**
     * Readable name from an event class name.
     *
     * @param string $eventname Event class name
     * @return string
     */
    private static function friendly_event(string $eventname): string {
        $parts = explode('\\', trim($eventname, '\\'));
        $last = end($parts);
        $last = str_replace('_', ' ', $last);
        return ucfirst($last);
    }
}
