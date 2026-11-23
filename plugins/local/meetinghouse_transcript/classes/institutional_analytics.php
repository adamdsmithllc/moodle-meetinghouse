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
 * Institutional-level analytics across all cohorts and time periods.
 *
 * Provides aggregate statistics for accreditation reports, institutional
 * reviews, and year-over-year trend analysis.
 *
 * Every figure follows the school partition: a site admin gets the whole
 * site, a member of a school gets that school's cohorts and students only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class institutional_analytics {
    /**
     * Get full institutional analytics data.
     *
     * @param int $fromyear Start year (e.g. 2024).
     * @param int $toyear End year (e.g. 2026).
     * @return object
     */
    public static function get_analytics(int $fromyear = 0, int $toyear = 0): object {
        global $DB;

        if (!$fromyear) {
            $fromyear = (int) date('Y') - 2;
        }
        if (!$toyear) {
            $toyear = (int) date('Y');
        }

        $result = new \stdClass();
        $result->from_year = $fromyear;
        $result->to_year = $toyear;

        // Every cohort for a site admin, the viewer's school otherwise.
        $cohorts = school_scope::cohorts();
        $result->total_cohorts = count($cohorts);

        // Year-over-year student counts.
        $result->yearly_enrollment = self::compute_yearly_enrollment($fromyear, $toyear);

        // Cohort comparison table.
        $result->cohort_comparison = self::compute_cohort_comparison($cohorts);

        // CEFR progression rates across all students.
        $result->cefr_progression = self::compute_cefr_progression_rates();

        // Overall KPIs.
        $result->kpis = self::compute_kpis($result->cohort_comparison);

        // Transcripts issued.
        $result->transcripts_issued = self::compute_transcripts_by_period($fromyear, $toyear);

        return $result;
    }

    /**
     * Compute student enrollment counts by year.
     *
     * @param int $fromyear
     * @param int $toyear
     * @return array
     */
    public static function compute_yearly_enrollment(int $fromyear, int $toyear): array {
        global $DB;

        [$usersql, $userparams] = school_scope::user_in_sql('a.userid', 'iay');
        [$cohortsql, $cohortparams] = school_scope::cohort_in_sql('cm.cohortid', 'iam');
        $usersql = $usersql === '' ? '' : " AND {$usersql}";
        $cohortsql = $cohortsql === '' ? '' : " AND {$cohortsql}";

        $years = [];
        for ($y = $fromyear; $y <= $toyear; $y++) {
            $start = mktime(0, 0, 0, 1, 1, $y);
            $end = mktime(0, 0, 0, 1, 1, $y + 1);

            // Count users who had attendance records in this year.
            $studentcount = 0;
            if (class_exists('\mod_mhattendance\api')) {
                $studentcount = $DB->count_records_sql(
                    "SELECT COUNT(DISTINCT a.userid)
                       FROM {mhattendance_records} a
                      WHERE a.sessdate >= :start AND a.sessdate < :end{$usersql}",
                    ['start' => $start, 'end' => $end] + $userparams
                );
            }

            // Count cohort members created this year as fallback.
            $cohortcount = $DB->count_records_sql(
                "SELECT COUNT(DISTINCT cm.userid)
                   FROM {cohort_members} cm
                   JOIN {cohort} c ON c.id = cm.cohortid
                  WHERE cm.timeadded >= :start AND cm.timeadded < :end{$cohortsql}",
                ['start' => $start, 'end' => $end] + $cohortparams
            );

            $years[] = [
                'year' => $y,
                'active_students' => max($studentcount, $cohortcount),
                'cohort_members' => $cohortcount,
            ];
        }

        return $years;
    }

    /**
     * Compute comparison metrics per cohort.
     *
     * @param array $cohorts
     * @return array
     */
    public static function compute_cohort_comparison(array $cohorts): array {
        global $DB;

        $rows = [];

        foreach ($cohorts as $cohort) {
            $members = student_status::active_cohort_members((int) $cohort->id);

            if (empty($members)) {
                continue;
            }

            $row = new \stdClass();
            $row->cohort_name = $cohort->name;
            $row->cohort_id = $cohort->id;
            $row->student_count = count($members);

            $attvalues = [];
            $gradevalues = [];
            $behvalues = [];

            foreach ($members as $userid) {
                $data = data_collector::collect_student_data($userid, student_status::current_course_ids($userid));
                if (empty($data['student'])) {
                    continue;
                }

                $hub = $data['hub'] ?? null;
                if ($hub && isset($hub->attendance) && $hub->attendance->total_sessions > 0) {
                    $attvalues[] = $hub->attendance->attendance_pct;
                }
                if ($hub && isset($hub->behavior)) {
                    $behvalues[] = $hub->behavior->behavior_score;
                }

                $grades = [];
                foreach ($data['academic_courses'] ?? [] as $c) {
                    if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
                        $grades[] = $c->grades->course_total->pct;
                    }
                }
                if (!empty($grades)) {
                    $gradevalues[] = array_sum($grades) / count($grades);
                }
                // Current-CEFR based progression tracking removed - the
                // current CEFR reading was inaccurate and has been
                // deprecated platform-wide. See local_meetinghouse_transcript v1.3.19.
            }

            $row->avg_attendance = !empty($attvalues)
                ? round(array_sum($attvalues) / count($attvalues), 1) : null;
            $row->avg_grade = !empty($gradevalues)
                ? round(array_sum($gradevalues) / count($gradevalues), 1) : null;
            $row->avg_behavior = !empty($behvalues)
                ? round(array_sum($behvalues) / count($behvalues), 1) : null;
            $row->progression_count = null;
            $row->progression_pct = null;

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Compute CEFR progression rates across all students.
     *
     * Returns: for each starting level, how many students ended at each level.
     */
    public static function compute_cefr_progression_rates(): array {
        // CEFR progression relied on current CEFR readings from CAT,
        // which have been deprecated as inaccurate (v1.3.19). Return
        // an empty matrix so any legacy caller rendering the
        // progression table gracefully shows no data.
        $levels = ['Pre-A1', 'A1', 'A2', 'B1', 'B2', 'C1'];
        $matrix = [];
        foreach ($levels as $from) {
            $matrix[$from] = array_fill_keys($levels, 0);
            $matrix[$from]['total'] = 0;
        }
        $totals = ['total' => 0, 'progressed' => 0, 'maintained' => 0, 'declined' => 0];
        return ['levels' => $levels, 'matrix' => $matrix, 'totals' => $totals];
    }

    /**
     * Compute overall KPIs from cohort comparison data.
     *
     * @param array $cohortcomparison
     * @return object
     */
    public static function compute_kpis(array $cohortcomparison): object {
        $kpis = new \stdClass();

        $totalstudents = 0;
        $totalatt = [];
        $totalgrade = [];

        foreach ($cohortcomparison as $row) {
            $totalstudents += $row->student_count;
            if ($row->avg_attendance !== null) {
                $totalatt[] = $row->avg_attendance;
            }
            if ($row->avg_grade !== null) {
                $totalgrade[] = $row->avg_grade;
            }
        }

        $kpis->total_students_served = $totalstudents;
        $kpis->total_cohorts = count($cohortcomparison);
        $kpis->overall_avg_attendance = !empty($totalatt)
            ? round(array_sum($totalatt) / count($totalatt), 1) : null;
        $kpis->overall_avg_grade = !empty($totalgrade)
            ? round(array_sum($totalgrade) / count($totalgrade), 1) : null;
        // The overall_progression_pct figure is removed: current CEFR is deprecated
        // as inaccurate. See local_meetinghouse_transcript v1.3.19.
        $kpis->overall_progression_pct = null;

        return $kpis;
    }

    /**
     * Count transcripts issued by year/quarter.
     *
     * @param int $fromyear
     * @param int $toyear
     * @return array
     */
    public static function compute_transcripts_by_period(int $fromyear, int $toyear): array {
        global $DB;

        [$issuesql, $issueparams] = school_scope::user_in_sql('i.studentid', 'iai');
        $issuesql = $issuesql === '' ? '' : " AND {$issuesql}";

        $periods = [];
        for ($y = $fromyear; $y <= $toyear; $y++) {
            for ($q = 1; $q <= 4; $q++) {
                $startmonth = (($q - 1) * 3) + 1;
                $start = mktime(0, 0, 0, $startmonth, 1, $y);
                $end = mktime(0, 0, 0, $startmonth + 3, 1, $y);

                $count = $DB->count_records_sql(
                    "SELECT COUNT(*) FROM {local_meetinghouse_transcript_issues} i
                      WHERE i.timecreated >= :start AND i.timecreated < :end{$issuesql}",
                    ['start' => $start, 'end' => $end] + $issueparams
                );

                $periods[] = [
                    'label' => get_string(
                        'quarter_label',
                        'local_meetinghouse_transcript',
                        (object) ['quarter' => $q, 'year' => $y]
                    ),
                    'count' => (int) $count,
                    'year' => $y,
                    'quarter' => $q,
                ];
            }
        }

        return $periods;
    }
}
