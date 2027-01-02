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
 * The classes of a program in the order of its courses, and when a program ended.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\extexam\catalog;
use stdClass;

/**
 * The classes of a program in the order of its courses, and when a program ended.
 *
 * A program is a cohort. Its classes are the course groups that carry a
 * register of the cohort or sit in one of its exam schemes, those its transcript
 * course has a group for, and the hub classes most of whose members are in
 * the cohort. The groups of a transcript course list classes that are here
 * already, so they are none. Its courses run in the order their first classes start;
 * courses that start together follow the CEFR level of their exams, then
 * Moodle's own course order.
 */
class program_classes {
    /** @var array cohort id => classes, for this request */
    private static array $cache = [];

    /**
     * The classes of some programs, each program's in course order.
     *
     * @param int[] $cohortids
     * @return array cohort id => [group id => {groupid, courseid, name, course, cohortid, start, end, over,
     *     registerid (the class's own register, or 0), programregisterid (the register of the program's transcript
     *     course, or 0), level, step, steps}]; level is a CEFR level or null, step the place of the course in the program
     */
    public static function of(array $cohortids): array {
        $cohortids = array_values(array_unique(array_filter(array_map('intval', $cohortids))));
        $missing = array_diff($cohortids, array_keys(self::$cache));
        if ($missing) {
            self::$cache += self::load($missing) + array_fill_keys($missing, []);
        }
        return array_intersect_key(self::$cache, array_flip($cohortids));
    }

    /**
     * Forget what was read, after a write in the same request.
     */
    public static function reset(): void {
        self::$cache = [];
    }

    /**
     * Read the classes of programs.
     *
     * @param int[] $cohortids
     * @return array as of()
     */
    private static function load(array $cohortids): array {
        global $DB;

        [$in1, $params1] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pca');
        [$in2, $params2] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pcb');
        [$in3, $params3] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pcc');
        $fields = 'g.id AS groupid, g.name, g.courseid, c.shortname, c.sortorder, c.startdate AS coursestart';
        $isclass = transcript_course::not_record_group_sql('g.id');
        $out = [];
        $courseorder = [];
        $rows = $DB->get_recordset_sql(
            "SELECT a.cohortid, $fields, a.id AS registerid, a.startdate, a.enddate
               FROM {mhattendance} a
               JOIN {groups} g ON g.id = a.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE a.cohortid $in1 AND $isclass
              UNION
             SELECT s.cohortid, $fields, 0 AS registerid, 0 AS startdate, 0 AS enddate
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {groups} g ON g.id = sg.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE s.cohortid $in2 AND $isclass
              UNION
             SELECT l.cohortid, $fields, 0 AS registerid, 0 AS startdate, 0 AS enddate
               FROM {local_meetinghouse_transcript_course_classes} l
               JOIN {groups} g ON g.id = l.classgroupid
               JOIN {course} c ON c.id = g.courseid
              WHERE l.cohortid $in3
           ORDER BY registerid DESC",
            $params1 + $params2 + $params3
        );
        $classrows = iterator_to_array($rows, false);
        $rows->close();
        $rows = array_merge($classrows, self::hub_only($cohortids, $fields));
        foreach ($rows as $row) {
            $class = $out[(int) $row->cohortid][(int) $row->groupid] ?? (object) [
                'groupid' => (int) $row->groupid,
                'courseid' => (int) $row->courseid,
                'name' => format_string($row->name),
                'course' => format_string($row->shortname),
                'cohortid' => (int) $row->cohortid,
                'start' => (int) $row->startdate ?: (int) $row->coursestart,
                'end' => (int) $row->enddate,
                'registerid' => (int) $row->registerid,
                'level' => null,
            ];
            $courseorder[$class->courseid] = (int) $row->sortorder;
            $out[$class->cohortid][$class->groupid] = $class;
        }
        self::add_dates($out);
        self::add_shared_days($out);

        $closed = self::closed_groups(array_unique(array_merge([], ...array_map('array_keys', array_values($out)))));
        $today = schedule_day::today();
        foreach ($out as $classes) {
            foreach ($classes as $class) {
                $class->over = isset($closed[$class->groupid]) || ($class->end > 0 && $class->end < $today);
            }
        }
        self::add_levels($out, $cohortids);
        return array_map(static fn($classes) => self::in_order($classes, $courseorder), $out);
    }

