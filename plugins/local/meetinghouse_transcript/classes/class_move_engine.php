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
 * Moving and promoting students between class groups.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use core\output\notification;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/cohort/lib.php');
require_once($CFG->libdir . '/enrollib.php');

/**
 * Moving and promoting students between class groups.
 *
 * Every page that moves a student within a course or promotes one into
 * another course writes through here, so the enrolment, the class group, the
 * cohort, the attendance marks, the exam grades and the history row always
 * change together and in the same way. The caller checks the viewer's right
 * and that each group and student belongs to the viewer's school.
 */
class class_move_engine {
    /** @var string[] What a promotion can do with the course left behind. */
    public const SOURCE_ACTIONS = ['keep', 'completedrole', 'completed', 'unenrol'];

    /** @var array<int,int[]|null> Cached result of course_ids(), by viewer. */
    private static array $courseids = [];

    /**
     * Course ids a school member may pick: courses where one of the school's
     * students is enrolled, plus courses that sync one of the school's cohorts
     * (a level the school is moving into may hold no student yet). Null for a
     * site admin, who may pick any course; empty for a member of no school.
     *
     * @return int[]|null
     */
    public static function course_ids(): ?array {
        global $DB, $USER;
        $viewer = (int) $USER->id;
        if (array_key_exists($viewer, self::$courseids)) {
            return self::$courseids[$viewer];
        }
        if (!school_scope::is_scoped()) {
            return self::$courseids[$viewer] = null;
        }
        $cohortids = school_scope::cohort_ids();
        if (!$cohortids) {
            return self::$courseids[$viewer] = [];
        }
        [$insql1, $params1] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'gca');
        [$insql2, $params2] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'gcb');
        self::$courseids[$viewer] = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT e.courseid
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
               JOIN {cohort_members} cm ON cm.userid = ue.userid
              WHERE cm.cohortid $insql1
              UNION
             SELECT DISTINCT e.courseid
               FROM {enrol} e
              WHERE e.enrol = 'cohort' AND e.customint1 $insql2",
            $params1 + $params2
        ));
        return self::$courseids[$viewer];
    }

    /**
     * May the viewer act on this course? On a transcript course nobody does: no class studies there.
     *
     * @param int $courseid Course id
     * @return bool
     */
    public static function course_allowed(int $courseid): bool {
        if ($courseid <= 0 || $courseid == SITEID) {
            return false;
        }
        $ids = self::course_ids();
        return ($ids === null || in_array($courseid, $ids, true)) && !transcript_course::cohorts_for_courses([$courseid]);
    }

    /**
     * SQL that holds groups to those the viewer may move students out of or into.
     *
     * On a course two schools share, a school member gets the groups holding
     * their own students. A group with no student yet belongs to nobody, so it
     * counts only where no other school's student studies. The groups of a transcript
     * course are nobody's to choose: they follow the classes.
     *
     * @param string $group Column with the group id
     * @param string $course Column with the group's course id
     * @return array [SQL, named parameters]
     */
    public static function groups_sql(string $group = 'g.id', string $course = 'g.courseid'): array {
        global $DB;
        $isclass = transcript_course::not_record_group_sql($group);
        if (!school_scope::is_scoped()) {
            return [$isclass, []];
        }
        $cohortids = school_scope::cohort_ids() ?: [0];
        [$own, $ownparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'mgo');
        [$foreign, $foreignparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'mgf', false);
        $staff = \local_meetinghouse_core\staff_cohort::name();
        return ["$isclass AND (EXISTS (SELECT 1
                           FROM {groups_members} ogm
                           JOIN {cohort_members} ocm ON ocm.userid = ogm.userid AND ocm.cohortid $own
                           JOIN {cohort} oc ON oc.id = ocm.cohortid AND oc.name <> :mgstaff1
                          WHERE ogm.groupid = $group)
                  OR (NOT EXISTS (SELECT 1
                                    FROM {groups_members} egm
                                    JOIN {cohort_members} ecm ON ecm.userid = egm.userid
                                    JOIN {cohort} ec ON ec.id = ecm.cohortid AND ec.name <> :mgstaff2
                                   WHERE egm.groupid = $group)
                      AND NOT EXISTS (SELECT 1
                                        FROM {enrol} fe
                                        JOIN {user_enrolments} fue ON fue.enrolid = fe.id
                                        JOIN {cohort_members} fcm ON fcm.userid = fue.userid
                                        JOIN {local_meetinghouse_transcript_tenant_cohorts} ftc ON ftc.cohortid = fcm.cohortid
                                       WHERE fe.courseid = $course AND ftc.cohortid $foreign)))",
            $ownparams + $foreignparams + ['mgstaff1' => $staff, 'mgstaff2' => $staff]];
    }

    /**
     * Groups of a course the viewer may move students out of or into.
     *
     * @param int $courseid
     * @return stdClass[] id => group, by name
     */
    public static function course_groups(int $courseid): array {
        global $DB;
        [$sql, $params] = self::groups_sql();
        $allowed = $DB->get_fieldset_sql(
            "SELECT g.id FROM {groups} g WHERE g.courseid = :mgcourse AND $sql",
            ['mgcourse' => $courseid] + $params
        );
        return array_intersect_key(groups_get_all_groups($courseid), array_flip($allowed));
    }

    /**
     * The cohort a promoted student must join for the new class to see them.
     *
     * Exam rosters require membership of the scheme's own cohort. The student keeps
     * their old cohort too, since the finished level's scheme still reads it.
     *
     * @param int $groupid Destination class group
     * @param int $userid
     * @return int Cohort id; 0 when they already belong, or the class serves several and nothing says which
     */
    public static function cohort_to_join(int $groupid, int $userid): int {
        global $DB;
        $cohortids = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT s.cohortid
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
              WHERE sg.groupid = :groupid",
            ['groupid' => $groupid]
        ));
        if (!$cohortids) {
            $cohortids = array_filter(array_map('intval', $DB->get_fieldset_select(
                'mhattendance',
                'cohortid',
                'groupid = ?',
                [$groupid]
            ))) ?: array_map('intval', $DB->get_fieldset_select(
                'local_meetinghouse_transcript_course_classes',
                'cohortid',
                'classgroupid = ?',
                [$groupid]
            ));
        }
        foreach ($cohortids as $cohortid) {
            if ($DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
                return 0;
            }
        }
        if (count($cohortids) !== 1) {
            return 0;
        }
        $cohortid = (int) reset($cohortids);
        return school_scope::can_see_cohort($cohortid) ? $cohortid : 0;
    }

    /**
     * Tell the coordinator what a group still lacks to run as a class.
     *
     * @param int $groupid
     */
    public static function warn_not_class(int $groupid): void {
        if ($groupid > 0 && class_exists('\\local_meetinghouse_hub\\class_register')) {
            $missing = \local_meetinghouse_hub\class_register::missing_notice($groupid);
            if ($missing !== '') {
                \core\notification::warning($missing);
            }
        }
    }

    /**
     * Move students to another class group of the same course.
     *
     * @param int[] $userids
     * @param stdClass $fromgroup Group record
     * @param stdClass $togroup Group record
     * @param int $actorid Who moves them
     * @return stdClass moved (count), message (HTML) and type (a notification type) for the redirect
     */
    public static function move(array $userids, stdClass $fromgroup, stdClass $togroup, int $actorid): stdClass {
        global $DB;

        $fromgroupid = (int) $fromgroup->id;
        $togroupid = (int) $togroup->id;
        $moved = 0;
        $marksmoved = 0;
        $gradesmoved = 0;
        $leftbehind = [];
        $batch = grade_transfer_engine::new_batch();
        foreach ($userids as $uid) {
            $uid = (int) $uid;
            // Remove from old group.
            if (groups_is_member($fromgroupid, $uid)) {
                groups_remove_member($fromgroupid, $uid);
            }
            // Add to new group.
            if (!groups_is_member($togroupid, $uid)) {
                groups_add_member($togroupid, $uid);
                $moved++;
            }
            // Carry over scheme-displaced grades. No-op when the new
            // group is attached to the same scheme(s) as the old one
            // (typical within-course move) since nothing is displaced.
            $tx = grade_transfer_engine::carry_over_for_dest_group($uid, $togroupid, $actorid, true);
            $gradesmoved += $tx->inserted;
            grade_transfer_engine::record($tx, $uid, 'move', $fromgroupid, $togroupid, $batch, $actorid);
            $leftbehind[$uid] = $tx->unmatched;
            // The class can be another program's, in the same course. Where that program is laid out by class, its
            // register lists nobody who is not on its cohort's list.
            $jointo = transcript_course::group_for_class($togroupid) ? self::cohort_to_join($togroupid, $uid) : 0;
            if ($jointo) {
                cohort_add_member($jointo, $uid);
            }
            // The attendance marks and any external exam record follow the
            // student. Sittings need nothing: each is per group and read
            // through the student's current group.
            $marksmoved += \mod_mhattendance\api::move_marks_with_student($uid, $fromgroupid, $togroupid);
            $DB->set_field(
                'local_meetinghouse_transcript_extexam',
                'groupid',
                $togroupid,
                ['userid' => $uid, 'groupid' => $fromgroupid]
            );
            // The History tab and the client report's moves list read this table.
            $DB->insert_record('local_meetinghouse_transcript_promotions', (object) [
                'userid' => $uid,
                'sourcecourseid' => (int) $fromgroup->courseid,
                'sourcegroupid' => $fromgroupid,
                'destcourseid' => (int) $togroup->courseid,
                'destgroupid' => $togroupid,
                'sourceaction' => 'move',
                'completedroleid' => null,
                'promotedby' => $actorid,
                'timepromoted' => time(),
            ]);
        }

        $msg = get_string('move_success', 'local_meetinghouse_transcript', [
            'count' => $moved,
            'from' => format_string($fromgroup->name),
            'to' => format_string($togroup->name),
        ]);
        if ($marksmoved > 0) {
            $msg .= ' ' . get_string('move_marks_moved', 'local_meetinghouse_transcript', $marksmoved);
        }
        if ($gradesmoved > 0) {
            $msg .= ' ' . get_string('promote_grades_carried', 'local_meetinghouse_transcript', $gradesmoved);
        }
        $left = grade_transfer_engine::left_behind_notice($leftbehind, $batch);
        return (object) [
            'moved' => $moved,
            'message' => $msg . $left,
            'type' => $left === '' ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING,
        ];
    }

    /**
     * Whether a student has already been promoted from this class into that
     * one, and is still where the promotion left them.
     *
     * @param int $userid
     * @param stdClass $sourcegroup Group record
     * @param int $destgroupid
     * @return bool
     */
    private static function is_promoted(int $userid, stdClass $sourcegroup, int $destgroupid): bool {
        global $DB;
        $roleids = array_filter(array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_promotions',
            'completedroleid',
            "userid = ? AND sourcegroupid = ? AND destgroupid = ? AND sourceaction = 'completedrole'",
            [$userid, $sourcegroup->id, $destgroupid]
        )));
        if (!$roleids || !$DB->record_exists('groups_members', ['groupid' => $destgroupid, 'userid' => $userid])) {
            return false;
        }
        $contextid = \context_course::instance($sourcegroup->courseid)->id;
        return (bool) array_filter($roleids, static fn($roleid) => user_has_role_assignment($userid, $roleid, $contextid));
    }

    /**
     * Promote students from a class group into a class group of another course.
     *
     * @param int[] $userids Anyone not in the source group is passed over
     * @param int $sourcegroupid
     * @param int $destcourseid
     * @param int $destgroupid Existing group, or 0 to use $newgroupname
     * @param string $newgroupname Name of the group to make, or to reuse when the course has it
     * @param string $sourceaction One of SOURCE_ACTIONS
     * @param int $actorid Who promotes them
     * @return stdClass promoted (count), destgroupid, message (HTML) and type (a notification type) for the redirect
     */
    public static function promote(
        array $userids,
        int $sourcegroupid,
        int $destcourseid,
        int $destgroupid,
        string $newgroupname,
        string $sourceaction,
        int $actorid
    ): stdClass {
        global $DB;

        $sourcegroup = groups_get_group($sourcegroupid);
        if (!$sourcegroup) {
            return self::refusal('promote_source_missing');
        }
        $sourcecourseid = (int) $sourcegroup->courseid;
        if ($destcourseid === $sourcecourseid) {
            return self::refusal('promote_same_course');
        }
        $destcourse = $DB->get_record('course', ['id' => $destcourseid]);
        if (!$destcourse) {
            return self::refusal('promote_dest_missing');
        }

        // Resolve destination group: existing pick wins; otherwise create from name.
        if ($destgroupid <= 0 && $newgroupname !== '') {
            $destgroupid = self::group_by_name($destcourseid, $newgroupname, '', FORMAT_PLAIN);
        }
        if ($destgroupid <= 0) {
            return self::refusal('promote_destgroup_missing');
        }

        // Verify the destination group really lives in the destination course.
        $destgroup = groups_get_group($destgroupid);
        if (!$destgroup || (int) $destgroup->courseid !== $destcourseid) {
            return self::refusal('promote_destgroup_mismatch');
        }

        $manualinstance = self::manual_instance($destcourse);
        if (!$manualinstance) {
            return self::refusal('promote_no_manual_enrol');
        }

        $source = self::prepare_source($sourceaction, $sourcecourseid);
        if ($source === null) {
            return self::refusal('promote_no_completed_role');
        }

        // Restrict to userids that are actually in the source group; ignore stragglers.
        $validusers = [];
        foreach ($userids as $uid) {
            if (groups_is_member($sourcegroupid, $uid)) {
                $validusers[] = (int) $uid;
            }
        }

        // The former-student role leaves them in the old group, so the same
        // form sent twice finds them there again: they are promoted once.
        $already = $sourceaction === 'completedrole'
            ? array_filter($validusers, static fn($uid) => self::is_promoted($uid, $sourcegroup, $destgroupid)) : [];
        $validusers = array_diff($validusers, $already);

        $promoted = 0;
        $gradesmoved = 0;
        $leftbehind = [];
        $cohortsynced = [];
        $returned = [];
        $batch = grade_transfer_engine::new_batch();
        $now = time();
        $destctx = \context_course::instance($destcourseid);

        foreach ($validusers as $uid) {
            $user = $DB->get_record('user', ['id' => $uid, 'deleted' => 0], 'id');
            if (!$user) {
                continue;
            }

            // 1. Enrol in destination course (idempotent).
            if (promotion_engine::enrol_in_force($manualinstance, (int) $user->id, $destctx)->returned) {
                $returned[] = (int) $user->id;
            }

            // 2. Add to destination group, and to the cohort that class reads.
            if (!groups_is_member($destgroupid, $user->id)) {
                groups_add_member($destgroupid, $user->id);
            }
            $jointo = self::cohort_to_join($destgroupid, (int) $user->id);
            if ($jointo) {
                cohort_add_member($jointo, $user->id);
            }

            // 3. Remove from source group, unless the role is what retires
            // them. Dropping the group would detach the finished level's
            // scheme and take those grades off the transcript.
            if ($sourceaction !== 'completedrole' && groups_is_member($sourcegroupid, $user->id)) {
                groups_remove_member($sourcegroupid, $user->id);
            }

            // 4. Apply source-handling option.
            if (self::leave_source($source, (int) $user->id)) {
                $cohortsynced[] = (int) $user->id;
            }

            // 5. Carry over any scheme-displaced exam grades into the
            // destination scheme(s). Source-group removal in step 3
            // is what makes the previous scheme "displaced"; this
            // runs after that so the displacement check fires
            // correctly.
            $tx = grade_transfer_engine::carry_over_for_dest_group((int) $user->id, $destgroupid, $actorid, true);
            $gradesmoved += $tx->inserted;
            grade_transfer_engine::record($tx, (int) $user->id, 'promote', $sourcegroupid, $destgroupid, $batch, $actorid);
            $leftbehind[(int) $user->id] = $tx->unmatched;

            // 6. Audit log. Rosters exclude the retired student by the role
            // named here, so the row has to remember it after the setting moves on.
            $DB->insert_record('local_meetinghouse_transcript_promotions', (object) [
                'userid' => $user->id,
                'sourcecourseid' => $sourcecourseid,
                'sourcegroupid' => $sourcegroupid,
                'destcourseid' => $destcourseid,
                'destgroupid' => $destgroupid,
                'sourceaction' => $sourceaction,
                'completedroleid' => ($sourceaction === 'completedrole') ? $source->completedroleid : null,
                'promotedby' => $actorid,
                'timepromoted' => $now,
            ]);
            transcript_course_builder::move_recorded((int) $user->id);

            $promoted++;
        }

        $msg = get_string('promote_success', 'local_meetinghouse_transcript', [
            'count' => $promoted,
            'fromgroup' => format_string($sourcegroup->name),
            'tocourse' => format_string($destcourse->shortname ?: $destcourse->fullname),
            'togroup' => format_string($destgroup->name),
        ]);
        if ($gradesmoved > 0) {
            $msg .= ' ' . get_string('promote_grades_carried', 'local_meetinghouse_transcript', $gradesmoved);
        }
        if ($already) {
            $repeat = get_string('promote_already', 'local_meetinghouse_transcript', count($already));
            $msg = $promoted ? $msg . ' ' . $repeat : $repeat;
        }
        $left = grade_transfer_engine::left_behind_notice($leftbehind, $batch)
            . self::cohortsync_notice($cohortsynced, $sourcecourseid)
            . self::other_classes_notice($returned, $destcourseid, $destgroupid);
        self::warn_not_class($destgroupid);

        return (object) [
            'promoted' => $promoted,
            'destgroupid' => $destgroupid,
            'message' => $msg . $left,
            'type' => $left === '' ? notification::NOTIFY_SUCCESS : notification::NOTIFY_WARNING,
        ];
    }

    /**
     * The result of a promotion that changed nobody's enrolment, with the reason.
     *
     * @param string $key String naming the reason
     * @return stdClass
     */
    private static function refusal(string $key): stdClass {
        return (object) [
            'promoted' => 0,
            'destgroupid' => 0,
            'message' => get_string($key, 'local_meetinghouse_transcript'),
            'type' => notification::NOTIFY_ERROR,
        ];
    }

    /**
     * The course's group of this name, made when it has none.
     *
     * @param int $courseid
     * @param string $name
     * @param string $description Description of a new group
     * @param int $format Format of that description
     * @return int Group id
     */
    private static function group_by_name(int $courseid, string $name, string $description, int $format): int {
        global $DB;
        $existing = $DB->get_record('groups', ['courseid' => $courseid, 'name' => $name], '*', IGNORE_MULTIPLE);
        if ($existing) {
            return (int) $existing->id;
        }
        return (int) groups_create_group((object) [
            'courseid' => $courseid,
            'name' => $name,
            'description' => $description,
            'descriptionformat' => $format,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * The manual enrolment instance of a course, added when it has none.
     *
     * @param stdClass $course
     * @return stdClass|null
     */
    private static function manual_instance(stdClass $course): ?stdClass {
        $plugin = enrol_get_plugin('manual');
        foreach ([false, true] as $add) {
            if ($add && $plugin) {
                $plugin->add_default_instance($course);
            }
            foreach (enrol_get_instances($course->id, true) as $instance) {
                if ($instance->enrol === 'manual') {
                    return $instance;
                }
            }
        }
        return null;
    }

    /**
     * What leaving the source course needs: the "Completed" group, the
     * former-student role, or the manual enrolment to end.
     *
     * @param string $sourceaction
     * @param int $courseid Source course
     * @return stdClass|null null when the former-student role is asked for and none is configured
     */
    private static function prepare_source(string $sourceaction, int $courseid): ?stdClass {
        global $CFG, $DB;

        $source = (object) [
            'action' => $sourceaction,
            'courseid' => $courseid,
            'completedgroupid' => 0,
            'completedroleid' => 0,
            'studentroleids' => [],
            'manual' => null,
        ];
        if ($sourceaction === 'completed') {
            // The group is found again by its name, so the name is read in the
            // site language, not in the language of whoever runs the promotion.
            $name = get_string_manager()->get_string(
                'completed_group_name',
                'local_meetinghouse_transcript',
                null,
                $CFG->lang
            );
            $description = get_string('completed_group_desc', 'local_meetinghouse_transcript');
            $source->completedgroupid = self::group_by_name($courseid, $name, $description, FORMAT_HTML);
        } else if ($sourceaction === 'completedrole') {
            // This is the only option that leaves group membership intact,
            // which is what keeps the finished level resolving on the transcript.
            $source->completedroleid = promotion_engine::get_completed_roleid();
            if ($source->completedroleid <= 0) {
                return null;
            }
            $source->studentroleids = promotion_engine::get_student_roleids();
        } else if ($sourceaction === 'unenrol') {
            $source->manual = $DB->get_record(
                'enrol',
                ['courseid' => $courseid, 'enrol' => 'manual', 'status' => 0]
            ) ?: null;
        }
        return $source;
    }

    /**
     * Take one student out of the source course the way the promotion asks.
     *
     * @param stdClass $source From prepare_source()
     * @param int $userid
     * @return bool True when a cohort sync still holds the student in the course
     */
    private static function leave_source(stdClass $source, int $userid): bool {
        global $DB;

        if ($source->action === 'completedrole') {
            promotion_engine::apply_completed_role(
                $userid,
                \context_course::instance($source->courseid),
                $source->studentroleids,
                $source->completedroleid
            );
        } else if ($source->action === 'completed') {
            if (!groups_is_member($source->completedgroupid, $userid)) {
                groups_add_member($source->completedgroupid, $userid);
            }
        } else if ($source->action === 'unenrol') {
            if (
                $source->manual
                    && $DB->record_exists('user_enrolments', ['enrolid' => $source->manual->id, 'userid' => $userid])
            ) {
                enrol_get_plugin('manual')->unenrol_user($source->manual, $userid);
            }
        }

        // Cohort sync outlasts both: it re-enrols and re-assigns its
        // role on every run, so only ending the sync or the cohort
        // membership closes the course. The operator is told who stays.
        return in_array($source->action, ['unenrol', 'completedrole'], true) && $DB->record_exists_sql(
            "SELECT 1
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid = :uid AND e.courseid = :cid
                AND e.enrol = 'cohort' AND e.status = :active",
            ['uid' => $userid, 'cid' => $source->courseid, 'active' => ENROL_INSTANCE_ENABLED]
        );
    }

    /**
     * Names the other classes of the course that students who came back to it
     * are still members of. They keep that place for the grades they earned
     * there, and as students again they are on its list as well.
     *
     * @param int[] $userids
     * @param int $courseid
     * @param int $destgroupid
     * @return string HTML, empty when there is none
     */
    private static function other_classes_notice(array $userids, int $courseid, int $destgroupid): string {
        global $DB;
        $names = [];
        foreach (self::course_groups($courseid) as $group) {
            if ($userids && (int) $group->id !== $destgroupid) {
                [$in, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
                if ($DB->record_exists_select('groups_members', "groupid = :gid AND userid $in", ['gid' => $group->id] + $params)) {
                    $names[] = format_string($group->name);
                }
            }
        }
        return $names ? ' ' . get_string('promote_other_classes', 'local_meetinghouse_transcript', implode(', ', $names)) : '';
    }

    /**
     * The line naming students a cohort sync keeps in the source course.
     *
     * @param int[] $userids
     * @param int $courseid Source course
     * @return string Empty when there is nobody
     */
    private static function cohortsync_notice(array $userids, int $courseid): string {
        global $DB;
        if (!$userids) {
            return '';
        }
        $named = $DB->get_records_list(
            'user',
            'id',
            $userids,
            'lastname, firstname',
            'id,' . implode(',', \core_user\fields::get_name_fields())
        );
        $course = $DB->get_record('course', ['id' => $courseid], 'id, shortname, fullname');
        return ' ' . get_string('promote_cohortsynced', 'local_meetinghouse_transcript', [
            'names' => implode(', ', array_map('fullname', $named)),
            'course' => format_string($course->shortname ?: $course->fullname),
        ]);
    }
}
