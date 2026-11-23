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

namespace mod_mhcat\task;

/**
 * Scheduled task that closes timed placement attempts left open past their deadline.
 *
 * Closes timed placement attempts left open past their deadline (browser
 * closed, connection lost), so every sitting with an answer gets its level.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class close_expired_attempts extends \core\task\scheduled_task {
    /**
     * Name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name() {
        return get_string('task_close_expired', 'mhcat');
    }

    /**
     * Run the task.
     */
    public function execute() {
        $closed = \mod_mhcat\cat_engine::close_expired_all();
        mtrace('mod_mhcat: closed ' . $closed . ' timed-out attempt(s).');
    }
}
