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
 * Builds the dataset behind the client report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\cefr_mapper;

/**
 * Bulk data collector for the client report.
 *
 * One static entry point: ::collect($clientid, $cohortids) returns a struct
 * with everything the PDF renderer needs. No per-row DB calls happen inside
 * the renderer.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class client_report_data {
    /**
     * Build the full report dataset.
     *
     * @param int   $clientid  local_meetinghouse_hub_clients.id, 0 for a cohort only caller
     * @param int[] $cohortids cohort.id values to include
     * @return \stdClass
     */
    public static function collect(int $clientid, array $cohortids): \stdClass {
        global $DB;

        $out = new \stdClass();
        $out->generated = time();

        // 1. Client (with branding fallback to local_meetinghouse_transcript_tenants).
        $out->client = self::load_client($clientid);

        // 2. Cohorts.
        [$cin, $cparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'co');
        $cohorts = $DB->get_records_sql(
            "SELECT c.id, c.name, c.idnumber, c.description
               FROM {cohort} c
              WHERE c.id $cin
           ORDER BY c.name ASC",
            $cparams
        );
        $out->cohorts = $cohorts;

        // 3. Users in those cohorts with profile fields joined.
        $users = self::load_users($cohortids);
        $userids = array_keys($users);

        // 4. Placement per user, bulk: the entry sitting and, when there was a later one, the end level.
        $placement = self::load_placement($userids);
        foreach ($users as $u) {
            $u->placement = $placement[$u->id]->entry ?? null;
            $u->placement_end = $placement[$u->id]->end ?? null;
        }

        // 5. Classes (= scheme-bound groups).
        $classes = self::load_classes($cohortids);

        $courseids = array_values(array_unique(array_map(
            fn($g) => (int)$g->courseid,
            (array)$classes
        )));

        // 5b. Active-dismissals map [userid][cohortid] => true.
        $dismissed = dismissal_engine::active_map($cohortids);
        // Resolve which cohort each user belongs to so we can check
        // dismissals per (user, cohort) inside the membership loop.
        [$cin2, $cparams2] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'co');
        $cm = $DB->get_records_sql(
            "SELECT id, cohortid, userid
               FROM {cohort_members}
              WHERE cohortid $cin2",
            $cparams2
        );
        $usercohorts = [];
        foreach ($cm as $r) {
            $usercohorts[(int)$r->userid][] = (int)$r->cohortid;
        }

        // 6. Exam totals per (user, course). Note this is still keyed by
        // courseid because grades are attributed to (user, course) -
        // and within one group only its scheme's exams will appear.
        $examtotals = self::load_exam_totals($userids, $courseids, $cohortids);

        // 7. Attendance + behavior per (user, course).
        $attbeh = self::load_attendance_behavior($userids, $courseids, $classes);

        // 8. Re-deployed map [userid][courseid] => true.
        $redeployed = self::load_redeployed($userids, $courseids);

        // 9. Group students under their CLASSES (= groups).
        foreach ($classes as $class) {
            $class->students = [];
            $class->teachers = self::load_course_teachers((int)$class->courseid);
        }

        if (!empty($userids) && !empty($classes)) {
            $groupids = array_keys($classes);
            [$gin, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
            [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $params = array_merge($gparams, $uparams);

            // Each row pairs a student with the class they sit in.
            $memberships = $DB->get_records_sql(
                "SELECT gm.id, gm.groupid, gm.userid
                   FROM {groups_members} gm
                  WHERE gm.groupid $gin
                    AND gm.userid $uin",
                $params
            );
            foreach ($memberships as $m) {
                $class = $classes[$m->groupid] ?? null;
                if (!$class || !isset($users[$m->userid])) {
                    continue;
                }
                $courseid = (int)$class->courseid;
                $user = clone $users[$m->userid];
                $user->examtotal  = $examtotals["{$m->userid}-{$courseid}"] ?? null;
                $user->attbeh     = $attbeh["{$m->userid}-{$courseid}"] ?? null;
                $user->redeployed = !empty($redeployed[$m->userid][$courseid]);

                // Dismissed: any active dismissal row for this user in
                // any of the report's cohorts.
                $user->dismissed = false;
                foreach ($usercohorts[$m->userid] ?? [] as $cid) {
                    if (!empty($dismissed[$m->userid][$cid])) {
                        $user->dismissed = true;
                        break;
                    }
                }

                // Per-student fail stats: total fails (exams below
                // 60%) and longest consecutive-fail streak across the
                // exams in the scheme (in sortorder). Drives the
                // dashboard At-Risk / To-Dismiss sections.
                $user->fail_total  = 0;
                $user->fail_streak = 0;
                if ($user->examtotal && !empty($user->examtotal->exams)) {
                    $streak = 0;
                    foreach ($user->examtotal->exams as $ex) {
                        if ($ex->percent === null) {
                            continue;
                        }
                        if ($ex->percent < 60.0) {
                            $user->fail_total++;
                            $streak++;
                            if ($streak > $user->fail_streak) {
                                $user->fail_streak = $streak;
                            }
                        } else {
                            $streak = 0;
                        }
                    }
                }

                // Final grade and pass/fail. Computed from the weighted
                // total stored on examtotal->percent (which is itself
                // sum(score/max x weight) across the scheme's exams).
                // Used only by the summative report; the formative
                // renderer ignores these to avoid misleading "all
                // failed" labels on incomplete partial-program data.
                $user->final_grade = null;
                $user->passed      = null;
                if ($user->examtotal && $user->examtotal->percent !== null) {
                    $user->final_grade = (float)$user->examtotal->percent;
                    $user->passed      = $user->final_grade >= 60.0;
                }

                $class->students[$m->userid] = $user;
            }
        }

        // Sort students by firstname, lastname inside each class.
        foreach ($classes as $class) {
            uasort($class->students, function ($a, $b) {
                $cmp = strcasecmp($a->firstname ?? '', $b->firstname ?? '');
                return $cmp !== 0 ? $cmp : strcasecmp($a->lastname ?? '', $b->lastname ?? '');
            });
        }

        // Drop empty classes (no students from this cohort selection).
        $classes = array_filter($classes, function ($c) {
            return !empty($c->students);
        });

        // A mark stands under its own exam, also when the student missed an earlier one.
        self::place_exams($classes);

        // Sort classes alphabetically by group name (e.g. L1-Evening, L1-Morning).
        uasort($classes, function ($a, $b) {
            return strcasecmp($a->name, $b->name);
        });
        $out->classes = array_values($classes);

        // 9b. Teachers' ratings, and what the office wrote.
        self::add_ratings($out, $cohortids);

        // 10. Stats and aggregates.
        $out->users = $users;
        $out->stats = self::compute_stats($users, $out->classes, $out->cohorts);
        $out->users_by_cohort = self::group_users_by_cohort($users, $cohortids);

        // 11. Promotion / move history for these students within these
        // classes (= scheme groups). Same source as the History tab
        // on /local/meetinghouse_transcript/groups.php?tab=history.
        $groupids = !empty($out->classes)
            ? array_map(fn($c) => (int)$c->id, $out->classes)
            : [];
        $out->moves = self::load_moves($userids, $groupids);

        return $out;
    }

    // Client / branding.

    /**
     * The client record with its branding, or a neutral stub.
     *
     * @param int $clientid
     * @return \stdClass
     */
    private static function load_client(int $clientid): \stdClass {
        global $DB;
        // The dismissals page collects by cohort alone and passes no client.
        // There is nothing to brand against, and the hub that owns the client
        // table may not be installed, so answer a neutral stub with the same
        // fallback colors used below instead of reading a row that cannot exist.
        if ($clientid <= 0 || !$DB->get_manager()->table_exists('local_meetinghouse_hub_clients')) {
            return (object)[
                'id' => 0, 'name' => '', 'shortname' => '', 'logo' => '',
                'headercolor' => '#061c71', 'accentcolor' => '#2a3f8f', 'footertext' => '',
            ];
        }
        $client = $DB->get_record('local_meetinghouse_hub_clients', ['id' => $clientid], '*', MUST_EXIST);

        // The client's branch names its school; a client whose branch predates
        // that link is matched to a school by shortname, then name.
        $tenant = null;
        if (school_scope::hub_has_owner()) {
            $tenant = $DB->get_record_sql(
                "SELECT t.*
                   FROM {local_meetinghouse_hub_branches} b
                   JOIN {local_meetinghouse_transcript_tenants} t ON t.id = b.tenantid
                  WHERE b.id = :bid",
                ['bid' => $client->branchid]
            ) ?: null;
        }
        if (!$tenant && !empty($client->shortname)) {
            $tenant = $DB->get_record('local_meetinghouse_transcript_tenants', ['shortname' => $client->shortname]);
        }
        if (!$tenant && !empty($client->name)) {
            $tenant = $DB->get_record('local_meetinghouse_transcript_tenants', ['name' => $client->name]);
        }
        $client->logo        = $tenant->logo ?? '';
        $client->headercolor = $tenant->headercolor ?? '#061c71';
        $client->accentcolor = $tenant->accentcolor ?? '#2a3f8f';
        $client->footertext  = $tenant->footertext ?? '';
        return $client;
    }

    // Users.

    /**
     * Load users in the given cohorts, joining the id_number and native_name
     * custom profile fields in one shot.
     *
     * @param array $cohortids
     * @return array
     */
    private static function load_users(array $cohortids): array {
        global $DB;
        if (empty($cohortids)) {
            return [];
        }
        [$cin, $cparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'co');
        $sql = "SELECT u.id, u.firstname, u.lastname, u.email, u.idnumber,
                       MAX(CASE WHEN f.shortname = 'id_number'   THEN d.data END) AS national_id,
                       MAX(CASE WHEN f.shortname = 'native_name' THEN d.data END) AS native_name
                  FROM {user} u
                  JOIN {cohort_members} cm ON cm.userid = u.id
             LEFT JOIN {user_info_data}  d ON d.userid = u.id
             LEFT JOIN {user_info_field} f ON f.id = d.fieldid
                       AND f.shortname IN ('id_number', 'native_name')
                 WHERE cm.cohortid $cin
                   AND u.deleted = 0
                   AND u.suspended = 0
              GROUP BY u.id, u.firstname, u.lastname, u.email, u.idnumber
              ORDER BY u.firstname ASC, u.lastname ASC";
        return $DB->get_records_sql($sql, $cparams);
    }

    /**
     * First completed placement attempt of each user, in bulk.
     *
     * The same result data_collector::get_initial_placement() returns, read
     * once for all users instead of per call. The level is read from the
     * stored GSE through the core table, as the placement pages do, so an
     * attempt finished under an earlier table counts under today's levels.
     *
     * @param array $userids
     * @return array
     */
    private static function load_placement(array $userids): array {
        global $DB;
        $out = [];
        if (empty($userids) || !$DB->get_manager()->table_exists('mhcat_attempts')) {
            return $out;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

        $rs = $DB->get_recordset_sql(
            "SELECT a.id, a.userid, a.gselevel, a.currenttheta, a.purpose, cq.reportceiling
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.userid $uin
                AND a.status = 'completed'
           ORDER BY a.userid, a.timecreated ASC, a.id ASC",
            $uparams
        );
        $entryfound = [];
        $exitfound = [];
        foreach ($rs as $r) {
            $gse = $r->gselevel !== null
                ? (float) $r->gselevel
                : \mod_mhcat\api::theta_to_gse((float) $r->currenttheta);
            $obj = new \stdClass();
            $obj->attemptid = (int) $r->id;
            $obj->gse  = $gse;
            $obj->cefr = cefr_mapper::gse_to_band($gse, $r->reportceiling ?? null);
            $uid = (int) $r->userid;
            $out[$uid] = $out[$uid] ?? (object) ['entry' => null, 'end' => null];
            // The sitting staff labeled Entry wins, as in mod_mhcat's api; otherwise the first by time.
            if ($r->purpose === 'entry' ? empty($entryfound[$uid]) : $out[$uid]->entry === null) {
                $out[$uid]->entry = $obj;
                $entryfound[$uid] = !empty($entryfound[$uid]) || $r->purpose === 'entry';
            }
            // The end level is the latest Exit sitting, else the latest sitting, as the documents read it.
            if ($r->purpose === 'exit' || empty($exitfound[$uid])) {
                $out[$uid]->end = $obj;
                $exitfound[$uid] = !empty($exitfound[$uid]) || $r->purpose === 'exit';
            }
        }
        $rs->close();
        // One sitting only is an entry level, not a second one.
        foreach ($out as $o) {
            if ($o->entry && $o->end && $o->end->attemptid === $o->entry->attemptid) {
                $o->end = null;
            }
        }
        return $out;
    }

    // Classes (= scheme-bound groups).

    /**
     * The classes the report of these cohorts prints, for the pages that
     * prepare it. Each object carries what load_classes() says.
     *
     * @param int[] $cohortids
     * @return \stdClass[] by group id
     */
    public static function classes(array $cohortids): array {
        return self::load_classes($cohortids);
    }

    /**
     * Add the teachers' ratings and the office's notes, for every renderer:
     *   class->raters              [teacher id => name] of the teachers who rated a listed student
     *   class->students[]->ratings [teacher id => {label, color, ink, note}]; color and ink are six hex
     *                              digits, color null for none, label '' when only a note was written
     *   class->officenote          the office's note on the class, '' for none
     *   attendancenotes            [cohort id => the office's note on attendance]
     *
     * @param \stdClass $out The dataset, its classes filled
     * @param int[] $cohortids
     */
    private static function add_ratings(\stdClass $out, array $cohortids): void {
        $notes = report_notes::get($cohortids);
        $out->attendancenotes = $notes->attendance;
        $ratings = class_ratings::for_groups(array_map(static fn($class) => (int) $class->id, $out->classes));
        $teacherids = [];
        foreach ($out->classes as $class) {
            $class->officenote = $notes->classes[(int) $class->id] ?? '';
            $class->raters = [];
            foreach ($class->students as $student) {
                $student->ratings = $ratings[(int) $class->id][(int) $student->id] ?? [];
                $class->raters += $student->ratings;
            }
            $teacherids = array_merge($teacherids, array_keys($class->raters));
        }
        $names = class_ratings::names($teacherids);
        foreach ($out->classes as $class) {
            $class->raters = array_intersect_key($names, $class->raters);
        }
    }

    /**
     * A "class" in this report is a course-level group that is attached
     * to an exam scheme whose cohort the report is for. Returns a map
     * keyed by groupid; each object carries:
     *   id          groupid (used as the primary key)
     *   name        group name (e.g. "L1-O")
     *   courseid    host course id (for attendance / teacher lookup)
     *   shortname   host course shortname (for sorting / debugging)
     *   fullname    host course fullname
     *   schemeid    attached scheme id
     *   cohortid    scheme's cohortid (= one of the report's cohorts)
     *
     * Drops:
     *  - Courses not bound to any scheme (e.g. the placement test course,
     *    \local_meetinghouse_core\institution::placement_course_shortname()).
     *    They have no exam structure for this audience and would
     *    only duplicate students that also sit a scheme-bound course.
     *  - Groups attached to a scheme whose cohort is not in the
     *    requested cohort set.
     *
     * @param array $cohortids
     * @return array
     */
    private static function load_classes(array $cohortids): array {
        global $DB;
        if (empty($cohortids)) {
            return [];
        }
        [$cin, $cparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'co');
        $sql = "SELECT g.id,
                       g.name,
                       g.courseid,
                       c.shortname,
                       c.fullname,
                       s.id AS schemeid,
                       s.cohortid
                  FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                  JOIN {groups} g ON g.id = sg.groupid
                  JOIN {course} c ON c.id = g.courseid
                 WHERE s.cohortid $cin
                   AND c.visible = 1
                   AND c.id <> :siteid
              ORDER BY g.name ASC";
        return $DB->get_records_sql($sql, array_merge(
            $cparams,
            ['siteid' => SITEID]
        ));
    }

    /**
     * Bulk exam totals from the exam scheme tables
     * (local_meetinghouse_transcript_exam_schemes / _exams / _exam_grades), NOT from
     * the standard Moodle gradebook. Grade entry happens in
     * enter_grades.php which writes to local_meetinghouse_transcript_exam_grades; the
     * client report must read from the same source.
     *
     * Per-exam values are normalized to 0-100 (score / maxscore * 100)
     * for the per-exam columns. The aggregate `percent` is the
     * weight-respecting final grade: sum over exams of
     * (score/max * weight). An exam under an academic integrity flag
     * is there as the zero it counts, with flagged set, and so counts
     * as a failed exam too. Weights are expected to sum to 100 across a
     * scheme so the result is already 0-100.
     *
     * @param array $userids
     * @param array $courseids
     * @param int[] $cohortids The report's cohorts: results of a student's classes in another school are not in it
     *
     * @return array<string,\stdClass> map keyed '{userid}-{courseid}'
     */
    private static function load_exam_totals(array $userids, array $courseids, array $cohortids): array {
        global $DB;
        $out = [];
        if (empty($userids) || empty($courseids)) {
            return $out;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$cin, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
        $params = array_merge($uparams, $cparams);

        // Join chain:
        // exam_grades -> exams -> schemes -> scheme_groups -> groups
        // ... + cohort_members on scheme.cohortid (so a user counted
        // here is genuinely in the scheme population)
        // ... + groups_members so the grade is attributed to the
        // course/group the student actually sits in.
        //
        // A user in multiple groups attached to different schemes will
        // produce one row per scheme; in practice the cohort+group
        // intersection yields one scheme per (user, course).
        $sql = "SELECT eg.id AS egid,
                       eg.userid,
                       g.courseid,
                       e.id AS examid,
                       e.name AS examname,
                       e.level AS examlevel,
                       e.weight,
                       e.maxscore,
                       e.sortorder,
                       s.cohortid,
                       eg.flagged,
                       " . exam_scheme_engine::counted_sql('eg') . " AS score
                  FROM {local_meetinghouse_transcript_exam_grades} eg
                  JOIN {local_meetinghouse_transcript_exams} e
                       ON e.id = eg.examid
                  JOIN {local_meetinghouse_transcript_exam_schemes} s
                       ON s.id = e.schemeid
                  JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg
                       ON sg.schemeid = s.id
                  JOIN {groups} g
                       ON g.id = sg.groupid
                  JOIN {groups_members} gm
                       ON gm.groupid = g.id AND gm.userid = eg.userid
                  JOIN {cohort_members} cm
                       ON cm.cohortid = s.cohortid AND cm.userid = eg.userid
                 WHERE eg.userid $uin
                   AND g.courseid $cin
                   AND s.state = 'released'
              ORDER BY g.courseid, eg.userid, e.sortorder, e.id";
        $rows = $DB->get_records_sql($sql, $params);
        $school = [];
        foreach ($cohortids as $cohortid) {
            $school = array_merge($school, school_scope::of_same_school((int) $cohortid, array_column($rows, 'cohortid')));
        }

        foreach ($rows as $r) {
            if (!in_array((int) $r->cohortid, $school, true)) {
                continue;
            }
            $key = $r->userid . '-' . $r->courseid;
            if (!isset($out[$key])) {
                $out[$key] = (object)[
                    'grade'   => 0.0, // Weighted contribution accumulator.
                    'max'     => 0.0, // Sum of weights covered, for normalization.
                    'percent' => null, // Weighted final grade, 0 to 100.
                    'exams'   => [], // Ordered list of per-exam objects.
                    'seen'    => [], // Dedupe in case of multi-group membership.
                ];
            }
            $bucket = $out[$key];

            // Dedupe: if a user is in two groups both attached to the
            // same scheme, the join produces duplicates - keep one.
            if (isset($bucket->seen[$r->examid])) {
                continue;
            }
            $bucket->seen[$r->examid] = true;

            $max     = (float) $r->maxscore;
            $score   = (float) $r->score;
            $weight  = (float) $r->weight;
            $percent = $max > 0 ? ($score / $max) * 100.0 : null;

            $bucket->exams[] = (object)[
                'examid'  => (int) $r->examid,
                'name'    => $r->examname,
                'level'   => $r->examlevel,
                'score'   => $score,
                'max'     => $max,
                'weight'  => $weight,
                'percent' => $percent,
                'flagged' => (int) $r->flagged === 1,
            ];

            // Weighted total: score/max * weight summed across exams.
            if ($max > 0) {
                $bucket->grade += ($score / $max) * $weight;
                $bucket->max   += $weight;
            }
        }

        // Finalize: percent = weighted contribution sum (already 0-100
        // when weights total 100). If only some exams are entered, this
        // accurately shows the running weighted total to-date.
        foreach ($out as $row) {
            if ($row->max > 0) {
                $row->percent = $row->grade;
            }
            unset($row->seen);
        }
        return $out;
    }

    /**
     * Put each student's marks in the order of the exams of their class, with an empty place where one is missing.
     *
     * The renderers print the first mark under Exam 1, the second under Exam 2. An empty place is an exam whose
     * percent is null, as they already read it; places after the last exam that anybody has a mark for are left out.
     *
     * @param \stdClass[] $classes Classes with their students
     */
    private static function place_exams(array $classes): void {
        global $DB;
        if (!$classes) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(
            array_unique(array_map(fn($class) => (int) $class->schemeid, $classes)),
            SQL_PARAMS_NAMED,
            'pe'
        );
        $schemes = [];
        $exams = $DB->get_records_select(
            'local_meetinghouse_transcript_exams',
            "schemeid {$insql}",
            $params,
            'schemeid, sortorder, id',
            'id, schemeid, name, level, weight, maxscore'
        );
        foreach ($exams as $exam) {
            $schemes[(int) $exam->schemeid][(int) $exam->id] = $exam;
        }

        foreach ($classes as $class) {
            $order = $schemes[(int) $class->schemeid] ?? [];
            $marks = [];
            $last = -1;
            foreach ($class->students as $userid => $student) {
                foreach ($student->examtotal->exams ?? [] as $exam) {
                    $marks[$userid][$exam->examid] = $exam;
                    $place = array_search($exam->examid, array_keys($order));
                    $last = $place === false ? $last : max($last, $place);
                }
            }
            $order = array_slice($order, 0, $last + 1, true);
            foreach ($class->students as $userid => $student) {
                if (empty($student->examtotal)) {
                    continue;
                }
                $placed = [];
                foreach ($order as $examid => $exam) {
                    $placed[] = $marks[$userid][$examid] ?? (object) [
                        'examid' => $examid, 'name' => $exam->name, 'level' => $exam->level, 'score' => null,
                        'max' => (float) $exam->maxscore, 'weight' => (float) $exam->weight, 'percent' => null,
                    ];
                }
                // Marks of another scheme in the same course, for a student of two classes there.
                $others = array_diff_key($marks[$userid] ?? [], $order);
                $student->examtotal = clone $student->examtotal;
                $student->examtotal->exams = array_merge($placed, array_values($others));
            }
        }
    }

    /**
     * Bulk attendance + behavior per (user, course). Uses mod_mhattendance's
     * data tables directly for efficiency. Returns map keyed
     * '{userid}-{courseid}' => stdClass{attendance, behavior}.
     *
     * If a course has no mhattendance instance, no entry is produced for
     * its users.
     *
     * @param array $userids
     * @param array $courseids
     * @param stdClass[] $classes the report's classes, by group id
     * @return array
     */
    private static function load_attendance_behavior(array $userids, array $courseids, array $classes): array {
        global $DB;
        $out = [];
        if (empty($userids) || empty($courseids)) {
            return $out;
        }

        [$cin, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
        $instances = $DB->get_records_sql(
            "SELECT id, course
               FROM {mhattendance}
              WHERE course $cin",
            $cparams
        );
        // Courses whose attendance is on a program's shared register, wholly or from some day on, and the
        // program's own course: their figures come from there.
        $onshared = array_filter($courseids, static fn($cid) => \mod_mhattendance\shared_register::in_course((int)$cid)
            || \mod_mhattendance\shared_register::serving_course((int)$cid));
        foreach ($onshared as $courseid) {
            foreach ($userids as $uid) {
                $attendance = data_collector::get_course_attendance((int)$courseid, (int)$uid);
                $out[$uid . '-' . $courseid] = (object)[
                    'attendance' => !empty($attendance->total_recorded) ? $attendance->attendance_pct : 100.0,
                    'behavior'   => data_collector::get_course_behavior((int)$courseid, (int)$uid)->behavior_score,
                ];
            }
        }
        $instances = array_filter($instances, static fn($i) => !in_array($i->course, $onshared));
        if (!$instances) {
            return self::add_program_registers($out, $classes, $userids, []);
        }

        $instanceids = array_keys($instances);
        $instcourse  = [];
        foreach ($instances as $i) {
            $instcourse[$i->id] = (int)$i->course;
        }
        [$iin, $iparams] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED, 'i');
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

        // 1. Who has records where. Everyone else reads 100, as a register with nothing against them does.
        $params = array_merge($iparams, $uparams);
        $hasrecords = [];
        $seen = $DB->get_recordset_sql(
            "SELECT DISTINCT instanceid, userid
               FROM {mhattendance_records}
              WHERE instanceid $iin
                AND userid $uin",
            $params
        );
        foreach ($seen as $r) {
            $hasrecords[$instcourse[$r->instanceid]][$r->userid] = true;
        }
        $seen->close();

        // 2. Behavior deductions per (course, user): the activity's own rule per register (a compound
        // type doubles with each repeat), summed over the course's registers.
        $behrows = $DB->get_records_sql(
            "SELECT b.id, b.instanceid, b.userid, b.typeid, t.deduction, t.compound
               FROM {mhattendance_behaviors} b
               JOIN {mhattendance_beh_types} t ON t.id = b.typeid
              WHERE b.instanceid $iin
                AND b.userid $uin
           ORDER BY b.timecreated ASC, b.id ASC",
            $params
        );
        $byregister = [];
        foreach ($behrows as $r) {
            $byregister[$r->instanceid . '-' . $r->userid][] = $r;
        }
        $bdeduct = [];
        foreach ($byregister as $pk => $incidents) {
            [$instanceid, $userid] = explode('-', $pk);
            $key = $instcourse[$instanceid] . '-' . $userid;
            $bdeduct[$key] = ($bdeduct[$key] ?? 0.0)
                + \mod_mhattendance\api::deduction_from_incidents($incidents);
        }

        // 3. Roll up per (user, course): one figure across a student's registers, the same one the
        // transcript prints.
        foreach (array_unique($instcourse) as $courseid) {
            foreach ($userids as $uid) {
                $key = $courseid . '-' . $uid;
                $out[$uid . '-' . $courseid] = (object)[
                    'attendance' => !empty($hasrecords[$courseid][$uid])
                        ? \mod_mhattendance\api::get_course_summary($courseid, (int)$uid)->attendance_pct
                        : 100.0,
                    'behavior'   => max(0.0, round(100.0 - ($bdeduct[$key] ?? 0.0), 2)),
                ];
            }
        }
        return self::add_program_registers($out, $classes, $userids, $bdeduct);
    }

    /**
     * Bring in what stands on a program's own register, for the days of each class.
     *
     * @param array $out '{userid}-{courseid}' => {attendance, behavior}
     * @param stdClass[] $classes the report's classes, by group id
     * @param int[] $userids
     * @param float[] $deducted '{courseid}-{userid}' => points taken off on the classes' own registers
     * @return array
     */
    private static function add_program_registers(array $out, array $classes, array $userids, array $deducted): array {
        global $DB;

        foreach (program_classes::of(array_column($classes, 'cohortid')) as $program) {
            $registerid = (int) (reset($program)->programregisterid ?? 0);
            // Where the classes have their days on the register, the courses were read from it above.
            if (!$registerid || \mod_mhattendance\shared_register::is_shared($registerid)) {
                continue;
            }
            $marked = array_flip($DB->get_fieldset_sql(
                "SELECT userid FROM {mhattendance_records} WHERE instanceid = ?
                  UNION
                 SELECT userid FROM {mhattendance_behaviors} WHERE instanceid = ?",
                [$registerid, $registerid]
            ));
            foreach (array_intersect_key($program, $classes) as $groupid => $class) {
                $members = $DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$groupid]);
                foreach (array_intersect($members, $userids) as $userid) {
                    if ($class->registerid && !isset($marked[$userid])) {
                        continue;
                    }
                    $points = program_attendance::shared_deduction($class, (int) $userid)
                        + ($deducted[$class->courseid . '-' . $userid] ?? 0.0);
                    $out[$userid . '-' . $class->courseid] = (object) [
                        'attendance' => program_attendance::of_class($class, (int) $userid)->attendance_pct ?? 100.0,
                        'behavior' => max(0.0, round(100.0 - $points, 2))];
                }
            }
        }
        return $out;
    }

    /**
     * Map of [userid][courseid] => true for users who are SUSPENDED in the
     * course enrolment (ue.status = 1), i.e. re-deployed.
     *
     * @param array $userids
     * @param array $courseids
     * @return array
     */
    private static function load_redeployed(array $userids, array $courseids): array {
        global $DB;
        $out = [];
        if (empty($userids) || empty($courseids)) {
            return $out;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$cin, $cparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
        $rows = $DB->get_records_sql(
            "SELECT ue.id, ue.userid, e.courseid
               FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid
              WHERE ue.userid $uin
                AND e.courseid $cin
                AND ue.status = 1",
            array_merge($uparams, $cparams)
        );
        foreach ($rows as $r) {
            $out[$r->userid][$r->courseid] = true;
        }
        return $out;
    }

    /**
     * Names of the course's editing teachers, comma separated.
     *
     * @param int $courseid
     * @return string
     */
    private static function load_course_teachers(int $courseid): string {
        global $DB;
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return '';
        }
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        if (!$roleid) {
            return '';
        }
        // Moodle's fullname() needs the phonetic/middle/alternate name fields too.
        $namefieldssql = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $teachers = get_role_users(
            $roleid,
            $context,
            false,
            'u.id, ' . $namefieldssql,
            'u.firstname ASC, u.lastname ASC'
        );
        $names = array_map(function ($t) {
            return fullname($t);
        }, $teachers ?? []);
        return implode(', ', $names);
    }

    /**
     * User ids of the given users in each cohort, keyed by cohort id.
     *
     * @param array $users
     * @param array $cohortids
     * @return array
     */
    private static function group_users_by_cohort(array $users, array $cohortids): array {
        global $DB;
        if (empty($cohortids) || empty($users)) {
            return [];
        }
        [$cin, $cparams] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'co');
        [$uin, $uparams] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED, 'u');
        $params = array_merge($cparams, $uparams);
        $rows = $DB->get_records_sql(
            "SELECT id, cohortid, userid
               FROM {cohort_members}
              WHERE cohortid $cin AND userid $uin",
            $params
        );
        $byco = [];
        foreach ($rows as $r) {
            $byco[$r->cohortid][] = (int)$r->userid;
        }
        return $byco;
    }

    /**
     * Totals and distributions for the dashboard.
     *
     * @param array $users
     * @param array $classes
     * @param array $cohorts
     * @return \stdClass
     */
    private static function compute_stats(array $users, array $classes, array $cohorts): \stdClass {
        $s = new \stdClass();
        $s->total_students = count($users);
        $s->total_classes  = count($classes);
        $s->total_cohorts  = count($cohorts);

        // The report classes print these array keys as row labels, so the three
        // catch-all rows are keyed by their label in the reader's language.
        $unplaced = get_string('cr_dist_unplaced', 'local_meetinghouse_transcript');
        $notretested = get_string('cr_dist_notretested', 'local_meetinghouse_transcript');
        $nograde = get_string('cr_dist_nograde', 'local_meetinghouse_transcript');

        $cefrbands = ['Pre-A1', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2'];
        $s->cefr_dist = array_fill_keys($cefrbands, 0);
        $s->cefr_dist[$unplaced] = 0;
        // The same bands for the end level, where a second sitting exists.
        $s->cefr_dist_end = array_fill_keys($cefrbands, 0);
        $s->cefr_dist_end[$notretested] = 0;

        foreach ($users as $u) {
            $cefr = $u->placement->cefr ?? null;
            if (!$cefr) {
                $s->cefr_dist[$unplaced]++;
            } else if (isset($s->cefr_dist[$cefr])) {
                $s->cefr_dist[$cefr]++;
            } else {
                $s->cefr_dist[$unplaced]++;
            }
            $end = $u->placement_end->cefr ?? null;
            if ($end && isset($s->cefr_dist_end[$end])) {
                $s->cefr_dist_end[$end]++;
            } else {
                $s->cefr_dist_end[$notretested]++;
            }
        }

        $s->grade_dist = ['A' => 0, 'B' => 0, 'C' => 0, 'D' => 0, 'F' => 0, $nograde => 0];
        $exampts = 0;
        $examsum = 0.0;
        foreach ($classes as $cl) {
            foreach ($cl->students as $st) {
                $pct = $st->examtotal->percent ?? null;
                if ($pct === null) {
                    $s->grade_dist[$nograde]++;
                    continue;
                }
                $examsum += $pct;
                $exampts++;
                if ($pct >= 90) {
                    $s->grade_dist['A']++;
                } else if ($pct >= 80) {
                    $s->grade_dist['B']++;
                } else if ($pct >= 70) {
                    $s->grade_dist['C']++;
                } else if ($pct >= 60) {
                    $s->grade_dist['D']++;
                } else {
                    $s->grade_dist['F']++;
                }
            }
        }
        $s->mean_exam = $exampts > 0 ? ($examsum / $exampts) : null;
        $s->total_enrolments = $exampts + $s->grade_dist[$nograde];

        return $s;
    }

    /**
     * Moves and promotions that touch the report's classes.
     *
     * Pulls from local_meetinghouse_transcript_promotions (the same source as the
     * History tab on groups.php?tab=history). Scoped to:
     * userid IN report users
     * AND (source group OR dest group is one of the report's classes)
     * so we capture moves INTO and OUT OF any reported class, regardless
     * of where the other side of the move sits. Returns an array of
     * objects ordered most-recent first.
     *
     * @param array $userids
     * @param array $groupids
     * @return array
     */
    private static function load_moves(array $userids, array $groupids): array {
        global $DB;
        if (empty($userids) || empty($groupids)) {
            return [];
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$g1, $g1params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'gs');
        [$g2, $g2params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'gd');

        // National ID lives on the custom profile field 'id_number', not
        // on u.idnumber (which is often left empty). Mirror the
        // join used by load_users().
        $sql = "SELECT p.id, p.timepromoted, p.sourceaction,
                       p.userid, p.promotedby,
                       p.sourcecourseid, p.sourcegroupid,
                       p.destcourseid, p.destgroupid,
                       u.firstname, u.lastname,
                       nid.data AS national_id,
                       sc.shortname AS sourcecourse, sg.name AS sourcegroup,
                       dc.shortname AS destcourse,   dg.name AS destgroup,
                       pb.firstname AS pbfirstname,  pb.lastname AS pblastname
                  FROM {local_meetinghouse_transcript_promotions} p
             LEFT JOIN {user}   u  ON u.id  = p.userid
             LEFT JOIN {course} sc ON sc.id = p.sourcecourseid
             LEFT JOIN {course} dc ON dc.id = p.destcourseid
             LEFT JOIN {groups} sg ON sg.id = p.sourcegroupid
             LEFT JOIN {groups} dg ON dg.id = p.destgroupid
             LEFT JOIN {user}   pb ON pb.id = p.promotedby
             LEFT JOIN {user_info_field} nidf ON nidf.shortname = 'id_number'
             LEFT JOIN {user_info_data}  nid  ON nid.fieldid = nidf.id
                                             AND nid.userid  = p.userid
                 WHERE p.userid $uin
                   AND (p.sourcegroupid $g1 OR p.destgroupid $g2)
              ORDER BY p.timepromoted DESC, u.firstname ASC, u.lastname ASC";

        return array_values($DB->get_records_sql(
            $sql,
            array_merge($uparams, $g1params, $g2params)
        ));
    }
}
