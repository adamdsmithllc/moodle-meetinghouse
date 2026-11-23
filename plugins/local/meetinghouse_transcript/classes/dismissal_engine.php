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
 * Dismissal lookups and actions.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Dismissal lookups and actions. Each (user, cohort) can have at most
 * one ACTIVE dismissal at a time; historical rows are retained as an
 * audit trail.
 */
class dismissal_engine {
    /**
     * Valid reason categories. Keep in sync with lang strings. The first
     * three codes keep the numbers of the rules they were named after; the
     * limits themselves are settings, read by the methods below.
     */
    const REASONS = [
        'failed_3_in_row',
        'failed_5_total',
        'absence_over_10',
        'behavior',
        'other',
    ];

    /** Defaults of the three dismissal settings, the program's original rules. */
    const DEFAULT_FAIL_STREAK = 3;
    /** @var int */
    const DEFAULT_FAIL_TOTAL = 5;
    /** @var int */
    const DEFAULT_ABSENCE_PCT = 10;

    /**
     * Fails in a row that recommend a dismissal.
     *
     * @return int at least 1
     */
    public static function fail_streak_limit(): int {
        $v = get_config('local_meetinghouse_transcript', 'dismissal_failstreak');
        return ($v === false || $v === '') ? self::DEFAULT_FAIL_STREAK : max(1, (int) $v);
    }

    /**
     * Fails in total that recommend a dismissal.
     *
     * @return int at least 1
     */
    public static function fail_total_limit(): int {
        $v = get_config('local_meetinghouse_transcript', 'dismissal_failtotal');
        return ($v === false || $v === '') ? self::DEFAULT_FAIL_TOTAL : max(1, (int) $v);
    }

    /**
     * Absence percentage that a student must exceed to be recommended.
     *
     * @return int 0 to 100
     */
    public static function absence_limit(): int {
        $v = get_config('local_meetinghouse_transcript', 'dismissal_absencepct');
        return ($v === false || $v === '') ? self::DEFAULT_ABSENCE_PCT : min(100, max(0, (int) $v));
    }

    /**
     * Whether a student's fails meet either fail rule.
     *
     * @param int $streak longest run of fails
     * @param int $total fails in total
     * @return bool
     */
    public static function meets_fail_rule(int $streak, int $total): bool {
        return $streak >= self::fail_streak_limit() || $total >= self::fail_total_limit();
    }

    /**
     * The label of a stored reason code, with the current limit where the
     * reason names one.
     *
     * @param string $reason a stored reason code
     * @return string
     */
    public static function reason_label(string $reason): string {
        $limits = [
            'failed_3_in_row' => self::fail_streak_limit(),
            'failed_5_total' => self::fail_total_limit(),
            'absence_over_10' => self::absence_limit(),
        ];
        $key = 'dismiss_reason_' . $reason;
        if (!get_string_manager()->string_exists($key, 'local_meetinghouse_transcript')) {
            return $reason;
        }
        return get_string($key, 'local_meetinghouse_transcript', $limits[$reason] ?? null);
    }

