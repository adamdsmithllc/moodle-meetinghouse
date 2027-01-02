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

namespace block_meetinghouse_admin\local;

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_hub\school_scope as hub_scope;
use local_meetinghouse_transcript\class_move_engine;
use local_meetinghouse_transcript\promotion_engine;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\student_status;
use local_meetinghouse_transcript\transcript_course;
use stdClass;

/**
 * The classes being taught now, with their students and teachers, and the
 * actions the Current courses page offers on one of them.
 *
 * A class here is a class group: the same group taught on two shifts is one
 * row. Everything is held to the viewer's school through the group's
 * students, never through the course, which two schools can share. A move or
 * a promotion is written by class_move_engine, as Group management does it.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class current_courses {
    /** Right of Group management, which moves and promotes. */
    public const CAP_MOVE = 'local/meetinghouse_transcript:manage';

    /** Right of Class management and the week board. */
    public const CAP_CLASSES = 'local/meetinghouse_hub:manageschedule';

    /** Right of the dismissals page. */
    public const CAP_DISMISS = 'local/meetinghouse_transcript:dismissstudent';

    /** Core's right to message a course's participants, checked in the course. */
    public const CAP_MESSAGE = 'moodle/course:bulkmessaging';

    /** @var string[] What a promotion made here may do with the course left behind. */
    public const SOURCE_ACTIONS = ['completedrole', 'keep'];

    /** Seconds a second submit waits for the first one on the same class. */
    private const LOCK_TIMEOUT = 20;

    /** @var hub_scope The viewer's school partition over hub classes. */
    private hub_scope $scope;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->scope = hub_scope::for_user();
    }

    /**
     * Whether the viewer holds the right of any action the page offers.
     *
     * @return bool
     */
    public static function can_view(): bool {
        return has_any_capability(
            [self::CAP_MOVE, self::CAP_CLASSES, self::CAP_DISMISS],
            \context_system::instance()
        );
    }

    /**
     * Whether the viewer may move or promote students.
     *
     * @return bool
     */
    public static function can_move(): bool {
        return has_capability(self::CAP_MOVE, \context_system::instance());
    }

    /**
     * Whether the viewer may message the students of a course.
     *
     * @param int $courseid
     * @return bool
     */
    public static function can_message(int $courseid): bool {
        return has_capability(self::CAP_MESSAGE, \context_course::instance($courseid));
    }

    /**
     * The classes, by cohort, course and group name; those of no cohort yet come last.
     *
     * A class is current while its record is active, as everywhere in the hub.
     * One whose last day has passed stays listed until it is ended, because
     * that is when its students are promoted. A closed-out cohort is hidden,
     * and its classes go with it.
     *
     * @param bool $all True adds ended classes and those of closed-out cohorts
     * @param int $groupid Only this class, 0 for every one
     * @return stdClass[] keyed by group id
     */
    public function classes(bool $all = false, int $groupid = 0): array {
        $classes = $this->load_rows($all, $groupid);
        if (!$classes) {
            return [];
        }
        $this->add_people($classes);
        $this->add_links($classes);
        $this->add_cohorts($classes);
        if (!$all) {
            $classes = array_filter($classes, fn($class) => $class->cohortvisible);
        }
        uasort($classes, fn($a, $b) => (!$a->cohortid <=> !$b->cohortid)
            ?: strnatcasecmp($a->cohortname, $b->cohortname)
            ?: strnatcasecmp($a->coursename, $b->coursename)
            ?: strnatcasecmp($a->name, $b->name));
        return $classes;
    }

    /**
     * One class of the viewer's school, ended ones included.
     *
     * @param int $groupid
     * @return stdClass|null null when it does not exist or is not the viewer's
     */
    public function find(int $groupid): ?stdClass {
        return $groupid > 0 ? ($this->classes(true, $groupid)[$groupid] ?? null) : null;
    }

    /**
     * Hub class records in scope, one entry per class group.
     *
     * @param bool $all
     * @param int $groupid
     * @return stdClass[] keyed by group id
     */
    private function load_rows(bool $all, int $groupid): array {
        global $DB;

        [$where, $params] = $this->scope->class_sql('cl.groupid', 'ccs');
        if (!$all) {
            $where .= " AND cl.status = 'active'";
        }
        if ($groupid) {
            $where .= ' AND cl.groupid = :onlygroup';
            $params['onlygroup'] = $groupid;
        }
        $rows = $DB->get_records_sql(
            "SELECT cl.id, cl.courseid, cl.groupid, cl.startdate, cl.enddate, cl.status, cl.attendanceid, cl.ismock,
                    co.shortname, co.fullname, g.name AS groupname, sh.name AS shiftname, rm.name AS roomname
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {course} co ON co.id = cl.courseid
               JOIN {groups} g ON g.id = cl.groupid
               JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
          LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = cl.roomid
              WHERE $where
           ORDER BY sh.sortorder, cl.id",
            $params
        );

        $today = schedule_day::today();
        $classes = [];
        foreach ($rows as $row) {
            $gid = (int) $row->groupid;
            if (!isset($classes[$gid])) {
                $classes[$gid] = (object) [
                    'groupid' => $gid,
                    'courseid' => (int) $row->courseid,
                    'coursename' => format_string($row->shortname ?: $row->fullname),
                    'coursefullname' => format_string($row->fullname),
                    'name' => format_string($row->groupname),
                    'plainname' => format_string($row->groupname, true, ['escape' => false]),
                    'classids' => [],
                    'shifts' => [],
                    'rooms' => [],
                    'active' => false,
                    'overdue' => false,
                    'ismock' => false,
                    'startdate' => 0,
                    'enddate' => 0,
                    'attendanceid' => 0,
                ];
            }
            $class = $classes[$gid];
            // The live record speaks for the class when an earlier one was ended.
            $live = $row->status === 'active';
            if ($live && !$class->active) {
                $class->classids = [];
                $class->shifts = [];
                $class->rooms = [];
                $class->active = true;
            } else if (!$live && $class->active) {
                continue;
            }
            $class->classids[] = (int) $row->id;
            $class->shifts[$row->shiftname] = format_string($row->shiftname);
            if ((string) $row->roomname !== '') {
                $class->rooms[$row->roomname] = format_string($row->roomname);
            }
            // Of a group taught on two shifts, the class runs from the first start to the
            // last end, and has no end while one of them has none.
            $first = count($class->classids) === 1;
            $class->startdate = $first ? (int) $row->startdate : min($class->startdate, (int) $row->startdate);
            $open = !$row->enddate || (!$first && !$class->enddate);
            $class->enddate = $open ? 0 : max($first ? 0 : $class->enddate, (int) $row->enddate);
            $class->ismock = $class->ismock || $row->ismock;
            $class->attendanceid = (int) $row->attendanceid ?: $class->attendanceid;
            $class->overdue = $live && !schedule_day::in_force($class->enddate, $today);
        }
        return $classes;
    }

    /**
     * Teachers from the schedule and the students still studying in each class.
     *
     * The students are those the class list prints: members of the group with a
     * live student role in the course, less staff, former, dismissed and
     * suspended students. A school member gets only their own school's.
     *
     * @param stdClass[] $classes keyed by group id
     */
    private function add_people(array $classes): void {
        global $DB;

        $scheduled = $this->scheduled_staff($classes);

        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$gin, $params] = $DB->get_in_or_equal(array_keys($classes), SQL_PARAMS_NAMED, 'ccg');
        [$scopesql, $scopeparams] = school_scope::user_in_sql('u.id', 'ccu');
        $rs = $DB->get_recordset_sql(
            "SELECT gm.id AS membershipid, gm.groupid, u.id, u.email, u.idnumber, $names
               FROM {groups_members} gm
               JOIN {user} u ON u.id = gm.userid AND u.deleted = 0
              WHERE gm.groupid $gin" . ($scopesql === '' ? '' : " AND $scopesql"),
            $params + $scopeparams
        );
        $members = [];
        $bycourse = [];
        foreach ($rs as $user) {
            $gid = (int) $user->groupid;
            $members[$gid][(int) $user->id] = $user;
            $bycourse[$classes[$gid]->courseid][(int) $user->id] = (int) $user->id;
        }
        $rs->close();

        $out = $this->not_studying($bycourse);
        foreach ($classes as $gid => $class) {
            $class->teachers = $scheduled[$gid]->current ?? [];
            $class->students = array_diff_key(
                $members[$gid] ?? [],
                $scheduled[$gid]->everyone ?? [],
                $out[$class->courseid] ?? []
            );
            foreach ($class->students as $student) {
                $student->fullname = fullname($student);
            }
            uasort($class->students, fn($a, $b) => strnatcasecmp($a->firstname . ' ' . $a->lastname, $b->firstname
                . ' ' . $b->lastname));
        }
    }

    /**
     * The people on each class's schedule.
     *
     * @param stdClass[] $classes keyed by group id
     * @return stdClass[] group id => current (user id => full name, by name) and everyone (user id => true)
     */
    private function scheduled_staff(array $classes): array {
        global $DB;

        $groupof = [];
        foreach ($classes as $gid => $class) {
            foreach ($class->classids as $classid) {
                $groupof[$classid] = $gid;
            }
        }
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$cin, $params] = $DB->get_in_or_equal(array_keys($groupof), SQL_PARAMS_NAMED, 'ccc');
        [$live, $liveparams] = schedule_day::live_sql('sc.effectiveto');
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT sc.classid, CASE WHEN $live THEN 1 ELSE 0 END AS live, u.id, $names
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {user} u ON u.id = sc.userid
              WHERE sc.classid $cin
           ORDER BY u.firstname, u.lastname, u.id",
            $params + $liveparams
        );
        $staff = [];
        foreach ($rs as $row) {
            $gid = $groupof[(int) $row->classid];
            $staff[$gid] ??= (object) ['current' => [], 'everyone' => []];
            $staff[$gid]->everyone[(int) $row->id] = true;
            if ($row->live) {
                $staff[$gid]->current[(int) $row->id] = fullname($row);
            }
        }
        $rs->close();
        return $staff;
    }

    /**
     * Group members who are not students of the course now.
     *
     * @param array $bycourse course id => user ids
     * @return array course id => user id => true
     */
    private function not_studying(array $bycourse): array {
        global $DB;

        $userids = array_unique(array_merge([], ...array_map('array_values', array_values($bycourse))));
        if (!$userids) {
            return [];
        }
        [$uin, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'ccr');
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT ra.userid, ra.contextid, r.archetype
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
              WHERE ra.userid $uin
                AND r.archetype IN ('student', 'editingteacher', 'teacher', 'manager', 'coursecreator')",
            $params
        );
        $student = [];
        $staff = [];
        foreach ($rs as $row) {
            if ($row->archetype === 'student') {
                $student[(int) $row->contextid][(int) $row->userid] = true;
            } else {
                $staff[(int) $row->contextid][(int) $row->userid] = true;
            }
        }
        $rs->close();

        $gone = student_status::dismissed($userids) + student_status::suspended($userids);
        $out = [];
        foreach ($bycourse as $courseid => $ids) {
            $context = \context_course::instance($courseid);
            $studying = $student[$context->id] ?? [];
            $out[$courseid] = array_diff_key($ids, $studying) + $gone + student_status::former_in_course($courseid, $ids);
            foreach ($context->get_parent_context_ids(true) as $contextid) {
                $out[$courseid] += $staff[$contextid] ?? [];
            }
        }
        return $out;
    }

    /**
     * Each class's cohort and that cohort's program.
     *
     * The cohort is the one the class's register, else its exam scheme, was made
     * for. Counting members would rename a finished class: a promoted student
     * keeps the old group and joins the next cohort. Without either it is the one
     * most members belong to, as class_register::cohort_for_group() reads it.
     *
     * @param stdClass[] $classes keyed by group id
     */
    private function add_cohorts(array $classes): void {
        global $DB;

        [$gin, $params] = $DB->get_in_or_equal(array_keys($classes), SQL_PARAMS_NAMED, 'cch');
        [$scopesql, $scopeparams] = school_scope::cohort_in_sql('c.id', 'ccv');
        $params['staffcohort'] = \local_meetinghouse_core\staff_cohort::name();
        $rs = $DB->get_recordset_sql(
            "SELECT gm.groupid, c.id, c.name, c.visible, COUNT(cm.id) AS members
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {cohort} c ON c.id = cm.cohortid AND c.name <> :staffcohort
              WHERE gm.groupid $gin" . ($scopesql === '' ? '' : " AND $scopesql") . "
           GROUP BY gm.groupid, c.id, c.name, c.visible
           ORDER BY COUNT(cm.id), c.id",
            $params + $scopeparams
        );
        foreach ($classes as $class) {
            $class->cohortid = 0;
            $class->cohortname = '';
            $class->cohortvisible = true;
            $class->programs = [];
        }
        foreach ($rs as $row) {
            $class = $classes[(int) $row->groupid];
            $class->cohortid = (int) $row->id;
            $class->cohortname = format_string($row->name);
            $class->cohortvisible = (bool) $row->visible;
        }
        $rs->close();

        $owned = array_unique(array_merge([], ...array_map(fn($class) => $class->owncohorts, array_values($classes))));
        $owned = array_filter($owned, fn($cohortid) => school_scope::can_see_cohort($cohortid));
        $records = $owned ? $DB->get_records_list('cohort', 'id', $owned, '', 'id, name, visible') : [];
        foreach ($classes as $class) {
            foreach ($class->owncohorts as $cohortid) {
                if (isset($records[$cohortid])) {
                    $class->cohortid = $cohortid;
                    $class->cohortname = format_string($records[$cohortid]->name);
                    $class->cohortvisible = (bool) $records[$cohortid]->visible;
                    break;
                }
            }
        }

        $cohortids = array_filter(array_unique(array_map(fn($class) => $class->cohortid, $classes)));
        if ($cohortids) {
            $programs = $DB->get_records_list(
                'local_meetinghouse_hub_programs',
                'cohortid',
                $cohortids,
                'name',
                'id, cohortid, name'
            );
            foreach ($classes as $class) {
                foreach ($programs as $program) {
                    if ((int) $program->cohortid === $class->cohortid) {
                        $class->programs[] = format_string($program->name);
                    }
                }
            }
        }
    }

    /**
     * The register and the exam schemes each class uses, and the cohorts those were made for.
     *
     * @param stdClass[] $classes keyed by group id
     */
    private function add_links(array $classes): void {
        global $DB;

        foreach ($classes as $class) {
            $class->registercmid = 0;
            $class->registergroupid = $class->groupid;
            $class->schemeids = [];
            $class->owncohorts = [];
        }
        $links = $DB->get_records_list(
            'local_meetinghouse_transcript_course_classes',
            'classgroupid',
            array_keys($classes),
            '',
            'classgroupid, cohortid, groupid, courseid'
        );
        foreach ($links as $gid => $link) {
            // A class with no register of its own is on its program's.
            $classes[$gid]->attendanceid = $classes[$gid]->attendanceid
                ?: transcript_course::register_id((int) $link->cohortid);
        }
        $registers = array_filter(array_map(fn($class) => $class->attendanceid, $classes));
        if ($registers) {
            [$ain, $params] = $DB->get_in_or_equal(array_values($registers), SQL_PARAMS_NAMED, 'cca');
            $rows = $DB->get_records_sql(
                "SELECT a.id, a.course, a.cohortid, cm.id AS cmid
                   FROM {mhattendance} a
                   JOIN {course_modules} cm ON cm.instance = a.id AND cm.deletioninprogress = 0
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
                  WHERE a.id $ain",
                $params
            );
            foreach ($registers as $gid => $attendanceid) {
                if (isset($rows[$attendanceid])) {
                    $classes[$gid]->registercmid = (int) $rows[$attendanceid]->cmid;
                    $classes[$gid]->registergroupid = (int) $gid;
                    $classes[$gid]->owncohorts[] = (int) $rows[$attendanceid]->cohortid;
                    if ((int) $rows[$attendanceid]->course === (int) ($links[$gid]->courseid ?? 0)) {
                        $classes[$gid]->registergroupid = (int) $links[$gid]->groupid;
                    }
                }
            }
        }
        // A class two schools share can sit on a scheme of each; the viewer opens only their own.
        [$gin, $params] = $DB->get_in_or_equal(array_keys($classes), SQL_PARAMS_NAMED, 'ccq');
        [$scopesql, $scopeparams] = school_scope::cohort_in_sql('s.cohortid', 'ccz');
        $schemes = $DB->get_records_sql(
            "SELECT sg.id, sg.schemeid, sg.groupid, s.cohortid
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
              WHERE sg.groupid $gin" . ($scopesql === '' ? '' : " AND $scopesql") . "
           ORDER BY sg.schemeid",
            $params + $scopeparams
        );
        foreach ($schemes as $scheme) {
            $classes[(int) $scheme->groupid]->schemeids[] = (int) $scheme->schemeid;
            $classes[(int) $scheme->groupid]->owncohorts[] = (int) $scheme->cohortid;
        }
    }

    /**
     * Mark of a class as a form showed it. Any student who has joined, left,
     * been promoted or been taken off the roster since makes it another mark.
     *
     * @param stdClass $class From classes()
     * @return string
     */
    public static function state(stdClass $class): string {
        $memberships = array_map(fn($student) => (int) $student->membershipid, $class->students);
        sort($memberships);
        return sha1($class->groupid . ':' . implode(',', $memberships));
    }

    /**
     * Courses the viewer may promote into, by name.
     *
     * @param int $exceptid The class's own course
     * @return string[] course id => name
     */
    public function destination_courses(int $exceptid): array {
        global $DB;
        $ids = class_move_engine::course_ids();
        if ($ids === []) {
            return [];
        }
        [$insql, $params] = $ids === null ? ['> 0', []] : $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'ccd');
        $courses = $DB->get_records_select('course', "id $insql", $params, '', 'id, shortname, fullname');
        unset($courses[SITEID], $courses[$exceptid]);
        $names = array_map(fn($course) => format_string($course->shortname ?: $course->fullname), $courses);
        \core_collator::asort($names, \core_collator::SORT_NATURAL);
        return $names;
    }

    /**
     * Groups of some courses the viewer may put students in, by name.
     *
     * @param int[] $courseids
     * @return stdClass[] id => group with id, courseid, name and membercount (members the viewer may see)
     */
    public function destination_groups(array $courseids): array {
        global $DB;

        if (!$courseids) {
            return [];
        }
        [$cin, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ccx');
        $where = "g.courseid $cin";
        [$countsql, $countparams] = school_scope::user_in_sql('gm.userid', 'ccn');
        $countsql = $countsql === '' ? '' : " AND $countsql";
        [$groupsql, $groupparams] = class_move_engine::groups_sql();
        $where .= " AND $groupsql";
        $params += $groupparams;
        $groups = $DB->get_records_sql(
            "SELECT g.id, g.courseid, g.name,
                    (SELECT COUNT(gm.id) FROM {groups_members} gm WHERE gm.groupid = g.id$countsql) AS membercount
               FROM {groups} g
              WHERE $where",
            $params + $countparams
        );
        uasort($groups, fn($a, $b) => strnatcasecmp($a->name, $b->name));
        return $groups;
    }

    /**
     * Move students of a class to another class group of the same course.
     *
     * @param int $groupid The class
     * @param string $state Mark the form carried
     * @param int[] $userids
     * @param int $togroupid
     * @return stdClass done (bool), message (HTML) and type (a notification type)
     */
    public function move(int $groupid, string $state, array $userids, int $togroupid): stdClass {
        require_capability(self::CAP_MOVE, \context_system::instance());
        return $this->change($groupid, $state, $userids, function (stdClass $class, array $userids) use ($togroupid) {
            global $USER;
            if (
                $togroupid === $class->groupid
                    || !isset($this->destination_groups([$class->courseid])[$togroupid])
            ) {
                return self::refused(get_string('cc_err_destination', 'block_meetinghouse_admin'));
            }
            return class_move_engine::move(
                $userids,
                groups_get_group($class->groupid),
                groups_get_group($togroupid),
                (int) $USER->id
            );
        });
    }

    /**
     * Promote students of a class into a class group of another course.
     *
     * @param int $groupid The class
     * @param string $state Mark the form carried
     * @param int[] $userids
     * @param stdClass $to courseid, groupid (0 to use name), name and sourceaction
     * @return stdClass done (bool), message (HTML) and type (a notification type)
     */
    public function promote(int $groupid, string $state, array $userids, stdClass $to): stdClass {
        require_capability(self::CAP_MOVE, \context_system::instance());
        return $this->change($groupid, $state, $userids, function (stdClass $class, array $userids) use ($to) {
            global $USER;
            $name = trim($to->name);
            $refusal = $this->promotion_refusal($class, $to, $name);
            if ($refusal !== '') {
                return self::refused($refusal);
            }
            return class_move_engine::promote(
                $userids,
                $class->groupid,
                $to->courseid,
                $to->groupid,
                $name,
                $to->sourceaction,
                (int) $USER->id
            );
        });
    }

    /**
     * Why a promotion cannot go where the form asks.
     *
     * @param stdClass $class
     * @param stdClass $to As promote() takes it
     * @param string $name Typed group name, trimmed
     * @return string Empty when it can
     */
    private function promotion_refusal(stdClass $class, stdClass $to, string $name): string {
        global $DB;

        if (!in_array($to->sourceaction, self::SOURCE_ACTIONS, true)) {
            return get_string('invaliddata', 'error');
        }
        if ($to->sourceaction === 'completedrole' && promotion_engine::get_completed_roleid() <= 0) {
            return get_string('promote_no_completed_role', 'local_meetinghouse_transcript');
        }
        if ($to->courseid === $class->courseid || !class_move_engine::course_allowed($to->courseid)) {
            return get_string('cc_err_destination', 'block_meetinghouse_admin');
        }
        $groups = $this->destination_groups([$to->courseid]);
        if ($to->groupid > 0) {
            return isset($groups[$to->groupid]) ? '' : get_string('cc_err_destination', 'block_meetinghouse_admin');
        }
        if ($name === '') {
            return get_string('promote_destgroup_missing', 'local_meetinghouse_transcript');
        }
        // The engine reuses a group of this name, so it has to be one the viewer could have picked.
        $same = $DB->get_records('groups', ['courseid' => $to->courseid, 'name' => $name], '', 'id');
        return array_diff_key($same, $groups)
            ? get_string('cc_err_groupname', 'block_meetinghouse_admin', s($name)) : '';
    }

    /**
     * Run a change of a class's students once, on the class the form showed.
     *
     * The class is read again under a lock of its own, so of two submits of
     * one form the second finds other students than its mark names and stops,
     * whichever browser it comes from.
     *
     * @param int $groupid
     * @param string $state
     * @param int[] $userids
     * @param callable $write Takes the class and the user ids; returns message and type
     * @return stdClass
     */
    private function change(int $groupid, string $state, array $userids, callable $write): stdClass {
        $class = $this->find($groupid);
        if (!$class) {
            return self::refused(get_string('cc_err_class', 'block_meetinghouse_admin'));
        }
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (!$userids) {
            return self::refused(get_string('no_students_selected', 'local_meetinghouse_transcript'));
        }

        $lock = \core\lock\lock_config::get_lock_factory('block_meetinghouse_admin')
            ->get_lock('currentcourses_' . $class->groupid, self::LOCK_TIMEOUT);
        if (!$lock) {
            return self::refused(get_string('cc_err_busy', 'block_meetinghouse_admin'));
        }
        try {
            $class = $this->find($groupid);
            if (!$class || self::state($class) !== $state || array_diff($userids, array_keys($class->students))) {
                return self::refused(get_string('cc_err_stale', 'block_meetinghouse_admin'));
            }
            $result = $write($class, $userids);
            $result->done = $result->type !== \core\output\notification::NOTIFY_ERROR;
            return $result;
        } finally {
            $lock->release();
        }
    }

    /**
     * Send a message to every student now in a class, from the viewer.
     *
     * @param int $groupid The class
     * @param string $token One-time token of the form; a second send of the same form is refused
     * @param string $subject
     * @param string $body Plain text
     * @return stdClass done (bool), message (HTML) and type (a notification type)
     */
    public function message(int $groupid, string $token, string $subject, string $body): stdClass {
        global $SESSION, $USER;

        $class = $this->find($groupid);
        if (!$class) {
            return self::refused(get_string('cc_err_class', 'block_meetinghouse_admin'));
        }
        require_capability(self::CAP_MESSAGE, \context_course::instance($class->courseid));
        $body = trim($body);
        if ($body === '') {
            return self::refused(get_string('cc_err_nobody', 'block_meetinghouse_admin'));
        }
        if (!$class->students) {
            return self::refused(get_string('cc_nostudents', 'block_meetinghouse_admin'));
        }
        // A session serves one request at a time, so the second submit reads what the first one wrote.
        $sent = $SESSION->block_meetinghouse_admin_ccsent ?? [];
        if ($token === '' || isset($sent[$token])) {
            return self::refused(get_string('cc_err_alreadysent', 'block_meetinghouse_admin'));
        }
        $SESSION->block_meetinghouse_admin_ccsent = array_slice($sent, -19, null, true) + [$token => true];

        $subject = trim($subject);
        if ($subject === '') {
            $subject = get_string('cc_message_subjectdefault', 'block_meetinghouse_admin', $class->plainname);
        }
        $count = 0;
        foreach (array_keys($class->students) as $userid) {
            $message = new \core\message\message();
            $message->component = 'block_meetinghouse_admin';
            $message->name = 'classmessage';
            $message->courseid = $class->courseid;
            $message->userfrom = $USER;
            $message->userto = $userid;
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html(s($body), false);
            $message->smallmessage = shorten_text($subject . ': ' . $body, 160);
            $message->notification = 1;
            $message->contexturl = new \moodle_url('/course/view.php', ['id' => $class->courseid]);
            $message->contexturlname = $class->coursename;
            if (message_send($message)) {
                $count++;
            }
        }
        $all = $count === count($class->students);
        return (object) [
            'done' => $count > 0,
            'message' => get_string('cc_message_sent', 'block_meetinghouse_admin', (object) [
                'sent' => $count,
                'total' => count($class->students),
                'class' => $class->name,
            ]),
            'type' => $all ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING,
        ];
    }

    /**
     * A refusal: nothing was changed.
     *
     * @param string $message
     * @return stdClass
     */
    private static function refused(string $message): stdClass {
        return (object) ['done' => false, 'message' => $message, 'type' => \core\output\notification::NOTIFY_ERROR];
    }
}
