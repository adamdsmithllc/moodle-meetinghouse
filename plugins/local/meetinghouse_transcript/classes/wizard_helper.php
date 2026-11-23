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

/**
 * Utility methods for the intake and closeout wizards.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class wizard_helper {
    /**
     * Check if a cohort already has a hub course (contains mhattendance).
     *
     * @param int $cohortid
     * @return object|null The course record if found, null otherwise.
     */
    public static function cohort_has_hub_course(int $cohortid): ?object {
        global $DB;

        // Find courses where this cohort is enrolled via cohort enrol. EXISTS
        // rather than DISTINCT, which not every database takes over text columns.
        $courses = $DB->get_records_sql(
            "SELECT c.*
               FROM {course} c
              WHERE EXISTS (SELECT 1
                              FROM {enrol} e
                             WHERE e.courseid = c.id AND e.enrol = 'cohort' AND e.customint1 = :cohortid)
           ORDER BY c.id ASC",
            ['cohortid' => $cohortid]
        );

        foreach ($courses as $course) {
            if (data_collector::course_has_module($course->id, 'mhattendance')) {
                return $course;
            }
        }

        return null;
    }

    /**
     * Get academic (non-hub, non-placement) courses for a set of users.
     *
     * @param array $userids
     * @return array of course objects with extra fields: enrolled_count, grade_items.
     */
    public static function get_academic_courses_for_users(array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.fullname, c.shortname, c.startdate
               FROM {course} c
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql} AND c.id != :siteid
           ORDER BY c.fullname ASC",
            array_merge($params, ['siteid' => SITEID])
        );

        $result = [];
        foreach ($courses as $course) {
            // Skip hub courses and placement courses.
            if (data_collector::course_has_module($course->id, 'mhattendance')) {
                continue;
            }
            if (data_collector::course_has_module($course->id, 'mhcat')) {
                continue;
            }

            // Count enrollments from this user set.
            $course->enrolled_count = $DB->count_records_sql(
                "SELECT COUNT(DISTINCT ue.userid)
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE e.courseid = :cid AND ue.userid {$insql}",
                array_merge(['cid' => $course->id], $params)
            );

            // Count grade items (excluding course and category totals).
            $course->grade_items = $DB->count_records_sql(
                "SELECT COUNT(*)
                   FROM {grade_items}
                  WHERE courseid = :cid AND itemtype IN ('mod', 'manual')",
                ['cid' => $course->id]
            );

            $result[] = $course;
        }

        return $result;
    }

    /**
     * Get courses with mhcat instances for a set of users.
     *
     * @param array $userids
     * @return array
     */
    public static function get_catquiz_courses_for_users(array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.fullname, c.shortname
               FROM {course} c
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql} AND c.id != :siteid",
            array_merge($params, ['siteid' => SITEID])
        );

        $result = [];
        foreach ($courses as $course) {
            if (data_collector::course_has_module($course->id, 'mhcat')) {
                $course->quiz_count = $DB->count_records('mhcat', ['course' => $course->id]);
                $result[] = $course;
            }
        }

        return $result;
    }

    /**
     * Get hub courses (with mhattendance) for a set of users.
     *
     * @param array $userids
     * @return array
     */
    public static function get_hub_courses_for_users(array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);

        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.fullname, c.shortname
               FROM {course} c
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql} AND c.id != :siteid",
            array_merge($params, ['siteid' => SITEID])
        );

        $result = [];
        foreach ($courses as $course) {
            if (data_collector::course_has_module($course->id, 'mhattendance')) {
                $result[] = $course;
            }
        }

        return $result;
    }

    /**
     * Build the intake readiness checklist.
     *
     * @param int $cohortid
     * @return array
     */
    public static function get_intake_checklist(int $cohortid): array {
        global $DB;

        $checklist = [];
        $members = $DB->get_fieldset_select('cohort_members', 'userid', 'cohortid = ?', [$cohortid]);

        // 1. Cohort has members.
        $checklist[] = (object) [
            'label' => get_string('check_cohort_members', 'local_meetinghouse_transcript'),
            'detail' => get_string('check_cohort_members_detail', 'local_meetinghouse_transcript', count($members)),
            'done' => count($members) > 0,
        ];

        // 2. Hub course exists.
        $hub = self::cohort_has_hub_course($cohortid);
        $checklist[] = (object) [
            'label' => get_string('check_hub_course', 'local_meetinghouse_transcript'),
            'detail' => $hub
                ? get_string('check_hub_course_found', 'local_meetinghouse_transcript', format_string($hub->fullname))
                : get_string('check_hub_course_missing', 'local_meetinghouse_transcript'),
            'done' => (bool) $hub,
        ];

        // 3. Academic courses.
        $academic = self::get_academic_courses_for_users($members);
        $withgrades = array_filter($academic, fn($c) => $c->grade_items > 0);
        $checklist[] = (object) [
            'label' => get_string('check_academic_courses', 'local_meetinghouse_transcript'),
            'detail' => get_string('check_academic_courses_detail', 'local_meetinghouse_transcript', [
                'total' => count($academic),
                'withgrades' => count($withgrades),
            ]),
            'done' => count($academic) > 0,
        ];

        // 4. Placement test available.
        $mhcat = self::get_catquiz_courses_for_users($members);
        $checklist[] = (object) [
            'label' => get_string('check_placement', 'local_meetinghouse_transcript'),
            'detail' => empty($mhcat)
                ? get_string('check_placement_missing', 'local_meetinghouse_transcript')
                : get_string('check_placement_found', 'local_meetinghouse_transcript', count($mhcat)),
            'done' => !empty($mhcat),
        ];

        // 5. Behavior types defined.
        $behtypes = $DB->count_records('mhattendance_beh_types', ['active' => 1]);
        $checklist[] = (object) [
            'label' => get_string('check_behavior_types', 'local_meetinghouse_transcript'),
            'detail' => $behtypes
                ? get_string('check_behavior_types_found', 'local_meetinghouse_transcript', $behtypes)
                : get_string('check_behavior_types_missing', 'local_meetinghouse_transcript'),
            'done' => $behtypes > 0,
        ];

        return $checklist;
    }
}
