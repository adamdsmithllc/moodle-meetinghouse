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
 * A register that several classes share, read class by class.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhattendance;

use local_meetinghouse_core\schedule_day;

/**
 * The classes of a shared register, their days, and the figures of their students.
 *
 * A register with rows in mhattendance_classes is shared. Each row is one stay of one
 * class: its first and last day, its teaching days and its session times. A class that
 * moves up a level keeps its group and gets another row, so a group can have several,
 * one after the other. Until the first row is written the register is an ordinary one.
 *
 * Every mark on a shared register carries the class it was taken in. That is what makes
 * a session "taken" for one class and not for another, also after a student moved.
 *
 * Days here are the site's days (\local_meetinghouse_core\schedule_day), as the class
 * dates are, whoever is looking.
 *
 * A student's figure on a shared register counts everything the program has on record
 * for them: the marks on this register and those on the registers its classes had before
 * it. Each day is expected once, in the class the student was in that day.
 */
class shared_register {
    /** The table with one row for each stay of a class. */
    private const TABLE = 'mhattendance_classes';

    /** Reads which group of a program's course stands for which class. */
    private const LINKS = '\\local_meetinghouse_transcript\\transcript_course';

    /** @var array<int,\stdClass[]> Rows by register. */
    private static array $rows = [];

    /** @var array<int,\stdClass[]> Stays on record by register. */
    private static array $stays = [];

    /** @var array<string,array> Days of a stay, by its key. */
    private static array $days = [];

    /** @var array<string,array> Canceled days by place. */
    private static array $holidays = [];

    /** @var array<int,array> Session times by row id. */
    private static array $sessions = [];

    /** @var bool Whether a grade written to a class's earlier register is followed by the shared one's. */
    public static bool $carrygrades = true;

    /**
     * Forget what this request read, after a write.
     */
    public static function reset(): void {
        self::$rows = [];
        self::$stays = [];
        self::$days = [];
        self::$holidays = [];
        self::$sessions = [];
    }

    // The classes of a register.

    /**
     * The rows of a register, in the order they were made.
     *
     * @param int $instanceid
     * @return \stdClass[] Keyed by row id; none when the register is not shared
     */
    public static function rows(int $instanceid): array {
        global $DB;
        return self::$rows[$instanceid] ??= $DB->get_records(self::TABLE, ['instanceid' => $instanceid], 'id');
    }

    /**
     * Whether several classes share this register, each with its own days and times.
     *
     * @param int $instanceid
     * @return bool
     */
    public static function is_shared(int $instanceid): bool {
        return (bool) self::rows($instanceid);
    }

    /**
     * The groups whose classes are on a shared register.
     *
     * @param int $instanceid
     * @return int[]
     */
    public static function group_ids(int $instanceid): array {
        return array_values(array_unique(array_map(static fn($row) => (int) $row->groupid, self::rows($instanceid))));
    }

    /**
     * The row that holds for a class on a day.
     *
     * Of two hub classes that teach one group (two shifts), the first made decides, as it
     * does for a register of their own. Of two levels that overlap, the later one decides.
     *
     * @param int $instanceid
     * @param int $groupid
     * @param int $day A midnight of the site
     * @return \stdClass|null
     */
    public static function row_on_day(int $instanceid, int $groupid, int $day): ?\stdClass {
        $first = [];
        foreach (self::rows($instanceid) as $row) {
            if ((int) $row->groupid === $groupid && self::covers((int) $row->startdate, (int) $row->enddate, $day)) {
                $first[(int) $row->classgroupid] ??= $row;
            }
        }
        $best = null;
        foreach ($first as $row) {
            if (!$best || (int) $row->startdate > (int) $best->startdate) {
                $best = $row;
            }
        }
        return $best;
    }

    /**
     * The row a page shows when no day is asked for: today's, else the next to begin, else the last one.
     *
     * @param int $instanceid
     * @param int $groupid
     * @return \stdClass|null
     */
    public static function row_now(int $instanceid, int $groupid): ?\stdClass {
        $today = schedule_day::today();
        if ($row = self::row_on_day($instanceid, $groupid, $today)) {
            return $row;
        }
        $next = null;
        $last = null;
        foreach (self::rows($instanceid) as $row) {
            if ((int) $row->groupid !== $groupid) {
                continue;
            }
            if ((int) $row->startdate > $today) {
                $next = !$next || $row->startdate < $next->startdate ? $row : $next;
            } else {
                $last = !$last || $row->startdate > $last->startdate ? $row : $last;
            }
        }
        return $next ?? $last;
    }

