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

namespace mod_mhcat;

/**
 * Integrity and effort analysis of a CAT attempt, with a 0-100 confidence score.
 *
 * Detection only: nothing here changes what the candidate sees. The effort
 * rules (rapid answers, long pauses, total time, few answers, the clock) read
 * server times only, because a page clock can be wrong or edited. They are
 * static and take plain arrays so the engine applies them at closing and the
 * simulation harness runs the same code. The rapid-answer rule also decides
 * which answers count toward the level (effort-moderated scoring): a rapid
 * guess is right at about the guessing rate whoever gives it, so scoring it
 * only drags the estimate around.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class integrity_analyzer {
    /** Non-rapid answers needed before rapid ones may be left out of the score. */
    public const MIN_SCORED = 20;

    /**
     * Allowance for whole-second server times. A recorded time is the
     * difference of two whole-second clock readings, so an answer of 2.4 s can
     * record as 3; comparing with half a second of allowance keeps answers at
     * the floor's own whole second on the rapid side.
     */
    public const ROUNDING_ALLOWANCE = 0.5;

    /** Average seconds a question under which a sitting is very fast overall. */
    public const VERY_FAST = 15;

    /** @var object The mhcat instance. */
    protected object $mhcat;

    /** @var object The attempt record. */
    protected object $attempt;

    /** @var array Response records in sequence order, with item difficulty and word count. */
    protected array $responses;

    /** @var array Detected flags with type, severity, detail. */
    protected array $flags = [];

    /** @var float Confidence score 0-100. */
    protected float $confidence = 100.0;

    /**
     * Constructor.
     *
     * @param object $mhcat
     * @param object $attempt
     * @param array $responses Rows of mhcat_responses, ideally joined to mhcat_items
     *     for difficulty and wordcount.
     */
    public function __construct(object $mhcat, object $attempt, array $responses) {
        $this->mhcat = $mhcat;
        $this->attempt = $attempt;
        $resp = array_values($responses);
        usort($resp, fn($x, $y) => ((int) ($x->sequencenumber ?? 0)) <=> ((int) ($y->sequencenumber ?? 0)));
        $this->responses = $resp;
    }

    /**
     * Run all checks.
     *
     * @return object confidence (0-100), flags, severity, effortlevel, effortflags, rapidcount.
     */
    public function analyze(): object {
        $this->flags = [];
        $this->confidence = 100.0;

        if (empty($this->responses)) {
            $result = new \stdClass();
            $result->confidence = 0;
            $result->flags = [['type' => 'no_responses', 'severity' => 'high',
                'detail' => self::text('effort_noanswers', null, 'Started, no answers')]];
            $result->severity = 'high';
            $result->effortlevel = 'high';
            $result->effortflags = 'no_responses';
            $result->rapidcount = 0;
            return $result;
        }

        $answered = count($this->responses);
        $total = self::attempt_total($this->mhcat, $this->attempt);
        $finished = (int) ($this->attempt->timefinished ?? 0) ?: (int) ($this->attempt->timemodified ?? 0);
        $duration = max(0, $finished - (int) ($this->attempt->timestarted ?? 0));
        $effort = self::effort_flags($this->responses, [
            'answered'      => $answered,
            'total'         => $total,
            'minitems'      => (int) ($this->mhcat->minitems ?? 0),
            'stopreason'    => (string) ($this->attempt->stopreason ?? ''),
            'duration'      => $duration,
            'effortscoring' => !isset($this->mhcat->effortscoring) || (int) $this->mhcat->effortscoring,
            'status'        => (string) ($this->attempt->status ?? ''),
        ]);
        foreach ($effort['flags'] as $f) {
            $this->flags[] = $f;
            $this->confidence -= $f['penalty'];
        }

        $this->check_position_bias();
        $this->check_easy_item_accuracy();
        $this->check_theta_trajectory();
        $this->check_person_fit();

        $this->confidence = max(0, min(100, $this->confidence));

        $result = new \stdClass();
        $result->confidence = round($this->confidence);
        $result->flags = array_map(function ($f) {
            unset($f['penalty']);
            return $f;
        }, $this->flags);
        $result->severity = self::max_severity($this->flags);
        $result->effortlevel = $result->severity;
        $result->effortflags = self::flag_codes($this->flags);
        $result->rapidcount = $effort['rapidcount'];
        return $result;
    }

    /**
     * The full length of a sitting: the quota total, else maxitems.
     *
     * @param object $mhcat
     * @param object $attempt
     * @return int
     */
    public static function attempt_total(object $mhcat, object $attempt): int {
        $raw = (string) ($attempt->quotas ?? '') !== '' ? $attempt->quotas : ($mhcat->strandquotas ?? '');
        $sum = 0;
        if (preg_match_all('/:\s*(\d+)/', (string) $raw, $m)) {
            $sum = array_sum(array_map('intval', $m[1]));
        }
        return $sum > 0 ? $sum : (int) ($mhcat->maxitems ?? 0);
    }

    /**
     * Highest severity in a flag list.
     *
     * @param array $flags
     * @return string none, low, medium or high.
     */
    public static function max_severity(array $flags): string {
        $rank = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $out = 'none';
        foreach ($flags as $f) {
            if (($rank[$f['severity']] ?? 0) > $rank[$out]) {
                $out = $f['severity'];
            }
        }
        return $out;
    }

    /**
     * Comma list of flag types with their counts, as stored in effortflags.
     *
     * @param array $flags
     * @return string
     */
    public static function flag_codes(array $flags): string {
        $parts = [];
        foreach ($flags as $f) {
            $parts[] = $f['type'] . (isset($f['count']) ? ':' . (int) $f['count'] : '');
        }
        return substr(implode(',', $parts), 0, 255);
    }

    /**
     * A language string with an English fallback, so the rules still read
     * sensibly before the strings are installed and outside Moodle.
     *
     * @param string $key
     * @param mixed $a
     * @param string $fallback
     * @return string
     */
    protected static function text(string $key, $a, string $fallback): string {
        if (function_exists('get_string_manager') && get_string_manager()->string_exists($key, 'mhcat')) {
            return get_string($key, 'mhcat', $a);
        }
        return $fallback;
    }

    /**
     * Time floor of an item: reading at about 600 words a minute plus a second to click.
     *
     * @param int $words Words in the question and its answers.
     * @return float Seconds.
     */
    public static function rapid_floor(int $words): float {
        return max(3.0, 1.0 + 0.1 * $words);
    }

    /**
     * Server seconds from serve to answer, or null when the row predates server timing.
     *
     * @param object|array $r
     * @return int|null
     */
    public static function seconds($r): ?int {
        $r = (object) $r;
        if (isset($r->seconds)) {
            return (int) $r->seconds;
        }
        if (empty($r->timeserved) || empty($r->timecreated)) {
            return null;
        }
        return max(0, (int) $r->timecreated - (int) $r->timeserved);
    }

    /**
     * Which answers are rapid and which count toward the level.
     *
     * @param array $responses In sequence order; each with seconds (or timeserved and
     *     timecreated) and wordcount.
     * @param bool $effortscoring Leave rapid answers out when enough others remain.
     * @return array rapid (int[] per index), scored (int[] per index), rapidcount,
     *     nonrapid, leftout (bool), mostlyrapid (bool).
     */
    public static function rapid_flags(array $responses, bool $effortscoring): array {
        $rapid = [];
        $count = 0;
        foreach (array_values($responses) as $i => $r) {
            $r = (object) $r;
            $sec = self::seconds($r);
            $israpid = $sec !== null
                && $sec < self::rapid_floor((int) ($r->wordcount ?? 0)) + self::ROUNDING_ALLOWANCE;
            $rapid[$i] = $israpid ? 1 : 0;
            $count += $rapid[$i];
        }
        $n = count($rapid);
        $nonrapid = $n - $count;
        $leftout = $effortscoring && $count > 0 && $nonrapid >= self::MIN_SCORED;
        $scored = [];
        foreach ($rapid as $i => $israpid) {
            $scored[$i] = ($leftout && $israpid) ? 0 : 1;
        }
        $flagged = $count >= 3 && $count >= 0.10 * $n;
        return [
            'rapid'       => $rapid,
            'scored'      => $scored,
            'rapidcount'  => $count,
            'nonrapid'    => $nonrapid,
            'leftout'     => $leftout,
            'mostlyrapid' => $flagged && $nonrapid < self::MIN_SCORED,
        ];
    }

    /**
     * Long pauses: more than max(180 s, 4 times the candidate's own median on that
     * strand so far), using the median once three answers on the strand exist and
     * 300 s before that. A pause never changes the score.
     *
     * @param array $responses In sequence order, each with strand and seconds.
     * @return array pause (int[] per index), count, seconds.
     */
    public static function pause_flags(array $responses): array {
        $bystrand = [];
        $pause = [];
        $count = 0;
        $total = 0;
        foreach (array_values($responses) as $i => $r) {
            $r = (object) $r;
            $sec = self::seconds($r);
            $code = (string) ($r->strand ?? '');
            $own = $bystrand[$code] ?? [];
            $limit = count($own) >= 3
                ? max(180.0, 4.0 * irt\stopping_rule::median($own))
                : 300.0;
            $pause[$i] = ($sec !== null && $sec > $limit) ? 1 : 0;
            if ($pause[$i]) {
                $count++;
                $total += $sec;
            }
            if ($sec !== null) {
                $bystrand[$code][] = $sec;
            }
        }
        return ['pause' => $pause, 'count' => $count, 'seconds' => $total];
    }

    /**
     * The effort flags of section 7.4 of the design.
     *
     * @param array $responses In sequence order.
     * @param array $ctx answered, total, minitems, stopreason, duration (s), effortscoring.
     * @return array flags (each type, severity, detail, count, penalty), rapid, scored, pause, rapidcount.
     */
    public static function effort_flags(array $responses, array $ctx): array {
        $flags = [];
        $answered = (int) $ctx['answered'];
        $total = max($answered, (int) ($ctx['total'] ?? 0));
        $r = self::rapid_flags($responses, (bool) ($ctx['effortscoring'] ?? true));
        $a = (object) ['count' => $r['rapidcount'], 'total' => $answered];
        if ($r['mostlyrapid']) {
            $flags[] = ['type' => 'mostly_rapid', 'severity' => 'high', 'count' => $r['rapidcount'],
                'penalty' => 35, 'detail' => self::text(
                    'effort_mostlyrapid',
                    $a,
                    "Mostly rapid answers: level not reliable ({$a->count} of {$a->total} under the time floor)"
                )];
        } else if ($r['rapidcount'] >= 3 && $r['rapidcount'] >= 0.10 * $answered) {
            $high = $r['rapidcount'] >= 0.25 * $answered;
            $flags[] = ['type' => 'rapid_answers', 'severity' => $high ? 'high' : 'medium',
                'count' => $r['rapidcount'], 'penalty' => $high ? 35 : 15,
                'detail' => $r['leftout']
                    ? self::text(
                        'effort_rapid',
                        $a,
                        "Rapid answers: {$a->count} of {$a->total} under the time floor, left out of the score"
                    )
                    : self::text(
                        'effort_rapid_scored',
                        $a,
                        "Rapid answers: {$a->count} of {$a->total} under the time floor, scored"
                    )];
        }

        $duration = (int) ($ctx['duration'] ?? 0);
        if ($answered > 0 && $duration > 0 && $duration / $answered < self::VERY_FAST) {
            $b = (object) ['seconds' => (int) round($duration / $answered)];
            $flags[] = ['type' => 'very_fast', 'severity' => 'medium', 'count' => $b->seconds,
                'penalty' => 25, 'detail' => self::text(
                    'effort_veryfast',
                    $b,
                    "Very fast overall: {$b->seconds} seconds a question"
                )];
        }

        if ($answered < (int) ($ctx['minitems'] ?? 0)) {
            $b = (object) ['count' => $answered];
            $flags[] = ['type' => 'few_answers', 'severity' => 'medium', 'count' => $answered,
                'penalty' => 10, 'detail' => self::text(
                    'effort_fewanswers',
                    $b,
                    "Few answers: {$answered} answered"
                )];
        }

        $p = self::pause_flags($responses);
        if ($p['count'] > 0) {
            $b = (object) ['count' => $p['count'], 'minutes' => (int) round($p['seconds'] / 60)];
            $medium = $p['seconds'] > 600;
            $flags[] = ['type' => 'long_pauses', 'severity' => $medium ? 'medium' : 'low',
                'count' => $p['count'], 'penalty' => $medium ? 10 : 3,
                'detail' => self::text(
                    'effort_pauses',
                    $b,
                    "Long pauses: {$b->count} questions, {$b->minutes} minutes in all"
                )];
        }

        if (
            in_array((string) ($ctx['stopreason'] ?? ''), ['time_guard', 'time_expired'], true)
                && $answered < $total
        ) {
            $b = (object) ['count' => $answered, 'total' => $total];
            $flags[] = ['type' => 'ended_by_clock', 'severity' => 'low', 'count' => $answered,
                'penalty' => 3, 'detail' => self::text(
                    'effort_clock',
                    $b,
                    "Ended by the clock: {$answered} of {$total} answered"
                )];
        }

        return [
            'flags'      => $flags,
            'rapid'      => $r['rapid'],
            'scored'     => $r['scored'],
            'pause'      => $p['pause'],
            'rapidcount' => $r['rapidcount'],
            'leftout'    => $r['leftout'],
        ];
    }

    /**
     * Check for answer position bias.
     * With 4 shuffled options, each position should be ~25%.
     * Chi-square test against uniform distribution.
     */
    protected function check_position_bias(): void {
        $positions = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
        $counted = 0;

        foreach ($this->responses as $r) {
            $pos = (int) ($r->answerposition ?? -1);
            if ($pos >= 0 && $pos <= 3) {
                $positions[$pos]++;
                $counted++;
            }
        }

        if ($counted < 10) {
            return; // Not enough data.
        }

        $expected = $counted / 4;
        $chi2 = 0;
        foreach ($positions as $observed) {
            $chi2 += (($observed - $expected) ** 2) / $expected;
        }

        // Chi-square critical value for df=3: 7.81 (p=0.05), 11.34 (p=0.01).
        // Also check if any single position exceeds 50%.
        $maxpct = max($positions) / $counted;

        if ($chi2 > 11.34 && $maxpct > 0.50) {
            $dominantpos = array_search(max($positions), $positions);
            $this->flags[] = [
                'type' => 'position_bias',
                'severity' => 'high',
                'detail' => self::text(
                    'integrity_position_high',
                    (object) ['position' => $dominantpos + 1, 'percent' => round($maxpct * 100), 'chi2' => round($chi2, 1)],
                    'Position ' . ($dominantpos + 1) . ' selected ' . round($maxpct * 100)
                    . '% of the time (expected ~25%, chi2=' . round($chi2, 1) . ')'
                ),
            ];
            $this->confidence -= 30;
        } else if ($chi2 > 7.81 && $maxpct > 0.40) {
            $dominantpos = array_search(max($positions), $positions);
            $this->flags[] = [
                'type' => 'position_bias',
                'severity' => 'medium',
                'detail' => self::text(
                    'integrity_position_medium',
                    (object) ['position' => $dominantpos + 1, 'percent' => round($maxpct * 100), 'chi2' => round($chi2, 1)],
                    'Position ' . ($dominantpos + 1) . ' selected ' . round($maxpct * 100)
                    . '% of the time (chi2=' . round($chi2, 1) . ')'
                ),
            ];
            $this->confidence -= 15;
        }
    }

    /**
     * Check accuracy on easy items.
     * Getting the easiest items wrong when random chance predicts ~25% correct
     * is a strong gaming signal.
     */
    protected function check_easy_item_accuracy(): void {
        // Sort responses by difficulty (easiest first).
        $sorted = $this->responses;
        usort($sorted, function ($a, $b) {
            return ((float) ($a->difficulty ?? $a->param_b ?? 0)) <=> ((float) ($b->difficulty ?? $b->param_b ?? 0));
        });

        // Look at the easiest 10 items (or all if fewer).
        $easy = array_slice($sorted, 0, min(10, count($sorted)));
        if (count($easy) < 5) {
            return;
        }

        $easycorrect = 0;
        foreach ($easy as $r) {
            if ((int) $r->correct === 1) {
                $easycorrect++;
            }
        }

        $easypct = $easycorrect / count($easy);

        // With 4-option MCQ, pure guessing gives ~25%.
        // Getting < 15% on the easiest items is very suspicious.
        if ($easypct < 0.15 && count($easy) >= 8) {
            $this->flags[] = [
                'type' => 'easy_items_wrong',
                'severity' => 'high',
                'detail' => self::text(
                    'integrity_easy_high',
                    (object) ['correct' => $easycorrect, 'total' => count($easy), 'percent' => round($easypct * 100)],
                    'Only ' . $easycorrect . '/' . count($easy) . ' correct on the easiest items ('
                    . round($easypct * 100) . '%, below random chance)'
                ),
            ];
            $this->confidence -= 30;
        } else if ($easypct < 0.25 && count($easy) >= 6) {
            $this->flags[] = [
                'type' => 'easy_items_wrong',
                'severity' => 'medium',
                'detail' => self::text(
                    'integrity_easy_medium',
                    (object) ['correct' => $easycorrect, 'total' => count($easy), 'percent' => round($easypct * 100)],
                    $easycorrect . '/' . count($easy) . ' correct on easiest items ('
                    . round($easypct * 100) . '%, at or below random chance)'
                ),
            ];
            $this->confidence -= 15;
        }
    }

    /**
     * Check for sudden theta drops mid-test.
     * If theta starts normal then drops sharply, the student may have
     * started answering incorrectly on purpose.
     */
    protected function check_theta_trajectory(): void {
        if (count($this->responses) < 10) {
            return;
        }

        // Split into first half and second half.
        $mid = (int) floor(count($this->responses) / 2);
        $firsthalf = array_slice($this->responses, 0, $mid);
        $secondhalf = array_slice($this->responses, $mid);

        // Compare accuracy in each half.
        $firstcorrect = 0;
        foreach ($firsthalf as $r) {
            $firstcorrect += (int) $r->correct;
        }
        $secondcorrect = 0;
        foreach ($secondhalf as $r) {
            $secondcorrect += (int) $r->correct;
        }

        $firstacc = count($firsthalf) > 0 ? $firstcorrect / count($firsthalf) : 0;
        $secondacc = count($secondhalf) > 0 ? $secondcorrect / count($secondhalf) : 0;

        // Also check theta values.
        $peaktheta = -99;
        $finaltheta = (float) $this->attempt->currenttheta;
        foreach ($this->responses as $r) {
            $t = (float) ($r->theta_after ?? 0);
            if ($t > $peaktheta) {
                $peaktheta = $t;
            }
        }

        $thetadrop = $peaktheta - $finaltheta;

        // A sharp accuracy drop + theta drop is suspicious.
        if ($firstacc > 0.50 && $secondacc < 0.20 && $thetadrop > 1.0) {
            $this->flags[] = [
                'type' => 'theta_drop',
                'severity' => 'high',
                'detail' => self::text(
                    'integrity_drop_high',
                    (object) ['first' => round($firstacc * 100), 'second' => round($secondacc * 100),
                        'drop' => round($thetadrop, 2)],
                    'Accuracy dropped from ' . round($firstacc * 100) . '% (first half) to ' . round($secondacc * 100)
                    . '% (second half). Theta dropped ' . round($thetadrop, 2) . ' from peak.'
                ),
            ];
            $this->confidence -= 25;
        } else if ($firstacc > 0.45 && ($firstacc - $secondacc) > 0.25 && $thetadrop > 0.5) {
            $this->flags[] = [
                'type' => 'theta_drop',
                'severity' => 'medium',
                'detail' => self::text(
                    'integrity_drop_medium',
                    (object) ['first' => round($firstacc * 100), 'second' => round($secondacc * 100),
                        'drop' => round($thetadrop, 2)],
                    'Accuracy dropped from ' . round($firstacc * 100) . '% to ' . round($secondacc * 100)
                    . '% between halves. Theta dropped ' . round($thetadrop, 2) . '.'
                ),
            ];
            $this->confidence -= 10;
        }
    }

    /**
     * Person-fit check using simplified lz statistic.
     * Checks whether the response pattern fits the IRT model.
     * Getting hard items right but easy items wrong is aberrant.
     */
    protected function check_person_fit(): void {
        if (count($this->responses) < 10) {
            return;
        }

        $theta = (float) $this->attempt->currenttheta;
        $misfitcount = 0;

        foreach ($this->responses as $r) {
            $b = (float) ($r->difficulty ?? $r->param_b ?? 0);
            $correct = (int) $r->correct;

            // Simple check: if theta is much higher than item difficulty,
            // the item should be easy and correct.
            // If theta >> b and answer is wrong, that's unexpected.
            // If theta << b and answer is right, that's also unexpected (but less so for gaming).
            $diff = $theta - $b;

            if ($diff > 1.5 && $correct === 0) {
                // Should be easy, got it wrong.
                $misfitcount++;
            }
            if ($diff < -1.5 && $correct === 1) {
                // Should be hard, got it right -- less concerning individually
                // but contributes to aberrant pattern.
                $misfitcount += 0.5;
            }
        }

        $misfitrate = $misfitcount / count($this->responses);

        if ($misfitrate > 0.30) {
            $this->flags[] = [
                'type' => 'person_misfit',
                'severity' => 'medium',
                'detail' => self::text(
                    'integrity_misfit',
                    (object) ['percent' => round($misfitrate * 100)],
                    'Response pattern does not fit expected model (misfit rate: ' . round($misfitrate * 100)
                    . '%). Easy items wrong, hard items right.'
                ),
            ];
            $this->confidence -= 10;
        }
    }
}
