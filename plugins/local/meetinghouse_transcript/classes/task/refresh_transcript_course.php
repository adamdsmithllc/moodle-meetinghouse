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
 * Task that lays out a new class in its program's transcript course.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\task;

use local_meetinghouse_transcript\transcript_course_builder;

/**
 * Give the new classes of one program their group, section and gradebook.
 */
class refresh_transcript_course extends \core\task\adhoc_task {
    /**
     * Bring the course of the program named in the custom data up to date.
     */
    public function execute(): void {
        global $DB;
        $cohortid = (int) $this->get_custom_data()->cohortid;
        // The cohort can be deleted while the task waits.
        if ($DB->record_exists('cohort', ['id' => $cohortid])) {
            transcript_course_builder::build($cohortid, null, true);
        }
    }
}
