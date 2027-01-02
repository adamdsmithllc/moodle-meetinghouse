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
 * Who is in which class group of a program's transcript course.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use stdClass;

/**
 * Who is in which class group of a program's transcript course.
 *
 * A student is in one class group, that of the class they are in now. One whose
 * class is over stays there until the next. One who has left every class of
 * the program stays as well, so that they can read their results, and gets the
 * former-student role beside the role the cohort sync gives, which takes them
 * off every list of current students.
 *
 * A teacher is in the group of each class they are on the schedule of, or cover
 * today, under a role that cannot edit. What is given here carries this
 * plugin's name, so only that is taken back; a role given by hand stays.
 *
 * Everything is read from the tables: Moodle's own group functions answer by
 * what the person asking may see.
 */
class transcript_course_people {
    /** The name on what this class gives. */
    public const COMPONENT = 'local_meetinghouse_transcript';

    /** Roles of the suite that carry the teacher archetype without teaching. */
    private const OFFICE_ROLES = ['pm_coordinator', 'pm_client', 'pm_leadteacher'];

    /** The name the hub puts on a place held for a day of cover. */
    private const COVER = 'local_meetinghouse_hub';

    /**
     * What would change in the groups and roles of a transcript course.
     *
     * @param int $cohortid
     * @param int $courseid The transcript course, 0 when it is still to be made
     * @param stdClass[] $slots key => {groupid (0 for a new one), classes (from program_classes, by group id)}
     * @param bool $willenrol Whether those who are not enrolled are about to be
     * @param int $onlyuser One person, 0 for everybody
     * @return stdClass {in, teachersin (slot key => user id => name), out, teachersout (group id => user id => name),
     *     former, notformer, roleoff (user id => name), leftout (list of {name, why})}
     */
    public static function plan(int $cohortid, int $courseid, array $slots, bool $willenrol, int $onlyuser = 0): stdClass {
        $plan = (object) ['in' => [], 'out' => [], 'teachersin' => [], 'teachersout' => [], 'former' => [], 'notformer' => [],
            'roleoff' => [], 'leftout' => []];
        $slotof = [];
        $classes = [];
        foreach ($slots as $key => $slot) {
            $classes += $slot->classes;
            $slotof += array_fill_keys(array_keys($slot->classes), $key);
        }
        $places = self::places($courseid, $onlyuser);
        $given = self::given_roles($courseid, $onlyuser);
        $students = self::cohort_members($cohortid, $onlyuser);
        $teaching = self::scheduled(array_keys($classes), $onlyuser);
        self::plan_students($plan, $courseid, $slots, $slotof, $classes, $students, $teaching, $places, $given, $willenrol);
        self::plan_teachers($plan, $courseid, $slots, $slotof, $students, $teaching, $places, $given);
        return $plan;
    }

    /**
     * How many changes a plan holds.
     *
     * @param stdClass $plan
     * @return int
     */
    public static function count(stdClass $plan): int {
        $count = count($plan->former) + count($plan->notformer) + count($plan->roleoff);
        foreach ([$plan->in, $plan->out, $plan->teachersin, $plan->teachersout] as $lists) {
            $count += array_sum(array_map('count', $lists));
        }
        return $count;
    }

    /**
     * Carry a plan out. Every slot has its group by now.
     *
     * @param int $courseid
     * @param stdClass[] $slots
     * @param stdClass $plan
     */
    public static function apply(int $courseid, array $slots, stdClass $plan): void {
        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->libdir . '/enrollib.php');

