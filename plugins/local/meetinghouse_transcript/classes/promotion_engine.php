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
 * Retiring a student from a course they have left.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Retiring a student from a course they have left.
 *
 * A transcript reaches a student's grades for a level through group
 * membership: schemes attach to groups, and data_collector only resolves a
 * scheme while the student is still in one of them. So a student who has
 * finished a level must keep that group membership, or the level goes dark
 * on their transcript.
 *
 * What marks them as gone is therefore the role, not the group. This swaps
 * their student role in the old course for a former-student role, leaving
 * enrolment and group membership alone.
 */
class promotion_engine {
    /**
     * The role a student is given in a course they have left.
     *
     * Configured in plugin settings; falls back to sniffing the role table
     * for a shortname or name containing "complet" so a fresh install
     * behaves sensibly before the setting is touched.
     *
     * @return int Role id, or 0 when none can be resolved.
     */
    public static function get_completed_roleid(): int {
        global $DB;

        $configured = (int) get_config('local_meetinghouse_transcript', 'completedroleid');
        if ($configured > 0 && $DB->record_exists('role', ['id' => $configured])) {
            return $configured;
        }

        $roles = $DB->get_records('role', null, 'sortorder ASC', 'id, shortname, name');
        foreach ($roles as $r) {
            if (
                stripos($r->shortname, 'complet') !== false
                    || stripos((string) $r->name, 'complet') !== false
            ) {
                return (int) $r->id;
            }
        }

        // Role setup's own former-student role, on a site that never named one.
        foreach ($roles as $r) {
            if ($r->shortname === pm_roles::FORMER_STUDENT) {
                return (int) $r->id;
            }
        }

        return 0;
    }

