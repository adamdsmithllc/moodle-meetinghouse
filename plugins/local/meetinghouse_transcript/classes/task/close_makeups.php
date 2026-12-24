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
 * Scheduled task that closes makeup exams once they are over.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\task;

/**
 * Close finished makeups and give their quizzes back the settings the
 * students had before.
 */
class close_makeups extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_close_makeups', 'local_meetinghouse_transcript');
    }

    /**
     * Close what ended more than a day ago.
     */
    public function execute(): void {
        [$closed, $waiting] = \local_meetinghouse_transcript\exam_makeup_manager::close_finished();
        mtrace("local_meetinghouse_transcript: closed $closed makeup(s), left $waiting for the next run.");
    }
}
