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
 * Withdraw teaching access when a class ends.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Withdraw teaching access when a class ends.
 *
 * Assigning a teacher to a class grants three things: a course enrolment,
 * a teaching role at the course context, and membership of the class
 * group. Ending a class only closed the schedule rows, so all three
 * outlived it. The residue is not cosmetic: a teaching role on
 * a level shell lets its holder take attendance for cohorts they have never
 * taught, and group membership puts them in the student body of class lists
 * and exam populations.
 *
 * What this does and does not touch:
 *
 *   - Group membership of the ending class's group: removed.
 *   - The hub's teaching role (teaching_role::resolve(), the role
 *     assignment grants) at the course context: unassigned. No other role
 *     is touched, whatever its archetype: the suite's coordinator and
 *     client roles carry the teacher archetype, and someone holding one of
 *     them who also teaches a class must keep it when the class ends.
 *     Any other teaching role the user holds in the course, or inherits
 *     from a category or the site, is reported in the plan as kept, not
 *     withdrawn, since it still carries the class's capabilities.
 *   - Course enrolment: LEFT ALONE. An enrolment carrying no role grants
 *     no capability, and unenrolling is the one step here that can destroy
 *     data, so it stays a human decision.
 *
 * Nothing is withdrawn while another schedule row on a live class still
 * justifies it, whether that row is in force today or starts later.
 * Assignment grants access on the day the row is created, so a teacher
 * who takes two classes in one course, or is pre-scheduled for the next
 * one, keeps everything when the current one ends.
 *
 * Two categories are never touched at all. Role assignments carrying a
 * component tag belong to whatever plugin set them - coverage grants are
 * tagged local_meetinghouse_hub and are the cleanup task's business, not ours.
 * And anyone holding a student role in the course is a learner there:
 * staff may enrol in classes, and a member of staff who both
 * teaches and studies must not lose their student footing when the class
 * they teach closes.
 */
