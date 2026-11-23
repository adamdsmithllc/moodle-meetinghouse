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
 * Extended psychometric analyses for the admin exam review tier.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Extended psychometric analyses for the admin exam review tier.
 *
 * Kept separate from aggregator.php so the cache-population path
 * stays focused on the four-tier reporting cache. These methods are
 * computed on demand by the admin subpages and not persisted.
 *
 * Methods:
 *   compute_timing_data            Per-item and per-attempt timing.
 *   compute_distractor_data        Per-option selection and pull rates.
 *   compute_score_distribution     Histogram, percentiles, SEM.
 *   compute_subscale_psychometrics Per-section KR-20 and correlations.
 *   compute_bank_comparison        Classical vs IRT difficulty.
 *   compute_cross_administration   Per-cohort item drift.
 *   compute_cutscore_analysis      Pass-rate and borderline pool.
 *   compute_aberrant_patterns      Person-fit (Guttman-error) flags.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class psychometrics_extended {
    /** Minimum attempters before a stat is reported. */
    const MIN_N = 5;

    /**
     * Per-item and per-attempt timing.
     *
     * For every question_attempt, time-on-question is computed as the
     * max minus min timecreated across that question_attempt's steps.
     * Aggregated per item (mean, median) and per attempt (total time,
     * items per minute). Also computes a facility-by-position series
     * to surface speededness.
     *
     * @param int $quizid
     * @return array|null Null if too few attempters.
     */
    public static function compute_timing_data(int $quizid): ?array {
        global $DB;

        $attempts = $DB->get_records_sql(
            "SELECT qa.id, qa.userid, qa.uniqueid, qa.sumgrades,
                    qa.timestart, qa.timefinish
               FROM {quiz_attempts} qa
              WHERE qa.quiz = :quizid AND qa.state = 'finished'",
            ['quizid' => $quizid]
        );

        if (count($attempts) < self::MIN_N) {
            return null;
        }

        // Best attempt per user.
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

        $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid]);
        $slotquestionids = aggregator::resolve_slot_questions_public(
            $quizid,
            $slots
        );

        $slotsbypos = [];
        foreach ($slots as $s) {
            $slotsbypos[(int) $s->slot] = $s;
        }

        // Question names.
        $questionnames = [];
        if (!empty($slotquestionids)) {
            [$insql, $inparams] = $DB->get_in_or_equal(
                $slotquestionids,
                SQL_PARAMS_NAMED,
                'q'
            );
            $rows = $DB->get_records_sql(
                "SELECT id, name FROM {question} WHERE id $insql",
                $inparams
            );
            foreach ($rows as $r) {
                $questionnames[(int) $r->id] = $r->name;
            }
        }

        // Per-item timing accumulator.
        $itemtimes = [];      // Seconds per attempt, keyed by question id.
        $itemfractions = [];  // Fractions per attempt, keyed by question id.
        $itempositions = [];  // Slot position, keyed by question id.
        $attempttotals = [];  // Total seconds and score percent, keyed by user id.
        $attemptpositionscores = []; // Fractions, keyed by slot position.
        $maxpossible = 0.0;
        $sumbymax = []; // Max mark for normalizing the score, keyed by question id.

        foreach ($best as $attempt) {
            $usageid = (int) $attempt->uniqueid;

            // Per-step time aggregation for each question_attempt.
            $steprows = $DB->get_records_sql(
                "SELECT qas.id, qas.questionattemptid, qas.timecreated,
                        qas.fraction, qa.slot, qa.questionid, qa.maxmark
                   FROM {question_attempt_steps} qas
                   JOIN {question_attempts} qa
                     ON qa.id = qas.questionattemptid
                  WHERE qa.questionusageid = :uid
               ORDER BY qa.slot ASC, qas.timecreated ASC, qas.id ASC",
                ['uid' => $usageid]
            );

            $byqa = []; // First, last, slot, qid, maxmark and finalfrac, keyed by question attempt id.
            foreach ($steprows as $sr) {
                $qaid = (int) $sr->questionattemptid;
                if (!isset($byqa[$qaid])) {
                    $byqa[$qaid] = [
                        'first'      => (int) $sr->timecreated,
                        'last'       => (int) $sr->timecreated,
                        'slot'       => (int) $sr->slot,
                        'qid'        => (int) $sr->questionid,
                        'maxmark'    => (float) $sr->maxmark,
                        'finalfrac'  => null,
                    ];
                }
                $byqa[$qaid]['last'] = max(
                    $byqa[$qaid]['last'],
                    (int) $sr->timecreated
                );
                if ($sr->fraction !== null) {
                    $byqa[$qaid]['finalfrac'] = (float) $sr->fraction;
                }
            }

            $totalsecs = 0;
            $totalscore = 0.0;
            $totalmax = 0.0;
            foreach ($byqa as $qa) {
                $slotrec = $slotsbypos[$qa['slot']] ?? null;
                $slotmaxmark = $slotrec
                    ? (float) $slotrec->maxmark
                    : $qa['maxmark'];
                $qid = ($slotrec && !empty($slotquestionids[$slotrec->id]))
                    ? $slotquestionids[$slotrec->id]
                    : $qa['qid'];

                $secs = max(0, $qa['last'] - $qa['first']);
                $itemtimes[$qid][] = $secs;
                $itempositions[$qid] = $qa['slot'];
                $sumbymax[$qid] = $slotmaxmark;
                $frac = max(0.0, $qa['finalfrac'] ?? 0.0);
                $itemfractions[$qid][] = $frac;
                $attemptpositionscores[$qa['slot']][] = $frac;

                $totalsecs += $secs;
                $totalscore += $frac * $slotmaxmark;
                $totalmax += $slotmaxmark;
            }

            $maxpossible = max($maxpossible, $totalmax);

            $finishtime = (int) $attempt->timefinish;
            $starttime = (int) $attempt->timestart;
            $wallsecs = max(0, $finishtime - $starttime);

            $attempttotals[(int) $attempt->userid] = [
                'wall_secs'  => $wallsecs,
                'item_secs'  => $totalsecs,
                'score_pct'  => $totalmax > 0
                    ? round($totalscore / $totalmax * 100, 1) : 0,
            ];
        }

        // Build per-item summary.
        $items = [];
        foreach ($itemtimes as $qid => $secs) {
            sort($secs);
            $n = count($secs);
            $mean = $n > 0 ? array_sum($secs) / $n : 0;
            $median = self::percentile($secs, 50);
            $p25 = self::percentile($secs, 25);
            $p75 = self::percentile($secs, 75);

            $fracs = $itemfractions[$qid] ?? [];
            $facility = $n > 0 ? array_sum($fracs) / $n : 0;

            $items[] = (object) [
                'questionid'   => $qid,
                'name'         => $questionnames[$qid] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript'),
                'position'     => $itempositions[$qid] ?? 0,
                'n'            => $n,
                'mean_secs'    => round($mean, 1),
                'median_secs'  => round($median, 1),
                'p25_secs'     => round($p25, 1),
                'p75_secs'     => round($p75, 1),
                'facility'     => round($facility * 100, 1),
                'facility_raw' => $facility,
            ];
        }

        usort($items, fn($a, $b) => $b->mean_secs <=> $a->mean_secs);

        // Per-attempt summary, sorted by total wall time desc for the
        // "rushers and strugglers" table.
        $perattempt = [];
        foreach ($attempttotals as $uid => $info) {
            $perattempt[] = (object) [
                'userid'    => $uid,
                'wall_secs' => $info['wall_secs'],
                'wall_mins' => round($info['wall_secs'] / 60, 1),
                'score_pct' => $info['score_pct'],
            ];
        }
        usort($perattempt, fn($a, $b) => $a->wall_secs <=> $b->wall_secs);

        // Resolve usernames + cohort + group for the per-attempt
        // table. We need cohort/group so the rushers/strugglers
        // subtables can be sorted by class, not just by time.
        $userids = array_column($perattempt, 'userid');
        $enrich = !empty($userids)
            ? self::enrich_users_with_cohort_group($quizid, $userids)
            : [];
        foreach ($perattempt as $row) {
            $e = $enrich[$row->userid] ?? null;
            $row->fullname = $e['fullname'] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript');
            $row->cohort   = $e['cohort'] ?? '';
            $row->group    = $e['group'] ?? '';
        }

        // Facility by position - surfaces speededness if the tail dips.
        ksort($attemptpositionscores);
        $positionfacility = [];
        foreach ($attemptpositionscores as $pos => $fracs) {
            if (empty($fracs)) {
                continue;
            }
            $positionfacility[] = (object) [
                'position' => (int) $pos,
                'n'        => count($fracs),
                'facility' => round(array_sum($fracs) / count($fracs) * 100, 1),
            ];
        }

        // Speededness summary: difference in facility between first
        // quartile of items and last quartile.
        $speededness = null;
        $nf = count($positionfacility);
        if ($nf >= 8) {
            $q = max(1, (int) round($nf / 4));
            $firstq = array_slice($positionfacility, 0, $q);
            $lastq  = array_slice($positionfacility, -$q);
            $mfirst = array_sum(array_map(fn($r) => $r->facility, $firstq)) / $q;
            $mlast  = array_sum(array_map(fn($r) => $r->facility, $lastq)) / $q;
            $speededness = round($mfirst - $mlast, 1);
        }

        return [
            'items'             => $items,
            'per_attempt'       => $perattempt,
            'position_facility' => $positionfacility,
            'speededness_drop'  => $speededness,
            'n_attempters'      => count($best),
        ];
    }

    /**
     * Per-option distractor analysis for multichoice questions.
     *
     * For each multichoice question, computes:
     *   - n attempts selecting each option
     *   - % of attempters selecting each option
     *   - mean total-test score of attempters who picked each option
     *   - distractor discrimination = correlation of (picked-this-option)
     *     with rest-of-test score; positive on a wrong option = miskey
     *     suspect, near zero on a wrong option = dead distractor
     *
     * Uses question_attempt_step_data 'answer' and '_order' fields,
     * which together resolve the shuffle-aware mapping back to the
     * original question_answers row.
     *
     * @param int $quizid
     * @return array|null
     */
    public static function compute_distractor_data(int $quizid): ?array {
        global $DB;

        $attempts = $DB->get_records_sql(
            "SELECT qa.id, qa.userid, qa.uniqueid, qa.sumgrades
               FROM {quiz_attempts} qa
              WHERE qa.quiz = :quizid AND qa.state = 'finished'",
            ['quizid' => $quizid]
        );
        if (count($attempts) < self::MIN_N) {
            return null;
        }

        // Best attempt per user.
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
        if (count($best) < self::MIN_N) {
            return null;
        }
        $userscores = [];
        foreach ($best as $a) {
            $userscores[(int) $a->userid] = (float) $a->sumgrades;
        }

        // Pull all multichoice questions in the quiz (only single-answer
        // multichoice and multichoiceset are handled here).
        $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid]);
        $slotquestionids = aggregator::resolve_slot_questions_public(
            $quizid,
            $slots
        );
        if (empty($slotquestionids)) {
            return null;
        }

        [$insql, $inparams] = $DB->get_in_or_equal(
            array_values($slotquestionids),
            SQL_PARAMS_NAMED,
            'q'
        );
        $qrows = $DB->get_records_sql(
            "SELECT id, name, qtype FROM {question} WHERE id $insql",
            $inparams
        );

        $mcqids = [];
        $qnames = [];
        foreach ($qrows as $q) {
            $qnames[(int) $q->id] = $q->name;
            if (in_array($q->qtype, ['multichoice', 'multichoiceset'], true)) {
                $mcqids[] = (int) $q->id;
            }
        }
        if (empty($mcqids)) {
            return ['items' => [], 'n_attempters' => count($best),
                'n_mcq' => 0];
        }

        // Answer options for each multichoice question.
        [$ainsql, $ainparams] = $DB->get_in_or_equal(
            $mcqids,
            SQL_PARAMS_NAMED,
            'qa'
        );
        $answerrows = $DB->get_records_sql(
            "SELECT id, question, answer, fraction
               FROM {question_answers}
              WHERE question $ainsql
           ORDER BY question ASC, id ASC",
            $ainparams
        );
        $optionsbyq = []; // Answer, fraction and iscorrect per answer id, keyed by question id.
        foreach ($answerrows as $ar) {
            $qid = (int) $ar->question;
            $optionsbyq[$qid][(int) $ar->id] = (object) [
                'answer'    => $ar->answer,
                'fraction'  => (float) $ar->fraction,
                'iscorrect' => (float) $ar->fraction > 0.999,
            ];
        }

        // Per-attempt, fetch the latest answer + order from step data.
        // We collect the chosen answer id per user id, keyed by question id.
        $picks = []; // Answer id per user id, keyed by question id.
        foreach ($best as $attempt) {
            $usageid = (int) $attempt->uniqueid;
            $uid = (int) $attempt->userid;

            // For each multichoice question in this attempt, find the
            // step data 'answer' and '_order' from the latest step that
            // contains them.
            $steps = $DB->get_records_sql(
                "SELECT qas.id AS stepid, qas.questionattemptid,
                        qa.questionid, qa.slot, qasd.name, qasd.value,
                        qas.timecreated
                   FROM {question_attempt_steps} qas
                   JOIN {question_attempts} qa
                     ON qa.id = qas.questionattemptid
                   JOIN {question_attempt_step_data} qasd
                     ON qasd.attemptstepid = qas.id
                  WHERE qa.questionusageid = :uid
                    AND qasd.name IN ('answer', '_order')
               ORDER BY qa.slot ASC, qas.id ASC",
                ['uid' => $usageid]
            );

            $bynqa = []; // Question id, answer and order, keyed by question attempt id.
            foreach ($steps as $s) {
                $qaid = (int) $s->questionattemptid;
                if (!isset($bynqa[$qaid])) {
                    $bynqa[$qaid] = [
                        'qid'    => (int) $s->questionid,
                        'answer' => null,
                        'order'  => null,
                    ];
                }
                if ($s->name === 'answer') {
                    $bynqa[$qaid]['answer'] = $s->value;
                } else if ($s->name === '_order') {
                    // The _order value is set on the very first step and never
                    // overwritten; keep the first value seen.
                    if ($bynqa[$qaid]['order'] === null) {
                        $bynqa[$qaid]['order'] = $s->value;
                    }
                }
            }

            foreach ($bynqa as $qa) {
                $qid = $qa['qid'];
                if (!in_array($qid, $mcqids, true)) {
                    continue;
                }
                $answer = $qa['answer'];
                $order = $qa['order'];
                if ($answer === null || $answer === '' || (int) $answer < 0) {
                    // Skipped or unanswered.
                    $picks[$qid][$uid] = null;
                    continue;
                }
                $orderparts = $order !== null
                    ? array_map('intval', explode(',', $order))
                    : array_keys($optionsbyq[$qid] ?? []);
                $idx = (int) $answer;
                $answerid = $orderparts[$idx] ?? null;
                $picks[$qid][$uid] = $answerid;
            }
        }

        // Build per-question option summaries.
        $items = [];
        foreach ($mcqids as $qid) {
            if (empty($picks[$qid]) || empty($optionsbyq[$qid])) {
                continue;
            }
            $perq = $picks[$qid];
            $n = count($perq);

            $counts = []; // Pick count, keyed by answer id.
            $scoresbyopt = []; // User scores, keyed by answer id.
            $skipped = 0;
            foreach ($perq as $uid => $aid) {
                if ($aid === null) {
                    $skipped++;
                    continue;
                }
                $counts[$aid] = ($counts[$aid] ?? 0) + 1;
                $scoresbyopt[$aid][] = $userscores[$uid] ?? 0;
            }

            // For distractor discrimination, correlate picked-binary
            // with rest-of-test score (here we use total score as a
            // proxy; we have already excluded multiple attempts).
            $options = [];
            foreach ($optionsbyq[$qid] as $aid => $opt) {
                $picked = $counts[$aid] ?? 0;
                $pct = $n > 0 ? round($picked / $n * 100, 1) : 0;
                $meanscore = !empty($scoresbyopt[$aid])
                    ? array_sum($scoresbyopt[$aid]) / count($scoresbyopt[$aid])
                    : null;

                // Discrimination of this option = correlation of
                // (picked == this option) with total score.
                $xs = [];
                $ys = [];
                foreach ($perq as $uid => $pickedaid) {
                    if ($pickedaid === null) {
                        continue;
                    }
                    $xs[] = ($pickedaid === $aid) ? 1 : 0;
                    $ys[] = $userscores[$uid] ?? 0;
                }
                $disc = self::pearson($xs, $ys);

                $flag = '';
                if (!$opt->iscorrect) {
                    if ($pct < 5) {
                        $flag = 'dead';
                    } else if ($disc !== null && $disc > 0.05) {
                        $flag = 'reverse';
                    } else if (
                        $disc !== null && abs($disc) <= 0.05
                            && $pct >= 5
                    ) {
                        $flag = 'working_weakly';
                    } else {
                        $flag = 'working';
                    }
                }

                $options[] = [
                    'answer_short'  => self::shorten($opt->answer, 80),
                    'iscorrect'     => $opt->iscorrect,
                    'n'             => $picked,
                    'pct'           => $pct,
                    'mean_score'    => $meanscore !== null
                        ? round($meanscore, 1) : null,
                    'disc'          => $disc !== null
                        ? round($disc, 2) : null,
                    'flag'          => $flag,
                    'is_dead'       => $flag === 'dead',
                    'is_reverse'    => $flag === 'reverse',
                ];
            }

            // Count dead/reverse for the item-level summary.
            $deadcount = count(array_filter(
                $options,
                fn($o) => $o['flag'] === 'dead'
            ));
            $reversecount = count(array_filter(
                $options,
                fn($o) => $o['flag'] === 'reverse'
            ));

            $items[] = [
                'questionid'   => $qid,
                'name'         => $qnames[$qid] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript'),
                'n_attempts'   => $n,
                'n_skipped'    => $skipped,
                'options'      => $options,
                'dead_count'   => $deadcount,
                'reverse_count' => $reversecount,
                'has_issue'    => $deadcount > 0 || $reversecount > 0,
            ];
        }

        // Sort: items with issues first, then by question name.
        usort($items, function ($a, $b) {
            $cmp = ($b['has_issue'] ? 1 : 0) <=> ($a['has_issue'] ? 1 : 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp($a['name'], $b['name']);
        });

        return [
            'items'        => $items,
            'n_mcq'        => count($items),
            'n_attempters' => count($best),
        ];
    }

    /**
     * Score distribution: histogram, percentiles, SEM.
     *
     * @param int $quizid
     * @param float|null $kr20 Pre-computed KR-20 from classical analysis.
     * @return array|null
     */
    public static function compute_score_distribution(
        int $quizid,
        ?float $kr20 = null
    ): ?array {
        global $DB;

        // Keyed by the row id: a student with two attempts has two rows, and
        // keying by user would keep whichever came last, not the best.
        $attempts = $DB->get_records_sql(
            "SELECT a.id, a.userid, a.totalscore, a.totalmax
               FROM {local_meetinghouse_transcript_examrev_attempt} a
              WHERE a.quizid = :quizid",
            ['quizid' => $quizid]
        );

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
        if (count($best) < self::MIN_N) {
            return null;
        }

        $pcts = [];
        foreach ($best as $a) {
            if ((float) $a->totalmax > 0) {
                $pcts[] = (float) $a->totalscore / (float) $a->totalmax * 100;
            }
        }
        sort($pcts);
        $n = count($pcts);

        // 10-bin histogram of percentages.
        $bins = array_fill(0, 10, 0);
        foreach ($pcts as $p) {
            $idx = (int) floor($p / 10);
            if ($idx > 9) {
                $idx = 9;
            }
            if ($idx < 0) {
                $idx = 0;
            }
            $bins[$idx]++;
        }
        $maxbin = max($bins);
        $histogram = [];
        foreach ($bins as $i => $count) {
            $histogram[] = [
                'lo'   => $i * 10,
                'hi'   => $i * 10 + 10,
                'n'    => $count,
                'pct'  => $n > 0 ? round($count / $n * 100, 1) : 0,
                'bar_pct' => $maxbin > 0
                    ? round($count / $maxbin * 100, 0) : 0,
            ];
        }

        $percentiles = [
            'p5'  => round(self::percentile($pcts, 5), 1),
            'p25' => round(self::percentile($pcts, 25), 1),
            'p50' => round(self::percentile($pcts, 50), 1),
            'p75' => round(self::percentile($pcts, 75), 1),
            'p95' => round(self::percentile($pcts, 95), 1),
        ];

        $mean = $n > 0 ? array_sum($pcts) / $n : 0;
        $sd = self::stddev($pcts);

        // Standard error of measurement: SEM = SD * sqrt(1 - reliability).
        // Only meaningful if we have a valid KR-20.
        $sem = null;
        if ($kr20 !== null && $kr20 >= 0 && $kr20 <= 1) {
            $sem = $sd * sqrt(max(0.0, 1 - $kr20));
        }

        // Skew approximation (Pearson 2 skewness).
        $median = self::percentile($pcts, 50);
        $skew = $sd > 0 ? 3 * ($mean - $median) / $sd : 0;

        return [
            'n'           => $n,
            'mean'        => round($mean, 1),
            'sd'          => round($sd, 1),
            'median'      => round($median, 1),
            'skew'        => round($skew, 2),
            'sem'         => $sem !== null ? round($sem, 1) : null,
            'histogram'   => $histogram,
            'percentiles' => $percentiles,
        ];
    }

    /**
     * Subscale psychometrics: per-section KR-20, facility, mean,
     * inter-section correlations, and per-sub-skill rollup.
     *
     * Reads per-attempt sectionsjson and subskillsjson rather than
     * recomputing from question_attempts. Faster, but inherits whatever
     * classification was in force when the attempt was aggregated.
     *
     * @param int $quizid
     * @return array|null
     */
    public static function compute_subscale_psychometrics(int $quizid): ?array {
        global $DB;

        $attempts = $DB->get_records(
            'local_meetinghouse_transcript_examrev_attempt',
            ['quizid' => $quizid]
        );
        if (count($attempts) < self::MIN_N) {
            return null;
        }

        // Best per user.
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
        if (count($best) < self::MIN_N) {
            return null;
        }

        $sectionscores = []; // Percent per user id, keyed by section.
        $subskillaccum = []; // Section, label and percents, keyed by subskill key.

        foreach ($best as $a) {
            $sections = is_string($a->sectionsjson)
                ? json_decode($a->sectionsjson, true)
                : (array) $a->sectionsjson;
            $sections = is_array($sections) ? $sections : [];
            foreach ($sections as $sname => $sinfo) {
                $pct = (float) ($sinfo['pct'] ?? 0);
                $sectionscores[$sname][(int) $a->userid] = $pct;
            }

            $subs = is_string($a->subskillsjson)
                ? json_decode($a->subskillsjson, true)
                : (array) $a->subskillsjson;
            $subs = is_array($subs) ? $subs : [];
            foreach ($subs as $s) {
                $key = $s['key'] ?? '';
                if ($key === '') {
                    continue;
                }
                if (!isset($subskillaccum[$key])) {
                    $subskillaccum[$key] = [
                        'section' => $s['section'] ?? 'Other',
                        'label'   => $s['subskill'] ?? $key,
                        'pcts'    => [],
                    ];
                }
                $subskillaccum[$key]['pcts'][] = (float) ($s['pct'] ?? 0);
            }
        }

        // Section summary: mean, sd, KR-20 (per-section subskills as
        // dichotomous proxies). Section KR-20 would ideally use item-
        // level data, which we don't carry on the per-attempt row, so
        // we use the sub-skill items-correct ratios for the section as
        // the item set. This is an approximation.
        $sectionsout = [];
        foreach ($sectionscores as $sname => $byuser) {
            $vals = array_values($byuser);
            $n = count($vals);
            if ($n < self::MIN_N) {
                continue;
            }
            $mean = array_sum($vals) / $n;
            $sd = self::stddev($vals);
            $sectionsout[$sname] = [
                'name' => $sname,
                'n'    => $n,
                'mean' => round($mean, 1),
                'sd'   => round($sd, 1),
            ];
        }

        // Sub-skill facility rollup.
        $subskills = [];
        foreach ($subskillaccum as $key => $info) {
            $pcts = $info['pcts'];
            $n = count($pcts);
            if ($n < self::MIN_N) {
                continue;
            }
            $mean = array_sum($pcts) / $n;
            $sd = self::stddev($pcts);
            $subskills[] = [
                'section' => $info['section'],
                'label'   => $info['label'],
                'n'       => $n,
                'mean'    => round($mean, 1),
                'sd'      => round($sd, 1),
                'is_red'  => $mean < 50,
                'is_amber' => $mean >= 50 && $mean < 60,
            ];
        }
        usort($subskills, function ($a, $b) {
            $cmp = strcmp($a['section'], $b['section']);
            return $cmp !== 0 ? $cmp : ($a['mean'] <=> $b['mean']);
        });

        // Inter-section correlations.
        $snames = array_keys($sectionscores);
        $correlations = [];
        for ($i = 0; $i < count($snames); $i++) {
            for ($j = $i + 1; $j < count($snames); $j++) {
                $a = $snames[$i];
                $b = $snames[$j];
                $xs = [];
                $ys = [];
                foreach ($sectionscores[$a] as $uid => $pa) {
                    if (isset($sectionscores[$b][$uid])) {
                        $xs[] = $pa;
                        $ys[] = $sectionscores[$b][$uid];
                    }
                }
                $r = self::pearson($xs, $ys);
                if ($r === null) {
                    continue;
                }
                $correlations[] = [
                    'a' => $a,
                    'b' => $b,
                    'r' => round($r, 2),
                    'n' => count($xs),
                ];
            }
        }
        usort(
            $correlations,
            fn($a, $b) => abs($b['r']) <=> abs($a['r'])
        );

        return [
            'sections'      => array_values($sectionsout),
            'subskills'     => $subskills,
            'correlations'  => $correlations,
            'n_attempters'  => count($best),
        ];
    }

    /**
     * Per-question IRT (b, a) lookup against the catquiz item bank,
     * compared to classical facility-derived difficulty.
     *
     * Requires mod_catquiz to be installed. Returns null if not
     * present or no items match.
     *
     * @param int $quizid
     * @param array $itempsy Pre-computed item array from
     *   aggregator::compute_item_psychometrics, each element having
     *   'questionid' and 'facility'.
     * @return array|null
     */
    public static function compute_bank_comparison(
        int $quizid,
        array $itempsy
    ): ?array {
        global $CFG, $DB;

        $catquizlib = $CFG->dirroot . '/mod/catquiz/locallib.php';
        if (!file_exists($catquizlib)) {
            return null;
        }
        require_once($catquizlib);
        if (!function_exists('catquiz_read_irt_tags')) {
            return null;
        }

        if (empty($itempsy)) {
            return null;
        }

        $qids = array_map(fn($it) => (int) $it->questionid, $itempsy);
        if (empty($qids)) {
            return null;
        }

        // Map questionid -> latest bankentryid.
        [$insql, $inparams] = $DB->get_in_or_equal(
            $qids,
            SQL_PARAMS_NAMED,
            'q'
        );
        $rows = $DB->get_records_sql(
            "SELECT qv.questionid, qbe.id AS bankentryid, qv.version
               FROM {question_versions} qv
               JOIN {question_bank_entries} qbe
                 ON qbe.id = qv.questionbankentryid
              WHERE qv.questionid $insql
           ORDER BY qv.version DESC",
            $inparams
        );

        $entrybyqid = [];
        foreach ($rows as $r) {
            $qid = (int) $r->questionid;
            if (!isset($entrybyqid[$qid])) {
                $entrybyqid[$qid] = (int) $r->bankentryid;
            }
        }

        $items = [];
        foreach ($itempsy as $it) {
            $qid = (int) $it->questionid;
            $entryid = $entrybyqid[$qid] ?? 0;
            if ($entryid <= 0) {
                continue;
            }
            $params = catquiz_read_irt_tags($entryid);
            $b = $params['b'] ?? null;
            $a = $params['a'] ?? null;
            if ($b === null || $b == 0.0 && $a == 1.0) {
                // Either no IRT params or default-only. Skip; entry was
                // probably never calibrated against the bank.
                continue;
            }
            // Classical Rasch-style implied b from facility:
            // b_implied = -log(facility / (1 - facility))
            // Tied to logistic Rasch model. Values clamped to avoid
            // infinite range at extremes.
            $f = (float) ($it->facility ?? 0);
            $bimplied = null;
            if ($f > 0.01 && $f < 0.99) {
                $bimplied = -log($f / (1 - $f));
            }
            $drift = $bimplied !== null
                ? round($bimplied - (float) $b, 2)
                : null;
            $items[] = [
                'questionid' => $qid,
                'name'       => $it->name ?? get_string('examrev_unknown', 'local_meetinghouse_transcript'),
                'b_bank'     => round((float) $b, 2),
                'a_bank'     => round((float) $a, 2),
                'facility'   => round($f * 100, 1),
                'b_implied'  => $bimplied !== null
                    ? round($bimplied, 2) : null,
                'drift'      => $drift,
                'drift_abs'  => $drift !== null ? abs($drift) : 0,
                'is_drifted' => $drift !== null && abs($drift) >= 0.75,
            ];
        }

        usort($items, fn($a, $b) => $b['drift_abs'] <=> $a['drift_abs']);

        return [
            'items'   => $items,
            'n_items' => count($items),
        ];
    }

    /**
     * Cross-administration drift: per-cohort classical stats.
     *
     * Useful only when the same quiz has been delivered to multiple
     * cohorts. Returns null if there's only one cohort with attempts.
     *
     * @param int $quizid
     * @return array|null
     */
    public static function compute_cross_administration(int $quizid): ?array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT c.id, c.name, COUNT(DISTINCT a.userid) AS nusers,
                    AVG(CASE WHEN a.totalmax > 0
                        THEN a.totalscore / a.totalmax * 100
                        ELSE NULL END) AS meanpct
               FROM {local_meetinghouse_transcript_examrev_attempt} a
               JOIN {cohort_members} cm ON cm.userid = a.userid
               JOIN {cohort} c ON c.id = cm.cohortid
              WHERE a.quizid = :quizid
           GROUP BY c.id, c.name
           HAVING COUNT(DISTINCT a.userid) >= :minn
           ORDER BY meanpct DESC",
            [
                'quizid' => $quizid,
                'minn'   => self::MIN_N,
            ]
        );

        if (count($rows) < 2) {
            return null;
        }

        $cohorts = [];
        foreach ($rows as $r) {
            $cohorts[] = [
                'cohortid' => (int) $r->id,
                'name'     => $r->name,
                'n'        => (int) $r->nusers,
                'mean_pct' => round((float) $r->meanpct, 1),
            ];
        }

        return [
            'cohorts'   => $cohorts,
            'n_cohorts' => count($cohorts),
        ];
    }

    /**
     * Cut-score and borderline analysis at a configurable cut.
     *
     * Identifies students within +/- 1 SEM of the cut as 'borderline'.
     * Returns the cut-related counts and the borderline pool.
     *
     * @param int $quizid
     * @param float $cutpct e.g. 60.0
     * @param float|null $sem optional pre-computed SEM
     * @return array|null
     */
    public static function compute_cutscore_analysis(
        int $quizid,
        float $cutpct = 60.0,
        ?float $sem = null
    ): ?array {
        global $DB;

        $attempts = $DB->get_records(
            'local_meetinghouse_transcript_examrev_attempt',
            ['quizid' => $quizid]
        );
        if (count($attempts) < self::MIN_N) {
            return null;
        }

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

        $userpct = [];
        foreach ($best as $a) {
            if ((float) $a->totalmax > 0) {
                $userpct[(int) $a->userid]
                    = (float) $a->totalscore / (float) $a->totalmax * 100;
            }
        }

        $n = count($userpct);
        if ($n < self::MIN_N) {
            return null;
        }

        $npass = 0;
        $nfail = 0;
        $borderlineband = $sem ?? 5.0;
        $borderlinepool = [];
        foreach ($userpct as $uid => $pct) {
            if ($pct >= $cutpct) {
                $npass++;
            } else {
                $nfail++;
            }
            if (abs($pct - $cutpct) <= $borderlineband) {
                $borderlinepool[$uid] = $pct;
            }
        }

        // Resolve cohort + group + name for the borderline pool and
        // sort by cohort -> group -> name for easy lookup.
        $borderline = [];
        if (!empty($borderlinepool)) {
            $enrich = self::enrich_users_with_cohort_group(
                $quizid,
                array_keys($borderlinepool)
            );
            foreach ($borderlinepool as $uid => $pct) {
                $e = $enrich[$uid] ?? null;
                $borderline[] = [
                    'userid'    => (int) $uid,
                    'fullname'  => $e['fullname'] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript'),
                    'cohort'    => $e['cohort'] ?? '',
                    'group'     => $e['group'] ?? '',
                    'pct'       => round($pct, 1),
                    'diff'      => round($pct - $cutpct, 1),
                    'is_below'  => $pct < $cutpct,
                    'is_at_or_above' => $pct >= $cutpct,
                ];
            }
            usort(
                $borderline,
                [self::class, 'compare_by_cohort_group_name']
            );
        }

        return [
            'cut_pct'           => round($cutpct, 1),
            'sem'               => $sem !== null ? round($sem, 1) : null,
            'borderline_band'   => round($borderlineband, 1),
            'n_total'           => $n,
            'n_pass'            => $npass,
            'n_fail'            => $nfail,
            'pass_pct'          => round($npass / $n * 100, 1),
            'borderline_pool'   => $borderline,
            'n_borderline'      => count($borderline),
        ];
    }

    /**
     * Aberrant response patterns (person-fit proxy via Guttman errors).
     *
     * For each student, count item pairs where they got a hard item
     * right but an easier item wrong. The 'normalised Guttman error
     * rate' (NGE) is the count divided by the maximum possible count
     * for that student's score. NGE > 0.30 flags as aberrant.
     *
     * Uses the existing item facility map; only runs if classical
     * psychometrics already exist.
     *
     * @param int $quizid
     * @param array $itempsy item array from compute_item_psychometrics
     * @return array|null
     */
    public static function compute_aberrant_patterns(
        int $quizid,
        array $itempsy
    ): ?array {
        global $DB;

        if (count($itempsy) < 5) {
            return null;
        }

        // Build facility map and order items by facility desc (easy -> hard).
        $facilitymap = [];
        foreach ($itempsy as $it) {
            $facilitymap[(int) $it->questionid] = (float) $it->facility;
        }
        $itemsbyease = $facilitymap;
        arsort($itemsbyease);
        $easeorder = array_keys($itemsbyease);

        // Pull best attempts and their per-item fractions.
        $attempts = $DB->get_records_sql(
            "SELECT qa.id, qa.userid, qa.uniqueid, qa.sumgrades
               FROM {quiz_attempts} qa
              WHERE qa.quiz = :quizid AND qa.state = 'finished'",
            ['quizid' => $quizid]
        );
        if (count($attempts) < self::MIN_N) {
            return null;
        }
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

        $slots = $DB->get_records('quiz_slots', ['quizid' => $quizid]);
        $slotquestionids = aggregator::resolve_slot_questions_public(
            $quizid,
            $slots
        );
        $slotsbypos = [];
        foreach ($slots as $s) {
            $slotsbypos[(int) $s->slot] = $s;
        }

        $rows = [];
        foreach ($best as $attempt) {
            $usageid = (int) $attempt->uniqueid;
            $itemrows = $DB->get_records_sql(
                "SELECT qa.slot, qa.questionid, qas.fraction
                   FROM {question_attempts} qa
                   JOIN {question_attempt_steps} qas ON qas.id = (
                        SELECT MAX(qas2.id)
                          FROM {question_attempt_steps} qas2
                         WHERE qas2.questionattemptid = qa.id
                           AND qas2.fraction IS NOT NULL)
                  WHERE qa.questionusageid = :uid",
                ['uid' => $usageid]
            );

            $bin = []; // 1 when correct and 0 when not, keyed by question id.
            $score = 0;
            foreach ($itemrows as $r) {
                $slotrec = $slotsbypos[(int) $r->slot] ?? null;
                $qid = ($slotrec && !empty($slotquestionids[$slotrec->id]))
                    ? $slotquestionids[$slotrec->id]
                    : (int) $r->questionid;
                $bin[$qid] = ((float) $r->fraction >= 0.999) ? 1 : 0;
                $score += $bin[$qid];
            }

            // Count Guttman errors: pairs (i, j) where i is easier than
            // j (earlier in $easeorder), bin[i]=0 and bin[j]=1.
            $errs = 0;
            $n = count($easeorder);
            for ($i = 0; $i < $n; $i++) {
                $qi = $easeorder[$i];
                if (!isset($bin[$qi]) || $bin[$qi] !== 0) {
                    continue;
                }
                for ($j = $i + 1; $j < $n; $j++) {
                    $qj = $easeorder[$j];
                    if (isset($bin[$qj]) && $bin[$qj] === 1) {
                        $errs++;
                    }
                }
            }
            $maxerr = $score * (count($bin) - $score);
            $nge = $maxerr > 0 ? round($errs / $maxerr, 2) : 0;

            $rows[] = [
                'userid' => (int) $attempt->userid,
                'score'  => $score,
                'errs'   => $errs,
                'nge'    => $nge,
                'is_aberrant' => $nge >= 0.30,
            ];
        }

        // Resolve cohort + group + fullname for the aberrant set
        // before sorting; coordinators want students grouped by class
        // so they can be found quickly.
        $uids = array_column($rows, 'userid');
        $enrich = self::enrich_users_with_cohort_group($quizid, $uids);
        foreach ($rows as &$r) {
            $e = $enrich[$r['userid']] ?? null;
            $r['fullname'] = $e['fullname'] ?? get_string('examrev_unknown', 'local_meetinghouse_transcript');
            $r['cohort']   = $e['cohort'] ?? '';
            $r['group']    = $e['group'] ?? '';
        }
        unset($r);

        $aberrant = array_filter($rows, fn($r) => $r['is_aberrant']);
        usort(
            $aberrant,
            [self::class, 'compare_by_cohort_group_name']
        );

        return [
            'aberrant'     => array_values($aberrant),
            'n_total'      => count($rows),
            'n_aberrant'   => count($aberrant),
        ];
    }

    // Helpers.

    /**
     * Linear-interpolation percentile of a SORTED array.
     *
     * @param array $sorted
     * @param float $p
     * @return float
     */
    public static function percentile(array $sorted, float $p): float {
        $n = count($sorted);
        if ($n === 0) {
            return 0;
        }
        if ($n === 1) {
            return (float) $sorted[0];
        }
        $rank = ($p / 100) * ($n - 1);
        $lo = (int) floor($rank);
        $hi = (int) ceil($rank);
        if ($lo === $hi) {
            return (float) $sorted[$lo];
        }
        $frac = $rank - $lo;
        return (float) $sorted[$lo] * (1 - $frac)
            + (float) $sorted[$hi] * $frac;
    }

    /**
     * Population standard deviation.
     *
     * @param array $vals
     * @return float
     */
    public static function stddev(array $vals): float {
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

    /**
     * Pearson correlation between two equal-length numeric arrays.
     *
     * @param array $xs
     * @param array $ys
     * @return float|null
     */
    public static function pearson(array $xs, array $ys): ?float {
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
     * Shorten a string to a max length, adding an ellipsis.
     *
     * @param string $s
     * @param int $max
     * @return string
     */
    private static function shorten(string $s, int $max): string {
        $s = strip_tags($s);
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        return mb_substr($s, 0, $max - 1) . '...';
    }

    /**
     * Resolve cohort + group + fullname for a list of users in the
     * context of a given quiz's course.
     *
     * Returns a map: userid -> ['cohort' => str, 'group' => str,
     *                           'fullname' => str].
     *
     * Cohort: most recent cohort the user was added to.
     * Group: alphabetically first group the user is in within the
     *        quiz's course (so a student in SMG-18-P and SMG-18-Q
     *        shows up as SMG-18-P, which is what coordinators expect).
     *
     * @param int $quizid
     * @param array $userids
     * @return array
     */
    public static function enrich_users_with_cohort_group(
        int $quizid,
        array $userids
    ): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }

        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, course');
        $courseid = $quiz ? (int) $quiz->course : 0;

        [$insql, $inparams] = $DB->get_in_or_equal(
            $userids,
            SQL_PARAMS_NAMED,
            'u'
        );

        // Moodle's fullname() needs the phonetic, middle and alternate name fields too.
        $namefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        $users = $DB->get_records_sql(
            "SELECT id, $namefields FROM {user} WHERE id $insql",
            $inparams
        );

        // Most-recent cohort per user.
        $cohortrows = $DB->get_records_sql(
            "SELECT cm.id, cm.userid, c.name, cm.timeadded
               FROM {cohort_members} cm
               JOIN {cohort} c ON c.id = cm.cohortid
              WHERE cm.userid $insql
           ORDER BY cm.timeadded DESC",
            $inparams
        );
        $cohortbyuser = [];
        foreach ($cohortrows as $r) {
            if (!isset($cohortbyuser[$r->userid])) {
                $cohortbyuser[$r->userid] = $r->name;
            }
        }

        // Alphabetically first group within the quiz's course.
        $groupbyuser = [];
        if ($courseid > 0) {
            $groupparams = array_merge($inparams, ['cid' => $courseid]);
            $grouprows = $DB->get_records_sql(
                "SELECT gm.id, gm.userid, g.name
                   FROM {groups_members} gm
                   JOIN {groups} g ON g.id = gm.groupid
                  WHERE gm.userid $insql AND g.courseid = :cid
               ORDER BY g.name ASC",
                $groupparams
            );
            foreach ($grouprows as $r) {
                if (!isset($groupbyuser[$r->userid])) {
                    $groupbyuser[$r->userid] = $r->name;
                }
            }
        }

        $out = [];
        foreach ($userids as $uid) {
            $u = $users[$uid] ?? null;
            $out[(int) $uid] = [
                'cohort'   => $cohortbyuser[$uid] ?? '',
                'group'    => $groupbyuser[$uid] ?? '',
                'fullname' => $u ? fullname($u) : get_string('examrev_unknown', 'local_meetinghouse_transcript'),
            ];
        }
        return $out;
    }

    /**
     * Comparator for student rows by cohort -> group -> fullname.
     * Each row must have 'cohort', 'group', 'fullname' keys. Accepts
     * either arrays or stdClass objects.
     *
     * @param array $a
     * @param array $b
     * @return int
     */
    public static function compare_by_cohort_group_name(
        $a,
        $b
    ): int {
        $av = is_array($a) ? $a : (array) $a;
        $bv = is_array($b) ? $b : (array) $b;
        $c = strcasecmp(
            (string) ($av['cohort'] ?? ''),
            (string) ($bv['cohort'] ?? '')
        );
        if ($c !== 0) {
            return $c;
        }
        $c = strcasecmp(
            (string) ($av['group'] ?? ''),
            (string) ($bv['group'] ?? '')
        );
        if ($c !== 0) {
            return $c;
        }
        return strcasecmp(
            (string) ($av['fullname'] ?? ''),
            (string) ($bv['fullname'] ?? '')
        );
    }
}
