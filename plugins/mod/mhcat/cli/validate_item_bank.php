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
 * Item bank validator for CAT Quiz.
 *
 * Standalone CLI tool. Does NOT require Moodle to be installed or bootstrapped;
 * validates a Moodle XML question bank file against suite conventions by
 * direct XML parsing, so a bank can be checked before it is imported.
 *
 * Usage:
 *   php mod/mhcat/cli/validate_item_bank.php path/to/bank.xml [--verbose] [--json]
 *
 * Exits 0 on success (no errors), 1 if any errors found.
 *
 * See mod/mhcat/docs/item-bank-format.md for the full format specification.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

// The script runs without Moodle, so the namespace is what keeps its functions,
// classes and constants out of the global scope.
namespace mod_mhcat\cli;

use SimpleXMLElement;

// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState -- Standalone: a school checks a bank before Moodle sees it.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script is for CLI use only.\n");
    exit(2);
}

// The constants mirror mod/mhcat/docs/item-bank-format.md.

/** CEFR sub-levels of the core table. */
const VALID_CEFR_SUBLEVELS = [
    'Pre-A1-', 'Pre-A1', 'Pre-A1+',
    'A1-', 'A1', 'A1+',
    'A2-', 'A2', 'A2+',
    'B1-', 'B1', 'B1+',
    'B2-', 'B2', 'B2+',
    'C1', 'C2',
];

/** Older banks split C1 and C2; still accepted, never reported. */
const LEGACY_CEFR_SUBLEVELS = ['C1-', 'C1+', 'C2-', 'C2+'];

/** HTML elements a question field may hold; any other "<" is bare text. */
const HTML_ELEMENTS = [
    'a', 'abbr', 'audio', 'b', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col',
    'colgroup', 'dd', 'del', 'div', 'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'h1', 'h2', 'h3',
    'h4', 'h5', 'h6', 'hr', 'i', 'img', 'input', 'ins', 'label', 'li', 'mark', 'ol', 'p', 'pre', 'q',
    'rt', 'ruby', 's', 'section', 'small', 'source', 'span', 'strong', 'sub', 'sup', 'table', 'tbody',
    'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul', 'video',
];

/** Skill values in the standard set. */
const STANDARD_SKILLS = [
    'Grammar', 'Vocabulary', 'Reading', 'Listening', 'Writing', 'Speaking',
];

/** Lowest usual IRT b. */
const IRT_B_MIN = -5.0;
/** Highest usual IRT b. */
const IRT_B_MAX = 4.0;
/** Lowest usual IRT a. */
const IRT_A_MIN = 0.1;
/** Highest usual IRT a. */
const IRT_A_MAX = 3.0;

/** Lowest GSE value. */
const GSE_MIN = 10;
/** Highest GSE value. */
const GSE_MAX = 90;

/**
 * Read the command line options.
 *
 * @param array $argv The script's arguments
 * @return array file, verbose, json and help
 */
function parse_args(array $argv): array {
    $opts = [
        'file'    => null,
        'verbose' => false,
        'json'    => false,
        'help'    => false,
    ];
    for ($i = 1; $i < count($argv); $i++) {
        $a = $argv[$i];
        if ($a === '--verbose' || $a === '-v') {
            $opts['verbose'] = true;
        } else if ($a === '--json') {
            $opts['json'] = true;
        } else if ($a === '--help' || $a === '-h') {
            $opts['help'] = true;
        } else if (!str_starts_with($a, '-')) {
            $opts['file'] = $a;
        } else {
            fwrite(STDERR, "Unknown option: $a\n");
            exit(2);
        }
    }
    return $opts;
}

/**
 * Print the help text.
 */
function print_usage(): void {
    echo <<<USAGE
Usage: php mod/mhcat/cli/validate_item_bank.php path/to/bank.xml [options]

Validates a Moodle XML question bank against NELT Meetinghouse conventions.

Options:
  -v, --verbose   Print per-item details (not just summary + errors)
      --json      Emit machine-readable JSON report
  -h, --help      Show this help

Exit codes:
  0  No errors (warnings may be present)
  1  At least one error found
  2  Script invocation problem (bad args, file not found, XML parse failure)

See mod/mhcat/docs/item-bank-format.md for the full format specification.

USAGE;
}

