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
 * A student's attendance and behavior where a program has one register of its own.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use mod_mhattendance\api;
use mod_mhattendance\shared_register;
use stdClass;

/**
 * A student's attendance and behavior where a program has one register of its own.
 *
 * Marks can stand in two places: on a class's own register in the course of its
 * level, and on the program's register in the transcript course. Both
 * count, and a day is on one of them only, so the marks are added up.
 * The sessions of the two describe the same days, so those are not.
 *
 * Once a class has its own days on the program's register (shared_register), that
 * register answers for the whole program, day by day, and is asked here instead.
 */
class program_attendance {
    /** What a summary counts. */
    private const COUNTS = ['total_recorded', 'present', 'absent', 'late', 'excused'];

    /**
     * Attendance over a whole program.
     *
     * @param int $cohortid
     * @param int $userid
     * @return stdClass as \mod_mhattendance\api::get_course_summary()
     */
    public static function of_program(int $cohortid, int $userid): stdClass {
        $registerid = transcript_course::register_id($cohortid);
        if ($registerid && shared_register::is_shared($registerid)) {
            return api::get_attendance_summary($registerid, $userid);
        }
        $out = api::get_course_summary(transcript_course::id_for_cohort($cohortid), $userid);
        $possible = 0;
        foreach (self::class_courses($cohortid) as $courseid) {
            $one = api::get_course_summary($courseid, $userid);
            if ($one->total_recorded) {
                $possible += $one->total_possible;
                self::add($out, $one);
            }
        }
        // The levels one after another can be longer than the program's own dates say.
        $out->total_possible = max($out->total_possible, $possible);
        return self::finish($out);
    }

    /**
     * Behavior over a whole program.
     *
     * @param int $cohortid
     * @param int $userid
     * @return stdClass as data_collector::get_course_behavior()
     */
    public static function behavior_of_program(int $cohortid, int $userid): stdClass {
        $out = data_collector::get_course_behavior(transcript_course::id_for_cohort($cohortid), $userid);
        $registerid = transcript_course::register_id($cohortid);
        if ($registerid && shared_register::is_shared($registerid)) {
            return $out;
        }
        foreach (self::class_courses($cohortid) as $courseid) {
            $one = data_collector::get_course_behavior($courseid, $userid);
            $out->incident_count += $one->incident_count;
            $out->total_deduction = round($out->total_deduction + $one->total_deduction, 2);
            $out->incidents = array_merge($out->incidents, $one->incidents);
        }
        $out->behavior_score = max(0, round(100 - $out->total_deduction, 2));
        return $out;
    }

    /**
     * Attendance in one class: its own register, and the days of the class on the program's.
     *
     * @param stdClass $class from program_classes
     * @param int $userid
     * @return stdClass|null null when neither register has a mark
     */
    public static function of_class(stdClass $class, int $userid): ?stdClass {
        if (shared_register::holds_class($class->groupid)) {
            $out = api::get_class_summary($class->groupid, $class->registerid, $userid);
            return $out->total_recorded ? $out : null;
        }
        $own = $class->registerid ? api::get_attendance_summary($class->registerid, $userid) : null;
        $shared = $class->programregisterid ? self::days_of_class($class, $userid) : null;
        if ($shared && $shared->total_recorded) {
            if ($own && $own->total_recorded) {
                $shared->total_possible = max($shared->total_possible, $own->total_possible);
                self::add($shared, $own);
            }
            return self::finish($shared);
        }
        return $own && $own->total_recorded ? $own : null;
    }

    /**
     * What behavior on the program's register takes off during one class.
     *
     * @param stdClass $class from program_classes
     * @param int $userid
     * @return float
     */
    public static function shared_deduction(stdClass $class, int $userid): float {
        if (!$class->programregisterid) {
            return 0.0;
        }
        [$from, $to] = self::days($class, $userid);
        return api::deduction_from_incidents(array_filter(
            api::get_behavior_incidents($class->programregisterid, $userid),
            static fn($incident) => $incident->sessdate >= $from && $incident->sessdate <= $to
        ));
    }

