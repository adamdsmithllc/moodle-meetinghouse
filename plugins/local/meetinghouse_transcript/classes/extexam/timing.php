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

namespace local_meetinghouse_transcript\extexam;

/**
 * Before, during or after the program, for each outside exam result.
 *
 * Computed on every read and never stored, so a program date added or
 * moved later re-sorts every result with no job to run. The window comes
 * from the first source that gives a start day: the hub program record,
 * then the student's hub classes, then attendance, then the day the
 * student joined the cohort. A dismissal that was not reversed closes it.
 *
 * Program dates are Moodle timestamps read as days in the site time zone;
 * test days are stored at 12:00 UTC and read with gmdate(). Everything is
 * compared as Y-m-d strings, so no reader's time zone moves a day.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class timing {
    /**
     * A timestamp as a day in the site time zone.
     *
     * @param int $timestamp
     * @return string
     */
    public static function site_day(int $timestamp): string {
        $dt = new \DateTime('@' . $timestamp);
        $dt->setTimezone(\core_date::get_server_timezone_object());
        return $dt->format('Y-m-d');
    }

    /**
     * Program window for one student in one cohort.
     *
     * @param int $userid
     * @param int $cohortid
     *
     * @return array|null ['start' => Y-m-d, 'end' => Y-m-d|null (open),
     *                    'basis' => program|classes|attendance|joined,
     *                    'dismissed' => bool]; null without a cohort or a source
     */
    public static function window(int $userid, int $cohortid): ?array {
        return self::windows([$userid], $cohortid)[$userid] ?? null;
    }

    /**
     * Program windows for many students of one cohort, in a fixed number
     * of queries whatever the number of students.
     *
     * @param int[] $userids
     * @param int $cohortid
     * @return array userid => window (see window()) or null
     */
    public static function windows(array $userids, int $cohortid): array {
        global $DB;
        $userids = array_values(array_unique(array_map('intval', $userids)));
        $out = array_fill_keys($userids, null);
        if (!$userids || $cohortid <= 0) {
            return $out;
        }
        $dbman = $DB->get_manager();
        $today = self::site_day(time());
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'tu');

        // 1. Hub program records for the cohort: the same window for everyone.
        $program = null;
        if ($dbman->table_exists('local_meetinghouse_hub_programs')) {
            $rows = $DB->get_records('local_meetinghouse_hub_programs', ['cohortid' => $cohortid], '', 'id, startdate, enddate');
            $start = null;
            $end = null;
            $open = false;
            foreach ($rows as $r) {
                if (!empty($r->startdate)) {
                    $start = $start === null ? (int)$r->startdate : min($start, (int)$r->startdate);
                }
                if (empty($r->enddate)) {
                    $open = true;
                } else {
                    $end = $end === null ? (int)$r->enddate : max($end, (int)$r->enddate);
                }
            }
            if ($start !== null) {
                $program = ['start' => self::site_day($start), 'end' => ($open || $end === null) ? null : self::site_day($end),
                    'basis' => 'program'];
            }
        }

        // 2. Hub classes whose group holds the student.
        $classes = [];
        if ($program === null && $dbman->table_exists('local_meetinghouse_hub_classes')) {
            $rs = $DB->get_recordset_sql(
                "SELECT c.id, gm.userid, c.startdate, c.enddate, c.status
                   FROM {local_meetinghouse_hub_classes} c
                   JOIN {groups_members} gm ON gm.groupid = c.groupid
                  WHERE gm.userid {$uin} AND c.ismock = 0",
                $uparams
            );
            foreach ($rs as $r) {
                $uid = (int)$r->userid;
                $w = $classes[$uid] ?? ['start' => null, 'end' => null, 'open' => false];
                if (!empty($r->startdate)) {
                    $w['start'] = $w['start'] === null ? (int)$r->startdate : min($w['start'], (int)$r->startdate);
                }
                if (!empty($r->enddate)) {
                    $w['end'] = $w['end'] === null ? (int)$r->enddate : max($w['end'], (int)$r->enddate);
                }
                if ($r->status === 'active' && (empty($r->enddate) || self::site_day((int)$r->enddate) >= $today)) {
                    $w['open'] = true;
                }
                $classes[$uid] = $w;
            }
            $rs->close();
        }

        // 3. Attendance: what the transcript prints as program dates.
        $attendance = [];
        if ($program === null && $dbman->table_exists('mhattendance_records')) {
            $rows = $DB->get_records_sql(
                "SELECT userid, MIN(sessdate) AS firstday, MAX(sessdate) AS lastday
                   FROM {mhattendance_records}
                  WHERE userid {$uin} AND sessdate > 0
               GROUP BY userid",
                $uparams
            );
            foreach ($rows as $r) {
                $attendance[(int)$r->userid] = $r;
            }
        }

        // 4. The day the student joined the cohort.
        $joined = $DB->get_records_select_menu(
            'cohort_members',
            "cohortid = :cid AND userid {$uin}",
            ['cid' => $cohortid] + $uparams,
            '',
            'userid, timeadded'
        );

        // A dismissal from this cohort that was never reversed closes the window.
        $dismissed = [];
        if ($dbman->table_exists('local_meetinghouse_transcript_dismissals')) {
            $rows = $DB->get_records_sql(
                "SELECT userid, MAX(timedismissed) AS dismissedat
                   FROM {local_meetinghouse_transcript_dismissals}
                  WHERE cohortid = :cid AND userid {$uin}
                        AND (timeundismissed IS NULL OR timeundismissed = 0)
               GROUP BY userid",
                ['cid' => $cohortid] + $uparams
            );
            foreach ($rows as $r) {
                $dismissed[(int)$r->userid] = (int)$r->dismissedat;
            }
        }

        foreach ($userids as $uid) {
            $w = null;
            if ($program !== null) {
                $w = $program;
            } else if (isset($classes[$uid]) && $classes[$uid]['start'] !== null) {
                $c = $classes[$uid];
                $w = ['start' => self::site_day($c['start']),
                    'end' => ($c['open'] || $c['end'] === null) ? null : self::site_day($c['end']), 'basis' => 'classes'];
            } else if (isset($attendance[$uid])) {
                $a = $attendance[$uid];
                $w = ['start' => self::site_day((int)$a->firstday), 'end' => self::site_day((int)$a->lastday),
                    'basis' => 'attendance'];
            } else if (!empty($joined[$uid])) {
                $w = ['start' => self::site_day((int)$joined[$uid]), 'end' => null, 'basis' => 'joined'];
            }
            if ($w === null) {
                continue;
            }
            $w['dismissed'] = false;
            if (!empty($dismissed[$uid])) {
                $day = self::site_day($dismissed[$uid]);
                if ($w['end'] === null || $day < $w['end']) {
                    $w['end'] = $day;
                    $w['dismissed'] = true;
                }
            }
            $out[$uid] = $w;
        }
        return $out;
    }

    /**
     * Where a result falls.
     *
     * @param \stdClass $row Result with testdate, timing, userid, cohortid
     * @param array|null|false $window The window from windows(); false to
     *                                 look it up here
     * @return array ['when' => before|during|after|unknown,
     *               'auto' => the automatic value, 'byhand' => bool,
     *               'reason' => null|nodate|nowindow (for unknown),
     *               'window' => the window used]
     */
    public static function classify(\stdClass $row, $window = false): array {
        if ($window === false) {
            $window = self::window((int)$row->userid, (int)$row->cohortid);
        }
        $auto = 'unknown';
        $reason = null;
        if (empty($row->testdate)) {
            $reason = 'nodate';
        } else if ($window === null) {
            $reason = 'nowindow';
        } else {
            $day = gmdate('Y-m-d', (int)$row->testdate);
            if ($day < $window['start']) {
                $auto = 'before';
            } else if ($window['end'] === null || $day <= $window['end']) {
                $auto = 'during';
            } else {
                $auto = 'after';
            }
        }
        $byhand = !empty($row->timing) && in_array($row->timing, catalog::TIMINGS, true);
        return [
            'when' => $byhand ? $row->timing : $auto,
            'auto' => $auto,
            'byhand' => $byhand,
            'reason' => $auto === 'unknown' ? $reason : null,
            'window' => $window,
        ];
    }
}
