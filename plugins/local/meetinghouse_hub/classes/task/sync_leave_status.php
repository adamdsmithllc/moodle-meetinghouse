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
 * Keep the roster's On Leave status in step with approved leave.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub\task;

/**
 * Keep the roster's On Leave status in step with approved leave.
 *
 * Approval flips the status only when the leave already covers that day, so
 * a leave approved in advance never showed, and nothing turned the status
 * back once the leave was over. This runs daily: an active teacher whose
 * approved leave covers today goes On Leave; a teacher put On Leave by a
 * leave (by this task or by an approval, as leave_status remembers), with
 * no approved leave covering today, is Active again. A status set by hand
 * is not remembered there and is left alone.
 */
class sync_leave_status extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_sync_leave', 'local_meetinghouse_hub');
    }

    /**
     * Bring each teacher's On Leave status in step with approved leave covering today.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        // Leave dates are the server's midnights, as the leave pages read them.
        $today = \local_meetinghouse_core\schedule_day::today();

        $started = 0;
        $starting = $DB->get_records_sql(
            "SELECT r.id, r.userid
               FROM {local_meetinghouse_hub_roster} r
              WHERE r.status = 'active'
                AND EXISTS (SELECT 1
                              FROM {local_meetinghouse_hub_leave} l
                             WHERE l.userid = r.userid AND l.status = 'approved'
                               AND l.startdate <= :today AND l.enddate >= :today2)",
            ['today' => $today, 'today2' => $today]
        );
        foreach ($starting as $r) {
            if (\local_meetinghouse_hub\leave_status::set_onleave((int) $r->userid)) {
                $started++;
            }
        }

        $ended = 0;
        $ending = $DB->get_records_sql(
            "SELECT r.id, r.userid
               FROM {local_meetinghouse_hub_roster} r
              WHERE r.status = 'onleave'
                AND NOT EXISTS (SELECT 1
                                  FROM {local_meetinghouse_hub_leave} l
                                 WHERE l.userid = r.userid AND l.status = 'approved'
                                   AND l.startdate <= :today AND l.enddate >= :today2)",
            ['today' => $today, 'today2' => $today]
        );
        foreach ($ending as $r) {
            if (\local_meetinghouse_hub\leave_status::set_active((int) $r->userid)) {
                $ended++;
            }
        }

        // A status changed by hand since (Active, Former, anything but On
        // Leave) is that hand's: the memory of the leave goes with it.
        foreach ($DB->get_records_select('local_meetinghouse_hub_roster', "status <> 'onleave'", null, '', 'id, userid') as $r) {
            if (\local_meetinghouse_hub\leave_status::set_by_leave((int) $r->userid)) {
                \local_meetinghouse_hub\leave_status::forget((int) $r->userid);
            }
        }

        mtrace("local_meetinghouse_hub: $started teacher(s) set on leave, $ended set active after leave.");
    }
}
