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
 * register of the cohort or sit in one of its exam schemes. Its courses run in
 * the order their first classes start; courses that start together follow the
 * CEFR level of their exams, then Moodle's own course order.
 */
class program_classes {
    /** @var array cohort id => classes, for this request */
    private static array $cache = [];

    /**
     * The classes of some programs, each program's in course order.
     *
     * @param int[] $cohortids
     * @return array cohort id => [group id => {groupid, courseid, name, course, cohortid, start, end, over,
     *     registerid, level, step, steps}]; level is a CEFR level or null, step the place of the course in the program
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
     * Read the classes of programs from their registers and exam schemes.
     *
     * @param int[] $cohortids
     * @return array as of()
     */
    private static function load(array $cohortids): array {
        global $DB;

        [$in1, $params1] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pca');
        [$in2, $params2] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'pcb');
        $fields = 'g.id AS groupid, g.name, g.courseid, c.shortname, c.sortorder, c.startdate AS coursestart';
        $out = [];
        $courseorder = [];
        $rows = $DB->get_recordset_sql(
            "SELECT a.cohortid, $fields, a.id AS registerid, a.startdate, a.enddate
               FROM {mhattendance} a
               JOIN {groups} g ON g.id = a.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE a.cohortid $in1
              UNION
             SELECT s.cohortid, $fields, 0 AS registerid, 0 AS startdate, 0 AS enddate
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {groups} g ON g.id = sg.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE s.cohortid $in2
           ORDER BY registerid DESC",
            $params1 + $params2
        );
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
        $rows->close();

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