    /**
     * Returns the active dismissal row for (userid, cohortid) or null.
     *
     * @param int $userid
     * @param int $cohortid
     * @return \stdClass|null
     */
    public static function get_active(int $userid, int $cohortid): ?\stdClass {
        global $DB;
        $rows = $DB->get_records(
            'local_meetinghouse_transcript_dismissals',
            ['userid' => $userid, 'cohortid' => $cohortid, 'timeundismissed' => null],
            'timedismissed DESC',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * Bulk lookup: returns [userid][cohortid] => true for users with
     * any active dismissal in the given cohort set. Used by the report
     * collector.
     *
     * @param array $cohortids
     * @return array
     */
    public static function active_map(array $cohortids): array {
        global $DB;
        $out = [];
        if (empty($cohortids)) {
            return $out;
        }
        [$cin, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'c');
        $rows = $DB->get_records_sql(
            "SELECT id, userid, cohortid
               FROM {local_meetinghouse_transcript_dismissals}
              WHERE cohortid $cin
                AND timeundismissed IS NULL",
            $params
        );
        foreach ($rows as $r) {
            $out[(int)$r->userid][(int)$r->cohortid] = true;
        }
        return $out;
    }

    /**
     * Same shape as active_map but yields the full row per
     * (user, cohort) so callers can display reason / notes / who.
     *
     * @param array $cohortids
     * @return array
     */
    public static function active_rows(array $cohortids): array {
        global $DB;
        $out = [];
        if (empty($cohortids)) {
            return $out;
        }
        [$cin, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'c');
        $rows = $DB->get_records_sql(
            "SELECT *
               FROM {local_meetinghouse_transcript_dismissals}
              WHERE cohortid $cin
                AND timeundismissed IS NULL
           ORDER BY timedismissed DESC",
            $params
        );
        foreach ($rows as $r) {
            $out[(int)$r->userid . '-' . (int)$r->cohortid] = $r;
        }
        return $out;
    }

    /**
     * Dismiss a student from a cohort. Throws if the user is already
     * actively dismissed from the same cohort (caller should check
     * first to surface a friendly UI message).
     *
     * @param int    $userid    Dismissed student
     * @param int    $cohortid  Cohort to dismiss from
     * @param string $reason    One of self::REASONS
     * @param string $notes     Free-text justification (optional)
     * @return int New row id
     */
    public static function dismiss(
        int $userid,
        int $cohortid,
        string $reason,
        string $notes = ''
    ): int {
        global $DB, $USER;
        self::require_cap();

        if (!in_array($reason, self::REASONS, true)) {
            throw new \moodle_exception('es_err_invalid_reason', 'local_meetinghouse_transcript');
        }
        if (self::get_active($userid, $cohortid)) {
            throw new \moodle_exception(
                'dismiss_err_already_active',
                'local_meetinghouse_transcript'
            );
        }
        self::require_member($userid, $cohortid);

        $now = time();
        $rec = (object) [
            'userid'        => $userid,
            'cohortid'      => $cohortid,
            'reason'        => $reason,
            'notes'         => $notes !== '' ? $notes : null,
            'dismissedby'   => (int) $USER->id,
            'timedismissed' => $now,
        ];
        $rec->id = (int) $DB->insert_record('local_meetinghouse_transcript_dismissals', $rec);
        // A reinstatement sends nothing (ruling 34.21).
        try {
            notify::dismissal($rec);
        } catch (\Throwable $e) {
            debugging('dismissal_engine: notice failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return $rec->id;
    }

    /**
     * Un-dismiss: flip timeundismissed / undismissedby on the active
     * row. No-op if no active row.
     *
     * @param int $userid
     * @param int $cohortid
     * @param string $note
     */
    public static function undismiss(
        int $userid,
        int $cohortid,
        string $note = ''
    ): void {
        global $DB, $USER;
        self::require_cap();

        self::require_member($userid, $cohortid);
        $row = self::get_active($userid, $cohortid);
        if (!$row) {
            return;
        }
        $DB->update_record('local_meetinghouse_transcript_dismissals', (object) [
            'id'              => $row->id,
            'undismissedby'   => (int) $USER->id,
            'timeundismissed' => time(),
            'undismissnote'   => $note !== '' ? $note : null,
        ]);
    }

    /**
     * History of dismissal events for a user in a cohort, newest
     * first. Includes both active and resolved rows.
     *
     * @param int $userid
     * @param int $cohortid
     * @return array
     */
    public static function history(int $userid, int $cohortid): array {
        global $DB;
        return $DB->get_records(
            'local_meetinghouse_transcript_dismissals',
            ['userid' => $userid, 'cohortid' => $cohortid],
            'timedismissed DESC'
        );
    }

    /**
     * A dismissal is keyed on (user, cohort), so the user has to be in
     * that cohort. Without this, a crafted user id lands any student on
     * the site in one of the caller's cohorts, which is how one school's
     * student showed up on another school's dismissals list.
     *
     * @param int $userid
     * @param int $cohortid
     */
    private static function require_member(int $userid, int $cohortid): void {
        global $DB;
        if (!$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
            throw new \moodle_exception('dismiss_err_not_member', 'local_meetinghouse_transcript');
        }
    }

    /**
     * Stop unless the current user may dismiss students.
     */
    private static function require_cap(): void {
        require_capability(
            'local/meetinghouse_transcript:dismissstudent',
            \context_system::instance()
        );
    }
}
