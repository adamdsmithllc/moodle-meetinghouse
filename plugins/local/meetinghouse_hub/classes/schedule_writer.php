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

namespace local_meetinghouse_hub;

use local_meetinghouse_core\schedule_day;

/**
 * Writes to the weekly schedule, so a teacher leaves and joins a class by the
 * same rules whichever page does it.
 *
 * A schedule row's effectiveto is the midnight of its last day
 * (\local_meetinghouse_core\schedule_day). Ending rows goes through end_rows()
 * from every page that takes a teacher off a class: the Week Board, Manage
 * Schedule's delete and bulk delete, a teacher marked Former, a class ended or
 * its group deleted.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class schedule_writer {
    /**
     * End schedule rows as of a cut date.
     *
     * A row that has not started by the cut never taught anything, so it is
     * removed. A row that has started ends the day before the cut, so the days
     * already taught stay on record; a cut of today makes it end yesterday and
     * read as ended at once. A row already over by the cut is left as it was.
     *
     * With $release, the course teaching role and class group place the rows
     * held open go with them unless another row still needs them
     * (closeout::release()). Rows ended at a later cut are still in force, so
     * release() keeps their access; the nightly task withdraws it once the
     * last day has passed.
     *
     * @param int[] $ids schedule row ids
     * @param int|null $cut midnight of the first day the rows no longer apply;
     *     null, or a day before today, means today: ending never reaches back
     *     into days already taught
     * @param bool $release withdraw the access the rows held open
     * @return array ended, deleted, past (counts); pairs (userid => classid => true);
     *     withdrawn (one line per grant withdrawn)
     */
    public static function end_rows(array $ids, ?int $cut = null, bool $release = true): array {
        global $DB;

        $done = ['ended' => 0, 'deleted' => 0, 'past' => 0, 'pairs' => [], 'withdrawn' => []];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return $done;
        }
        $today = schedule_day::today();
        $cut = $cut === null ? $today : max($today, schedule_day::midnight($cut));
        $lastday = schedule_day::day_before($cut);
        $now = time();
        [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'er');
        foreach ($DB->get_records_select('local_meetinghouse_hub_schedule', "id $insql", $inparams) as $row) {
            if ((int) $row->effectivefrom >= $cut) {
                $DB->delete_records('local_meetinghouse_hub_schedule', ['id' => $row->id]);
                $done['deleted']++;
            } else if (schedule_day::in_force($row->effectiveto === null ? null : (int) $row->effectiveto, $cut)) {
                $DB->update_record('local_meetinghouse_hub_schedule', (object) [
                    'id' => $row->id, 'effectiveto' => $lastday, 'timemodified' => $now,
                ]);
                $done['ended']++;
            } else {
                $done['past']++;
                continue;
            }
            if (!empty($row->classid)) {
                $done['pairs'][(int) $row->userid][(int) $row->classid] = true;
            }
        }
        if ($release) {
            $done['withdrawn'] = self::release_pairs($done['pairs']);
        }
        return $done;
    }

    /**
     * Withdraw the access each teacher's rows on each class held open, where no
     * row of theirs on that class is still in force.
     *
     * @param array $pairs userid => classid => true
     * @return string[] one line per grant withdrawn
     */
    public static function release_pairs(array $pairs): array {
        $withdrawn = [];
        foreach ($pairs as $userid => $classids) {
            foreach (array_keys($classids) as $classid) {
                $withdrawn = array_merge($withdrawn, closeout::release((int) $userid, (int) $classid));
            }
        }
        return $withdrawn;
    }

    /**
     * Rows a teacher holds on another class at a time that meets one of this
     * class's timeslots, on this weekday, in the date range given.
     *
     * Times are compared, not timeslot ids: two shifts can run at the same hour
     * with timeslots of their own, and a teacher cannot be in both rooms.
     *
     * @param \stdClass $class local_meetinghouse_hub_classes row
     * @param int $userid
     * @param int $dow 0 = Sunday
     * @param int $from midnight of the first day
     * @param int|null $to midnight of the last day, null = open-ended
     * @param int[] $ignore schedule rows to leave out (the ones a save is about to end)
     * @param int $same receives how many of the class's timeslots the teacher already holds on this class
     * @return string[] one line per timeslot of the class that meets another class, keyed by timeslot id
     */
    public static function conflicts(
        \stdClass $class,
        int $userid,
        int $dow,
        int $from,
        ?int $to,
        array $ignore = [],
        int &$same = 0
    ): array {
        global $DB;

        $same = 0;
        $out = [];
        $params = ['userid' => $userid, 'dow' => $dow, 'newto' => $to ?? PHP_INT_MAX];
        [$livesql, $liveparams] = schedule_day::live_sql('s.effectiveto', $from, 'newfrom');
        $params += $liveparams;
        $ignoresql = '';
        $ignore = array_values(array_filter(array_map('intval', $ignore)));
        if ($ignore) {
            [$insql, $inparams] = $DB->get_in_or_equal($ignore, SQL_PARAMS_NAMED, 'ign', false);
            $ignoresql = " AND s.id $insql";
            $params += $inparams;
        }
        $held = $DB->get_records_sql(
            "SELECT s.id, s.classid, s.timeslotid, ts.starttime, ts.endtime,
                    co.shortname AS courseshortname, g.name AS groupname
               FROM {local_meetinghouse_hub_schedule} s
               JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = s.timeslotid
          LEFT JOIN {local_meetinghouse_hub_classes} c ON c.id = s.classid
          LEFT JOIN {course} co ON co.id = c.courseid
          LEFT JOIN {groups} g ON g.id = c.groupid
              WHERE s.userid = :userid AND s.dayofweek = :dow
                AND s.effectivefrom <= :newto AND $livesql $ignoresql",
            $params
        );
        $days = work_week::all_days();
        foreach (self::shift_slots((int) $class->shiftid) as $ts) {
            foreach ($held as $h) {
                if ((int) $h->classid === (int) $class->id) {
                    if ((int) $h->timeslotid === (int) $ts->id) {
                        $same++;
                    }
                    continue;
                }
                if (!self::times_meet($ts->starttime, $ts->endtime, $h->starttime, $h->endtime)) {
                    continue;
                }
                $parts = array_filter([
                    $h->courseshortname !== null ? format_string($h->courseshortname) : '',
                    $h->groupname !== null ? format_string($h->groupname) : '',
                ]);
                $out[(int) $ts->id] = get_string('sched_conflict', 'local_meetinghouse_hub', (object) [
                    'day' => $days[$dow] ?? '',
                    'slot' => format_string($ts->name),
                    'class' => $parts ? implode(' - ', $parts)
                        : get_string('sched_classnumber', 'local_meetinghouse_hub', (int) $h->classid),
                ]);
                break;
            }
        }
        return $out;
    }

    /**
     * Whether two times of day overlap ('HH:MM' strings, as the timeslots store them).
     *
     * @param string $start1
     * @param string $end1
     * @param string $start2
     * @param string $end2
     * @return bool
     */
    public static function times_meet(string $start1, string $end1, string $start2, string $end2): bool {
        return $start1 < $end2 && $start2 < $end1;
    }

    /**
     * Put a teacher on every timeslot of a class's shift on one weekday.
     *
     * A timeslot the teacher already holds on this class is skipped; one that
     * meets another class of theirs is returned as a conflict and not written.
     * Other rows are read as of the first date on or after $from that falls on
     * the weekday, the first day the new rows teach. Access opens first, and
     * only when a row is to be written.
     *
     * @param \stdClass $class local_meetinghouse_hub_classes row
     * @param int $userid
     * @param int $dow 0 = Sunday
     * @param int $from midnight of the first day
     * @param int|null $to midnight of the last day, null = open-ended
     * @param int|array $iscore 1 counts toward contracted hours; or timeslot id => flag, 1 for a slot not named
     * @param string[] $conflicts receives one line per timeslot held on another class
     * @return int rows added
     */
    public static function assign(
        \stdClass $class,
        int $userid,
        int $dow,
        int $from,
        ?int $to,
        int|array $iscore,
        array &$conflicts = []
    ): int {
        global $DB;

        $same = 0;
        $first = self::first_on_or_after($from, $dow);
        $conflicts = self::conflicts($class, $userid, $dow, $first, $to, [], $same);
        $towrite = [];
        foreach (self::shift_slots((int) $class->shiftid) as $ts) {
            if (isset($conflicts[(int) $ts->id]) || self::holds_slot($class, $userid, $dow, (int) $ts->id, $first, $to)) {
                continue;
            }
            $towrite[] = $ts;
        }
        $conflicts = array_values($conflicts);
        if (!$towrite) {
            return 0;
        }
        self::open_access($class, $userid);

        $building = null;
        if ($class->buildingid) {
            $building = $DB->get_field('local_meetinghouse_hub_buildings', 'name', ['id' => $class->buildingid]) ?: null;
        }
        $classroom = null;
        $floor = null;
        if ($class->roomid) {
            $room = $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $class->roomid]);
            if ($room) {
                $classroom = $room->name;
                $floor = $room->floor ?: null;
            }
        }
        $now = time();
        foreach ($towrite as $ts) {
            $DB->insert_record('local_meetinghouse_hub_schedule', (object) [
                'userid' => $userid,
                'timeslotid' => $ts->id,
                'dayofweek' => $dow,
                'courseid' => $class->courseid,
                'groupid' => $class->groupid,
                'building' => $building,
                'floor' => $floor,
                'classroom' => $classroom,
                'campusid' => $class->campusid,
                'buildingid' => $class->buildingid,
                'roomid' => $class->roomid,
                'classid' => $class->id,
                'effectivefrom' => $from,
                'effectiveto' => $to,
                'iscore' => (is_array($iscore) ? ($iscore[(int) $ts->id] ?? 1) : $iscore) ? 1 : 0,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        transcript_link::class_changed((int) $class->groupid);
        return count($towrite);
    }

    /**
     * Whether the teacher can be given this class: enrolled already, or the
     * course has an enabled manual enrolment method to enrol them through.
     *
     * @param \stdClass $class
     * @param int $userid
     * @return bool
     */
    public static function can_enrol(\stdClass $class, int $userid): bool {
        $context = \context_course::instance((int) $class->courseid, IGNORE_MISSING);
        if (!$context) {
            return false;
        }
        return is_enrolled($context, $userid) || self::manual_instance((int) $class->courseid) !== null;
    }

    /**
     * Enrol, give the teaching role, and put in the class group, whichever is missing.
     *
     * A teacher still enrolled after closeout took their role gets it back, and
     * a place in the group held only as someone's cover (tagged with the
     * coverage component) becomes the teacher's own, so the nightly coverage
     * cleanup cannot take away a class the teacher now holds. The group place
     * is read from groups_members itself: groups_is_member() answers by the
     * viewer's group visibility.
     *
     * @param \stdClass $class
     * @param int $userid
     * @return void
     * @throws \moodle_exception when no teaching role resolves or the course cannot enrol the teacher
     */
    public static function open_access(\stdClass $class, int $userid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');

        $roleid = teaching_role::resolve();
        if (!$roleid) {
            throw new \moodle_exception('teachingrolemissing', 'local_meetinghouse_hub', '', teaching_role::DEFAULT_SHORTNAME);
        }
        $context = \context_course::instance((int) $class->courseid);
        if (!is_enrolled($context, $userid)) {
            $instance = self::manual_instance((int) $class->courseid);
            if (!$instance) {
                throw new \moodle_exception(
                    'assign_noenrolmethod',
                    'local_meetinghouse_hub',
                    '',
                    format_string((string) $DB->get_field('course', 'shortname', ['id' => $class->courseid]))
                );
            }
            enrol_get_plugin('manual')->enrol_user($instance, $userid, $roleid);
        }
        // The plain course-level grant is the one closeout withdraws; a role
        // inherited from a category, or a coverage grant, is not it.
        if (
            !$DB->record_exists('role_assignments', [
                'roleid' => $roleid, 'userid' => $userid, 'contextid' => $context->id, 'component' => '', 'itemid' => 0,
            ])
        ) {
            role_assign($roleid, $userid, $context->id);
        }
        $place = $DB->get_record('groups_members', ['groupid' => $class->groupid, 'userid' => $userid]);
        if (!$place) {
            groups_add_member((int) $class->groupid, $userid);
        } else if ($place->component === coverage::COMPONENT) {
            $DB->update_record('groups_members', (object) ['id' => $place->id, 'component' => '', 'itemid' => 0]);
        }
    }

    /**
     * The course's enabled manual enrolment instance, or null.
     *
     * @param int $courseid
     * @return \stdClass|null
     */
    private static function manual_instance(int $courseid): ?\stdClass {
        if (!enrol_get_plugin('manual')) {
            return null;
        }
        foreach (enrol_get_instances($courseid, true) as $instance) {
            if ($instance->enrol === 'manual') {
                return $instance;
            }
        }
        return null;
    }

    /**
     * The timeslots of a shift, in their order.
     *
     * @param int $shiftid
     * @return \stdClass[] keyed by id
     */
    public static function shift_slots(int $shiftid): array {
        global $DB;
        return $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $shiftid], 'sortorder ASC, id ASC');
    }

    /**
     * Whether the teacher already holds this timeslot on this class in the range.
     *
     * @param \stdClass $class
     * @param int $userid
     * @param int $dow
     * @param int $slotid
     * @param int $from
     * @param int|null $to
     * @return bool
     */
    private static function holds_slot(\stdClass $class, int $userid, int $dow, int $slotid, int $from, ?int $to): bool {
        global $DB;
        [$livesql, $params] = schedule_day::live_sql('effectiveto', $from, 'newfrom');
        return $DB->record_exists_select(
            'local_meetinghouse_hub_schedule',
            "userid = :uid AND classid = :cid AND timeslotid = :slot AND dayofweek = :dow
             AND effectivefrom <= :newto AND $livesql",
            ['uid' => $userid, 'cid' => $class->id, 'slot' => $slotid, 'dow' => $dow, 'newto' => $to ?? PHP_INT_MAX] + $params
        );
    }

    /**
     * The first date on or after a day that falls on a weekday.
     *
     * @param int $from midnight
     * @param int $dow 0 = Sunday
     * @return int midnight
     */
    public static function first_on_or_after(int $from, int $dow): int {
        $delta = ($dow - (int) date('w', $from) + 7) % 7;
        return $delta ? schedule_day::midnight(strtotime('+' . $delta . ' days', $from)) : $from;
    }

    /**
     * What the Week Board shows for each class and weekday from a date.
     *
     * The rows counted are the class's rows on that weekday still in force on
     * the first such weekday on or after the date. A cell is simple when one
     * teacher holds the whole shift with one end date and has started by then,
     * empty when nobody holds any of it, and mixed otherwise (two teachers,
     * part of the shift, a change already planned, rows ending on different
     * days). A cell whose first day falls after the class's last day is
     * ended, whatever it holds. Only simple and empty cells can be changed on
     * the board.
     *
     * @param \stdClass[] $classes local_meetinghouse_hub_classes rows keyed by id
     * @param int $from midnight
     * @param int[] $days weekday numbers
     * @return array [classid][dow] => object state, userid, rows, iscore (timeslot id => flag), until,
     *     first (the first day the cell applies), classend (the class's last day, or null)
     */
    public static function cells(array $classes, int $from, array $days): array {
        global $DB;

        $out = [];
        if (!$classes) {
            return $out;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', array_keys($classes)), SQL_PARAMS_NAMED, 'cl');
        [$livesql, $liveparams] = schedule_day::live_sql('effectiveto', $from, 'boardfrom');
        $rows = $DB->get_records_select(
            'local_meetinghouse_hub_schedule',
            "classid $insql AND $livesql",
            $params + $liveparams,
            'dayofweek ASC, timeslotid ASC, effectivefrom ASC, id ASC'
        );
        $byclassday = [];
        foreach ($rows as $r) {
            $byclassday[(int) $r->classid][(int) $r->dayofweek][] = $r;
        }
        foreach ($classes as $cid => $class) {
            $slotids = array_map('intval', array_keys(self::shift_slots((int) $class->shiftid)));
            sort($slotids);
            $classend = empty($class->enddate) ? null : schedule_day::midnight((int) $class->enddate);
            foreach ($days as $dow) {
                $first = self::first_on_or_after($from, (int) $dow);
                $list = array_values(array_filter(
                    $byclassday[(int) $cid][(int) $dow] ?? [],
                    fn($r) => schedule_day::in_force($r->effectiveto === null ? null : (int) $r->effectiveto, $first)
                ));
                $cell = (object) ['state' => 'empty', 'userid' => 0, 'rows' => $list,
                    'iscore' => array_fill_keys($slotids, 1), 'until' => null, 'first' => $first, 'classend' => $classend];
                if ($classend !== null && $first > $classend) {
                    $cell->state = 'ended';
                } else if ($list) {
                    $users = array_unique(array_map(fn($r) => (int) $r->userid, $list));
                    $held = array_map(fn($r) => (int) $r->timeslotid, $list);
                    sort($held);
                    $ends = array_unique(array_map(
                        fn($r) => empty($r->effectiveto) ? 'open' : (int) $r->effectiveto,
                        $list
                    ));
                    $started = true;
                    foreach ($list as $r) {
                        if ((int) $r->effectivefrom > $first) {
                            $started = false;
                        }
                    }
                    if (count($users) === 1 && $held === $slotids && count($ends) === 1 && $started) {
                        $cell->state = 'simple';
                        $cell->userid = reset($users);
                        $end = reset($ends);
                        $cell->until = $end === 'open' ? null : $end;
                        // Each slot keeps its own flag, so a slot paid as overtime stays overtime.
                        foreach ($list as $r) {
                            $cell->iscore[(int) $r->timeslotid] = (int) $r->iscore;
                        }
                    } else {
                        $cell->state = 'mixed';
                    }
                }
                $out[(int) $cid][(int) $dow] = $cell;
            }
        }
        return $out;
    }
}