/**
 * Errors, warnings and info messages found in a bank.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class IssueCollector {
    /** @var array Errors, each item, name and msg. */
    public array $errors = [];
    /** @var array Warnings, each item, name and msg. */
    public array $warnings = [];
    /** @var array Info messages, each item, name and msg. */
    public array $info = [];

    /**
     * Record an error.
     *
     * @param int $itemnum Item number, 0 for the whole file
     * @param string $name Item name
     * @param string $msg Message
     */
    public function error(int $itemnum, string $name, string $msg): void {
        $this->errors[] = ['item' => $itemnum, 'name' => $name, 'msg' => $msg];
    }

    /**
     * Record a warning.
     *
     * @param int $itemnum Item number, 0 for the whole file
     * @param string $name Item name
     * @param string $msg Message
     */
    public function warning(int $itemnum, string $name, string $msg): void {
        $this->warnings[] = ['item' => $itemnum, 'name' => $name, 'msg' => $msg];
    }

    /**
     * Record an info message.
     *
     * @param int $itemnum Item number, 0 for the whole bank
     * @param string $name Item name
     * @param string $msg Message
     */
    public function notice(int $itemnum, string $name, string $msg): void {
        $this->info[] = ['item' => $itemnum, 'name' => $name, 'msg' => $msg];
    }

    /**
     * Number of errors.
     *
     * @return int
     */
    public function total_errors(): int {
        return count($this->errors);
    }

    /**
     * Number of warnings.
     *
     * @return int
     */
    public function total_warnings(): int {
        return count($this->warnings);
    }
}

/**
 * Counts and distributions gathered across a bank.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class BankStats { // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- Standalone: no autoloader.
    /** @var int Items that are not categories. */
    public int $totalitems = 0;
    /** @var int Multichoice items. */
    public int $mcqitems = 0;
    /** @var int Items with an IRT b. */
    public int $itemswithirt = 0;
    /** @var array Strand code => item count. */
    public array $strandcounts = [];
    /** @var array Passage key => item names. */
    public array $passages = [];
    /** @var int Tag and feedback parameter disagreements. */
    public int $disagreements = 0;
    /** @var int Bare "<" characters in HTML fields. */
    public int $barelt = 0;
    /** @var array CEFR sub-level => item count. */
    public array $cefrcounts = [];
    /** @var array Skill => item count. */
    public array $skillcounts = [];
    /** @var array IRT b values. */
    public array $bvalues = [];
    /** @var array IRT a values. */
    public array $avalues = [];
    /** @var array GSE values. */
    public array $gsevalues = [];
    /** @var array Correct-answer position (A to D) => count. */
    public array $answerpositions = [];

    /**
     * Count one CEFR sub-level.
     *
     * @param string $cefr
     */
    public function record_cefr(string $cefr): void {
        $this->cefrcounts[$cefr] = ($this->cefrcounts[$cefr] ?? 0) + 1;
    }

    /**
     * Count one skill.
     *
     * @param string $skill
     */
    public function record_skill(string $skill): void {
        $this->skillcounts[$skill] = ($this->skillcounts[$skill] ?? 0) + 1;
    }
}

/**
 * Parse IRT parameters from generalfeedback HTML the way mod_mhcat does:
 * decode entities, remove only well formed tags, then read the anchors. A
 * bare "<A1" then costs at most the rest of its own paragraph, never the IRT
 * line. Returns ['b' => float|null, 'a' => float|null, 'c' => float|null].
 *
 * @param string $feedback General feedback HTML
 * @return array
 */