    /**
     * SQL that keeps retired students off rosters and student counts.
     *
     * Retirement is recorded as a role in the old course, and the setting
     * naming that role can change afterwards. Excluding only the role the
     * setting names today would put everyone retired under an earlier role
     * back on the roster the moment it moved, so the role each promotion
     * actually used (local_meetinghouse_transcript_promotions.completedroleid) is excluded
     * too, for that user and that course only.
     *
     * @param string $useridexpr   SQL expression for the user id, such as 'gm.userid'.
     * @param string $courseidexpr SQL expression for the course id, such as 'cl.courseid'.
     * @param string $prefix       Alias and parameter prefix, unique within the query.
     * @return array [string $sql, array $params]; $sql begins with ' AND NOT EXISTS'.
     */
    public static function former_role_exclusion_sql(
        string $useridexpr,
        string $courseidexpr,
        string $prefix = 'fx'
    ): array {
        $sql = " AND NOT EXISTS (
                    SELECT 1
                      FROM {role_assignments} {$prefix}ra
                      JOIN {context} {$prefix}ctx ON {$prefix}ctx.id = {$prefix}ra.contextid
                                             AND {$prefix}ctx.contextlevel = :{$prefix}ctxlevel
                                             AND {$prefix}ctx.instanceid = {$courseidexpr}
                     WHERE {$prefix}ra.userid = {$useridexpr}
                       AND ({$prefix}ra.roleid = :{$prefix}roleid
                            OR EXISTS (
                                SELECT 1
                                  FROM {local_meetinghouse_transcript_promotions} {$prefix}p
                                 WHERE {$prefix}p.userid = {$prefix}ra.userid
                                   AND {$prefix}p.sourcecourseid = {$prefix}ctx.instanceid
                                   AND {$prefix}p.completedroleid = {$prefix}ra.roleid)))";
        $params = [
            $prefix . 'ctxlevel' => CONTEXT_COURSE,
            $prefix . 'roleid' => self::get_completed_roleid(),
        ];
        return [$sql, $params];
    }

    /**
     * Roles a retirement may strip from the old course.
     *
     * Only student-archetype assignments are touched, so a teacher or
     * coordinator who also sat in the class keeps their access.
     *
     * @return int[]
     */
    public static function get_student_roleids(): array {
        global $DB;
        $ids = $DB->get_fieldset_select('role', 'id', 'archetype = ?', ['student']);
        return array_map('intval', $ids);
    }

    /**
     * Make someone a student of a course again who left it by an earlier
     * promotion: the former-student role goes, and the student role comes
     * back. Without it no roster lists them.
     *
     * @param int $userid
     * @param \context_course $context
     * @param bool $ensure Give the student role also to someone who holds neither
     * @return bool Whether they held a former-student role
     */
    public static function restore_student_role(int $userid, \context_course $context, bool $ensure = false): bool {
        global $DB;

        // The setting may have named another role when they left.
        $former = array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_promotions',
            'completedroleid',
            'userid = ? AND sourcecourseid = ? AND completedroleid IS NOT NULL',
            [$userid, $context->instanceid]
        ));
        $former = array_unique(array_filter(array_merge($former, [self::get_completed_roleid()])));
        $restored = false;
        foreach ($former as $roleid) {
            if (user_has_role_assignment($userid, $roleid, $context->id)) {
                role_unassign($roleid, $userid, $context->id);
                $restored = true;
            }
        }
        if ($restored || $ensure) {
            $held = $DB->get_fieldset_select(
                'role_assignments',
                'roleid',
                'userid = ? AND contextid = ?',
                [$userid, $context->id]
            );
            if (!array_intersect($held, array_diff(self::get_student_roleids(), $former))) {
                role_assign((int) $DB->get_field('role', 'id', ['shortname' => 'student']), $userid, $context->id);
            }
        }
        return $restored;
    }

    /**
     * Make someone a student of a course a class of theirs moves into:
     * enrolled, not left suspended by an earlier program, and without the
     * former-student role. An enrollment that is not suspended keeps its
     * dates; of a suspended one only an end that has passed goes.
     *
     * @param \stdClass|null $instance Manual enrollment instance; null leaves enrollments as they are
     * @param int $userid
     * @param \context_course $context
     * @param bool $reopen Open a suspended enrollment again
     * @return \stdClass enrolled (bool, new or opened again) and returned (bool, held a former-student role)
     */
    public static function enrol_in_force(
        ?\stdClass $instance,
        int $userid,
        \context_course $context,
        bool $reopen = true
    ): \stdClass {
        global $DB;

        $manual = enrol_get_plugin('manual');
        if (!is_enrolled($context, $userid)) {
            if ($instance) {
                $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
                $manual->enrol_user($instance, $userid, $roleid);
            }
            return (object) ['enrolled' => (bool) $instance, 'returned' => false];
        }

        $opened = false;
        if ($instance && $reopen && self::is_suspended($userid, (int) $context->instanceid)) {
            $own = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $userid]);
            if ($own) {
                $past = $own->timeend && $own->timeend < time();
                $manual->update_user_enrol($instance, $userid, ENROL_USER_ACTIVE, null, $past ? 0 : null);
            } else {
                $manual->enrol_user($instance, $userid);
            }
            $opened = true;
        }
        return (object) ['enrolled' => $opened, 'returned' => self::restore_student_role($userid, $context, $opened)];
    }

    /**
     * Whether someone has no enrollment in force in a course: each one is suspended, or there is none.
     *
     * @param int $userid
     * @param int $courseid
     * @return bool
     */
    public static function is_suspended(int $userid, int $courseid): bool {
        global $DB;
        return !$DB->record_exists_sql(
            "SELECT 1
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE e.courseid = :course AND ue.userid = :userid AND ue.status = :active",
            ['course' => $courseid, 'userid' => $userid, 'active' => ENROL_USER_ACTIVE]
        );
    }

    /**
     * Swap a user's student roles in one course for the former-student role.
     *
     * @param int             $userid
     * @param \context_course $coursectx
     * @param int[]           $studentroleids
     * @param int             $completedroleid
     */
    public static function apply_completed_role(
        int $userid,
        \context_course $coursectx,
        array $studentroleids,
        int $completedroleid
    ): void {
        global $DB;

        if (in_array($completedroleid, $studentroleids, true)) {
            // The former-student role is itself student-archetype; assign it
            // first so the unassign loop below cannot strip it again.
            role_assign($completedroleid, $userid, $coursectx->id);
        }

        $assigned = $DB->get_records(
            'role_assignments',
            ['userid' => $userid, 'contextid' => $coursectx->id],
            '',
            'id, roleid'
        );

        foreach ($assigned as $ra) {
            $roleid = (int) $ra->roleid;
            if ($roleid === $completedroleid) {
                continue;
            }
            if (in_array($roleid, $studentroleids, true)) {
                role_unassign($roleid, $userid, $coursectx->id);
            }
        }

        if (!in_array($completedroleid, $studentroleids, true)) {
            role_assign($completedroleid, $userid, $coursectx->id);
        }
    }
}