    /**
     * Hub classes that neither a register nor an exam scheme gives to a cohort:
     * one whose marks go to its program's register, and one made before its
     * students came. Each goes to the cohort most of its members are in, as
     * the hub's class_register::cohort_for_group() reads it.
     *
     * @param int[] $cohortids
     * @param string $fields columns of the group and its course
     * @return stdClass[]
     */
    private static function hub_only(array $cohortids, string $fields): array {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pch');
        $votes = $DB->get_recordset_sql(
            "SELECT gm.groupid, co.id AS cohortid, COUNT(cm.id) AS members
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {cohort} co ON co.id = cm.cohortid AND co.name <> :staff
              WHERE EXISTS (SELECT 1 FROM {local_meetinghouse_hub_classes} cl WHERE cl.groupid = gm.groupid)
                AND NOT EXISTS (SELECT 1 FROM {mhattendance} a WHERE a.groupid = gm.groupid AND a.cohortid > 0)
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                                 WHERE sg.groupid = gm.groupid)
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_course_classes} l
                                 WHERE l.classgroupid = gm.groupid)
                AND " . transcript_course::not_record_group_sql('gm.groupid') . "
                AND EXISTS (SELECT 1
                              FROM {groups_members} gm2
                              JOIN {cohort_members} cm2 ON cm2.userid = gm2.userid
                             WHERE gm2.groupid = gm.groupid AND cm2.cohortid $in)
           GROUP BY gm.groupid, co.id
           ORDER BY COUNT(cm.id), co.id",
            $params + ['staff' => \local_meetinghouse_core\staff_cohort::name()]
        );
        $owner = [];
        foreach ($votes as $vote) {
            $owner[(int) $vote->groupid] = (int) $vote->cohortid;
        }
        $votes->close();
        $owner = array_intersect($owner, $cohortids);
        if (!$owner) {
            return [];
        }
        [$gin, $gparams] = $DB->get_in_or_equal(array_keys($owner), SQL_PARAMS_NAMED, 'pcj');
        $rows = $DB->get_records_sql(
            "SELECT $fields, 0 AS registerid, 0 AS startdate, 0 AS enddate
               FROM {groups} g
               JOIN {course} c ON c.id = g.courseid
              WHERE g.id $gin",
            $gparams
        );
        foreach ($rows as $row) {
            $row->cohortid = $owner[(int) $row->groupid];
        }
        return array_values($rows);
    }

    /**
     * Name each program's register. A class whose own register names no cohort, or that
     * has none, was not read from it: it gets that register and the hub's dates.
     *
     * @param array $programs cohort id => classes, changed in place
     */
    private static function add_dates(array $programs): void {
        global $DB;

        $bare = [];
        foreach ($programs as $cohortid => $classes) {
            $registerid = transcript_course::register_id($cohortid);
            foreach ($classes as $class) {
                $class->programregisterid = $registerid;
                if (!$class->registerid) {
                    $bare[$class->groupid][] = $class;
                }
            }
        }
        if (!$bare) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($bare));
        $registers = $DB->get_records_select_menu('mhattendance', "groupid $in", $params, 'id DESC', 'groupid, id');
        foreach ($registers as $groupid => $id) {
            foreach ($bare[$groupid] as $class) {
                $class->registerid = (int) $id;
            }
        }
        if (!$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            return;
        }
        $dates = $DB->get_records_sql(
            "SELECT groupid, MIN(startdate) AS startdate, MAX(enddate) AS enddate,
                    SUM(CASE WHEN enddate > 0 THEN 0 ELSE 1 END) AS openended
               FROM {local_meetinghouse_hub_classes}
              WHERE groupid $in
           GROUP BY groupid",
            $params
        );
        foreach ($dates as $groupid => $row) {
            foreach ($bare[$groupid] as $class) {
                $class->start = (int) $row->startdate ?: $class->start;
                $class->end = $row->openended ? 0 : (int) $row->enddate;
            }
        }
    }

    /**
     * A class that came to a program's register runs to its last day there, whatever the register it had before says.
     * That holds for each program the class is listed in, whichever of them has the register.
     *
     * @param array $programs cohort id => classes, changed in place
     */
    private static function add_shared_days(array $programs): void {
        global $DB;

        $groupids = array_unique(array_merge([], ...array_map('array_keys', array_values($programs))));
        if (!$groupids) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal($groupids);
        $days = $DB->get_records_sql(
            "SELECT classgroupid, MIN(startdate) AS startdate, MAX(enddate) AS enddate, MIN(enddate) AS firstend
               FROM {mhattendance_classes}
              WHERE classgroupid $in
           GROUP BY classgroupid",
            $params
        );
        foreach ($programs as $classes) {
            foreach (array_intersect_key($classes, $days) as $groupid => $class) {
                $class->start = min($class->start, (int) $days[$groupid]->startdate);
                $class->end = (int) $days[$groupid]->firstend ? (int) $days[$groupid]->enddate : 0;
            }
        }
    }

    /**
     * The students of a program who sit in a class of it that goes on. Somebody who has left that class does not.
     *
     * @param int $cohortid
     * @return int[] user ids
     */
    public static function still_studying(int $cohortid): array {
        global $DB;

        $classes = self::of([$cohortid])[$cohortid] ?? [];
        $out = [];
        foreach (\mod_mhattendance\shared_register::going_on(array_keys($classes)) as $groupid) {
            $members = array_map('intval', $DB->get_fieldset_sql(
                "SELECT gm.userid
                   FROM {groups_members} gm
                   JOIN {cohort_members} cm ON cm.userid = gm.userid AND cm.cohortid = ?
                  WHERE gm.groupid = ?",
                [$cohortid, $groupid]
            ));
            $out += array_diff_key(
                array_flip($members),
                student_status::former_in_course($classes[$groupid]->courseid, $members)
            );
        }
        return array_keys($out);
    }

    /**
     * Groups whose hub classes have all ended.
     *
     * @param int[] $groupids
     * @return array group id => true
     */
    private static function closed_groups(array $groupids): array {
        global $DB;

        if (!$groupids || !$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'pcg');
        $ids = $DB->get_fieldset_sql(
            "SELECT groupid
               FROM {local_meetinghouse_hub_classes}
              WHERE groupid $in
           GROUP BY groupid
             HAVING SUM(CASE WHEN status = 'ended' THEN 0 ELSE 1 END) = 0",
            $params
        );
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Give each class the highest CEFR level of the exams its scheme sets it.
     *
     * @param array $programs cohort id => classes, changed in place
     * @param int[] $cohortids
     */
    private static function add_levels(array $programs, array $cohortids): void {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pcl');
        $rows = $DB->get_recordset_sql(
            "SELECT s.cohortid, sg.groupid, e.level
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {local_meetinghouse_transcript_exams} e ON e.schemeid = s.id
              WHERE s.cohortid $in AND e.level IS NOT NULL",
            $params
        );
        foreach ($rows as $row) {
            $class = $programs[(int) $row->cohortid][(int) $row->groupid] ?? null;
            $rank = catalog::level_rank($row->level);
            if ($class && $rank !== null && $rank > (catalog::level_rank($class->level) ?? -1)) {
                $class->level = $row->level;
            }
        }
        $rows->close();
    }

    /**
     * A program's classes sorted by its courses, each told the place of its course.
     *
     * @param stdClass[] $classes
     * @param array $courseorder course id => Moodle's sort order
     * @return stdClass[] keyed by group id
     */
    private static function in_order(array $classes, array $courseorder): array {
        $courses = [];
        foreach ($classes as $class) {
            $key = [$class->start, catalog::level_rank($class->level) ?? 99, $courseorder[$class->courseid]];
            $courses[$class->courseid] = min($courses[$class->courseid] ?? $key, $key);
        }
        asort($courses);
        $steps = array_flip(array_keys($courses));
        foreach ($classes as $class) {
            $class->step = $steps[$class->courseid] + 1;
            $class->steps = count($steps);
        }
        uasort($classes, static fn($a, $b) => $a->step <=> $b->step ?: strnatcasecmp($a->name, $b->name));
        return $classes;
    }

    /**
     * When each program ended, or null while it runs.
     *
     * The hub's program records decide. A cohort without one goes by its
     * registers, and a cohort hidden at closeout has ended whatever they say.
     *
     * @param int[] $cohortids
     * @return array cohort id => timestamp or null; ids that are no program are left out
     */
    public static function ends(array $cohortids): array {
        global $DB;

        $cohortids = array_values(array_unique(array_filter(array_map('intval', $cohortids))));
        if (!$cohortids) {
            return [];
        }
        $today = schedule_day::today();
        $dates = [];
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_programs')) {
            $programs = $DB->get_records_list('local_meetinghouse_hub_programs', 'cohortid', $cohortids);
            foreach ($programs as $program) {
                $end = (int) $program->enddate;
                $past = $end > 0 && $end < $today;
                $dates[(int) $program->cohortid][] = $past ? $end
                    : ($program->status === 'completed' ? (int) $program->timemodified : null);
            }
        }
        foreach (self::of(array_diff($cohortids, array_keys($dates))) as $cohortid => $classes) {
            foreach ($classes as $class) {
                $dates[$cohortid][] = $class->over ? ($class->end ?: $class->start) : null;
            }
        }
        $out = [];
        $cohorts = $DB->get_records_list('cohort', 'id', array_keys($dates), '', 'id, visible, timemodified');
        foreach ($cohorts as $id => $cohort) {
            $ended = array_filter($dates[$id]);
            $running = count($ended) < count($dates[$id]);
            $out[$id] = $running ? ($cohort->visible ? null : (int) $cohort->timemodified) : max($ended);
        }
        return $out;
    }
}