    /**
     * The days of a class on the program's register.
     *
     * @param stdClass $class from program_classes
     * @param int $userid
     * @return stdClass counts and total_possible, no percentages yet
     */
    private static function days_of_class(stdClass $class, int $userid): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');

        static $possible = [];

        [$from, $to] = self::days($class, $userid);
        $register = api::get_instance($class->programregisterid);
        $start = max($from, usergetmidnight((int) $register->startdate));
        $end = min($to, usergetmidnight((int) $register->enddate ?: time()));
        $holidays = mhattendance_get_holiday_set($start, $end, (int) $register->course);
        $key = $register->id . ':' . $start . ':' . $end;
        if (!isset($possible[$key])) {
            $weekdays = explode(',', $register->days_of_week);
            $possible[$key] = 0;
            // Three hours more than a day, so that a clock change never skips or repeats one.
            for ($day = $start; $day <= $end; $day = usergetmidnight($day + DAYSECS + 3 * HOURSECS)) {
                if (in_array(date('w', $day), $weekdays) && !isset($holidays[$day])) {
                    $possible[$key] += (int) $register->sessions_per_day;
                }
            }
        }
        $out = (object) (array_fill_keys(self::COUNTS, 0) + ['total_possible' => $possible[$key]]);
        $fields = ['P' => 'present', 'A' => 'absent', 'L' => 'late', 'E' => 'excused'];
        $marks = $DB->get_records_select(
            'mhattendance_records',
            'instanceid = ? AND userid = ? AND sessdate >= ? AND sessdate <= ?',
            [$register->id, $userid, $from, $to],
            '',
            'id, sessdate, status'
        );
        foreach ($marks as $mark) {
            if (!isset($holidays[(int) $mark->sessdate])) {
                $out->total_recorded++;
                $out->{$fields[$mark->status]}++;
            }
        }
        return $out;
    }

    /**
     * The first and the last day of a class for one student.
     *
     * The class left runs on beside the one they were promoted to, and the program's
     * register does not say which of the two a day was spent in: from the day they
     * joined the next class, once it has started, it is that one.
     *
     * @param stdClass $class from program_classes
     * @param int $userid
     * @return int[] two midnights; a class with no end runs on
     */
    private static function days(stdClass $class, int $userid): array {
        global $DB;

        $classes = program_classes::of([$class->cohortid])[$class->cohortid];
        [$in, $params] = $DB->get_in_or_equal(array_keys($classes));
        $joined = $DB->get_records_select_menu(
            'groups_members',
            "groupid $in AND userid = ?",
            array_merge($params, [$userid]),
            'timeadded, groupid',
            'groupid, timeadded'
        );
        $from = schedule_day::midnight($class->start);
        $to = $class->end ? schedule_day::midnight($class->end) : PHP_INT_MAX;
        $place = array_search($class->groupid, array_keys($joined));
        if ($place !== false) {
            $begins = static fn(int $groupid): int => schedule_day::midnight(
                max((int) $joined[$groupid], $classes[$groupid]->start)
            );
            $next = array_keys($joined)[$place + 1] ?? 0;
            $from = $place ? $begins($class->groupid) : $from;
            $to = $next ? min($to, schedule_day::day_before($begins($next))) : $to;
        }
        return [$from, $to];
    }

    /**
     * The courses the classes of a program study in.
     *
     * @param int $cohortid
     * @return int[]
     */
    private static function class_courses(int $cohortid): array {
        $classes = program_classes::of([$cohortid])[$cohortid];
        return array_diff(array_unique(array_column($classes, 'courseid')), [transcript_course::id_for_cohort($cohortid)]);
    }

    /**
     * Add the counts of one summary to another.
     *
     * @param stdClass $to
     * @param stdClass $from
     */
    private static function add(stdClass $to, stdClass $from): void {
        foreach (self::COUNTS as $field) {
            $to->$field += $from->$field;
        }
    }

    /**
     * Work the percentages out.
     *
     * @param stdClass $summary
     * @return stdClass
     */
    private static function finish(stdClass $summary): stdClass {
        $summary->total_sessions = $summary->total_possible;
        api::set_percentages($summary);
        return $summary;
    }
}
