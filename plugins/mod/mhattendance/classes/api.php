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

namespace mod_mhattendance;

/**
 * Public API for Class Attendance.
 *
 * Other plugins (e.g. local_meetinghouse_transcript) should use these methods
 * instead of querying mhattendance tables directly.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class api {
    /** A late costs this share of one session, in every attendance figure on the site. */
    public const LATE_WEIGHT = 0.25;

    /** The marks a record may hold: present, absent, late, excused. */
    public const STATUSES = ['P', 'A', 'L', 'E'];

    /**
     * One of the plugin's percentage settings, or its default while the setting is unset or not positive.
     *
     * @param string $name Setting name.
     * @param float $default
     * @return float
     */
    private static function percent_setting(string $name, float $default): float {
        $value = get_config('mod_mhattendance', $name);
        if ($value === false || $value === null || $value === '' || (float) $value <= 0) {
            return $default;
        }
        return (float) $value;
    }

    /**
     * The share of sessions a student may miss, in percent. The pages mark a student at or above it.
     *
     * @return float
     */
    public static function absence_limit(): float {
        return self::percent_setting('absence_limit', 10.0);
    }

    /**
     * Attendance below this percentage is shown as a warning.
     *
     * @return float
     */
    public static function attendance_warning(): float {
        return self::percent_setting('attendance_warning', 80.0);
    }

    /**
     * A behavior score below this percentage is shown as a warning.
     *
     * @return float
     */
    public static function behavior_warning(): float {
        return self::percent_setting('behavior_warning', 90.0);
    }

    /**
     * The days a new register meets by default: the site's teaching week, set once in the core plugin.
     *
     * @return int[] Day numbers, 0 = Sunday to 6 = Saturday.
     */
    public static function default_days(): array {
        return \local_meetinghouse_core\teaching_week::days();
    }

    /** @var array<int,array> Holiday day sets per instance, as last read for the session count. */
    private static array $holidaydays = [];

    /** @var array<int,int> Possible sessions per instance for this request; see get_total_possible_sessions(). */
    private static array $possiblesessions = [];

    /**
     * Drop what this request remembers about a register, after its dates, days or sessions changed.
     *
     * @param int $instanceid
     */
    public static function forget_instance(int $instanceid): void {
        unset(self::$possiblesessions[$instanceid], self::$holidaydays[$instanceid]);
    }

    /**
     * Ensure lib.php is loaded (needed for global functions like
     * mhattendance_update_grades, mhattendance_is_holiday).
     */
    private static function require_lib(): void {
        global $CFG;
        static $loaded = false;
        if (!$loaded) {
            require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
            $loaded = true;
        }
    }

    // Instance and session lookups.

    /**
     * Get an activity instance.
     *
     * @param int $instanceid
     */
    public static function get_instance(int $instanceid): ?\stdClass {
        global $DB;
        return $DB->get_record('mhattendance', ['id' => $instanceid]) ?: null;
    }

    /**
     * Get all mhattendance instances in a course.
     *
     * @param int $courseid
     */
    public static function get_instances_in_course(int $courseid): array {
        global $DB;
        return $DB->get_records('mhattendance', ['course' => $courseid], 'name ASC');
    }

    /**
     * Get session definitions for an instance.
     *
     * @param int $instanceid
     */
    public static function get_sessions(int $instanceid): array {
        global $DB;
        return $DB->get_records(
            'mhattendance_sessions',
            ['instanceid' => $instanceid],
            'sessionnumber ASC'
        );
    }

    // Student lists.

    /**
     * The group id a resolver hands back when the user has nothing to see:
     * no available group and no right to all of them. get_students() and
     * is_session_taken_for_group() read it as nobody. Zero would mean "all
     * groups", which is how a teacher with no roster ended up in front of
     * every student in the shell.
     */
    public const NO_GROUP = -1;

    /**
     * Get the enrolled students for an instance, respecting cohort/group filters.
     *
     * @param int $instanceid
     * @param int|null $groupid Optional group override. If null, uses the
     *                          instance's locked groupid (or all groups if 0).
     *                          Pass 0 explicitly to force "all groups".
     * @param bool $keepformer True keeps a student who finished or left the
     *                         class as Former on the list and drops only the
     *                         dismissed and the suspended: the nightly
     *                         transcript run reads it so, a roster never does.
     * @return \stdClass[] Moodle user objects ordered by firstname, lastname.
     */
    public static function get_students(int $instanceid, ?int $groupid = null, bool $keepformer = false): array {
        global $DB;

        $instance = self::get_instance($instanceid);
        if (!$instance) {
            return [];
        }

        $context = \context_course::instance($instance->course);

        // Determine which group to filter by.
        // If the instance is locked to a specific group, that always wins.
        // Otherwise use the caller's override, or 0 (all groups).
        if (!empty($instance->groupid)) {
            $effectivegroupid = (int) $instance->groupid;
        } else {
            $effectivegroupid = (int) ($groupid ?? 0);
        }
        if ($effectivegroupid < 0) {
            return [];
        }

        // Get enrolled users with student role. DB ORDER BY on utf8 columns
        // with Arabic / mixed-script names is unreliable across collations,
        // so we do a final deterministic PHP sort below.
        //
        // The class is cut from the membership table, not by get_enrolled_users():
        // Moodle filters a group's members by what the viewer may see, so a class
        // group whose members show only to themselves reads as empty to anyone
        // without moodle/course:viewhiddengroups, the class's own teacher included.
        $users = get_enrolled_users(
            $context,
            'mod/mhattendance:view',
            0,
            'u.*',
            'u.firstname, u.lastname'
        );
        if ($effectivegroupid) {
            $inclass = array_flip($DB->get_fieldset_select(
                'groups_members',
                'userid',
                'groupid = :gid',
                ['gid' => $effectivegroupid]
            ));
            $users = array_intersect_key($users, $inclass);
        }

        // A register locked to a class group lists that class, whichever cohort
        // each student came from. The cohort only narrows a register that spans
        // the whole course.
        if ($instance->cohortid && empty($instance->groupid)) {
            $cohortmembers = $DB->get_fieldset_sql(
                "SELECT userid FROM {cohort_members} WHERE cohortid = :cid",
                ['cid' => $instance->cohortid]
            );
            $cohortset = array_flip($cohortmembers);
            $users = array_filter($users, fn($u) => isset($cohortset[$u->id]));
        }

        // Filter out anyone with takeattendance capability (teachers/managers).
        $students = [];
        foreach ($users as $u) {
            if (
                !has_capability(
                    'mod/mhattendance:takeattendance',
                    \context_module::instance(
                        get_coursemodule_from_instance('mhattendance', $instanceid)->id
                    ),
                    $u->id
                )
            ) {
                $students[$u->id] = $u;
            }
        }

        // Anyone who has left the class stays off the register. Their marks stay
        // on it. local_meetinghouse_transcript is the system of record for that;
        // this plugin only reads it.
        if (!empty($students) && class_exists('\\local_meetinghouse_transcript\\student_status')) {
            $ids = array_keys($students);
            $gone = $keepformer
                ? \local_meetinghouse_transcript\student_status::dismissed($ids)
                    + \local_meetinghouse_transcript\student_status::suspended($ids)
                : \local_meetinghouse_transcript\student_status::inactive_in_course((int) $instance->course, $ids);
            // A student brought back into another program stays off the register of the one they were dismissed from.
            if ($instance->cohortid) {
                $gone += \local_meetinghouse_transcript\student_status::dismissed($ids, (int) $instance->cohortid);
            }
            $students = array_diff_key($students, $gone);
        }

        // Guaranteed alphabetical order: firstname, then lastname.
        // Uses case-insensitive natural compare so "Saad" sorts before "Sarah"
        // correctly regardless of DB collation quirks.
        uasort($students, function ($a, $b) {
            $cmp = strnatcasecmp((string) $a->firstname, (string) $b->firstname);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strnatcasecmp((string) $a->lastname, (string) $b->lastname);
        });

        return $students;
    }

    /**
     * Get the groups available to a given user for an instance.
     *
     *  -  If the instance is locked to a single group, only that group is returned.
     *  -  If the user has moodle/site:accessallgroups (managers, editing teachers,
     *    site admins), all groups in the course are returned.
     *  -  Otherwise, only the groups the user is a member of are returned.
     *
     * @param int $instanceid
     * @param int $userid
     * @return array groupid => group name (ordered by name).
     */
    public static function get_available_groups(int $instanceid, int $userid): array {
        global $DB;

        $instance = self::get_instance($instanceid);
        if (!$instance) {
            return [];
        }

        $cm = get_coursemodule_from_instance('mhattendance', $instanceid);
        if (!$cm) {
            return [];
        }
        $modcontext = \context_module::instance($cm->id);

        // Case 1: instance is locked to a specific group.
        if (!empty($instance->groupid)) {
            $g = groups_get_group($instance->groupid);
            return $g ? [(int) $g->id => format_string($g->name)] : [];
        }

        // Case 2: user can access all groups in the course.
        //
        // A level shell outlives the cohorts that pass through it, so "all
        // groups in the course" is every class that shell has ever hosted.
        // For a teacher that is the wrong answer even though the capability
        // says yes: what they teach is their hub roster, not whatever the
        // shell happens to hold. Non-teachers (admins, coordinators) have no
        // roster and keep the full list.
        if (has_capability('moodle/site:accessallgroups', $modcontext, $userid)) {
            $rostered = self::roster_group_ids((int) $instance->course, $userid);
            if ($rostered !== null) {
                $result = [];
                foreach ($rostered as $gid) {
                    $g = groups_get_group($gid);
                    if ($g) {
                        $result[(int) $g->id] = format_string($g->name);
                    }
                }
                asort($result);
                return $result;
            }

            // Read from the table: groups_get_all_groups() leaves out a class whose
            // members show only to themselves when the viewer may not see hidden
            // groups, so a coordinator was offered no class.
            $all = $DB->get_records('groups', ['courseid' => $instance->course], 'name ASC', 'id, name');
            $result = [];
            foreach ($all as $g) {
                $result[(int) $g->id] = format_string($g->name);
            }
            asort($result);
            return $result;
        }

        // Case 3: regular teacher  -  only the groups they are a member of.
        $groupids = self::member_group_ids((int) $instance->course, $userid);

        $result = [];
        foreach ($groupids as $gid) {
            $g = groups_get_group($gid);
            if ($g) {
                $result[(int) $g->id] = format_string($g->name);
            }
        }
        asort($result);
        return $result;
    }

    /**
     * The groups a user sits in, in one course, read from the membership table itself.
     *
     * Moodle's own lookup (groups_get_user_groups()) answers from a site-wide cache
     * that holds one list per person for all their courses. A page opened by someone
     * who may not see hidden groups can fill that entry with a list short of every
     * group whose members show only to themselves, and a teacher sitting in such a
     * class is then offered no class on the register. The table cannot go wrong
     * like that.
     *
     * @param int $courseid
     * @param int $userid
     * @return int[] group ids
     */
    private static function member_group_ids(int $courseid, int $userid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT g.id
               FROM {groups} g
               JOIN {groups_members} gm ON gm.groupid = g.id
              WHERE g.courseid = :c AND gm.userid = :u
           ORDER BY g.id",
            ['c' => $courseid, 'u' => $userid]
        ));
    }

    /**
     * The groups this user is rostered to teach in a course, per the hub, or
     * null if the question does not apply to them.
     *
     * Null and an empty array mean different things and callers must not
     * conflate them. Null is "not a teacher, or the hub is not installed"
     * and leaves existing behaviour alone. An empty array is "a teacher with
     * nothing scheduled in this course", which resolves to no groups rather
     * than to all of them: no roster means no classes, never every class.
     *
     * @param int $courseid
     * @param int $userid
     * @return int[]|null
     */
    private static function roster_group_ids(int $courseid, int $userid): ?array {
        if (!class_exists('\\local_meetinghouse_hub\\roster')) {
            return null;
        }

        // Coordinators and managers keep the whole course even when they
        // also carry a teaching assignment. Restricting them would hide the
        // classes they are there to oversee.
        if (
            has_capability(
                'local/meetinghouse_hub:manage',
                \context_system::instance(),
                $userid
            )
        ) {
            return null;
        }

        if (!\local_meetinghouse_hub\roster::has_roster($userid)) {
            // Someone who once taught here and no longer does is not "never
            // rostered": a role left behind must not open every group to them.
            // School staff at the system context keep their own reach.
            $taughthere = array_filter(
                \local_meetinghouse_hub\roster::get_classes($userid, false),
                static fn($c) => (int) $c->courseid === $courseid
            );
            return ($taughthere && !has_capability(
                'mod/mhattendance:viewall',
                \context_system::instance(),
                $userid
            )) ? [] : null;
        }

        $ids = [];
        foreach (\local_meetinghouse_hub\roster::get_classes($userid, true) as $c) {
            if ((int) $c->courseid === $courseid && !empty($c->groupid)) {
                $ids[(int) $c->groupid] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     * Whether this user may see every group on an instance.
     *
     * The raw moodle/site:accessallgroups capability, minus rostered
     * teachers: a teacher with a hub roster never sees "all groups" whatever
     * the capability allows, because that is what put another cohort's
     * students in front of them on a course-wide instance. The resolver,
     * the group selector and its cohort filter all decide "all groups"
     * through this so they cannot disagree.
     *
     * @param int $instanceid
     * @param int $userid
     * @return bool
     */
    public static function can_see_all_groups(int $instanceid, int $userid): bool {
        $instance = self::get_instance($instanceid);
        if (!$instance) {
            return false;
        }
        $cm = get_coursemodule_from_instance('mhattendance', $instanceid);
        if (!$cm) {
            return false;
        }
        $modcontext = \context_module::instance($cm->id);
        if (!has_capability('moodle/site:accessallgroups', $modcontext, $userid)) {
            return false;
        }
        return self::roster_group_ids((int) $instance->course, $userid) === null;
    }

    /**
     * Resolve the group selection for a teacher viewing an instance.
     *
     * Returns the validated groupid that the caller should use:
     *  -  If the instance is locked to a group, that group wins.
     *  -  If $requested is in the user's available groups, returns $requested.
     *  -  If the user has exactly one group, returns that group's id.
     *  -  If the user can access all groups and $requested is 0, returns 0.
     *  -  Otherwise returns the first available group; with none, 0 when the
     *    course has no groups at all, else NO_GROUP.
     *
     * @param int $instanceid
     * @param int $userid
     * @param int $requested Requested groupid from the URL (0 = all).
     * @return int
     */
    public static function resolve_group_selection(int $instanceid, int $userid, int $requested): int {
        $instance = self::get_instance($instanceid);
        if (!$instance) {
            return 0;
        }

        // Instance-locked group always wins.
        if (!empty($instance->groupid)) {
            return (int) $instance->groupid;
        }

        $available = self::get_available_groups($instanceid, $userid);
        $canseeall = self::can_see_all_groups($instanceid, $userid);

        if ($requested === 0 && $canseeall) {
            return 0;
        }

        if ($requested > 0 && isset($available[$requested])) {
            return $requested;
        }

        if (count($available) === 1) {
            return (int) array_key_first($available);
        }

        if ($canseeall) {
            return 0;
        }

        if (!empty($available)) {
            return (int) array_key_first($available);
        }

        // A course with no groups at all has no other cohort to leak: the
        // course is the class, so the whole roster is the right answer, as
        // it is in stock Moodle.
        if (!groups_get_all_groups((int) $instance->course)) {
            return 0;
        }

        // Nothing available in a course that has groups, and no right to
        // all of them. This is where a teacher whose only remaining
        // capability comes from outside the course lands after closeout,
        // and it must resolve to nobody.
        return self::NO_GROUP;
    }

    // Taking and storing attendance.

    /**
     * Record attendance for a student. By default creates a DRAFT record
     * (finalized=0) that can be edited or overwritten until finalize_session()
     * is called. Passing $finalize=true marks the record as final and starts
     * the edit window (default 18 hours) during which it can still be
     * re-edited by the teacher.
     *
     * Behavior:
     *  - No existing record                -> insert new with given finalized state
     *  - Existing draft (final=0)          -> overwrite with new status/remarks
     *  - Existing final, within window     -> overwrite; preserve original timefinalized
     *  - Existing final, window expired    -> refuse, return false
     *
     * @param int $instanceid
     * @param int $userid Student user ID.
     * @param int $sessionnumber Period number.
     * @param int $sessdate Date as midnight timestamp.
     * @param string $status P, A, L, or E.
     * @param string $remarks Optional.
     * @param int $takenby Teacher user ID.
     * @param bool $finalize If true, mark the record as final on save.
     * @return int|false Record ID, or false if refused (locked record exists).
     */
    public static function take_attendance(
        int $instanceid,
        int $userid,
        int $sessionnumber,
        int $sessdate,
        string $status,
        string $remarks,
        int $takenby,
        bool $finalize = false
    ) {
        global $DB;

        // Any other value would sit outside every count, and a longer one does not fit the column.
        if (!in_array($status, self::STATUSES, true)) {
            return false;
        }

        $existing = $DB->get_record('mhattendance_records', [
            'instanceid' => $instanceid,
            'userid' => $userid,
            'sessionnumber' => $sessionnumber,
            'sessdate' => $sessdate,
        ]);

        if ($existing && (int) $existing->finalized === 1) {
            // Final record - only allow edits if still inside the window.
            $window = self::get_edit_window_seconds();
            $finalizedat = (int) ($existing->timefinalized ?? 0);
            if ($finalizedat > 0 && (time() - $finalizedat) > $window) {
                return false;
            }
        }

        if ($existing) {
            // Overwrite in place. Preserve the original timefinalized so the
            // window doesn't reset every time the teacher re-edits.
            $existing->status = $status;
            $existing->remarks = $remarks;
            $existing->takenby = $takenby;
            $wasfinal = ((int) $existing->finalized === 1);
            $existing->finalized = $finalize ? 1 : 0;
            if ($finalize && !$wasfinal) {
                // Draft is being finalized now - stamp the window start.
                $existing->timefinalized = time();
            } else if (!$finalize) {
                // Going back to draft clears the finalized timestamp.
                $existing->timefinalized = 0;
            }
            // An already-final record being re-edited keeps its timefinalized.
            $DB->update_record('mhattendance_records', $existing);
            $id = (int) $existing->id;
        } else {
            $record = new \stdClass();
            $record->instanceid = $instanceid;
            $record->userid = $userid;
            $record->sessionnumber = $sessionnumber;
            $record->sessdate = $sessdate;
            $record->status = $status;
            $record->remarks = $remarks;
            $record->takenby = $takenby;
            $record->finalized = $finalize ? 1 : 0;
            $record->timecreated = time();
            $record->timefinalized = $finalize ? time() : 0;
            $id = $DB->insert_record('mhattendance_records', $record);
        }

        // Update gradebook (only finalized records contribute real grades, but
        // we also recalc on draft so the UI reflects intent).
        $instance = self::get_instance($instanceid);
        if ($instance) {
            self::require_lib();
            mhattendance_update_grades($instance, $userid);
        }

        return $id;
    }

    /**
     * The name of a mark for display. A value no status string covers is shown as stored, escaped.
     *
     * @param string $status P, A, L or E.
     * @return string
     */
    public static function status_label(string $status): string {
        if (in_array($status, self::STATUSES, true)) {
            return get_string('status_' . strtolower($status), 'mhattendance');
        }
        return s($status);
    }

    /**
     * Bulk take attendance for an entire session (all students at once).
     *
     * @param int $instanceid
     * @param int $sessionnumber
     * @param int $sessdate
     * @param array $statuses userid => status string.
     * @param array $remarks userid => remarks string.
     * @param int $takenby
     * @param bool $finalize If true, mark all records final on save.
     * @return int Number of records created/updated.
     */
    public static function take_bulk_attendance(
        int $instanceid,
        int $sessionnumber,
        int $sessdate,
        array $statuses,
        array $remarks,
        int $takenby,
        bool $finalize = false
    ): int {
        $count = 0;
        foreach ($statuses as $userid => $status) {
            $remark = $remarks[$userid] ?? '';
            $result = self::take_attendance(
                $instanceid,
                $userid,
                $sessionnumber,
                $sessdate,
                $status,
                $remark,
                $takenby,
                $finalize
            );
            if ($result !== false) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Finalize all draft records for a session. Safe to call repeatedly -
     * records already final are left alone (so the edit window clock keeps
     * running from whenever they first became final).
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @param int $groupid Only this class's drafts: on a register two classes share, one class finalizing
     *                     must not close the other's half-taken session. 0 = the whole register.
     * @return int Number of records flipped from draft to final.
     */
    public static function finalize_session(
        int $instanceid,
        int $sessdate,
        int $sessionnumber,
        int $groupid = 0
    ): int {
        global $DB;
        $select = 'instanceid = :iid AND sessdate = :sd AND sessionnumber = :sn AND finalized = 0';
        $params = ['iid' => $instanceid, 'sd' => $sessdate, 'sn' => $sessionnumber];
        if ($groupid > 0) {
            $select .= self::group_member_sql('userid', $params, $groupid);
        }
        $records = $DB->get_records_select('mhattendance_records', $select, $params);
        $now = time();
        $n = 0;
        foreach ($records as $r) {
            $r->finalized = 1;
            $r->timefinalized = $now;
            $DB->update_record('mhattendance_records', $r);
            $n++;
        }
        return $n;
    }

    /**
     * Get the configured edit window (seconds) during which a finalized
     * session can still be re-edited by the teacher.
     */
    public static function get_edit_window_seconds(): int {
        $hours = (int) get_config('mod_mhattendance', 'edit_window_hours');
        if ($hours <= 0) {
            $hours = 24;
        }
        return $hours * HOURSECS;
    }

    /**
     * Earliest time any record in this session was finalized, or 0 if the
     * session has no finalized records yet. Used to compute the edit
     * deadline - the session stays editable until the FIRST finalization
     * plus the window elapses (so partial re-edits don't extend it).
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @param int $groupid
     */
    public static function get_session_finalized_time(
        int $instanceid,
        int $sessdate,
        int $sessionnumber,
        int $groupid = 0
    ): int {
        global $DB;
        $params = ['iid' => $instanceid, 'sd' => $sessdate, 'sn' => $sessionnumber];
        $groupsql = $groupid > 0 ? self::group_member_sql('r.userid', $params, $groupid) : '';
        $t = $DB->get_field_sql(
            "SELECT MIN(r.timefinalized)
               FROM {mhattendance_records} r
              WHERE r.instanceid = :iid
                AND r.sessdate = :sd
                AND r.sessionnumber = :sn
                AND r.finalized = 1
                AND r.timefinalized > 0 $groupsql",
            $params
        );
        return (int) ($t ?: 0);
    }

    /**
     * SQL restricting a user column to one group's members, for the per-class reading of a shared register.
     *
     * @param string $usercolumn
     * @param array $params Extended in place.
     * @param int $groupid
     * @return string Starts with " AND ".
     */
    private static function group_member_sql(string $usercolumn, array &$params, int $groupid): string {
        static $n = 0;
        $key = 'lockgroup' . (++$n);
        $params[$key] = $groupid;
        return " AND EXISTS (SELECT 1 FROM {groups_members} lgm
                              WHERE lgm.userid = $usercolumn AND lgm.groupid = :$key)";
    }

    /**
     * Is this session still editable by a teacher? Returns true when either:
     *   (a) the session has no finalized records yet (draft or blank), or
     *   (b) the session is finalized but within the edit window.
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @param int $groupid
     */
    public static function is_session_editable(
        int $instanceid,
        int $sessdate,
        int $sessionnumber,
        int $groupid = 0
    ): bool {
        // The lock is the class's own: another class finalizing the same session on a shared register
        // neither starts nor runs out this class's window.
        if (!self::is_session_taken_for_group($instanceid, $sessdate, $sessionnumber, $groupid)) {
            return true;
        }
        $finalizedat = self::get_session_finalized_time($instanceid, $sessdate, $sessionnumber, $groupid);
        if ($finalizedat <= 0) {
            // Finalized=1 but no timefinalized (pre-upgrade legacy row that
            // somehow bypassed the backfill) - treat as locked.
            return false;
        }
        return (time() - $finalizedat) <= self::get_edit_window_seconds();
    }

    /**
     * Calculate the total possible sessions for an instance based on
     * the schedule (start date, end date, active days, sessions per day,
     * minus holidays).
     *
     * @param int $instanceid
     * @return int Total possible sessions for the entire course.
     */
    public static function get_total_possible_sessions(int $instanceid): int {
        global $DB;

        // Per-request cache. The same instance gets queried repeatedly
        // when an admin previews multiple students or when a cohort
        // overview computes attendance for every member - the answer
        // is identical for the whole request, so we compute it once.
        $cache = &self::$possiblesessions;
        if (isset($cache[$instanceid])) {
            return $cache[$instanceid];
        }

        self::require_lib();

        $instance = self::get_instance($instanceid);
        if (!$instance) {
            return $cache[$instanceid] = 0;
        }

        // Defensive guard: an instance with an unset or absurd date
        // range used to walk one DB query per day from epoch to enddate,
        // pinning the page for tens of seconds. Refuse to enumerate
        // ranges that don't make sense.
        $startdate = (int) $instance->startdate;
        $enddate   = (int) $instance->enddate;
        // A class with no end date yet is still running: count its sessions so
        // far, or absences weigh against nothing and it reads 100 percent.
        if ($enddate <= 0 && $startdate > 0) {
            $enddate = time();
        }
        if ($startdate <= 0 || $enddate <= 0 || $enddate < $startdate) {
            return $cache[$instanceid] = 0;
        }

        $activedays = array_map('intval', explode(',', $instance->days_of_week));
        $sessionsperday = (int) $instance->sessions_per_day;

        // Pull every holiday that touches this range in ONE query, then
        // walk the days locally. Replaces N per-day record_exists calls.
        $holidays = mhattendance_get_holiday_set(
            $startdate,
            $enddate,
            (int) $instance->course,
            (int) $instance->groupid
        );
        self::$holidaydays[$instanceid] = $holidays;

        $totaldays = 0;
        $date = usergetmidnight($startdate);
        $end  = usergetmidnight($enddate);

        while ($date <= $end) {
            $dow = (int) date('w', $date);
            if (in_array($dow, $activedays, true) && !isset($holidays[$date])) {
                $totaldays++;
            }
            // Not a flat DAYSECS step: past a clock change the walk would stop landing on midnight, and no
            // holiday key would match for the rest of the course.
            $date = usergetmidnight($date + DAYSECS + 3 * HOURSECS);
        }

        return $cache[$instanceid] = $totaldays * $sessionsperday;
    }

    /**
     * Move one student's marks to the register of the class they moved to.
     *
     * Only between two classes of one course: the marks describe the same
     * level, and left behind they would sit on a register that no longer lists
     * the student while the new one shows them with a clean record. A level
     * they left keeps its own marks. A date already marked on the new register
     * wins, and the old mark stays where it was.
     *
     * @param int $userid
     * @param int $fromgroupid
     * @param int $togroupid
     * @return int Marks moved
     */
    public static function move_marks_with_student(int $userid, int $fromgroupid, int $togroupid): int {
        global $DB, $CFG;

        $from = $DB->get_record('mhattendance', ['groupid' => $fromgroupid], '*', IGNORE_MULTIPLE);
        $to = $DB->get_record('mhattendance', ['groupid' => $togroupid], '*', IGNORE_MULTIPLE);
        if (!$from || !$to || (int) $from->course !== (int) $to->course || (int) $from->id === (int) $to->id) {
            return 0;
        }

        $moved = 0;
        $marks = $DB->get_records('mhattendance_records', ['instanceid' => $from->id, 'userid' => $userid]);
        foreach ($marks as $mark) {
            $taken = $DB->record_exists('mhattendance_records', ['instanceid' => $to->id, 'userid' => $userid,
                'sessionnumber' => $mark->sessionnumber, 'sessdate' => $mark->sessdate]);
            if (!$taken) {
                $DB->set_field('mhattendance_records', 'instanceid', $to->id, ['id' => $mark->id]);
                $moved++;
            }
        }
        if ($moved) {
            require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
            mhattendance_update_grades($from, $userid);
            mhattendance_update_grades($to, $userid);
        }
        return $moved;
    }

    /**
     * Get attendance summary for a user in an instance.
     *
     * absent_pct is a weighted absence count divided
     * by the total program-possible sessions for the entire course, and
     * attendance_pct is its complement (so the two always sum to 100).
     *
     * Weights: absence = 1.0 of a session, late = 0.25 (one quarter of an
     * absence), excused = removed from denominator. Denominator =
     * total possible sessions for the course (active days x sessions per
     * day, holidays excluded) minus this student's excused count. Each
     * absence therefore contributes 1.0/D * 100 percentage points and
     * each late 0.25/D * 100, where D is the denominator. For a 180-day,
     * 3-session-per-day course, D = 540 and one absence is ~0.185%.
     *
     * @param int $instanceid
     * @param int $userid
     * @param int $sessionnumber Optional: restrict to one session number
     *                           (1, 2, 3...). 0 = all sessions combined.
     * @return \stdClass With: total_possible, total_recorded, present, absent,
     *                        late, excused, attendance_pct, absent_pct.
     */
    public static function get_attendance_summary(
        int $instanceid,
        int $userid,
        int $sessionnumber = 0
    ): \stdClass {
        global $DB;

        $conditions = ['instanceid' => $instanceid, 'userid' => $userid];
        if ($sessionnumber > 0) {
            $conditions['sessionnumber'] = $sessionnumber;
        }
        $records = $DB->get_records('mhattendance_records', $conditions);

        $summary = new \stdClass();
        $summary->total_possible = self::get_total_possible_sessions($instanceid);
        // A holiday leaves the denominator, so a mark already taken that day must leave the count as well.
        $holidays = self::$holidaydays[$instanceid] ?? [];
        $records = array_filter($records, fn($r) => !isset($holidays[(int) $r->sessdate]));
        $summary->total_recorded = count($records);
        // Keep total_sessions as alias for backward compat.
        $summary->total_sessions = $summary->total_possible;
        $summary->present = 0;
        $summary->absent = 0;
        $summary->late = 0;
        $summary->excused = 0;

        foreach ($records as $r) {
            switch ($r->status) {
                case 'P':
                    $summary->present++;
                    break;
                case 'A':
                    $summary->absent++;
                    break;
                case 'L':
                    $summary->late++;
                    break;
                case 'E':
                    $summary->excused++;
                    break;
            }
        }

        self::set_percentages($summary);

        return $summary;
    }

    /**
     * Fill absent_pct and attendance_pct from a summary's counts. The one formula behind the gradebook,
     * transcript, certificate and client report; see get_attendance_summary() for the rule.
     *
     * @param \stdClass $summary With total_possible, absent, late, excused.
     */
    public static function set_percentages(\stdClass $summary): void {
        // Excused sessions leave the denominator so they neither help nor hurt the student.
        $denominator = max(0, $summary->total_possible - $summary->excused);

        // One number drives both percentages so the two columns sum to 100.
        $weightedabsent = $summary->absent + ($summary->late * self::LATE_WEIGHT);

        // No sessions possible yet = 100% attendance, 0% absent.
        if ($denominator > 0) {
            $summary->absent_pct = round(($weightedabsent / $denominator) * 100, 2);
            // The exact complement of the rounded absent_pct, so the two always add to exactly 100.
            $summary->attendance_pct = round(100 - $summary->absent_pct, 2);
        } else {
            $summary->absent_pct = 0.0;
            $summary->attendance_pct = 100.0;
        }
    }

    /**
     * A student's whole-course attendance across the registers they actually sit on in one course.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass Same fields as get_attendance_summary().
     */
    public static function get_course_summary(int $courseid, int $userid): \stdClass {
        global $DB;

        $out = (object) ['total_possible' => 0, 'total_recorded' => 0, 'present' => 0, 'absent' => 0,
            'late' => 0, 'excused' => 0];

        foreach (self::get_instances_in_course($courseid) as $inst) {
            $one = self::get_attendance_summary((int) $inst->id, $userid);
            // Another class's register on the same course says nothing about this student. Membership is
            // read from the table: groups_is_member() answers by what the viewer may see.
            if (
                $one->total_recorded === 0 && !empty($inst->groupid)
                    && !$DB->record_exists('groups_members', ['groupid' => (int) $inst->groupid, 'userid' => $userid])
            ) {
                continue;
            }
            // The largest, not the sum: a student moved between parallel classes has two registers over one program.
            $out->total_possible = max($out->total_possible, $one->total_possible);
            $out->total_recorded += $one->total_recorded;
            $out->present += $one->present;
            $out->absent += $one->absent;
            $out->late += $one->late;
            $out->excused += $one->excused;
        }
        $out->total_sessions = $out->total_possible;
        self::set_percentages($out);

        return $out;
    }

    /**
     * A student's attendance over the sessions recorded so far in one course, the figure a warning reads.
     * The whole-course figure of get_course_summary() counts the weeks not yet taught as attended, so six
     * absent weeks at the start of a 36-week course still read 83 percent there; here they read 0. Same
     * registers, same late weight, same treatment of excused sessions and holidays.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass Same fields as get_course_summary(), with total_possible equal to total_recorded,
     *                   plus countable: the recorded sessions that are not excused.
     */
    public static function get_recorded_summary(int $courseid, int $userid): \stdClass {
        $out = self::get_course_summary($courseid, $userid);
        $out->total_possible = $out->total_recorded;
        $out->total_sessions = $out->total_recorded;
        $out->countable = max(0, $out->total_recorded - $out->excused);
        self::set_percentages($out);

        return $out;
    }

    /**
     * SQL for one record's attended share, for figures that run over recorded sessions only (a week in the
     * digest, a cohort's average so far), where a whole-course denominator means nothing. Same late weight.
     * Use with SUM() over a countable of every status but E.
     *
     * @param string $alias Alias of mhattendance_records.
     * @return string
     */
    public static function attended_sql(string $alias): string {
        $late = 1 - self::LATE_WEIGHT;
        return "CASE WHEN {$alias}.status = 'P' THEN 1.0 WHEN {$alias}.status = 'L' THEN {$late} ELSE 0 END";
    }

    /**
     * SQL that keeps a record off a day the suite later made a holiday, for the readers that aggregate
     * records in SQL (the at-risk badge, the digest week, the cohort averages). The same days
     * mhattendance_get_holiday_set() drops: the suite's own events, course-wide or on the register's class,
     * which all start at a midnight, as sessdate does.
     *
     * @param string $alias Alias of mhattendance_records in the caller's query.
     * @return string A condition, "1=1" where the suite's holiday table is not installed.
     */
    public static function not_on_holiday_sql(string $alias): string {
        global $DB;
        if (!$DB->get_manager()->table_exists('block_meetinghouse_admin_holiday_events')) {
            return '1=1';
        }
        return "NOT EXISTS (SELECT 1
                              FROM {block_meetinghouse_admin_holiday_events} hhe
                              JOIN {event} hev ON hev.id = hhe.eventid
                              JOIN {mhattendance} hca ON hca.id = {$alias}.instanceid
                             WHERE hev.courseid = hca.course
                               AND (hev.groupid = 0 OR hev.groupid = hca.groupid)
                               AND hev.timestart <= {$alias}.sessdate
                               AND hev.timestart + hev.timeduration >= {$alias}.sessdate)";
    }

    /**
     * Mark a student's absent and late sessions on one day as excused, on every register, and bring the
     * gradebook along. Present stays present: they showed up.
     *
     * @param int $userid
     * @param int $date Any time on the day.
     * @return int Sessions changed.
     */
    public static function excuse_day(int $userid, int $date): int {
        global $DB;
        self::require_lib();

        $midnight = usergetmidnight($date);
        $select = "userid = :uid AND sessdate = :d AND status IN ('A', 'L')";
        $params = ['uid' => $userid, 'd' => $midnight];
        $rows = $DB->get_records_select('mhattendance_records', $select, $params, '', 'id, instanceid');
        if (!$rows) {
            return 0;
        }
        $DB->set_field_select('mhattendance_records', 'status', 'E', $select, $params);

        foreach (array_unique(array_column($rows, 'instanceid')) as $instanceid) {
            if ($instance = self::get_instance((int) $instanceid)) {
                mhattendance_update_grades($instance, $userid);
            }
        }
        return count($rows);
    }

    /**
     * Get the most recent attendance record for a single user.
     *
     * @param int $instanceid
     * @param int $userid
     * @return \stdClass|null Record with sessdate, sessionnumber, status; null if none.
     */
    public static function get_latest_session(int $instanceid, int $userid): ?\stdClass {
        global $DB;
        $rows = $DB->get_records(
            'mhattendance_records',
            ['instanceid' => $instanceid, 'userid' => $userid],
            'sessdate DESC, sessionnumber DESC',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * Get the most recent attendance record for each of a list of users in
     * one query. Returns userid => record (or missing key if no records).
     *
     * @param int $instanceid
     * @param array $userids
     * @param int $sessionnumber Optional: restrict to one session number.
     *                           0 = latest across all sessions.
     * @return array userid => stdClass{sessdate, sessionnumber, status}
     */
    public static function get_latest_for_users(
        int $instanceid,
        array $userids,
        int $sessionnumber = 0
    ): array {
        global $DB;
        if (empty($userids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
        $params['iid'] = $instanceid;

        $sessfiltera = '';
        $sessfilterb = '';
        if ($sessionnumber > 0) {
            $sessfiltera = ' AND a.sessionnumber = :sn_a';
            $sessfilterb = ' AND b.sessionnumber = :sn_b';
            $params['sn_a'] = $sessionnumber;
            $params['sn_b'] = $sessionnumber;
        }

        // Per user, pick the row with the largest (sessdate, sessionnumber).
        // Self-join style so it stays portable across MySQL/Postgres.
        $sql = "SELECT a.userid, a.sessdate, a.sessionnumber, a.status
                  FROM {mhattendance_records} a
             LEFT JOIN {mhattendance_records} b
                    ON b.instanceid = a.instanceid
                   AND b.userid = a.userid
                   {$sessfilterb}
                   AND (b.sessdate > a.sessdate
                        OR (b.sessdate = a.sessdate
                            AND b.sessionnumber > a.sessionnumber))
                 WHERE a.instanceid = :iid
                   AND a.userid {$insql}
                   {$sessfiltera}
                   AND b.id IS NULL";
        $result = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $result[$row->userid] = $row;
        }
        return $result;
    }

    /**
     * Get attendance records for a specific date and session.
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @return array userid => record object.
     */
    public static function get_session_attendance(int $instanceid, int $sessdate, int $sessionnumber): array {
        global $DB;

        $records = $DB->get_records('mhattendance_records', [
            'instanceid' => $instanceid,
            'sessdate' => $sessdate,
            'sessionnumber' => $sessionnumber,
        ]);

        $byuser = [];
        foreach ($records as $r) {
            $byuser[$r->userid] = $r;
        }
        return $byuser;
    }

    /**
     * Check if attendance has been FINALIZED for a specific session on a date.
     * A session with only draft records still returns false  -  drafts are not
     * yet committed and the teacher can still edit them.
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     */
    public static function is_session_taken(int $instanceid, int $sessdate, int $sessionnumber): bool {
        global $DB;
        return $DB->record_exists_select(
            'mhattendance_records',
            'instanceid = :iid AND sessdate = :sd AND sessionnumber = :sn AND finalized = 1',
            ['iid' => $instanceid, 'sd' => $sessdate, 'sn' => $sessionnumber]
        );
    }

    /**
     * Like is_session_taken(), but scoped to a single group. Returns true if
     * at least one MEMBER of the group has a finalized record for the given
     * session. Group id 0 means "not group-scoped" and falls back to the
     * plain is_session_taken() semantics. A negative id (NO_GROUP) means
     * nobody, and nobody's session is never taken.
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @param int $groupid
     */
    public static function is_session_taken_for_group(
        int $instanceid,
        int $sessdate,
        int $sessionnumber,
        int $groupid
    ): bool {
        if ($groupid < 0) {
            return false;
        }
        if ($groupid <= 0) {
            return self::is_session_taken($instanceid, $sessdate, $sessionnumber);
        }
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {mhattendance_records} a
               JOIN {groups_members} gm ON gm.userid = a.userid
              WHERE a.instanceid = :iid
                AND a.sessdate = :sd
                AND a.sessionnumber = :sn
                AND a.finalized = 1
                AND gm.groupid = :gid",
            ['iid' => $instanceid, 'sd' => $sessdate, 'sn' => $sessionnumber, 'gid' => $groupid]
        );
    }

    /**
     * Check if a session has any draft records (attendance started but not yet
     * finalized). Used by the UI to show a 'Resume draft' state.
     *
     * @param int $instanceid
     * @param int $sessdate
     * @param int $sessionnumber
     * @param int $groupid
     */
    public static function is_session_draft(
        int $instanceid,
        int $sessdate,
        int $sessionnumber,
        int $groupid = 0
    ): bool {
        global $DB;
        $select = 'instanceid = :iid AND sessdate = :sd AND sessionnumber = :sn AND finalized = 0';
        $params = ['iid' => $instanceid, 'sd' => $sessdate, 'sn' => $sessionnumber];
        if ($groupid > 0) {
            $select .= self::group_member_sql('userid', $params, $groupid);
        }
        return $DB->record_exists_select('mhattendance_records', $select, $params);
    }

    // Audit of overdue and unfinalized sessions.

    /**
     * Get overdue attendance sessions (not yet taken for past dates).
     *
     * @param int $instanceid 0 = all instances.
     * @param bool $includetoday When true, also include today's sessions that
     *                           haven't been taken yet (regardless of time of
     *                           day). When false, only include sessions on
     *                           dates strictly before today.
     * @param int $groupid A session counts as taken for this class only when one of its own members has
     *                     a finalized mark: on a shared register another class's marks say nothing.
     *                     0 = any mark on the register.
     * @return \stdClass[] Each with instanceid, name, courseid, sessdate, sessionnumber.
     */
    public static function get_overdue_sessions(
        int $instanceid = 0,
        bool $includetoday = false,
        int $groupid = 0
    ): array {
        global $DB;

        self::require_lib();

        $today = usergetmidnight(time());
        // Upper bound of the walk: today inclusive if flag set, else
        // strictly before today.
        $lastdate = $includetoday ? $today : usergetmidnight($today - 3 * HOURSECS);
        $instances = $instanceid
            ? [self::get_instance($instanceid)]
            : $DB->get_records('mhattendance');

        $overdue = [];

        foreach ($instances as $inst) {
            if (!$inst) {
                continue;
            }

            // Defensive guard: an unset / inverted date range used to
            // walk one query per day from epoch onward.
            $startdate = (int) $inst->startdate;
            $enddate   = (int) $inst->enddate;
            // A class with no end date yet is still running and is audited up to today.
            if ($enddate <= 0 && $startdate > 0) {
                $enddate = $lastdate;
            }
            if ($startdate <= 0 || $enddate <= 0 || $enddate < $startdate) {
                continue;
            }

            $activedays = array_map('intval', explode(',', $inst->days_of_week));
            $sessions = self::get_sessions($inst->id);

            // Pull every holiday in this instance's date range in ONE
            // query, then check the set locally per day.
            $holidays = mhattendance_get_holiday_set(
                $startdate,
                min($enddate, $lastdate),
                (int) $inst->course,
                (int) $inst->groupid
            );

            // Every finalized (day, session) of the register, or of this class on it, in one query.
            $params = ['iid' => $inst->id];
            $groupsql = $groupid > 0 ? self::group_member_sql('r.userid', $params, $groupid) : '';
            $taken = [];
            $rs = $DB->get_recordset_sql(
                "SELECT DISTINCT r.sessdate, r.sessionnumber
                   FROM {mhattendance_records} r
                  WHERE r.instanceid = :iid AND r.finalized = 1 $groupsql",
                $params
            );
            foreach ($rs as $r) {
                $taken[$r->sessdate . ':' . $r->sessionnumber] = true;
            }
            $rs->close();

            // Walk each date from startdate to today (or yesterday).
            $date = usergetmidnight($startdate);
            while ($date <= $lastdate && $date <= $enddate) {
                $dow = (int) date('w', $date);

                // Skip non-active days and holidays. The step is midnight to midnight, not a flat 24 hours: past
                // a clock change a flat step lands an hour off midnight, and then no holiday key and no record
                // matches for the rest of the course.
                if (!in_array($dow, $activedays, true) || isset($holidays[$date])) {
                    $date = usergetmidnight($date + DAYSECS + 3 * HOURSECS);
                    continue;
                }

                // Check each session.
                foreach ($sessions as $sess) {
                    if (!isset($taken[$date . ':' . $sess->sessionnumber])) {
                        $entry = new \stdClass();
                        $entry->instanceid = $inst->id;
                        $entry->name = $inst->name;
                        $entry->courseid = $inst->course;
                        $entry->sessdate = $date;
                        $entry->sessionnumber = $sess->sessionnumber;
                        $entry->starttime = $sess->starttime;
                        $entry->endtime = $sess->endtime;
                        $overdue[] = $entry;
                    }
                }

                $date = usergetmidnight($date + DAYSECS + 3 * HOURSECS);
            }
        }

        return $overdue;
    }

    /**
     * The classes a register serves, for a per-class walk: its own group when locked to one, else every
     * course group with members; a course with no groups is one class, keyed 0.
     *
     * @param \stdClass $inst mhattendance row
     * @return array groupid => group name
     */
    private static function class_groups(\stdClass $inst): array {
        global $DB;
        if (!empty($inst->groupid)) {
            return [(int) $inst->groupid
                => format_string((string) $DB->get_field('groups', 'name', ['id' => $inst->groupid]))];
        }
        $groups = [];
        foreach ($DB->get_records('groups', ['courseid' => $inst->course], 'name ASC', 'id, name') as $g) {
            // Skip groups with no members - nothing to audit.
            if ($DB->record_exists('groups_members', ['groupid' => $g->id])) {
                $groups[(int) $g->id] = format_string($g->name);
            }
        }
        return $groups ?: [0 => ''];
    }

    /**
     * Overdue sessions of one register, one row per class and session: on a shared register a session one
     * class took is still missing for the other. The site audit, the register's own audit page, the digest
     * count and the closeout step all read this, so none of them hides a class behind another.
     *
     * @param int $instanceid
     * @param bool $includetoday As get_overdue_sessions().
     * @return \stdClass[] get_overdue_sessions() rows plus groupid and groupname.
     */
    public static function get_overdue_per_class(int $instanceid, bool $includetoday = false): array {
        $inst = self::get_instance($instanceid);
        if (!$inst) {
            return [];
        }
        $out = [];
        foreach (self::class_groups($inst) as $gid => $gname) {
            foreach (self::get_overdue_sessions($instanceid, $includetoday, $gid) as $e) {
                $e->groupid = $gid;
                $e->groupname = $gname;
                $out[] = $e;
            }
        }
        return $out;
    }

    /**
     * Unified overdue audit across every currently-running instance, enriched
     * with course name, group name, and the assigned teacher(s).
     *
     * "Running" = today falls between startdate and enddate. Closed instances
     * are skipped so the list only surfaces things the user can still act on.
     *
     * Respects the viewer's permissions: only instances on which the viewer
     * has mod/mhattendance:audit are included.
     *
     * @param int $viewerid User ID of the viewer (for capability check).
     * @return \stdClass[] One row per overdue session, with: courseid,
     *                    coursename, instanceid, cmid, instancename, groupid,
     *                    groupname, cohortid, cohortname, sessdate,
     *                    sessionnumber, starttime, endtime, teachers (array
     *                    of fullname strings).
     */
    public static function get_all_overdue(int $viewerid): array {
        global $DB;

        self::require_lib();

        $today = usergetmidnight(time());
        $instances = $DB->get_records_select(
            'mhattendance',
            'startdate <= :t1 AND (enddate = 0 OR enddate >= :t2)',
            ['t1' => $today, 't2' => $today]
        );

        if (empty($instances)) {
            return [];
        }

        // Pre-fetch teacher lists keyed by (courseid, groupid).
        $teachersmap = self::build_teachers_map(array_column($instances, 'course'));

        // Pre-fetch cohort-per-group maps per course.
        $groupcohortmaps = [];
        $cohortnames = [];
        $now = time();

        $out = [];
        foreach ($instances as $inst) {
            $cm = get_coursemodule_from_instance('mhattendance', $inst->id);
            if (!$cm) {
                continue;
            }
            $modctx = \context_module::instance($cm->id);
            if (!has_capability('mod/mhattendance:audit', $modctx, $viewerid)) {
                continue;
            }

            $coursename = format_string(
                $DB->get_field('course', 'fullname', ['id' => $inst->course])
            );

            if (!isset($groupcohortmaps[$inst->course])) {
                $groupcohortmaps[$inst->course] = self::get_groups_by_cohort($inst->course);
            }

            // Each class is audited on its own marks: a session another class took is still missing here.
            foreach (self::class_groups($inst) as $gid => $gname) {
                foreach (self::get_overdue_sessions($inst->id, true, (int) $gid) as $e) {
                    // Resolve the cohort for this group.
                    $cid = 0;
                    $cname = '';
                    if ($gid && isset($groupcohortmaps[$inst->course][$gid])) {
                        $cid = (int) $groupcohortmaps[$inst->course][$gid];
                    } else if (!empty($inst->cohortid)) {
                        $cid = (int) $inst->cohortid;
                    }
                    if ($cid) {
                        if (!isset($cohortnames[$cid])) {
                            $cohortnames[$cid] = format_string(
                                (string) $DB->get_field(
                                    'cohort',
                                    'name',
                                    ['id' => $cid]
                                )
                            );
                        }
                        $cname = $cohortnames[$cid];
                    }

                    // Teachers = group-member teachers only. No course-wide
                    // fallback: if the group has no assigned teacher, the
                    // audit row makes that visible rather than naming
                    // everyone in the course.
                    $key = $inst->course . ':' . $gid;
                    $teachers = $teachersmap[$key] ?? [];

                    $row = new \stdClass();
                    $row->courseid = (int) $inst->course;
                    $row->coursename = $coursename;
                    $row->instanceid = (int) $inst->id;
                    $row->cmid = (int) $cm->id;
                    $row->instancename = format_string($inst->name);
                    $row->groupid = (int) $gid;
                    $row->groupname = (string) $gname;
                    $row->cohortid = $cid;
                    $row->cohortname = $cname;
                    $row->sessdate = (int) $e->sessdate;
                    $row->sessionnumber = (int) $e->sessionnumber;
                    $row->starttime = $e->starttime;
                    $row->endtime = $e->endtime;
                    $row->teachers = $teachers;

                    // Classify: past / today_overdue / today_pending.
                    $row->daysold = (int) floor(($today - $row->sessdate) / DAYSECS);
                    if ($row->sessdate < $today) {
                        $row->status = 'past';
                    } else {
                        [$eh, $em] = array_pad(
                            explode(':', (string) $row->endtime, 2),
                            2,
                            0
                        );
                        $sessend = $row->sessdate + ((int) $eh) * HOURSECS
                            + ((int) $em) * MINSECS;
                        $row->status = ($now > $sessend)
                            ? 'today_overdue' : 'today_pending';
                    }

                    $out[] = $row;
                }
            }
        }

        // Order: oldest first (chase the pile-up), today's pending at the
        // bottom because it's not late yet.
        usort($out, function ($a, $b) {
            if ($a->sessdate !== $b->sessdate) {
                return $a->sessdate <=> $b->sessdate;
            }
            return $a->sessionnumber <=> $b->sessionnumber;
        });

        return $out;
    }

    /**
     * Build a map of (courseid, groupid) => array of teacher fullnames for a
     * list of courses. A teacher is any enrolled user with
     * mod/mhattendance:takeattendance who is ALSO a member of the group.
     * Being enrolled as a teacher in the course is not enough - group
     * membership is required, since that's what grants access to take
     * attendance for a specific class.
     *
     * @param array $courseids
     * @return array key "courseid:groupid" => array of name strings
     */
    private static function build_teachers_map(array $courseids): array {
        $courseids = array_unique(array_map('intval', $courseids));
        if (empty($courseids)) {
            return [];
        }

        $out = [];
        foreach ($courseids as $courseid) {
            $ctx = \context_course::instance($courseid);
            // The fullname() call wants every name field the site's fullname format
            // may use, or it logs a missing-field debug line per teacher.
            $namefields = \core_user\fields::for_name()->get_sql('u')->selects;
            $teachers = get_enrolled_users(
                $ctx,
                'mod/mhattendance:takeattendance',
                0,
                'u.id' . $namefields
            );
            if (empty($teachers)) {
                continue;
            }

            foreach ($teachers as $t) {
                $fn = fullname($t);
                foreach (self::member_group_ids($courseid, (int) $t->id) as $gid) {
                    $key = $courseid . ':' . $gid;
                    if (!isset($out[$key])) {
                        $out[$key] = [];
                    }
                    if (!in_array($fn, $out[$key], true)) {
                        $out[$key][] = $fn;
                    }
                }
            }
        }
        return $out;
    }

    // Behavior incidents and types.

    /**
     * Log a behavior incident.
     *
     * @param int $instanceid
     * @param int $userid
     * @param int $typeid
     * @param int $sessdate
     * @param ?int $sessionnumber
     * @param string $notes
     * @param int $createdby
     * @return int Record ID.
     */
    public static function log_behavior(
        int $instanceid,
        int $userid,
        int $typeid,
        int $sessdate,
        ?int $sessionnumber,
        string $notes,
        int $createdby
    ): int {
        global $DB;

        $record = new \stdClass();
        $record->instanceid = $instanceid;
        $record->userid = $userid;
        $record->typeid = $typeid;
        $record->sessdate = $sessdate;
        $record->sessionnumber = $sessionnumber;
        $record->notes = $notes;
        $record->createdby = $createdby;
        $record->timecreated = time();

        return $DB->insert_record('mhattendance_behaviors', $record);
    }

    /**
     * Get behavior types.
     */
    public static function get_behavior_types(): array {
        global $DB;
        return $DB->get_records('mhattendance_beh_types', ['active' => 1], 'sortorder ASC');
    }

    /**
     * Get behavior incidents for a user in an instance.
     *
     * @param int $instanceid
     * @param int $userid
     */
    public static function get_behavior_incidents(int $instanceid, int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT b.*, bt.name AS typename, bt.deduction, bt.compound
               FROM {mhattendance_behaviors} b
               JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
              WHERE b.instanceid = :iid AND b.userid = :uid
           ORDER BY b.timecreated ASC",
            ['iid' => $instanceid, 'uid' => $userid]
        );
    }

    /**
     * Calculate total behavior deduction for a user in an instance.
     *
     * Respects compound vs flat deduction per behavior type.
     *
     * @param int $instanceid
     * @param int $userid
     * @return float Total deduction as percentage points.
     */
    public static function calculate_behavior_deduction(int $instanceid, int $userid): float {
        return self::deduction_from_incidents(self::get_behavior_incidents($instanceid, $userid));
    }

    /**
     * The one deduction rule, for readers that fetch incidents in bulk: a compound type doubles with
     * each repeat (1x, 2x, 4x), a flat type costs the same every time.
     *
     * @param \stdClass[] $incidents One student's incidents on one register, oldest first, each with
     *                               typeid, deduction and compound.
     * @return float Percentage points.
     */
    public static function deduction_from_incidents(array $incidents): float {
        $bytype = [];
        foreach ($incidents as $inc) {
            $bytype[$inc->typeid][] = $inc;
        }

        $total = 0.0;
        foreach ($bytype as $group) {
            $first = reset($group);
            if ($first->compound) {
                foreach ($group as $i => $inc) {
                    $total += $inc->deduction * pow(2, $i);
                }
            } else {
                $total += $first->deduction * count($group);
            }
        }

        return round($total, 2);
    }

    /**
     * Get behavior summary: incidents, deduction, behavior score.
     *
     * @param int $instanceid
     * @param int $userid
     */
    public static function get_behavior_summary(int $instanceid, int $userid): \stdClass {
        $summary = new \stdClass();
        $summary->incidents = self::get_behavior_incidents($instanceid, $userid);
        $summary->incident_count = count($summary->incidents);
        $summary->total_deduction = self::calculate_behavior_deduction($instanceid, $userid);
        $summary->behavior_score = max(0, round(100 - $summary->total_deduction, 2));
        return $summary;
    }

    // Program dates and cohorts.

    /**
     * Get program dates for a user across all instances in a course.
     *
     * @param int $courseid
     * @param int $userid
     */
    public static function get_program_dates(int $courseid, int $userid): \stdClass {
        global $DB;

        $dates = new \stdClass();
        $dates->start_date = $DB->get_field_sql(
            "SELECT MIN(a.sessdate)
               FROM {mhattendance_records} a
               JOIN {mhattendance} ca ON ca.id = a.instanceid
              WHERE ca.course = :courseid AND a.userid = :userid",
            ['courseid' => $courseid, 'userid' => $userid]
        ) ?: null;

        $dates->end_date = $DB->get_field_sql(
            "SELECT MAX(a.sessdate)
               FROM {mhattendance_records} a
               JOIN {mhattendance} ca ON ca.id = a.instanceid
              WHERE ca.course = :courseid AND a.userid = :userid",
            ['courseid' => $courseid, 'userid' => $userid]
        ) ?: null;

        return $dates;
    }

    /**
     * For a course, return the cohorts that overlap with the course's group
     * members. Each entry is an object with id (cohortid), name (cohort name),
     * and groupcount (how many groups in this course contain any members of
     * the cohort). Used by the cohort dropdown in the group selector.
     *
     * @param int $courseid
     * @return array cohortid => stdClass{id, name, groupcount}
     */
    public static function get_course_cohorts(int $courseid): array {
        global $DB;
        $sql = "SELECT c.id, c.name,
                       COUNT(DISTINCT gm.groupid) AS groupcount
                  FROM {cohort} c
                  JOIN {cohort_members} cm ON cm.cohortid = c.id
                  JOIN {groups_members} gm ON gm.userid = cm.userid
                  JOIN {groups} g ON g.id = gm.groupid
                 WHERE g.courseid = :cid
              GROUP BY c.id, c.name
              ORDER BY c.name ASC";
        return $DB->get_records_sql($sql, ['cid' => $courseid]);
    }

    /**
     * For a course, return groupid => cohortid mapping. Each group is
     * attributed to the cohort with the most members in it. Groups whose
     * members don't belong to any cohort are omitted.
     *
     * @param int $courseid
     * @return array groupid => cohortid
     */
    public static function get_groups_by_cohort(int $courseid): array {
        global $DB;
        $sql = "SELECT gm.groupid, cm.cohortid, COUNT(*) AS membercount
                  FROM {groups} g
                  JOIN {groups_members} gm ON gm.groupid = g.id
                  JOIN {cohort_members} cm ON cm.userid = gm.userid
                 WHERE g.courseid = :cid
              GROUP BY gm.groupid, cm.cohortid
              ORDER BY gm.groupid ASC, membercount DESC";
        // Recordset because get_records_sql keys by the first column, which
        // silently drops rows when groupid repeats (one row per cohort).
        $recordset = $DB->get_recordset_sql($sql, ['cid' => $courseid]);
        $result = [];
        foreach ($recordset as $row) {
            // ORDER BY membercount DESC means the first occurrence of each
            // groupid is the dominant cohort. Keep that one.
            if (!isset($result[$row->groupid])) {
                $result[(int) $row->groupid] = (int) $row->cohortid;
            }
        }
        $recordset->close();
        return $result;
    }

    /**
     * Get the cohorts that currently have at least one running attendance
     * instance serving their members. "Running" = today falls between
     * instance startdate and enddate.
     *
     * Each entry carries:
     *  - id, name (cohort)
     *  - instancecount: number of running mhattendance instances
     *  - coursecount: number of distinct courses those instances live in
     *  - membercount: distinct cohort members enrolled in any of those courses
     *
     * @return \stdClass[] keyed by cohort id, alphabetically ordered by name.
     */
    public static function get_active_cohorts(): array {
        global $DB;

        $today = usergetmidnight(time());

        // Any cohort whose members are enrolled in a course that has a
        // currently-running mhattendance instance.
        $sql = "SELECT c.id, c.name,
                       COUNT(DISTINCT ca.id) AS instancecount,
                       COUNT(DISTINCT ca.course) AS coursecount,
                       COUNT(DISTINCT cm.userid) AS membercount
                  FROM {cohort} c
                  JOIN {cohort_members} cm ON cm.cohortid = c.id
                  JOIN {user_enrolments} ue ON ue.userid = cm.userid
                  JOIN {enrol} e ON e.id = ue.enrolid
                  JOIN {mhattendance} ca ON ca.course = e.courseid
                 WHERE ca.startdate <= :t1
                   AND (ca.enddate = 0 OR ca.enddate >= :t2)
              GROUP BY c.id, c.name
              ORDER BY c.name ASC";

        return $DB->get_records_sql($sql, ['t1' => $today, 't2' => $today]);
    }

    /**
     * For one cohort, return one row per (attendance instance, group) pair
     * where the cohort has members. Each row carries everything the cohort
     * overview page needs to render a sortable table: course + activity name,
     * group name, cm id, student count (cohort members only), aggregate
     * attendance %, latest session status and date.
     *
     * @param int $cohortid
     * @param int $viewerid User id for capability gating.
     * @param bool $includeended
     * @return \stdClass[]
     */
    public static function get_cohort_groups_overview(
        int $cohortid,
        int $viewerid,
        bool $includeended = false
    ): array {
        global $DB;

        $today = usergetmidnight(time());

        // Pull cohort members once.
        $members = $DB->get_fieldset_sql(
            "SELECT userid FROM {cohort_members} WHERE cohortid = :cid",
            ['cid' => $cohortid]
        );
        if (empty($members)) {
            return [];
        }
        $memberset = array_flip($members);

        // Mhattendance instances in courses where cohort members are
        // enrolled. Default: currently-running only. With $includeended:
        // any instance that has already started (running or ended), so
        // past classes are reachable too.
        $datefilter = "ca.startdate <= :t1 AND (ca.enddate = 0 OR ca.enddate >= :t2)";
        $dateparams = ['t1' => $today, 't2' => $today];
        if ($includeended) {
            $datefilter = "ca.startdate > 0 AND ca.startdate <= :t1";
            $dateparams = ['t1' => $today];
        }
        $sql = "SELECT DISTINCT ca.id AS instanceid, ca.name AS instancename,
                                ca.course AS courseid, ca.groupid AS lockedgroupid,
                                ca.enddate AS enddate,
                                c.fullname AS coursename,
                                cm.id AS cmid
                           FROM {mhattendance} ca
                           JOIN {course} c ON c.id = ca.course
                           JOIN {course_modules} cm ON cm.instance = ca.id
                           JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
                           JOIN {enrol} e ON e.courseid = ca.course
                           JOIN {user_enrolments} ue ON ue.enrolid = e.id
                           JOIN {cohort_members} cmb ON cmb.userid = ue.userid
                          WHERE cmb.cohortid = :cid
                            AND {$datefilter}
                       ORDER BY c.fullname ASC, ca.name ASC";
        $instances = $DB->get_records_sql($sql, ['cid' => $cohortid] + $dateparams);

        $out = [];
        foreach ($instances as $inst) {
            $modctx = \context_module::instance($inst->cmid);
            if (!has_capability('mod/mhattendance:view', $modctx, $viewerid)) {
                continue;
            }

            // Figure out which groups apply. If the instance is locked to a
            // specific group, use only that; otherwise enumerate all groups
            // in the course.
            if (!empty($inst->lockedgroupid)) {
                $groups = [];
                $g = $DB->get_record('groups', ['id' => $inst->lockedgroupid]);
                if ($g) {
                    $groups[$g->id] = $g;
                }
            } else {
                $groups = $DB->get_records(
                    'groups',
                    ['courseid' => $inst->courseid],
                    'name ASC'
                );
            }

            // A register that serves the whole course, with no class group holding this cohort (the
            // cohort-wide register New intake makes), is one row for the course, or it never appears.
            $listed = false;
            foreach ($groups as $g) {
                $groupmembers = $DB->get_fieldset_sql(
                    "SELECT userid FROM {groups_members} WHERE groupid = :gid",
                    ['gid' => $g->id]
                );
                if (array_intersect($groupmembers, $members)) {
                    $listed = true;
                    break;
                }
            }
            if (!$listed && empty($inst->lockedgroupid)) {
                $groups = [0 => (object) ['id' => 0, 'name' => get_string('register_wholecourse', 'mhattendance')]];
            }

            foreach ($groups as $g) {
                // Cohort members who are in this group, or on the whole register.
                $groupmembers = $g->id
                    ? $DB->get_fieldset_sql("SELECT userid FROM {groups_members} WHERE groupid = :gid", ['gid' => $g->id])
                    : array_keys(self::get_students((int) $inst->instanceid, 0));
                $overlap = array_intersect($groupmembers, $members);
                if (empty($overlap)) {
                    continue;
                }

                // Average attendance across this overlap.
                $pcts = [];
                foreach ($overlap as $uid) {
                    $summary = self::get_attendance_summary($inst->instanceid, $uid);
                    if ($summary->total_recorded > 0) {
                        $pcts[] = $summary->attendance_pct;
                    }
                }
                $avgpct = $pcts ? round(array_sum($pcts) / count($pcts), 1) : null;

                // Latest session among any of these users.
                $latestmap = self::get_latest_for_users(
                    $inst->instanceid,
                    array_values($overlap)
                );
                $latest = null;
                foreach ($latestmap as $rec) {
                    if (
                        !$latest || $rec->sessdate > $latest->sessdate
                        || ($rec->sessdate === $latest->sessdate
                            && $rec->sessionnumber > $latest->sessionnumber)
                    ) {
                        $latest = $rec;
                    }
                }

                $row = new \stdClass();
                $row->instanceid = (int) $inst->instanceid;
                $row->instancename = format_string($inst->instancename);
                $row->cmid = (int) $inst->cmid;
                $row->courseid = (int) $inst->courseid;
                $row->coursename = format_string($inst->coursename);
                $row->groupid = (int) $g->id;
                $row->groupname = format_string($g->name);
                $row->studentcount = count($overlap);
                $row->avgpct = $avgpct;
                $row->latestdate = $latest ? (int) $latest->sessdate : null;
                $row->latestsession = $latest ? (int) $latest->sessionnumber : null;
                $row->lateststatus = $latest ? $latest->status : null;
                $row->ended = ((int) $inst->enddate) > 0
                    && ((int) $inst->enddate) < $today;
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Cohorts that have at least one mhattendance instance which has
     * already started (running or ended). Used to populate the class
     * directory's cohort filter across full history.
     *
     * @return \stdClass[] id => {id, name}
     */
    public static function get_cohorts_with_attendance(): array {
        global $DB;

        $today = usergetmidnight(time());

        $sql = "SELECT DISTINCT c.id, c.name
                  FROM {cohort} c
                  JOIN {cohort_members} cm ON cm.cohortid = c.id
                  JOIN {user_enrolments} ue ON ue.userid = cm.userid
                  JOIN {enrol} e ON e.id = ue.enrolid
                  JOIN {mhattendance} ca ON ca.course = e.courseid
                 WHERE ca.startdate > 0 AND ca.startdate <= :t1
              ORDER BY c.name ASC";

        return $DB->get_records_sql($sql, ['t1' => $today]);
    }

    /**
     * Site-wide class directory for oversight roles. One row per
     * (cohort, class) where a class is an (attendance instance, group)
     * pair - the same granularity teachers and coordinators see, so
     * every current class appears as its own row rather than being
     * collapsed into its parent activity. Reuses the per-cohort group
     * overview, which carries the aggregate attendance %, latest
     * session, student count, and the cmid/groupid needed to jump
     * straight into that class's recorded attendance.
     *
     * @param int $viewerid User id for per-instance capability gating.
     * @param string $status 'current' (running only, default) or 'all'
     *                       (running and ended).
     * @return \stdClass[]
     */
    public static function get_all_classes_overview(
        int $viewerid,
        string $status = 'current'
    ): array {
        $includeended = ($status === 'all');
        $cohorts = $includeended
            ? self::get_cohorts_with_attendance()
            : self::get_active_cohorts();

        $out = [];
        foreach ($cohorts as $co) {
            $rows = self::get_cohort_groups_overview(
                (int) $co->id,
                $viewerid,
                $includeended
            );
            foreach ($rows as $r) {
                $r->cohortid = (int) $co->id;
                $r->cohortname = format_string($co->name);
                $out[] = $r;
            }
        }

        return $out;
    }
}