    /**
     * Whether any class of a group is on the register today.
     *
     * @param int $instanceid
     * @param int $groupid 0 for any group
     * @return bool
     */
    public static function is_running(int $instanceid, int $groupid = 0): bool {
        $today = schedule_day::today();
        foreach (self::rows($instanceid) as $row) {
            if (
                (!$groupid || (int) $row->groupid === $groupid)
                    && self::covers((int) $row->startdate, (int) $row->enddate, $today)
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * The session times of a row.
     *
     * @param \stdClass $row
     * @return \stdClass[] mhattendance_sessions rows, by session number
     */
    public static function sessions(\stdClass $row): array {
        global $DB;
        return self::$sessions[(int) $row->id] ??= $DB->get_records(
            'mhattendance_sessions',
            ['instanceid' => $row->instanceid, 'regclassid' => $row->id],
            'sessionnumber'
        );
    }

    /**
     * What a class has on a day: its row, whether it meets, and whether a holiday cancels the day.
     *
     * @param int $instanceid
     * @param int $groupid
     * @param int $stamp Any midnight the pages work with; read in the current user's time zone
     * @return \stdClass row (null when the class is not on this register that day), active, holiday
     */
    public static function day_of_class(int $instanceid, int $groupid, int $stamp): \stdClass {
        global $USER;
        $day = self::day($stamp, (int) $USER->id);
        $row = self::row_on_day($instanceid, $groupid, $day);
        $out = (object) ['row' => $row, 'active' => false, 'holiday' => false];
        if ($row) {
            $stay = self::stay_of_row($row);
            $out->active = in_array((int) schedule_day::format($day, '%w', false), $stay->weekdays, true);
            $out->holiday = isset(self::holidays($stay->places)[$day]);
        }
        return $out;
    }

    /**
     * Where a class keeps its attendance on a day, when that is a shared register.
     *
     * @param int $classgroupid Group of the class in the course it studies in
     * @param int|null $day A midnight of the site, null for today
     * @return \stdClass|null instanceid, cmid, courseid, groupid (the class's group there), row
     */
    public static function place(int $classgroupid, ?int $day = null): ?\stdClass {
        global $DB;
        if ($classgroupid <= 0) {
            return null;
        }
        $day ??= schedule_day::today();
        $instanceids = $DB->get_fieldset_sql(
            "SELECT DISTINCT instanceid FROM {" . self::TABLE . "} WHERE classgroupid = ?",
            [$classgroupid]
        );
        foreach ($instanceids as $instanceid) {
            foreach (self::rows((int) $instanceid) as $row) {
                if (
                    (int) $row->classgroupid !== $classgroupid
                        || !self::covers((int) $row->startdate, (int) $row->enddate, $day)
                ) {
                    continue;
                }
                $cm = get_coursemodule_from_instance('mhattendance', (int) $instanceid);
                if ($cm) {
                    return (object) ['instanceid' => (int) $instanceid, 'cmid' => (int) $cm->id,
                        'courseid' => (int) $cm->course, 'groupid' => (int) $row->groupid, 'row' => $row];
                }
            }
        }
        return null;
    }

    /**
     * Whether a student was marked in a class while it was on a shared register. The group alone does not say
     * it: the class of an earlier level can have had the same one.
     *
     * @param int $classgroupid
     * @param int $userid
     * @return bool
     */
    public static function marked_in_class(int $classgroupid, int $userid): bool {
        global $DB;
        foreach ($classgroupid > 0 ? $DB->get_records(self::TABLE, ['classgroupid' => $classgroupid]) : [] as $row) {
            if (self::has_marks($row, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a class is or was on a shared register, or is due to come to one.
     *
     * @param int $classgroupid
     * @return bool
     */
    public static function holds_class(int $classgroupid): bool {
        global $DB;
        return $classgroupid > 0 && $DB->record_exists(self::TABLE, ['classgroupid' => $classgroupid]);
    }

    // Writing.

    /**
     * Save one stay of a class and its session times, and bring the register's own dates along.
     *
     * @param \stdClass $row With instanceid, and id when the row exists; fields left out keep their value
     * @param array|null $times Session times in order, each [start, end]; null leaves them as they are
     * @return int Row id
     */
    public static function save(\stdClass $row, ?array $times = null): int {
        global $DB;
        $row = clone $row;
        $row->timemodified = time();
        if (!empty($row->id)) {
            $DB->update_record(self::TABLE, $row);
        } else {
            $row->timecreated = $row->timemodified;
            $row->id = $DB->insert_record(self::TABLE, $row);
        }
        if ($times !== null) {
            $DB->delete_records('mhattendance_sessions', ['instanceid' => $row->instanceid, 'regclassid' => $row->id]);
            foreach (array_values($times) as $i => [$start, $end]) {
                $DB->insert_record('mhattendance_sessions', (object) ['instanceid' => $row->instanceid,
                    'regclassid' => $row->id, 'sessionnumber' => $i + 1, 'starttime' => $start, 'endtime' => $end]);
            }
        }
        self::reset();
        self::stretch((int) $row->instanceid);
        return (int) $row->id;
    }

    /**
     * Give a class's days and marks to the group that stands for it now, when the one it had was deleted.
     *
     * @param int $instanceid
     * @param int $classgroupid
     * @param int $groupid
     */
    public static function regroup(int $instanceid, int $classgroupid, int $groupid): void {
        global $DB;
        foreach (self::rows($instanceid) as $row) {
            if (
                (int) $row->classgroupid !== $classgroupid || (int) $row->groupid === $groupid
                    || $DB->record_exists('groups', ['id' => $row->groupid])
            ) {
                continue;
            }
            $marks = $DB->get_records(
                'mhattendance_records',
                ['instanceid' => $instanceid, 'groupid' => $row->groupid],
                '',
                'id, sessdate, takenby'
            );
            foreach ($marks as $mark) {
                // Classes of one name shared the group; each takes the marks of its own days.
                $day = self::day((int) $mark->sessdate, (int) $mark->takenby);
                if (self::covers((int) $row->startdate, (int) $row->enddate, $day)) {
                    $DB->set_field('mhattendance_records', 'groupid', $groupid, ['id' => $mark->id]);
                }
            }
            $DB->set_field(self::TABLE, 'groupid', $groupid, ['id' => $row->id]);
        }
        self::reset();
    }

    /**
     * Take a stay without marks off the register.
     *
     * @param \stdClass $row
     */
    public static function remove(\stdClass $row): void {
        global $DB;
        $DB->delete_records('mhattendance_sessions', ['instanceid' => $row->instanceid, 'regclassid' => $row->id]);
        $DB->delete_records(self::TABLE, ['id' => $row->id]);
        self::reset();
    }

    /**
     * Whether a mark was taken during a stay.
     *
     * @param \stdClass $row
     * @param int $userid Only marks of this student, 0 for anybody's
     * @return bool
     */
    public static function has_marks(\stdClass $row, int $userid = 0): bool {
        global $DB;
        $found = false;
        $marks = $DB->get_recordset_sql(
            "SELECT DISTINCT sessdate, takenby FROM {mhattendance_records} WHERE instanceid = ? AND groupid = ?"
                . ($userid ? ' AND userid = ?' : ''),
            array_merge([$row->instanceid, $row->groupid], $userid ? [$userid] : [])
        );
        foreach ($marks as $mark) {
            $day = self::day((int) $mark->sessdate, (int) $mark->takenby);
            $found = $found || self::covers((int) $row->startdate, (int) $row->enddate, $day);
        }
        $marks->close();
        return $found;
    }

    /**
     * Keep the register's own dates around its classes, for the readers that ask whether a program runs.
     *
     * The planned dates of the course stand as long as the classes stay inside them. No figure is
     * worked out from these dates: each class has its own.
     *
     * @param int $instanceid
     */
    private static function stretch(int $instanceid): void {
        global $DB;
        $rows = self::rows($instanceid);
        $register = $DB->get_record('mhattendance', ['id' => $instanceid]);
        if (!$rows || !$register) {
            return;
        }
        $course = $DB->get_record('course', ['id' => $register->course], 'id, startdate, enddate', MUST_EXIST);
        $starts = array_filter(array_merge([(int) $course->startdate], array_map('intval', array_column($rows, 'startdate'))));
        $ends = array_filter(array_merge([(int) $course->enddate], array_map('intval', array_column($rows, 'enddate'))));
        $open = count(array_filter(array_column($rows, 'enddate'))) < count($rows);
        $DB->update_record('mhattendance', (object) [
            'id' => $instanceid,
            'startdate' => $starts ? min($starts) : 0,
            'enddate' => ($open && !$course->enddate) || !$ends ? 0 : max($ends),
            'timemodified' => time(),
        ]);
        api::forget_instance($instanceid);
    }

    /**
     * Forget a deleted register, on either side.
     *
     * @param int $instanceid
     */
    public static function instance_deleted(int $instanceid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['instanceid' => $instanceid]);
        $DB->set_field(self::TABLE, 'previousid', 0, ['previousid' => $instanceid]);
        self::reset();
    }

    // Queries other readers build on.

    /**
     * SQL that holds for a register running on a day: by its own dates, or because one of its classes is on it.
     *
     * @param string $alias Alias of mhattendance
     * @param int $day A midnight of the site
     * @param string $prefix Parameter prefix, unique within the query
     * @param int $slack Seconds to allow either way, for dates saved as midnight in another time zone
     * @return array [sql, params]
     */
    public static function running_sql(string $alias, int $day, string $prefix = 'srr', int $slack = 0): array {
        return ["({$alias}.startdate > 0 AND {$alias}.startdate <= :{$prefix}1
                    AND ({$alias}.enddate = 0 OR {$alias}.enddate >= :{$prefix}2)
                  OR EXISTS (SELECT 1
                               FROM {" . self::TABLE . "} {$prefix}c
                              WHERE {$prefix}c.instanceid = {$alias}.id AND {$prefix}c.startdate <= :{$prefix}3
                                AND ({$prefix}c.enddate = 0 OR {$prefix}c.enddate >= :{$prefix}4)))",
            [$prefix . '1' => $day + $slack, $prefix . '2' => $day - $slack,
                $prefix . '3' => $day + $slack, $prefix . '4' => $day - $slack]];
    }

    /**
     * SQL that holds for a register whose class has moved to a shared one and goes on there.
     *
     * Such a register ends at the move, not with the class. Whoever asks what a running class still owes, or
     * what was marked in it, adds this to running_sql().
     *
     * @param string $alias Alias of mhattendance
     * @param int $day A midnight of the site
     * @param string $prefix Parameter prefix, unique within the query
     * @return array [sql, params]
     */
    public static function moved_sql(string $alias, int $day, string $prefix = 'srv'): array {
        return ["EXISTS (SELECT 1
                           FROM {" . self::TABLE . "} {$prefix}c
                          WHERE {$prefix}c.previousid = {$alias}.id
                            AND ({$prefix}c.enddate = 0 OR {$prefix}c.enddate >= :{$prefix}1))",
            [$prefix . '1' => $day]];
    }

    /**
     * Which classes go on: one with days now or to come, on a register of its own or on a shared one.
     *
     * The end of one register does not say it. A class can have moved to another, and a group can have been
     * given its next class.
     *
     * @param int[] $classgroupids Groups of classes in the courses they study in
     * @return int[] Those of them that go on
     */
    public static function going_on(array $classgroupids): array {
        global $DB;
        $classgroupids = array_filter(array_unique(array_map('intval', $classgroupids)));
        if (!$classgroupids) {
            return [];
        }
        [$in1, $params1] = $DB->get_in_or_equal($classgroupids, SQL_PARAMS_NAMED, 'sga');
        [$in2, $params2] = $DB->get_in_or_equal($classgroupids, SQL_PARAMS_NAMED, 'sgb');
        $today = schedule_day::today();
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT a.groupid
               FROM {mhattendance} a
              WHERE a.groupid $in1 AND (a.enddate = 0 OR a.enddate >= :today1)
              UNION
             SELECT c.classgroupid
               FROM {" . self::TABLE . "} c
              WHERE c.classgroupid $in2 AND (c.enddate = 0 OR c.enddate >= :today2)",
            $params1 + $params2 + ['today1' => $today, 'today2' => $today]
        ));
    }

    /**
     * The shared registers in a course.
     *
     * @param int $courseid
     * @return int[]
     */
    public static function in_course(int $courseid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT a.id
               FROM {mhattendance} a
               JOIN {" . self::TABLE . "} c ON c.instanceid = a.id
              WHERE a.course = ?
           ORDER BY a.id",
            [$courseid]
        ));
    }

