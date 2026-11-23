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
 * Renders the four tier-specific exam review reports.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Renders one of four tier-specific exam review reports from cached
 * aggregate data and cached LLM commentary.
 *
 * Each tier has its own template under templates/examreview/. The
 * renderer is responsible for assembling the data the template needs
 * and for enforcing the tier's information cut even at render time
 * (defence in depth - the aggregator should never have placed item-level
 * data in the teacher cache, but the renderer also refuses to surface
 * it if somehow present).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class report_renderer {
    /**
     * Build the data payload for the student tier.
     *
     * Reads the student's own per-attempt aggregate (best attempt if
     * multiple) and produces the section-level breakdown plus a
     * subskill-derived focus list. NEVER includes peer comparisons,
     * class averages, rank, or item-level references.
     *
     * @param int $quizid
     * @param int $userid
     * @return array Template context. 'ready' is false if no attempt found.
     */
    public static function student_payload(int $quizid, int $userid): array {
        global $DB;

        $base = [
            'quizid'  => $quizid,
            'userid'  => $userid,
            'tier'    => commentary::TIER_STUDENT,
            'ready'   => false,
        ];

        $aggregate = aggregator::get_attempt_aggregate($quizid, $userid);
        if ($aggregate === null) {
            return $base;
        }

        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name, timeclose, timelimit');
        if (!$quiz) {
            return $base;
        }

        // Score.
        $totalmax = (float) $aggregate->totalmax;
        $totalscore = (float) $aggregate->totalscore;
        $scorepct = $totalmax > 0
            ? round($totalscore / $totalmax * 100, 1)
            : 0.0;

        // Duration. timelimit on the quiz is in seconds; if 0, no limit.
        $durmin = (int) round(($aggregate->durationsec ?? 0) / 60);
        if (!empty($quiz->timelimit)) {
            $limitmin = (int) round($quiz->timelimit / 60);
            $durationlimit = get_string(
                'examrev_s_of_n_allowed',
                'local_meetinghouse_transcript',
                $limitmin
            );
        } else {
            $durationlimit = '';
        }

        // Section bars - canonicalise to the four primary skill labels in
        // a fixed order, falling back to whatever sections are present.
        $sections = [];
        $sectionsraw = is_object($aggregate->sections)
            ? (array) $aggregate->sections
            : (is_array($aggregate->sections) ? $aggregate->sections : []);

        $preferred = ['Listening', 'Reading', 'Grammar', 'Vocabulary'];
        $seen = [];
        foreach ($preferred as $name) {
            if (isset($sectionsraw[$name])) {
                $sections[] = self::format_section_bar($name, $sectionsraw[$name]);
                $seen[$name] = true;
            }
        }
        // Surface any other sections (e.g. "Other") at the end.
        foreach ($sectionsraw as $name => $info) {
            if (!isset($seen[$name])) {
                $sections[] = self::format_section_bar($name, $info);
            }
        }

        // Focus list - subskills below 60% (the pass mark) from this student's own data.
        // The labels are deliberately generic ("Reading for main ideas",
        // "Determiners") rather than referencing specific items.
        $focus = [];
        $subskillsraw = is_array($aggregate->subskills) ? $aggregate->subskills : [];
        foreach ($subskillsraw as $sub) {
            $sub = is_array($sub) ? (object) $sub : $sub;
            $pct = (float) ($sub->pct ?? 100);
            if ($pct < 60 && !empty($sub->subskill)) {
                $focus[] = ['label' => self::humanise_subskill($sub->subskill)];
            }
        }
        // Cap to keep the list digestible.
        $focus = array_slice($focus, 0, 5);

        $base['ready']        = true;
        $base['exam_name']    = $quiz->name;
        $base['exam_date']    = !empty($quiz->timeclose)
            ? userdate(
                $quiz->timeclose,
                get_string('strftimedate', 'core_langconfig')
            )
            : '';
        $base['score_text']   = self::format_score($totalscore) . ' / '
            . self::format_score($totalmax);
        $base['score_pct']    = number_format($scorepct, 1) . '%';
        $base['duration_text'] = $durmin . ' '
            . get_string('examrev_s_minutes', 'local_meetinghouse_transcript');
        $base['duration_limit'] = $durationlimit;
        $base['sections']      = $sections;
        $base['has_focus']     = !empty($focus);
        $base['focus_items']   = $focus;
        $base['no_focus_msg']  = !empty($focus) ? ''
            : get_string('examrev_s_no_focus', 'local_meetinghouse_transcript');

        return $base;
    }

    /**
     * Build a single skill-bar dict for the student template.
     *
     * @param string $name
     * @param array|\stdClass $info
     * @return array
     */
    private static function format_section_bar(string $name, $info): array {
        $info = is_array($info) ? (object) $info : $info;
        $pct = (float) ($info->pct ?? 0);
        $pctint = (int) round(max(0, min(100, $pct)));
        // Color buckets - red <50, amber <60, green >=60 (the pass mark). Bootstrap classes.
        if ($pct >= 60) {
            $colorclass = 'bg-success';
        } else if ($pct >= 50) {
            $colorclass = 'bg-warning';
        } else {
            $colorclass = 'bg-danger';
        }
        return [
            'label'       => self::humanise_section($name),
            'pct'         => number_format($pct, 1),
            'pct_int'     => $pctint,
            'color_class' => $colorclass,
        ];
    }

    /**
     * Map raw section keys to display labels.
     *
     * @param string $name
     * @return string
     */
    private static function humanise_section(string $name): string {
        // For now identity - lang strings can override later if needed.
        return $name;
    }

    /**
     * Sentence-case a subskill label for student-facing display.
     *
     * @param string $sub
     * @return string
     */
    private static function humanise_subskill(string $sub): string {
        // Lowercase, then capitalise first letter so "reading for main ideas"
        // displays as "Reading for main ideas" and "Past Simple" stays
        // as "Past simple". This is a deliberate downcasing - we want a
        // calm, advisory tone, not GRAMMAR TOPIC HEADERS.
        $s = trim($sub);
        if ($s === '') {
            return '';
        }
        // If it's a multi-word grammar topic in title case ("Past Simple"),
        // keep the first letter capitalised but lowercase the rest.
        $low = strtolower($s);
        return ucfirst($low);
    }

    /**
     * Render a numeric score without trailing zeros - 42 not 42.00, 41.5 not 41.50.
     *
     * @param float $n
     * @return string
     */
    private static function format_score(float $n): string {
        $rounded = round($n, 2);
        if ($rounded == (int) $rounded) {
            return (string) (int) $rounded;
        }
        return rtrim(rtrim(number_format($rounded, 2), '0'), '.');
    }

    /**
     * Build the data payload for the teacher (class) tier.
     *
     * For one (quiz, group) pair, returns:
     *   - Class header (n students, average pct, range, count below 60)
     *   - Sub-skill weak-spots table (sorted ascending by avg pct, capped
     *     at the lowest ~6 to keep the focus actionable)
     *   - Per-student grid with section-level scores (firstname asc)
     *
     * NEVER includes item-level data, item facility, item discrimination,
     * reliability, or any commentary on the test itself. Those are
     * admin-only. Even if the cache somehow contained that data, the
     * renderer's payload shape excludes it.
     *
     * @param int $quizid
     * @param int $groupid The class group the teacher is viewing.
     * @return array Template context. 'ready' is false if no data.
     */
    public static function teacher_class_payload(int $quizid, int $groupid): array {
        global $DB;

        $base = [
            'quizid'  => $quizid,
            'groupid' => $groupid,
            'tier'    => commentary::TIER_TEACHER,
            'ready'   => false,
        ];

        $quiz  = $DB->get_record('quiz', ['id' => $quizid], '*');
        $group = $DB->get_record('groups', ['id' => $groupid], '*');
        if (!$quiz || !$group) {
            return $base;
        }

        // Pull all per-attempt rows for this quiz.
        $allattempts = $DB->get_records(
            'local_meetinghouse_transcript_examrev_attempt',
            ['quizid' => $quizid]
        );
        if (empty($allattempts)) {
            return $base;
        }

        // Restrict to the group's members and dedup to best attempt per user.
        $groupuserids = $DB->get_fieldset_select(
            'groups_members',
            'userid',
            'groupid = ?',
            [$groupid]
        );
        if (empty($groupuserids)) {
            return $base;
        }
        $groupuserset = array_flip(array_map('intval', $groupuserids));

        $byuser = [];
        foreach ($allattempts as $a) {
            if (!isset($groupuserset[(int) $a->userid])) {
                continue;
            }
            $existing = $byuser[$a->userid] ?? null;
            if (
                !$existing
                    || (float) $a->totalscore > (float) $existing->totalscore
            ) {
                $byuser[$a->userid] = $a;
            }
        }
        if (empty($byuser)) {
            return $base;
        }

        // Class header stats.
        $pcts = [];
        $totalmax = 0.0;
        foreach ($byuser as $a) {
            if ((float) $a->totalmax > 0) {
                $pcts[] = (float) $a->totalscore / (float) $a->totalmax * 100;
                $totalmax = max($totalmax, (float) $a->totalmax);
            }
        }
        sort($pcts);
        $n = count($pcts);
        $avg = $n > 0 ? array_sum($pcts) / $n : 0;
        $min = $n > 0 ? $pcts[0] : 0;
        $max = $n > 0 ? $pcts[$n - 1] : 0;
        $below60 = count(array_filter($pcts, fn($p) => $p < 60));

        // Subskill weak-spots: read from the cached group-scope rollup if
        // available, else compute on the fly.
        $subskillrows = aggregator::get_scope_subskills(
            $quizid,
            'group',
            $groupid
        );
        // Convert to template-friendly rows, sorted ascending by avgpct,
        // capped to keep the list focused.
        $weakspots = [];
        foreach ($subskillrows as $row) {
            $weakspots[] = [
                'subskill'  => self::humanise_subskill($row->subskilllabel),
                'section'   => $row->section,
                'avgpct'    => number_format((float) $row->avgpct, 1),
                'below60'   => (int) $row->below60,
                'nstudents' => (int) $row->nstudents,
                'is_red'    => (float) $row->avgpct < 50,
                'is_amber'  => (float) $row->avgpct >= 50 && (float) $row->avgpct < 60,
            ];
        }
        usort($weakspots, fn($a, $b) =>
            (float) str_replace(',', '', $a['avgpct'])
            <=> (float) str_replace(',', '', $b['avgpct']));
        $weakspots = array_slice($weakspots, 0, 8);

        // Per-student grid: firstname asc, lastname asc.
        $userrecs = $DB->get_records_list(
            'user',
            'id',
            array_keys($byuser),
            'firstname ASC, lastname ASC',
            'id, firstname, lastname'
        );
        $grid = [];
        foreach ($userrecs as $u) {
            $a = $byuser[$u->id];
            $sections = is_string($a->sectionsjson)
                ? json_decode($a->sectionsjson, true)
                : (array) $a->sectionsjson;
            $sections = is_array($sections) ? $sections : [];
            $studentpct = (float) $a->totalmax > 0
                ? (float) $a->totalscore / (float) $a->totalmax * 100
                : 0;
            $grid[] = [
                'fullname'    => fullname($u),
                'pct'         => number_format($studentpct, 1),
                'pct_int'     => (int) round($studentpct),
                'listening'   => self::cell($sections['Listening'] ?? null),
                'reading'     => self::cell($sections['Reading'] ?? null),
                'grammar'     => self::cell($sections['Grammar'] ?? null),
                'vocabulary'  => self::cell($sections['Vocabulary'] ?? null),
            ];
        }

        $base['ready']           = true;
        $base['exam_name']       = $quiz->name;
        $base['class_name']      = $group->name;
        $base['n_students']      = $n;
        $base['avg_pct']         = number_format($avg, 1);
        $base['range_text']      = $n > 1
            ? number_format($min, 0) . '-' . number_format($max, 0) . '%'
            : ($n === 1 ? number_format($min, 0) . '%' : '');
        $base['below_60_count']  = $below60;
        $base['has_weakspots']   = !empty($weakspots);
        $base['weakspots']       = $weakspots;
        $base['grid']            = $grid;
        return $base;
    }

    /**
     * Format one section cell for the student-grid heatmap.
     *
     * @param array|\stdClass|null $info
     * @return array
     */
    private static function cell($info): array {
        if ($info === null) {
            return ['has' => false, 'pct' => '', 'class' => ''];
        }
        $info = is_array($info) ? (object) $info : $info;
        $pct = (float) ($info->pct ?? 0);
        $class = $pct >= 60
            ? 'examrev-cell-good'
            : ($pct >= 50 ? 'examrev-cell-amber' : 'examrev-cell-bad');
        return [
            'has'   => true,
            'pct'   => (int) round($pct),
            'class' => $class,
        ];
    }

    /**
     * Build the data payload for the coordinator (cohort) tier.
     *
     * The cohort report is a triage view across all the cohort's
     * classes. Returns:
     *   - Cohort header (n classes, n students, average across the cohort)
     *   - One row per class with: exam name, n_students, avg pct, range,
     *     three lowest sub-skills (the 'where this class is hurting' cut)
     *   - Cohort-wide patterns: sub-skills appearing as weak across
     *     multiple classes (suggests a curriculum-level intervention)
     *
     * NEVER includes item-level data, psychometric stats, or test-quality
     * commentary - those are admin-only.
     *
     * @param int $cohortid The cohort to aggregate across.
     * @return array Template context. 'ready' is false if no class data found.
     */
    public static function coordinator_cohort_payload(int $cohortid): array {
        global $DB;

        $base = [
            'cohortid' => $cohortid,
            'tier'     => commentary::TIER_COORDINATOR,
            'ready'    => false,
        ];

        $cohort = $DB->get_record('cohort', ['id' => $cohortid], '*');
        if (!$cohort) {
            return $base;
        }

        // For every (flagged-quiz, class-group) pair where cohort members
        // have attempts, build a per-class summary.
        //
        // The group must be in the QUIZ'S course (not the student's current
        // course). This is essential where students rotate through
        // a series of courses (one per unit set / exam), and only the group
        // they were in within the exam's course represents their class for
        // that exam. Using the student's CURRENT group would hide all
        // historical exams for any class that has since rotated to a new
        // course. Moodle preserves groups_members rows when enrolments end,
        // so old class associations remain queryable.
        //
        // Ordered most-recent-exam-first via MAX(a.timecomputed) DESC.
        // Use a recordset because the first projected column (g.id) can
        // repeat: a single class group may have attempts on multiple
        // flagged quizzes within its course over time. get_records_sql
        // would silently key-collapse those duplicates.
        $rs = $DB->get_recordset_sql(
            "
            SELECT g.id AS groupid, g.name AS groupname,
                   q.id AS quizid, q.name AS quizname,
                   c.id AS courseid, c.fullname AS coursename,
                   MAX(a.timecomputed) AS maxtime
              FROM {local_meetinghouse_transcript_examrev_attempt} a
              JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = a.quizid
              JOIN {quiz} q ON q.id = a.quizid
              JOIN {course} c ON c.id = q.course
              JOIN {cohort_members} cm ON cm.userid = a.userid
                                       AND cm.cohortid = :cohortid
              JOIN {groups_members} gm ON gm.userid = a.userid
              JOIN {groups} g ON g.id = gm.groupid
                              AND g.courseid = q.course
          GROUP BY g.id, g.name, q.id, q.name, c.id, c.fullname
          ORDER BY MAX(a.timecomputed) DESC, c.fullname ASC,
                   q.name ASC, g.name ASC",
            ['cohortid' => $cohortid]
        );
        $rows = [];
        foreach ($rs as $r) {
            $rows[] = $r;
        }
        $rs->close();

        if (empty($rows)) {
            return $base;
        }

        // For each (quizid, groupid) pair, compute the class summary using
        // the cached scope-subskill data we already aggregated.
        $classes = [];
        $allcohortpcts = [];
        $weakspotcounts = []; // Label, section, class count and class list, keyed by subskill key.

        foreach ($rows as $row) {
            // Pull this class's per-attempt rows (group-scoped).
            $userids = $DB->get_fieldset_sql(
                "
                SELECT cm.userid
                  FROM {cohort_members} cm
                  JOIN {groups_members} gm ON gm.userid = cm.userid
                 WHERE cm.cohortid = :cohortid AND gm.groupid = :gid",
                ['cohortid' => $cohortid, 'gid' => $row->groupid]
            );
            if (empty($userids)) {
                continue;
            }

            [$insql, $inparams] = $DB->get_in_or_equal(
                $userids,
                SQL_PARAMS_NAMED,
                'u'
            );
            $attempts = $DB->get_records_sql(
                "
                SELECT a.* FROM {local_meetinghouse_transcript_examrev_attempt} a
                 WHERE a.quizid = :qid AND a.userid $insql",
                array_merge(['qid' => $row->quizid], $inparams)
            );
            if (empty($attempts)) {
                continue;
            }

            // Best attempt per user.
            $best = [];
            foreach ($attempts as $a) {
                $existing = $best[$a->userid] ?? null;
                if (
                    !$existing
                        || (float) $a->totalscore > (float) $existing->totalscore
                ) {
                    $best[$a->userid] = $a;
                }
            }
            $pcts = [];
            foreach ($best as $a) {
                if ((float) $a->totalmax > 0) {
                    $pcts[] = (float) $a->totalscore / (float) $a->totalmax * 100;
                }
            }
            if (empty($pcts)) {
                continue;
            }
            sort($pcts);
            $n = count($pcts);
            $avg = array_sum($pcts) / $n;
            $min = $pcts[0];
            $max = $pcts[$n - 1];

            $allcohortpcts = array_merge($allcohortpcts, $pcts);

            // Three lowest subskills for this class.
            $classsubs = aggregator::get_scope_subskills(
                $row->quizid,
                'group',
                (int) $row->groupid
            );
            $sublist = [];
            foreach ($classsubs as $s) {
                $sublist[] = [
                    'label'  => self::humanise_subskill($s->subskilllabel),
                    'avgpct' => (float) $s->avgpct,
                ];
            }
            usort($sublist, fn($a, $b) => $a['avgpct'] <=> $b['avgpct']);
            $threelowest = array_slice($sublist, 0, 3);
            $threelowestfmt = array_map(function ($s) {
                return [
                    'label'  => $s['label'],
                    'avgpct' => number_format($s['avgpct'], 1),
                    'is_red' => $s['avgpct'] < 50,
                    'is_amber' => $s['avgpct'] >= 50 && $s['avgpct'] < 60,
                ];
            }, $threelowest);

            // Track weak-across-classes patterns. A subskill counts as
            // 'weak in this class' if class avg < 60.
            foreach ($classsubs as $s) {
                if ((float) $s->avgpct < 60) {
                    $key = $s->subskillkey;
                    if (!isset($weakspotcounts[$key])) {
                        $weakspotcounts[$key] = [
                            'label'    => self::humanise_subskill($s->subskilllabel),
                            'section'  => $s->section,
                            'classes'  => [],
                            'avgs'     => [],
                        ];
                    }
                    $weakspotcounts[$key]['classes'][] = $row->groupname;
                    $weakspotcounts[$key]['avgs'][] = (float) $s->avgpct;
                }
            }

            // Drill-down link to the teacher-tier class report.
            $drillurl = (new \moodle_url(
                '/local/meetinghouse_transcript/teacher_exam_class_report.php',
                ['quizid' => $row->quizid, 'groupid' => $row->groupid]
            ))
                ->out(false);

            $classes[] = [
                'group_name'  => $row->groupname,
                'exam_name'   => $row->quizname,
                'course_name' => $row->coursename,
                'n'           => $n,
                'avg_pct'     => number_format($avg, 1),
                'range_text'  => $n > 1
                    ? number_format($min, 0) . '-' . number_format($max, 0) . '%'
                    : number_format($min, 0) . '%',
                'three_lowest' => $threelowestfmt,
                'drill_url'   => $drillurl,
            ];
        }

        if (empty($classes)) {
            return $base;
        }

        // Cross-class weak patterns: subskills that appeared weak in 2+ classes.
        $crossclass = [];
        foreach ($weakspotcounts as $key => $info) {
            if (count($info['classes']) >= 2) {
                $crossclass[] = [
                    'label'      => $info['label'],
                    'section'    => $info['section'],
                    'class_list' => implode(', ', array_unique($info['classes'])),
                    'class_count' => count(array_unique($info['classes'])),
                    'avg_avgpct' => number_format(
                        array_sum($info['avgs']) / count($info['avgs']),
                        1
                    ),
                ];
            }
        }
        usort($crossclass, fn($a, $b) =>
            (int) $b['class_count'] <=> (int) $a['class_count']);

        // Cohort header.
        $totalstudents = array_sum(array_column($classes, 'n'));
        $cohortavg = !empty($allcohortpcts)
            ? array_sum($allcohortpcts) / count($allcohortpcts)
            : 0;

        $base['ready']             = true;
        $base['cohort_name']       = $cohort->name;
        $base['n_classes']         = count($classes);
        $base['n_students']        = $totalstudents;
        $base['cohort_avg']        = number_format($cohortavg, 1);
        $base['classes']           = $classes;
        $base['has_cross_class']   = !empty($crossclass);
        $base['cross_class']       = $crossclass;
        return $base;
    }

    /**
     * Build the data payload for the admin (psychometric) tier.
     *
     * Computes item-level facility, discrimination, ceiling/floor flags,
     * suspected-miskey flags, and KR-20 reliability on the fly. Loads
     * cached LLM commentary if available. NOT cached at the renderer
     * level - admin views are diagnostic and want fresh stats.
     *
     * @param int $quizid
     * @return array Template context. 'ready' is false if too few attempts.
     */
    public static function admin_payload(int $quizid): array {
        global $DB;

        $base = [
            'quizid' => $quizid,
            'tier'   => commentary::TIER_ADMIN,
            'ready'  => false,
        ];

        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*');
        if (!$quiz) {
            return $base;
        }

        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return $base;
        }

        // Bucket the items by flag status for the report.
        $flaggeditems = [];
        $cleanitems = [];
        foreach ($psy['items'] as $it) {
            $row = [
                'name'           => $it->name,
                'n'              => $it->n,
                'facility'       => number_format($it->facility * 100, 1),
                'facility_raw'   => $it->facility,
                'n_correct'      => $it->n_correct,
                'discrimination' => $it->discrimination !== null
                    ? number_format($it->discrimination, 2)
                    : '-',
                'discrimination_raw' => $it->discrimination,
                'flags'          => $it->flags,
                'flags_text'     => self::flags_to_label($it->flags),
                'is_miskey'      => in_array('suspected_miskey', $it->flags, true),
                'is_ceiling'     => in_array('ceiling', $it->flags, true),
                'is_floor'       => in_array('floor', $it->flags, true),
                'is_lowdisc'     => in_array('low_discrimination', $it->flags, true),
            ];
            if (!empty($it->flags)) {
                $flaggeditems[] = $row;
            } else {
                $cleanitems[] = $row;
            }
        }

        // Sort flagged by severity: miskey first, then floor, ceiling, low-disc.
        usort($flaggeditems, function ($a, $b) {
            $rank = function ($r) {
                if ($r['is_miskey']) {
                    return 0;
                }
                if ($r['is_floor']) {
                    return 1;
                }
                if ($r['is_lowdisc']) {
                    return 2;
                }
                if ($r['is_ceiling']) {
                    return 3;
                }
                return 4;
            };
            $cmp = $rank($a) <=> $rank($b);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $a['facility_raw'] <=> $b['facility_raw'];
        });

        // Sort clean by facility ascending so hardest item is first.
        usort($cleanitems, fn($a, $b) =>
            $a['facility_raw'] <=> $b['facility_raw']);

        // Reliability interpretation band.
        $kr20 = $psy['kr20'];
        $relband = self::reliability_band($kr20);

        // LLM commentary - cached only; do not auto-generate inline (it's
        // a billable API call and the page would block while waiting).
        $cached = commentary::get_cached(
            $quizid,
            'admin',
            0,
            commentary::TIER_ADMIN
        );

        // Legacy-cache repair: an earlier parser bug stored the entire
        // model response as the value of 'summary'. If we detect a
        // summary that is itself parseable JSON, unwrap it.
        if (
            $cached !== null && isset($cached->summary)
                && is_string($cached->summary)
        ) {
            $first = strpos($cached->summary, '{');
            $last  = strrpos($cached->summary, '}');
            if ($first !== false && $last !== false && $last > $first) {
                $candidate = substr(
                    $cached->summary,
                    $first,
                    $last - $first + 1
                );
                $reparsed = json_decode($candidate);
                if (
                    is_object($reparsed)
                        && (isset($reparsed->summary)
                            || isset($reparsed->reliability_assessment)
                            || isset($reparsed->flagged_items)
                            || isset($reparsed->recommendations))
                ) {
                    $cached = $reparsed;
                }
            }
        }

        $base['ready']            = true;
        $base['exam_name']        = $quiz->name;
        $base['n_attempters']     = $psy['n_attempters'];
        $base['n_items']          = $psy['n_items'];
        $base['mean_score']       = number_format($psy['mean_score'], 1);
        $base['max_possible']     = number_format($psy['max_possible'], 1);
        $base['mean_pct']         = number_format($psy['mean_pct'], 1);
        $base['sd_score']         = number_format($psy['sd_score'], 2);
        $base['sd_pct']           = number_format($psy['sd_pct'], 1);
        $base['kr20']             = $kr20 !== null
            ? number_format($kr20, 3) : '-';
        $base['kr20_band']        = $relband;
        $base['n_flagged']        = count($flaggeditems);
        $base['n_clean']          = count($cleanitems);
        $base['has_flagged']      = !empty($flaggeditems);
        $base['flagged_items']    = $flaggeditems;
        $base['clean_items']      = $cleanitems;
        $base['has_commentary']   = $cached !== null;
        $base['commentary']       = $cached;
        $base['gen_url']          = (new \moodle_url(
            '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
            ['quizid' => $quizid, 'gencommentary' => 1,
            'sesskey' => sesskey()]
        ))->out(false);
        return $base;
    }

    /**
     * Convert a flag list to a short comma-separated label.
     *
     * @param array $flags
     * @return string
     */
    private static function flags_to_label(array $flags): string {
        $map = [
            'ceiling'            => 'examrev_flag_ceiling',
            'floor'              => 'examrev_flag_floor',
            'suspected_miskey'   => 'examrev_flag_miskey',
            'low_discrimination' => 'examrev_flag_lowdisc',
        ];
        $out = [];
        foreach ($flags as $f) {
            $out[] = isset($map[$f]) ? get_string($map[$f], 'local_meetinghouse_transcript') : $f;
        }
        return implode(', ', $out);
    }

    /**
     * The word that describes a KR-20 reliability value.
     *
     * @param float|null $kr20
     * @return string
     */
    private static function reliability_band(?float $kr20): string {
        if ($kr20 === null) {
            $band = 'unknown';
        } else if ($kr20 >= 0.85) {
            $band = 'excellent';
        } else if ($kr20 >= 0.75) {
            $band = 'good';
        } else if ($kr20 >= 0.65) {
            $band = 'acceptable';
        } else if ($kr20 >= 0.50) {
            $band = 'weak';
        } else {
            $band = 'poor';
        }
        return get_string('examrev_band_' . $band, 'local_meetinghouse_transcript');
    }

    // Admin subpage payloads.
    //
    // The admin exam-psychometrics page is split into a landing
    // dashboard plus eight focused subpages. Each subpage has a
    // dedicated payload; all share admin_nav_payload() for the tab
    // strip and admin_header_common() for the quiz-level breadcrumb.

    /**
     * Build the commentary-block context for a given admin view.
     *
     * Each view caches its commentary under a distinct scope; this
     * helper centralises the cache fetch and the Generate-button URL
     * so every admin_*_payload can drop the result straight into the
     * template context.
     *
     * @param int $quizid
     * @param string $scope e.g. 'admin_landing'
     * @param string $view  the view param used in URLs
     * @param int $scopeid  used by the cut-score view to carry the cut %; 0 elsewhere
     * @param bool $disabled true if the view has no data to summarise
     * @return array
     */
    private static function build_commentary_context(
        int $quizid,
        string $scope,
        string $view,
        int $scopeid = 0,
        bool $disabled = false
    ): array {
        $cached = commentary::get_cached(
            $quizid,
            $scope,
            $scopeid,
            commentary::TIER_ADMIN
        );
        // Legacy-cache repair: parser bug had wrapped the whole model
        // response in 'summary'. If summary looks like JSON, unwrap.
        if (
            $cached !== null && isset($cached->summary)
                && is_string($cached->summary)
        ) {
            $first = strpos($cached->summary, '{');
            $last  = strrpos($cached->summary, '}');
            if ($first !== false && $last !== false && $last > $first) {
                $candidate = substr(
                    $cached->summary,
                    $first,
                    $last - $first + 1
                );
                $reparsed = json_decode($candidate);
                if (
                    is_object($reparsed)
                        && (isset($reparsed->summary)
                            || isset($reparsed->observations)
                            || isset($reparsed->recommendations))
                ) {
                    $cached = $reparsed;
                }
            }
        }

        $url = new \moodle_url(
            '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
            [
                'quizid'        => $quizid,
                'view'          => $view,
                'gencommentary' => 1,
                'commentscope'  => $scope,
                'commentid'     => $scopeid,
                'sesskey'       => sesskey(),
            ]
        );

        // The commentary service only ever sees student codes. Staff reading on this site get
        // the names back; the anonymized export reads the coded text. Both go through the
        // code list saved with the text, which is the one the prompt used.
        $coded = $cached;
        $codes = [];
        if ($cached !== null && $scope === 'admin_aberrant') {
            $codes = commentary::cached_student_codes($quizid, $scope, $scopeid, commentary::TIER_ADMIN);
            $cached = report_export::restore_names($cached, $codes);
        }

        return [
            'commentary'         => $cached,
            'commentary_coded'   => $coded,
            'commentary_codes'   => $codes,
            'has_commentary'     => $cached !== null,
            'commentary_gen_url' => $url->out(false),
            'commentary_disabled' => $disabled,
            'commentary_enabled' => commentary::is_enabled(),
        ];
    }

    /**
     * Tab navigation strip shared by every admin subpage.
     *
     * @param int $quizid
     * @param string $current  one of: landing|items|distractors|timing|
     *                         subscales|bank|cohorts|cutscore|aberrant
     * @return array
     */
    public static function admin_nav_payload(
        int $quizid,
        string $current
    ): array {
        $views = ['landing', 'items', 'distractors', 'timing', 'subscales',
            'bank', 'cohorts', 'cutscore', 'aberrant', 'export'];
        $tabs = [];
        foreach ($views as $view) {
            $tabs[] = ['view' => $view,
                'label' => get_string('examrev_tab_' . $view, 'local_meetinghouse_transcript')];
        }
        $out = [];
        foreach ($tabs as $t) {
            $url = $t['view'] === 'export'
                ? new \moodle_url(
                    '/local/meetinghouse_transcript/'
                    . 'admin_exam_psychometrics_export.php',
                    ['quizid' => $quizid]
                )
                : new \moodle_url(
                    '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
                    ['quizid' => $quizid, 'view' => $t['view']]
                );
            $out[] = [
                'view'      => $t['view'],
                'label'     => $t['label'],
                'url'       => $url->out(false),
                'is_active' => ($t['view'] === $current),
            ];
        }
        return ['tabs' => $out];
    }

    /**
     * Landing dashboard - high-level summary plus score distribution.
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_landing_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*');
        if (!$quiz) {
            return $base;
        }

        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return $base;
        }

        $dist = psychometrics_extended::compute_score_distribution(
            $quizid,
            $psy['kr20']
        );
        $sub = psychometrics_extended::compute_subscale_psychometrics($quizid);

        // Headline reliability band.
        $kr20 = $psy['kr20'];
        $relband = self::reliability_band($kr20);

        // Flag counts for the dashboard.
        $nflagged = 0;
        $nmiskey = 0;
        $nfloor = 0;
        $nceiling = 0;
        $nlowdisc = 0;
        foreach ($psy['items'] as $it) {
            if (!empty($it->flags)) {
                $nflagged++;
            }
            if (in_array('suspected_miskey', $it->flags, true)) {
                $nmiskey++;
            }
            if (in_array('floor', $it->flags, true)) {
                $nfloor++;
            }
            if (in_array('ceiling', $it->flags, true)) {
                $nceiling++;
            }
            if (in_array('low_discrimination', $it->flags, true)) {
                $nlowdisc++;
            }
        }

        return [
            'ready'        => true,
            'quizid'       => $quizid,
            'exam_name'    => $quiz->name,
            'n_attempters' => $psy['n_attempters'],
            'n_items'      => $psy['n_items'],
            'mean_pct'     => number_format($psy['mean_pct'], 1),
            'sd_pct'       => number_format($psy['sd_pct'], 1),
            'mean_score'   => number_format($psy['mean_score'], 1),
            'max_possible' => number_format($psy['max_possible'], 1),
            'kr20'         => $kr20 !== null
                ? number_format($kr20, 3) : '-',
            'kr20_band'    => $relband,
            'sem'          => isset($dist['sem']) && $dist['sem'] !== null
                ? number_format($dist['sem'], 1) : null,
            'n_flagged'    => $nflagged,
            'n_miskey'     => $nmiskey,
            'n_floor'      => $nfloor,
            'n_ceiling'    => $nceiling,
            'n_lowdisc'    => $nlowdisc,
            'distribution' => $dist,
            'has_dist'     => $dist !== null,
            'sections'     => $sub['sections'] ?? [],
            'has_sections' => $sub !== null && !empty($sub['sections']),
        ] + self::build_commentary_context(
            $quizid,
            'admin_landing',
            'landing'
        );
    }

    /**
     * Items subpage - the original admin item table plus mean time
     * if timing data is available.
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_items_payload(int $quizid): array {
        global $DB;

        $base = self::admin_payload($quizid);
        if (empty($base['ready'])) {
            return $base;
        }

        // Merge timing data into the items where possible.
        $timing = psychometrics_extended::compute_timing_data($quizid);
        if ($timing !== null) {
            $bytime = [];
            foreach ($timing['items'] as $t) {
                $bytime[$t->name] = $t;
            }
            foreach (['flagged_items', 'clean_items'] as $bucket) {
                foreach ($base[$bucket] as &$row) {
                    $t = $bytime[$row['name']] ?? null;
                    $row['mean_secs'] = $t ? (int) round($t->mean_secs) : null;
                    $row['has_timing'] = $t !== null;
                }
                unset($row);
            }
            $base['timing_available'] = true;
        } else {
            $base['timing_available'] = false;
        }

        return $base;
    }

    /**
     * Distractors subpage.
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_distractors_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $data = psychometrics_extended::compute_distractor_data($quizid);
        if ($data === null) {
            return $base;
        }

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['n_attempters'] = $data['n_attempters'];
        $base['n_mcq'] = $data['n_mcq'];
        $base['items'] = $data['items'];
        $base['has_items'] = !empty($data['items']);
        return $base + self::build_commentary_context(
            $quizid,
            'admin_distractors',
            'distractors',
            0,
            empty($data['items'])
        );
    }

    /**
     * Timing subpage.
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_timing_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $data = psychometrics_extended::compute_timing_data($quizid);
        if ($data === null) {
            return $base;
        }

        // Bucket per-attempt rows into rushers (bottom decile of time)
        // and strugglers (top decile). The middle is omitted - the
        // outliers are what coordinators want to see. Within each
        // bucket, sort by cohort -> group -> name for easy lookup.
        $perattempt = $data['per_attempt'];
        $n = count($perattempt);
        $decile = max(1, (int) round($n / 10));
        $rushers = array_slice($perattempt, 0, $decile);
        $strugglers = array_slice($perattempt, -$decile);
        usort(
            $rushers,
            [\local_meetinghouse_transcript\examreview\psychometrics_extended::class,
            'compare_by_cohort_group_name']
        );
        usort(
            $strugglers,
            [\local_meetinghouse_transcript\examreview\psychometrics_extended::class,
            'compare_by_cohort_group_name']
        );

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['n_attempters'] = $data['n_attempters'];
        $base['items'] = $data['items'];
        $base['has_items'] = !empty($data['items']);
        $base['position_facility'] = $data['position_facility'];
        $base['has_position'] = !empty($data['position_facility']);
        $base['speededness_drop'] = $data['speededness_drop'];
        $base['speededness_drop_warn'] = $data['speededness_drop'] !== null
            && $data['speededness_drop'] > 10;
        $base['rushers'] = $rushers;
        $base['strugglers'] = $strugglers;
        $base['n_rushers'] = count($rushers);
        $base['n_strugglers'] = count($strugglers);
        return $base + self::build_commentary_context(
            $quizid,
            'admin_timing',
            'timing'
        );
    }

    /**
     * Subscales (sections + sub-skills + inter-section correlations).
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_subscales_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $data = psychometrics_extended::compute_subscale_psychometrics($quizid);
        if ($data === null) {
            return $base;
        }

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['n_attempters'] = $data['n_attempters'];
        $base['sections'] = $data['sections'];
        $base['has_sections'] = !empty($data['sections']);
        $base['subskills'] = $data['subskills'];
        $base['has_subskills'] = !empty($data['subskills']);
        $base['correlations'] = $data['correlations'];
        $base['has_correlations'] = !empty($data['correlations']);
        return $base + self::build_commentary_context(
            $quizid,
            'admin_subscales',
            'subscales'
        );
    }

    /**
     * Bank comparison (classical vs IRT).
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_bank_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false,
                 'has_catquiz' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return $base;
        }

        $data = psychometrics_extended::compute_bank_comparison(
            $quizid,
            $psy['items']
        );
        if ($data === null) {
            $base['ready'] = true;
            $base['exam_name'] = $quiz->name;
            $base['has_catquiz'] = false;
            $base['n_items'] = 0;
            $base['items'] = [];
            return $base + self::build_commentary_context(
                $quizid,
                'admin_bank',
                'bank',
                0,
                true
            );
        }

        $drifted = array_filter(
            $data['items'],
            fn($it) => !empty($it['is_drifted'])
        );

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['has_catquiz'] = true;
        $base['n_items'] = $data['n_items'];
        $base['items'] = $data['items'];
        $base['has_items'] = !empty($data['items']);
        $base['n_drifted'] = count($drifted);
        return $base + self::build_commentary_context(
            $quizid,
            'admin_bank',
            'bank',
            0,
            empty($data['items'])
        );
    }

    /**
     * Cross-administration (per-cohort drift).
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_cohorts_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $data = psychometrics_extended::compute_cross_administration($quizid);
        if ($data === null) {
            $base['ready'] = true;
            $base['exam_name'] = $quiz->name;
            $base['n_cohorts'] = 0;
            $base['cohorts'] = [];
            $base['has_cohorts'] = false;
            return $base + self::build_commentary_context(
                $quizid,
                'admin_cohorts',
                'cohorts',
                0,
                true
            );
        }

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['n_cohorts'] = $data['n_cohorts'];
        $base['cohorts'] = $data['cohorts'];
        $base['has_cohorts'] = true;
        return $base + self::build_commentary_context(
            $quizid,
            'admin_cohorts',
            'cohorts'
        );
    }

    /**
     * Cut score subpage.
     *
     * @param int $quizid
     * @param float $cutpct
     * @return array
     */
    public static function admin_cutscore_payload(
        int $quizid,
        float $cutpct = 60.0
    ): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false,
                 'cut_pct' => $cutpct];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $psy = aggregator::compute_item_psychometrics($quizid);
        $dist = $psy !== null
            ? psychometrics_extended::compute_score_distribution(
                $quizid,
                $psy['kr20']
            )
            : null;
        $sem = $dist['sem'] ?? null;

        $data = psychometrics_extended::compute_cutscore_analysis(
            $quizid,
            $cutpct,
            $sem
        );
        if ($data === null) {
            return $base;
        }

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base = array_merge($base, $data);
        $base['has_borderline'] = !empty($data['borderline_pool']);
        // Cache cutscore commentary per cut value so changing the cut
        // re-generates rather than collides with the prior commentary.
        return $base + self::build_commentary_context(
            $quizid,
            'admin_cutscore',
            'cutscore',
            (int) $cutpct
        );
    }

    /**
     * Aberrant response patterns subpage.
     *
     * @param int $quizid
     * @return array
     */
    public static function admin_aberrant_payload(int $quizid): array {
        global $DB;

        $base = ['quizid' => $quizid, 'ready' => false];
        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name');
        if (!$quiz) {
            return $base;
        }

        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return $base;
        }
        $data = psychometrics_extended::compute_aberrant_patterns(
            $quizid,
            $psy['items']
        );
        if ($data === null) {
            return $base;
        }

        $base['ready'] = true;
        $base['exam_name'] = $quiz->name;
        $base['n_total'] = $data['n_total'];
        $base['n_aberrant'] = $data['n_aberrant'];
        $base['aberrant'] = $data['aberrant'];
        $base['has_aberrant'] = !empty($data['aberrant']);
        return $base + self::build_commentary_context(
            $quizid,
            'admin_aberrant',
            'aberrant'
        );
    }
}
