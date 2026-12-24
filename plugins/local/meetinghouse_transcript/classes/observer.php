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
 * Event observers that remove rows pointing at a deleted group, cohort or course.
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
    }
}