    /**
     * The shared registers, in other courses, that classes of this course are on.
     *
     * @param int $courseid
     * @return int[]
     */
    public static function serving_course(int $courseid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT c.instanceid
               FROM {" . self::TABLE . "} c
               JOIN {groups} g ON g.id = c.classgroupid
               JOIN {mhattendance} a ON a.id = c.instanceid
              WHERE g.courseid = :course AND a.course <> :course2
           ORDER BY c.instanceid",
            ['course' => $courseid, 'course2' => $courseid]
        ));
    }

    /**
     * The shared registers whose figures count this register's marks too.
     *
     * @param \stdClass $instance mhattendance row
     * @return int[]
     */
    public static function counting(\stdClass $instance): array {
        global $DB;
        $classgroupid = (int) ($instance->groupid ?? 0);
        if (!$classgroupid || self::is_shared((int) $instance->id)) {
            return [];
        }
        $ids = $DB->get_fieldset_select(self::TABLE, 'DISTINCT instanceid', 'classgroupid = ?', [$classgroupid]);
        if (class_exists(self::LINKS) && ($groupid = (self::LINKS)::group_for_class($classgroupid))) {
            $ids = array_merge($ids, self::in_course((int) $DB->get_field('groups', 'courseid', ['id' => $groupid])));
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    // Days.

    /**
     * The day a register date stands for, as the site's midnight.
     *
     * A register dates a session at midnight in the time zone of whoever saved it. That is the
     * site's midnight for nearly everyone. For a teacher with another zone their own midnight
     * names the day, and a date that is neither is read as the nearest day.
     *
     * @param int $stamp
     * @param int $writerid Who saved it, 0 when unknown
     * @return int
     */
    public static function day(int $stamp, int $writerid = 0): int {
        static $known = [];
        static $zones = [];
        $key = $stamp . ':' . $writerid;
        if (isset($known[$key])) {
            return $known[$key];
        }
        $midnight = schedule_day::midnight($stamp);
        if ($midnight === $stamp) {
            return $known[$key] = $stamp;
        }
        if ($writerid > 0) {
            if (!array_key_exists($writerid, $zones)) {
                $user = \core_user::get_user($writerid, 'id, timezone');
                $zones[$writerid] = $user ? \core_date::get_user_timezone($user) : null;
            }
            if ($zones[$writerid] !== null && usergetmidnight($stamp, $zones[$writerid]) === $stamp) {
                $date = new \DateTimeImmutable(
                    userdate($stamp, '%Y-%m-%d', $zones[$writerid], false),
                    \core_date::get_server_timezone_object()
                );
                return $known[$key] = $date->getTimestamp();
            }
        }
        return $known[$key] = schedule_day::midnight($stamp + 12 * HOURSECS);
    }

    /**
     * The midnight the pages use for a day of the site, in the current user's time zone.
     *
     * @param int $day
     * @return int
     */
    public static function page_day(int $day): int {
        [$y, $m, $d] = array_map('intval', explode('-', schedule_day::format($day, '%Y-%m-%d', false)));
        return make_timestamp($y, $m, $d);
    }

    /**
     * Whether a day lies between two stored dates, both included; no end runs on.
     *
     * @param int $start
     * @param int $end 0 for none
     * @param int $day
     * @return bool
     */
    private static function covers(int $start, int $end, int $day): bool {
        return $start > 0 && schedule_day::midnight($start) <= $day && ($end <= 0 || $day <= schedule_day::midnight($end));
    }

    /**
     * The days that the suite's holidays cancel in any of these places.
     *
     * @param array $places Each [course id, group id]; group 0 is a holiday of the whole course
     * @return array<int,bool> midnight of the site => true
     */
    private static function holidays(array $places): array {
        global $DB;
        static $hastable = null;
        $hastable ??= $DB->get_manager()->table_exists('block_meetinghouse_admin_holiday_events');
        $key = json_encode($places);
        if (isset(self::$holidays[$key]) || !$hastable || !$places) {
            return self::$holidays[$key] ?? [];
        }
        $where = [];
        $params = [];
        foreach ($places as [$courseid, $groupid]) {
            $where[] = '(e.courseid = ? AND e.groupid = ?)';
            array_push($params, $courseid, $groupid);
        }
        $events = $DB->get_records_sql(
            "SELECT DISTINCT e.id, e.timestart, e.timeduration, e.userid
               FROM {event} e
               JOIN {block_meetinghouse_admin_holiday_events} he ON he.eventid = e.id
              WHERE " . implode(' OR ', $where),
            $params
        );
        $out = [];
        foreach ($events as $event) {
            $day = self::day((int) $event->timestart, (int) $event->userid);
            $count = max(1, (int) round(((int) $event->timeduration + 1) / DAYSECS));
            for ($i = 0; $i < $count; $i++) {
                $out[$day] = true;
                $day = schedule_day::plus_days($day, 1);
            }
        }
        return self::$holidays[$key] = $out;
    }

    // What is on record.

    /**
     * A row of this register as a stay.
     *
     * @param \stdClass $row
     * @return \stdClass
     */
    private static function stay_of_row(\stdClass $row): \stdClass {
        global $DB;
        static $courses = [];
        $instanceid = (int) $row->instanceid;
        $courses[$instanceid] ??= (int) $DB->get_field('mhattendance', 'course', ['id' => $instanceid]);
        $classgroupid = (int) $row->classgroupid;
        $classcourse = $classgroupid ? (int) $DB->get_field('groups', 'courseid', ['id' => $classgroupid]) : 0;
        $places = [[$courses[$instanceid], 0], [$courses[$instanceid], (int) $row->groupid]];
        if ($classcourse) {
            // A break entered for the class in its own course, before it came here or for its level, holds here too.
            $places[] = [$classcourse, 0];
            $places[] = [$classcourse, $classgroupid];
        }
        return (object) [
            'key' => 'c' . $row->id,
            'rowid' => (int) $row->id,
            'registerid' => $instanceid,
            'groupid' => (int) $row->groupid,
            'classgroupid' => $classgroupid,
            'courseid' => $classcourse,
            'start' => (int) $row->startdate,
            'end' => (int) $row->enddate,
            'perday' => (int) $row->sessions_per_day,
            'weekdays' => array_map('intval', explode(',', $row->days_of_week)),
            'places' => $places,
        ];
    }

    /**
     * Every stay a shared register's figures count: those on it, and those of its classes on registers of their own.
     *
     * @param int $instanceid
     * @return \stdClass[]
     */
    private static function stays(int $instanceid): array {
        global $DB;
        if (isset(self::$stays[$instanceid])) {
            return self::$stays[$instanceid];
        }
        $courseid = (int) $DB->get_field('mhattendance', 'course', ['id' => $instanceid]);
        $groups = class_exists(self::LINKS) ? (self::LINKS)::links_in_course($courseid) : [];
        $stays = [];
        foreach (self::rows($instanceid) as $row) {
            $stays[] = self::stay_of_row($row);
            $groups += [(int) $row->classgroupid => (int) $row->groupid];
        }
        unset($groups[0]);
        if ($groups) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'srg');
            $registers = $DB->get_records_select(
                'mhattendance',
                "groupid $in AND id <> :self",
                $params + ['self' => $instanceid],
                'id'
            );
            foreach ($registers as $register) {
                $classgroupid = (int) $register->groupid;
                $stays[] = (object) [
                    'key' => 'r' . $register->id,
                    'rowid' => 0,
                    'registerid' => (int) $register->id,
                    'groupid' => $groups[$classgroupid],
                    'classgroupid' => $classgroupid,
                    'courseid' => (int) $register->course,
                    'start' => (int) $register->startdate,
                    'end' => (int) $register->enddate,
                    'perday' => (int) $register->sessions_per_day,
                    'weekdays' => array_map('intval', explode(',', $register->days_of_week)),
                    'places' => [[(int) $register->course, 0], [(int) $register->course, $classgroupid]],
                ];
            }
        }
        return self::$stays[$instanceid] = $stays;
    }

    /**
     * The registers whose marks a shared register's figures count, itself first.
     *
     * @param int $instanceid
     * @return int[]
     */
    public static function registers_on_record(int $instanceid): array {
        return array_values(array_unique(array_merge(
            [$instanceid],
            array_map(static fn($stay) => $stay->registerid, self::stays($instanceid))
        )));
    }

    /**
     * The days of a stay: true where its sessions are possible, false where the class does not meet.
     *
     * @param \stdClass $stay
     * @return array<int,bool>
     */
    private static function days_of_stay(\stdClass $stay): array {
        if (isset(self::$days[$stay->key])) {
            return self::$days[$stay->key];
        }
        $out = [];
        // A class with no end date yet is counted so far.
        $end = $stay->end > 0 ? schedule_day::midnight($stay->end) : schedule_day::today();
        if ($stay->start > 0 && $stay->start <= $end) {
            $start = schedule_day::midnight($stay->start);
            $holidays = self::holidays($stay->places);
            $date = (new \DateTimeImmutable('@' . $start))->setTimezone(\core_date::get_server_timezone_object());
            for ($day = $start; $day <= $end; $day = $date->getTimestamp()) {
                $out[$day] = !isset($holidays[$day]) && in_array((int) $date->format('w'), $stay->weekdays, true);
                $date = $date->modify('+1 day')->setTime(0, 0);
            }
        }
        return self::$days[$stay->key] = $out;
    }

    /**
     * Where a student was, day by day: their marks, the stays that are theirs, and what says which one a day was spent in.
     *
     * @param int[] $instanceids Shared registers
     * @param int $userid
     * @return \stdClass marks (each with day, stay and places), mine (stays by key), markedin (day => key of the stay
     *     they were marked in), events (as group_on() takes them, and still: since when they are in the class of a
     *     stay, by its key, for the class that is theirs now)
     */
    private static function history(array $instanceids, int $userid): \stdClass {
        global $DB;

        $stays = [];
        foreach ($instanceids as $instanceid) {
            foreach (self::stays((int) $instanceid) as $stay) {
                $stays[$stay->key] = $stay;
            }
        }
        $registerids = array_unique(array_merge(
            array_map('intval', $instanceids),
            array_map(static fn($stay) => $stay->registerid, $stays)
        ));
        // Both lists are keyed by stay, and the keys would let the second take the place of the first.
        $groupids = array_filter(array_unique(array_merge(
            array_values(array_map(static fn($stay) => $stay->groupid, $stays)),
            array_values(array_map(static fn($stay) => $stay->classgroupid, $stays))
        )));
        $joined = [];
        if ($groupids) {
            [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'srj');
            $joined = $DB->get_records_select_menu(
                'groups_members',
                "userid = :userid AND groupid $in",
                $params + ['userid' => $userid],
                '',
                'groupid, timeadded'
            );
        }
        [$in, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'srm');
        $select = "userid = :userid AND instanceid $in";
        $params['userid'] = $userid;
        $marks = $DB->get_records_select(
            'mhattendance_records',
            $select,
            $params,
            'sessdate, sessionnumber, id',
            'id, instanceid, groupid, sessdate, sessionnumber, status, takenby'
        );

        // Each mark belongs to the stay it was taken in, where one covers its day.
        $markgroups = [];
        $joins = [];
        $mine = [];
        $markedin = [];
        $standing = array_flip(array_map(static fn($stay) => $stay->groupid, $stays));
        foreach ($marks as $mark) {
            $mark->day = self::day((int) $mark->sessdate, (int) $mark->takenby);
            $mark->stay = self::stay_of_mark($stays, $mark);
            $mark->places = $mark->stay ? $mark->stay->places : self::places_of_mark($stays, $mark);
            if ($mark->stay) {
                $mine[$mark->stay->key] = $mark->stay;
                $markedin[$mark->day] ??= $mark->stay->key;
            }
            // A mark of a group that stands for no class any more says nothing about the days after it.
            $groupid = $mark->stay->groupid ?? (int) $mark->groupid;
            if (isset($standing[$groupid])) {
                $markgroups[$mark->day] = $groupid;
            }
        }
        foreach ($stays as $key => $stay) {
            // A student is counted from the first day of a class they are in, whenever they joined it, as on any
            // register. A class of an earlier level they never sat in is not theirs, though their group had it.
            $ingroup = $stay->courseid && $stay->classgroupid ? $stay->classgroupid : $stay->groupid;
            if (isset($joined[$ingroup])) {
                $mine[$key] = $stay;
            }
        }
        foreach ($stays as $stay) {
            foreach ([$stay->classgroupid, $stay->groupid] as $groupid) {
                if (isset($joined[$groupid])) {
                    // Somebody placed ahead of time is still in the class they come from until the new one begins.
                    $joins[] = [(int) $joined[$groupid], schedule_day::midnight(max((int) $joined[$groupid], $stay->start)),
                        $stay->groupid];
                }
            }
        }
        ksort($markgroups);
        rsort($joins);
        $still = [];
        foreach ($stays as $key => $stay) {
            if (isset($joined[$stay->groupid], $joined[$stay->classgroupid])) {
                $still[$key] = schedule_day::midnight((int) $joined[$stay->classgroupid]);
            }
        }
        $events = (object) ['days' => array_keys($markgroups), 'groups' => array_values($markgroups), 'joins' => $joins,
            'still' => $still];

        return (object) ['marks' => $marks, 'mine' => $mine, 'markedin' => $markedin, 'events' => $events];
    }

    /**
     * A student's figure over what a shared register has on record.
     *
     * @param int[] $instanceids Shared registers
     * @param int $userid
     * @param array $only Empty for all of it; courseid or classgroupid for the part of one course or class
     * @param int $sessionnumber Only this session of the day; 0 for all
     * @return \stdClass The fields of api::get_attendance_summary()
     */
    public static function figure(array $instanceids, int $userid, array $only = [], int $sessionnumber = 0): \stdClass {
        $history = self::history($instanceids, $userid);
        $mine = $history->mine;
        $wanted = static fn(?\stdClass $stay): bool => !$only || ($stay
            && $stay->courseid === ($only['courseid'] ?? $stay->courseid)
            && $stay->classgroupid === ($only['classgroupid'] ?? $stay->classgroupid));

        $out = (object) ['total_possible' => 0, 'total_recorded' => 0, 'present' => 0, 'absent' => 0,
            'late' => 0, 'excused' => 0];
        $counts = ['P' => 'present', 'A' => 'absent', 'L' => 'late', 'E' => 'excused'];
        $loose = [];
        foreach ($history->marks as $mark) {
            if (!$wanted($mark->stay) || ($sessionnumber && (int) $mark->sessionnumber !== $sessionnumber)) {
                continue;
            }
            if (isset(self::holidays($mark->places)[$mark->day])) {
                continue;
            }
            $out->total_recorded++;
            if (isset($counts[$mark->status])) {
                $out->{$counts[$mark->status]}++;
            }
            if (!$mark->stay) {
                $loose[$mark->day] = ($loose[$mark->day] ?? 0) + 1;
            }
        }

        // Each day is possible once, in one class.
        $covering = [];
        foreach ($mine as $key => $stay) {
            foreach (self::days_of_stay($stay) as $day => $meets) {
                $covering[$day][$key] = $meets;
            }
        }
        foreach ($covering as $day => $keys) {
            $key = self::choose($mine, array_keys($keys), $day, $history->markedin[$day] ?? '', $history->events);
            if ($key === '') {
                continue;
            }
            unset($loose[$day]);
            if ($keys[$key] && $wanted($mine[$key])) {
                $out->total_possible += $mine[$key]->perday;
            }
        }
        // A session marked on a day no class of theirs covers was held, so it was possible.
        $out->total_possible += array_sum($loose);
        $out->total_sessions = $out->total_possible;
        api::set_percentages($out);
        return $out;
    }

    /**
     * The stay a mark was taken in.
     *
     * @param \stdClass[] $stays
     * @param \stdClass $mark With day
     * @return \stdClass|null
     */
    private static function stay_of_mark(array $stays, \stdClass $mark): ?\stdClass {
        $instanceid = (int) $mark->instanceid;
        if (self::is_shared($instanceid)) {
            $row = self::row_on_day($instanceid, (int) $mark->groupid, $mark->day);
            return $row ? $stays['c' . $row->id] : null;
        }
        $stay = $stays['r' . $instanceid] ?? null;
        return $stay && self::covers($stay->start, $stay->end, $mark->day) ? $stay : null;
    }

    /**
     * Where a holiday would cancel a mark that no stay covers.
     *
     * @param \stdClass[] $stays
     * @param \stdClass $mark
     * @return array As holidays() takes them
     */
    private static function places_of_mark(array $stays, \stdClass $mark): array {
        global $DB;
        static $courses = [];
        $instanceid = (int) $mark->instanceid;
        if (isset($stays['r' . $instanceid])) {
            return $stays['r' . $instanceid]->places;
        }
        $courses[$instanceid] ??= (int) $DB->get_field('mhattendance', 'course', ['id' => $instanceid]);
        $places = [[$courses[$instanceid], 0]];
        if ((int) $mark->groupid) {
            $places[] = [$courses[$instanceid], (int) $mark->groupid];
        }
        return $places;
    }

    /**
     * Of the stays that cover a day, the one the student was in.
     *
     * Where they were marked decides. On a day without a mark it is the class they were in by then
     * (group_on()). When that class has no days then, it is another they never left: somebody in two
     * classes goes on in the one that is not over. A class they did leave does not become
     * theirs again once the one they left it for is over, and the day is in none.
     *
     * @param \stdClass[] $stays
     * @param string[] $keys The stays that cover the day
     * @param int $day
     * @param string $marked The stay they were marked in that day, '' for none
     * @param \stdClass $events From history()
     * @return string '' for none
     */
    private static function choose(array $stays, array $keys, int $day, string $marked, \stdClass $events): string {
        if ($marked !== '' && in_array($marked, $keys, true)) {
            return $marked;
        }
        $groupid = self::group_on($events, $day);
        $same = $groupid ? array_filter($keys, static fn($key) => $stays[$key]->groupid === $groupid) : $keys;
        $same = $same ?: array_filter($keys, static fn($key) => ($events->still[$key] ?? PHP_INT_MAX) <= $day);
        if (!$same) {
            return '';
        }
        // As row_on_day(): the later of two levels, the first made of two shifts.
        usort($same, static fn($a, $b) => [$stays[$b]->start, $stays[$a]->rowid] <=> [$stays[$a]->start, $stays[$b]->rowid]);
        return $same[0];
    }

    /**
     * The class a student was in on a day without a mark: the one they were last marked in, or the one they
     * joined last of those that had begun, whichever came later. Before all that it is their first.
     *
     * @param \stdClass $events From history(): days (with a mark, in order), groups (marked in, for each of them),
     *     joins ([when, first day there, group], the latest first)
     * @param int $day
     * @return int Group, 0 when nothing says it
     */
    private static function group_on(\stdClass $events, int $day): int {
        $past = self::count_up_to($events->days, $day);
        $marked = $past ? $events->groups[$past - 1] : 0;
        foreach ($events->joins as [, $from, $groupid]) {
            if ($from <= $day) {
                return !$past || $from >= $events->days[$past - 1] ? $groupid : $marked;
            }
        }
        if ($marked) {
            return $marked;
        }
        $first = array_map(static fn($join) => [$join[1], 1, $join[0], $join[2]], $events->joins);
        if ($events->days) {
            $first[] = [$events->days[0], 0, 0, $events->groups[0]];
        }
        return $first ? min($first)[3] : 0;
    }

    /**
     * How many of these days are no later than one. Figures ask it for every day of a program.
     *
     * @param int[] $days In order
     * @param int $day
     * @return int
     */
    private static function count_up_to(array $days, int $day): int {
        $low = 0;
        $high = count($days);
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($days[$middle] <= $day) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        return $low;
    }

    /**
     * Leave out the courses whose attendance another course of the list already counts for a student.
     *
     * A program's shared register counts what its classes have on registers of their own, so adding
     * those courses, or warning about them as well, would count the same absence twice.
     *
     * @param int[] $courseids
     * @param int $userid
     * @return int[] In the same order
     */
    public static function without_counted_courses(array $courseids, int $userid): array {
        global $DB;
        $counted = [];
        $registers = [];
        foreach ($courseids as $courseid) {
            foreach (self::in_course((int) $courseid) as $instanceid) {
                $registers = array_merge($registers, self::registers_on_record($instanceid));
                foreach (self::stays($instanceid) as $stay) {
                    if ($stay->courseid && $stay->courseid !== (int) $courseid) {
                        $counted[$stay->courseid] = true;
                    }
                }
            }
        }
        return array_values(array_filter($courseids, static function ($courseid) use ($counted, $registers, $userid, $DB) {
            if (!isset($counted[(int) $courseid])) {
                return true;
            }
            // A register of another program on the same course is counted nowhere else.
            [$notin, $params] = $DB->get_in_or_equal($registers, SQL_PARAMS_NAMED, 'srw', false);
            return $DB->record_exists_sql(
                "SELECT 1
                   FROM {mhattendance} a
                   JOIN {mhattendance_records} r ON r.instanceid = a.id AND r.userid = :userid
                  WHERE a.course = :course AND a.id $notin",
                $params + ['userid' => $userid, 'course' => $courseid]
            );
        }));
    }

    /**
     * A student's behavior incidents on what a shared register has on record.
     *
     * @param int[] $instanceids Shared registers
     * @param int $userid
     * @param int $courseid Only incidents of this course's classes; 0 for all
     * @return array register id => incidents, oldest first
     */
    public static function incidents(array $instanceids, int $userid, int $courseid = 0): array {
        $out = [];
        $history = $courseid ? self::history($instanceids, $userid) : null;
        // The class of a day says which course an incident belongs to.
        $ofcourse = static function (\stdClass $incident) use ($history, $courseid): bool {
            $day = self::day((int) $incident->sessdate, (int) $incident->createdby);
            $keys = array_keys(array_filter(
                $history->mine,
                static fn($stay) => self::covers($stay->start, $stay->end, $day)
            ));
            // Something happened that day, so they were in one of the classes that had it.
            $key = self::choose($history->mine, $keys, $day, $history->markedin[$day] ?? '', $history->events) ?: reset($keys);
            return $key && $history->mine[$key]->courseid === $courseid;
        };
        foreach ($instanceids as $instanceid) {
            foreach (self::registers_on_record((int) $instanceid) as $registerid) {
                $incidents = api::get_behavior_incidents($registerid, $userid);
                if ($courseid) {
                    $incidents = array_filter($incidents, $ofcourse);
                }
                if ($incidents) {
                    $out[$registerid] = $incidents;
                }
            }
        }
        return $out;
    }

    // What is missing.

    /**
     * The sessions no one has submitted, for the classes of a shared register.
     *
     * @param \stdClass $instance mhattendance row
     * @param bool $includetoday
     * @param int $groupid 0 for every class
     * @param bool $runningonly Leave out classes that are not on the register today
     * @return \stdClass[] As api::get_overdue_sessions(), with groupid
     */
    public static function overdue(
        \stdClass $instance,
        bool $includetoday,
        int $groupid = 0,
        bool $runningonly = false
    ): array {
        global $DB;

        $instanceid = (int) $instance->id;
        $today = schedule_day::today();
        $lastday = $includetoday ? $today : schedule_day::day_before($today);
        $taken = [];
        $marks = $DB->get_recordset_sql(
            "SELECT DISTINCT groupid, sessdate, sessionnumber, takenby
               FROM {mhattendance_records}
              WHERE instanceid = ? AND finalized = 1",
            [$instanceid]
        );
        foreach ($marks as $mark) {
            $day = self::day((int) $mark->sessdate, (int) $mark->takenby);
            $taken[(int) $mark->groupid][$day][(int) $mark->sessionnumber] = true;
        }
        $marks->close();

        $out = [];
        foreach (self::rows($instanceid) as $row) {
            $gid = (int) $row->groupid;
            if (
                ($groupid && $gid !== $groupid)
                    || ($runningonly && !self::covers((int) $row->startdate, (int) $row->enddate, $today))
            ) {
                continue;
            }
            foreach (self::days_of_stay(self::stay_of_row($row)) as $day => $meets) {
                if ($day > $lastday) {
                    break;
                }
                if (!$meets || (int) self::row_on_day($instanceid, $gid, $day)->id !== (int) $row->id) {
                    continue;
                }
                foreach (self::sessions($row) as $session) {
                    if (!isset($taken[$gid][$day][(int) $session->sessionnumber])) {
                        $out[] = (object) [
                            'instanceid' => $instanceid,
                            'name' => $instance->name,
                            'courseid' => $instance->course,
                            'sessdate' => self::page_day($day),
                            'sessionnumber' => $session->sessionnumber,
                            'starttime' => $session->starttime,
                            'endtime' => $session->endtime,
                            'groupid' => $gid,
                        ];
                    }
                }
            }
        }
        return $out;
    }
}
