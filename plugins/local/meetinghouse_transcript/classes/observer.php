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
 * Event observers: rows pointing at a deleted group, cohort or course go, and a program's transcript course follows its classes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Rows that point at a group, cohort or course go when Moodle deletes it.
 *
 * Only link rows are cleared: grades, history and records of what happened
 * keep their ids, since they are the record.
 *
 * Students reach a class from many pages, so a transcript course follows the
 * membership itself and not the pages.
 */
class observer {
    /**
     * A deleted group is on no scheme and sits no exam.
     *
     * @param \core\event\group_deleted $event
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        global $DB;
        $groupid = (int) $event->objectid;
        $DB->delete_records('local_meetinghouse_transcript_exam_scheme_groups', ['groupid' => $groupid]);
        exam_makeup_manager::drop('groupid = ?', [$groupid]);
        $sittings = $DB->get_fieldset_select('local_meetinghouse_transcript_exam_sittings', 'id', 'groupid = ?', [$groupid]);
        if ($sittings) {
            $DB->delete_records_list('local_meetinghouse_transcript_exam_invigilators', 'sittingid', $sittings);
            $DB->delete_records_list('local_meetinghouse_transcript_exam_sittings', 'id', $sittings);
        }
        $DB->set_field('local_meetinghouse_transcript_extexam', 'groupid', null, ['groupid' => $groupid]);
        class_ratings::forget_group($groupid);
        transcript_course_builder::group_deleted($groupid);
    }

    /**
     * A deleted cohort belongs to no school and has no coordinators.
     *
     * @param \core\event\cohort_deleted $event
     */
    public static function cohort_deleted(\core\event\cohort_deleted $event): void {
        global $DB;
        $cohortid = (int) $event->objectid;
        $DB->delete_records('local_meetinghouse_transcript_tenant_cohorts', ['cohortid' => $cohortid]);
        $DB->delete_records('local_meetinghouse_transcript_cohort_coords', ['cohortid' => $cohortid]);
        class_rating_request::forget('cohortid = ?', $cohortid);
        $DB->delete_records(report_notes::TABLE, ['cohortid' => $cohortid]);
        transcript_course::forget('cohortid', $cohortid);
    }

    /**
     * A deleted course has no quiz map and no exam review cache.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $courseid = (int) $event->objectid;
        $DB->delete_records('local_meetinghouse_transcript_exam_quizmap', ['courseid' => $courseid]);
        $DB->delete_records('local_meetinghouse_transcript_examrev_attempt', ['courseid' => $courseid]);
        transcript_course::forget('courseid', $courseid);
    }

    /**
     * Somebody put in a class is put in its group of the program's transcript course.
     *
     * @param \core\event\group_member_added $event
     */
    public static function group_member_added(\core\event\group_member_added $event): void {
        transcript_course_builder::class_changed((int) $event->objectid, (int) $event->relateduserid);
    }

    /**
     * Somebody taken out of a class leaves its group of the transcript course for the class they are in now.
     *
     * @param \core\event\group_member_removed $event
     */
    public static function group_member_removed(\core\event\group_member_removed $event): void {
        transcript_course_builder::class_changed((int) $event->objectid, (int) $event->relateduserid, true);
    }

    /**
     * Somebody enrolled in a transcript course is put in the group of their class.
     *
     * @param \core\event\user_enrolment_created $event
     */
    public static function user_enrolment_created(\core\event\user_enrolment_created $event): void {
        transcript_course_builder::person_enrolled((int) $event->courseid, (int) $event->relateduserid);
    }

    /**
     * An enrollment suspended or opened again decides whether its class is still the student's.
     *
     * @param \core\event\user_enrolment_updated $event
     */
    public static function user_enrolment_updated(\core\event\user_enrolment_updated $event): void {
        transcript_course_builder::person_changed((int) $event->courseid, (int) $event->relateduserid);
    }

    /**
     * So does the former-student role, given or taken back.
     *
     * @param \core\event\base $event role_assigned or role_unassigned
     */
    public static function role_changed(\core\event\base $event): void {
        if ($event->contextlevel == CONTEXT_COURSE && (int) $event->objectid === promotion_engine::get_completed_roleid()) {
            transcript_course_builder::person_changed((int) $event->contextinstanceid, (int) $event->relateduserid);
        }
    }
}
