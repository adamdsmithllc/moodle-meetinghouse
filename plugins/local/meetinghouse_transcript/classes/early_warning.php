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
 * Early warning system  -  detects at-risk students using trend analysis.
 *
 * Goes beyond simple threshold checks: detects declining attendance
 * over recent weeks, downward grade trends, and escalating behavior.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class early_warning {
    /**
     * Get all warnings for a cohort.
     *
     * @param int $cohortid
     * @return array of warning objects.
     */
    public static function get_cohort_warnings(int $cohortid): array {
        global $DB;

        // Per-request cache. The full warning computation walks every
        // cohort member through a bank of per-course queries; on a
        // dashboard that lists multiple cohorts, the same cohort gets
        // re-asked every render pass. Memoize aggressively.
        static $cache = [];
        if (isset($cache[$cohortid])) {
            return $cache[$cohortid];
        }

        // A student who has left the program must not surface as at-risk.
        $members = student_status::active_cohort_members($cohortid);

        $warnings = [];
        foreach ($members as $userid) {
            $studentwarnings = self::get_student_warnings($userid, $cohortid);
            if (!empty($studentwarnings)) {
                $warnings[] = (object) [
                    'userid' => $userid,
                    'student' => data_collector::get_student_info($userid),
                    'warnings' => $studentwarnings,
                    'severity' => self::calculate_severity($studentwarnings),
                ];
            }
        }

        // Sort by severity descending.
        usort($warnings, fn($a, $b) => $b->severity <=> $a->severity);

        return $cache[$cohortid] = $warnings;
    }

    /**
     * Count of at-risk students in a cohort, for badges and summaries.
     *
     * The same students the at-risk page lists: one formula, so a badge
     * never names a count the page cannot show. The warnings are memoized
     * per request, so a dashboard that asks twice pays once.
     *
     * @param int $cohortid
     * @return int
     */
    public static function get_cohort_at_risk_count(int $cohortid): int {
        return count(self::get_cohort_warnings($cohortid));
    }

    /**
     * Get all warnings for a single student.
     *
     * @param int $userid
     * @param int $cohortid The program that asks, so that an exam total of another school is not in the answer
     * @return array of warning objects with type, message, data.
     */
    public static function get_student_warnings(int $userid, int $cohortid = 0): array {
        global $DB;
        $warnings = [];

        // The enrolled list keeps a course the student has left, for the
        // transcript's sake; a course they left raises no warning.
        $courseids = array_filter(
            data_collector::get_enrolled_course_ids($userid),
            static fn($cid) => empty(student_status::former_in_course((int) $cid, [$userid]))
        );
        $hubcourses = [];
        foreach ($courseids as $cid) {
            if (data_collector::course_has_module($cid, 'mhattendance')) {
                $hubcourses[] = $cid;
            }
        }
        // One absence, one warning: a level course the program's own course counts is read there.
        $warncourses = class_exists('\mod_mhattendance\shared_register')
            ? \mod_mhattendance\shared_register::without_counted_courses($hubcourses, $userid) : $hubcourses;

        // Attendance warnings.
        $attthreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_attendance') ?: 80);

        foreach ($warncourses as $cid) {
            // The sessions recorded so far, as the at-risk count reads them (Adam, 2026-11-07): the
            // whole-course figure on the transcript hides early absences behind the weeks not yet
            // taught. Fewer than five recorded sessions say nothing yet.
            $att = \mod_mhattendance\api::get_recorded_summary($cid, $userid);
            if ($att->countable < 5) {
                continue;
            }

            // Below threshold.
            if ($att->attendance_pct < $attthreshold) {
                $warnings[] = (object) [
                    'type' => 'attendance_low',
                    'severity' => 'high',
                    'message' => get_string('warning_att_low', 'local_meetinghouse_transcript', [
                        'course' => format_string($DB->get_field('course', 'shortname', ['id' => $cid])),
                        'pct' => $att->attendance_pct,
                        'sessions' => $att->countable,
                        'threshold' => $attthreshold,
                    ]),
                    'value' => $att->attendance_pct,
                ];
            }

            // Declining trend (last 2 weeks worse than prior 2 weeks).
            $trend = self::get_attendance_weekly_trend($userid, $cid);
            if ($trend && $trend->declining) {
                $warnings[] = (object) [
                    'type' => 'attendance_declining',
                    'severity' => 'medium',
                    'message' => get_string('warning_att_declining', 'local_meetinghouse_transcript', [
                        'recent' => $trend->recent_pct,
                        'prior' => $trend->prior_pct,
                    ]),
                    'value' => $trend->recent_pct,
                ];
            }

            // Two absences in a row, with nothing recorded between them, are
            // worth a word before a third. Nothing here dismisses anyone.
            $consec = self::get_consecutive_absences($userid, $cid);
            if ($consec >= 2) {
                $warnings[] = (object) [
                    'type' => 'attendance_consecutive',
                    'severity' => 'high',
                    'message' => get_string('warning_att_consecutive', 'local_meetinghouse_transcript', $consec),
                    'value' => $consec,
                ];
            }
        }

        // Grade warnings.
        $gradethreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_grade') ?: 60);

        // The released scheme total is the figure on the transcript. A student who has one is judged on it.
        $schemetotal = exam_scheme_engine::latest_released_totals([(int) $userid], $cohortid)[(int) $userid] ?? null;
        if ($schemetotal !== null && $schemetotal < $gradethreshold) {
            // During the next level, while its scheme is a draft, this total still belongs to the
            // level before, so the warning names the level it came from (Adam, 2026-11-07).
            $level = exam_scheme_engine::latest_released_levels([(int) $userid], $cohortid)[(int) $userid] ?? null;
            $warnings[] = (object) [
                'type' => 'grade_low',
                'severity' => 'high',
                'message' => get_string('warning_grade_low', 'local_meetinghouse_transcript', [
                    'course' => $level === null
                        ? get_string('exam_scheme_average', 'local_meetinghouse_transcript')
                        : get_string('exam_scheme_level_total', 'local_meetinghouse_transcript', $level),
                    'pct' => $schemetotal,
                    'threshold' => $gradethreshold,
                ]),
                'value' => $schemetotal,
            ];
        }

        // Look up the placement test course once so we can exclude it -
        // the placement test is a one-shot diagnostic with no passing
        // threshold, so flagging a student as at-risk for a "low grade"
        // on it is nonsense.
        $placementid = \local_meetinghouse_core\institution::placement_course_id();

        foreach (($schemetotal === null ? $courseids : []) as $cid) {
            if (in_array($cid, $hubcourses)) {
                continue; // Hub course grades are just attendance.
            }
            if ($cid === $placementid) {
                continue; // Placement test - not graded for risk.
            }
            $grades = data_collector::get_course_grades($cid, $userid);
            if (!$grades->course_total || $grades->course_total->pct === null) {
                continue;
            }

            if ($grades->course_total->pct < $gradethreshold) {
                $course = $DB->get_record('course', ['id' => $cid]);
                $warnings[] = (object) [
                    'type' => 'grade_low',
                    'severity' => 'high',
                    'message' => get_string('warning_grade_low', 'local_meetinghouse_transcript', [
                        'course' => format_string($course->shortname ?? $course->fullname),
                        'pct' => $grades->course_total->pct,
                        'threshold' => $gradethreshold,
                    ]),
                    'value' => $grades->course_total->pct,
                ];
            }
        }

        // Behavior warnings.
        $behthreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_behavior') ?: 90);

        foreach ($warncourses as $cid) {
            $beh = data_collector::get_course_behavior($cid, $userid);

            if ($beh->behavior_score < $behthreshold) {
                $warnings[] = (object) [
                    'type' => 'behavior_low',
                    'severity' => $beh->behavior_score < 80 ? 'high' : 'medium',
                    'message' => get_string('warning_behavior_low', 'local_meetinghouse_transcript', [
                        'score' => $beh->behavior_score,
                        'incidents' => $beh->incident_count,
                    ]),
                    'value' => $beh->behavior_score,
                ];
            }

            // Recent spike: more than 2 incidents in the last 7 days.
            $recentincidents = self::count_recent_incidents($userid, $cid, 7);
            if ($recentincidents >= 2) {
                $warnings[] = (object) [
                    'type' => 'behavior_spike',
                    'severity' => 'high',
                    'message' => get_string(
                        'warning_behavior_spike',
                        'local_meetinghouse_transcript',
                        $recentincidents
                    ),
                    'value' => $recentincidents,
                ];
            }
        }

        return $warnings;
    }

    /**
     * Get weekly attendance trend.
     *
     * @param int $userid
     * @param int $courseid
     * @return object|null
     */
    private static function get_attendance_weekly_trend(int $userid, int $courseid): ?object {
        global $DB;

        if (!class_exists('\mod_mhattendance\api')) {
            return null;
        }

        $now = time();
        $twoweeksago = $now - (14 * DAYSECS);
        $fourweeksago = $now - (28 * DAYSECS);

        $registerids = \mod_mhattendance\api::register_ids_for_course($courseid);
        if (empty($registerids)) {
            return null;
        }

        [$insql, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'i');
        $params['uid'] = $userid;

        // Recent 2 weeks.
        $params['recent_start'] = $twoweeksago;
        $params['recent_end'] = $now;
        $attended = \mod_mhattendance\api::attended_sql('a');
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $recent = $DB->get_record_sql(
            "SELECT SUM(CASE WHEN a.status = 'E' THEN 0 ELSE 1 END) AS total,
                    SUM({$attended}) AS attended
               FROM {mhattendance_records} a
              WHERE a.instanceid {$insql} AND a.userid = :uid
                AND a.sessdate >= :recent_start AND a.sessdate < :recent_end
                AND $notholiday",
            $params
        );

        // Prior 2 weeks.
        $params['prior_start'] = $fourweeksago;
        $params['prior_end'] = $twoweeksago;
        $prior = $DB->get_record_sql(
            "SELECT SUM(CASE WHEN a.status = 'E' THEN 0 ELSE 1 END) AS total,
                    SUM({$attended}) AS attended
               FROM {mhattendance_records} a
              WHERE a.instanceid {$insql} AND a.userid = :uid
                AND a.sessdate >= :prior_start AND a.sessdate < :prior_end
                AND $notholiday",
            $params
        );

        if (!$recent || $recent->total < 3 || !$prior || $prior->total < 3) {
            return null;
        }

        $recentpct = round(($recent->attended / $recent->total) * 100, 1);
        $priorpct = round(($prior->attended / $prior->total) * 100, 1);

        $result = new \stdClass();
        $result->recent_pct = $recentpct;
        $result->prior_pct = $priorpct;
        $result->declining = ($recentpct < $priorpct - 5); // 5+ point drop.

        return $result;
    }

    /**
     * Get the longest current streak of consecutive absent days.
     *
     * @param int $userid
     * @param int $courseid
     * @return int
     */
    private static function get_consecutive_absences(int $userid, int $courseid): int {
        global $DB;

        if (!class_exists('\mod_mhattendance\api')) {
            return 0;
        }

        $registerids = \mod_mhattendance\api::register_ids_for_course($courseid);
        if (empty($registerids)) {
            return 0;
        }

        [$insql, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED);
        $params['uid'] = $userid;

        // Every mark, newest first: a day recorded present, late or excused
        // between two absences ends the run, whatever the calendar gap.
        // A mark on a day that became a holiday counts for nothing, here too.
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.sessdate, a.status FROM {mhattendance_records} a
              WHERE a.instanceid {$insql} AND a.userid = :uid AND $notholiday
           ORDER BY a.sessdate DESC, a.id DESC",
            $params
        );
        if (empty($rows)) {
            return 0;
        }
        $bydate = [];
        foreach ($rows as $r) {
            $bydate[(int) $r->sessdate][] = (string) $r->status;
        }

        // A day counts as absent when every session recorded that day is.
        $streak = 0;
        foreach ($bydate as $statuses) {
            if (count(array_unique($statuses)) === 1 && $statuses[0] === 'A') {
                $streak++;
            } else {
                break;
            }
        }
        if ($streak === 0) {
            return 0;
        }

        // Only count if the most recent absence is within the last 7 days.
        if ((time() - array_key_first($bydate)) > 7 * DAYSECS) {
            return 0;
        }

        return $streak;
    }

    /**
     * Count behavior incidents in the last N days.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $days
     * @return int
     */
    private static function count_recent_incidents(int $userid, int $courseid, int $days): int {
        global $DB;

        if (!class_exists('\mod_mhattendance\api')) {
            return 0;
        }

        $registerids = \mod_mhattendance\api::register_ids_for_course($courseid);
        if (empty($registerids)) {
            return 0;
        }

        [$insql, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED);
        $params['uid'] = $userid;
        $params['since'] = time() - ($days * DAYSECS);

        return (int) $DB->count_records_sql(
            "SELECT COUNT(*) FROM {mhattendance_behaviors}
              WHERE instanceid {$insql} AND userid = :uid AND timecreated >= :since",
            $params
        );
    }

    /**
     * Calculate overall severity score for sorting.
     *
     * @param array $warnings
     * @return int
     */
    private static function calculate_severity(array $warnings): int {
        $score = 0;
        foreach ($warnings as $w) {
            switch ($w->severity) {
                case 'high':
                    $score += 3;
                    break;
                case 'medium':
                    $score += 2;
                    break;
                case 'low':
                    $score += 1;
                    break;
            }
        }
        return $score;
    }
}
