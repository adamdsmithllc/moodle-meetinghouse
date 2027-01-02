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

namespace local_meetinghouse_transcript;

use mod_mhattendance\api as att_api;
use mod_mhcat\api as catquiz_api;

/**
 * Collects and assembles all data needed for a student transcript.
 *
 * Separates courses into three categories:
 *   - Hub course: contains mod_mhattendance -> attendance + behavior
 *   - Academic courses: textbook courses -> gradebook items + course totals
 *   - Placement course: contains mod_mhcat -> CEFR/GSE results
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class data_collector {
    /**
     * Collect all transcript data for a single Moodle user.
     *
     * @param int $userid Moodle user ID.
     * @param array $courseids Course IDs to include (empty = all enrolled).
     * @param array $fields Field keys to include (empty = all).
     * @return array Structured transcript data with separate hub/academic/placement sections.
     */
    public static function collect_student_data(int $userid, array $courseids = [], array $fields = []): array {
        global $DB;

        $data = [];

        // Student identity.
        $data['student'] = self::get_student_info($userid);
        if (!$data['student']) {
            return $data;
        }

        // Cohort membership.
        $data['cohorts'] = self::get_user_cohorts($userid);

        // Course enrollments.
        if (empty($courseids)) {
            $courseids = self::get_enrolled_course_ids($userid);
        }

        // Classify courses.
        // Hub = has mod_mhattendance instance(s)
        // Placement = has mod_mhcat instance(s)
        // Academic = everything else (textbook courses with grades).
        $hubcourseids = [];
        $placementcourseids = [];
        $academiccourseids = [];

        foreach ($courseids as $cid) {
            $course = $DB->get_record('course', ['id' => $cid]);
            if (!$course || $course->id == SITEID) {
                continue;
            }

            $hasattendance = self::course_has_module($cid, 'mhattendance');
            $hascatquiz = self::course_has_module($cid, 'mhcat');

            if ($hasattendance) {
                $hubcourseids[] = $cid;
            } else if ($hascatquiz && !$hasattendance) {
                $placementcourseids[] = $cid;
            } else {
                $academiccourseids[] = $cid;
            }
        }

        // Hub course: attendance + behavior.
        $data['hub'] = null;
        if (!empty($hubcourseids) && (self::want($fields, 'attendance') || self::want($fields, 'behavior'))) {
            $hub = new \stdClass();
            // A program with a transcript course is read as a whole, from its register and those of its classes:
            // the program they are in now, else the last one. Without one it is the first course with a register.
            $programs = transcript_course::cohorts_for_courses($hubcourseids);
            $now = array_filter(array_keys($programs), static fn($cid) => !student_status::former_in_course($cid, [$userid]));
            $hubid = reset($now) ?: array_key_first($programs) ?? reset($hubcourseids);
            $programid = $programs[$hubid] ?? 0;
            $hub->course = $DB->get_record('course', ['id' => $hubid]);

            if (self::want($fields, 'attendance')) {
                $hub->attendance = $programid ? program_attendance::of_program($programid, $userid)
                    : self::get_course_attendance($hubid, $userid);
            }

            if (self::want($fields, 'behavior')) {
                $hub->behavior = $programid ? program_attendance::behavior_of_program($programid, $userid)
                    : self::get_course_behavior($hubid, $userid);
            }

            // The hub course may also have grade items (attendance grade, manual items).
            // Only include manual/mod items, not the auto-pushed attendance grade.
            if (self::want($fields, 'exams') || self::want($fields, 'final_grade')) {
                $hub->grades = self::get_course_grades($hubid, $userid);
            }

            $data['hub'] = $hub;
        }

        // Academic courses: grades per textbook.
        $data['academic_courses'] = [];
        foreach ($academiccourseids as $cid) {
            $course = $DB->get_record('course', ['id' => $cid]);
            if (!$course) {
                continue;
            }

            $coursedata = new \stdClass();
            $coursedata->course = $course;

            if (self::want($fields, 'exams') || self::want($fields, 'final_grade')) {
                $coursedata->grades = self::get_course_grades($cid, $userid);
            }

            // Check if this course has any grades for the student at all.
            if (
                isset($coursedata->grades) && (
                !empty($coursedata->grades->items) ||
                ($coursedata->grades->course_total && $coursedata->grades->course_total->finalgrade !== null)
                )
            ) {
                $data['academic_courses'][] = $coursedata;
            }
        }

        // Sort academic courses by start date (earliest first).
        usort($data['academic_courses'], function ($a, $b) {
            return ($a->course->startdate ?? 0) <=> ($b->course->startdate ?? 0);
        });

        // Placement test results.
        if (self::want($fields, 'placement')) {
            $data['placement'] = self::get_placement_results($userid);
        }

        // English exams taken elsewhere: only when asked for by name, since an
        // empty field list means "everything" and these are off by default;
        // NELT-verified results only (ruling X5).
        if (
            in_array('extexams', $fields, true)
                && class_exists('\\local_meetinghouse_transcript\\extexam\\register')
        ) {
            $data['external_exams'] = \local_meetinghouse_transcript\extexam\register::rows_for_transcript([$userid])[$userid]
                ?? [];
        }

        // Program dates.
        if (self::want($fields, 'program_dates')) {
            $data['program_dates'] = self::get_program_dates($userid, $hubcourseids);
        }

        // Exam scheme weighted total.
        // If the user is in a released exam scheme, compute that
        // scheme's weighted total. The transcript renderer will
        // prefer this over the cross-course gradebook average.
        // Cohorts without a scheme keep the legacy behavior.
        if (self::want($fields, 'final_grade')) {
            $data['exam_scheme_total'] = self::get_exam_scheme_total($userid);
        }

        // Carry forward legacy 'courses' key for backward compat.
        $data['courses'] = $data['academic_courses'];

        return $data;
    }

    /**
     * Look up a user's most-recently-released exam scheme weighted
     * total. Returns null if the user is in no released scheme.
     *
     * If a user is in multiple released schemes (e.g. they spanned
     * two terms), the most recently released scheme wins. This is
     * deterministic and matches the "current program" intent.
     *
     * Tolerant of the scheme tables not yet existing - returns null
     * silently so transcripts keep working in pre-upgrade environments.
     *
     * @param int $userid
     * @return \stdClass|null With:
     *   - schemeid (int)
     *   - cohortid (int)
     *   - total    (float|null)  Percentage 0-100, null if no grades
     *   - releasedat (int)
     *   - integrity (array) Exams that count as zero for an academic integrity breach, from exam_integrity::of_student()
     */
    private static function get_exam_scheme_total(int $userid): ?\stdClass {
        global $DB;

        $dbman = $DB->get_manager();
        if (
            !$dbman->table_exists('local_meetinghouse_transcript_exam_schemes')
            || !$dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')
        ) {
            return null;
        }

        // Find the most-recently-released scheme where the user is in
        // both the cohort AND at least one of the scheme's groups.
        $row = $DB->get_record_sql(
            "SELECT s.id, s.cohortid, s.releasedat
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {cohort_members} cm ON cm.cohortid = s.cohortid
                                        AND cm.userid = :uid1
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {groups_members} gm ON gm.groupid = sg.groupid
                                        AND gm.userid = :uid2
              WHERE s.state = 'released'
           ORDER BY s.releasedat DESC",
            ['uid1' => $userid, 'uid2' => $userid],
            0,
            1
        );
        if (!$row) {
            return null;
        }

        $total = \local_meetinghouse_transcript\exam_scheme_engine::compute_total(
            (int) $row->id,
            $userid
        );

        return (object) [
            'schemeid'   => (int) $row->id,
            'cohortid'   => (int) $row->cohortid,
            'total'      => $total,
            'releasedat' => (int) $row->releasedat,
            'integrity'  => exam_integrity::of_student((int) $row->id, $userid),
        ];
    }

    /**
     * Collect data for all users in a Moodle cohort.
     *
     * @param int $cohortid
     * @param array $courseids
     * @param array $fields
     * @return array
     */
    public static function collect_cohort_data(int $cohortid, array $courseids = [], array $fields = []): array {
        global $DB;
        $members = $DB->get_fieldset_select('cohort_members', 'userid', 'cohortid = ?', [$cohortid]);
        $results = [];
        foreach ($members as $userid) {
            $results[] = self::collect_student_data($userid, $courseids, $fields);
        }
        return $results;
    }

    /**
     * Collect data for all users in a Moodle course group.
     *
     * @param int $groupid
     * @param array $courseids
     * @param array $fields
     * @return array
     */
    public static function collect_group_data(int $groupid, array $courseids = [], array $fields = []): array {
        $members = groups_get_members($groupid, 'u.id');
        $results = [];
        foreach ($members as $user) {
            $results[] = self::collect_student_data($user->id, $courseids, $fields);
        }
        return $results;
    }

    // Course classification.

    /**
     * Check if a course contains a specific activity module type.
     *
     * @param int $courseid
     * @param string $modname Module name (e.g. 'mhattendance', 'mhcat').
     * @return bool
     */
    public static function course_has_module(int $courseid, string $modname): bool {
        global $DB;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.course = :courseid AND m.name = :modname AND cm.deletioninprogress = 0",
            ['courseid' => $courseid, 'modname' => $modname]
        );
    }

    // Student identity.

    /**
     * Get student info from Moodle user record + custom profile fields.
     *
     * Profile fields created by install.php:
     *   native_name - Name in native language/script
     *   id_type     - Identification document type (National ID, Passport, etc.)
     *   id_number   - Identification document number
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_student_info(int $userid): ?\stdClass {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user) {
            return null;
        }

        require_once($GLOBALS['CFG']->dirroot . '/user/profile/lib.php');
        $profilefields = profile_user_record($userid);

        $student = new \stdClass();
        $student->userid = $user->id;
        $student->name_en = fullname($user);
        $student->firstname = $user->firstname;
        $student->lastname = $user->lastname;
        $student->email = $user->email;
        $student->native_name = $profilefields->native_name ?? '';
        $student->id_type = $profilefields->id_type ?? '';
        $student->id_number = $profilefields->id_number ?? '';

        // Backward compat aliases.
        $student->name_ar = $student->native_name;
        $student->national_id = $student->id_number;

        return $student;
    }

    /**
     * Get cohorts a user belongs to.
     *
     * @param int $userid
     * @return array
     */
    public static function get_user_cohorts(int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT c.id, c.name, c.description
               FROM {cohort} c
               JOIN {cohort_members} cm ON cm.cohortid = c.id
              WHERE cm.userid = :userid
           ORDER BY c.name ASC",
            ['userid' => $userid]
        );
    }

    /**
     * Get all course IDs a user is enrolled in (excluding site course).
     *
     * @param int $userid
     * @return array
     */
    public static function get_enrolled_course_ids(int $userid): array {
        // A Former Student's enrolment is suspended, not gone, and the course
        // they finished still belongs on their transcript.
        $courses = enrol_get_users_courses($userid, false, 'id');
        return array_keys($courses);
    }

    // Gradebook.

    /**
     * Get all grade items and the student's grades for a course.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass
     */
    public static function get_course_grades(int $courseid, int $userid): \stdClass {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');

        $result = new \stdClass();
        $result->items = [];
        $result->categories = [];
        $result->course_total = null;

        $items = \grade_item::fetch_all(['courseid' => $courseid]);
        if (!$items) {
            return $result;
        }

        foreach ($items as $item) {
            $gradeobj = new \stdClass();
            $gradeobj->itemname = $item->itemname;
            $gradeobj->itemtype = $item->itemtype;
            $gradeobj->itemmodule = $item->itemmodule;
            $gradeobj->grademax = $item->grademax;
            $gradeobj->grademin = $item->grademin;
            $gradeobj->aggregationcoef = $item->aggregationcoef;
            $gradeobj->aggregationcoef2 = $item->aggregationcoef2;

            $grade = $item->get_grade($userid, false);
            $gradeobj->finalgrade = $grade ? $grade->finalgrade : null;
            $gradeobj->rawgrade = $grade ? $grade->rawgrade : null;

            if ($gradeobj->finalgrade !== null && $item->grademax > 0) {
                $gradeobj->pct = round(($gradeobj->finalgrade / $item->grademax) * 100, 1);
            } else {
                $gradeobj->pct = null;
            }

            if ($item->itemtype === 'course') {
                $result->course_total = $gradeobj;
                continue;
            }

            if ($item->itemtype === 'category') {
                $result->categories[] = $gradeobj;
                continue;
            }

            $result->items[] = $gradeobj;
        }

        return $result;
    }

    // Attendance (mod_mhattendance).

    /**
     * Get attendance summary for a user across all mhattendance
     * instances in a course.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass
     */
    public static function get_course_attendance(int $courseid, int $userid): \stdClass {
        if (!class_exists('\mod_mhattendance\api')) {
            return self::empty_attendance();
        }

        if (!att_api::get_instances_in_course($courseid) && !\mod_mhattendance\shared_register::serving_course($courseid)) {
            return self::empty_attendance();
        }

        return att_api::get_course_summary($courseid, $userid);
    }

    /**
     * Get overall attendance across multiple courses. A level course that the program's own course in the list
     * already counts is not added a second time.
     *
     * @param int $userid
     * @param array $courseids
     * @return \stdClass
     */
    public static function get_overall_attendance(int $userid, array $courseids = []): \stdClass {
        if (empty($courseids)) {
            $courseids = self::get_enrolled_course_ids($userid);
        }
        if (class_exists('\mod_mhattendance\shared_register')) {
            $courseids = \mod_mhattendance\shared_register::without_counted_courses($courseids, $userid);
        }

        $totals = ['total_sessions' => 0, 'present' => 0, 'absent' => 0,
                   'late' => 0, 'excused' => 0];

        foreach ($courseids as $cid) {
            $att = self::get_course_attendance($cid, $userid);
            $totals['total_sessions'] += $att->total_sessions;
            $totals['present'] += $att->present;
            $totals['absent'] += $att->absent;
            $totals['late'] += $att->late;
            $totals['excused'] += $att->excused;
        }

        $result = (object) $totals;
        $result->total_possible = $result->total_sessions;
        att_api::set_percentages($result);

        return $result;
    }

    // Behavior (mod_mhattendance).

    /**
     * Get behavior summary for a user across all mhattendance
     * instances in a course.
     *
     * @param int $courseid
     * @param int $userid
     * @return \stdClass
     */
    public static function get_course_behavior(int $courseid, int $userid): \stdClass {
        if (!class_exists('\mod_mhattendance\api')) {
            return self::empty_behavior();
        }

        $registers = [];
        foreach (array_keys(att_api::get_instances_in_course($courseid)) as $instanceid) {
            $registers[$instanceid] = att_api::get_behavior_incidents((int) $instanceid, $userid);
        }
        if ($shared = \mod_mhattendance\shared_register::in_course($courseid)) {
            $registers = \mod_mhattendance\shared_register::incidents($shared, $userid) + $registers;
        } else if ($shared = \mod_mhattendance\shared_register::serving_course($courseid)) {
            $registers += \mod_mhattendance\shared_register::incidents($shared, $userid, $courseid);
        }
        if (!$registers) {
            return self::empty_behavior();
        }

        $totaldeduction = 0.0;
        $totalincidents = 0;
        $allincidents = [];

        foreach ($registers as $incidents) {
            $totaldeduction += att_api::deduction_from_incidents($incidents);
            $totalincidents += count($incidents);
            $allincidents = array_merge($allincidents, $incidents);
        }

        $result = new \stdClass();
        $result->incident_count = $totalincidents;
        $result->total_deduction = round($totaldeduction, 2);
        $result->behavior_score = max(0, round(100 - $totaldeduction, 2));
        $result->incidents = $allincidents;

        return $result;
    }

    // Placement test (mod_mhcat API).

    /**
     * Every completed placement attempt of the student, from mod_mhcat.
     *
     * @param int $userid
     * @return array
     */
    public static function get_placement_results(int $userid): array {
        if (!class_exists('\mod_mhcat\api')) {
            return [];
        }
        return catquiz_api::get_completed_attempts($userid);
    }

    /**
     * The student's first completed placement attempt, as mod_mhcat reports
     * it: CEFR level and sub-level, GSE, IELTS and TOEFL iBT all come from
     * that one result, so they always agree with each other.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_initial_placement(int $userid): ?\stdClass {
        if (!class_exists('\mod_mhcat\api')) {
            return null;
        }
        return catquiz_api::get_initial_placement($userid);
    }

    /**
     * Retired. Initial CEFR used to be read from course enrollments; it now
     * always comes from the placement test, so this returns null.
     *
     * @deprecated since local_meetinghouse_transcript 0.6.11
     * @param int $userid
     * @return string|null Always null.
     */
    public static function get_initial_cefr_from_enrollment(int $userid): ?string {
        debugging('data_collector::get_initial_cefr_from_enrollment() is retired; initial CEFR comes from '
            . 'get_initial_placement().', DEBUG_DEVELOPER);
        return null;
    }

    /**
     * The student's current placement from mod_mhcat, or null.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_current_placement(int $userid): ?\stdClass {
        if (!class_exists('\mod_mhcat\api')) {
            return null;
        }
        return catquiz_api::get_current_placement($userid);
    }

    // Program dates.

    /**
     * The earliest start and latest end date over the student's hub courses.
     *
     * @param int $userid
     * @param array $hubcourseids
     * @return \stdClass
     */
    public static function get_program_dates(int $userid, array $hubcourseids = []): \stdClass {
        $dates = new \stdClass();
        $dates->start_date = null;
        $dates->end_date = null;

        if (!class_exists('\mod_mhattendance\api')) {
            return $dates;
        }

        if (empty($hubcourseids)) {
            $hubcourseids = self::get_enrolled_course_ids($userid);
        }

        foreach ($hubcourseids as $cid) {
            $cdates = att_api::get_program_dates($cid, $userid);
            if ($cdates->start_date && (!$dates->start_date || $cdates->start_date < $dates->start_date)) {
                $dates->start_date = $cdates->start_date;
            }
            if ($cdates->end_date && (!$dates->end_date || $cdates->end_date > $dates->end_date)) {
                $dates->end_date = $cdates->end_date;
            }
        }

        return $dates;
    }

    // Helpers.

    /**
     * Whether a field is asked for; an empty list asks for every field.
     *
     * @param array $fields
     * @param string $key
     * @return bool
     */
    private static function want(array $fields, string $key): bool {
        return empty($fields) || in_array($key, $fields);
    }

    /**
     * Attendance figures for a student with no register.
     *
     * @return \stdClass
     */
    private static function empty_attendance(): \stdClass {
        return (object) [
            'total_sessions' => 0, 'present' => 0, 'absent' => 0,
            'late' => 0, 'excused' => 0, 'attendance_pct' => 100.0,
        ];
    }

    /**
     * Behavior figures for a student with no register.
     *
     * @return \stdClass
     */
    private static function empty_behavior(): \stdClass {
        return (object) [
            'incident_count' => 0, 'total_deduction' => 0.0,
            'behavior_score' => 100.0, 'incidents' => [],
        ];
    }
}
