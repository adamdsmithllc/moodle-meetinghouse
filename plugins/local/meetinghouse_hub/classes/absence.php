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

namespace local_meetinghouse_hub;

use local_meetinghouse_core\schedule_day;

/**
 * A teacher's absence as a manager records it on Teacher absences: an
 * approved leave row and the cover for each day the teacher would have taught.
 *
 * Cover is the hub's own coverage row, one per absent teacher per day, written
 * through coverage::put() as Assign class coverage and an approved coverage
 * request write it, so access opens on the day and closes the day after by the
 * nightly coverage task. A row this screen inserts carries the absence's id
 * (leaveid), and shortening or cancelling the absence takes back only those.
 * A row made elsewhere is never marked: this screen may change its cover
 * teacher, and removes it only when the manager chooses No cover for that day.
 *
 * The roster's On Leave status follows the absence by the calls Leave review
 * and the nightly leave task make (leave_status), so a status set by hand is
 * never undone.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class absence {
    /** Leave types, as the teacher's leave page offers them. */
    const TYPES = ['annual', 'sick', 'personal', 'emergency', 'other'];

    /** The longest absence, in days, this screen records. */
    const MAXDAYS = 120;

    /**
     * Staff who can be recorded absent or chosen as cover: the staff cohort's
     * members in the viewer's schools, active or on leave on the roster, or
     * not on it.
     *
     * @param school_scope $scope
     * @param bool $cover only those who can cover: not on leave, not suspended
     * @return \stdClass[] keyed by id, in name order, with rosterstatus
     */
    public static function staff(school_scope $scope, bool $cover): array {
        global $DB;

        $cohort = $DB->get_record('cohort', ['name' => \local_meetinghouse_core\staff_cohort::name()], 'id', IGNORE_MULTIPLE);
        if (!$cohort) {
            return [];
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$staffsql, $params] = $scope->staff_sql('u.id', 'abs');
        $statussql = $cover ? "(r.status IS NULL OR r.status = 'active') AND u.suspended = 0"
            : "(r.status IS NULL OR r.status IN ('active', 'onleave'))";
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT u.id, $namefields, COALESCE(r.status, '') AS rosterstatus
               FROM {user} u
               JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
          LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
              WHERE u.deleted = 0 AND $statussql AND $staffsql",
            ['cohortid' => $cohort->id] + $params
        );
        uasort($rows, fn($a, $b) => strnatcasecmp(fullname($a), fullname($b)));
        return $rows;
    }

    /**
     * Read a posted Y-m-d date, refusing one that does not exist.
     *
     * strtotime() rolls an impossible date such as 2027-02-30 into the next
     * month, so the date is checked with checkdate() first.
     *
     * @param string $value
     * @return int|null midnight of the day, or null
     */
    public static function read_date(string $value): ?int {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        $ts = strtotime($value);
        return $ts === false ? null : schedule_day::midnight($ts);
    }

    /**
     * A day as a date field shows it. userdate() drops the leading zero of
     * days 1 to 9 unless $fixday is false, and a date field refuses that.
     *
     * @param int $day
     * @return string Y-m-d
     */
    public static function ymd(int $day): string {
        return schedule_day::format($day, '%Y-%m-%d', false);
    }

    /**
     * The next day's midnight.
     *
     * @param int $day midnight
     * @return int
     */
    private static function next_day(int $day): int {
        return schedule_day::midnight($day + DAYSECS + (DAYSECS / 2));
    }

    /**
     * How many days a range spans, both ends counted.
     *
     * @param int $start midnight
     * @param int $end midnight
     * @return int
     */
    public static function span(int $start, int $end): int {
        return (int) round(($end - $start) / DAYSECS) + 1;
    }

    /**
     * The days in a range the teacher would have taught: a schedule row of
     * theirs is in force that day on that weekday, on an active class that
     * runs on that date (between its start date and its end date).
     *
     * With a scope, only the viewer's schools' classes are named. A day on
     * which the teacher also has a class elsewhere is marked: one cover row
     * opens every class of the day, so a viewer who sees only part of them
     * may not set its cover (coverage::classes_elsewhere()).
     *
     * @param int $userid
     * @param int $start midnight of the first day
     * @param int $end midnight of the last day
     * @param school_scope|null $scope the viewer's schools; null names every class
     * @return \stdClass[] keyed by the day's midnight: day, classes (keyed by class id: label, times, slots),
     *     elsewhere (true when a class outside the viewer's schools runs that day), otherslots (its times)
     */
    public static function teaching_days(int $userid, int $start, int $end, ?school_scope $scope = null): array {
        global $DB;

        if ($end < $start || self::span($start, $end) > self::MAXDAYS) {
            return [];
        }
        [$livesql, $liveparams] = schedule_day::live_sql('sc.effectiveto', $start, 'rangestart');
        $rows = $DB->get_records_sql(
            "SELECT sc.id, sc.dayofweek, sc.effectivefrom, sc.effectiveto, sc.classid,
                    co.shortname AS courseshortname, g.name AS groupname, ts.starttime, ts.endtime,
                    cl.startdate AS classstart, cl.enddate AS classend
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid AND cl.status = 'active'
               JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
          LEFT JOIN {course} co ON co.id = cl.courseid
          LEFT JOIN {groups} g ON g.id = cl.groupid
              WHERE sc.userid = :uid AND sc.effectivefrom <= :last AND $livesql
           ORDER BY ts.starttime ASC, sc.id ASC",
            ['uid' => $userid, 'last' => $end] + $liveparams
        );
        $visible = [];
        foreach ($rows as $r) {
            $cid = (int) $r->classid;
            $visible[$cid] = $visible[$cid] ?? ($scope === null || $scope->can_see_class($cid));
        }
        $out = [];
        for ($day = $start; $day <= $end; $day = self::next_day($day)) {
            $dow = (int) date('w', $day);
            foreach ($rows as $r) {
                // A row can outlive its class's end date until the class is ended.
                if (
                    (int) $r->dayofweek !== $dow || (int) $r->effectivefrom > $day
                        || !schedule_day::in_force($r->effectiveto === null ? null : (int) $r->effectiveto, $day)
                        || (int) $r->classstart > $day || (!empty($r->classend) && (int) $r->classend < $day)
                ) {
                    continue;
                }
                $out[$day] = $out[$day] ?? (object) ['day' => $day, 'classes' => [], 'elsewhere' => false,
                    'otherslots' => []];
                $cid = (int) $r->classid;
                if (!$visible[$cid]) {
                    $out[$day]->otherslots[] = [$r->starttime, $r->endtime];
                    continue;
                }
                if (!isset($out[$day]->classes[$cid])) {
                    $out[$day]->classes[$cid] = (object) [
                        'label' => format_string((string) $r->courseshortname) . ' - ' . format_string((string) $r->groupname),
                        'times' => [],
                        'slots' => [],
                    ];
                }
                $out[$day]->classes[$cid]->times[] = $r->starttime . '-' . $r->endtime;
                $out[$day]->classes[$cid]->slots[] = [$r->starttime, $r->endtime];
            }
        }
        // The same test Assign class coverage refuses by.
        if ($scope !== null) {
            foreach ($out as $day => $td) {
                $td->elsewhere = coverage::classes_elsewhere($userid, $day, $scope) > 0;
            }
        }
        return $out;
    }

    /**
     * The cover rows of an absent teacher's days, keyed by day.
     *
     * @param int $userid
     * @param int $start midnight
     * @param int $end midnight
     * @return \stdClass[] day midnight => coverage row (the first, when a day has several)
     */
    public static function covers(int $userid, int $start, int $end): array {
        global $DB;

        $out = [];
        $rows = $DB->get_records_select(
            'local_meetinghouse_hub_coverage',
            'requesterid = :uid AND coveragedate >= :s AND coveragedate <= :e',
            ['uid' => $userid, 's' => $start, 'e' => $end],
            'coveragedate ASC, id ASC'
        );
        foreach ($rows as $r) {
            $out[(int) $r->coveragedate] = $out[(int) $r->coveragedate] ?? $r;
        }
        return $out;
    }

    /**
     * Why the dates cannot be recorded, or null when they can.
     *
     * @param int|null $start midnight of the first day, null when unreadable
     * @param int|null $end midnight of the last day, null when unreadable
     * @param int $userid
     * @param int $exclude the absence being edited
     * @return string|null
     */
    public static function check_dates(?int $start, ?int $end, int $userid, int $exclude = 0): ?string {
        global $DB;

        if ($start === null || $end === null) {
            return get_string('abs_err_dates', 'local_meetinghouse_hub');
        }
        if ($end < $start) {
            return get_string('abs_err_order', 'local_meetinghouse_hub');
        }
        if (self::span($start, $end) > self::MAXDAYS) {
            return get_string('abs_err_toolong', 'local_meetinghouse_hub', self::MAXDAYS);
        }
        $other = $DB->get_records_select(
            'local_meetinghouse_hub_leave',
            "userid = :uid AND status = 'approved' AND id <> :ex AND startdate <= :e AND enddate >= :s",
            ['uid' => $userid, 'ex' => $exclude, 'e' => $end, 's' => $start],
            'startdate ASC',
            '*',
            0,
            1
        );
        if ($other) {
            $o = reset($other);
            return get_string('abs_err_overlap', 'local_meetinghouse_hub', (object) [
                'type' => self::type_label((string) $o->leavetype),
                'from' => self::ymd((int) $o->startdate),
                'to' => self::ymd((int) $o->enddate),
            ]);
        }
        return null;
    }

    /**
     * The name of a leave type.
     *
     * @param string $type
     * @return string
     */
    public static function type_label(string $type): string {
        return in_array($type, self::TYPES, true) ? get_string('leavetype_' . $type, 'local_meetinghouse_hub') : s($type);
    }

    /**
     * Record a new absence, approved by the manager, with one cover teacher
     * for every teaching day. A day that already has cover keeps it.
     *
     * @param int $userid
     * @param string $type one of TYPES
     * @param int $start midnight
     * @param int $end midnight
     * @param string $note
     * @param int $coverid 0 for no cover
     * @param int $managerid
     * @param school_scope|null $scope the viewer's schools: a day the teacher also teaches elsewhere gets no cover
     * @return array leave (the row), covered (days given cover), kept (days that kept earlier cover),
     *     elsewhere (days left to a site administrator), days (teaching days), gained (day => cover teacher)
     */
    public static function create(
        int $userid,
        string $type,
        int $start,
        int $end,
        string $note,
        int $coverid,
        int $managerid,
        ?school_scope $scope = null
    ): array {
        global $DB;

        $now = time();
        $leave = (object) [
            'userid' => $userid, 'leavetype' => $type, 'startdate' => $start, 'enddate' => $end, 'reason' => $note,
            'status' => 'approved', 'reviewedby' => $managerid, 'reviewedon' => $now, 'reviewnotes' => '',
            'timecreated' => $now, 'timemodified' => $now,
        ];
        $leave->id = $DB->insert_record('local_meetinghouse_hub_leave', $leave);
        $out = ['leave' => $leave, 'covered' => 0, 'kept' => 0, 'elsewhere' => 0, 'days' => 0, 'gained' => []];
        $days = self::teaching_days($userid, $start, $end, $scope);
        $out['days'] = count($days);
        if ($coverid && $coverid !== $userid) {
            $existing = self::covers($userid, $start, $end);
            foreach ($days as $day => $td) {
                if ($td->elsewhere) {
                    $out['elsewhere']++;
                    continue;
                }
                if (isset($existing[$day])) {
                    $out['kept']++;
                    continue;
                }
                if (coverage::put($scope, $userid, $coverid, $day, null, (int) $leave->id)['result'] === 'added') {
                    $out['covered']++;
                    $out['gained'][$day] = $coverid;
                }
            }
        }
        self::sync_status($userid);
        return $out;
    }

    /**
     * Set or clear the cover for one day of an absence.
     *
     * @param \stdClass $leave
     * @param int $day midnight
     * @param int $coveredby the cover teacher; 0 removes the day's cover whatever made it
     * @param school_scope|null $scope the viewer's schools
     * @return string added, changed, cleared, same or refused
     */
    public static function set_cover(\stdClass $leave, int $day, int $coveredby, ?school_scope $scope = null): string {
        global $DB;

        $uid = (int) $leave->userid;
        if ($coveredby === 0) {
            $rows = $DB->get_records('local_meetinghouse_hub_coverage', ['requesterid' => $uid, 'coveragedate' => $day]);
            foreach ($rows as $r) {
                if (!coverage::remove($scope, (int) $r->id)) {
                    return 'refused';
                }
            }
            return $rows ? 'cleared' : 'same';
        }
        return coverage::put($scope, $uid, $coveredby, $day, null, (int) $leave->id)['result'];
    }

    /**
     * Save an absence's type, dates, note and per-day cover.
     *
     * Days that leave the range lose the cover rows this absence made, from
     * today on. A day choice is written only when it differs from what the
     * form showed, and a day whose cover changed since the form was opened is
     * left alone and listed in stale, so cover arranged meanwhile is never
     * undone unseen. Days that join the range keep cover already arranged for
     * them, or else take the cover of the nearest earlier covered day of the
     * absence. A day the teacher also teaches outside the viewer's schools is
     * never written, and its cover rows stay when it leaves the range
     * (keptelsewhere): they are a site administrator's to remove.
     *
     * @param \stdClass $leave the leave row, updated in place
     * @param string $type
     * @param int $start midnight
     * @param int $end midnight
     * @param string $note
     * @param int[] $covers day midnight => cover teacher (0 = no cover), for the days the form showed
     * @param int[] $was day midnight => the cover teacher the form showed (0 = none)
     * @param school_scope|null $scope the viewer's schools
     * @return array counts added, changed, cleared, removed, joined, joinedcovered, joinedkept, elsewhere;
     *     stale and keptelsewhere (day midnights); gained (day => cover teacher given the day);
     *     lost (day => cover teacher who no longer has it)
     */
    public static function save(
        \stdClass $leave,
        string $type,
        int $start,
        int $end,
        string $note,
        array $covers,
        array $was,
        ?school_scope $scope = null
    ): array {
        global $DB;

        $oldstart = (int) $leave->startdate;
        $oldend = (int) $leave->enddate;
        $leave->leavetype = $type;
        $leave->startdate = $start;
        $leave->enddate = $end;
        $leave->reason = $note;
        $leave->timemodified = time();
        $DB->update_record('local_meetinghouse_hub_leave', $leave);

        $count = ['added' => 0, 'changed' => 0, 'cleared' => 0, 'removed' => 0, 'joined' => 0,
            'joinedcovered' => 0, 'joinedkept' => 0, 'elsewhere' => 0, 'stale' => [], 'keptelsewhere' => [],
            'gained' => [], 'lost' => []];
        $gone = self::remove_own($leave, $start, $end, $scope);
        $count['removed'] = $gone['removed'];
        $count['lost'] = $gone['lost'];
        $count['keptelsewhere'] = $gone['kept'];

        $uid = (int) $leave->userid;
        $days = self::teaching_days($uid, $start, $end, $scope);
        $current = self::covers($uid, $start, $end);
        foreach ($covers as $day => $coverid) {
            $day = (int) $day;
            $coverid = (int) $coverid;
            if (
                !isset($days[$day]) || $days[$day]->elsewhere || $day < $oldstart || $day > $oldend
                    || !array_key_exists($day, $was)
            ) {
                continue;
            }
            $shown = (int) $was[$day];
            if ($shown !== (int) ($current[$day]->coveredby ?? 0)) {
                $count['stale'][] = $day;
                continue;
            }
            if ($coverid === $shown || $coverid === $uid) {
                continue;
            }
            $done = self::set_cover($leave, $day, $coverid, $scope);
            if (isset($count[$done])) {
                $count[$done]++;
            }
            if (($done === 'changed' || $done === 'cleared') && $shown) {
                $count['lost'][$day] = $shown;
            }
            if ($done === 'added' || $done === 'changed') {
                $count['gained'][$day] = $coverid;
            }
        }
        foreach ($days as $day => $td) {
            if ($day >= $oldstart && $day <= $oldend) {
                continue;
            }
            $count['joined']++;
            if ($td->elsewhere) {
                $count['elsewhere']++;
                continue;
            }
            if ($DB->record_exists('local_meetinghouse_hub_coverage', ['requesterid' => $uid, 'coveragedate' => $day])) {
                $count['joinedkept']++;
                continue;
            }
            $before = $DB->get_records_select(
                'local_meetinghouse_hub_coverage',
                'requesterid = :uid AND coveragedate >= :s AND coveragedate < :d',
                ['uid' => $uid, 's' => $start, 'd' => $day],
                'coveragedate DESC, id ASC',
                'id, coveredby',
                0,
                1
            );
            if ($before) {
                $coverid = (int) reset($before)->coveredby;
                if (self::set_cover($leave, $day, $coverid, $scope) === 'added') {
                    $count['joinedcovered']++;
                    $count['gained'][$day] = $coverid;
                }
            }
        }
        self::sync_status($uid);
        return $count;
    }

    /**
     * Cancel an absence: its status becomes cancelled and the cover rows it
     * made for today onward go. Rows for days already past stay, the record
     * of who covered, still linked to the absence; so do rows on a day the
     * teacher also teaches outside the viewer's schools.
     *
     * @param \stdClass $leave
     * @param school_scope|null $scope the viewer's schools
     * @return array removed (count), lost (day => cover teacher), kept (day midnights left to a site administrator)
     */
    public static function cancel(\stdClass $leave, ?school_scope $scope = null): array {
        global $DB;

        $leave->status = 'cancelled';
        $leave->timemodified = time();
        $DB->update_record('local_meetinghouse_hub_leave', $leave);
        $gone = self::remove_own($leave, 0, 0, $scope);
        self::sync_status((int) $leave->userid);
        return $gone;
    }

    /**
     * Revoke and delete the cover rows this absence made outside a range (all
     * of them when the range is 0 to 0), for today onward: a day already past
     * was covered, and its row is the record of it. A row the viewer may not
     * remove (coverage::remove()) stays and is listed.
     *
     * @param \stdClass $leave
     * @param int $start
     * @param int $end
     * @param school_scope|null $scope the viewer's schools
     * @return array removed (count), lost (day => cover teacher), kept (day midnights)
     */
    private static function remove_own(\stdClass $leave, int $start, int $end, ?school_scope $scope): array {
        global $DB;

        $out = ['removed' => 0, 'lost' => [], 'kept' => []];
        $today = schedule_day::today();
        foreach ($DB->get_records('local_meetinghouse_hub_coverage', ['leaveid' => $leave->id], 'coveragedate ASC') as $r) {
            if ((int) $r->coveragedate < $today) {
                continue;
            }
            if ($start && (int) $r->coveragedate >= $start && (int) $r->coveragedate <= $end) {
                continue;
            }
            if (!coverage::remove($scope, (int) $r->id)) {
                $out['kept'][] = (int) $r->coveragedate;
                continue;
            }
            $out['removed']++;
            $out['lost'][(int) $r->coveragedate] = (int) $r->coveredby;
        }
        return $out;
    }

    /**
     * Bring the teacher's roster status in step with approved leave covering
     * today, as Leave review and the nightly leave task do: On Leave while one
     * does, Active again afterwards only when a leave set it.
     *
     * @param int $userid
     * @return void
     */
    public static function sync_status(int $userid): void {
        global $DB;

        $today = schedule_day::today();
        $covered = $DB->record_exists_select(
            'local_meetinghouse_hub_leave',
            "userid = :uid AND status = 'approved' AND startdate <= :t1 AND enddate >= :t2",
            ['uid' => $userid, 't1' => $today, 't2' => $today]
        );
        if ($covered) {
            leave_status::set_onleave($userid);
        } else {
            leave_status::set_active($userid);
        }
    }

    /**
     * Why a cover teacher may not be free on a day: classes of their own at a
     * time that meets the absent teacher's, or approved leave of their own.
     * A warning only, never a block.
     *
     * A class of the cover teacher's outside the viewer's schools is not
     * named, only said to clash.
     *
     * @param int $coverid
     * @param \stdClass $teaching one entry of teaching_days()
     * @param school_scope|null $scope the viewer's schools
     * @return string[]
     */
    public static function cover_warnings(int $coverid, \stdClass $teaching, ?school_scope $scope = null): array {
        global $DB;

        $out = [];
        $mine = self::teaching_days($coverid, $teaching->day, $teaching->day, $scope);
        $meets = function (array $slots) use ($teaching): array {
            $clash = [];
            foreach ($slots as [$s1, $e1]) {
                foreach ($teaching->classes as $abs) {
                    foreach ($abs->slots as [$s2, $e2]) {
                        if (schedule_writer::times_meet($s1, $e1, $s2, $e2)) {
                            $clash[$s1 . '-' . $e1] = true;
                        }
                    }
                }
            }
            return array_keys($clash);
        };
        if (isset($mine[$teaching->day]) && $meets($mine[$teaching->day]->otherslots)) {
            $out[] = get_string(
                'abs_warn_teacheselsewhere',
                'local_meetinghouse_hub',
                implode(', ', $meets($mine[$teaching->day]->otherslots))
            );
        }
        foreach ($mine[$teaching->day]->classes ?? [] as $cl) {
            $clash = [];
            foreach ($cl->slots as [$s1, $e1]) {
                foreach ($teaching->classes as $abs) {
                    foreach ($abs->slots as [$s2, $e2]) {
                        if (schedule_writer::times_meet($s1, $e1, $s2, $e2)) {
                            $clash[$s1 . '-' . $e1] = true;
                        }
                    }
                }
            }
            if ($clash) {
                $out[] = get_string('abs_warn_teaches', 'local_meetinghouse_hub', (object) [
                    'class' => $cl->label, 'times' => implode(', ', array_keys($clash)),
                ]);
            }
        }
        if (
            $DB->record_exists_select(
                'local_meetinghouse_hub_leave',
                "userid = :uid AND status = 'approved' AND startdate <= :d1 AND enddate >= :d2",
                ['uid' => $coverid, 'd1' => $teaching->day, 'd2' => $teaching->day]
            )
        ) {
            $out[] = get_string('abs_warn_onleave', 'local_meetinghouse_hub');
        }
        return $out;
    }
}