function parse_irt_params(string $feedback): array {
    $text = html_entity_decode($feedback, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/<\/?[a-z][a-z0-9]*\b[^>]*>/i', ' ', $text);
    $result = ['b' => null, 'a' => null, 'c' => null];
    foreach (array_keys($result) as $key) {
        if (preg_match('/(?<![A-Za-z0-9_])' . $key . '\s*[=:]\s*(-?\d+(?:\.\d+)?)/', $text, $m)) {
            $result[$key] = (float) $m[1];
        }
    }
    return $result;
}

/**
 * Count bare "<" characters in an HTML field: any "<" that does not open or
 * close a known HTML element or a comment.
 *
 * @param string $html
 * @return int
 */
function count_bare_lt(string $html): int {
    $n = 0;
    if (preg_match_all('/<(\/?)([A-Za-z][A-Za-z0-9]*)?/', $html, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $offset = $hit[0][1];
            if (substr($html, $offset, 4) === '<!--') {
                continue;
            }
            $tag = isset($hit[2]) ? strtolower($hit[2][0]) : '';
            if ($tag === '' || !in_array($tag, HTML_ELEMENTS, true)) {
                $n++;
            }
        }
    }
    return $n;
}

/**
 * Passage fingerprint as mod_mhcat computes it: the longest span between
 * double quotes with 12 or more words, normalized and hashed.
 *
 * @param string $html Question text
 * @return string|null null when no span is long enough
 */
function passage_fingerprint(string $html): ?string {
    $text = html_entity_decode(preg_replace('/<[^>]*>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $best = '';
    $bestwords = 0;
    if (preg_match_all('/["\x{201C}\x{201D}]([^"\x{201C}\x{201D}]+)["\x{201C}\x{201D}]/u', $text, $m)) {
        foreach ($m[1] as $span) {
            $words = preg_match_all('/\S+/u', $span);
            if ($words > $bestwords) {
                $best = $span;
                $bestwords = $words;
            }
        }
    }
    if ($bestwords < 12) {
        return null;
    }
    $norm = preg_replace('/\s+/u', ' ', mb_strtolower(trim($best), 'UTF-8'));
    return 'fp:' . substr(sha1($norm), 0, 32);
}

/**
 * Extract tags from a Moodle XML question element.
 *
 * Returns a list of tag names (string[]). Handles both
 * <tags><tag><text>name</text></tag></tags> (Moodle standard)
 * and <tag>name</tag> variants.
 *
 * @param SimpleXMLElement $question
 * @return array
 */
function extract_tags(SimpleXMLElement $question): array {
    $tags = [];
    if (isset($question->tags->tag)) {
        foreach ($question->tags->tag as $tag) {
            $name = '';
            if (isset($tag->text)) {
                $name = (string) $tag->text;
            } else {
                $name = (string) $tag;
            }
            $name = trim($name);
            if ($name !== '') {
                $tags[] = $name;
            }
        }
    }
    return $tags;
}

/**
 * Find tags matching a prefix and return the value part after the colon.
 *
 * E.g. find_tag_values($tags, 'cefr') returns ['A2', 'A2+'] for tags
 * ['cefr:A2', 'cefr:A2+'].
 *
 * @param array $tags Tag names
 * @param string $prefix Tag prefix without the colon
 * @return array
 */
function find_tag_values(array $tags, string $prefix): array {
    $values = [];
    foreach ($tags as $t) {
        if (stripos($t, $prefix . ':') === 0) {
            $v = substr($t, strlen($prefix) + 1);
            if ($v !== '') {
                $values[] = $v;
            }
        }
    }
    return $values;
}

/**
 * Validate one question and add it to the bank's counts.
 *
 * @param SimpleXMLElement $question
 * @param int $itemnum Position in the file
 * @param IssueCollector $issues
 * @param BankStats $stats
 */
function validate_item(
    SimpleXMLElement $question,
    int $itemnum,
    IssueCollector $issues,
    BankStats $stats
): void {
    $qtype = (string) $question['type'];

    // Skip category/pseudo-questions.
    if ($qtype === 'category') {
        return;
    }

    $stats->totalitems++;

    // Name extraction.
    $name = '';
    if (isset($question->name->text)) {
        $name = trim((string) $question->name->text);
    }
    if ($name === '') {
        $name = "[unnamed #$itemnum]";
        $issues->warning($itemnum, $name, "Item has no <name><text> value.");
    }

    // Type check.
    if ($qtype === 'multichoice') {
        $stats->mcqitems++;
    }

    // Tags.
    $tags = extract_tags($question);
    if (empty($tags)) {
        $issues->warning($itemnum, $name, "Item has no tags: strand, level and parameters then come from fallbacks.");
    }

    // IRT parameters: irt_* tags first, general feedback second.
    $gf = '';
    if (isset($question->generalfeedback->text)) {
        $gf = (string) $question->generalfeedback->text;
    } else if (isset($question->generalfeedback)) {
        $gf = (string) $question->generalfeedback;
    }
    $fromfb = parse_irt_params($gf);
    $fromtags = [];
    foreach (['a', 'b', 'c'] as $k) {
        $v = find_tag_values($tags, 'irt_' . $k);
        $fromtags[$k] = (!empty($v) && is_numeric($v[0])) ? (float) $v[0] : null;
    }
    foreach (['a', 'b', 'c'] as $k) {
        if ($fromtags[$k] !== null && $fromfb[$k] !== null && abs($fromtags[$k] - $fromfb[$k]) > 0.001) {
            $stats->disagreements++;
            $issues->warning($itemnum, $name, sprintf(
                "Tag irt_%s:%s and feedback %s=%s disagree; the tag wins.",
                $k,
                $fromtags[$k],
                $k,
                $fromfb[$k]
            ));
        }
    }
    $b = $fromtags['b'] ?? $fromfb['b'];
    $a = $fromtags['a'] ?? $fromfb['a'];
    if ($b === null) {
        $issues->error($itemnum, $name, "IRT b not found: no irt_b tag and no b= anchor in <generalfeedback>.");
    } else {
        $stats->bvalues[] = $b;
        if ($b < IRT_B_MIN || $b > IRT_B_MAX) {
            $issues->warning(
                $itemnum,
                $name,
                sprintf(
                    "IRT b=%.2f is outside the usual range [%.1f, %.1f]; this may indicate a calibration issue.",
                    $b,
                    IRT_B_MIN,
                    IRT_B_MAX
                )
            );
        }
        $stats->itemswithirt++;
    }
    if ($a !== null) {
        $stats->avalues[] = $a;
        if ($a < IRT_A_MIN || $a > IRT_A_MAX) {
            $issues->warning(
                $itemnum,
                $name,
                sprintf("IRT a=%.2f is outside usual range [%.1f, %.1f].", $a, IRT_A_MIN, IRT_A_MAX)
            );
        }
    } else {
        $issues->notice($itemnum, $name, "IRT a parameter absent; it will default to 1.0.");
    }

    // Bare "<" in HTML fields.
    $fields = [$gf];
    if (isset($question->questiontext->text)) {
        $fields[] = (string) $question->questiontext->text;
    }
    foreach ($question->answer ?? [] as $ans) {
        $fields[] = (string) ($ans->text ?? '');
        $fields[] = (string) ($ans->feedback->text ?? '');
    }
    foreach (['correctfeedback', 'partiallycorrectfeedback', 'incorrectfeedback'] as $f) {
        if (isset($question->$f->text)) {
            $fields[] = (string) $question->$f->text;
        }
    }
    $bare = 0;
    foreach ($fields as $html) {
        $bare += count_bare_lt($html);
    }
    if ($bare > 0) {
        $stats->barelt += $bare;
        $issues->error(
            $itemnum,
            $name,
            "Bare '<' in an HTML field ($bare): write it as &lt; so no parser swallows the text after it."
        );
    }

    // GSE tag.
    $gsevalues = find_tag_values($tags, 'gse');
    foreach ($gsevalues as $gsestr) {
        if (!is_numeric($gsestr)) {
            $issues->warning($itemnum, $name, "GSE value '$gsestr' is not numeric.");
            continue;
        }
        $gse = (float) $gsestr;
        if ($gse < GSE_MIN || $gse > GSE_MAX) {
            $issues->warning(
                $itemnum,
                $name,
                sprintf("GSE value %s is outside range [%d, %d].", $gsestr, GSE_MIN, GSE_MAX)
            );
        }
        $stats->gsevalues[] = $gse;
    }

    // CEFR tag: optional when a GSE is given, because the level comes from the GSE.
    $cefrvalues = find_tag_values($tags, 'cefr');
    if (empty($cefrvalues) && empty($gsevalues)) {
        $issues->warning($itemnum, $name, "No level carrier: neither gse:* nor cefr:* tag found.");
    }
    foreach ($cefrvalues as $cefr) {
        if (in_array($cefr, VALID_CEFR_SUBLEVELS, true)) {
            $stats->record_cefr($cefr);
        } else if (!in_array($cefr, LEGACY_CEFR_SUBLEVELS, true)) {
            $issues->error($itemnum, $name, "CEFR value '$cefr' is not a sub-level of the core table.");
        }
    }

    // Strand carrier: strand:, else skill:.
    $strandvalues = find_tag_values($tags, 'strand');
    $skillvalues = find_tag_values($tags, 'skill');
    if (!empty($strandvalues)) {
        $stats->strandcounts[strtoupper($strandvalues[0])] = ($stats->strandcounts[strtoupper($strandvalues[0])] ?? 0) + 1;
    } else if (!empty($skillvalues)) {
        $stats->strandcounts[strtoupper($skillvalues[0])] = ($stats->strandcounts[strtoupper($skillvalues[0])] ?? 0) + 1;
    } else {
        $issues->notice($itemnum, $name, "No strand:* or skill:* tag: the strand will be the category name.");
    }
    foreach ($skillvalues as $skill) {
        if (in_array($skill, STANDARD_SKILLS, true)) {
            $stats->record_skill($skill);
        } else {
            $issues->notice(
                $itemnum,
                $name,
                "Skill value '$skill' is non-standard. Standard: " . implode(', ', STANDARD_SKILLS)
            );
        }
    }

    // Shared passage.
    $passage = find_tag_values($tags, 'passage');
    $key = !empty($passage) ? $passage[0] : passage_fingerprint((string) ($question->questiontext->text ?? ''));
    if ($key !== null) {
        $stats->passages[$key][] = $name;
    }

    // MCQ-specific checks.
    if ($qtype === 'multichoice') {
        validate_mcq($question, $itemnum, $name, $issues, $stats);
    }
}

/**
 * Multiple-choice-specific validation.
 *
 * - At least one answer marked correct (fraction > 0)
 * - Record correct-answer position for the balance report
 *
 * @param SimpleXMLElement $question
 * @param int $itemnum Position in the file
 * @param string $name Item name
 * @param IssueCollector $issues
 * @param BankStats $stats
 */
function validate_mcq(
    SimpleXMLElement $question,
    int $itemnum,
    string $name,
    IssueCollector $issues,
    BankStats $stats
): void {
    if (!isset($question->answer)) {
        $issues->error($itemnum, $name, "Multichoice item has no <answer> elements.");
        return;
    }

    $answers = [];
    foreach ($question->answer as $ans) {
        $fraction = 0.0;
        if (isset($ans['fraction'])) {
            $fraction = (float) $ans['fraction'];
        }
        $answers[] = ['fraction' => $fraction];
    }

    if (empty($answers)) {
        $issues->error($itemnum, $name, "Multichoice item has no answers.");
        return;
    }

    // Find highest-fraction answer (the correct one, or the most correct).
    $correctidx = null;
    $maxfraction = 0.0;
    foreach ($answers as $i => $a) {
        if ($a['fraction'] > $maxfraction) {
            $maxfraction = $a['fraction'];
            $correctidx = $i;
        }
    }

    if ($correctidx === null || $maxfraction <= 0) {
        $issues->error($itemnum, $name, "Multichoice item has no correct answer (no positive fraction).");
        return;
    }

    // Record position (for the balance report across the whole bank).
    // Track using A/B/C/D letters for the first 4 answer positions.
    if ($correctidx < 4) {
        $letter = chr(ord('A') + $correctidx);
        $stats->answerpositions[$letter] = ($stats->answerpositions[$letter] ?? 0) + 1;
    }
}

/**
 * Checks on the whole file rather than one item.
 *
 * @param string $xmlcontent Raw file contents
 * @param BankStats $stats
 * @param IssueCollector $issues
 */
function bank_level_checks(string $xmlcontent, BankStats $stats, IssueCollector $issues): void {
    // Look for stray <n> tags (the common copy-paste corruption).
    // Real Moodle XML uses <name>, not <n>. A chat environment sometimes
    // renders <name> invisibly and users copy <n> instead.
    // Match <n> that is NOT part of a word (not <name>, not <number>).
    if (preg_match_all('/<n>(?!ame|umber)/', $xmlcontent, $m)) {
        $issues->error(
            0,
            '[file]',
            "Found " . count($m[0]) . " stray <n> tag(s). Moodle XML requires <name>. "
            . "This is a common corruption from chat interfaces rendering <name> invisibly."
        );
    }

    // Answer-position balance (an info-level signal).
    if (!empty($stats->answerpositions) && $stats->mcqitems > 20) {
        $totalpositioned = array_sum($stats->answerpositions);
        if ($totalpositioned > 0) {
            $expectedperpos = $totalpositioned / 4;
            $tolerance = 0.25; // 25% deviation from uniform.
            foreach (['A', 'B', 'C', 'D'] as $pos) {
                $actual = $stats->answerpositions[$pos] ?? 0;
                $ratio = $expectedperpos > 0 ? abs($actual - $expectedperpos) / $expectedperpos : 0;
                if ($ratio > $tolerance) {
                    $pct = $expectedperpos > 0 ? ($actual / $totalpositioned * 100) : 0;
                    $issues->notice(
                        0,
                        '[bank]',
                        sprintf(
                            "Answer position %s used in %d/%d items (%.1f%%); uniform would be 25%%.",
                            $pos,
                            $actual,
                            $totalpositioned,
                            $pct
                        )
                    );
                }
            }
        }
    }
}

/**
 * Print the report as text.
 *
 * @param string $xmlpath The file as given
 * @param BankStats $stats
 * @param IssueCollector $issues
 * @param bool $verbose Include info messages
 */
function print_text_report(
    string $xmlpath,
    BankStats $stats,
    IssueCollector $issues,
    bool $verbose
): void {
    echo "\n=== NELT Meetinghouse item bank validation ===\n";
    echo "File: $xmlpath\n\n";

    // Summary stats.
    echo "Summary:\n";
    echo "  Total items         : {$stats->totalitems}\n";
    echo "  Multichoice items   : {$stats->mcqitems}\n";
    echo "  Items with IRT b    : {$stats->itemswithirt}\n";
    $groups = array_filter($stats->passages, fn($names) => count($names) > 1);
    echo "  Shared passages     : " . count($groups) . " groups holding "
        . array_sum(array_map('count', $groups)) . " items\n";
    echo "  Tag and feedback disagreements: {$stats->disagreements}\n";
    echo "  Bare '<' in HTML    : {$stats->barelt}\n";
    if (!empty($stats->bvalues)) {
        $bmin = min($stats->bvalues);
        $bmax = max($stats->bvalues);
        $bmean = array_sum($stats->bvalues) / count($stats->bvalues);
        echo "  IRT b range         : " . sprintf("%.2f to %.2f (mean %.2f)", $bmin, $bmax, $bmean) . "\n";
    }
    if (!empty($stats->avalues)) {
        $amean = array_sum($stats->avalues) / count($stats->avalues);
        echo "  IRT a mean          : " . sprintf("%.2f", $amean) . "\n";
    }

    // CEFR distribution.
    if (!empty($stats->cefrcounts)) {
        echo "\nCEFR distribution:\n";
        // Sort by the canonical order.
        uksort($stats->cefrcounts, function ($a, $b) {
            $ia = array_search($a, VALID_CEFR_SUBLEVELS, true);
            $ib = array_search($b, VALID_CEFR_SUBLEVELS, true);
            if ($ia === false) {
                $ia = 99;
            }
            if ($ib === false) {
                $ib = 99;
            }
            return $ia <=> $ib;
        });
        foreach ($stats->cefrcounts as $cefr => $n) {
            $bar = str_repeat('#', min(40, (int)($n * 40 / max(1, $stats->totalitems))));
            echo sprintf("  %-8s %4d  %s\n", $cefr, $n, $bar);
        }
    }

    // Strand distribution.
    if (!empty($stats->strandcounts)) {
        echo "\nStrand distribution (strand:, else skill:):\n";
        ksort($stats->strandcounts);
        foreach ($stats->strandcounts as $code => $n) {
            echo sprintf("  %-15s %4d\n", $code, $n);
        }
    }

    // Skill distribution.
    if (!empty($stats->skillcounts)) {
        echo "\nSkill distribution:\n";
        arsort($stats->skillcounts);
        foreach ($stats->skillcounts as $skill => $n) {
            echo sprintf("  %-15s %4d\n", $skill, $n);
        }
    }

    // Answer-position balance.
    if (!empty($stats->answerpositions)) {
        echo "\nCorrect-answer position balance (MCQ):\n";
        $total = array_sum($stats->answerpositions);
        foreach (['A', 'B', 'C', 'D'] as $pos) {
            $n = $stats->answerpositions[$pos] ?? 0;
            $pct = $total > 0 ? ($n / $total * 100) : 0;
            echo sprintf("  %s: %4d  (%.1f%%)\n", $pos, $n, $pct);
        }
    }

    // Issues.
    echo "\n";
    if (!empty($issues->errors)) {
        echo "ERRORS (" . count($issues->errors) . "):\n";
        foreach ($issues->errors as $e) {
            echo "  [#{$e['item']}] {$e['name']}: {$e['msg']}\n";
        }
        echo "\n";
    }

    if (!empty($issues->warnings)) {
        echo "WARNINGS (" . count($issues->warnings) . "):\n";
        foreach ($issues->warnings as $w) {
            echo "  [#{$w['item']}] {$w['name']}: {$w['msg']}\n";
        }
        echo "\n";
    }

    if ($verbose && !empty($issues->info)) {
        echo "INFO (" . count($issues->info) . "):\n";
        foreach ($issues->info as $i) {
            echo "  [#{$i['item']}] {$i['name']}: {$i['msg']}\n";
        }
        echo "\n";
    }

    // Final verdict.
    if ($issues->total_errors() === 0) {
        if ($issues->total_warnings() > 0) {
            echo "PASSED with " . $issues->total_warnings() . " warning(s).\n";
        } else {
            echo "PASSED: no issues.\n";
        }
    } else {
        echo "FAILED: " . $issues->total_errors() . " error(s).\n";
    }
}

/**
 * Print the report as JSON.
 *
 * @param string $xmlpath The file as given
 * @param BankStats $stats
 * @param IssueCollector $issues
 */
function print_json_report(
    string $xmlpath,
    BankStats $stats,
    IssueCollector $issues
): void {
    $report = [
        'file'          => $xmlpath,
        'summary'       => [
            'total_items'       => $stats->totalitems,
            'mcq_items'         => $stats->mcqitems,
            'items_with_irt'    => $stats->itemswithirt,
            'passage_groups'    => count(array_filter($stats->passages, fn($n) => count($n) > 1)),
            'passage_items'     => array_sum(array_map('count', array_filter($stats->passages, fn($n) => count($n) > 1))),
            'disagreements'     => $stats->disagreements,
            'bare_lt'           => $stats->barelt,
        ],
        'strand_counts' => $stats->strandcounts,
        'cefr_counts'   => $stats->cefrcounts,
        'skill_counts'  => $stats->skillcounts,
        'answer_positions' => $stats->answerpositions,
        'errors'        => $issues->errors,
        'warnings'      => $issues->warnings,
        'info'          => $issues->info,
        'verdict'       => $issues->total_errors() === 0 ? 'passed' : 'failed',
    ];
    if (!empty($stats->bvalues)) {
        $report['summary']['b_min']  = min($stats->bvalues);
        $report['summary']['b_max']  = max($stats->bvalues);
        $report['summary']['b_mean'] = array_sum($stats->bvalues) / count($stats->bvalues);
    }
    if (!empty($stats->avalues)) {
        $report['summary']['a_mean'] = array_sum($stats->avalues) / count($stats->avalues);
    }
    echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

$opts = parse_args($argv);

if ($opts['help'] || $opts['file'] === null) {
    print_usage();
    exit($opts['help'] ? 0 : 2);
}

$path = $opts['file'];

if (!is_readable($path)) {
    fwrite(STDERR, "Cannot read file: $path\n");
    exit(2);
}

$xmlcontent = file_get_contents($path);
if ($xmlcontent === false) {
    fwrite(STDERR, "Failed to read file contents: $path\n");
    exit(2);
}

// Parse (with libxml error capture to give useful diagnostics).
libxml_use_internal_errors(true);
$xml = simplexml_load_string($xmlcontent);
if ($xml === false) {
    fwrite(STDERR, "XML parse error in $path:\n");
    foreach (libxml_get_errors() as $err) {
        fwrite(STDERR, sprintf("  line %d: %s\n", $err->line, trim($err->message)));
    }
    exit(2);
}
libxml_clear_errors();

// Root must be <quiz> per Moodle XML convention.
if ($xml->getName() !== 'quiz') {
    fwrite(STDERR, "Root element is <{$xml->getName()}>, expected <quiz>. Not a Moodle XML bank.\n");
    exit(2);
}

$issues = new IssueCollector();
$stats  = new BankStats();

// Bank-level checks (raw text inspection).
bank_level_checks($xmlcontent, $stats, $issues);

// Per-item checks.
$itemnum = 0;
foreach ($xml->question as $q) {
    $itemnum++;
    validate_item($q, $itemnum, $issues, $stats);
}

// Output.
if ($opts['json']) {
    print_json_report($path, $stats, $issues);
} else {
    print_text_report($path, $stats, $issues, $opts['verbose']);
}

// Exit code.
exit($issues->total_errors() === 0 ? 0 : 1);
