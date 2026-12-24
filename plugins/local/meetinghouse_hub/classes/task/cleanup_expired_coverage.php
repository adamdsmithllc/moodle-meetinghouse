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
 * Scheduled task that opens today's coverage access and revokes past coverage access.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub\task;

/**
 * Open the access tied to class coverage rows dated today, and revoke the
 * access tied to rows whose coverage date has already passed. Runs daily
 * before the first morning shift, so a covering teacher's temporary access
 * appears on the morning of their coverage day and disappears the morning
 * after. Coverage approved on the day itself opens at approval.
 */
class cleanup_expired_coverage extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_cleanup_coverage', 'local_meetinghouse_hub');
    }

    /**
     * Open today's coverage access and revoke access whose day has passed.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        // Cover dates are the server's midnights, as coverage::put() writes them.
        $today = \local_meetinghouse_core\schedule_day::today();

        $opened = 0;
        $todays = $DB->get_records_select(
            'local_meetinghouse_hub_coverage',
            'coveragedate >= :from AND coveragedate < :to',
            ['from' => $today, 'to' => \local_meetinghouse_core\schedule_day::plus_days($today, 1)]
        );
        foreach ($todays as $cov) {
            $opened += \local_meetinghouse_hub\coverage::grant((int) $cov->id);
        }

        $expired = $DB->get_records_select(
            'local_meetinghouse_hub_coverage',
            'coveragedate < :today',
            ['today' => $today],
            'coveragedate ASC'
        );

        $totalrevoked = 0;
        foreach ($expired as $cov) {
            $n = \local_meetinghouse_hub\coverage::revoke((int) $cov->id);
            $totalrevoked += $n;
        }
        mtrace("local_meetinghouse_hub: opened $opened course grants for " . count($todays)
            . " coverage rows dated today; revoked $totalrevoked expired coverage role assignments "
            . "across " . count($expired) . " coverage rows.");
    }
}
