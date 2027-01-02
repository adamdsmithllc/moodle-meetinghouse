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
 * Scheduled task that brings every transcript course back in step with its classes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\task;

use local_meetinghouse_transcript\transcript_course;
use local_meetinghouse_transcript\transcript_course_builder;

/**
 * Repair what no event tells of: a schedule row that has lapsed, a student left without a class, an
 * activity installed since.
 */
class repair_transcript_courses extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_repair_transcript_courses', 'local_meetinghouse_transcript');
    }

    /**
     * One program after another; one that fails does not stop the rest.
     */
    public function execute(): void {
        global $DB;
        foreach ($DB->get_fieldset_select(transcript_course::COURSES, 'cohortid', '1 = 1') as $cohortid) {
            try {
                $plan = transcript_course_builder::build((int) $cohortid, null, true);
                foreach ($plan->errors as $error) {
                    mtrace("local_meetinghouse_transcript: cohort $cohortid: $error");
                }
            } catch (\Throwable $e) {
                mtrace("local_meetinghouse_transcript: cohort $cohortid: " . $e->getMessage());
            }
        }
    }
}
