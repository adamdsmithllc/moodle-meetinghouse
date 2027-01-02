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
 * A hub class and the attendance register it runs on.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

use local_meetinghouse_core\schedule_day;
use mod_mhattendance\shared_register;

/**
 * A hub class and the attendance register it runs on.
 *
 * The register carries its own dates, cohort and sessions, so every change to
 * the class has to reach it: attendance totals, audits and the nightly
 * transcript all read the register, not the class.
 *
 * A class of a program whose transcript course is laid out by class keeps its
 * attendance on the one register there instead. That register is shared: each
 * class has its own days and times on it (\mod_mhattendance\shared_register),
 * and a change to one class reaches those alone.
 */
class class_register {
    /**
     * The register of a class group, created when the group has none and
     * brought up to date with the class when it does. Where the program's
     * transcript course has a group for the class, that is the shared register.
     *
     * @param \stdClass $class The class being created: id, courseid, groupid, shiftid, startdate, enddate, status
     * @return int|null Register id, or null when it could not be made
     */
    public static function ensure(\stdClass $class): ?int {
        $registerid = self::find_or_make($class);
        if ($registerid) {
            self::bring_holidays((int) $class->groupid, (int) $class->startdate);
        }
        return $registerid;
    }

    /**
     * Put the holidays already entered for the class's program or school on its register.
     *
     * @param int $classgroupid
     * @param int $from First day there
     */
    private static function bring_holidays(int $classgroupid, int $from): void {
        $holidays = '\\block_meetinghouse_admin\\local\\holidays';
        if (class_exists($holidays)) {
            $holidays::reach_class($classgroupid, $from);
        }
    }

