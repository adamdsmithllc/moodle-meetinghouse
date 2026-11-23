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
 * Builds cached per-attempt and per-cohort exam review aggregates from quiz attempts.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Reads mod_quiz attempt data and produces per-attempt and per-cohort
 * cached aggregates by section and sub-skill.
 *
 * Data flow:
 *   quiz_attempts + question_attempts + question table
 *     -> name_parser (per question -> section, subskill)
 *     -> aggregate per attempt
 *     -> aggregate per (quiz, scope, scopeid) for cohort/group/course
 *     -> persisted into local_meetinghouse_transcript_examrev_attempt
 *        and local_meetinghouse_transcript_examrev_subskill
 *
 * Called by the refresh_exam_review scheduled task (Saturday 02:00) and
 * on demand from the four entry-point pages when cached data is stale.
 *
 * Per-question scoring uses Moodle's stored fraction (0..1) on each
 * question_attempt, multiplied by quiz_slots.maxmark. This naturally
 * preserves partial credit on multi-part cloze items.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class aggregator {
    /**
     * Refresh aggregates for every flagged exam quiz that has had
     * attempts updated since the cutoff.
     *
     * @param int $sincetimestamp Process attempts updated after this unix time. 0 = all.
     * @return array{attempts:int, quizzes:int, errors:int}
     */
    public static function refresh_all(int $sincetimestamp = 0): array {
        global $DB;

        $purged = self::purge_stale();

        $sql = "SELECT DISTINCT q.id
                  FROM {quiz} q
                  JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
                  JOIN {quiz_attempts} qa ON qa.quiz = q.id
                 WHERE qa.state = 'finished'
                   AND qa.timemodified >= :since";
        $quizids = $DB->get_fieldset_sql($sql, ['since' => max(0, $sincetimestamp)]);

        $stats = ['attempts' => 0, 'quizzes' => 0, 'errors' => 0, 'purged' => $purged];
        foreach ($quizids as $quizid) {
            try {
                $n = self::refresh_quiz((int) $quizid, $sincetimestamp);
                $stats['attempts'] += $n;
                $stats['quizzes']++;
            } catch (\Throwable $e) {
                $stats['errors']++;
                debugging(
                    'local_meetinghouse_transcript examreview: refresh_quiz failed for '
                    . 'quizid=' . $quizid . ': ' . $e->getMessage(),
                    DEBUG_NORMAL
                );
            }
        }

        // A student moved to another class or a deleted attempt changes no
        // quiz attempt, so the scope rollups of every flagged quiz are rebuilt
        // from the per-attempt cache on each run.
        foreach ($DB->get_fieldset_select('local_meetinghouse_transcript_examrev_flagged', 'quizid', '1 = 1') as $quizid) {
            try {
                self::refresh_scopes((int) $quizid);
            } catch (\Throwable $e) {
                $stats['errors']++;
                debugging('local_meetinghouse_transcript examreview: refresh_scopes failed for '
                    . 'quizid=' . $quizid . ': ' . $e->getMessage(), DEBUG_NORMAL);
            }
        }
        return $stats;
    }

    /**
     * Drop cache rows nothing stands behind: an attempt row whose quiz attempt
     * is gone or no longer finished, and every row of a quiz no longer flagged.
     *
     * @return int Rows removed
     */
    public static function purge_stale(): int {
        global $DB;

        $gone = $DB->get_records_sql(
            "SELECT a.id, a.quizid
               FROM {local_meetinghouse_transcript_examrev_attempt} a
          LEFT JOIN {quiz_attempts} qa ON qa.id = a.attemptid AND qa.state = 'finished'
              WHERE qa.id IS NULL"
        );
        if ($gone) {
            $DB->delete_records_list('local_meetinghouse_transcript_examrev_attempt', 'id', array_keys($gone));
        }
        $n = count($gone);

        $unflagged = $DB->get_fieldset_sql(
            "SELECT DISTINCT c.quizid
               FROM (SELECT quizid FROM {local_meetinghouse_transcript_examrev_attempt}
                     UNION SELECT quizid FROM {local_meetinghouse_transcript_examrev_subskill}
                     UNION SELECT quizid FROM {local_meetinghouse_transcript_examrev_commentary}) c
          LEFT JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = c.quizid
              WHERE f.id IS NULL"
        );
        foreach ($unflagged as $quizid) {
            $n += self::purge_quiz((int) $quizid);
        }
        return $n;
    }

    /**
     * Forget one quiz: its attempt rows, scope rollups and commentary.
     *
     * @param int $quizid
     * @return int Rows removed
     */
    public static function purge_quiz(int $quizid): int {
        global $DB;
        $n = 0;
        foreach (
            ['local_meetinghouse_transcript_examrev_attempt', 'local_meetinghouse_transcript_examrev_subskill',
                'local_meetinghouse_transcript_examrev_commentary'] as $table
        ) {
            $n += $DB->count_records($table, ['quizid' => $quizid]);
            $DB->delete_records($table, ['quizid' => $quizid]);
        }
        return $n;
    }

    /**
     * Rebuild one quiz's scope rollups from its per-attempt cache.
     *
     * @param int $quizid
     */
    public static function refresh_scopes(int $quizid): void {
        global $DB;
        $courseid = (int) $DB->get_field('quiz', 'course', ['id' => $quizid]);
        self::refresh_scope_aggregates($quizid, $courseid);
    }

    /**
     * The (quiz, scope, scopeid) narratives the admin tier reads that have no
     * cached text, or text older than the figures it describes.
     *
     * @return \stdClass[] quizid, scope, scopeid
     */
    public static function commentary_targets(): array {
        global $DB;

        // The grouped rows have no single unique column, so they are keyed here and not in SQL.
        $rows = [];
        $rs = $DB->get_recordset_sql(
            "SELECT s.quizid, s.scope, s.scopeid, MAX(s.timecomputed) AS computed
               FROM {local_meetinghouse_transcript_examrev_subskill} s
               JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = s.quizid
           GROUP BY s.quizid, s.scope, s.scopeid"
        );
        foreach ($rs as $r) {
            $rows[$r->quizid . '|' . $r->scope . '|' . $r->scopeid] = $r;
        }
        $rs->close();
        foreach (
            $DB->get_records_sql(
                "SELECT a.quizid, MAX(a.timecomputed) AS computed
                   FROM {local_meetinghouse_transcript_examrev_attempt} a
                   JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = a.quizid
               GROUP BY a.quizid"
            ) as $r
        ) {
            $rows[$r->quizid . '|admin|0'] = (object) ['quizid' => $r->quizid, 'scope' => 'admin',
                'scopeid' => 0, 'computed' => $r->computed];
        }
        $out = [];
        foreach ($rows as $r) {
            $generated = (int) $DB->get_field('local_meetinghouse_transcript_examrev_commentary', 'timegenerated', [
                'quizid' => (int) $r->quizid, 'scope' => $r->scope, 'scopeid' => (int) $r->scopeid,
                'tier' => commentary::TIER_ADMIN]);
            if ($generated < (int) $r->computed) {
                $out[] = (object) ['quizid' => (int) $r->quizid, 'scope' => (string) $r->scope,
                    'scopeid' => (int) $r->scopeid];
            }
        }
        return $out;
    }

    /**
     * Convenience: is this quiz flagged as an exam?
     *
     * @param int $quizid
     * @return bool
     */
    public static function is_flagged_exam(int $quizid): bool {
        global $DB;
        return $DB->record_exists(
            'local_meetinghouse_transcript_examrev_flagged',
            ['quizid' => $quizid]
        );
    }

    /**
     * Refresh per-attempt and per-scope aggregates for a single quiz.
     *
     * @param int $quizid
     * @param int $sincetimestamp Only re-process attempts updated after this. 0 = all.
     * @return int Number of attempts processed.
     */
    public static function refresh_quiz(int $quizid, int $sincetimestamp = 0): int {
        global $DB;

        $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);

        // Pull every finished attempt for this quiz updated since the cutoff.
        $attempts = $DB->get_records_sql(
            "SELECT id, userid, uniqueid, timestart, timefinish, sumgrades, timemodified
               FROM {quiz_attempts}
              WHERE quiz = :quizid
                AND state = 'finished'
                AND timemodified >= :since",
            ['quizid' => $quizid, 'since' => max(0, $sincetimestamp)]
        );

        if (empty($attempts)) {
            return 0;
        }

        // Pull the slot map ONCE per quiz - slot.id -> {slot, maxmark}.
        // Moodle 5 removed quiz_slots.questionid; we resolve question id
        // exclusively via question_references below.
        $slots = $DB->get_records(
            'quiz_slots',
            ['quizid' => $quizid],
            'slot ASC',
            'id, slot, maxmark'
        );

        // Resolve current question version per slot. quiz_slots in Moodle 4+
        // points at a question_bank_entry through question_references; the
        // questionid stored on the slot may be a placeholder. Fall back
        // gracefully if the references table is absent.
        $slotquestionids = self::resolve_slot_questions($quizid, $slots);
        if (empty($slotquestionids)) {
            return 0;
        }

        // Pull all referenced question rows in one shot.
        [$insql, $inparams] = $DB->get_in_or_equal(
            array_values($slotquestionids),
            SQL_PARAMS_NAMED,
            'q'
        );
        $questions = $DB->get_records_sql(
            "SELECT id, name FROM {question} WHERE id $insql",
            $inparams
        );

        // Classify every question -> section/subskill once per quiz.
        $classification = []; // Section, subskill and the rest, keyed by question id.
        foreach ($questions as $qid => $q) {
            $classification[$qid] = name_parser::classify($q->name);
        }

        $now = time();
        $courseid = (int) $quiz->course;
        $processed = 0;

        // Per-attempt loop. Each attempt produces ONE upsert into
        // local_meetinghouse_transcript_examrev_attempt.
        foreach ($attempts as $attempt) {
            $perattempt = self::aggregate_one_attempt(
                $attempt,
                $slots,
                $slotquestionids,
                $classification
            );

            $row = (object) [
                'quizid'        => $quizid,
                'courseid'      => $courseid,
                'userid'        => (int) $attempt->userid,
                'attemptid'     => (int) $attempt->id,
                'totalscore'    => $perattempt['totalscore'],
                'totalmax'      => $perattempt['totalmax'],
                'sectionsjson'  => json_encode($perattempt['sections']),
                'subskillsjson' => json_encode($perattempt['subskills']),
                'durationsec'   => max(
                    0,
                    (int) $attempt->timefinish - (int) $attempt->timestart
                ),
                'timecomputed'  => $now,
            ];

            $existing = $DB->get_record(
                'local_meetinghouse_transcript_examrev_attempt',
                ['attemptid' => (int) $attempt->id],
                'id'
            );
            if ($existing) {
                $row->id = $existing->id;
                $DB->update_record('local_meetinghouse_transcript_examrev_attempt', $row);
            } else {
                $DB->insert_record('local_meetinghouse_transcript_examrev_attempt', $row);
            }

            $processed++;
        }

        // After per-attempt rows are fresh, refresh the cohort/group/course
        // scope aggregates from the cache table.
        self::refresh_scope_aggregates($quizid, $courseid);

        return $processed;
    }

    /**
     * Resolve each slot to its concrete questionid (random questions
     * pick a question per attempt, so we use the slot's question
     * reference if present; otherwise we fall back to the latest
     * version of the question_bank_entry the slot points at).
     *
     * Public so other classes in the namespace can reuse the same
     * resolution logic without duplicating the random-question handling.
     *
     * @param int $quizid
     * @param array $slots
     * @return array
     */
    public static function resolve_slot_questions_public(
        int $quizid,
        array $slots
    ): array {
        return self::resolve_slot_questions($quizid, $slots);
    }

    /**
     * Resolve the current question id behind every slot.
     *
     * Moodle 4+ uses quiz_slots.id -> question_references.itemid ->
     * question_bank_entries.id -> question_versions.questionid. Moodle 5
     * has removed quiz_slots.questionid entirely, so this path is now the
     * only one.
     *
     * @param int $quizid
     * @param array $slots Records from quiz_slots.
     * @return array slot.id -> question.id
     */
    private static function resolve_slot_questions(int $quizid, array $slots): array {
        global $DB;

        $result = [];
        if (!$DB->get_manager()->table_exists('question_references')) {
            return $result;
        }

        // Latest version per bank entry referenced by the slot.
        $sql = "SELECT qr.itemid AS slotid, qv.questionid
                  FROM {question_references} qr
                  JOIN {question_bank_entries} qbe ON qbe.id = qr.questionbankentryid
                  JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
                                              AND qv.version = (
                      SELECT MAX(qv2.version)
                        FROM {question_versions} qv2
                       WHERE qv2.questionbankentryid = qbe.id)
                 WHERE qr.component = :component
                   AND qr.questionarea = :area
                   AND qr.usingcontextid IN (
                       SELECT cm_ctx.id
                         FROM {course_modules} cm
                         JOIN {modules} m ON m.id = cm.module
                         JOIN {context} cm_ctx ON cm_ctx.instanceid = cm.id
                                               AND cm_ctx.contextlevel = :ctxlevel
                        WHERE m.name = 'quiz' AND cm.instance = :quizid)";
        $rows = $DB->get_records_sql($sql, [
            'component' => 'mod_quiz',
            'area'      => 'slot',
            'ctxlevel'  => CONTEXT_MODULE,
            'quizid'    => $quizid,
        ]);
        foreach ($rows as $r) {
            $result[(int) $r->slotid] = (int) $r->questionid;
        }
        return $result;
    }

    /**
     * Aggregate one attempt's question_attempts into section/subskill totals.
     *
     * @param \stdClass $attempt Row from quiz_attempts (must include uniqueid).
     * @param array $slots quiz_slots rows keyed by slot.id.
     * @param array $slotquestionids slot.id -> question.id.
     * @param array $classification questionid -> classify() output.
     * @return array{totalscore:float, totalmax:float, sections:array, subskills:array}
     */
    private static function aggregate_one_attempt(
        \stdClass $attempt,
        array $slots,
        array $slotquestionids,
        array $classification
    ): array {
        global $DB;

        // For each question_attempt, the latest non-null fraction step is
        // the final score. Slot is the position; we look up the slot.id via
        // the (questionusageid, slot) pair to match our $slots map.
        $qarows = $DB->get_records_sql(
            "SELECT qa.id, qa.slot, qa.questionid, qa.maxmark, qa.minfraction,
                    qas.fraction, qas.state
               FROM {question_attempts} qa
               JOIN {question_attempt_steps} qas ON qas.id = (
                    SELECT MAX(qas2.id)
                      FROM {question_attempt_steps} qas2
                     WHERE qas2.questionattemptid = qa.id
                       AND qas2.fraction IS NOT NULL)
              WHERE qa.questionusageid = :usageid",
            ['usageid' => (int) $attempt->uniqueid]
        );

        // Build a slot-position -> slot-record map for O(1) lookup.
        $slotsbyposition = [];
        foreach ($slots as $s) {
            $slotsbyposition[(int) $s->slot] = $s;
        }

        $sections  = []; // Score, max and items, keyed by section.
        $subskills = []; // Section, subskill, items, score and max, keyed by subskill key.
        $totalscore = 0.0;
        $totalmax   = 0.0;

        foreach ($qarows as $qa) {
            // Resolve the slot's authoritative maxmark via slot position.
            $slotrec = $slotsbyposition[(int) $qa->slot] ?? null;
            $slotmaxmark = $slotrec
                ? (float) $slotrec->maxmark
                : (float) $qa->maxmark;

            $fraction = (float) ($qa->fraction ?? 0);
            // Negative fractions (penalty) get clamped at 0 - we are scoring
            // for analytic purposes, not for the gradebook.
            $fraction = max(0.0, $fraction);
            $score = $fraction * $slotmaxmark;

            // Classification - prefer the slot's resolved questionid; fall back
            // to qa.questionid if the slot map missed.
            $qid = ($slotrec && !empty($slotquestionids[$slotrec->id]))
                ? $slotquestionids[$slotrec->id]
                : (int) $qa->questionid;
            $cls = $classification[$qid] ?? name_parser::classify('');

            $section = $cls['section'];
            $subkey  = $cls['subskillkey'];
            $sublabel = $cls['subskill'] !== ''
                ? $cls['subskill']
                : $cls['section'];

            // Section totals.
            if (!isset($sections[$section])) {
                $sections[$section] = ['score' => 0.0, 'max' => 0.0, 'items' => 0];
            }
            $sections[$section]['score'] += $score;
            $sections[$section]['max']   += $slotmaxmark;
            $sections[$section]['items']++;

            // Sub-skill totals.
            if (!isset($subskills[$subkey])) {
                $subskills[$subkey] = [
                    'section'   => $section,
                    'subskill'  => $sublabel,
                    'items'     => 0,
                    'score'     => 0.0,
                    'max'       => 0.0,
                ];
            }
            $subskills[$subkey]['items']++;
            $subskills[$subkey]['score'] += $score;
            $subskills[$subkey]['max']   += $slotmaxmark;

            $totalscore += $score;
            $totalmax   += $slotmaxmark;
        }

        // Compute pcts for the cached output.
        foreach ($sections as $k => $v) {
            $sections[$k]['pct'] = $v['max'] > 0
                ? round($v['score'] / $v['max'] * 100, 2) : 0.0;
        }
        $subskillsout = [];
        foreach ($subskills as $k => $v) {
            $v['pct'] = $v['max'] > 0
                ? round($v['score'] / $v['max'] * 100, 2) : 0.0;
            $v['key'] = $k;
            $subskillsout[] = $v;
        }
        // Stable order: section asc, subskill asc.
        usort($subskillsout, function ($a, $b) {
            return [$a['section'], $a['subskill']]
                <=> [$b['section'], $b['subskill']];
        });

        return [
            'totalscore' => round($totalscore, 2),
            'totalmax'   => round($totalmax, 2),
            'sections'   => $sections,
            'subskills'  => $subskillsout,
        ];
    }

    /**
     * Refresh the cohort / group / course scope aggregates from the
     * per-attempt cache. Called once per quiz after refresh_quiz()
     * finishes so the rollup is consistent with the underlying rows.
     *
     * @param int $quizid
     * @param int $courseid
     */
    private static function refresh_scope_aggregates(int $quizid, int $courseid): void {
        global $DB;

        // Load every per-attempt row for this quiz (one per user-attempt).
        $rows = $DB->get_records(
            'local_meetinghouse_transcript_examrev_attempt',
            ['quizid' => $quizid]
        );
        if (empty($rows)) {
            // Nothing stands behind the rollups any more.
            $DB->delete_records('local_meetinghouse_transcript_examrev_subskill', ['quizid' => $quizid]);
            return;
        }

        // Per-(scope, scopeid) aggregation: each user contributes once, taking
        // their highest-scoring attempt if they have multiple.
        $byuser = [];
        foreach ($rows as $r) {
            $existing = $byuser[$r->userid] ?? null;
            if (!$existing || (float) $r->totalscore > (float) $existing->totalscore) {
                $byuser[$r->userid] = $r;
            }
        }

        $userids = array_keys($byuser);
        if (empty($userids)) {
            return;
        }

        $scopes = [
            'course' => [$courseid => $userids],
            'group'  => self::group_membership($courseid, $userids),
            'cohort' => self::cohort_membership($userids),
        ];

        $now = time();
        $rowstoupsert = [];

        foreach ($scopes as $scope => $byscope) {
            foreach ($byscope as $scopeid => $scopeusers) {
                if (empty($scopeusers)) {
                    continue;
                }

                // Aggregate every subskill across $scopeusers.
                $bysubskill = [];
                foreach ($scopeusers as $uid) {
                    if (empty($byuser[$uid]->subskillsjson)) {
                        continue;
                    }
                    $subs = json_decode($byuser[$uid]->subskillsjson);
                    if (!is_array($subs)) {
                        continue;
                    }
                    foreach ($subs as $s) {
                        $key = $s->key ?? '';
                        if ($key === '') {
                            continue;
                        }
                        if (!isset($bysubskill[$key])) {
                            $bysubskill[$key] = [
                                'section' => $s->section ?? 'Other',
                                'label'   => $s->subskill ?? $key,
                                'pcts'    => [],
                            ];
                        }
                        $bysubskill[$key]['pcts'][] = (float) ($s->pct ?? 0);
                    }
                }

                foreach ($bysubskill as $key => $info) {
                    $n = count($info['pcts']);
                    if ($n === 0) {
                        continue;
                    }
                    $avg = array_sum($info['pcts']) / $n;
                    $below50 = count(array_filter($info['pcts'], fn($p) => $p < 50));
                    $below60 = count(array_filter($info['pcts'], fn($p) => $p < 60));
                    $rowstoupsert[] = (object) [
                        'quizid'        => $quizid,
                        'scope'         => $scope,
                        'scopeid'       => (int) $scopeid,
                        'section'       => $info['section'],
                        'subskillkey'   => $key,
                        'subskilllabel' => $info['label'],
                        'nstudents'     => $n,
                        'avgpct'        => round($avg, 2),
                        'below50'       => $below50,
                        'below60'       => $below60,
                        'timecomputed'  => $now,
                    ];
                }
            }
        }

        // Replace the entire scope set for this quiz in one transaction.
        $tx = $DB->start_delegated_transaction();
        $DB->delete_records(
            'local_meetinghouse_transcript_examrev_subskill',
            ['quizid' => $quizid]
        );
        foreach ($rowstoupsert as $row) {
            $DB->insert_record('local_meetinghouse_transcript_examrev_subskill', $row);
        }
        $tx->allow_commit();
    }

    /**
     * Map of groupid -> [userids] for the given course, restricted to $userids.
     *
     * @param int $courseid
     * @param array $userids
     * @return array
     */
    private static function group_membership(int $courseid, array $userids): array {
        global $DB;
        if (empty($userids)) {
            return [];
        }
        [$insql, $inparams] = $DB->get_in_or_equal(
            $userids,
            SQL_PARAMS_NAMED,
            'u'
        );
        $rows = $DB->get_records_sql(
            "SELECT gm.id, g.id AS groupid, gm.userid
               FROM {groups} g
               JOIN {groups_members} gm ON gm.groupid = g.id
              WHERE g.courseid = :cid
                AND gm.userid $insql",
            array_merge(['cid' => $courseid], $inparams)
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->groupid][] = (int) $r->userid;
        }
        return $out;
    }

    /**
     * Map of cohortid -> [userids] for the given userids.
     *
     * @param array $userids
     * @return array
     */
    private static function cohort_membership(array $userids): array {
        global $DB;
        if (empty($userids)) {
            return [];
        }
        [$insql, $inparams] = $DB->get_in_or_equal(
            $userids,
            SQL_PARAMS_NAMED,
            'u'
        );
        $rows = $DB->get_records_sql(
            "SELECT cm.id, cm.cohortid, cm.userid
               FROM {cohort_members} cm
              WHERE cm.userid $insql",
            $inparams
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->cohortid][] = (int) $r->userid;
        }
        return $out;
    }

    /**
     * Get cached per-attempt aggregate for one student (their best attempt
     * if there are multiple).
     *
     * @param int $quizid
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_attempt_aggregate(int $quizid, int $userid): ?\stdClass {
        global $DB;
        $rows = $DB->get_records(
            'local_meetinghouse_transcript_examrev_attempt',
            ['quizid' => $quizid, 'userid' => $userid],
            'totalscore DESC',
            '*',
            0,
            1
        );
        if (empty($rows)) {
            return null;
        }
        $row = reset($rows);
        $row->sections  = !empty($row->sectionsjson) ? json_decode($row->sectionsjson) : null;
        $row->subskills = !empty($row->subskillsjson) ? json_decode($row->subskillsjson) : null;
        return $row;
    }

    /**
     * Get cached cohort-level subskill aggregates for one quiz/scope.
     *
     * @param int $quizid
     * @param string $scope
     * @param int $scopeid
     * @return array
     */
    public static function get_scope_subskills(int $quizid, string $scope, int $scopeid): array {
        global $DB;
        return $DB->get_records(
            'local_meetinghouse_transcript_examrev_subskill',
            ['quizid' => $quizid, 'scope' => $scope, 'scopeid' => $scopeid],
            'avgpct ASC'
        );
    }

    /**
     * Compute item-level psychometrics for one quiz on the fly.
     *
     * Admin-tier diagnostic. Reads finished attempts on the quiz and
     * for each item returns:
     *   - n: number of attempters who answered the item
     *   - mean: mean fraction (0..1) - the item facility (also p)
     *   - n_correct: count of attempters who scored fraction == 1
     *   - discrimination: corrected point-biserial correlation between
     *     the item's score and the student's REST-OF-TEST score (i.e.
     *     total minus this item). Excluding the item from the criterion
     *     prevents the spuriously high correlation that a regular
     *     point-biserial would show on short tests.
     *   - flags: 'ceiling' (p >= 0.95), 'floor' (p <= 0.10),
     *            'suspected_miskey' (discrimination < -0.10),
     *            'low_discrimination' (-0.10 <= discrimination < 0.10).
     *
     * Plus exam-level statistics:
     *   - n_attempters
     *   - n_items
     *   - mean_score, sd_score (raw points)
     *   - mean_pct, sd_pct (as percentage of max)
     *   - kr20: KR-20 reliability coefficient.
     *
     * Returns null if there are not enough attempts to compute meaningful
     * stats (need at least 5 distinct attempters).
     *
     * @param int $quizid
     * @return ?array
     */
    public static function compute_item_psychometrics(int $quizid): ?array {
        global $DB;

        // Load all finished attempts (best per user is what we want, since
        // multiple attempts skew item facility estimates).
        $attempts = $DB->get_records_sql(
            "SELECT qa.id, qa.userid, qa.uniqueid, qa.sumgrades, qa.timestart,
                    qa.timefinish
               FROM {quiz_attempts} qa
              WHERE qa.quiz = :quizid AND qa.state = 'finished'
           ORDER BY qa.userid, qa.sumgrades DESC",
            ['quizid' => $quizid]
        );

        if (count($attempts) < 5) {
            return null;
        }

        // Collapse to best attempt per user.
        $best = [];
        foreach ($attempts as $a) {
            $existing = $best[$a->userid] ?? null;
            if (
                !$existing
                    || (float) $a->sumgrades > (float) $existing->sumgrades
            ) {
                $best[$a->userid] = $a;
            }
        }
        if (count($best) < 5) {
            return null;
        }

        // Pull slot map and per-question classification (reuse existing helpers).
        $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid]);
        $slotquestionids = self::resolve_slot_questions($quizid, $slots);

        // Fetch question names for the report.
        $questionnames = [];
        if (!empty($slotquestionids)) {
            [$insql, $inparams] = $DB->get_in_or_equal(
                $slotquestionids,
                SQL_PARAMS_NAMED,
                'q'
            );
            $qnamerows = $DB->get_records_sql(
                "SELECT id, name FROM {question} WHERE id $insql",
                $inparams
            );
            foreach ($qnamerows as $r) {
                $questionnames[(int) $r->id] = $r->name;
            }
        }

        // For each user's best attempt, pull the per-item fraction.
        // Build:
        // $itemscores[questionid] = [userid => fraction]
        // $userscores[userid]     = total score (sum of fractions)
        // $itemmaxscores[questionid] = max raw points (for KR-20).
        $itemscores = [];
        $userscores = [];
        $itemmaxes  = [];

        $slotsbypos = [];
        foreach ($slots as $s) {
            $slotsbypos[(int) $s->slot] = $s;
        }

        foreach ($best as $attempt) {
            $rows = $DB->get_records_sql(
                "SELECT qa.slot, qa.questionid, qa.maxmark, qas.fraction
                   FROM {question_attempts} qa
                   JOIN {question_attempt_steps} qas ON qas.id = (
                        SELECT MAX(qas2.id)
                          FROM {question_attempt_steps} qas2
                         WHERE qas2.questionattemptid = qa.id
                           AND qas2.fraction IS NOT NULL)
                  WHERE qa.questionusageid = :usageid",
                ['usageid' => (int) $attempt->uniqueid]
            );

            $usertotal = 0.0;
            foreach ($rows as $r) {
                $slotrec = $slotsbypos[(int) $r->slot] ?? null;
                $slotmaxmark = $slotrec
                    ? (float) $slotrec->maxmark
                    : (float) $r->maxmark;

                $fraction = max(0.0, (float) ($r->fraction ?? 0));
                $qid = ($slotrec && !empty($slotquestionids[$slotrec->id]))
                    ? $slotquestionids[$slotrec->id]
                    : (int) $r->questionid;

                $itemscores[$qid][$attempt->userid] = $fraction;
                $itemmaxes[$qid] = $slotmaxmark;
                $usertotal += $fraction * $slotmaxmark;
            }
            $userscores[$attempt->userid] = $usertotal;
        }

        if (count($userscores) < 5 || count($itemscores) < 1) {
            return null;
        }

        // Now compute per-item statistics.
        $items = [];
        foreach ($itemscores as $qid => $byuser) {
            $n = count($byuser);
            $vals = array_values($byuser);
            $mean = $n > 0 ? array_sum($vals) / $n : 0;
            $ncorrect = count(array_filter($vals, fn($v) => $v >= 0.999));

            // Corrected point-biserial: correlate item fraction with
            // total score MINUS this item's contribution.
            $itemmax = $itemmaxes[$qid] ?? 1.0;
            $xs = []; // Item fractions.
            $ys = []; // Rest-of-test scores.
            foreach ($byuser as $userid => $frac) {
                $xs[] = $frac;
                $ys[] = ($userscores[$userid] ?? 0) - ($frac * $itemmax);
            }
            $disc = self::pearson_correlation($xs, $ys);

            $flags = [];
            if ($mean >= 0.95) {
                $flags[] = 'ceiling';
            }
            if ($mean <= 0.10) {
                $flags[] = 'floor';
            }
            if ($disc !== null && $disc < -0.10) {
                $flags[] = 'suspected_miskey';
            } else if (
                $disc !== null && $disc < 0.10
                    && $mean < 0.95 && $mean > 0.10
            ) {
                $flags[] = 'low_discrimination';
            }

            $items[] = (object) [
                'questionid'     => $qid,
                'name'           => $questionnames[$qid] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript'),
                'n'              => $n,
                'n_correct'      => $ncorrect,
                'facility'       => $mean,
                'discrimination' => $disc,
                'flags'          => $flags,
            ];
        }

        // Exam-level stats.
        $userscorevals = array_values($userscores);
        $meanraw = array_sum($userscorevals) / count($userscorevals);
        $sdraw   = self::stddev($userscorevals);
        $maxpossible = array_sum($itemmaxes);
        $meanpct = $maxpossible > 0 ? ($meanraw / $maxpossible * 100) : 0;
        $sdpct   = $maxpossible > 0 ? ($sdraw / $maxpossible * 100) : 0;

        // KR-20 reliability:
        // r = (k / (k - 1)) * (1 - sum(p*q) / variance(scores))
        // where p is item facility and q = 1 - p, computed on
        // dichotomous-equivalent items. For partial-credit items we use
        // the mean as p and treat them dichotomously - approximate but
        // standard practice for non-dichotomous KR-20 reporting.
        $k = count($items);
        $sumpq = 0;
        foreach ($items as $it) {
            $p = $it->facility;
            $sumpq += $p * (1 - $p);
        }
        $variance = $sdraw * $sdraw;
        // Re-scale to fraction-of-maxitem space for variance compatibility.
        // Simpler: use total-score variance vs sum(p*q) ratio in the
        // scale of fractions, which works for dichotomous items.
        $kr20 = null;
        if ($k > 1 && $variance > 0) {
            // Convert the raw variance to fraction-equivalent variance:
            // variance of total raw score divided by (avg item maxmark)^2
            // is one approximation. For purely dichotomous items where
            // all maxmark = 1, this reduces to standard KR-20 untouched.
            // If items have heterogeneous max marks, this is an approximation.
            $kr20 = ($k / ($k - 1)) * (1 - ($sumpq / $variance));
            $kr20 = max(0.0, min(1.0, $kr20));
        }

        return [
            'n_attempters' => count($userscores),
            'n_items'      => $k,
            'mean_score'   => $meanraw,
            'sd_score'     => $sdraw,
            'max_possible' => $maxpossible,
            'mean_pct'     => $meanpct,
            'sd_pct'       => $sdpct,
            'kr20'         => $kr20,
            'items'        => $items,
        ];
    }

    /**
     * Pearson correlation between two equal-length numeric arrays.
     *
     * @param array $xs
     * @param array $ys
     * @return float|null
     */
    private static function pearson_correlation(array $xs, array $ys): ?float {
        $n = count($xs);
        if ($n < 3 || count($ys) !== $n) {
            return null;
        }
        $mx = array_sum($xs) / $n;
        $my = array_sum($ys) / $n;
        $num = 0;
        $dx2 = 0;
        $dy2 = 0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $xs[$i] - $mx;
            $dy = $ys[$i] - $my;
            $num += $dx * $dy;
            $dx2 += $dx * $dx;
            $dy2 += $dy * $dy;
        }
        $den = sqrt($dx2 * $dy2);
        if ($den == 0.0) {
            return null;
        }
        return $num / $den;
    }

    /**
     * Population standard deviation.
     *
     * @param array $vals
     * @return float
     */
    private static function stddev(array $vals): float {
        $n = count($vals);
        if ($n < 2) {
            return 0.0;
        }
        $m = array_sum($vals) / $n;
        $sumsq = 0;
        foreach ($vals as $v) {
            $sumsq += ($v - $m) * ($v - $m);
        }
        return sqrt($sumsq / $n);
    }
}
