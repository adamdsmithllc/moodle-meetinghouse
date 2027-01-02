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
 * Cohort-level analytics engine.
 *
 * Computes aggregate metrics across all students in a cohort for
 * dashboards, client portals, and institutional reporting. Reuses
 * the data_collector for per-student data, then aggregates.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class cohort_analytics {
    /**
     * Get full cohort dashboard data.
     *
     * @param int $cohortid Moodle cohort ID.
     * @param array $courseids Optional course filter.
     * @return object Dashboard data with summary, students, trends, distributions.
     */
    public static function get_dashboard_data(int $cohortid, array $courseids = []): object {
        global $DB;

        $result = new \stdClass();
        $result->cohort = $DB->get_record('cohort', ['id' => $cohortid]);

        // Collect per-student data. A student who has left counts on neither the
        // head count nor the averages.
        $members = student_status::active_cohort_members($cohortid);
        $result->member_count = count($members);
        $students = [];
        foreach ($members as $userid) {
            $data = data_collector::collect_student_data(
                $userid,
                $courseids ?: student_status::current_course_ids($userid)
            );
            if (!empty($data['student'])) {
                $students[] = $data;
            }
        }

        $result->students = $students;
        $result->summary = self::compute_summary($students);
        $result->attendance_trend = self::compute_attendance_trend($cohortid, $courseids);
        $result->grade_distribution = self::compute_grade_distribution($students);
        $result->cefr_distribution = self::compute_cefr_distribution($students);
        $result->at_risk = self::identify_at_risk($students);
        $result->student_table = self::build_student_table($students);

        return $result;
    }

    /**
     * Get client portal data (aggregate only, no individual student details).
     *
     * @param int $cohortid
     * @param array $courseids
     * @return object Aggregate metrics safe for external viewing.
     */
    public static function get_portal_data(int $cohortid, array $courseids = []): object {
        $full = self::get_dashboard_data($cohortid, $courseids);

        // Strip individual student data for external view.
        $portal = new \stdClass();
        $portal->cohort = $full->cohort;
        $portal->member_count = $full->member_count;
        $portal->summary = $full->summary;
        $portal->attendance_trend = $full->attendance_trend;
        $portal->grade_distribution = $full->grade_distribution;
        $portal->cefr_distribution = $full->cefr_distribution;
        $portal->at_risk_count = count($full->at_risk);

        return $portal;
    }

    /**
     * Compute summary statistics across all students.
     *
     * @param array $students
     * @return object
     */
    public static function compute_summary(array $students): object {
        $s = new \stdClass();
        $s->total = count($students);
        $s->attendance_values = [];
        $s->grade_values = [];
        $s->behavior_values = [];

        foreach ($students as $data) {
            $hub = $data['hub'] ?? null;

            // Attendance.
            if ($hub && isset($hub->attendance) && $hub->attendance->total_sessions > 0) {
                $s->attendance_values[] = $hub->attendance->attendance_pct;
            }

            // Behavior.
            if ($hub && isset($hub->behavior)) {
                $s->behavior_values[] = $hub->behavior->behavior_score;
            }

            // Academic grade average.
            $avg = self::student_average($data);
            if ($avg !== null) {
                $s->grade_values[] = round($avg, 1);
            }
        }

        // Compute averages, min, max.
        $s->avg_attendance = !empty($s->attendance_values)
            ? round(array_sum($s->attendance_values) / count($s->attendance_values), 1) : null;
        $s->min_attendance = !empty($s->attendance_values) ? min($s->attendance_values) : null;
        $s->max_attendance = !empty($s->attendance_values) ? max($s->attendance_values) : null;

        $s->avg_grade = !empty($s->grade_values)
            ? round(array_sum($s->grade_values) / count($s->grade_values), 1) : null;
        $s->min_grade = !empty($s->grade_values) ? min($s->grade_values) : null;
        $s->max_grade = !empty($s->grade_values) ? max($s->grade_values) : null;

        $s->avg_behavior = !empty($s->behavior_values)
            ? round(array_sum($s->behavior_values) / count($s->behavior_values), 1) : null;

        return $s;
    }

    /**
     * A student's grade figure as the transcript decides it: the released scheme total when there is one,
     * else the average of their course totals.
     *
     * @param array $data One student from data_collector::collect_student_data().
     * @return float|null
     */
    private static function student_average(array $data): ?float {
        $scheme = $data['exam_scheme_total'] ?? null;
        if ($scheme && $scheme->total !== null) {
            return (float) $scheme->total;
        }
        $grades = [];
        foreach ($data['academic_courses'] ?? [] as $c) {
            if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
                $grades[] = $c->grades->course_total->pct;
            }
        }
        return $grades ? array_sum($grades) / count($grades) : null;
    }

    /**
     * Compute daily attendance trend for the cohort.
     *
     * Returns an array of [date, attendance_pct, absent_count, total_students]
     * for each day attendance was taken.
     *
     * @param int $cohortid
     * @param array $courseids
     * @return array
     */
    public static function compute_attendance_trend(int $cohortid, array $courseids = []): array {
        global $DB;

        if (!class_exists('\mod_mhattendance\api')) {
            return [];
        }

        // Find mhattendance instances in relevant courses.
        $members = student_status::active_cohort_members($cohortid);
        if (empty($members)) {
            return [];
        }

        // Get all hub course IDs (courses with mhattendance).
        $hubcourses = [];
        $allcourses = empty($courseids) ? self::get_cohort_courses($cohortid) : $courseids;
        foreach ($allcourses as $cid) {
            if (data_collector::course_has_module($cid, 'mhattendance')) {
                $hubcourses[] = $cid;
            }
        }

        if (empty($hubcourses)) {
            return [];
        }

        // Get all attendance records grouped by date.
        [$coursesql, $courseparams] = $DB->get_in_or_equal($hubcourses, SQL_PARAMS_NAMED, 'c');
        [$usersql, $userparams] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED, 'u');

        // A recordset, because no one column is unique per date and status and get_records_sql
        // would keep one status per day.
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $records = $DB->get_recordset_sql(
            "SELECT a.sessdate, a.status, COUNT(*) AS cnt
               FROM {mhattendance_records} a
               JOIN {mhattendance} ca ON ca.id = a.instanceid
              WHERE ca.course {$coursesql}
                AND a.userid {$usersql}
                AND $notholiday
           GROUP BY a.sessdate, a.status
           ORDER BY a.sessdate ASC",
            array_merge($courseparams, $userparams)
        );

        // Aggregate by date.
        $bydate = [];
        foreach ($records as $r) {
            $date = (int) $r->sessdate;
            if (!isset($bydate[$date])) {
                $bydate[$date] = ['present' => 0, 'absent' => 0, 'late' => 0, 'excused' => 0, 'total' => 0];
            }
            $bydate[$date]['total'] += (int) $r->cnt;
            switch ($r->status) {
                case 'P':
                    $bydate[$date]['present'] += (int) $r->cnt;
                    break;
                case 'A':
                    $bydate[$date]['absent'] += (int) $r->cnt;
                    break;
                case 'L':
                    $bydate[$date]['late'] += (int) $r->cnt;
                    break;
                case 'E':
                    $bydate[$date]['excused'] += (int) $r->cnt;
                    break;
            }
        }
        $records->close();

        $trend = [];
        foreach ($bydate as $date => $counts) {
            $countable = $counts['total'] - $counts['excused'];
            $lost = $counts['absent'] + $counts['late'] * \mod_mhattendance\api::LATE_WEIGHT;
            $pct = $countable > 0 ? round((($countable - $lost) / $countable) * 100, 1) : 100;
            $trend[] = [
                'date' => $date,
                'date_formatted' => userdate($date, '%d %b'),
                'attendance_pct' => $pct,
                'absent_count' => $counts['absent'],
                'total_records' => $counts['total'],
            ];
        }

        return $trend;
    }

    /**
     * Compute grade distribution (buckets of 10%).
     *
     * @param array $students
     * @return array
     */
    public static function compute_grade_distribution(array $students): array {
        $buckets = [];
        for ($i = 0; $i <= 100; $i += 10) {
            $label = ($i === 100) ? '100' : "{$i}-" . ($i + 9);
            $buckets[$label] = 0;
        }

        foreach ($students as $data) {
            $avg = self::student_average($data);
            if ($avg !== null) {
                $bucket = min(100, (int) floor($avg / 10) * 10);
                $label = ($bucket === 100) ? '100' : "{$bucket}-" . ($bucket + 9);
                $buckets[$label]++;
            }
        }

        return $buckets;
    }

    /**
     * Compute CEFR level distribution (initial vs current).
     *
     * @param array $students
     * @return array
     */
    public static function compute_cefr_distribution(array $students): array {
        $levels = \local_meetinghouse_core\cefr_mapper::band_order();
        $initial = array_fill_keys($levels, 0);
        $current = array_fill_keys($levels, 0);

        foreach ($students as $data) {
            $userid = $data['student']->userid;

            $init = data_collector::get_initial_placement($userid);
            if ($init) {
                $level = $init->cefr_computed ?? $init->cefrlevel ?? null;
                if ($level && isset($initial[$level])) {
                    $initial[$level]++;
                }
            }

            $curr = data_collector::get_current_placement($userid);
            if ($curr) {
                $level = $curr->cefr_computed ?? $curr->cefrlevel ?? null;
                if ($level && isset($current[$level])) {
                    $current[$level]++;
                }
            }
        }

        return ['initial' => $initial, 'current' => $current, 'levels' => $levels];
    }

    /**
     * Identify at-risk students based on thresholds.
     *
     * @param array $students
     * @return array
     */
    public static function identify_at_risk(array $students): array {
        $atrisk = [];

        $attthreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_attendance') ?: 80);
        $gradethreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_grade') ?: 60);
        $behaviorthreshold = (float) (get_config('local_meetinghouse_transcript', 'risk_behavior') ?: 90);

        foreach ($students as $data) {
            $reasons = [];
            $hub = $data['hub'] ?? null;

            if ($hub && isset($hub->attendance) && $hub->attendance->total_sessions > 5) {
                if ($hub->attendance->attendance_pct < $attthreshold) {
                    $reasons[] = 'low_attendance';
                }
            }

            if ($hub && isset($hub->behavior) && $hub->behavior->behavior_score < $behaviorthreshold) {
                $reasons[] = 'behavior_issues';
            }

            $avg = self::student_average($data);
            if ($avg !== null && $avg < $gradethreshold) {
                $reasons[] = 'low_grades';
            }

            if (!empty($reasons)) {
                $atrisk[] = [
                    'student' => $data['student'],
                    'reasons' => $reasons,
                    'attendance' => $hub->attendance->attendance_pct ?? null,
                    'behavior' => $hub->behavior->behavior_score ?? null,
                    'avg_grade' => $avg !== null ? round($avg, 1) : null,
                ];
            }
        }

        // Sort by number of risk factors descending.
        usort($atrisk, fn($a, $b) => count($b['reasons']) <=> count($a['reasons']));

        return $atrisk;
    }

    /**
     * Build a sortable student roster table with key metrics.
     *
     * @param array $students
     * @return array
     */
    public static function build_student_table(array $students): array {
        $rows = [];

        foreach ($students as $data) {
            $student = $data['student'];
            $hub = $data['hub'] ?? null;

            $attpct = ($hub && isset($hub->attendance)) ? $hub->attendance->attendance_pct : null;
            $behscore = ($hub && isset($hub->behavior)) ? $hub->behavior->behavior_score : null;
            $behincidents = ($hub && isset($hub->behavior)) ? $hub->behavior->incident_count : 0;

            $avg = self::student_average($data);
            $avggrade = $avg !== null ? round($avg, 1) : null;

            $initial = data_collector::get_initial_placement($student->userid);

            $rows[] = [
                'userid' => $student->userid,
                'name' => $student->name_en,
                'native_name' => $student->native_name,
                'attendance_pct' => $attpct,
                'avg_grade' => $avggrade,
                'behavior_score' => $behscore,
                'behavior_incidents' => $behincidents,
                'initial_cefr' => $initial ? ($initial->cefr_computed ?? $initial->cefrlevel ?? '-') : '-',
            ];
        }

        // Sort by name.
        usort($rows, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Get comprehensive cohort report data organized by course and group.
     *
     * Returns all courses where cohort members are enrolled, with
     * groups within each course, and per-student metrics within each group.
     *
     * @param int $cohortid Moodle cohort ID.
     * @return object Report data with courses, groups, students, and summary.
     */
    public static function get_cohort_report_data(int $cohortid): object {
        global $DB;

        $result = new \stdClass();
        $result->cohort = $DB->get_record('cohort', ['id' => $cohortid]);

        // A student who has left counts on neither the head count nor the rows.
        $members = student_status::active_cohort_members($cohortid);
        $result->member_count = count($members);
        if (empty($members)) {
            $result->courses = [];
            $result->summary = self::compute_summary([]);
            return $result;
        }

        // Get all courses where cohort members are enrolled.
        [$insql, $params] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED);
        $courseids = $DB->get_fieldset_sql(
            "SELECT DISTINCT e.courseid
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql}",
            $params
        );

        // Collect per-student data once (keyed by userid).
        $studentdata = [];
        foreach ($members as $userid) {
            // The student's own courses, the finished ones too, since each one has its row. With the whole
            // cohort's courses, attendance was read from the first of them, which may be another class's.
            $data = data_collector::collect_student_data($userid, data_collector::get_enrolled_course_ids($userid));
            if (!empty($data['student'])) {
                $studentdata[$userid] = $data;
            }
        }

        $courses = [];
        foreach ($courseids as $cid) {
            $course = $DB->get_record('course', ['id' => $cid]);
            if (!$course || $course->id == SITEID) {
                continue;
            }

            // Determine course type.
            $hasattendance = data_collector::course_has_module($cid, 'mhattendance');
            $hascatquiz = data_collector::course_has_module($cid, 'mhcat');
            if ($hascatquiz && !$hasattendance) {
                $type = 'placement';
            } else if ($hasattendance) {
                $type = 'hub';
            } else {
                $type = 'academic';
            }

            // Get groups in this course that contain cohort members. Those of a transcript course list
            // the classes a second time: the course is one row, for the whole program.
            $recordgroups = transcript_course::record_groups((int) $cid);
            $allgroups = array_diff_key(groups_get_all_groups($cid), $recordgroups);
            $coursegroups = [];
            $ungrouped = [];

            // Track which members are in at least one group.
            $groupeduserids = [];

            foreach ($allgroups as $group) {
                $gmembers = groups_get_members($group->id, 'u.id');
                $groupcohortmembers = array_intersect(
                    array_map(fn($m) => $m->id, $gmembers),
                    $members
                );

                if (empty($groupcohortmembers)) {
                    continue;
                }

                $groupeduserids = array_merge($groupeduserids, $groupcohortmembers);

                $groupstudents = [];
                foreach ($groupcohortmembers as $uid) {
                    $groupstudents[] = self::build_report_student_row($uid, $cid, $type, $studentdata);
                }

                // Sort by name.
                usort($groupstudents, fn($a, $b) => strcasecmp($a['name'], $b['name']));

                // Group-level aggregates.
                $attvals = array_filter(array_column($groupstudents, 'attendance_pct'), fn($v) => $v !== null);
                $gradevals = array_filter(array_column($groupstudents, 'avg_grade'), fn($v) => $v !== null);

                $coursegroups[] = [
                    'id' => $group->id,
                    'name' => $group->name,
                    'member_count' => count($groupcohortmembers),
                    'avg_attendance' => !empty($attvals) ? round(array_sum($attvals) / count($attvals), 1) : null,
                    'avg_grade' => !empty($gradevals) ? round(array_sum($gradevals) / count($gradevals), 1) : null,
                    'students' => $groupstudents,
                ];
            }

            // Ungrouped cohort members in this course.
            $groupeduserids = array_unique($groupeduserids);
            $enrolledmembers = [];
            foreach ($members as $uid) {
                $coursecontext = \context_course::instance($cid, IGNORE_MISSING);
                if ($coursecontext && is_enrolled($coursecontext, $uid)) {
                    $enrolledmembers[] = $uid;
                }
            }
            $ungroupedids = array_diff($enrolledmembers, $groupeduserids);

            if (!empty($ungroupedids)) {
                $ugstudents = [];
                foreach ($ungroupedids as $uid) {
                    $ugstudents[] = self::build_report_student_row($uid, $cid, $type, $studentdata);
                }
                usort($ugstudents, fn($a, $b) => strcasecmp($a['name'], $b['name']));

                $attvals = array_filter(array_column($ugstudents, 'attendance_pct'), fn($v) => $v !== null);
                $gradevals = array_filter(array_column($ugstudents, 'avg_grade'), fn($v) => $v !== null);

                $coursegroups[] = [
                    'id' => 0,
                    'name' => get_string($recordgroups ? 'tcourse_wholeprogram' : 'ungrouped', 'local_meetinghouse_transcript'),
                    'member_count' => count($ungroupedids),
                    'avg_attendance' => !empty($attvals) ? round(array_sum($attvals) / count($attvals), 1) : null,
                    'avg_grade' => !empty($gradevals) ? round(array_sum($gradevals) / count($gradevals), 1) : null,
                    'students' => $ugstudents,
                ];
            }

            // Skip courses where no cohort members are actually enrolled.
            if (empty($coursegroups)) {
                continue;
            }

            $courses[] = [
                'id' => $course->id,
                'fullname' => format_string($course->fullname),
                'shortname' => format_string($course->shortname),
                'type' => $type,
                'type_label' => get_string('coursetype_' . $type, 'local_meetinghouse_transcript'),
                'groups' => $coursegroups,
                'enrolled_count' => count($enrolledmembers),
            ];
        }

        // Sort: hub first, then academic, then placement.
        $typeorder = ['hub' => 0, 'academic' => 1, 'placement' => 2];
        usort($courses, function ($a, $b) use ($typeorder) {
            $ta = $typeorder[$a['type']] ?? 9;
            $tb = $typeorder[$b['type']] ?? 9;
            return $ta <=> $tb ?: strcasecmp($a['fullname'], $b['fullname']);
        });

        $result->courses = $courses;
        $result->summary = self::compute_summary($studentdata);

        return $result;
    }

    /**
     * Build a single student row for the cohort report.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $type
     * @param array $studentdata
     * @return array
     */
    private static function build_report_student_row(int $userid, int $courseid, string $type, array &$studentdata): array {
        $sdata = $studentdata[$userid] ?? null;
        $student = $sdata['student'] ?? null;

        $row = [
            'userid' => $userid,
            'name' => $student ? $student->name_en
                : get_string('cohortreport_user_fallback', 'local_meetinghouse_transcript', $userid),
            'native_name' => $student->native_name ?? '',
            'attendance_pct' => null,
            'avg_grade' => null,
            'behavior_score' => null,
            'behavior_incidents' => 0,
            'initial_cefr' => '-',
        ];

        if (!$sdata) {
            return $row;
        }

        // Attendance & behavior from hub data; the row of a course with a register shows that course's own.
        $hub = $sdata['hub'] ?? null;
        $owncourse = $type === 'hub' || \mod_mhattendance\shared_register::serving_course($courseid);
        if ($hub && $owncourse && (int) $hub->course->id !== $courseid) {
            $hub = (object) [
                'attendance' => data_collector::get_course_attendance($courseid, $userid),
                'behavior' => data_collector::get_course_behavior($courseid, $userid),
            ];
        }
        if ($hub) {
            if (isset($hub->attendance) && $hub->attendance->total_sessions > 0) {
                $row['attendance_pct'] = $hub->attendance->attendance_pct;
            }
            if (isset($hub->behavior)) {
                $row['behavior_score'] = $hub->behavior->behavior_score;
                $row['behavior_incidents'] = $hub->behavior->incident_count;
            }
        }

        // Academic grades - for academic-type courses, show grade for this specific course.
        if ($type === 'academic') {
            foreach ($sdata['academic_courses'] ?? [] as $c) {
                if (isset($c->course) && $c->course->id == $courseid) {
                    if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
                        $row['avg_grade'] = $c->grades->course_total->pct;
                    }
                    break;
                }
            }
        } else {
            // For hub/placement, show overall academic average.
            $avg = self::student_average($sdata);
            if ($avg !== null) {
                $row['avg_grade'] = round($avg, 1);
            }
        }

        // CEFR placement (initial only - current CEFR has been removed
        // as inaccurate; see local_meetinghouse_transcript v1.3.17 / v1.3.19).
        $initial = data_collector::get_initial_placement($userid);
        $row['initial_cefr'] = $initial ? ($initial->cefr_computed ?? $initial->cefrlevel ?? '-') : '-';

        return $row;
    }

    /**
     * Generate CSV data for cohort report export.
     *
     * @param object $reportdata Data from get_cohort_report_data().
     * @return string CSV content.
     */
    public static function export_cohort_report_csv(object $reportdata): string {
        $lines = [];
        $headers = [];
        foreach (
            ['cohortreport_csv_course', 'cohortreport_csv_coursetype', 'cohortreport_csv_group', 'student_name',
                'cohortreport_csv_nativename', 'cohortreport_csv_attendance', 'cohortreport_csv_grade', 'behavior_score',
                'cohortreport_csv_incidents', 'cohortreport_csv_initialcefr'] as $key
        ) {
            $headers[] = get_string($key, 'local_meetinghouse_transcript');
        }
        $lines[] = implode(',', array_map(fn($h) => '"' . str_replace('"', '""', $h) . '"', $headers));

        foreach ($reportdata->courses as $course) {
            foreach ($course['groups'] as $group) {
                foreach ($group['students'] as $student) {
                    $lines[] = implode(',', [
                        '"' . str_replace('"', '""', $course['fullname']) . '"',
                        '"' . $course['type_label'] . '"',
                        '"' . str_replace('"', '""', $group['name']) . '"',
                        '"' . str_replace('"', '""', $student['name']) . '"',
                        '"' . str_replace('"', '""', $student['native_name']) . '"',
                        $student['attendance_pct'] ?? '',
                        $student['avg_grade'] ?? '',
                        $student['behavior_score'] ?? '',
                        $student['behavior_incidents'],
                        '"' . $student['initial_cefr'] . '"',
                    ]);
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Get all course IDs where cohort members are enrolled.
     *
     * @param int $cohortid
     * @return array
     */
    private static function get_cohort_courses(int $cohortid): array {
        global $DB;

        $members = $DB->get_fieldset_select('cohort_members', 'userid', 'cohortid = ?', [$cohortid]);
        if (empty($members)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED);
        $courseids = $DB->get_fieldset_sql(
            "SELECT DISTINCT e.courseid
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql}",
            $params
        );

        return array_map('intval', $courseids);
    }

    /**
     * Lightweight cohort rollup for cross-cohort reports (program outcomes).
     *
     * Returns a single summary object per cohort with the metrics needed for
     * a sortable multi-cohort table, avoiding the full
     * get_cohort_report_data() payload. Fields:
     *  - cohortid, cohortname
     *  - student_count
     *  - start_date, end_date  (min/max from related mhattendance instances)
     *  - avg_attendance, avg_grade, avg_behavior (from compute_summary)
     *  - at_risk_count (from early_warning)
     *  - is_running  (true if any related instance is active today)
     *
     * Still calls collect_student_data per member internally, but exposes
     * only the rolled-up numbers the caller needs.
     *
     * @param int $cohortid
     * @return \stdClass
     */
    public static function compute_cohort_rollup(int $cohortid): \stdClass {
        global $DB;

        $out = new \stdClass();
        $out->cohortid = $cohortid;
        $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
        $out->cohortname = $cohort ? format_string($cohort->name) : '';

        $members = student_status::active_cohort_members($cohortid);
        $out->student_count = count($members);

        // Empty cohort shortcut.
        if (empty($members)) {
            $out->start_date = null;
            $out->end_date = null;
            $out->avg_attendance = null;
            $out->avg_grade = null;
            $out->avg_behavior = null;
            $out->at_risk_count = 0;
            $out->is_running = false;
            return $out;
        }

        // Date range from the cohort's own registers.
        $daterow = null;
        $registerids = self::cohort_register_ids($cohortid);
        if ($registerids) {
            [$insql, $inparams] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED);
            $daterow = $DB->get_record_sql(
                "SELECT MIN(startdate) AS mindate, MAX(enddate) AS maxdate
                   FROM {mhattendance}
                  WHERE id {$insql}",
                $inparams
            );
        }
        $out->start_date = $daterow && $daterow->mindate ? (int) $daterow->mindate : null;
        $out->end_date = $daterow && $daterow->maxdate ? (int) $daterow->maxdate : null;

        $now = time();
        $out->is_running = self::runs_today($registerids) || ($out->start_date && $out->end_date
            && $out->start_date <= $now && $out->end_date >= $now);

        // Summary across students.
        $students = [];
        foreach ($members as $userid) {
            $students[] = data_collector::collect_student_data(
                $userid,
                student_status::current_course_ids($userid)
            );
        }
        $summary = self::compute_summary($students);
        $out->avg_attendance = $summary->avg_attendance;
        $out->avg_grade = $summary->avg_grade;
        $out->avg_behavior = $summary->avg_behavior;

        // At-risk count.
        try {
            $warnings = early_warning::get_cohort_warnings($cohortid);
            $out->at_risk_count = count($warnings);
        } catch (\Throwable $e) {
            $out->at_risk_count = 0;
        }

        return $out;
    }

    /**
     * Lightweight cohort summary - just avg_attendance and avg_grade,
     * computed with direct SQL aggregation. No per-student iteration.
     *
     * Used by the coordinator portal block where the full dashboard
     * pipeline (which calls data_collector::collect_student_data per
     * cohort member) would mean cohorts x students x hundreds-of-queries
     * just to render two numbers on a card.
     *
     * Per-request cache: the same cohortid is hit repeatedly when the
     * portal block re-renders inside the same request, so memoize.
     *
     * @param int $cohortid
     * @return \stdClass {avg_attendance: ?float, avg_grade: ?float}
     */
    public static function get_quick_stats(int $cohortid): \stdClass {
        global $DB;

        static $cache = [];
        if (isset($cache[$cohortid])) {
            return $cache[$cohortid];
        }

        $out = (object) ['avg_attendance' => null, 'avg_grade' => null];

        $members = student_status::active_cohort_members($cohortid);
        if (empty($members)) {
            return $cache[$cohortid] = $out;
        }
        [$uinsql, $uinparams] = $DB->get_in_or_equal(
            $members,
            SQL_PARAMS_NAMED,
            'u'
        );

        // The avg_attendance figure is over recorded sessions, E removed from
        // denominator. One query, aggregate across the cohort.
        $attended = \mod_mhattendance\api::attended_sql('a');
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $row = $DB->get_record_sql(
            "SELECT
                SUM({$attended}) AS attended,
                SUM(CASE WHEN a.status = 'E' THEN 0 ELSE 1 END) AS countable
              FROM {mhattendance_records} a
             WHERE a.userid $uinsql
               AND $notholiday",
            $uinparams
        );
        if ($row && (int) $row->countable > 0) {
            $out->avg_attendance = round(
                ((float) $row->attended / (float) $row->countable) * 100,
                1
            );
        }

        // The avg_grade figure: a released scheme total where a student has one; course-final grades, as percent,
        // for those without.
        $schemetotals = exam_scheme_engine::latest_released_totals($members, $cohortid);
        $values = array_values($schemetotals);
        $others = array_values(array_diff($members, array_keys($schemetotals)));
        if ($others) {
            [$oinsql, $oinparams] = $DB->get_in_or_equal($others, SQL_PARAMS_NAMED, 'o');
            $coursepcts = $DB->get_fieldset_sql(
                "SELECT (gg.finalgrade / gi.grademax) * 100
                   FROM {grade_grades} gg
                   JOIN {grade_items} gi ON gi.id = gg.itemid
                  WHERE gi.itemtype = 'course'
                    AND gi.grademax > 0
                    AND gg.finalgrade IS NOT NULL
                    AND gg.userid $oinsql",
                $oinparams
            );
            $values = array_merge($values, array_map('floatval', $coursepcts));
        }
        if ($values) {
            $out->avg_grade = round(array_sum($values) / count($values), 1);
        }

        return $cache[$cohortid] = $out;
    }

    /**
     * Given a set of cohort ids, return those currently running today.
     * Uses the same date basis as compute_cohort_rollup (start <= now
     * <= end, from the min/max of related mhattendance instances) but
     * as one grouped query with no per-student iteration, so it is cheap
     * enough to filter a report's cohort list on every load.
     *
     * @param array $cohortids
     * @return int[] ids of cohorts running today
     */
    public static function filter_running_cohorts(array $cohortids): array {
        global $DB;
        $now = time();
        $out = [];
        foreach ($cohortids as $cohortid) {
            $registerids = self::cohort_register_ids((int) $cohortid);
            if (!$registerids) {
                continue;
            }
            [$insql, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'r');
            $r = $DB->get_record_sql(
                "SELECT MIN(startdate) AS mindate, MAX(enddate) AS maxdate
                   FROM {mhattendance}
                  WHERE id {$insql}",
                $params
            );
            $start = (int) ($r->mindate ?? 0);
            $end = (int) ($r->maxdate ?? 0);
            if (self::runs_today($registerids) || ($start > 0 && $end > 0 && $start <= $now && $end >= $now)) {
                $out[] = (int) $cohortid;
            }
        }
        return $out;
    }

    /**
     * Whether one of these registers runs today, or a class on it does.
     *
     * The last end date among them does not say it: a register that a class has left is over, and one without an
     * end date runs on.
     *
     * @param int[] $registerids
     * @return bool
     */
    public static function runs_today(array $registerids): bool {
        global $DB;
        if (!$registerids) {
            return false;
        }
        [$in, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'rto');
        [$runningsql, $runningparams] = \mod_mhattendance\shared_register::running_sql(
            'ca',
            \local_meetinghouse_core\schedule_day::today()
        );
        return $DB->record_exists_sql("SELECT 1 FROM {mhattendance} ca WHERE ca.id $in AND $runningsql", $params + $runningparams);
    }

    /**
     * The registers that serve a cohort: a class register whose group holds one
     * of its members, or a whole-course register on a course a member is
     * enrolled in, unless the register names another cohort as its own. On a
     * course two schools share, the other school's registers, class or
     * cohort-wide, are not this cohort's, so they move no date and no count.
     *
     * @param int $cohortid
     * @return int[] mhattendance instance ids
     */
    public static function cohort_register_ids(int $cohortid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT ca.id
               FROM {mhattendance} ca
               JOIN {enrol} e ON e.courseid = ca.course
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
               JOIN {cohort_members} cm ON cm.userid = ue.userid AND cm.cohortid = :cid
              WHERE (ca.groupid = 0 AND (ca.cohortid IS NULL OR ca.cohortid = 0 OR ca.cohortid = :cid2))
                 OR EXISTS (SELECT 1
                              FROM {groups_members} gm
                             WHERE gm.groupid = ca.groupid AND gm.userid = cm.userid)",
            ['cid' => $cohortid, 'cid2' => $cohortid]
        ));
    }

    /**
     * Map of [userid => class group name] for a cohort. The cohort's transcript
     * course has each student in the group of the class they are in now; for those it
     * does not place, and a cohort without one, it is the first group of a course with a
     * register. Students in no group are omitted.
     *
     * @param int $cohortid
     * @return array userid => group name
     */
    public static function get_member_group_map(int $cohortid): array {
        global $DB;
        $members = $DB->get_fieldset_select(
            'cohort_members',
            'userid',
            'cohortid = ?',
            [$cohortid]
        );
        if (empty($members)) {
            return [];
        }
        $memberset = array_flip(array_map('intval', $members));
        [$insql, $params] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED);
        $courseids = $DB->get_fieldset_sql(
            "SELECT DISTINCT e.courseid
               FROM {enrol} e
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid {$insql}",
            $params
        );
        $out = [];
        $own = transcript_course::id_for_cohort($cohortid);
        $courseids = array_unique(array_merge($own ? [$own] : [], array_map('intval', $courseids)));
        foreach ($courseids as $cid) {
            if (!data_collector::course_has_module($cid, 'mhattendance')) {
                continue;
            }
            $groups = groups_get_all_groups($cid);
            if ($cid !== $own) {
                $groups = array_diff_key($groups, transcript_course::record_groups($cid));
            }
            foreach ($groups as $g) {
                foreach (groups_get_members($g->id, 'u.id') as $m) {
                    $uid = (int) $m->id;
                    if (isset($memberset[$uid]) && !isset($out[$uid])) {
                        $out[$uid] = format_string($g->name);
                    }
                }
            }
        }
        return $out;
    }
}
