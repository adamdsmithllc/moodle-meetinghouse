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
 * Keeps school staff out of another school's courses on stock Moodle pages.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Keeps school staff out of another school's courses on stock Moodle pages.
 *
 * The coordinator, client and lead teacher roles sit at the system context so
 * the suite's own pages can reach their school, and Moodle reads that as every
 * course and every user on the site. Core pages know nothing of schools, so
 * the one place to stop them all, registers and placement reports included, is
 * the end of require_login.
 *
 * A stock Manager is left alone: a Manager builds new courses, which belong to
 * no school until students arrive.
 */
class course_scope {
    /** Roles held at the system context whose reach the school has to limit. */
    private const SCHOOL_ROLES = ['pm_coordinator', 'pm_client', 'pm_leadteacher'];

    /** Stock pages that show a person named by an id parameter. */
    private const PROFILE_SCRIPTS = ['/user/profile.php', '/user/view.php'];

    /**
     * Refuse the page when it belongs to another school.
     *
     * @param \stdClass|int|null $courseorid As require_login received it.
     * @return void
     * @throws \moodle_exception
     */
    public static function enforce($courseorid): void {
        global $SCRIPT, $USER;

        if (!isloggedin() || isguestuser() || is_siteadmin()) {
            return;
        }

        $courseid = is_object($courseorid) ? (int) $courseorid->id : (int) $courseorid;

        // A dismissed student keeps the enrolment and the group, so the work done stays on the
        // transcript, but the cohort's courses are closed to them (Adam, 2026-11-07).
        if ($courseid && $courseid !== SITEID && self::closed_by_dismissal($courseid, (int) $USER->id)) {
            self::leave_course($courseid);
            throw new \moodle_exception('course_closed_dismissed', 'local_meetinghouse_transcript');
        }

        if (!self::holds_school_role((int) $USER->id)) {
            return;
        }

        if (in_array($SCRIPT, self::PROFILE_SCRIPTS, true)) {
            $userid = optional_param('id', (int) $USER->id, PARAM_INT);
            if (!self::can_see_person($userid)) {
                throw new \moodle_exception('outside_school', 'local_meetinghouse_transcript');
            }
        }

        if ($courseid && $courseid !== SITEID && !self::can_enter_course($courseid)) {
            self::leave_course($courseid);
            throw new \moodle_exception('outside_school', 'local_meetinghouse_transcript');
        }
    }

