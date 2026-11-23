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
 * Saturday 02:00 refresh of exam review aggregates and LLM commentary.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\task;

use local_meetinghouse_transcript\examreview\aggregator;
use local_meetinghouse_transcript\examreview\commentary;

/**
 * Saturday 02:00 refresh of exam review aggregates and LLM commentary.
 *
 * Exams usually run midweek, on Wednesdays and Thursdays. Running this task in
 * the early hours of Saturday means admins can see a weekend peek at
 * the data before review sessions next week, and the LLM commentary
 * has time to generate before anyone opens a report on Sunday or Monday.
 *
 * The task:
 *   1. Calls aggregator::refresh_all() to refresh per-attempt and
 *      per-scope cache tables for every quiz listed in
 *      local_meetinghouse_transcript_examrev_flagged with attempts updated since
 *      the last successful run.
 *   2. For each quiz that had refreshed data, calls
 *      commentary::generate() once per (scope, scopeid, tier) so the
 *      narrative text is ready when reports are opened.
 *
 * Defensive: bounded by a max-runtime config to avoid runaway LLM calls
 * if a large backlog appears. Exceptions are caught per-quiz so one
 * failure does not stop the rest.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class refresh_exam_review extends \core\task\scheduled_task {
    /**
     * Return the task name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_refresh_exam_review', 'local_meetinghouse_transcript');
    }

    /**
     * Refresh exam review aggregates and the commentaries that are out of date.
     */
    public function execute(): void {
        $sincecfg = (int) get_config('local_meetinghouse_transcript', 'examrev_last_refresh');
        $since = $sincecfg > 0 ? $sincecfg : 0;

        mtrace('local_meetinghouse_transcript examreview: refreshing aggregates since '
            . ($since ? userdate($since) : 'beginning of time'));

        $start = time();
        try {
            $stats = aggregator::refresh_all($since);
            mtrace(sprintf(
                '  aggregator: %d quizzes, %d attempts, %d errors, %d stale cache rows purged',
                $stats['quizzes'] ?? 0,
                $stats['attempts'] ?? 0,
                $stats['errors'] ?? 0,
                $stats['purged'] ?? 0
            ));
        } catch (\Throwable $e) {
            mtrace('  aggregator FAILED: ' . $e->getMessage());
            // Do NOT update the cutoff if aggregation failed - retry next run.
            return;
        }

        // Mark the cutoff for next run only after a clean aggregator pass -
        // commentary regenerates idempotently from the cache tables.
        set_config('examrev_last_refresh', $start, 'local_meetinghouse_transcript');

        // One admin-tier narrative per quiz and per scope whose figures are
        // newer than the cached text. The other tiers have no payload builder
        // yet, so commentary::generate() would return null for them.
        $targets = aggregator::commentary_targets();
        if (!commentary::is_enabled()) {
            // Off unless a site admin has opted in: nothing leaves the site from this task.
            mtrace('  commentary: turned off in the plugin settings, nothing sent');
        } else if (!$targets) {
            mtrace('  commentary: nothing needs regenerating');
        } else if (empty(get_config('local_meetinghouse_transcript', 'anthropic_api_key'))) {
            mtrace('  commentary: ' . count($targets) . ' target(s) skipped, Anthropic API key not set');
        } else {
            $limit = (int) get_config('local_meetinghouse_transcript', 'examrev_commentary_seconds') ?: 600;
            $made = 0;
            $failed = 0;
            $left = 0;
            foreach ($targets as $t) {
                if (time() - $start > $limit) {
                    $left++;
                    continue;
                }
                $error = null;
                try {
                    $ok = commentary::generate((int) $t->quizid, $t->scope, (int) $t->scopeid, commentary::TIER_ADMIN) !== null;
                    $error = commentary::get_last_error();
                } catch (\Throwable $e) {
                    $ok = false;
                    $error = $e->getMessage();
                }
                if ($ok) {
                    $made++;
                } else {
                    $failed++;
                    mtrace("    quiz {$t->quizid} {$t->scope} {$t->scopeid}: " . ($error ?? 'failed'));
                }
            }
            mtrace("  commentary: $made generated, $failed failed, $left left for the next run");
        }

        mtrace('local_meetinghouse_transcript examreview: refresh complete in '
            . (time() - $start) . 's');
    }
}
