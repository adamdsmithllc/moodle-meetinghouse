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

namespace local_meetinghouse_transcript;

/**
 * Builds the weekly coordinator digest.
 *
 * A compact snapshot of the state
 * of a coordinator's cohorts: attendance this week, absences pending
 * review, at-risk count, overdue attendance sessions.
 *
 * Used both by the on-demand weekly_digest.php page and by the
 * send_weekly_digest scheduled task (which emails it Friday mornings).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class weekly_digest {
    /**
     * Get the cohort IDs a user should see in their digest.
     *
     * Site admins see every cohort. Viewall and manage holders see their
     * school's cohorts. Others see only the cohorts they are program
     * coordinator of, within their school. A client gets no digest: it
     * carries internal at-risk and absence counts, so client-type rows and
     * the pm_client role never open it.
     *
     * @param int $userid
     *
     * @return int[]
     */
    public static function get_visible_cohort_ids(int $userid): array {
        global $DB;

        // Built for $userid, not the session user: the weekly task runs this
        // for each recipient with nobody logged in.
        $tenant = tenant_context::for_user($userid);
        $inschool = array_map('intval', $tenant->get_visible_cohort_ids());
        if ($tenant->is_super_admin()) {
            return $inschool;
        }

        $syscontext = \context_system::instance();
        $canseeall = has_capability('local/meetinghouse_transcript:manage', $syscontext, $userid)
            || has_capability('local/meetinghouse_transcript:viewall', $syscontext, $userid);
        if ($canseeall && !self::is_client($userid)) {
            return $inschool;
        }

        $coordinated = array_map(
            'intval',
            $DB->get_fieldset_sql(
                "SELECT DISTINCT cohortid
                   FROM {local_meetinghouse_transcript_cohort_coords}
                  WHERE userid = :uid AND coord_type = 'program'",
                ['uid' => $userid]
            )
        );
        return array_values(array_intersect($coordinated, $inschool));
    }

    /**
     * Is this user on the client side of a cohort? Clients hold viewall, so
     * the capability alone cannot keep them off the internal digest.
     *
     * @param int $userid
     * @return bool
     */
    private static function is_client(int $userid): bool {
        global $DB;

        if ($DB->record_exists('local_meetinghouse_transcript_cohort_coords', ['userid' => $userid, 'coord_type' => 'client'])) {
            return true;
        }
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
              WHERE ra.userid = :uid AND r.shortname = 'pm_client'",
            ['uid' => $userid]
        );
    }

    /**
     * Build the digest payload for a given viewer.
     *
     * Returns null if the viewer has nothing in scope. Otherwise returns
     * a stdClass with:
     *  - generated_at
     *  - cohorts: array of cohort rollups (cohortid, name, running flag,
     *             student_count, att_this_week, att_last_week, att_trend,
     *             absences_pending, at_risk_count, overdue_sessions)
     *  - totals: aggregated counts across all cohorts
     *
     * Ordering: running cohorts first, then by cohort name.
     *
     * @param int $userid Viewer user id.
     * @return \stdClass|null
     */
    public static function build(int $userid): ?\stdClass {
        global $DB;

        $cohortids = self::get_visible_cohort_ids($userid);
        if (empty($cohortids)) {
            return null;
        }

        $payload = new \stdClass();
        $payload->generated_at = time();
        $payload->cohorts = [];

        $totals = new \stdClass();
        $totals->students = 0;
        $totals->at_risk = 0;
        $totals->overdue = 0;
        $totals->absences_pending = 0;

        // The digest's week starts on the site's first teaching day on or
        // before today (Sunday on a Sunday to Thursday site).
        $today = strtotime('today 00:00');
        $back = ((int) date('w', $today) - \local_meetinghouse_core\teaching_week::first_day() + 7) % 7;
        $weekstart = strtotime('-' . $back . ' days', $today);
        $weekend = strtotime('+7 days', $weekstart);
        $priorstart = strtotime('-7 days', $weekstart);

        foreach ($cohortids as $cid) {
            $cohort = $DB->get_record(
                'cohort',
                ['id' => $cid],
                'id, name'
            );
            if (!$cohort) {
                continue;
            }

            $row = new \stdClass();
            $row->cohortid = $cid;
            $row->name = format_string($cohort->name);
            $members = student_status::active_cohort_members($cid);
            $row->student_count = count($members);

            if ($row->student_count === 0) {
                continue;
            }

            // Date range flag: is this cohort currently running? Read from the
            // cohort's own registers, not every register on a shared course.
            $running = null;
            $registerids = cohort_analytics::cohort_register_ids($cid);
            if ($registerids) {
                [$rin, $rparams] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'r');
                $running = $DB->get_record_sql(
                    "SELECT MIN(startdate) AS mindate, MAX(enddate) AS maxdate
                       FROM {mhattendance}
                      WHERE id $rin",
                    $rparams
                );
            }
            $now = time();
            $row->running = cohort_analytics::runs_today($registerids) || ($running && $running->mindate
                && $running->mindate <= $now
                && $running->maxdate >= $now);

            // Weekly attendance pct - percent of (recorded - excused)
            // that was present or half-credit-late, for records landing
            // in this week's window across all relevant instances.
            $row->att_this_week = self::compute_week_attendance(
                $members,
                $weekstart,
                $weekend
            );
            $row->att_last_week = self::compute_week_attendance(
                $members,
                $priorstart,
                $weekstart
            );
            $row->att_trend = self::trend_indicator(
                $row->att_this_week,
                $row->att_last_week
            );

            // At-risk count via the existing engine.
            try {
                $warnings = early_warning::get_cohort_warnings($cid);
                $row->at_risk_count = count($warnings);
            } catch (\Throwable $e) {
                $row->at_risk_count = 0;
            }

            // Overdue attendance sessions for this cohort's instances.
            $row->overdue_sessions = self::count_overdue_for_cohort($cid);

            // Pending absence approvals (if the table exists).
            $row->absences_pending = self::count_pending_absences($cid);

            $totals->students += $row->student_count;
            $totals->at_risk += $row->at_risk_count;
            $totals->overdue += $row->overdue_sessions;
            $totals->absences_pending += $row->absences_pending;

            $payload->cohorts[] = $row;
        }

        // Sort: running first, then by name.
        usort($payload->cohorts, function ($a, $b) {
            if ($a->running !== $b->running) {
                return $b->running <=> $a->running;
            }
            return strnatcasecmp($a->name, $b->name);
        });

        $payload->totals = $totals;
        return $payload;
    }

    /**
     * Compute attendance % across all recorded sessions in a date window
     * for a cohort's active students, weighted as mod_mhattendance weighs them
     * (excused removed from denominator).
     *
     * @param int[] $members
     * @param int $start
     * @param int $end
     * @return float|null
     */
    private static function compute_week_attendance(
        array $members,
        int $start,
        int $end
    ): ?float {
        global $DB;

        [$uin, $params] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED, 'wk');
        $attended = \mod_mhattendance\api::attended_sql('a');
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $row = $DB->get_record_sql(
            "SELECT
                SUM({$attended}) AS attended,
                SUM(CASE WHEN a.status <> 'E' THEN 1 ELSE 0 END) AS denom
               FROM {mhattendance_records} a
              WHERE a.userid $uin
                AND a.sessdate >= :start
                AND a.sessdate < :end
                AND a.finalized = 1
                AND $notholiday",
            $params + ['start' => $start, 'end' => $end]
        );

        if (!$row || !$row->denom) {
            return null;
        }
        return round(($row->attended / $row->denom) * 100, 1);
    }

    /**
     * Classify a week-over-week attendance delta.
     *
     * @param float|null $current
     * @param float|null $prior
     *
     * @return string 'up' | 'down' | 'flat' | 'new'
     */
    private static function trend_indicator(?float $current, ?float $prior): string {
        if ($current === null && $prior === null) {
            return 'none';
        }
        if ($current !== null && $prior === null) {
            return 'new';
        }
        if ($current === null) {
            return 'none';
        }
        $delta = $current - ($prior ?? 0);
        if ($delta >= 2) {
            return 'up';
        }
        if ($delta <= -2) {
            return 'down';
        }
        return 'flat';
    }

    /**
     * Count overdue (past + today-past-endtime) attendance sessions for
     * every instance serving this cohort's members.
     *
     * @param int $cohortid
     * @return int
     */
    private static function count_overdue_for_cohort(int $cohortid): int {
        global $DB;

        $registerids = cohort_analytics::cohort_register_ids($cohortid);
        if (!$registerids) {
            return 0;
        }
        [$rin, $rparams] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'r');
        [$runningsql, $runningparams] = \mod_mhattendance\shared_register::running_sql('ca', time());
        // What a class still owes from before it moved to the program's register counts as long as the class runs.
        [$movedsql, $movedparams] = \mod_mhattendance\shared_register::moved_sql(
            'ca',
            \local_meetinghouse_core\schedule_day::today()
        );
        $instanceids = $DB->get_fieldset_sql(
            "SELECT ca.id FROM {mhattendance} ca WHERE ca.id $rin AND ($runningsql OR $movedsql)",
            $rparams + $runningparams + $movedparams
        );

        // A register with no end date is still running. Counted per class, as the site audit lists them.
        $count = 0;
        foreach ($instanceids as $iid) {
            try {
                $overdue = \mod_mhattendance\api::get_overdue_per_class((int) $iid, false);
                $count += count($overdue);
            } catch (\Throwable $e) {
                // Skip instances that can't be introspected.
                continue;
            }
        }
        return $count;
    }

    /**
     * Count absence records in 'pending' state for students in this cohort.
     *
     * @param int $cohortid
     * @return int
     */
    private static function count_pending_absences(int $cohortid): int {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_meetinghouse_transcript_absences')) {
            return 0;
        }

        return (int) $DB->count_records_sql(
            "SELECT COUNT(*)
               FROM {local_meetinghouse_transcript_absences} a
               JOIN {cohort_members} cm ON cm.userid = a.userid
              WHERE cm.cohortid = :cid AND a.status = 'pending'",
            ['cid' => $cohortid]
        );
    }

    /**
     * Render the digest as plain HTML (used by both the on-demand page
     * and the emailed version). Self-contained - no JS, minimal styling.
     *
     * @param \stdClass $payload
     * @return string
     */
    public static function render_html(\stdClass $payload): string {
        $out = '';
        $t = $payload->totals;

        // Totals strip.
        $out .= '<div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:20px">';
        $cards = [
            [get_string('wd_students', 'local_meetinghouse_transcript'), $t->students, '#333'],
            [get_string('wd_at_risk', 'local_meetinghouse_transcript'), $t->at_risk,
             $t->at_risk > 0 ? '#dc3545' : '#333'],
            [get_string('wd_overdue', 'local_meetinghouse_transcript'), $t->overdue,
             $t->overdue > 0 ? '#dc3545' : '#333'],
            [get_string('wd_absences_pending', 'local_meetinghouse_transcript'),
             $t->absences_pending,
             $t->absences_pending > 0 ? '#ffc107' : '#333'],
        ];
        foreach ($cards as [$label, $value, $color]) {
            $out .= '<div style="flex:1;min-width:120px;padding:10px;'
                . 'border:1px solid #dee2e6;border-radius:4px">';
            $out .= '<div style="font-size:12px;color:#6c757d">' . s($label) . '</div>';
            $out .= '<div style="font-size:24px;font-weight:600;color:' . $color . '">'
                . s((string) $value) . '</div>';
            $out .= '</div>';
        }
        $out .= '</div>';

        if (empty($payload->cohorts)) {
            $out .= '<p>' . get_string('wd_nothing', 'local_meetinghouse_transcript') . '</p>';
            return $out;
        }

        // Per-cohort table.
        $out .= '<table style="width:100%;border-collapse:collapse;'
            . 'font-size:14px" cellpadding="6">';
        $out .= '<thead><tr style="background:#f8f9fa;border-bottom:2px solid #dee2e6">';
        foreach (
            [
            'wd_cohort', 'wd_students', 'wd_att_week', 'wd_trend',
            'wd_at_risk', 'wd_overdue', 'wd_absences_pending',
            ] as $key
        ) {
            $out .= '<th style="text-align:left;padding:6px">'
                . s(get_string($key, 'local_meetinghouse_transcript')) . '</th>';
        }
        $out .= '</tr></thead><tbody>';

        foreach ($payload->cohorts as $c) {
            $out .= '<tr style="border-bottom:1px solid #dee2e6">';
            $badge = $c->running
                ? ' <span style="font-size:11px;background:#198754;color:white;'
                  . 'padding:1px 6px;border-radius:3px">'
                  . s(get_string('outcomes_running', 'local_meetinghouse_transcript')) . '</span>'
                : '';
            $out .= '<td><strong>' . s($c->name) . '</strong>' . $badge . '</td>';
            $out .= '<td>' . $c->student_count . '</td>';
            $out .= '<td>' . ($c->att_this_week !== null
                ? $c->att_this_week . '%' : '-') . '</td>';
            $trendicon = match ($c->att_trend) {
                'up' => '<span style="color:#198754">&#9650;</span>',
                'down' => '<span style="color:#dc3545">&#9660;</span>',
                'flat' => '<span style="color:#6c757d">&#9644;</span>',
                'new' => '<span style="color:#0dcaf0">'
                    . s(get_string('wd_trend_new', 'local_meetinghouse_transcript')) . '</span>',
                default => '-',
            };
            $prior = $c->att_last_week !== null
                ? ' <small style="color:#6c757d">(' . $c->att_last_week . '%)</small>'
                : '';
            $out .= '<td>' . $trendicon . $prior . '</td>';
            $out .= '<td' . ($c->at_risk_count > 0
                ? ' style="color:#dc3545;font-weight:600"' : '')
                . '>' . $c->at_risk_count . '</td>';
            $out .= '<td' . ($c->overdue_sessions > 0
                ? ' style="color:#dc3545;font-weight:600"' : '')
                . '>' . $c->overdue_sessions . '</td>';
            $out .= '<td' . ($c->absences_pending > 0
                ? ' style="color:#ffc107;font-weight:600"' : '')
                . '>' . $c->absences_pending . '</td>';
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        return $out;
    }
}
