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
 * Generates LLM commentary for exam review reports, with tier-specific prompts.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Generates LLM commentary for exam review reports, with strict
 * tier-specific system prompts that enforce the information-asymmetry
 * design rule:
 *
 *   - Student / teacher / coordinator tiers may surface STUDENT-LEVEL
 *     patterns (which sub-skills are weak, which students are below
 *     threshold).
 *   - Only the ADMIN tier may surface ITEM-LEVEL or TEST-LEVEL
 *     observations (item miskey suspicion, ceiling-item count, KR-20,
 *     "replace these items" recommendations).
 *
 * Each tier's system prompt includes an explicit deny list of phrases
 * that would leak the wrong kind of information. The LLM never sees the
 * data it shouldn't comment on - the aggregator passes only
 * tier-appropriate aggregates into the user prompt.
 *
 * Calls go to the Anthropic Messages API, and only when a site admin has
 * turned the feature on (it ships off) and entered the school's own API
 * key in local_meetinghouse_transcript/anthropic_api_key; no key ships
 * with the plugin. Students are sent as per-exam codes, never by name.
 * Generation runs asynchronously in the refresh_exam_review scheduled
 * task and is cached in local_meetinghouse_transcript_examrev_commentary.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class commentary {
    /** Commentary written for students. */
    public const TIER_STUDENT     = 'student';
    /** Commentary written for teachers. */
    public const TIER_TEACHER     = 'teacher';
    /** Commentary written for coordinators. */
    public const TIER_COORDINATOR = 'coordinator';
    /** Commentary written for admins. */
    public const TIER_ADMIN       = 'admin';

    /** Messages API endpoint. */
    public const ANTHROPIC_ENDPOINT = 'https://api.anthropic.com/v1/messages';
    /** Messages API version header value. */
    public const ANTHROPIC_VERSION  = '2023-06-01';
    /** Model used when none is configured. */
    public const DEFAULT_MODEL      = 'claude-sonnet-4-6';

    /**
     * Last failure reason from generate(), readable via get_last_error().
     * Populated only when generate() returns null. Surgical replacement for
     * a generic "failed; check logs" notification - the admin tier handler
     * can now show the specific reason without requiring debug log access.
     *
     * @var string|null
     */
    private static ?string $lasterror = null;

    /**
     * The reason the last generate() call failed, or null.
     *
     * @return string|null
     */
    public static function get_last_error(): ?string {
        return self::$lasterror;
    }

    /** @var string Key in a cached body that holds which student each code in the text stands for. */
    public const CODES_KEY = 'mh_student_codes';

    /** @var array Student codes used by the prompt being built: code => userid. */
    private static array $promptcodes = [];

    /**
     * Whether a site admin has turned AI commentary on. It ships off,
     * because generating it sends exam statistics to an outside service.
     */
    public static function is_enabled(): bool {
        return (bool) get_config('local_meetinghouse_transcript', 'examrev_commentary_enabled');
    }

    /**
     * Generate (or refresh) commentary for one (quiz, scope, scopeid, tier).
     *
     * Calls the Anthropic Messages API with the tier-appropriate system
     * prompt and an aggregated user payload. Result is cached in
     * local_meetinghouse_transcript_examrev_commentary keyed by (quiz, scope, scopeid, tier)
     * and returned as a decoded object. Returns null on configuration
     * error or API failure.
     *
     * Currently wired for TIER_ADMIN only. Other tiers will return null
     * pending payload-builder implementations.
     *
     * @param int $quizid
     * @param string $scope student|class|cohort|admin
     * @param int $scopeid userid for student, groupid for class, cohortid for cohort, 0 for admin
     * @param string $tier one of TIER_* constants
     * @return \stdClass|null Decoded JSON body or null on failure.
     */
    public static function generate(int $quizid, string $scope, int $scopeid, string $tier): ?\stdClass {
        global $CFG, $DB;

        self::$lasterror = null;

        if (!self::is_enabled()) {
            self::$lasterror = get_string('examrev_commentary_off', 'local_meetinghouse_transcript');
            return null;
        }
        $apikey = get_config('local_meetinghouse_transcript', 'anthropic_api_key');
        if (empty($apikey)) {
            self::$lasterror = get_string('examrev_commentary_nokey', 'local_meetinghouse_transcript');
            return null;
        }
        $model = get_config('local_meetinghouse_transcript', 'anthropic_model');
        if (empty($model)) {
            $model = self::DEFAULT_MODEL;
        }

        // Assemble the user payload appropriate to the tier.
        self::$promptcodes = [];
        $userpayload = self::build_user_payload($quizid, $scope, $scopeid, $tier);
        if ($userpayload === null) {
            self::$lasterror = get_string('examrev_commentary_nodata', 'local_meetinghouse_transcript');
            return null;
        }

        $body = json_encode([
            'model'      => $model,
            'max_tokens' => 16384,
            'system'     => self::system_prompt_for_tier($tier),
            'messages'   => [
                ['role' => 'user', 'content' => $userpayload],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($body === false || $body === '') {
            self::$lasterror = get_string(
                'examrev_commentary_encodefail',
                'local_meetinghouse_transcript',
                json_last_error_msg()
            );
            return null;
        }

        // Moodle's curl class, so the site's proxy, blocked hosts and allowed ports all apply.
        require_once($CFG->libdir . '/filelib.php');
        $curl = new \curl();
        $curl->setHeader([
            'Content-Type: application/json',
            'x-api-key: ' . $apikey,
            'anthropic-version: ' . self::ANTHROPIC_VERSION,
        ]);
        $response = $curl->post(
            self::ANTHROPIC_ENDPOINT,
            $body,
            ['CURLOPT_TIMEOUT' => 60, 'CURLOPT_CONNECTTIMEOUT' => 20]
        );
        $info = $curl->get_info();
        $httpcode = (int) ($info['http_code'] ?? 0);
        $errno = (int) $curl->get_errno();

        if ($errno !== 0 || !is_string($response) || $httpcode !== 200) {
            // The excerpt ends up in a page notice, so it carries no markup.
            $excerpt = is_string($response) ? strip_tags(substr($response, 0, 400)) : '';
            self::$lasterror = get_string(
                'examrev_commentary_httpfail',
                'local_meetinghouse_transcript',
                (object) ['code' => $httpcode, 'detail' => $excerpt]
            );
            debugging('local_meetinghouse_transcript examreview: Anthropic API call failed. '
                . self::$lasterror, DEBUG_DEVELOPER);
            return null;
        }

        $decoded = json_decode($response);
        if (!$decoded || !isset($decoded->content[0]->text)) {
            self::$lasterror = get_string(
                'examrev_commentary_badreply',
                'local_meetinghouse_transcript',
                strip_tags(substr((string) $response, 0, 400))
            );
            return null;
        }

        // Reject truncated responses outright. Anthropic sets stop_reason
        // = 'max_tokens' when the model ran out of budget mid-output. The
        // resulting partial JSON cannot be repaired reliably and should
        // not be cached as if it were a real generation. Returning null
        // surfaces the failure notification to the admin so they know to
        // raise the limit or shorten the prompt.
        if (
            isset($decoded->stop_reason)
                && $decoded->stop_reason === 'max_tokens'
        ) {
            self::$lasterror = get_string('examrev_commentary_truncated', 'local_meetinghouse_transcript');
            debugging(
                'local_meetinghouse_transcript examreview: ' . self::$lasterror,
                DEBUG_DEVELOPER
            );
            return null;
        }

        $text = $decoded->content[0]->text;

        // Extract the first top-level JSON object from the model's response.
        $text = trim($text);
        // The code fence is written as its character code (x60 is the backtick).
        $text = preg_replace('/^\x60{3}(?:json)?\s*/i', '', $text);
        $text = preg_replace('/\s*\x60{3}\s*$/', '', $text);
        $text = trim($text);

        $first = strpos($text, '{');
        $last  = strrpos($text, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $text = substr($text, $first, $last - $first + 1);
        }

        // Try parsing. If it fails, log the reason and the head of the
        // payload so we can iterate. JSON_THROW_ON_ERROR keeps us from
        // having to interrogate json_last_error.
        $body = null;
        try {
            $body = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            debugging('local_meetinghouse_transcript examreview: model JSON parse failed: '
                . $e->getMessage() . ' :: head=['
                . substr($text, 0, 300) . ']', DEBUG_DEVELOPER);
            // Fallback: surface the raw text so the user at least sees
            // something while we iterate the parser.
            $body = (object) ['summary' => $text];
        }
        if (!is_object($body)) {
            $body = (object) ['summary' => is_string($body) ? $body : $text];
        }

        // The reply refers to students by the codes this prompt used, and a code is a rank
        // in the exam's attempter list on the day of generation. The list moves with every
        // attempt added or purged, so which student each code stood for is saved with the
        // text; reading it back through a later list would name other students.
        unset($body->{self::CODES_KEY});
        $stored = clone $body;
        if (!empty(self::$promptcodes)) {
            $stored->{self::CODES_KEY} = self::$promptcodes;
        }

        // Cache.
        $now = time();
        $existing = $DB->get_record(
            'local_meetinghouse_transcript_examrev_commentary',
            ['quizid' => $quizid, 'scope' => $scope, 'scopeid' => $scopeid, 'tier' => $tier]
        );
        $rec = (object) [
            'quizid'    => $quizid,
            'scope'     => $scope,
            'scopeid'   => $scopeid,
            'tier'      => $tier,
            'bodyjson'  => json_encode($stored),
            'model'     => $model,
            'timegenerated' => $now,
        ];
        if ($existing) {
            $rec->id = $existing->id;
            $DB->update_record('local_meetinghouse_transcript_examrev_commentary', $rec);
        } else {
            $DB->insert_record('local_meetinghouse_transcript_examrev_commentary', $rec);
        }
        return $body;
    }

    /**
     * Build the per-tier user payload string sent to the model.
     * Tier-appropriate aggregates only - the model never sees data
     * outside its information rule.
     *
     * For tier=admin, the payload varies by scope so each subpage can
     * get its own focused summary. Scopes used:
     *
     *   admin             Items page (default) - full item table.
     *   admin_landing     Top-level test stats.
     *   admin_distractors MCQ option-level analysis.
     *   admin_timing      Per-item time and speededness check.
     *   admin_subscales   Section / sub-skill / inter-section r.
     *   admin_bank        Classical vs IRT drift.
     *   admin_cohorts     Cross-administration drift across cohorts.
     *   admin_cutscore    Pass rate and borderline pool at a cut.
     *   admin_aberrant    Person-fit (Guttman-error) outlier students.
     *
     * @param int $quizid
     * @param string $scope
     * @param int $scopeid
     * @param string $tier
     * @return string|null
     */
    private static function build_user_payload(int $quizid, string $scope, int $scopeid, string $tier): ?string {
        global $DB;

        if ($tier !== self::TIER_ADMIN) {
            // Other tiers are stubbed for now; admin is the priority.
            return null;
        }

        $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name, course');
        if (!$quiz) {
            return null;
        }

        switch ($scope) {
            case 'admin_landing':
                return self::build_landing_payload($quizid, $quiz);
            case 'admin_distractors':
                return self::build_distractors_payload($quizid, $quiz);
            case 'admin_timing':
                return self::build_timing_payload($quizid, $quiz);
            case 'admin_subscales':
                return self::build_subscales_payload($quizid, $quiz);
            case 'admin_bank':
                return self::build_bank_payload($quizid, $quiz);
            case 'admin_cohorts':
                return self::build_cohorts_payload($quizid, $quiz);
            case 'admin_cutscore':
                return self::build_cutscore_payload($quizid, $quiz, $scopeid);
            case 'admin_aberrant':
                return self::build_aberrant_payload($quizid, $quiz);
            case 'admin':
            default:
                return self::build_items_payload($quizid, $quiz);
        }
    }

    /**
     * Items payload - the original admin commentary (full item table).
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_items_payload(int $quizid, \stdClass $quiz): ?string {
        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return null;
        }

        $itemlines = [];
        foreach ($psy['items'] as $it) {
            $itemlines[] = sprintf(
                '%-50s | n=%d facility=%.2f disc=%s flags=%s',
                substr($it->name, 0, 50),
                $it->n,
                $it->facility,
                $it->discrimination !== null
                    ? sprintf('%.2f', $it->discrimination)
                    : 'n/a',
                empty($it->flags) ? '-' : implode(',', $it->flags)
            );
        }
        $itemtable = implode("\n", $itemlines);

        return sprintf(
            "Exam: %s (quizid=%d)\n"
            . "Attempts: %d\n"
            . "Items: %d\n"
            . "Mean score: %.1f / %.1f (%.1f%%)\n"
            . "SD score: %.2f points (%.1f%%)\n"
            . "KR-20 reliability: %s\n\n"
            . "Per-item statistics:\n%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2-3 sentence overview of the exam's measurement quality.\n"
            . "  reliability_assessment: short interpretation of the KR-20 value.\n"
            . "  flagged_items: array of {name, issue, recommendation} for items with flags.\n"
            . "  recommendations: 3-5 specific operational actions (replace items, re-key, etc.).\n",
            $quiz->name,
            $quizid,
            $psy['n_attempters'],
            $psy['n_items'],
            $psy['mean_score'],
            $psy['max_possible'],
            $psy['mean_pct'],
            $psy['sd_score'],
            $psy['sd_pct'],
            $psy['kr20'] !== null ? sprintf('%.3f', $psy['kr20']) : 'n/a',
            $itemtable
        );
    }

    /**
     * Landing dashboard - high-level test characterisation.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_landing_payload(int $quizid, \stdClass $quiz): ?string {
        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return null;
        }
        $dist = psychometrics_extended::compute_score_distribution(
            $quizid,
            $psy['kr20']
        );
        $sub = psychometrics_extended::compute_subscale_psychometrics($quizid);

        $sectionlines = [];
        if ($sub !== null && !empty($sub['sections'])) {
            foreach ($sub['sections'] as $s) {
                $sectionlines[] = sprintf(
                    '  %s: n=%d mean=%.1f%% sd=%.1f%%',
                    $s['name'],
                    $s['n'],
                    $s['mean'],
                    $s['sd']
                );
            }
        }
        $sectionblock = !empty($sectionlines)
            ? "Sections:\n" . implode("\n", $sectionlines) . "\n\n"
            : '';

        $histblock = '';
        if ($dist !== null && !empty($dist['histogram'])) {
            $bands = [];
            foreach ($dist['histogram'] as $h) {
                $bands[] = sprintf(
                    '  %d-%d%%: n=%d',
                    $h['lo'],
                    $h['hi'],
                    $h['n']
                );
            }
            $histblock = "Score histogram:\n" . implode("\n", $bands)
                . sprintf(
                    "\n  Percentiles - p5=%.1f%% p25=%.1f%% p50=%.1f%% p75=%.1f%% p95=%.1f%%\n  Skew=%.2f%s\n",
                    $dist['percentiles']['p5'],
                    $dist['percentiles']['p25'],
                    $dist['percentiles']['p50'],
                    $dist['percentiles']['p75'],
                    $dist['percentiles']['p95'],
                    $dist['skew'],
                    $dist['sem'] !== null
                    ? sprintf(' SEM=%.1f', $dist['sem']) : ''
                )
                . "\n";
        }

        return sprintf(
            "Exam: %s (quizid=%d)\n"
            . "Attempts: %d\n"
            . "Items: %d\n"
            . "Mean: %.1f%% (SD %.1f%%)\n"
            . "KR-20: %s\n\n"
            . "%s%s"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2-3 sentence overall characterisation of how this exam went.\n"
            . "  observations: 3-5 bullets covering distribution shape, reliability, section balance, anything notable.\n"
            . "  recommendations: 2-4 next steps for the program admin reviewing this exam.\n",
            $quiz->name,
            $quizid,
            $psy['n_attempters'],
            $psy['n_items'],
            $psy['mean_pct'],
            $psy['sd_pct'],
            $psy['kr20'] !== null ? sprintf('%.3f', $psy['kr20']) : 'n/a',
            $histblock,
            $sectionblock
        );
    }

    /**
     * Distractors - dead/reverse distractors needing attention.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_distractors_payload(int $quizid, \stdClass $quiz): ?string {
        $data = psychometrics_extended::compute_distractor_data($quizid);
        if ($data === null || empty($data['items'])) {
            return null;
        }

        // Focus the prompt on items with issues; clean items get a count only.
        $issuelines = [];
        $cleancount = 0;
        foreach ($data['items'] as $it) {
            if (empty($it['has_issue'])) {
                $cleancount++;
                continue;
            }
            $optlines = [];
            foreach ($it['options'] as $o) {
                $optlines[] = sprintf(
                    '    %s "%s" picked %d (%.1f%%) r=%s %s',
                    $o['iscorrect'] ? '[KEY]' : '     ',
                    substr($o['answer_short'], 0, 50),
                    $o['n'],
                    $o['pct'],
                    $o['disc'] !== null ? sprintf('%.2f', $o['disc']) : 'n/a',
                    $o['flag'] !== '' ? '[' . $o['flag'] . ']' : ''
                );
            }
            $issuelines[] = sprintf(
                "  %s (n=%d):\n%s",
                substr($it['name'], 0, 60),
                $it['n_attempts'],
                implode("\n", $optlines)
            );
        }
        $issueblock = !empty($issuelines)
            ? "Items with distractor issues:\n" . implode("\n\n", $issuelines)
            : 'No items have distractor issues.';

        return sprintf(
            "Exam: %s\n"
            . "Multichoice items analysed: %d\n"
            . "Attempters: %d\n"
            . "Items without issues: %d\n\n"
            . "%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences on the overall health of the distractors.\n"
            . "  observations: 2-4 bullets identifying the most concerning items by name.\n"
            . "  recommendations: 2-4 concrete fixes (e.g., 'Item X: replace option C, picked by only 2%%').\n",
            $quiz->name,
            $data['n_mcq'],
            $data['n_attempters'],
            $cleancount,
            $issueblock
        );
    }

    /**
     * Timing - per-item time + speededness.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_timing_payload(int $quizid, \stdClass $quiz): ?string {
        $data = psychometrics_extended::compute_timing_data($quizid);
        if ($data === null) {
            return null;
        }

        // Top 10 slowest items as the prompt focus.
        $top = array_slice($data['items'], 0, 10);
        $itemlines = [];
        foreach ($top as $it) {
            $itemlines[] = sprintf(
                '  %s pos=%d mean=%.1fs median=%.1fs IQR=%.1f-%.1fs facility=%.1f%%',
                substr($it->name, 0, 50),
                $it->position,
                $it->mean_secs,
                $it->median_secs,
                $it->p25_secs,
                $it->p75_secs,
                $it->facility
            );
        }
        $itemblock = "Top 10 slowest items:\n" . implode("\n", $itemlines);

        $speededness = $data['speededness_drop'];
        $speededstr = $speededness !== null
            ? sprintf('%.1f percentage points', $speededness)
            : 'not computable (too few items)';

        return sprintf(
            "Exam: %s\n"
            . "Attempters: %d\n"
            . "First-quarter vs last-quarter facility drop: %s\n\n"
            . "%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences on pacing and speededness.\n"
            . "  observations: 2-4 bullets - any slow-but-easy or fast-but-hard items, speededness verdict.\n"
            . "  recommendations: 2-3 concrete actions (e.g., extend time, rewrite item X, shorten the test).\n",
            $quiz->name,
            $data['n_attempters'],
            $speededstr,
            $itemblock
        );
    }

    /**
     * Subscales - section + sub-skill summary.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_subscales_payload(int $quizid, \stdClass $quiz): ?string {
        $data = psychometrics_extended::compute_subscale_psychometrics($quizid);
        if ($data === null) {
            return null;
        }

        $seclines = [];
        foreach ($data['sections'] as $s) {
            $seclines[] = sprintf(
                '  %s: n=%d mean=%.1f%% sd=%.1f%%',
                $s['name'],
                $s['n'],
                $s['mean'],
                $s['sd']
            );
        }

        $corlines = [];
        foreach (array_slice($data['correlations'], 0, 6) as $c) {
            $corlines[] = sprintf(
                '  %s vs %s: r=%.2f (n=%d)',
                $c['a'],
                $c['b'],
                $c['r'],
                $c['n']
            );
        }

        $weakest = array_filter(
            $data['subskills'],
            fn($s) => $s['mean'] < 60
        );
        $weaklines = [];
        foreach (array_slice($weakest, 0, 12) as $s) {
            $weaklines[] = sprintf(
                '  [%s] %s: %.1f%% (n=%d)',
                $s['section'],
                $s['label'],
                $s['mean'],
                $s['n']
            );
        }

        return sprintf(
            "Exam: %s\n"
            . "Attempters: %d\n\n"
            . "Sections:\n%s\n\n"
            . "Inter-section correlations (top 6 by |r|):\n%s\n\n"
            . "Weakest sub-skills (mean < 60%%):\n%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2-3 sentences on section balance and any unexpected correlations.\n"
            . "  observations: 3-5 bullets - cross-section patterns, weak sub-skills clustering.\n"
            . "  recommendations: 2-4 instructional priorities for the next term.\n",
            $quiz->name,
            $data['n_attempters'],
            !empty($seclines) ? implode("\n", $seclines) : '  (none)',
            !empty($corlines) ? implode("\n", $corlines) : '  (none)',
            !empty($weaklines) ? implode("\n", $weaklines) : '  (none)'
        );
    }

    /**
     * Bank comparison - classical vs IRT drift.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_bank_payload(int $quizid, \stdClass $quiz): ?string {
        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return null;
        }
        $data = psychometrics_extended::compute_bank_comparison(
            $quizid,
            $psy['items']
        );
        if ($data === null || empty($data['items'])) {
            return null;
        }

        // Focus on drifted items first, then a summary line for the rest.
        $drifted = array_filter(
            $data['items'],
            fn($it) => !empty($it['is_drifted'])
        );
        $undrift = count($data['items']) - count($drifted);

        $lines = [];
        foreach (array_slice($drifted, 0, 15) as $it) {
            $lines[] = sprintf(
                '  %s facility=%.1f%% b_bank=%.2f a_bank=%.2f b_implied=%s drift=%s',
                substr($it['name'], 0, 60),
                $it['facility'],
                $it['b_bank'],
                $it['a_bank'],
                $it['b_implied'] !== null
                    ? sprintf('%.2f', $it['b_implied']) : 'n/a',
                $it['drift'] !== null
                ? sprintf('%+.2f', $it['drift']) : 'n/a'
            );
        }

        return sprintf(
            "Exam: %s\n"
            . "Calibrated items: %d (of which %d show notable drift)\n"
            . "Non-drifted items: %d\n\n"
            . "Drifted items:\n%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences on bank-calibration health.\n"
            . "  observations: 2-4 bullets on which items are drifting and by how much.\n"
            . "  recommendations: 2-3 actions (re-calibrate item X, retire item Y, etc.).\n",
            $quiz->name,
            count($data['items']),
            count($drifted),
            $undrift,
            !empty($lines) ? implode("\n", $lines) : '  (none)'
        );
    }

    /**
     * Cross-cohort summary.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_cohorts_payload(int $quizid, \stdClass $quiz): ?string {
        $data = psychometrics_extended::compute_cross_administration($quizid);
        if ($data === null || empty($data['cohorts'])) {
            return null;
        }
        $lines = [];
        foreach ($data['cohorts'] as $c) {
            $lines[] = sprintf(
                '  %s: n=%d mean=%.1f%%',
                $c['name'],
                $c['n'],
                $c['mean_pct']
            );
        }
        return sprintf(
            "Exam: %s\n"
            . "Cohorts that took this exam:\n%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences comparing cohort performance.\n"
            . "  observations: 2-4 bullets on the spread between cohorts and any outliers.\n"
            . "  recommendations: 1-3 follow-up actions (curriculum review, item review, etc.).\n",
            $quiz->name,
            implode("\n", $lines)
        );
    }

    /**
     * Cut-score summary. Uses scopeid as the integer cut percentage.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @param int $scopeid
     * @return string|null
     */
    private static function build_cutscore_payload(int $quizid, \stdClass $quiz, int $scopeid): ?string {
        $cut = $scopeid > 0 && $scopeid <= 100 ? (float) $scopeid : 60.0;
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
            $cut,
            $sem
        );
        if ($data === null) {
            return null;
        }

        $semstr = $sem !== null
            ? sprintf('%.1f%% (from SD * sqrt(1 - KR-20))', $sem)
            : 'not computable';

        return sprintf(
            "Exam: %s\n"
            . "Cut score: %.1f%%\n"
            . "Total attempters: %d\n"
            . "At or above cut: %d (%.1f%%)\n"
            . "Below cut: %d\n"
            . "Borderline (within +/- %.1f%% of cut): %d\n"
            . "SEM: %s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences on pass-rate and measurement uncertainty at the cut.\n"
            . "  observations: 2-3 bullets on the borderline pool size, any structural concerns.\n"
            . "  recommendations: 1-3 next steps (review borderline attempts, adjust cut, etc.).\n",
            $quiz->name,
            $data['cut_pct'],
            $data['n_total'],
            $data['n_pass'],
            $data['pass_pct'],
            $data['n_fail'],
            $data['borderline_band'],
            $data['n_borderline'],
            $semstr
        );
    }

    /**
     * Aberrant pattern summary.
     *
     * @param int $quizid
     * @param \stdClass $quiz
     * @return string|null
     */
    private static function build_aberrant_payload(int $quizid, \stdClass $quiz): ?string {
        $psy = aggregator::compute_item_psychometrics($quizid);
        if ($psy === null) {
            return null;
        }
        $data = psychometrics_extended::compute_aberrant_patterns(
            $quizid,
            $psy['items']
        );
        if ($data === null) {
            return null;
        }

        // Students leave the site as per-exam codes only (ruling 1, 2026-11-12). generate()
        // saves which student each code stood for, so the reply can be matched back later.
        $lines = [];
        foreach (array_slice($data['aberrant'], 0, 12) as $a) {
            $userid = (int) ($a['userid'] ?? 0);
            $code = report_export::student_code($quizid, $userid);
            if ($userid > 0 && $code !== report_export::CODE_PREFIX . '-anon') {
                self::$promptcodes[$code] = $userid;
            }
            $lines[] = sprintf(
                '  [%s/%s] %s: score=%d errs=%d nge=%.2f',
                $a['cohort'] ?: '-',
                $a['group'] ?: '-',
                $code,
                $a['score'],
                $a['errs'],
                $a['nge']
            );
        }

        return sprintf(
            "Exam: %s\n"
            . "Total attempters: %d\n"
            . "Aberrant (NGE >= 0.30): %d\n\n"
            . "Top flagged students (each shown as an anonymous code; refer to a student only by that code):\n%s\n\n"
            . "Produce a JSON object with these fields:\n"
            . "  summary: 2 sentences on whether aberrant patterns are concerning here.\n"
            . "  observations: 2-3 bullets on the distribution of NGE and any clustering by cohort/group.\n"
            . "  recommendations: 1-2 follow-ups (manual review of attempts, accommodations review).\n"
            . "  Remember: NGE is a SOFT signal. Do NOT accuse students. Frame as 'worth reviewing'.\n",
            $quiz->name,
            $data['n_total'],
            $data['n_aberrant'],
            !empty($lines) ? implode("\n", $lines) : '  (none)'
        );
    }

    /**
     * Get cached commentary for one (quiz, scope, scopeid, tier).
     *
     * @param int $quizid
     * @param string $scope
     * @param int $scopeid
     * @param string $tier
     * @return \stdClass|null
     */
    public static function get_cached(int $quizid, string $scope, int $scopeid, string $tier): ?\stdClass {
        global $DB;
        $row = $DB->get_record(
            'local_meetinghouse_transcript_examrev_commentary',
            ['quizid' => $quizid, 'scope' => $scope, 'scopeid' => $scopeid, 'tier' => $tier]
        );
        if (!$row || empty($row->bodyjson)) {
            return null;
        }
        $body = json_decode($row->bodyjson);
        if (is_object($body)) {
            // Readers get the commentary alone; the saved codes have their own accessor.
            unset($body->{self::CODES_KEY});
        }
        return $body;
    }

    /**
     * Which student each code in a cached commentary stands for, as saved
     * when the commentary was generated.
     *
     * @param int $quizid
     * @param string $scope
     * @param int $scopeid
     * @param string $tier
     * @return array code => userid; empty when the commentary used no codes
     */
    public static function cached_student_codes(int $quizid, string $scope, int $scopeid, string $tier): array {
        global $DB;
        $bodyjson = $DB->get_field(
            'local_meetinghouse_transcript_examrev_commentary',
            'bodyjson',
            ['quizid' => $quizid, 'scope' => $scope, 'scopeid' => $scopeid, 'tier' => $tier]
        );
        return self::student_codes_in($bodyjson === false ? null : (string) $bodyjson);
    }

    /**
     * The saved student codes inside one stored commentary body.
     *
     * @param string|null $bodyjson the bodyjson column of a commentary row
     * @return array code => userid
     */
    public static function student_codes_in(?string $bodyjson): array {
        $body = ($bodyjson === null || $bodyjson === '') ? null : json_decode($bodyjson);
        $codes = [];
        if (is_object($body) && isset($body->{self::CODES_KEY}) && is_object($body->{self::CODES_KEY})) {
            foreach (get_object_vars($body->{self::CODES_KEY}) as $code => $userid) {
                if ((int) $userid > 0) {
                    $codes[(string) $code] = (int) $userid;
                }
            }
        }
        return $codes;
    }

    /**
     * The tier-specific system prompt. Encodes the information-asymmetry
     * rule by enumerating what the model must NOT say at this tier.
     *
     * Stored here (not in lang strings) because correctness depends on
     * exact phrasing - this is a safety boundary, not UI text.
     *
     * @param string $tier
     * @return string
     */
    public static function system_prompt_for_tier(string $tier): string {
        $shared = "You are summarising exam performance data for an English language program. "
            . "Be brief, professional, and constructive. Output VALID JSON only - no prose, no markdown, no code fences. "
            . "Round all percentages to one decimal place. Use sentence case throughout.";

        switch ($tier) {
            case self::TIER_STUDENT:
                return $shared . "\n\n"
                    . "AUDIENCE: the student themselves.\n"
                    . "ALLOWED: their own section-level scores, sub-skill strengths and weaknesses, encouragement.\n"
                    . "FORBIDDEN: peer comparisons, class averages, rank, percentile, "
                    . "specific question numbers, correct answers, references to specific Moodle items "
                    . "or unit numbers, references to other students.";

            case self::TIER_TEACHER:
                return $shared . "\n\n"
                    . "AUDIENCE: the teacher of one class.\n"
                    . "ALLOWED: class-level sub-skill aggregates, identification of struggling sub-skills, "
                    . "students referred to only by the code given in the data, counts below threshold.\n"
                    . "FORBIDDEN: any commentary about the test itself, item quality, item flags, "
                    . "miskey suspicion, item facility, item discrimination, reliability, KR-20, "
                    . "ceiling effects, suggestions to replace or rewrite items, psychometric language. "
                    . "If the data suggests an item is broken, do NOT mention it.";

            case self::TIER_COORDINATOR:
                return $shared . "\n\n"
                    . "AUDIENCE: a coordinator overseeing multiple classes in a cohort.\n"
                    . "ALLOWED: cohort-wide sub-skill patterns, cross-class differences, named classes, "
                    . "instructional priorities for the next unit cycle.\n"
                    . "FORBIDDEN: any commentary about the test itself, item quality, item flags, "
                    . "miskey suspicion, reliability, KR-20, ceiling effects, suggestions to replace items, "
                    . "psychometric language, anything that could be read as criticism of the exam.";

            case self::TIER_ADMIN:
                return $shared . "\n\n"
                    . "AUDIENCE: the program admin (single recipient, privileged).\n"
                    . "ALLOWED: full psychometric analysis - item flags, suspected miskeys, ceiling-item count, "
                    . "KR-20 reliability, discrimination problems, item-bank action recommendations, "
                    . "everything the lower tiers must not see.\n"
                    . "Be direct and operational. The admin uses this to fix the exam before the next administration.";
        }
        return $shared;
    }
}
