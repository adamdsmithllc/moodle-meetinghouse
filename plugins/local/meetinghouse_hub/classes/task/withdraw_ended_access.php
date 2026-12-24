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
 * Scheduled task that withdraws class access held by schedule rows that have ended.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub\task;

/**
 * Withdraw the class access held by schedule rows that have ended.
 *
 * A teacher taken off a class from a later date (the Week Board's start date)
 * keeps the course role and class group place through the row's last day, so
 * nothing can withdraw them at the moment of the change. This runs before the
 * coverage task each night and withdraws them once the last day has passed,
 * for rows that ended in the last 7 days, by closeout::release()'s rules.
 */
class withdraw_ended_access extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_withdraw_ended', 'local_meetinghouse_hub');
    }

    /**
     * Withdraw what rows that ended in the last 7 days still hold open.
     *
     * @return void
     */
    public function execute(): void {
        $done = \local_meetinghouse_hub\closeout::release_lapsed();
        foreach ($done as $w) {
            mtrace('local_meetinghouse_hub: user ' . $w['userid'] . ', class ' . $w['classid'] . ': ' . $w['line']);
        }
        mtrace('local_meetinghouse_hub: withdrew ' . count($done)
            . ' class access grant(s) held by schedule rows that ended in the last 7 days.');
    }
}