    /**
     * Name the program of the registers that were made before their class had students, and bring its holidays.
     *
     * Without a student nothing says whose class it is, so its register has no cohort and no entry reached it. That is
     * put right once for each register, when its cohort is known: what a person changes on the calendar later stays.
     *
     * @return string[] Names of the classes that got their program now
     */
    public static function name_programs(): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return [];
        }
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.groupid, g.name, MIN(cl.startdate) AS startdate
               FROM {mhattendance} a
               JOIN {local_meetinghouse_hub_classes} cl ON cl.attendanceid = a.id AND cl.groupid = a.groupid
               JOIN {groups} g ON g.id = a.groupid
              WHERE cl.status = 'active' AND (a.cohortid IS NULL OR a.cohortid = 0)
           GROUP BY a.id, a.groupid, g.name"
        );
        $done = [];
        foreach ($rows as $row) {
            $cohortid = self::cohort_for_group((int) $row->groupid);
            if ($cohortid) {
                $DB->set_field('mhattendance', 'cohortid', $cohortid, ['id' => $row->id]);
                self::bring_holidays((int) $row->groupid, (int) $row->startdate);
                $done[] = $row->name;
            }
        }
        return $done;
    }

    /**
     * ensure() without the holidays.
     *
     * @param \stdClass $class
     * @return int|null
     */
    private static function find_or_make(\stdClass $class): ?int {
        global $DB, $CFG;

        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return null;
        }
        // One register per (course, group), not per course.
        $existing = $DB->get_record_select(
            'mhattendance',
            'course = :course AND groupid = :groupid',
            ['course' => $class->courseid, 'groupid' => $class->groupid],
            '*',
            IGNORE_MULTIPLE
        );
        $target = self::shared_target((int) $class->groupid);
        // A second shift of a class still on its own register stays with the first.
        if ($target && !($existing && self::shared_with_other_class((int) $existing->id, (int) ($class->id ?? 0)))) {
            // A class not saved yet has no id to keep its days under; join_program() gives it its days.
            if (!empty($class->id)) {
                self::join_shared($class, $target);
            }
            return $target->registerid;
        }
        if ($existing) {
            self::sync($class, (int) $existing->id, true);
            return (int) $existing->id;
        }
        // The program is laid out and has no group for this class yet. The run that makes the group gives the class
        // its days on the program's register (join_program()).
        if ($registerid = self::program_register((int) $class->groupid)) {
            return $registerid;
        }

        try {
            require_once($CFG->dirroot . '/course/lib.php');
            require_once($CFG->dirroot . '/course/modlib.php');
            $module = $DB->get_record('modules', ['name' => 'mhattendance']);
            if (!$module) {
                return null;
            }
            $group = $DB->get_record('groups', ['id' => $class->groupid], '*', MUST_EXIST);
            $timeslots = $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $class->shiftid], 'sortorder ASC');
            $now = time();

            // New registers start with the suite's teaching week; the
            // activity's own settings change it for one class.
            $att = new \stdClass();
            $att->course = $class->courseid;
            $att->name = get_string(
                'register_name',
                'local_meetinghouse_hub',
                format_string($group->name, true, ['context' => \context_course::instance($class->courseid)])
            );
            $att->intro = '';
            $att->introformat = FORMAT_HTML;
            $att->cohortid = self::cohort_for_group((int) $class->groupid);
            $att->groupid = $class->groupid;
            $att->startdate = $class->startdate;
            $att->enddate = (int) $class->enddate;
            $att->sessions_per_day = max(1, count($timeslots));
            $att->days_of_week = \local_meetinghouse_core\teaching_week::csv();
            $att->grade = 100;
            $att->timecreated = $now;
            $att->timemodified = $now;
            $att->id = $DB->insert_record('mhattendance', $att);
            self::write_sessions((int) $att->id, $timeslots);

            // The course_modules.section field holds a course_sections id, not a section
            // number. Moodle's own two steps write the id and the section
            // sequence together, so modinfo never finds the register pointing
            // at a section that does not exist.
            $cm = new \stdClass();
            $cm->course = $class->courseid;
            $cm->module = $module->id;
            $cm->instance = $att->id;
            $cm->section = 0;
            $cm->visible = 1;
            $cm->groupmode = 1;
            $cmid = add_course_module($cm);
            course_add_cm_to_section($class->courseid, $cmid, 0);
            \context_module::instance($cmid);

            return (int) $att->id;
        } catch (\Throwable $e) {
            debugging('Failed to create attendance: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Bring a register in line with its class. An ended class closes the
     * register on the day it really stopped; one with no end date stays open.
     *
     * @param \stdClass $class
     * @param int $registerid
     * @param bool $resetshift The class moved to this shift: its sessions become the register's
     */
    public static function sync(\stdClass $class, int $registerid, bool $resetshift = false): void {
        global $DB, $CFG;

        // The hub does not depend on the attendance module, so a site without it has no register to sync.
        $lib = $CFG->dirroot . '/mod/mhattendance/lib.php';
        if (!$DB->get_manager()->table_exists('mhattendance') || !is_readable($lib)) {
            return;
        }
        if (shared_register::is_shared($registerid)) {
            self::sync_shared($class, $registerid, $resetshift);
            return;
        }
        $att = $DB->get_record('mhattendance', ['id' => $registerid]);
        if (
            !$att || self::is_programs($att, $class)
                || self::shared_with_other_class($registerid, (int) ($class->id ?? 0))
        ) {
            return;
        }
        $end = self::last_day($class, (int) $att->enddate);
        $att->startdate = (int) $class->startdate;
        $att->enddate = $end;
        if ($resetshift) {
            $timeslots = $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $class->shiftid], 'sortorder ASC');
            $att->sessions_per_day = max(1, count($timeslots));
            self::write_sessions($registerid, $timeslots);
            $att->cohortid = self::cohort_for_group((int) $class->groupid) ?: $att->cohortid;
        }
        $att->timemodified = time();
        $DB->update_record('mhattendance', $att);

        // Possible sessions changed, so every stored attendance grade did.
        require_once($lib);
        mhattendance_update_grades($att);
    }

    /**
     * After a class is deleted: a register with no marks goes with it; one with
     * marks stays as the record and stops running.
     *
     * @param \stdClass $class The deleted class row
     */
    public static function class_deleted(\stdClass $class): void {
        global $DB, $CFG;

        $registerid = (int) $class->attendanceid;
        if ($registerid && self::is_on_shared($registerid)) {
            foreach (self::rows_of($class, $registerid) as $row) {
                if (shared_register::has_marks($row)) {
                    $class->status = 'ended';
                    self::sync_shared($class, $registerid);
                    continue;
                }
                shared_register::remove($row);
                if ($row->previousid && $row->startdate > schedule_day::today()) {
                    // It had not come over yet: what it leaves is the register it still ran on.
                    $class->attendanceid = $row->previousid;
                    self::class_deleted($class);
                }
            }
            return;
        }
        if (
            !$registerid || !$DB->get_manager()->table_exists('mhattendance_records')
                || self::shared_with_other_class($registerid, (int) $class->id)
        ) {
            return;
        }
        $att = $DB->get_record('mhattendance', ['id' => $registerid]);
        if (!$att || self::is_programs($att, $class)) {
            return;
        }
        if ($DB->record_exists('mhattendance_records', ['instanceid' => $registerid])) {
            $class->status = 'ended';
            self::sync($class, $registerid);
            return;
        }
        $cm = get_coursemodule_from_instance('mhattendance', $registerid);
        if ($cm) {
            require_once($CFG->dirroot . '/course/lib.php');
            course_delete_module((int) $cm->id);
        }
    }

    // The shared register of a program.

    /**
     * Whether a class's register is the one of its program: it stands in the transcript course, and not in the
     * course the class studies in. No class writes its own dates or times into that one.
     *
     * @param \stdClass $register mhattendance row
     * @param \stdClass $class
     * @return bool
     */
    private static function is_programs(\stdClass $register, \stdClass $class): bool {
        return empty($register->groupid) && (int) $register->course !== (int) $class->courseid;
    }

    /**
     * The register of the program a class group belongs to, where that program is laid out by class.
     *
     * @param int $classgroupid
     * @return int 0 when there is none, or the group has no students yet to tell its program by
     */
    private static function program_register(int $classgroupid): int {
        $courses = '\\local_meetinghouse_transcript\\transcript_course';
        $cohortid = class_exists($courses) ? self::cohort_for_group($classgroupid) : null;
        return $cohortid ? $courses::register_id($cohortid) : 0;
    }

    /**
     * Where a class keeps its attendance, for the plan of its program's transcript course.
     *
     * @param int $classgroupid
     * @return string none (no running class of the hub), shared (the program's register), own (a register of its
     *     own) or open (neither: it is to have its days on the program's)
     */
    public static function standing(int $classgroupid): string {
        global $DB;
        $running = $DB->record_exists('local_meetinghouse_hub_classes', ['groupid' => $classgroupid, 'status' => 'active']);
        if (!$running || !class_exists(shared_register::class)) {
            return 'none';
        }
        if (self::off_program($classgroupid) === []) {
            return 'shared';
        }
        return $DB->record_exists('mhattendance', ['groupid' => $classgroupid]) ? 'own' : 'open';
    }

    /**
     * The running classes of a group that have no days on a program's register.
     *
     * @param int $classgroupid
     * @return \stdClass[] by class id
     */
    private static function off_program(int $classgroupid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT cl.*
               FROM {local_meetinghouse_hub_classes} cl
              WHERE cl.groupid = ? AND cl.status = 'active'
                AND NOT EXISTS (SELECT 1 FROM {mhattendance_classes} rc WHERE rc.classid = cl.id)
           ORDER BY cl.id",
            [$classgroupid]
        );
    }

    /**
     * Give a class its days on the register of its program, once the transcript course has a group for it.
     *
     * That is for a class without a register of its own, and for one made since the program was laid out whose
     * own register nobody has marked yet: the page that made it could not tell its program, having no students.
     * A class that has been marked on its own stays there until a person switches it (switch_to_shared()).
     *
     * @param int $classgroupid
     * @return bool Whether it has its days there now because of this call
     */
    public static function join_program(int $classgroupid): bool {
        global $DB;

        $target = self::shared_target($classgroupid);
        if (!$target) {
            return false;
        }
        shared_register::regroup($target->registerid, $classgroupid, $target->groupid);
        $classes = self::off_program($classgroupid);
        if (!$classes) {
            return false;
        }
        $own = $DB->get_record('mhattendance', ['groupid' => $classgroupid], '*', IGNORE_MULTIPLE);
        if ($own) {
            $laidout = (int) $DB->get_field(
                'local_meetinghouse_transcript_courses',
                'timecreated',
                ['courseid' => $target->courseid]
            );
            $first = min(array_map('intval', array_column($classes, 'startdate')));
            return $laidout && $own->timecreated >= $laidout
                && !$DB->record_exists('mhattendance_records', ['instanceid' => $own->id])
                && self::switch_to_shared($classgroupid, $first)->done;
        }
        foreach ($classes as $class) {
            self::join_shared($class, $target);
            $DB->set_field('local_meetinghouse_hub_classes', 'attendanceid', $target->registerid, ['id' => $class->id]);
            // Marks it has there already, from before any class had its own days, are this class's.
            $DB->execute(
                "UPDATE {mhattendance_records}
                    SET groupid = :groupid
                  WHERE instanceid = :instanceid AND groupid = 0 AND sessdate >= :start AND sessdate <= :end
                    AND userid IN (SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :classgroupid)",
                ['groupid' => $target->groupid, 'instanceid' => $target->registerid, 'start' => (int) $class->startdate,
                    'end' => (int) $class->enddate ?: time(), 'classgroupid' => $classgroupid]
            );
        }
        self::bring_holidays($classgroupid, (int) min(array_column($classes, 'startdate')));
        roster::reset_cache();
        return true;
    }

    /**
     * Whether a register is one that several classes share.
     *
     * @param int $registerid
     * @return bool
     */
    public static function is_on_shared(int $registerid): bool {
        return class_exists(shared_register::class) && shared_register::is_shared($registerid);
    }

    /**
     * The shared register a class belongs on: the one of its program's transcript course, where the class has
     * a group there.
     *
     * @param int $classgroupid
     * @return \stdClass|null registerid, groupid and courseid of the transcript course
     */
    private static function shared_target(int $classgroupid): ?\stdClass {
        global $DB;
        $links = '\\local_meetinghouse_transcript\\transcript_course';
        if (!class_exists($links) || !class_exists(shared_register::class)) {
            return null;
        }
        $groupid = $links::group_for_class($classgroupid);
        $courseid = $groupid ? (int) $DB->get_field('groups', 'courseid', ['id' => $groupid]) : 0;
        if (!$courseid) {
            return null;
        }
        $registerid = (int) $DB->get_field_sql(
            "SELECT MIN(a.id)
               FROM {mhattendance} a
               JOIN {course_modules} cm ON cm.instance = a.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
              WHERE a.course = ? AND (a.groupid IS NULL OR a.groupid = 0)",
            [$courseid]
        );
        return $registerid ? (object) ['registerid' => $registerid, 'groupid' => $groupid, 'courseid' => $courseid] : null;
    }

    /**
     * Put a class on the shared register from its first day there.
     *
     * @param \stdClass $class
     * @param \stdClass $target From shared_target()
     * @param int $switchday The day it comes here after having run elsewhere, 0 when it starts here
     * @param \stdClass|null $old The register it had, whose days and times come along
     */
    private static function join_shared(
        \stdClass $class,
        \stdClass $target,
        int $switchday = 0,
        ?\stdClass $old = null
    ): void {
        global $DB;
        $times = self::shift_times((int) $class->shiftid);
        if ($old) {
            $sessions = $DB->get_records(
                'mhattendance_sessions',
                ['instanceid' => $old->id, 'regclassid' => 0],
                'sessionnumber'
            );
            $times = array_map(static fn($s) => [$s->starttime, $s->endtime], array_values($sessions));
        }
        shared_register::save((object) [
            'instanceid' => $target->registerid,
            'groupid' => $target->groupid,
            'classgroupid' => (int) $class->groupid,
            'classid' => (int) ($class->id ?? 0),
            'startdate' => max((int) $class->startdate, $switchday),
            'enddate' => self::last_day($class),
            'sessions_per_day' => $old ? (int) $old->sessions_per_day : max(1, count($times)),
            'days_of_week' => $old ? $old->days_of_week : \local_meetinghouse_core\teaching_week::csv(),
            'switchdate' => $switchday,
            'previousid' => $old && $switchday ? (int) $old->id : 0,
        ], $times);
    }

    /**
     * Bring a class's days on the shared register in line with the class, and the end of the register it
     * came from. No other class's days change.
     *
     * @param \stdClass $class
     * @param int $registerid
     * @param bool $resetshift The class moved to this shift: its sessions become the class's here
     */
    private static function sync_shared(\stdClass $class, int $registerid, bool $resetshift = false): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');

        foreach (self::rows_of($class, $registerid) as $row) {
            $update = (object) ['id' => $row->id, 'instanceid' => $row->instanceid,
                'startdate' => max((int) $class->startdate, (int) $row->switchdate),
                'enddate' => self::last_day($class, (int) $row->enddate)];
            $times = null;
            if ($resetshift) {
                $times = self::shift_times((int) $class->shiftid);
                $update->sessions_per_day = max(1, count($times));
            }
            shared_register::save($update, $times);

            $old = (int) $row->previousid ? $DB->get_record('mhattendance', ['id' => $row->previousid]) : null;
            $alone = $old && $DB->count_records('mhattendance_classes', ['previousid' => $old->id]) === 1;
            if ($alone) {
                $lastday = schedule_day::day_before((int) $row->switchdate);
                $old->startdate = (int) $class->startdate;
                $old->enddate = $update->enddate ? min($lastday, $update->enddate) : $lastday;
                $old->timemodified = time();
                $DB->update_record('mhattendance', $old);
                \mod_mhattendance\api::forget_instance((int) $old->id);
                mhattendance_update_grades($old);
            }
        }
        mhattendance_update_grades($DB->get_record('mhattendance', ['id' => $registerid], '*', MUST_EXIST));
    }

    /**
     * The days a class has on a shared register.
     *
     * @param \stdClass $class
     * @param int $registerid
     * @return \stdClass[] mhattendance_classes rows
     */
    private static function rows_of(\stdClass $class, int $registerid): array {
        $classid = (int) ($class->id ?? 0);
        return $classid ? array_filter(
            shared_register::rows($registerid),
            static fn($row) => (int) $row->classid === $classid
        ) : [];
    }

    /**
     * What putting a class on its program's shared register from a day would do. Writes nothing.
     *
     * The register the class has ends the day before. Its marks stay on it and keep counting. So the day
     * cannot be one already marked there, or earlier: it would be expected twice.
     *
     * @param int $classgroupid The class group in the course the class studies in
     * @param int $day Any time on the first day on the shared register
     * @return \stdClass ok; reason ('' or noclass, notlaidout, noregister, already, marked, afterend) and message,
     *     a sentence for the page; classids; day; lastday (the last day on the old register, 0 when it never ran);
     *     earliest (the first day possible, 0 for any); oldregisterid (0 for none); registerid, groupid and courseid
     *     of the shared register; marks (how many stay on the old register)
     */
    public static function switch_plan(int $classgroupid, int $day): \stdClass {
        global $DB;

        $plan = (object) ['ok' => false, 'reason' => '', 'message' => '', 'classgroupid' => $classgroupid, 'classids' => [],
            'day' => schedule_day::midnight($day), 'lastday' => 0, 'earliest' => 0, 'oldregisterid' => 0, 'registerid' => 0,
            'groupid' => 0, 'courseid' => 0, 'marks' => 0];
        $refuse = static function (string $reason, $a = null) use ($plan): \stdClass {
            $plan->reason = $reason;
            $plan->message = get_string('switch_' . $reason, 'local_meetinghouse_hub', $a);
            return $plan;
        };
        $format = static fn(int $when): string
            => schedule_day::format($when, get_string('strftimedaydate', 'langconfig'));

        $classes = $DB->get_records(
            'local_meetinghouse_hub_classes',
            ['groupid' => $classgroupid, 'status' => 'active'],
            'id'
        );
        if ($classgroupid <= 0 || !$classes) {
            return $refuse('noclass');
        }
        $plan->classids = array_map('intval', array_keys($classes));
        $links = '\\local_meetinghouse_transcript\\transcript_course';
        $plan->groupid = class_exists($links) ? $links::group_for_class($classgroupid) : 0;
        if (!$plan->groupid) {
            return $refuse('notlaidout');
        }
        $target = self::shared_target($classgroupid);
        if (!$target) {
            return $refuse('noregister');
        }
        $plan->registerid = $target->registerid;
        $plan->courseid = $target->courseid;
        $classes = self::off_program($classgroupid);
        if (!$classes) {
            return $refuse('already');
        }
        $plan->classids = array_map('intval', array_keys($classes));

        $first = min(array_map(static fn($class) => schedule_day::midnight((int) $class->startdate), $classes));
        $plan->day = max($plan->day, $first);
        $ends = array_map(static fn($class) => (int) $class->enddate, $classes);
        if (!in_array(0, $ends, true) && $plan->day > schedule_day::midnight(max($ends))) {
            return $refuse('afterend', $format(max($ends)));
        }
        $old = self::own_register($classes);
        if ($old) {
            $plan->oldregisterid = (int) $old->id;
            $plan->lastday = $plan->day > $first ? schedule_day::day_before($plan->day) : 0;
            $plan->marks = $DB->count_records('mhattendance_records', ['instanceid' => $old->id]);
            $last = self::last_marked_day((int) $old->id);
            if ($last) {
                $plan->earliest = schedule_day::plus_days($last, 1);
                if ($plan->day < $plan->earliest) {
                    return $refuse('marked', (object) ['last' => $format($last), 'earliest' => $format($plan->earliest)]);
                }
            }
        }
        $plan->ok = true;
        $a = (object) ['day' => $format($plan->day), 'lastday' => $plan->lastday ? $format($plan->lastday) : '',
            'marks' => $plan->marks];
        $plan->message = get_string($plan->lastday ? 'switch_ready' : 'switch_readynew', 'local_meetinghouse_hub', $a);
        return $plan;
    }

    /**
     * The last day somebody was marked on a register.
     *
     * @param int $registerid
     * @return int A midnight of the site, 0 for an unmarked register
     */
    private static function last_marked_day(int $registerid): int {
        global $DB;
        $last = 0;
        $marks = $DB->get_recordset_sql(
            "SELECT DISTINCT sessdate, takenby FROM {mhattendance_records} WHERE instanceid = ?",
            [$registerid]
        );
        foreach ($marks as $mark) {
            $last = max($last, shared_register::day((int) $mark->sessdate, (int) $mark->takenby));
        }
        $marks->close();
        return $last;
    }

    /**
     * The first day a class could be on its program's register: the day after the last one marked on its own.
     *
     * @param int $classgroupid
     * @return int A midnight of the site, 0 for any day
     */
    public static function first_free_day(int $classgroupid): int {
        global $DB;
        $own = $DB->get_field('mhattendance', 'id', ['groupid' => $classgroupid], IGNORE_MULTIPLE);
        $last = $own ? self::last_marked_day((int) $own) : 0;
        return $last ? schedule_day::plus_days($last, 1) : 0;
    }

    /**
     * Put a class on its program's shared register from a day, as switch_plan() says it. Nothing is deleted.
     *
     * @param int $classgroupid
     * @param int $day
     * @return \stdClass The plan, with done true when it was carried out
     */
    public static function switch_to_shared(int $classgroupid, int $day): \stdClass {
        global $DB, $CFG;

        $plan = self::switch_plan($classgroupid, $day);
        $plan->done = false;
        if (!$plan->ok) {
            return $plan;
        }
        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
        $transaction = $DB->start_delegated_transaction();
        $classes = $DB->get_records_list('local_meetinghouse_hub_classes', 'id', $plan->classids, 'id');
        $old = $plan->oldregisterid ? $DB->get_record('mhattendance', ['id' => $plan->oldregisterid], '*', MUST_EXIST) : null;
        $target = (object) ['registerid' => $plan->registerid, 'groupid' => $plan->groupid, 'courseid' => $plan->courseid];
        $now = time();
        foreach ($classes as $class) {
            $from = $old && (int) $class->attendanceid === (int) $old->id ? $old : null;
            // From its first day there is nothing before the switch, and the class's own start date decides.
            $switchday = $plan->day > schedule_day::midnight((int) $class->startdate) ? $plan->day : 0;
            self::join_shared($class, $target, $switchday, $from);
            $DB->update_record('local_meetinghouse_hub_classes', (object) [
                'id' => $class->id, 'attendanceid' => $plan->registerid, 'timemodified' => $now,
            ]);
        }
        if ($old) {
            $lastday = schedule_day::day_before($plan->day);
            $old->enddate = $old->enddate > 0 ? min((int) $old->enddate, $lastday) : $lastday;
            $old->timemodified = $now;
            $DB->update_record('mhattendance', $old);
            \mod_mhattendance\api::forget_instance((int) $old->id);
        }
        $transaction->allow_commit();

        self::bring_holidays($classgroupid, $plan->day);
        if ($old) {
            if ($old->enddate < schedule_day::today()) {
                // The nightly run submits drafts on registers that run, and this one is over now.
                \mod_mhattendance\api::submit_drafts($now, (int) $old->id);
            }
            mhattendance_update_grades($old);
        }
        mhattendance_update_grades($DB->get_record('mhattendance', ['id' => $plan->registerid], '*', MUST_EXIST));
        roster::reset_cache();
        $plan->done = true;
        return $plan;
    }

    /**
     * The register of their own that some classes of one group run on.
     *
     * @param \stdClass[] $classes
     * @return \stdClass|null mhattendance row
     */
    private static function own_register(array $classes): ?\stdClass {
        global $DB;
        foreach ($classes as $class) {
            $old = $class->attendanceid ? $DB->get_record('mhattendance', ['id' => $class->attendanceid]) : null;
            if ($old && !self::is_programs($old, $class) && !shared_register::is_shared((int) $old->id)) {
                return $old;
            }
        }
        $groupid = (int) reset($classes)->groupid;
        return $DB->get_record('mhattendance', ['groupid' => $groupid], '*', IGNORE_MULTIPLE) ?: null;
    }

    /**
     * A shift's time slots changed: bring the times of a class on it along.
     *
     * New times for the same number of sessions always reach the class. Another number of sessions changes
     * how many were possible on every day so far, so it reaches only a class without marks.
     *
     * @param \stdClass $class Running class on the shift
     * @return \stdClass|null key (what was changed or kept: shared by the classes of one register), kept, name; null
     *     when the class has no register
     */
    public static function slots_changed(\stdClass $class): ?\stdClass {
        global $DB;
        $att = $class->attendanceid ? $DB->get_record('mhattendance', ['id' => $class->attendanceid]) : null;
        if (!$att) {
            return null;
        }
        $times = self::shift_times((int) $class->shiftid);
        if (!self::is_on_shared((int) $att->id) && self::is_programs($att, $class)) {
            return null;
        }
        if (!self::is_on_shared((int) $att->id)) {
            $out = (object) ['key' => 'r' . $att->id, 'kept' => false, 'name' => format_string($att->name)];
            if (count($times) === (int) $att->sessions_per_day) {
                self::move_times((int) $att->id, 0, $times);
            } else if ($DB->record_exists('mhattendance_records', ['instanceid' => $att->id])) {
                $out->kept = true;
            } else {
                self::sync($class, (int) $att->id, true);
            }
            return $out;
        }
        $row = current(self::rows_of($class, (int) $att->id)) ?: null;
        if (!$row) {
            return null;
        }
        $out = (object) ['key' => 'c' . $row->id, 'kept' => false,
            'name' => format_string((string) $DB->get_field('groups', 'name', ['id' => $row->groupid]))];
        if (count($times) === (int) $row->sessions_per_day) {
            self::move_times((int) $att->id, (int) $row->id, $times);
            if ($row->previousid && $row->startdate > schedule_day::today()) {
                self::move_times((int) $row->previousid, 0, $times);
            }
            shared_register::reset();
        } else if (shared_register::has_marks($row)) {
            $out->kept = true;
        } else {
            self::sync_shared($class, (int) $att->id, true);
        }
        return $out;
    }

    /**
     * Give the sessions of a register, or of one class on it, new times.
     *
     * @param int $registerid
     * @param int $regclassid 0 for the register's own
     * @param array $times Each [start, end]
     */
    private static function move_times(int $registerid, int $regclassid, array $times): void {
        global $DB;
        $sessions = array_values($DB->get_records(
            'mhattendance_sessions',
            ['instanceid' => $registerid, 'regclassid' => $regclassid],
            'sessionnumber ASC'
        ));
        foreach ($sessions as $i => $session) {
            if (isset($times[$i])) {
                $DB->update_record('mhattendance_sessions', (object) ['id' => $session->id,
                    'starttime' => $times[$i][0], 'endtime' => $times[$i][1]]);
            }
        }
    }

    /**
     * The start and end of each time slot of a shift, in order.
     *
     * @param int $shiftid
     * @return array Each [start, end]
     */
    private static function shift_times(int $shiftid): array {
        return array_values(array_map(
            static fn($slot) => [$slot->starttime, $slot->endtime],
            schedule_writer::shift_slots($shiftid)
        ));
    }

    /**
     * The last day a class's register expects: the day an ended class really stopped, 0 for no end date.
     *
     * A class can be ended ahead of its end date. It stopped then, and a later change to it does not add the days
     * since, which nobody could mark.
     *
     * @param \stdClass $class
     * @param int $stored The last day the register has now, 0 for none
     * @return int
     */
    private static function last_day(\stdClass $class, int $stored = 0): int {
        $end = (int) $class->enddate;
        if (($class->status ?? 'active') === 'ended') {
            $now = time();
            return $end > 0 && $end < $now ? $end : min($stored ?: $now, $now);
        }
        return $end;
    }

    /**
     * The day an ended class stopped, as its register has it.
     *
     * @param \stdClass $class
     * @return int Any time on that day
     */
    public static function stopped_on(\stdClass $class): int {
        global $DB;
        $ends = [];
        $registerid = (int) $class->attendanceid;
        if ($registerid && self::is_on_shared($registerid)) {
            $ends = array_column(self::rows_of($class, $registerid), 'enddate');
        } else if ($registerid && $DB->get_manager()->table_exists('mhattendance')) {
            $register = $DB->get_record('mhattendance', ['id' => $registerid]);
            $ends = $register && !self::is_programs($register, $class) ? [$register->enddate] : [];
        }
        $ends = array_filter(array_map('intval', $ends));
        return $ends ? max($ends) : min((int) $class->enddate ?: PHP_INT_MAX, (int) $class->timemodified);
    }

    /**
     * What a group still lacks to run as a class, as a line for the page that
     * just put students in it. Empty when it lacks nothing.
     *
     * @param int $groupid
     * @return string HTML
     */
    public static function missing_notice(int $groupid): string {
        global $DB;

        $group = $DB->get_record('groups', ['id' => $groupid]);
        if (!$group) {
            return '';
        }
        $a = (object) ['group' => format_string($group->name, true, ['context' => \context_system::instance()])];
        $lines = [];
        if (!$DB->record_exists('local_meetinghouse_hub_classes', ['groupid' => $groupid, 'status' => 'active'])) {
            $a->url = (new \moodle_url(
                '/local/meetinghouse_hub/classes.php',
                ['prefillcourse' => $group->courseid, 'prefillgroup' => $groupid]
            ))->out(false);
            $lines[] = get_string('group_notaclass', 'local_meetinghouse_hub', $a);
        }
        $dbman = $DB->get_manager();
        if (
            $dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')
                && !$DB->record_exists('local_meetinghouse_transcript_exam_scheme_groups', ['groupid' => $groupid])
        ) {
            $params = [];
            $cohortid = self::cohort_for_group($groupid);
            if ($cohortid) {
                $params['cohortid'] = $cohortid;
            }
            $a->url = (new \moodle_url('/local/meetinghouse_transcript/exam_schemes.php', $params))->out(false);
            $lines[] = get_string('group_noscheme', 'local_meetinghouse_hub', $a);
        }
        return implode(' ', $lines);
    }

    /**
     * The cohort most of a group's members belong to; the newest wins a tie, so
     * one student's membership of last year's cohort does not name the class.
     *
     * @param int $groupid
     * @return int|null
     */
    public static function cohort_for_group(int $groupid): ?int {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.id, COUNT(cm.id) AS members
               FROM {cohort_members} cm
               JOIN {cohort} c ON c.id = cm.cohortid AND c.name <> :staffcohort
               JOIN {groups_members} gm ON gm.userid = cm.userid
              WHERE gm.groupid = :gid
           GROUP BY c.id
           ORDER BY COUNT(cm.id) DESC, c.id DESC",
            ['gid' => $groupid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()],
            0,
            1
        );
        return $rows ? (int) reset($rows)->id : null;
    }

    /**
     * Two shifts of one group share a register; neither may rewrite it for the other.
     *
     * @param int $registerid
     * @param int $classid
     * @return bool
     */
    private static function shared_with_other_class(int $registerid, int $classid): bool {
        global $DB;
        return $DB->record_exists_select(
            'local_meetinghouse_hub_classes',
            "attendanceid = :att AND id <> :id AND status = 'active'",
            ['att' => $registerid, 'id' => $classid]
        );
    }

    /**
     * The register's sessions become the shift's timeslots.
     *
     * @param int $registerid
     * @param array $timeslots
     */
    private static function write_sessions(int $registerid, array $timeslots): void {
        global $DB;
        $DB->delete_records('mhattendance_sessions', ['instanceid' => $registerid, 'regclassid' => 0]);
        $number = 1;
        foreach ($timeslots as $slot) {
            $DB->insert_record('mhattendance_sessions', (object) ['instanceid' => $registerid,
                'sessionnumber' => $number++, 'starttime' => $slot->starttime, 'endtime' => $slot->endtime]);
        }
    }
}
