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
 * Who may see and change what in an Exam gradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\tenant_context;
use moodle_exception;
use stdClass;

/**
 * The one place that answers who may see a class's results, type a mark, unlock, flag, set up parts.
 *
 * Two questions always come first: does the gradebook's program belong to one of the person's schools, and is its
 * class one they may see. Every other right is a right of the exam schemes, asked on top of these two.
 */
class access {
    /** @var tenant_context[] Schools of the people asked about, by user id. */
    private static array $schools = [];

    /**
     * Does this program belong to one of the person's schools?
     *
     * @param int $cohortid
     * @param int $userid
     * @return bool
     */
    private static function in_school(int $cohortid, int $userid): bool {
        if (!$cohortid) {
            return is_siteadmin($userid);
        }
        self::$schools[$userid] ??= tenant_context::for_user($userid);
        return self::$schools[$userid]->can_see_cohort($cohortid);
    }

    /**
     * Forget what is known about people's schools, for a run that changes them.
     */
    public static function reset(): void {
        self::$schools = [];
    }

    /**
     * Does this person teach the class: a member of the gradebook's group, or on the class's schedule today?
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid
     * @return bool
     */
    private static function teaches(stdClass $gb, int $userid): bool {
        global $DB;

        if (!$gb->groupid) {
            return false;
        }
        if ($DB->record_exists('groups_members', ['groupid' => $gb->groupid, 'userid' => $userid])) {
            return true;
        }
        foreach ($gb->classgroups as $groupid) {
            if (in_array($userid, exam_schedule_engine::group_teachers($groupid, time()), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * May this person see the results of the class? Staff only: a student never does, whatever group they are in.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_see_class(stdClass $gb, int $userid = 0): bool {
        global $USER;

        $userid = $userid ?: (int) $USER->id;
        return has_capability('mod/mhgradebook:viewgrades', $gb->context, $userid)
            && self::in_school((int) $gb->cohortid, $userid)
            && (has_capability('mod/mhgradebook:viewallgroups', $gb->context, $userid) || self::teaches($gb, $userid));
    }

    /**
     * Stop here unless the current user may see the results of the class.
     *
     * @param stdClass $gb From gradebook::get()
     */
    public static function require_class(stdClass $gb): void {
        if (!self::can_see_class($gb)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
    }

    /**
     * May this person type marks for the class? The right to enter exam scores, held on the site or in a course of the class.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_type(stdClass $gb, int $userid = 0): bool {
        global $USER;

        $userid = $userid ?: (int) $USER->id;
        if (!self::can_see_class($gb, $userid)) {
            return false;
        }
        $cap = 'local/meetinghouse_transcript:enterexamgrades';
        if (has_capability($cap, $gb->context, $userid)) {
            return true;
        }
        foreach ($gb->courseids as $courseid) {
            $context = \context_course::instance($courseid, IGNORE_MISSING);
            if ($context && has_capability($cap, $context, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Does this person hold a right of the exam schemes on the site, for a class they may see?
     *
     * @param stdClass $gb
     * @param string $right Short name in local_meetinghouse_transcript
     * @param int $userid
     * @return bool
     */
    private static function holds(stdClass $gb, string $right, int $userid): bool {
        global $USER;

        $userid = $userid ?: (int) $USER->id;
        return has_capability('local/meetinghouse_transcript:' . $right, \context_system::instance(), $userid)
            && self::can_see_class($gb, $userid);
    }

    /**
     * May this person change a mark that is locked, and give a cell back to the parts?
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_unlock(stdClass $gb, int $userid = 0): bool {
        return self::holds($gb, 'unlockexamgrades', $userid);
    }

    /**
     * May this person put an integrity flag on a mark, and lift it?
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_flag(stdClass $gb, int $userid = 0): bool {
        return self::holds($gb, 'flagintegrity', $userid);
    }

    /**
     * May this person set up the parts of the exams and their links?
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_set_up(stdClass $gb, int $userid = 0): bool {
        return self::holds($gb, 'manageexamschemes', $userid);
    }

    /**
     * May this person read the history of changes? Those who can undo a lock, and those who set up the exams.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_see_history(stdClass $gb, int $userid = 0): bool {
        return self::can_unlock($gb, $userid) || self::can_set_up($gb, $userid);
    }

    /**
     * May this person see results before they are released? Those who work on them. A client's reader waits for the
     * release, as in the client report.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_see_drafts(stdClass $gb, int $userid = 0): bool {
        return self::can_type($gb, $userid) || self::can_see_history($gb, $userid);
    }

    /**
     * May this person see one student's results? Their own, or those of a student of a class they may see.
     *
     * Their own means the released ones: see gradebook::student_results().
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $studentid
     * @param int $userid 0 for the current user
     * @return bool
     */
    public static function can_see_student(stdClass $gb, int $studentid, int $userid = 0): bool {
        global $USER;

        $userid = $userid ?: (int) $USER->id;
        if (self::can_see_class($gb, $userid) && isset(gradebook::roster($gb)[$studentid])) {
            return true;
        }
        return $studentid === $userid && has_capability('mod/mhgradebook:view', $gb->context, $userid);
    }

    /**
     * Why a member of staff sees no class here, in words for the page; empty when they see it.
     *
     * @param stdClass $gb From gradebook::get()
     * @return string Plain text
     */
    public static function notice(stdClass $gb): string {
        global $USER;

        if (self::can_see_class($gb)) {
            return $gb->groupid ? '' : get_string('notset', 'mhgradebook');
        }
        $school = tenant_context::for_user((int) $USER->id);
        if (!$school->is_super_admin() && !$school->has_tenant()) {
            return get_string('exam_noschool', 'local_meetinghouse_transcript');
        }
        if ($gb->groupid && !$gb->cohortid) {
            // Nobody but a site admin sees a class of no known program, so say what is missing.
            return get_string('noprogram', 'mhgradebook');
        }
        return get_string($gb->groupid ? 'err_noaccess' : 'notset', 'mhgradebook');
    }
}