        $context = \context_course::instance($courseid);
        // In before out, so that nobody is without a group in between.
        foreach ($plan->in as $key => $people) {
            foreach (array_keys($people) as $userid) {
                groups_add_member($slots[$key]->groupid, $userid);
            }
        }
        foreach ($plan->teachersin as $key => $people) {
            foreach (array_keys($people) as $userid) {
                self::let_teach($courseid, $userid);
                groups_add_member($slots[$key]->groupid, $userid, self::COMPONENT);
            }
        }
        foreach ([$plan->out, $plan->teachersout] as $lists) {
            foreach ($lists as $groupid => $people) {
                foreach (array_keys($people) as $userid) {
                    groups_remove_member($groupid, $userid);
                }
            }
        }
        foreach (array_keys($plan->roleoff) as $userid) {
            foreach (self::noneditor_role_ids() as $roleid) {
                role_unassign($roleid, $userid, $context->id, self::COMPONENT);
            }
        }
        foreach (array_keys($plan->notformer) as $userid) {
            role_unassign_all(['userid' => $userid, 'contextid' => $context->id, 'component' => self::COMPONENT]);
        }
        foreach (array_keys($plan->former) as $userid) {
            role_assign(promotion_engine::get_completed_roleid(), $userid, $context->id, self::COMPONENT);
        }
    }

    // Students.

    /**
     * Put each student in the group of the class they are in now.
     *
     * @param stdClass $plan Filled in place
     * @param int $courseid
     * @param stdClass[] $slots
     * @param string[] $slotof class group id => slot key
     * @param stdClass[] $classes by class group id
     * @param string[] $students user id => name
     * @param stdClass $teaching from scheduled()
     * @param array $places from places()
     * @param array $given from given_roles()
     * @param bool $willenrol
     */
    private static function plan_students(
        stdClass $plan,
        int $courseid,
        array $slots,
        array $slotof,
        array $classes,
        array $students,
        stdClass $teaching,
        array $places,
        array $given,
        bool $willenrol
    ): void {
        global $DB;

        if (!$students) {
            return;
        }
        $now = self::class_of_each(array_keys($students), $classes, $teaching);
        $enrolled = [];
        if ($courseid && !$willenrol) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($students));
            $enrolled = array_flip($DB->get_fieldset_sql(
                "SELECT ue.userid FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE ue.userid $in AND e.courseid = ?",
                array_merge($params, [$courseid])
            ));
        }
        $formerrole = promotion_engine::get_completed_roleid();
        $slotgroups = array_flip(array_column($slots, 'groupid'));
        foreach ($students as $userid => $name) {
            $current = $now[$userid] ?? null;
            $held = $places[$userid] ?? [];
            if (!$willenrol && !isset($enrolled[$userid])) {
                $plan->leftout[] = self::left_out($name, 'notenrolled');
                continue;
            }
            if (isset($teaching->current[$userid]) && !$current) {
                // Listed by plan_teachers().
                continue;
            }
            if (!$current && !$held) {
                $plan->leftout[] = self::left_out($name, 'noclass');
                continue;
            }
            if (!$current && !array_intersect_key($held, $slotgroups)) {
                // The class their group stood for was deleted, and nobody left it.
                continue;
            }
            if ($current && $current->beside) {
                $plan->leftout[] = self::left_out(get_string('tcourse_twoclasses', self::COMPONENT, (object) [
                    'name' => $name,
                    'class' => $classes[$current->groupid]->name,
                    'others' => implode(', ', array_map(static fn($groupid) => $classes[$groupid]->name, $current->beside)),
                ]), 'twoclasses');
            }
            if ($current) {
                $key = $slotof[$current->groupid];
                if (!isset($held[$slots[$key]->groupid])) {
                    $plan->in[$key][$userid] = $name;
                }
                foreach (array_keys($held) as $groupid) {
                    if ($groupid !== $slots[$key]->groupid) {
                        $plan->out[$groupid][$userid] = $name;
                    }
                }
            }
            $former = !$current || $current->former;
            $hasmark = isset($given[$userid][$formerrole]);
            if ($former && !$formerrole) {
                $plan->leftout[] = self::left_out($name, 'noformerrole');
            } else if ($former && !$hasmark) {
                $plan->former[$userid] = $name;
            } else if (!$former && isset($given[$userid])) {
                $plan->notformer[$userid] = $name;
            }
        }
    }

    /**
     * The class each student is in now.
     *
     * A class they have left counts only when there is no other, a class that is
     * over only when there is none to come, and one to come only when none
     * is running. Of two that are left, the one joined last.
     *
     * Somebody who studies in one class and teaches another is a student of the first. Staff in a course who are
     * no students there, and somebody who finished and teaches now, are in none.
     *
     * @param int[] $userids
     * @param stdClass[] $classes by class group id
     * @param stdClass $teaching from scheduled()
     * @return stdClass[] user id => {groupid, former, beside (group ids of the other classes running now)}
     */
    private static function class_of_each(array $userids, array $classes, stdClass $teaching): array {
        global $DB;

        if (!$classes) {
            return [];
        }
        [$uin, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'ceu');
        [$gin, $gparams] = $DB->get_in_or_equal(array_keys($classes), SQL_PARAMS_NAMED, 'ceg');
        $rows = $DB->get_records_select(
            'groups_members',
            "userid $uin AND groupid $gin",
            $params + $gparams,
            '',
            'id, userid, groupid, timeadded'
        );
        $bycourse = [];
        foreach ($rows as $row) {
            $bycourse[$classes[$row->groupid]->courseid][(int) $row->userid] = (int) $row->userid;
        }
        $former = [];
        $staff = [];
        foreach ($bycourse as $courseid => $ids) {
            $former[$courseid] = student_status::former_in_course($courseid, $ids);
            $staff[$courseid] = self::staff($courseid, $ids);
        }
        $out = self::promoted_out($userids, array_keys($classes));
        $today = schedule_day::today();
        $best = [];
        $running = [];
        foreach ($rows as $row) {
            $class = $classes[$row->groupid];
            $userid = (int) $row->userid;
            if (isset($staff[$class->courseid][$userid]) || isset($teaching->current[$userid][$class->groupid])) {
                continue;
            }
            $left = isset($former[$class->courseid][$userid])
                || (isset($out[$userid][$class->groupid]) && $out[$userid][$class->groupid] >= (int) $row->timeadded);
            if ($left && isset($teaching->current[$userid])) {
                continue;
            }
            // The place somebody had as its teacher outlives the schedule row when they are a student of the course.
            $taught = isset($teaching->ended[$userid][$class->groupid]);
            if (!$left && !$taught && !$class->over && $class->start <= $today) {
                $running[$userid][] = $class->groupid;
            }
            $rank = [(int) !$left, (int) !$taught, $class->over ? 1 : ($class->start > $today ? 2 : 3), (int) $row->timeadded,
                $class->step, $class->groupid];
            if (!isset($best[$userid]) || $rank > $best[$userid]->rank) {
                $best[$userid] = (object) ['groupid' => $class->groupid, 'former' => $left, 'rank' => $rank];
            }
        }
        foreach ($best as $userid => $one) {
            $one->beside = array_values(array_diff($running[$userid] ?? [], [$one->groupid]));
        }
        return $best;
    }

    /**
     * Classes students were promoted out of and have not come back to.
     *
     * The former-student role is the whole course's. Somebody who starts again in another program's
     * class on the same course is a student of that course again, though not of the class they left.
     *
     * @param int[] $userids
     * @param int[] $groupids class groups
     * @return array user id => [class group id => when]
     */
    private static function promoted_out(array $userids, array $groupids): array {
        global $DB;

        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'pou');
        [$gin, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'pog');
        $params = $uparams + $gparams;
        $promotions = '{local_meetinghouse_transcript_promotions}';
        $latest = static function (string $sql) use ($DB, $params): array {
            $out = [];
            $rows = $DB->get_recordset_sql($sql, $params);
            foreach ($rows as $row) {
                $out[(int) $row->userid][(int) $row->groupid] = (int) $row->latest;
            }
            $rows->close();
            return $out;
        };
        $out = $latest("SELECT userid, sourcegroupid AS groupid, MAX(timepromoted) AS latest FROM $promotions
                         WHERE userid $uin AND sourcegroupid $gin AND sourceaction <> 'move' GROUP BY userid, sourcegroupid");
        if ($out) {
            $backs = [
                $latest("SELECT userid, destgroupid AS groupid, MAX(timepromoted) AS latest FROM $promotions
                          WHERE userid $uin AND destgroupid $gin GROUP BY userid, destgroupid"),
                $latest("SELECT userid, groupid, MAX(timeplaced) AS latest FROM {" . return_engine::TABLE . "}
                          WHERE userid $uin AND groupid $gin GROUP BY userid, groupid"),
            ];
            foreach ($backs as $back) {
                foreach ($back as $userid => $times) {
                    foreach ($times as $groupid => $time) {
                        if (isset($out[$userid][$groupid]) && $time > $out[$userid][$groupid]) {
                            unset($out[$userid][$groupid]);
                        }
                    }
                }
            }
        }
        return $out;
    }

    // Teachers.

    /**
     * Put each teacher in the groups of their classes, and out of those they no longer teach.
     *
     * @param stdClass $plan Filled in place
     * @param int $courseid
     * @param stdClass[] $slots
     * @param string[] $slotof class group id => slot key
     * @param string[] $students user id => name
     * @param stdClass $teaching from scheduled()
     * @param array $places from places()
     * @param array $given from given_roles()
     */
    private static function plan_teachers(
        stdClass $plan,
        int $courseid,
        array $slots,
        array $slotof,
        array $students,
        stdClass $teaching,
        array $places,
        array $given
    ): void {
        $teachers = array_diff_key($places, $students) + $teaching->current + $teaching->ended + array_diff_key($given, $students);
        $context = $courseid ? \context_course::instance($courseid) : null;
        $roles = $context ? self::roles_held($context, array_keys($teachers)) : [];
        $noneditors = self::noneditor_role_ids();
        $canenrol = !$courseid || self::manual_instance($courseid);
        $slotbygroup = [];
        foreach ($slots as $key => $slot) {
            $slotbygroup[$slot->groupid] = $key;
        }
        $names = self::names(array_keys($teachers));
        foreach ($names as $userid => $name) {
            $wanted = [];
            foreach (array_keys($teaching->current[$userid] ?? []) as $classgroupid) {
                $wanted[$slotof[$classgroupid]] = true;
            }
            if (isset($students[$userid])) {
                if ($wanted) {
                    $plan->leftout[] = self::left_out($name, 'teacherstudent');
                }
                continue;
            }
            $held = $places[$userid] ?? [];
            $onlyteaches = isset($roles[$userid]) && !array_diff($roles[$userid], $noneditors);
            foreach (array_keys($wanted) as $key) {
                if (isset($held[$slots[$key]->groupid])) {
                    continue;
                }
                if (!$canenrol && !is_enrolled($context, $userid)) {
                    $plan->leftout[] = self::left_out($name, 'nomanual');
                    break;
                }
                $plan->teachersin[$key][$userid] = $name;
            }
            foreach ($held as $groupid => $component) {
                $key = $slotbygroup[$groupid] ?? '';
                $ended = $key !== '' && array_intersect_key($teaching->ended[$userid] ?? [], $slots[$key]->classes);
                if (!isset($wanted[$key]) && ($component === self::COMPONENT || ($ended && $onlyteaches))) {
                    $plan->teachersout[$groupid][$userid] = $name;
                }
            }
            if (!$wanted && array_intersect_key($given[$userid] ?? [], array_flip($noneditors))) {
                $plan->roleoff[$userid] = $name;
            }
        }
    }

    /**
     * Who is on the hub's schedule of these classes, or was.
     *
     * A row that has not started yet counts, as it does for the hub, which
     * opens a class to its teacher on the day the row is made.
     *
     * @param int[] $groupids class groups
     * @param int $onlyuser
     * @return stdClass {current, ended}, each user id => class group id => true
     */
    private static function scheduled(array $groupids, int $onlyuser): stdClass {
        global $DB;

        $out = (object) ['current' => [], 'ended' => []];
        if (!$groupids || !$DB->get_manager()->table_exists('local_meetinghouse_hub_schedule')) {
            return $out;
        }
        [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'shg');
        [$in2, $params2] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'shc');
        [$live, $liveparams] = schedule_day::live_sql('sc.effectiveto');
        $who = $onlyuser ? 'AND sc.userid = :who1' : '';
        $who2 = $onlyuser ? 'AND gm.userid = :who2' : '';
        $rows = $DB->get_recordset_sql(
            "SELECT sc.userid, cl.groupid, CASE WHEN cl.status = 'active' AND $live THEN 1 ELSE 0 END AS live
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid
              WHERE cl.groupid $in $who
              UNION
             SELECT gm.userid, gm.groupid, 1 AS live
               FROM {groups_members} gm
              WHERE gm.groupid $in2 AND gm.component = :cover $who2",
            $params + $params2 + $liveparams + ['cover' => self::COVER]
                + ($onlyuser ? ['who1' => $onlyuser, 'who2' => $onlyuser] : [])
        );
        foreach ($rows as $row) {
            $out->{$row->live ? 'current' : 'ended'}[(int) $row->userid][(int) $row->groupid] = true;
        }
        $rows->close();
        return $out;
    }

    /**
     * Enroll a teacher and give the teaching role, whichever is missing.
     *
     * @param int $courseid
     * @param int $userid
     */
    private static function let_teach(int $courseid, int $userid): void {
        $context = \context_course::instance($courseid);
        if (!is_enrolled($context, $userid)) {
            enrol_get_plugin('manual')->enrol_user(self::manual_instance($courseid), $userid);
        }
        $teaching = array_keys(get_archetype_roles('teacher') + get_archetype_roles('editingteacher')
            + get_archetype_roles('manager'));
        $teaching = array_diff($teaching, self::office_role_ids());
        if (!array_intersect(self::roles_held($context, [$userid])[$userid] ?? [], $teaching)) {
            role_assign(self::teaching_role(), $userid, $context->id, self::COMPONENT);
        }
    }

    /**
     * The role a teacher gets in a transcript course: the one the hub gives, unless that one can edit.
     *
     * @return int
     */
    public static function teaching_role(): int {
        static $roleid = null;

        if ($roleid === null) {
            $roles = array_flip(self::noneditor_role_ids());
            $names = array_column(array_intersect_key(get_archetype_roles('teacher'), $roles), 'id', 'shortname');
            $hub = class_exists('\\local_meetinghouse_hub\\teaching_role')
                ? (int) \local_meetinghouse_hub\teaching_role::resolve() : 0;
            $roleid = (int) (isset($roles[$hub]) ? $hub : ($names['pm_teacher'] ?? $names['teacher'] ?? reset($names)));
        }
        return $roleid;
    }

    /**
     * The roles that teach and cannot edit.
     *
     * @return int[]
     */
    private static function noneditor_role_ids(): array {
        return array_map('intval', array_diff(array_keys(get_archetype_roles('teacher')), self::office_role_ids()));
    }

    /**
     * The suite's office roles.
     *
     * @return int[]
     */
    private static function office_role_ids(): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(self::OFFICE_ROLES);
        return $DB->get_fieldset_select('role', 'id', "shortname $in", $params);
    }

    /**
     * The course's manual enrollment method, if it is switched on.
     *
     * @param int $courseid
     * @return stdClass|null
     */
    private static function manual_instance(int $courseid): ?stdClass {
        global $DB;
        if (!enrol_is_enabled('manual')) {
            return null;
        }
        $found = $DB->get_records(
            'enrol',
            ['courseid' => $courseid, 'enrol' => 'manual', 'status' => ENROL_INSTANCE_ENABLED],
            'id',
            '*',
            0,
            1
        );
        return reset($found) ?: null;
    }

    // Lookups.

    /**
     * The class groups of the transcript course each person is in.
     *
     * @param int $courseid
     * @param int $onlyuser
     * @return array user id => [group id => the name on the place]
     */
    private static function places(int $courseid, int $onlyuser): array {
        global $DB;

        $groupids = $courseid ? array_keys(transcript_course::record_groups($courseid)) : [];
        if (!$groupids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($groupids);
        $where = "groupid $in" . ($onlyuser ? ' AND userid = ?' : '');
        $out = [];
        $rows = $DB->get_records_select('groups_members', $where, $onlyuser ? array_merge($params, [$onlyuser]) : $params);
        foreach ($rows as $row) {
            $out[(int) $row->userid][(int) $row->groupid] = (string) $row->component;
        }
        return $out;
    }

    /**
     * The students of the program.
     *
     * @param int $cohortid
     * @param int $onlyuser
     * @return string[] user id => name
     */
    private static function cohort_members(int $cohortid, int $onlyuser): array {
        global $DB;
        return self::names($DB->get_fieldset_select(
            'cohort_members',
            'userid',
            'cohortid = ?' . ($onlyuser ? ' AND userid = ?' : ''),
            $onlyuser ? [$cohortid, $onlyuser] : [$cohortid]
        ));
    }

    /**
     * Names of people, in order. Deleted accounts are left out.
     *
     * @param int[] $userids
     * @return string[] user id => name
     */
    public static function names(array $userids): array {
        global $DB;
        if (!$userids) {
            return [];
        }
        $users = $DB->get_records_list(
            'user',
            'id',
            $userids,
            'firstname, lastname, id',
            'id, deleted, ' . implode(', ', \core_user\fields::get_name_fields())
        );
        return array_map('fullname', array_filter($users, static fn($user) => !$user->deleted));
    }

    /**
     * People who hold a staff role in a course and no student's: staff who also study there are its students too.
     *
     * @param int $courseid
     * @param int[] $userids
     * @return array user id => true
     */
    private static function staff(int $courseid, array $userids): array {
        $staff = get_archetype_roles('teacher') + get_archetype_roles('editingteacher') + get_archetype_roles('manager');
        $students = promotion_engine::get_student_roleids();
        return array_fill_keys(array_keys(array_filter(
            self::roles_held(\context_course::instance($courseid), $userids),
            static fn($held) => array_intersect($held, array_keys($staff)) && !array_intersect($held, $students)
        )), true);
    }

    /**
     * The roles people hold in a course itself.
     *
     * @param \context_course $context
     * @param int[] $userids
     * @return array user id => role ids
     */
    private static function roles_held(\context_course $context, array $userids): array {
        global $DB;
        if (!$userids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($userids);
        $out = [];
        $rows = $DB->get_records_select('role_assignments', "userid $in AND contextid = ?", array_merge($params, [$context->id]));
        foreach ($rows as $row) {
            $out[(int) $row->userid][] = (int) $row->roleid;
        }
        return $out;
    }

    /**
     * The roles this class gave people.
     *
     * @param int $courseid
     * @param int $onlyuser
     * @return array user id => [role id => true]
     */
    private static function given_roles(int $courseid, int $onlyuser): array {
        global $DB;
        if (!$courseid) {
            return [];
        }
        $where = ['contextid' => \context_course::instance($courseid)->id, 'component' => self::COMPONENT]
            + ($onlyuser ? ['userid' => $onlyuser] : []);
        $out = [];
        foreach ($DB->get_records('role_assignments', $where) as $row) {
            $out[(int) $row->userid][(int) $row->roleid] = true;
        }
        return $out;
    }

    /**
     * Somebody a plan leaves out.
     *
     * @param string $name
     * @param string $why Last part of the string that says why
     * @return stdClass
     */
    public static function left_out(string $name, string $why): stdClass {
        return (object) ['name' => $name, 'why' => get_string('tcourse_out_' . $why, 'local_meetinghouse_transcript')];
    }
}
