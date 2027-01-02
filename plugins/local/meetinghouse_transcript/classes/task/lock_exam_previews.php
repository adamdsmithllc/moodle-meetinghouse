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
 * Hourly run of the exam preview lock.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\task;

/**
 * Closes papers that became exam papers since the last run, and opens those that stopped being one.
 */
class lock_exam_previews extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_lock_exam_previews', 'local_meetinghouse_transcript');
    }

    /**
     * Bring the lock in line with the exam papers.
     */
    public function execute(): void {
        $r = \local_meetinghouse_transcript\exam_preview_lock::reconcile();
        mtrace("local_meetinghouse_transcript: $r->quizzes exam paper(s), closed $r->locked, opened $r->unlocked, "
            . "deleted $r->previews preview(s), left those of $r->waiting quiz(zes) for the next run.");
    }
}