class closeout {
    /**
     * Work out what ending this class should withdraw, without writing.
     *
     * @param int $classid local_meetinghouse_hub_classes.id
     * @param int|null $onlyuserid One teacher leaving a class that goes on;
     *                 their schedule rows may already be gone, so the id is
     *                 taken as given. Null plans for everyone on the class.
     * @return array List of ['userid','fullname','action','detail'] rows.
     */
    public static function plan(int $classid, ?int $onlyuserid = null): array {
        global $DB;

        $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid]);
        if (!$class) {
            return [];
        }

        $courseid = (int) $class->courseid;
        $groupid = (int) $class->groupid;
        // The group may have been deleted under the class; the id still
        // names it in the plan.
        $groupname = $DB->get_field('groups', 'name', ['id' => $groupid]);
        $grouplabel = ($groupname === false || $groupname === null) ? '#' . $groupid : $groupname;

        $userids = $onlyuserid !== null ? [$onlyuserid] : $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {local_meetinghouse_hub_schedule}
              WHERE classid = :classid",
            ['classid' => $classid]
        );
        if (empty($userids)) {
            return [];
        }

        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return [];
        }

        $teachroleids = self::teaching_role_ids();
        $otherroleids = array_values(array_diff(self::teacher_archetype_role_ids(), $teachroleids));
        $reportroleids = array_merge($teachroleids, $otherroleids);
        $studentroleids = self::student_role_ids();
        $parentctxids = $context->get_parent_context_ids();
        $plan = [];

        foreach ($userids as $uid) {
            $uid = (int) $uid;
            $user = $DB->get_record(
                'user',
                ['id' => $uid],
                'id, username, deleted, ' . implode(', ', \core_user\fields::get_name_fields())
            );
            if (!$user || $user->deleted) {
                continue;
            }
            $name = fullname($user) . ' (' . $user->username . ')';

            $islearner = !empty($studentroleids) && $DB->record_exists_select(
                'role_assignments',
                'contextid = :ctx AND userid = :uid AND roleid ' . self::in_list($studentroleids),
                ['ctx' => $context->id, 'uid' => $uid]
            );

            // Group membership goes unless another live class keeps them
            // in this same group, or they are a learner in this course.
            // Read from groups_members itself: groups_is_member() answers by the
            // asking user's group visibility, and the place's tag matters here.
            $place = $DB->get_record('groups_members', ['groupid' => $groupid, 'userid' => $uid]);
            $covering = $place ? coverage::covering_today($uid, $groupid) : null;
            if ($place) {
                if ($place->component === coverage::COMPONENT) {
                    // A place held as someone's cover is the coverage task's to take.
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'skip',
                        get_string('closeout_coverplace', 'local_meetinghouse_hub', $grouplabel)
                    );
                } else if ($islearner) {
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'skip',
                        get_string('closeout_ingroupstudent', 'local_meetinghouse_hub', $grouplabel)
                    );
                } else if (self::has_other_live_row($uid, $classid, 'groupid', $groupid)) {
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'skip',
                        get_string('closeout_otherliveclass', 'local_meetinghouse_hub', $grouplabel)
                    );
                } else if ($covering) {
                    // They cover this class today: the place becomes the cover's,
                    // so the coverage task takes it the day after, not now.
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'covertag',
                        get_string('closeout_covertoday', 'local_meetinghouse_hub', $grouplabel),
                        0,
                        $covering
                    );
                } else {
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'removegroup',
                        get_string('closeout_removegroup', 'local_meetinghouse_hub', $grouplabel)
                    );
                }
            }

            // The teaching role goes unless another live class in this
            // course keeps it.
            if (!empty($teachroleids)) {
                $held = $DB->get_records_select(
                    'role_assignments',
                    'contextid = :ctx AND userid = :uid AND roleid ' . self::in_list($teachroleids),
                    ['ctx' => $context->id, 'uid' => $uid]
                );
                foreach ($held as $ra) {
                    if ($ra->component !== '') {
                        $plan[] = self::row(
                            $uid,
                            $name,
                            'skip',
                            get_string(
                                'closeout_roleowned',
                                'local_meetinghouse_hub',
                                (object) ['role' => self::role_name((int) $ra->roleid), 'component' => $ra->component]
                            )
                        );
                        continue;
                    }
                    if (self::has_other_live_row($uid, $classid, 'courseid', $courseid)) {
                        $plan[] = self::row(
                            $uid,
                            $name,
                            'skip',
                            get_string(
                                'closeout_rolekeptelsewhere',
                                'local_meetinghouse_hub',
                                self::role_name((int) $ra->roleid)
                            )
                        );
                        continue;
                    }
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'unassign',
                        get_string('closeout_unassign', 'local_meetinghouse_hub', self::role_name((int) $ra->roleid)),
                        (int) $ra->roleid
                    );
                }
            }

            // Any other teaching role here was not granted by this class,
            // but it still carries the class's capabilities, so the plan
            // says the withdrawal stops short of it. Grants from the role
            // id 4 fallback that assignment used before 2026092500 land here.
            if (!empty($otherroleids)) {
                $kept = $DB->get_records_select(
                    'role_assignments',
                    'contextid = :ctx AND userid = :uid AND roleid ' . self::in_list($otherroleids),
                    ['ctx' => $context->id, 'uid' => $uid]
                );
                foreach ($kept as $ra) {
                    $plan[] = self::row($uid, $name, 'skip', $ra->component !== ''
                        ? get_string(
                            'closeout_rolenothubtagged',
                            'local_meetinghouse_hub',
                            (object) ['role' => self::role_name((int) $ra->roleid), 'component' => $ra->component]
                        )
                        : get_string('closeout_rolenothub', 'local_meetinghouse_hub', self::role_name((int) $ra->roleid)));
                }
            }

            // A teaching role inherited from the category or the site was
            // never granted by the hub, so it is not ours to withdraw. It
            // still keeps the capability alive in this course, and whoever
            // reads the plan should know the withdrawal stops short of it.
            if (!empty($parentctxids) && !empty($reportroleids)) {
                $inherited = $DB->get_records_select(
                    'role_assignments',
                    'contextid ' . self::in_list($parentctxids)
                    . ' AND userid = :uid AND roleid ' . self::in_list($reportroleids),
                    ['uid' => $uid]
                );
                foreach ($inherited as $ra) {
                    $plan[] = self::row(
                        $uid,
                        $name,
                        'skip',
                        get_string('closeout_roleinherited', 'local_meetinghouse_hub', (object) [
                            'role' => self::role_name((int) $ra->roleid),
                            'context' => self::context_label((int) $ra->contextid),
                        ])
                    );
                }
            }
        }

        return $plan;
    }

    /**
     * Carry out a plan produced by plan().
     *
     * @param int $classid
     * @param array $plan
     * @return string[] One line per write performed.
     */
    public static function apply(int $classid, array $plan): array {
        global $DB;

        $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid]);
        if (!$class) {
            return [];
        }
        $context = \context_course::instance((int) $class->courseid, IGNORE_MISSING);
        if (!$context) {
            return [];
        }

        global $CFG;
        require_once($CFG->dirroot . '/group/lib.php');

        $done = [];
        $covertag = [];
        foreach ($plan as $p) {
            if ($p['action'] === 'covertag' && !empty($p['coverageid'])) {
                $DB->set_field('groups_members', 'component', coverage::COMPONENT, [
                    'groupid' => (int) $class->groupid, 'userid' => (int) $p['userid'],
                ]);
                $DB->set_field('groups_members', 'itemid', (int) $p['coverageid'], [
                    'groupid' => (int) $class->groupid, 'userid' => (int) $p['userid'],
                ]);
                $covertag[(int) $p['coverageid']] = true;
                $done[] = get_string(
                    'closeout_line',
                    'local_meetinghouse_hub',
                    (object) ['name' => $p['fullname'], 'detail' => $p['detail']]
                );
            } else if ($p['action'] === 'removegroup') {
                groups_remove_member((int) $class->groupid, (int) $p['userid']);
                $done[] = get_string(
                    'closeout_line',
                    'local_meetinghouse_hub',
                    (object) ['name' => $p['fullname'], 'detail' => $p['detail']]
                );
            } else if ($p['action'] === 'unassign' && !empty($p['roleid'])) {
                role_unassign((int) $p['roleid'], (int) $p['userid'], $context->id);
                $done[] = get_string(
                    'closeout_line',
                    'local_meetinghouse_hub',
                    (object) ['name' => $p['fullname'], 'detail' => $p['detail']]
                );
            }
        }
        // The cover's own access to the class (the tagged course role) is put
        // back, should the teaching role just withdrawn have been all it had.
        foreach (array_keys($covertag) as $coverageid) {
            coverage::grant($coverageid);
        }
        transcript_link::class_changed((int) $class->groupid);
        return $done;
    }

    /**
     * End a class: its register, its schedule rows and the access they held open.
     *
     * The one way a class ends, for the End button and for the nightly task alike. A class without an end
     * date ends today. Schedule rows end with the class's last day when that is past, or yesterday, so they
     * read as ended at once.
     *
     * @param int $classid
     * @param bool $onlyifover Leave the class alone unless its last day is past. The task reads the class
     *     again here, so an end date moved on in the meantime keeps it running.
     * @return string[]|null One line per write; null when the class was not ended
     */
    public static function end_class(int $classid, bool $onlyifover = false): ?array {
        global $DB;

        $today = \local_meetinghouse_core\schedule_day::today();
        $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid]);
        if (!$class || $class->status === 'ended' || ($onlyifover && (!$class->enddate || $class->enddate >= $today))) {
            return null;
        }
        $now = time();
        $class->status = 'ended';
        // A class end date is the midnight of its last day, as a date field gives it.
        $class->enddate = $class->enddate ?: $today;
        $class->timemodified = $now;
        $DB->update_record('local_meetinghouse_hub_classes', $class);
        if ($class->attendanceid) {
            class_register::sync($class, (int) $class->attendanceid);
        }

        // The plan names everyone with a row on the class, so it is drawn before rows that never started are removed.
        $plan = self::plan($classid);
        if ($class->enddate < $today) {
            $DB->execute(
                "UPDATE {local_meetinghouse_hub_schedule}
                    SET effectiveto = :lastday, timemodified = :now
                  WHERE classid = :classid AND effectivefrom <= :lastday2
                    AND (effectiveto IS NULL OR effectiveto = 0 OR effectiveto > :lastday3)",
                ['lastday' => $class->enddate, 'now' => $now, 'classid' => $classid,
                    'lastday2' => $class->enddate, 'lastday3' => $class->enddate]
            );
        }
        // A row that has started ends yesterday and reads as ended at once; one that never started goes.
        schedule_writer::end_rows(
            $DB->get_fieldset_select('local_meetinghouse_hub_schedule', 'id', 'classid = :classid', ['classid' => $classid]),
            null,
            false
        );

        // Left behind, the group membership and the course-level teaching role outlive the class and let their
        // holder take attendance for whichever cohort occupies the level shell next.
        return self::apply($classid, $plan);
    }

    /**
     * Whether an edit moves the end of an ended class to a later day, one it can still run on.
     *
     * @param \stdClass $class As it was before the edit
     * @param int $newend Its new end date, 0 for none
     * @return bool
     */
    public static function is_run_on(\stdClass $class, int $newend): bool {
        $oldend = (int) $class->enddate;
        return $class->status === 'ended' && $oldend > 0
            && (!$newend || ($newend > $oldend && $newend >= \local_meetinghouse_core\schedule_day::today()));
    }

    /**
     * Why an ended class cannot run on.
     *
     * @param \stdClass $class
     * @return string A sentence, '' when it can
     */
    public static function run_on_refusal(\stdClass $class): string {
        global $DB;
        if (!$class->groupid || !$DB->record_exists('groups', ['id' => $class->groupid])) {
            return get_string('class_runson_nogroup', 'local_meetinghouse_hub');
        }
        return $DB->record_exists('local_meetinghouse_hub_classes', ['courseid' => $class->courseid,
            'groupid' => $class->groupid, 'shiftid' => $class->shiftid, 'status' => 'active'])
            ? get_string('class_runson_other', 'local_meetinghouse_hub') : '';
    }

    /**
     * Put the teachers of an ended class back, now that it runs on: the other side of end_class().
     *
     * The class is active again and its register is in line with it. Those who were on its schedule to the end get
     * their rows and their access back. Somebody who left it earlier does not, nor does somebody who has been
     * given another class at that time since.
     *
     * @param \stdClass $class
     * @param int $stopped The day it had stopped, from class_register::stopped_on()
     * @return \stdClass back (names), left (lines: who was not put back, and why), both as HTML
     */
    public static function run_on(\stdClass $class, int $stopped): \stdClass {
        global $DB;

        $out = (object) ['back' => [], 'left' => []];
        $rows = $DB->get_records_select(
            'local_meetinghouse_hub_schedule',
            'classid = ? AND effectiveto >= ?',
            [$class->id, \local_meetinghouse_core\schedule_day::day_before(
                \local_meetinghouse_core\schedule_day::midnight($stopped)
            )],
            'userid, dayofweek, id'
        );
        // Ended by hand, its rows end the day before; ended by its date, on it.
        $last = $rows ? max(array_map('intval', array_column($rows, 'effectiveto'))) : 0;
        $byuser = [];
        foreach ($rows as $row) {
            if ((int) $row->effectiveto === $last) {
                $byuser[(int) $row->userid][] = $row;
            }
        }
        foreach ($byuser as $userid => $theirs) {
            $user = \core_user::get_user($userid);
            if (!$user || $user->deleted) {
                continue;
            }
            $name = s(fullname($user));
            if (!schedule_writer::can_enrol($class, $userid)) {
                $out->left[] = get_string('class_runson_noenrol', 'local_meetinghouse_hub', $name);
                continue;
            }
            $taken = self::reopen_rows($class, $userid, $theirs, $stopped);
            foreach ($taken as $conflict) {
                $out->left[] = $name . ': ' . $conflict;
            }
            if (count($taken) < count($theirs)) {
                schedule_writer::open_access($class, $userid);
                $out->back[$userid] = $name;
            }
        }
        roster::reset_cache();
        transcript_link::class_changed((int) $class->groupid);
        return $out;
    }

    /**
     * Let a teacher's rows on a class that runs on go on with it, but for those at a time they were given another
     * class for since it stopped.
     *
     * @param \stdClass $class
     * @param int $userid
     * @param \stdClass[] $rows
     * @param int $stopped
     * @return string[] One line for each row left as it was
     */
    private static function reopen_rows(\stdClass $class, int $userid, array $rows, int $stopped): array {
        global $DB;

        $end = (int) $class->enddate ?: null;
        $before = $DB->get_fieldset_select(
            'local_meetinghouse_hub_schedule',
            'id',
            'userid = ? AND effectivefrom <= ?',
            [$userid, $stopped]
        );
        $conflicts = [];
        $taken = [];
        foreach ($rows as $row) {
            $dow = (int) $row->dayofweek;
            $first = schedule_writer::first_on_or_after(\local_meetinghouse_core\schedule_day::today(), $dow);
            $conflicts[$dow] ??= schedule_writer::conflicts($class, $userid, $dow, $first, $end, $before);
            if (isset($conflicts[$dow][(int) $row->timeslotid])) {
                $taken[] = $conflicts[$dow][(int) $row->timeslotid];
                continue;
            }
            $DB->update_record('local_meetinghouse_hub_schedule', (object) ['id' => $row->id, 'effectiveto' => $end,
                'timemodified' => time()]);
        }
        return $taken;
    }

    /**
     * Running classes whose last day is past.
     *
     * @return \stdClass[] id, enddate, groupname, coursename
     */
    public static function due(): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT cl.id, cl.enddate, g.name AS groupname, c.shortname AS coursename
               FROM {local_meetinghouse_hub_classes} cl
          LEFT JOIN {groups} g ON g.id = cl.groupid
          LEFT JOIN {course} c ON c.id = cl.courseid
              WHERE cl.status = 'active' AND cl.enddate > 0 AND cl.enddate < :today
           ORDER BY cl.enddate, cl.id",
            ['today' => \local_meetinghouse_core\schedule_day::today()]
        );
    }

    /**
     * Plan and apply in one call. Used when a class is deleted or an edit ends it.
     *
     * @param int $classid
     * @return string[]
     */
    public static function run(int $classid): array {
        return self::apply($classid, self::plan($classid));
    }

    /**
     * Close out one teacher's part in a class after their schedule rows were
     * deleted or ended. A row still in force on the class, such as another
     * day of the same class, means they are still teaching it.
     *
     * @param int $userid
     * @param int $classid
     * @return string[]
     */
    public static function release(int $userid, int $classid): array {
        global $DB;

        [$livesql, $params] = \local_meetinghouse_core\schedule_day::live_sql('effectiveto');
        $stillteaching = $DB->record_exists_select(
            'local_meetinghouse_hub_schedule',
            "userid = :uid AND classid = :classid AND $livesql",
            ['uid' => $userid, 'classid' => $classid] + $params
        );
        return $stillteaching ? [] : self::apply($classid, self::plan($classid, $userid));
    }

    /**
     * Withdraw what schedule rows that ended lately held open.
     *
     * A row ended at a later date (the Week Board's start date) keeps its
     * teacher's access through its last day, so the nightly task releases it
     * here once that day has passed, by release()'s own rules: nothing goes
     * while another row still needs it. Only rows on active classes count,
     * since ending a class withdraws its own; and only rows whose last day was
     * in the last 7 days, so the task stays small and a missed night is
     * caught up within the week.
     *
     * @param int|null $today midnight of today; null for the real today
     * @return array[] one entry per withdrawal: userid, classid, line
     */
    public static function release_lapsed(?int $today = null): array {
        global $DB;

        $today = $today ?? \local_meetinghouse_core\schedule_day::today();
        $since = $today;
        for ($i = 0; $i < 7; $i++) {
            $since = \local_meetinghouse_core\schedule_day::day_before($since);
        }
        $pairs = $DB->get_records_sql(
            "SELECT DISTINCT " . $DB->sql_concat('sc.userid', "'-'", 'sc.classid') . " AS pk, sc.userid, sc.classid
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid
              WHERE cl.status = 'active'
                AND sc.effectiveto IS NOT NULL AND sc.effectiveto > 0
                AND sc.effectiveto < :today AND sc.effectiveto >= :since
           ORDER BY sc.userid, sc.classid",
            ['today' => $today, 'since' => $since]
        );
        $done = [];
        foreach ($pairs as $pair) {
            foreach (self::release((int) $pair->userid, (int) $pair->classid) as $line) {
                $done[] = ['userid' => (int) $pair->userid, 'classid' => (int) $pair->classid, 'line' => $line];
            }
        }
        return $done;
    }

    /**
     * The clause an operator's notice adds, naming every grant withdrawn.
     *
     * @param string[] $withdrawn
     * @return string Empty when nothing was withdrawn.
     */
    public static function notice(array $withdrawn): string {
        if (empty($withdrawn)) {
            return '';
        }
        $a = (object) ['count' => count($withdrawn), 'lines' => s(implode('; ', $withdrawn))];
        return ' ' . get_string(
            count($withdrawn) === 1 ? 'closeoutwithdrewone' : 'closeoutwithdrew',
            'local_meetinghouse_hub',
            $a
        );
    }

    // Internals.

    /**
     * Is there another schedule row, on a different and still active class,
     * that keeps this user attached to the given course or group?
     *
     * A row that has not started yet counts: assignment grants the
     * enrolment, role and group membership the day the row is created, so
     * a teacher pre-scheduled for the next class must not lose them when
     * the current one ends. Only a row already closed is spent.
     *
     * @param int $userid
     * @param int $excludeclassid
     * @param string $field 'courseid' or 'groupid'
     * @param int $value
     */
    private static function has_other_live_row(
        int $userid,
        int $excludeclassid,
        string $field,
        int $value
    ): bool {
        global $DB;

        if ($field !== 'courseid' && $field !== 'groupid') {
            return false;
        }
        [$livesql, $liveparams] = \local_meetinghouse_core\schedule_day::live_sql('sc.effectiveto');
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid
              WHERE sc.userid = :uid
                AND sc.classid <> :exclude
                AND cl.status = 'active'
                AND cl.$field = :value
                AND $livesql",
            ['uid' => $userid, 'exclude' => $excludeclassid, 'value' => $value] + $liveparams
        );
    }

    /**
     * The role closeout may withdraw: exactly the one assignment grants.
     *
     * @return int[] Empty when no teaching role resolves; assignment then
     *               refuses to grant one. Grants made before 2026092500
     *               through the removed role id 4 fallback are not
     *               withdrawn; the plan lists them as kept rows.
     */
    private static function teaching_role_ids(): array {
        $roleid = teaching_role::resolve();
        return $roleid ? [$roleid] : [];
    }

    /**
     * Role ids carrying the editingteacher or teacher archetype. The plan
     * reports these as kept; only teaching_role_ids() is ever withdrawn.
     *
     * @return int[]
     */
    private static function teacher_archetype_role_ids(): array {
        $roles = get_archetype_roles('editingteacher') + get_archetype_roles('teacher');
        return array_values(array_map(static fn($r) => (int) $r->id, $roles));
    }

    /**
     * Role ids carrying the student archetype.
     *
     * @return int[]
     */
    private static function student_role_ids(): array {
        $roles = get_archetype_roles('student');
        return array_values(array_map(static fn($r) => (int) $r->id, $roles));
    }

    /**
     * Inline integer IN list. Values come from role ids we just read from
     * the roles table, never from user input.
     *
     * @param int[] $ids
     */
    private static function in_list(array $ids): string {
        return 'IN (' . implode(',', array_map('intval', $ids)) . ')';
    }

    /**
     * A role's shortname, or role#id when the role is gone.
     *
     * @param int $roleid
     * @return string
     */
    private static function role_name(int $roleid): string {
        global $DB;
        $shortname = $DB->get_field('role', 'shortname', ['id' => $roleid]);
        return $shortname ?: ('role#' . $roleid);
    }

    /**
     * A context's name, or context#id when the context is gone.
     *
     * @param int $contextid
     * @return string
     */
    private static function context_label(int $contextid): string {
        $ctx = \context::instance_by_id($contextid, IGNORE_MISSING);
        return $ctx ? $ctx->get_context_name(true, true) : ('context#' . $contextid);
    }

    /**
     * One line of the closeout report.
     *
     * @param int $userid
     * @param string $fullname
     * @param string $action
     * @param string $detail
     * @param int $roleid
     * @param int $coverageid the coverage row a place is handed to (covertag)
     * @return array{userid:int,fullname:string,action:string,detail:string,roleid:int,coverageid:int}
     */
    private static function row(
        int $userid,
        string $fullname,
        string $action,
        string $detail,
        int $roleid = 0,
        int $coverageid = 0
    ): array {
        return [
            'userid' => $userid,
            'fullname' => $fullname,
            'action' => $action,
            'detail' => $detail,
            'roleid' => $roleid,
            'coverageid' => $coverageid,
        ];
    }
}
