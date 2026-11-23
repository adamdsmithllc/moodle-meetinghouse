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
 * Parses a question name into its section and sub-skill.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Parses a question name into its section (Listening / Reading / Grammar /
 * Vocabulary) and sub-skill.
 *
 * The loose question naming convention uses dash-delimited segments.
 * Real examples from one exam:
 *
 *   LS1 - EL - TEST - Listening - 03a (holds text) - USA trip - for numbers(4qs)
 *   RW1 - EL - ON TEST - Reading - 02a1 - Danish food (TF)
 *   LS1 - U7 - ON TEST - Past Simple - 02
 *   LS1 - U8 - ON TEST - Because/So - 02a
 *   RW1 - U7 - ON TEST - NT - Count/Uncount - 01a
 *   RW1 - U7 - ON TEST - NT - Grammar - 11 - Determiners
 *   RW1 - U8 - ON TEST - NT - Grammar - 04 - Collocations
 *   RW1 - U8 - ON TEST - Superlatives - 02a
 *   RW1 - ON TEST - U8 - Vocabulary - 06
 *   LS1 - U7 - ON TEST - Key Vocabulary - 01 - DND (4qs)
 *   LS1 - U7 - ON TEST - Irregular Verbs - 03a
 *   LS - U8 - ON TEST - Transport - 03
 *
 * Algorithm:
 *   1. Split on hyphens and en-dashes (both appear in the wild).
 *   2. Drop framing tokens (LS, LS1, RW, RW1, EL, U#, ON TEST, TEST, NT,
 *      DND, copy, "Make value...") and item-index tokens (01, 02a, 03b1).
 *   3. The first remaining segment is the classification segment.
 *   4. Route on the classification segment:
 *        Listening / Reading      -> those sections; sub-skill from a
 *                                    keyword hint elsewhere in the name
 *                                    (numbers, opinions, main ideas, TF,
 *                                    complete, scan, gist).
 *        Vocabulary / Key Vocab.  -> Vocabulary section; sub-skill = the
 *                                    classification segment, with optional
 *                                    topic appendage if a topic word
 *                                    appears later in the name.
 *        Anything else            -> Grammar section; sub-skill = the
 *                                    classification segment verbatim
 *                                    (Past Simple, Because/So, Determiners,
 *                                    Collocations, Count/Uncount, etc.).
 *
 *   The "anything else" fallback intentionally captures any naming
 *   convention drift - new grammar topics introduced over time get
 *   classified correctly without code changes.
 *
 * Items whose names cannot be parsed at all (no recognisable segments,
 * legacy items, hand-typed questions) are bucketed as ('Other', '') and
 * surfaced in the admin report only as a parsing-cleanup signal.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class name_parser {
    /**
     * Tokens that are pure framing - never the classification segment.
     * Compared after normalisation: lowercase, trailing numeric tail stripped.
     * That makes "ON TEST", "ON TEST 1", "ON TEST 2" all match the same
     * "on test" entry, so item writers can disambiguate which exam an item
     * appears on without breaking section detection.
     */
    private const FRAMING_TOKENS = [
        'on test', 'test', 'test only', 'nt', 'dnd', 'copy',
        'exam',
        'el', // The "End-of-Level" exam marker on items shared across units.
        'ml', // The "Mid-Level" exam marker (upper levels).
    ];

    /**
     * Normalise a segment for framing-token comparison: lowercase, strip
     * embedded parenthetical annotations, then strip ALL trailing non-letter
     * characters. The parentheticals come up as item-difficulty markers
     * ("ON TEST (kolay) 1" - Turkish for "easy") or as item-count hints
     * ("People information(6qs)") and would otherwise leave non-letter
     * tails the trailing-strip can't reach past:
     *   "ON TEST 1"           -> "on test"
     *   "ON TEST (kolay) 1"   -> "on test"
     *   "On test 1)"          -> "on test"
     *   "Test (hard) 12:"     -> "test"
     *   "Listening"           -> "listening" (no strip; classifier intact)
     *
     * @param string $seg
     * @return string
     */
    private static function framing_normalise(string $seg): string {
        $s = strtolower(trim($seg));
        $s = preg_replace('/\s*\([^)]*\)\s*/', ' ', $s);
        $s = preg_replace('/\s+/', ' ', $s);
        $s = preg_replace('/[^a-z]+$/', '', $s);
        return trim($s);
    }

    /**
     * Whether a name segment is framing text rather than a classifier.
     *
     * @param string $seg
     * @return bool
     */
    private static function is_framing_token(string $seg): bool {
        return in_array(self::framing_normalise($seg), self::FRAMING_TOKENS, true);
    }

    /**
     * Position marker: a section/order label that appears before the actual
     * classifier in some exam papers. Examples that have appeared in
     * exam banks:
     *   "3 RW1"   - "RW1, item 3"
     *   "2/3 LS1" - "LS1, items 2-3 grouped"
     *   "2 RW1"
     * These are bookkeeping labels, not topics, and must be filtered so the
     * real classifier (Listening / Reading / Past Simple / etc.) is the
     * first kept segment.
     */
    private const POSITION_MARKER_RE = '/^\d+(\/\d+)?\s+(LS|RW)\d*$/i';

    /** Strand prefixes (with optional digit). */
    private const STRAND_RE = '/^(LS|RW)\d*$/i';

    /** Unit token e.g. U7 or U 7. */
    private const UNIT_RE = '/^U\s*\d+$/i';

    /** Item-index token e.g. 01, 02a, 03b1, 04a, 11. */
    private const INDEX_RE = '/^\d{1,3}[a-z]?\d?$/i';

    /**
     * Classifier prefixes that are glued directly to an item index, e.g.
     * "Reading 01b2", "Listening 02a". Only matches when the prefix is
     * immediately followed by digits - prevents false positives on
     * multi-word phrases like "Grammar for Writing".
     */
    private const GLUED_CLASSIFIER_RE =
        '/^(Listening|Reading|Vocabulary|Grammar|Writing|Speaking)\s+\d/i';

    /** Vocabulary classification markers. */
    private const VOCAB_MARKERS = [
        'vocabulary', 'key vocabulary',
    ];

    /**
     * Topic words we recognise as Grammar even when used standalone as
     * the classifier (e.g. "RW1 - U7 - ON TEST - NT - Grammar - 11 - Determiners"
     * vs "LS3 - U6 - TEST ONLY - Verb Forms - 05" - the second one's
     * classifier IS "Verb Forms").
     */
    private const GRAMMAR_TOPIC_HINTS = [
        'past simple', 'present simple', 'present continuous',
        'past continuous', 'superlatives', 'comparatives',
        'irregular verbs', 'count/uncount', 'determiners',
        'because/so', 'collocations', 'verb forms', 'grammar for writing',
        'lang development', 'language development', 'langdev',
        'modals', 'first conditional', 'second conditional',
        'will', 'going to',
        'pre-course writing', 'pre course writing',
        'error correction', 'sentence types', 'parts of a sentence',
        'frequency adverbs', 'prepositions',
        'review of present tense question forms',
        'review of present tense', 'present tense question forms',
        'note taking', 'note completion',
        'relative clauses', 'ellipsis', 'paraphrasing', 'substitution',
    ];

    /** Topics we recognise as Vocabulary when used standalone. */
    private const VOCAB_TOPIC_HINTS = [
        'transport', 'food', 'family', 'jobs', 'places', 'feelings',
        'sports', 'health', 'clothes', 'weather', 'travel',
    ];

    /**
     * Single-letter section codes used by the compact convention, whose
     * second segment is the level code the item writer used:
     *   TEST-B2-GEN-U6-G-RelativeClauses-001
     *   TEST-B2-LS-U6-L-NoteCompletion-001
     *   TEST-B2-RW-U6-R-Detail-002
     */
    private const COMPACT_SECTION_CODES = [
        'G' => 'Grammar',
        'V' => 'Vocabulary',
        'R' => 'Reading',
        'L' => 'Listening',
        'W' => 'Writing',
        'S' => 'Speaking',
    ];

    /**
     * Classify one question name.
     *
     * @param string $name The question name from mdl_question.name.
     * @return array{section:string, subskill:string, subskillkey:string,
     *               unit:?int, strand:?string, parsed:bool}
     */
    public static function classify(string $name): array {
        // Compact format detection: TEST-{level}-... with a U# segment
        // followed by a single-letter section code. Any level code counts,
        // so banks written before and after the move to CEFR codes parse
        // the same way; spaced names go to the loose parser.
        if (preg_match('/^TEST-[^\s-]+-/i', $name) && preg_match('/-U\d+-[GVRLWS]-/i', $name)) {
            return self::classify_compact($name);
        }

        return self::classify_loose($name);
    }

    /** Compact-format grammar topics that all belong to the cohesion cluster. */
    private const COHESION_TOPICS = [
        'relative clauses', 'ellipsis', 'substitution', 'paraphrasing',
        'reference', 'lexical chains',
    ];

    /**
     * Compact convention: TEST-{level}-{strand}-U#-{section}-{topic}-{idx}
     * where {strand} is GEN/LS/RW, {section} is one of G/V/R/L/W/S, and
     * {topic} is a CamelCase or compound identifier.
     *
     * Vocabulary items are aggregated into one "Vocabulary (Unit N)"
     * bucket per unit, rather than reporting one row per word. Grammar
     * topics in the COHESION_TOPICS cluster collapse into a single
     * "Discourse cohesion" bucket. This produces a professional,
     * presentable report at IELTS level where the per-word resolution
     * isn't useful for review-session planning.
     *
     * @param string $name
     * @return array
     */
    private static function classify_compact(string $name): array {
        $parts = explode('-', $name);
        if (count($parts) < 6) {
            return self::unparsed_result(null, null);
        }

        $unit = null;
        $strand = null;
        $section = null;
        $topic = null;

        foreach ($parts as $i => $p) {
            if (preg_match('/^U(\d+)$/i', $p, $m)) {
                $unit = (int) $m[1];
                $sectionidx = $i + 1;
                $topicidx = $i + 2;
                if (
                    isset($parts[$sectionidx])
                        && isset(self::COMPACT_SECTION_CODES[strtoupper($parts[$sectionidx])])
                ) {
                    $section = self::COMPACT_SECTION_CODES[strtoupper($parts[$sectionidx])];
                    if (isset($parts[$topicidx])) {
                        $topic = self::humanise_camelcase($parts[$topicidx]);
                    }
                }
                break;
            }
            if (in_array(strtoupper($p), ['LS', 'RW'], true)) {
                $strand = strtoupper($p);
            }
        }

        if ($section === null) {
            return self::unparsed_result($unit, $strand);
        }

        // Vocabulary -> one bucket per unit, regardless of which specific
        // word the item tested. Upper-level vocabulary items target individual
        // lexical points; reporting "Sophisticated 25%, Aesthetic 50%"
        // misreads as a list of mistakes rather than a vocabulary skill
        // signal. One "Vocabulary (Unit N)" row tells the teacher what
        // they need: how the class is doing on the unit's lexical resource.
        if ($section === 'Vocabulary') {
            $sub = $unit !== null
                ? 'Vocabulary (Unit ' . $unit . ')'
                : 'Vocabulary';
            return self::build('Vocabulary', $sub, $unit, $strand);
        }

        // Grammar -> cohesion cluster gets its own bucket; everything
        // else keeps the per-topic breakdown so unit-specific weaknesses
        // surface (e.g. Conditionals).
        if (
            $section === 'Grammar' && $topic !== null
                && in_array(strtolower($topic), self::COHESION_TOPICS, true)
        ) {
            return self::build('Grammar', 'Discourse cohesion', $unit, $strand);
        }

        $sub = $topic ?? 'general';
        if ($section === 'Reading' || $section === 'Listening') {
            $sub = $topic ?? lcfirst($section) . ' (general)';
        }

        return self::build($section, $sub, $unit, $strand);
    }

    /**
     * Convert a CamelCase or compound identifier to a readable label.
     * "RelativeClauses" -> "Relative Clauses"
     * "NoteCompletion"  -> "Note Completion"
     * "RenewableEnergy" -> "Renewable Energy"
     *
     * @param string $s
     * @return string
     */
    private static function humanise_camelcase(string $s): string {
        // Insert a space before each capital letter that follows a lowercase.
        $spaced = preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $s);
        return $spaced;
    }

    /**
     * Build an "unparsed" result while still preserving any harvested unit/strand.
     *
     * @param int|null $unit
     * @param string|null $strand
     * @return array
     */
    private static function unparsed_result(?int $unit, ?string $strand): array {
        return [
            'section'     => 'Other',
            'subskill'    => '',
            'subskillkey' => 'other',
            'unit'        => $unit,
            'strand'      => $strand,
            'parsed'      => false,
        ];
    }

    /**
     * Loose format: dash-separated segments with whitespace around the
     * dashes. Each segment may carry framing tokens, item indices, or
     * the actual classifier. See class-level docblock for examples.
     *
     * @param string $name
     * @return array
     */
    private static function classify_loose(string $name): array {
        $strand = null;
        $unit = null;

        // Walk the original tokens before normalisation to harvest the
        // strand (LS/RW) and unit number for context.
        if (preg_match('/\b(LS|RW)\d*\b/i', $name, $m)) {
            $strand = strtoupper($m[1]);
        }
        if (preg_match('/\bU\s*(\d+)\b/i', $name, $m)) {
            $unit = (int) $m[1];
        }

        // Normalise dashes (en-dash, em-dash) to ASCII hyphens, then split.
        $normalised = str_replace(["\u{2013}", "\u{2014}"], '-', $name);
        $segments = array_map('trim', explode('-', $normalised));

        // Drop framing/index tokens and empties.
        $kept = [];
        $skipnext = false;
        foreach ($segments as $i => $seg) {
            if ($skipnext) {
                $skipnext = false;
                continue;
            }
            if ($seg === '') {
                continue;
            }
            // The pair "pre" + "course writing" comes from splitting "pre-course writing"
            // on the internal hyphen. Merge it back.
            if (
                strtolower($seg) === 'pre' && isset($segments[$i + 1])
                    && stripos($segments[$i + 1], 'course writing') !== false
            ) {
                $kept[] = 'pre-course writing';
                $skipnext = true;
                continue;
            }
            if (preg_match(self::STRAND_RE, $seg)) {
                continue;
            }
            if (preg_match(self::UNIT_RE, $seg)) {
                continue;
            }
            if (preg_match(self::INDEX_RE, $seg)) {
                continue;
            }
            if (preg_match(self::POSITION_MARKER_RE, $seg)) {
                continue;
            }
            if (self::is_framing_token($seg)) {
                continue;
            }
            // Keep "Make value 3 in quiz" and similar editorial notes out.
            if (preg_match('/^make value/i', $seg)) {
                continue;
            }
            $kept[] = $seg;
        }

        if (empty($kept)) {
            return [
                'section'     => 'Other',
                'subskill'    => '',
                'subskillkey' => 'other',
                'unit'        => $unit,
                'strand'      => $strand,
                'parsed'      => false,
            ];
        }

        $classifier = $kept[0];
        $rest = array_slice($kept, 1);
        $resttext = strtolower(implode(' ', $rest));

        // Strip parenthetical context first - "Listening (China festival
        // holds text) 13a1" becomes "Listening 13a1" so the glued-strand
        // detector can fire. We keep the parenthetical content visible
        // to the sub-skill detector via the full $name argument.
        $classifier = preg_replace('/\s*\([^)]*\)\s*/', ' ', $classifier);
        $classifier = trim(preg_replace('/\s+/', ' ', $classifier));

        // Detect glued strand classifiers like "Reading 01b2", "Listening 02a".
        $classlow = strtolower($classifier);
        if (preg_match(self::GLUED_CLASSIFIER_RE, $classifier, $m)) {
            $classifier = $m[1];
            $classlow = strtolower($classifier);
        }

        $low = $classlow;

        // Route 1: Listening.
        if ($low === 'listening') {
            return self::build(
                'Listening',
                self::detect_listening_subskill($resttext, $name),
                $unit,
                $strand
            );
        }

        // Route 2: Reading.
        if ($low === 'reading') {
            return self::build(
                'Reading',
                self::detect_reading_subskill($resttext, $name),
                $unit,
                $strand
            );
        }

        // Route 3: Vocabulary markers (Vocabulary / Key Vocabulary).
        if (in_array($low, self::VOCAB_MARKERS, true)) {
            $sub = $classifier;
            if ($low === 'vocabulary' && !empty($rest)) {
                foreach ($rest as $r) {
                    $rlow = strtolower(trim($r));
                    if ($rlow === '' || preg_match('/^\d/', $r)) {
                        continue;
                    }
                    if (strlen($r) <= 1) {
                        continue;
                    }
                    // If the next meaningful segment IS just "Key Vocabulary",
                    // promote it to the classifier rather than nesting.
                    if (in_array($rlow, self::VOCAB_MARKERS, true)) {
                        $sub = $r;
                    } else {
                        $sub = $classifier . ' (' . $r . ')';
                    }
                    break;
                }
            }
            return self::build('Vocabulary', $sub, $unit, $strand);
        }

        // Route 4: literal "Grammar" classification - the topic is the
        // next non-index segment (e.g. "...NT - Grammar - 11 - Determiners").
        if ($low === 'grammar' && !empty($rest)) {
            foreach ($rest as $r) {
                if (!preg_match(self::INDEX_RE, $r) && strlen($r) > 1) {
                    return self::build('Grammar', $r, $unit, $strand);
                }
            }
            return self::build('Grammar', 'general', $unit, $strand);
        }

        // Route 5: known vocabulary topic words used as the classifier.
        if (in_array($low, self::VOCAB_TOPIC_HINTS, true)) {
            return self::build('Vocabulary', $classifier, $unit, $strand);
        }

        // Route 6: known grammar topic words used as the classifier.
        // Match with str_contains because some topics are multi-word
        // and the classifier might be slightly punctuation-different.
        foreach (self::GRAMMAR_TOPIC_HINTS as $topic) {
            if ($low === $topic || str_contains($low, $topic)) {
                return self::build('Grammar', $classifier, $unit, $strand);
            }
        }

        // Route 7 (fallback): assume it's a grammar topic we haven't seen.
        // Better than tagging it Other - the writer used a topic name as
        // the classifier, which is the established Grammar pattern. The
        // admin tier can surface unfamiliar topics as parser-cleanup signals.
        return self::build('Grammar', $classifier, $unit, $strand);
    }

    /**
     * The classification array for one question.
     *
     * @param string $section
     * @param string $subskill
     * @param int|null $unit
     * @param string|null $strand
     * @return array
     */
    private static function build(
        string $section,
        string $subskill,
        ?int $unit,
        ?string $strand
    ): array {
        return [
            'section'     => $section,
            'subskill'    => $subskill,
            'subskillkey' => self::canonicalise($section . '_' . $subskill),
            'unit'        => $unit,
            'strand'      => $strand,
            'parsed'      => true,
        ];
    }

    /**
     * Convert a free-text label to a stable canonical key.
     *
     * @param string $s
     * @return string
     */
    public static function canonicalise(string $s): string {
        $s = strtolower($s);
        $s = preg_replace('/[^a-z0-9]+/', '_', $s);
        return trim($s, '_');
    }

    /**
     * The listening subskill a question name points to.
     *
     * @param string $resttext
     * @param string $fullname
     * @return string
     */
    private static function detect_listening_subskill(string $resttext, string $fullname): string {
        $combined = strtolower($fullname . ' ' . $resttext);
        if (str_contains($combined, 'numbers')) {
            return 'listening for specific information (numbers)';
        }
        if (str_contains($combined, 'opinions')) {
            return 'listening for opinion or detail';
        }
        if (str_contains($combined, 'note taking') || str_contains($combined, 'note completion')) {
            return 'listening for note-taking';
        }
        if (str_contains($combined, 'counter argument')) {
            return 'listening for counter-arguments';
        }
        if (str_contains($combined, 'put ideas in order')) {
            return 'listening for sequence';
        }
        if (str_contains($combined, 'detail')) {
            return 'listening for detail';
        }
        if (str_contains($combined, 'gist')) {
            return 'listening for gist';
        }
        return 'listening (general)';
    }

    /**
     * The reading subskill a question name points to.
     *
     * @param string $resttext
     * @param string $fullname
     * @return string
     */
    private static function detect_reading_subskill(string $resttext, string $fullname): string {
        $combined = strtolower($fullname . ' ' . $resttext);
        if (str_contains($combined, 'main idea') || str_contains($combined, 'skimming')) {
            return 'reading for main ideas';
        }
        if (str_contains($combined, '(tf)') || str_contains($combined, 'true/false')) {
            return 'reading true/false';
        }
        if (str_contains($combined, 'short answer')) {
            return 'reading short-answer detail';
        }
        if (str_contains($combined, "writer's opinion") || str_contains($combined, 'writers opinion')) {
            return "reading for writer's opinion";
        }
        if (str_contains($combined, 'context')) {
            return 'reading in context';
        }
        if (str_contains($combined, 'complete')) {
            return 'reading for detail (completion)';
        }
        if (str_contains($combined, 'detail')) {
            return 'reading for detail';
        }
        if (str_contains($combined, 'scan')) {
            return 'reading scanning';
        }
        return 'reading (general)';
    }
}