    /**
     * The error page is headed by the page's course, or by its module when require_login was given
     * one, which printed the refused course's or register's name above the refusal. The page
     * forgets both and stands on the site; nothing else has been set at this point of require_login.
     *
     * @param int $courseid
     * @return void
     */
    private static function leave_course(int $courseid): void {
        global $PAGE, $SITE;

        try {
            if ((int) $PAGE->course->id === $courseid) {
                $PAGE->reset_theme_and_output();
                $PAGE->set_context(\context_system::instance());
                $PAGE->set_course($SITE);
            }
        } catch (\Throwable $e) {
            // The page could not be reset, so the heading stays; the refusal stands.
            debugging('local_meetinghouse_transcript course_scope: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Whether a dismissal closes this course to the student. A cohort reaches a course through a
     * register of the cohort, a cohort sync, a group of one of its exam schemes, or a class its
     * transcript course has a group for; the course is
     * closed only when every cohort of the student's that reaches it is one they stand dismissed
     * from. A level course reused each term carries last term's registers beside this term's, and a
     * dismissal from last term's cohort is never reinstated when the student is re-admitted, so a
     * current membership keeps the course open. Nothing is unenrolled, so Reinstate opens the course
     * again by itself.
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    private static function closed_by_dismissal(int $courseid, int $userid): bool {
        global $DB;

        static $cache = [];
        $key = $userid . ':' . $courseid;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        // One indexed read for everyone; the rest runs for the dismissed only.
        if (!$DB->record_exists('local_meetinghouse_transcript_dismissals', ['userid' => $userid, 'timeundismissed' => null])) {
            return $cache[$key] = false;
        }
        $cohorts = $DB->get_records_sql(
            "SELECT cm.cohortid,
                    (SELECT COUNT(1)
                       FROM {local_meetinghouse_transcript_dismissals} d
                      WHERE d.userid = cm.userid AND d.cohortid = cm.cohortid AND d.timeundismissed IS NULL) AS dismissed
               FROM {cohort_members} cm
              WHERE cm.userid = :userid
                AND (EXISTS (SELECT 1 FROM {mhattendance} a
                              WHERE a.course = :course1 AND a.cohortid = cm.cohortid)
                     OR EXISTS (SELECT 1 FROM {enrol} e
                                 WHERE e.courseid = :course2 AND e.enrol = 'cohort' AND e.customint1 = cm.cohortid)
                     OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_schemes} s
                                  JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
                                  JOIN {groups} g ON g.id = sg.groupid
                                 WHERE s.cohortid = cm.cohortid AND g.courseid = :course3)
                     OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_course_classes} l
                                  JOIN {groups} lg ON lg.id = l.classgroupid
                                 WHERE l.cohortid = cm.cohortid AND lg.courseid = :course4))",
            ['userid' => $userid, 'course1' => $courseid, 'course2' => $courseid, 'course3' => $courseid,
                'course4' => $courseid]
        );
        $closed = !empty($cohorts);
        foreach ($cohorts as $cohort) {
            if ((int) $cohort->dismissed === 0) {
                $closed = false;
                break;
            }
        }
        // Someone brought back by a new placement test has to reach the test.
        $closed = $closed && !return_engine::opens_course($userid, $courseid);
        return $cache[$key] = $closed;
    }

    /**
     * Whether the user holds one of the school roles at the system context.
     *
     * @param int $userid
     * @return bool
     */
    private static function holds_school_role(int $userid): bool {
        global $DB;

        static $cache = [];
        if (!isset($cache[$userid])) {
            [$insql, $params] = $DB->get_in_or_equal(self::SCHOOL_ROLES, SQL_PARAMS_NAMED, 'sr');
            $params['userid'] = $userid;
            $params['contextid'] = \context_system::instance()->id;
            $cache[$userid] = $DB->record_exists_sql(
                "SELECT 1
                   FROM {role_assignments} ra
                   JOIN {role} r ON r.id = ra.roleid
                  WHERE ra.userid = :userid AND ra.contextid = :contextid AND r.shortname $insql",
                $params
            );
        }
        return $cache[$userid];
    }

    /**
     * A course of the viewer's school, or one they were placed in by name.
     *
     * A course reaches a school through the people enrolled in it, the same
     * link the suite uses for cohorts, so a shared course opens to each school
     * with students in it.
     *
     * @param int $courseid
     * @return bool
     */
    private static function can_enter_course(int $courseid): bool {
        global $DB, $USER;

        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return true;
        }
        if (
            is_enrolled($context, $USER->id, '', true)
                || $DB->record_exists('role_assignments', ['userid' => $USER->id, 'contextid' => $context->id])
        ) {
            return true;
        }

        $cohortids = school_scope::cohort_ids();
        if (!$cohortids) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'sc');
        $params['courseid'] = $courseid;
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
               JOIN {cohort_members} cm ON cm.userid = ue.userid
              WHERE e.courseid = :courseid AND cm.cohortid $insql",
            $params
        );
    }

    /**
     * The viewer, a student of their cohorts, or staff of their school.
     *
     * @param int $userid
     * @return bool
     */
    private static function can_see_person(int $userid): bool {
        global $DB, $USER;

        if ($userid === (int) $USER->id || school_scope::can_see_user($userid)) {
            return true;
        }
        [$staffsql, $params] = school_scope::staff_in_sql('u.id');
        $params['userid'] = $userid;
        return $DB->record_exists_sql("SELECT 1 FROM {user} u WHERE u.id = :userid AND $staffsql", $params);
    }
}
