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
 * Holidays, breaks and canceled days that attendance leaves out.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_meetinghouse_admin\local;

use mod_mhattendance\shared_register;

/**
 * Enters a holiday for a class, a program or a school, and keeps it on every register it is for.
 *
 * An entry is one row, with one calendar event for each class it cancels: on the course where
 * the whole course is the program, on the class's group elsewhere, so that another program's
 * class on the same course keeps its day. mod_mhattendance leaves out the days of these
 * events, and keeps and shows the marks already taken on them without counting them.
 */
class holidays {
    /** The entries. */
    private const TABLE = 'block_meetinghouse_admin_holidays';

    /** The calendar event of each entry on each class. */
    private const EVENTS = 'block_meetinghouse_admin_holiday_events';

    /** What an entry can be. */
    public const TYPES = ['holiday', 'vacation', 'canceled'];

    /**
     * What an entry can be made for: each school, program and running class that has attendance.
     *
     * @return string[] target ("school-3", "program-5", "class-12", the class by its group) => plain label
     */
    public static function targets(): array {
        global $DB;

        $programs = self::programs();
        $out = [];
        if ($programs) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($programs), SQL_PARAMS_NAMED, 'htc');
            $schools = $DB->get_records_sql_menu(
                "SELECT t.id, t.name
                   FROM {local_meetinghouse_transcript_tenants} t
                  WHERE EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_tenant_cohorts} tc
                                 WHERE tc.tenantid = t.id AND tc.cohortid $in)
               ORDER BY t.name",
                $params
            );
            foreach ($schools as $id => $name) {
                $out['school-' . $id] = get_string('cal_for_school', 'block_meetinghouse_admin', self::plain($name));
            }
        }
        foreach ($programs as $id => $cohort) {
            $out['program-' . $id] = get_string('cal_for_program', 'block_meetinghouse_admin', self::plain($cohort->name));
        }
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            $classes = $DB->get_records_sql(
                "SELECT DISTINCT g.id, g.name, c.shortname
                   FROM {local_meetinghouse_hub_classes} cl
                   JOIN {groups} g ON g.id = cl.groupid
                   JOIN {course} c ON c.id = g.courseid
                  WHERE cl.status = 'active' AND cl.attendanceid > 0
               ORDER BY c.shortname, g.name"
            );
            foreach ($classes as $id => $class) {
                $out['class-' . $id] = get_string('cal_for_class', 'block_meetinghouse_admin', (object) [
                    'course' => self::plain($class->shortname), 'class' => self::plain($class->name)]);
            }
        }
        return $out;
    }

    /**
     * Programs that have attendance.
     *
     * @return \stdClass[] id and name, by name
     */
    public static function programs(): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return [];
        }
        return $DB->get_records_sql(
            "SELECT c.id, c.name
               FROM {cohort} c
              WHERE EXISTS (SELECT 1
                              FROM {cohort_members} cm
                              JOIN {user_enrolments} ue ON ue.userid = cm.userid
                              JOIN {enrol} e ON e.id = ue.enrolid
                              JOIN {mhattendance} ca ON ca.course = e.courseid
                             WHERE cm.cohortid = c.id)
           ORDER BY c.name, c.id"
        );
    }

    /**
     * A name as plain text, for a list or a calendar entry.
     *
     * @param string $name
     * @return string
     */
    private static function plain(string $name): string {
        return format_string($name, true, ['context' => \context_system::instance(), 'escape' => false]);
    }

    /**
     * Enter a holiday.
     *
     * @param string $target From targets()
     * @param string $type One of TYPES
     * @param string $name May be empty
     * @param int $first Midnight of the first day
     * @param int $last Midnight of the last day
     * @return \stdClass id (0 when refused), error (a sentence, '' for none), courses, label
     */
    public static function add(string $target, string $type, string $name, int $first, int $last): \stdClass {
        global $DB, $USER;

        $out = (object) ['id' => 0, 'error' => '', 'courses' => 0, 'label' => ''];
        $refuse = static function (string $key) use ($out): \stdClass {
            $out->error = get_string($key, 'block_meetinghouse_admin');
            return $out;
        };
        if (!in_array($type, self::TYPES, true)) {
            return $refuse('cal_err_type');
        }
        [$scope, $id] = array_pad(explode('-', $target, 2), 2, '');
        $id = (int) $id;
        $batch = (object) ['cohortid' => 0, 'tenantid' => 0, 'classgroupid' => 0];
        if ($scope === 'program' && $DB->record_exists('cohort', ['id' => $id])) {
            $batch->cohortid = $id;
        } else if ($scope === 'school' && $DB->record_exists('local_meetinghouse_transcript_tenants', ['id' => $id])) {
            $batch->tenantid = $id;
        } else if ($scope === 'class' && $DB->record_exists('groups', ['id' => $id])) {
            $batch->classgroupid = $id;
            $batch->cohortid = (int) \local_meetinghouse_hub\class_register::cohort_for_group($id);
        } else {
            return $refuse('cal_err_target');
        }
        $first = usergetmidnight($first);
        $last = usergetmidnight($last);
        // An end before the start is a mistyped range; saving a guess at it would cancel a day nobody chose.
        if ($last < $first) {
            return $refuse('cal_err_dates');
        }
        $places = self::places($batch);
        if (!$places) {
            return $refuse('cal_no_courses');
        }

        $batch->type = $type;
        $batch->name = $name;
        $batch->timestart = $first;
        // To the second before the next midnight. The day on which the clocks change has 23 or 25 hours.
        $batch->timeduration = usergetmidnight($last + DAYSECS + 3 * HOURSECS) - $first - 1;
        $batch->createdby = $USER->id;
        $batch->timecreated = time();
        $batch->id = $DB->insert_record(self::TABLE, $batch);
        foreach ($places as [$courseid, $groupid]) {
            self::create_event($batch, $courseid, $groupid);
        }
        $courseids = array_unique(array_column($places, 0));
        self::regrade($courseids);

        $out->id = (int) $batch->id;
        $out->courses = count($courseids);
        $out->label = self::event_name($batch);
        return $out;
    }

    /**
     * Take an entry and its calendar events away.
     *
     * @param int $batchid
     */
    public static function delete(int $batchid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $links = $DB->get_records(self::EVENTS, ['batchid' => $batchid]);
        foreach ($links as $link) {
            $event = $DB->get_record('event', ['id' => $link->eventid]);
            if ($event) {
                \calendar_event::load($event)->delete(false);
            }
        }
        $DB->delete_records(self::EVENTS, ['batchid' => $batchid]);
        $DB->delete_records(self::TABLE, ['id' => $batchid]);
        self::regrade(array_column($links, 'courseid'));
    }

    /**
     * The entries, newest day first.
     *
     * @param int $cohortid Those that reach this program; 0 for all
     * @return \stdClass[] The rows, with label (who it is for, escaped) and coursecount
     */
    public static function entries(int $cohortid = 0): array {
        global $DB;

        $where = '';
        $params = [];
        if ($cohortid) {
            $where = "WHERE h.cohortid = :cohortid
                         OR h.tenantid IN (SELECT tc.tenantid
                                             FROM {local_meetinghouse_transcript_tenant_cohorts} tc
                                            WHERE tc.cohortid = :cohortid2)";
            $params = ['cohortid' => $cohortid, 'cohortid2' => $cohortid];
        }
        $rows = $DB->get_records_sql(
            "SELECT h.*,
                    (SELECT COUNT(DISTINCT e.courseid) FROM {" . self::EVENTS . "} e WHERE e.batchid = h.id) AS coursecount
               FROM {" . self::TABLE . "} h
             $where
           ORDER BY h.timestart DESC, h.id DESC",
            $params
        );
        foreach ($rows as $row) {
            $row->label = s(self::label($row));
        }
        return $rows;
    }

    /**
     * Put the entries that are for a class on a register it got after they were made.
     *
     * A program's break is entered once, often before its next classes exist.
     *
     * @param int $classgroupid
     * @param int $from First day of the class there; an entry over by then is left out
     */
    public static function reach_class(int $classgroupid, int $from): void {
        global $DB;

        $places = self::places_of_classes([$classgroupid]);
        $cohortid = (int) \local_meetinghouse_hub\class_register::cohort_for_group($classgroupid);
        foreach ($places ? array_column($places, 0) : [] as $courseid) {
            // An empty class has no students to tell its program by; a program's own course does.
            $cohortid = $cohortid ?: (int) $DB->get_field_select(
                'mhattendance',
                'MAX(cohortid)',
                'course = ? AND (groupid IS NULL OR groupid = 0)',
                [$courseid]
            );
        }
        if (!$places) {
            return;
        }
        $batches = $DB->get_records_sql(
            "SELECT h.*
               FROM {" . self::TABLE . "} h
              WHERE h.timestart + h.timeduration >= :from
                AND (h.classgroupid = :classgroupid
                     OR (h.classgroupid = 0 AND h.cohortid > 0 AND h.cohortid = :cohortid)
                     OR h.tenantid IN (SELECT tc.tenantid
                                         FROM {local_meetinghouse_transcript_tenant_cohorts} tc
                                        WHERE tc.cohortid = :cohortid2))",
            ['from' => $from, 'classgroupid' => $classgroupid, 'cohortid' => $cohortid, 'cohortid2' => $cohortid]
        );
        $changed = [];
        foreach ($batches as $batch) {
            foreach ($places as [$courseid, $groupid]) {
                $there = $DB->record_exists_sql(
                    "SELECT 1
                       FROM {" . self::EVENTS . "} he
                       JOIN {event} e ON e.id = he.eventid
                      WHERE he.batchid = :batchid AND e.courseid = :courseid AND e.groupid IN (0, :groupid)",
                    ['batchid' => $batch->id, 'courseid' => $courseid, 'groupid' => $groupid]
                );
                if (!$there) {
                    self::create_event($batch, $courseid, $groupid);
                    $changed[] = $courseid;
                }
            }
        }
        if ($changed) {
            self::regrade($changed);
        }
    }

    // Where an entry goes.

    /**
     * The courses and classes an entry cancels days on.
     *
     * @param \stdClass $batch cohortid, tenantid, classgroupid
     * @return array Each [course id, group id]; group 0 is the whole course
     */
    private static function places(\stdClass $batch): array {
        global $DB;

        if ($batch->classgroupid) {
            return self::places_of_classes([(int) $batch->classgroupid]);
        }
        $cohortids = $batch->tenantid
            ? $DB->get_fieldset_select(
                'local_meetinghouse_transcript_tenant_cohorts',
                'cohortid',
                'tenantid = ?',
                [$batch->tenantid]
            ) : [$batch->cohortid];
        $places = [];
        foreach ($cohortids as $cohortid) {
            foreach (self::courses_of_program((int) $cohortid) as $courseid) {
                foreach (self::groups_on_course((int) $courseid, (int) $cohortid) as $groupid) {
                    $places[$courseid . ':' . $groupid] = [(int) $courseid, $groupid];
                }
            }
        }
        return array_values($places);
    }

    /**
     * The registers of some classes: their own, and their place on a program's shared one.
     *
     * @param int[] $classgroupids
     * @return array As places()
     */
    private static function places_of_classes(array $classgroupids): array {
        global $DB;
        [$in1, $params1] = $DB->get_in_or_equal($classgroupids, SQL_PARAMS_NAMED, 'hpa');
        [$in2, $params2] = $DB->get_in_or_equal($classgroupids, SQL_PARAMS_NAMED, 'hpb');
        $rows = $DB->get_recordset_sql(
            "SELECT a.course, a.groupid
               FROM {mhattendance} a
              WHERE a.groupid $in1
              UNION
             SELECT a.course, rc.groupid
               FROM {mhattendance_classes} rc
               JOIN {mhattendance} a ON a.id = rc.instanceid
              WHERE rc.classgroupid $in2",
            $params1 + $params2
        );
        $places = [];
        foreach ($rows as $row) {
            $places[] = [(int) $row->course, (int) $row->groupid];
        }
        $rows->close();
        return $places;
    }

    /**
     * The courses with a register where a program's students are enrolled.
     *
     * @param int $cohortid
     * @return int[]
     */
    private static function courses_of_program(int $cohortid): array {
        global $DB;
        return $DB->get_fieldset_sql(
            "SELECT DISTINCT ca.course
               FROM {mhattendance} ca
               JOIN {enrol} e ON e.courseid = ca.course
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
               JOIN {cohort_members} cm ON cm.userid = ue.userid
              WHERE cm.cohortid = :cid",
            ['cid' => $cohortid]
        );
    }

    /**
     * The classes in one course that a program's holiday belongs to. Another program's class on a shared
     * course keeps its day, so the event goes on the group, not the course. Beyond the register's named
     * cohort, a class counts only when most of it sits in the cohort: Promote keeps a student in the old
     * cohort, and one such student must not cancel a day for the next level's class.
     *
     * @param int $courseid
     * @param int $cohortid
     * @return int[] Group ids; a single 0 when a whole-course register means the course itself is the class.
     */
    private static function groups_on_course(int $courseid, int $cohortid): array {
        global $DB;
        $groupids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT ca.groupid
               FROM {mhattendance} ca
              WHERE ca.course = :course
                AND (ca.cohortid = :cid
                     OR 2 * (SELECT COUNT(1)
                               FROM {groups_members} gm
                               JOIN {cohort_members} cm ON cm.userid = gm.userid
                              WHERE gm.groupid = ca.groupid AND cm.cohortid = :cid2)
                        > (SELECT COUNT(1) FROM {groups_members} gm2 WHERE gm2.groupid = ca.groupid))",
            ['course' => $courseid, 'cid' => $cohortid, 'cid2' => $cohortid]
        ));
        return in_array(0, $groupids, true) ? [0] : $groupids;
    }

    // Events.

    /**
     * Whom an entry is for, as plain text.
     *
     * @param \stdClass $batch
     * @return string
     */
    private static function label(\stdClass $batch): string {
        global $DB;
        if ($batch->tenantid) {
            $name = $DB->get_field('local_meetinghouse_transcript_tenants', 'name', ['id' => $batch->tenantid]);
        } else if ($batch->classgroupid) {
            $name = $DB->get_field('groups', 'name', ['id' => $batch->classgroupid]);
        } else {
            $name = $DB->get_field('cohort', 'name', ['id' => $batch->cohortid]);
        }
        return $name === false ? get_string('cal_for_gone', 'block_meetinghouse_admin') : self::plain((string) $name);
    }

    /**
     * The name of an entry's calendar events.
     *
     * @param \stdClass $batch
     * @return string Plain text
     */
    private static function event_name(\stdClass $batch): string {
        // On every calendar in one language, whoever entered it; the page shows the type translated.
        $name = ['holiday' => 'Holiday', 'vacation' => 'Break', 'canceled' => 'Canceled'][$batch->type];
        if ((string) $batch->name !== '') {
            $name .= ': ' . $batch->name;
        }
        return $name . ' (' . self::label($batch) . ')';
    }

    /**
     * Put an entry on one course or class.
     *
     * @param \stdClass $batch
     * @param int $courseid
     * @param int $groupid 0 for the whole course
     */
    private static function create_event(\stdClass $batch, int $courseid, int $groupid): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $created = \calendar_event::create((object) [
            'name' => self::event_name($batch),
            'description' => get_string(
                'cal_event_description',
                'block_meetinghouse_admin',
                (object) ['cohort' => s(self::label($batch)), 'batchid' => $batch->id]
            ),
            'format' => FORMAT_HTML,
            'courseid' => $courseid,
            'groupid' => $groupid,
            // The days are midnights of whoever entered them, so the events say who that was.
            'userid' => $batch->createdby,
            'modulename' => 0,
            'instance' => 0,
            'eventtype' => $groupid ? 'group' : 'course',
            'type' => CALENDAR_EVENT_TYPE_STANDARD,
            'timestart' => $batch->timestart,
            'timeduration' => $batch->timeduration,
            'visible' => 1,
        ], false);
        if ($created && !empty($created->id)) {
            $link = (object) ['batchid' => $batch->id, 'eventid' => $created->id, 'courseid' => $courseid];
            $DB->insert_record(self::EVENTS, $link);
        }
    }

    /**
     * Bring the gradebook in line after a holiday changes which days count.
     *
     * @param int[] $courseids
     */
    private static function regrade(array $courseids): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');

        // A program's shared register counts its classes' earlier registers, so it comes last, and once.
        $shared = [];
        $before = shared_register::$carrygrades;
        shared_register::$carrygrades = false;
        foreach (array_unique(array_map('intval', $courseids)) as $courseid) {
            foreach ($DB->get_records('mhattendance', ['course' => $courseid]) as $instance) {
                \mod_mhattendance\api::forget_instance((int) $instance->id);
                if (shared_register::is_shared((int) $instance->id)) {
                    $shared[(int) $instance->id] = $instance;
                    continue;
                }
                mhattendance_update_grades($instance);
                foreach (shared_register::counting($instance) as $id) {
                    $shared[$id] ??= $DB->get_record('mhattendance', ['id' => $id], '*', MUST_EXIST);
                }
            }
        }
        foreach ($shared as $instance) {
            mhattendance_update_grades($instance);
        }
        shared_register::$carrygrades = $before;
    }
}
