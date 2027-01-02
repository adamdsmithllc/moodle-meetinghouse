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
 * Scheduled tasks for local_meetinghouse_hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => 'local_meetinghouse_hub\\task\\end_classes',
        // Daily at 01:00, after the day's attendance drafts are submitted and
        // before access is withdrawn: a class ends the day after its last day.
        'blocking' => 0,
        'minute' => '0',
        'hour' => '1',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => 'local_meetinghouse_hub\\task\\withdraw_ended_access',
        // Daily at 01:05, before the coverage task: a teacher taken off a
        // class from a later date keeps access through the last day, and
        // loses it the night after.
        'blocking' => 0,
        'minute' => '5',
        'hour' => '1',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => 'local_meetinghouse_hub\\task\\cleanup_expired_coverage',
        // Run daily at 01:15 local time: after midnight so today is cleanly
        // rolled over, before the first morning shift so expired access is
        // definitely gone.
        'blocking' => 0,
        'minute' => '15',
        'hour' => '1',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        'classname' => 'local_meetinghouse_hub\\task\\sync_leave_status',
        // Daily, right after the coverage task, so a roster read at the
        // start of the day shows who is on leave.
        'blocking' => 0,
        'minute' => '20',
        'hour' => '1',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
