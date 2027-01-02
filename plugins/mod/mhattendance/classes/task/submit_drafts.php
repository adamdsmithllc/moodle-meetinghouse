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
 * The task that submits the day's attendance drafts.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhattendance\task;

/**
 * Submits, at the end of the day, the attendance a teacher saved as a draft and never submitted.
 *
 * A draft does not count as taken, so such a session stood on the overdue list although it was
 * marked. The edit window starts as it does with the Submit button. A session without any mark
 * stays overdue: nobody took it.
 */
class submit_drafts extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_submit_drafts', 'mhattendance');
    }

    /**
     * Submit the drafts of every day that is over.
     */
    public function execute(): void {
        $marks = 0;
        $sessions = \mod_mhattendance\api::submit_drafts(time());
        foreach ($sessions as $s) {
            $marks += $s->marks;
            mtrace("  register {$s->instanceid}" . ($s->groupid ? ", class {$s->groupid}" : '') . ', '
                . \local_meetinghouse_core\schedule_day::format($s->day, '%Y-%m-%d')
                . ", session {$s->sessionnumber}: {$s->marks} mark(s)");
        }
        mtrace('mod_mhattendance: submitted ' . $marks . ' draft mark(s) of ' . count($sessions) . ' session(s).');
    }
}
