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

use local_meetinghouse_core\cefr_mapper as gse_scale;

/**
 * The activity's item bank: import, metadata, parameters and parameter upload.
 *
 * Tags are read first because the bank's authoring notes name them as the
 * machine-readable carrier that a calibration refit rewrites, and they do not
 * pass through HTML. General feedback stays as the fallback for banks that
 * carry parameters only there. The question's own category name is the
 * strand of last resort, so an untagged bank still balances by its folders.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class item_bank {
    /**
     * Status of an item taken out of the pool by hand. The row stays: the sitting
     * that has it on screen still finds it, past answers keep it, and the next
     * sync does not bring it back as a new item.
     */
    public const STATUS_REMOVED = 3;

    /** Most strand codes and quota total a setting may hold. */
    public const MAX_QUOTA_TOTAL = 200;

    /** Words a quoted span needs before it counts as a shared passage. */
    public const PASSAGE_WORDS = 12;

    // Quotas.

    /**
     * Parse a quota setting such as "G:17, V:17, R:17".
     *
     * @param string $raw
     * @return int[] Code => quota in typed order; empty for a blank setting.
     * @throws \moodle_exception err_quotasyntax, err_quotaduplicate, err_quotarange, err_quotatotal
     */
    public static function parse_quotas(string $raw): array {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,\r\n]+/', $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!preg_match('/^([A-Za-z0-9_-]{1,20})\s*:\s*(\d+)$/', $part, $m)) {
                throw new \moodle_exception('err_quotasyntax', 'mhcat', '', s($part));
            }
            $code = strtoupper($m[1]);
            $n = (int) $m[2];
            if (isset($out[$code])) {
                throw new \moodle_exception('err_quotaduplicate', 'mhcat', '', s($code));
            }
            if ($n < 1 || $n > 100) {
                throw new \moodle_exception('err_quotarange', 'mhcat', '', s($code));
            }
            $out[$code] = $n;
        }
        if (array_sum($out) > self::MAX_QUOTA_TOTAL) {
            throw new \moodle_exception('err_quotatotal', 'mhcat', '', self::MAX_QUOTA_TOTAL);
        }
        return $out;
    }

    /**
     * Canonical form of a quota list.
     *
     * @param int[] $quotas
     * @return string 'G:17,V:17,R:17'
     */
    public static function normalize_quotas(array $quotas): string {
        $parts = [];
        foreach ($quotas as $code => $n) {
            $parts[] = strtoupper((string) $code) . ':' . (int) $n;
        }
        return implode(',', $parts);
    }

    /**
     * Quotas of an activity or attempt, or [] for one pool. Never throws:
     * a stored value was validated on save.
     *
     * @param string|null $raw
     * @return int[]
     */
    public static function quotas_or_empty(?string $raw): array {
        try {
            return self::parse_quotas((string) $raw);
        } catch (\moodle_exception $e) {
            return [];
        }
    }

    /**
     * Highest item GSE a ceiling lets into the pool: the top of the band
     * after the ceiling (84 for B2), or null for no limit.
     *
     * @param string|null $ceiling
     * @return float|null
     */
    public static function pool_max_gse(?string $ceiling): ?float {
        $ceiling = gse_scale::normalize_ceiling($ceiling);
        if ($ceiling === null) {
            return null;
        }
        $next = gse_scale::next_band($ceiling);
        $max = null;
        foreach (gse_scale::get_table() as $row) {
            if ($row['band'] === $next) {
                $max = max((float) $max, (float) $row['gse_max']);
            }
        }
        return $max;
    }

    // Reading one question.

    /**
     * Strand code from a raw value: upper case, at most 20 of [A-Z0-9_-].
     *
     * @param string $raw
     * @return string
     */
    public static function clean_strand(string $raw): string {
        return substr(strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $raw)), 0, 20);
    }

    /**
     * Split tag names into key => value on the first ':' or '='. Keys are
     * lower-cased; values keep their case.
     *
     * @param string[] $rawnames
     * @return array key => value (first one wins)
     */
    public static function split_tags(array $rawnames): array {
        $out = [];
        foreach ($rawnames as $name) {
            if (!preg_match('/^\s*([^:=]+?)\s*[:=]\s*(.*?)\s*$/', (string) $name, $m)) {
                continue;
            }
            $key = strtolower($m[1]);
            if (!isset($out[$key])) {
                $out[$key] = $m[2];
            }
        }
        return $out;
    }

    /**
     * Read b, a and c from general feedback without strip_tags(): a bare "<A1"
     * then costs at most the rest of its own paragraph, never the IRT line.
     *
     * @param string $html
     * @return array b, a, c each float or null
     */
    public static function parse_feedback(string $html): array {
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/<\/?[a-z][a-z0-9]*\b[^>]*>/i', ' ', $text);
        $out = ['b' => null, 'a' => null, 'c' => null];
        foreach (array_keys($out) as $key) {
            if (preg_match('/(?<![A-Za-z0-9_])' . $key . '\s*[=:]\s*(-?\d+(?:\.\d+)?)/', $text, $m)) {
                $out[$key] = (float) $m[1];
            }
        }
        return $out;
    }

    /**
     * Plain text of an HTML fragment.
     *
     * @param string $html
     * @return string
     */
    public static function plain(string $html): string {
        $text = preg_replace('/<[^>]*>/', ' ', $html);
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Words in a text.
     *
     * @param string $text
     * @return int
     */
    public static function count_words(string $text): int {
        return (int) preg_match_all('/\S+/u', $text);
    }

    /**
     * Passage fingerprint: the longest span between straight or curly double
     * quotes that has 12 or more words, normalized and hashed.
     *
     * @param string $text Plain question text.
     * @return string|null 'fp:' plus 32 hex characters.
     */
    public static function fingerprint(string $text): ?string {
        $best = '';
        $bestwords = 0;
        if (preg_match_all('/["\x{201C}\x{201D}]([^"\x{201C}\x{201D}]+)["\x{201C}\x{201D}]/u', $text, $m)) {
            foreach ($m[1] as $span) {
                $words = self::count_words($span);
                if ($words > $bestwords) {
                    $best = $span;
                    $bestwords = $words;
                }
            }
        }
        if ($bestwords < self::PASSAGE_WORDS) {
            return null;
        }
        $norm = preg_replace('/\s+/u', ' ', \core_text::strtolower(trim($best)));
        return 'fp:' . substr(sha1($norm), 0, 32);
    }

    /**
     * Metadata and parameters of one question.
     *
     * @param \stdClass $question question row (id, name, qtype, questiontext, generalfeedback)
     * @param string[] $tagnames raw tag names
     * @param string $categoryname name of the question's own category
     * @param \stdClass[] $answers question_answers rows
     * @return \stdClass strand, gse, bucket, calibstatus, exposuregroup, passagekey,
     *     wordcount, a, b, c, irtsource, disagree (bool)
     */
    public static function read_meta(
        \stdClass $question,
        array $tagnames,
        string $categoryname,
        array $answers
    ): \stdClass {
        $tags = self::split_tags($tagnames);
        $m = new \stdClass();

        $strand = $tags['strand'] ?? ($tags['skill'] ?? $categoryname);
        $m->strand = self::clean_strand((string) $strand) ?: null;

        $gse = $tags['gse'] ?? null;
        $m->gse = (is_numeric($gse) && $gse >= 10 && $gse <= 90) ? round((float) $gse, 1) : null;
        $m->bucket = isset($tags['bucket']) ? substr($tags['bucket'], 0, 30) : null;
        $m->calibstatus = isset($tags['calibration_status']) ? substr($tags['calibration_status'], 0, 30) : null;
        $m->exposuregroup = isset($tags['exposure_group']) ? substr($tags['exposure_group'], 0, 20) : null;

        $qtext = self::plain((string) $question->questiontext);
        if (!empty($tags['passage'])) {
            $m->passagekey = substr($tags['passage'], 0, 40);
        } else {
            $m->passagekey = self::fingerprint($qtext);
        }
        $words = self::count_words($qtext);
        foreach ($answers as $ans) {
            $words += self::count_words(self::plain((string) $ans->answer));
        }
        $m->wordcount = min(99999, $words);

        $fromtags = [];
        foreach (['a', 'b', 'c'] as $k) {
            $v = $tags['irt_' . $k] ?? null;
            $fromtags[$k] = is_numeric($v) ? (float) $v : null;
        }
        $fromfb = self::parse_feedback((string) ($question->generalfeedback ?? ''));
        $m->disagree = false;
        foreach (['a', 'b', 'c'] as $k) {
            if ($fromtags[$k] !== null && $fromfb[$k] !== null && abs($fromtags[$k] - $fromfb[$k]) > 0.001) {
                $m->disagree = true;
            }
        }

        $nanswers = max(1, count($answers));
        if ($fromtags['b'] !== null) {
            $m->b = $fromtags['b'];
            $m->irtsource = 'tags';
        } else if ($fromfb['b'] !== null) {
            $m->b = $fromfb['b'];
            $m->irtsource = 'feedback';
        } else if ($m->gse !== null) {
            $m->b = ($m->gse - 50.0) / 10.0;
            $m->irtsource = 'gse';
        } else {
            $m->b = 0.0;
            $m->irtsource = 'default';
        }
        $m->a = $fromtags['a'] ?? ($fromfb['a'] ?? 1.0);
        $m->c = $fromtags['c'] ?? ($fromfb['c'] ?? (($question->qtype === 'multichoice') ? 1.0 / $nanswers : 0.0));
        return $m;
    }

    // Walking the bank.

    /**
     * Category ids to read.
     *
     * @param int $categoryid
     * @param bool $recursive
     * @return int[]
     */
    public static function category_ids(int $categoryid, bool $recursive): array {
        global $CFG, $DB;
        if ($categoryid <= 0 || !$DB->record_exists('question_categories', ['id' => $categoryid])) {
            return [];
        }
        if (!$recursive) {
            return [$categoryid];
        }
        require_once($CFG->libdir . '/questionlib.php');
        return array_map('intval', array_values(question_categorylist($categoryid)));
    }

    /**
     * Every question of the categories, with what the import needs.
     *
     * @param int[] $catids
     * @return array [questions (questionid => record with meta, catname, usable, skip),
     *     counts (skippedtype, skippedhidden)]
     */
    public static function load_questions(array $catids): array {
        global $DB;
        $out = [];
        $counts = ['skippedtype' => 0, 'skippedhidden' => 0];
        if (empty($catids)) {
            return [$out, $counts];
        }
        [$in, $params] = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');
        $rows = $DB->get_records_sql(
            "SELECT q.id, q.name, q.qtype, q.questiontext, q.generalfeedback,
                    qv.status AS vstatus, qbe.id AS entryid, qc.name AS catname, qc.id AS catid
               FROM {question_bank_entries} qbe
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id
               JOIN {question} q ON q.id = qv.questionid
              WHERE qbe.questioncategoryid $in
                AND qv.version = (SELECT MAX(v2.version) FROM {question_versions} v2
                                   WHERE v2.questionbankentryid = qbe.id)
           ORDER BY qbe.id",
            $params
        );
        if (empty($rows)) {
            return [$out, $counts];
        }

        $qids = array_keys($rows);
        $answers = [];
        $tags = [];
        $single = [];
        foreach (array_chunk($qids, 500) as $chunk) {
            [$qin, $qparams] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'q');
            $rs = $DB->get_recordset_select(
                'question_answers',
                "question $qin",
                $qparams,
                'question, id',
                'id, question, answer, fraction'
            );
            foreach ($rs as $a) {
                $answers[(int) $a->question][(int) $a->id] = $a;
            }
            $rs->close();
            $rs = $DB->get_recordset_sql(
                "SELECT ti.id, ti.itemid, t.rawname
                   FROM {tag_instance} ti
                   JOIN {tag} t ON t.id = ti.tagid
                  WHERE ti.component = 'core_question' AND ti.itemtype = 'question'
                    AND ti.itemid $qin
               ORDER BY ti.itemid, ti.ordering, ti.id",
                $qparams
            );
            foreach ($rs as $t) {
                $tags[(int) $t->itemid][] = $t->rawname;
            }
            $rs->close();
            $single += $DB->get_records_select_menu(
                'qtype_multichoice_options',
                "questionid $qin",
                $qparams,
                '',
                'questionid, single'
            );
        }

        foreach ($rows as $q) {
            if (!in_array($q->vstatus, ['ready'], true)) {
                $counts['skippedhidden']++;
                continue;
            }
            $ans = $answers[(int) $q->id] ?? [];
            $right = 0;
            foreach ($ans as $a) {
                if ((float) $a->fraction > 0.999) {
                    $right++;
                }
            }
            if ($q->qtype !== 'multichoice' || empty($single[$q->id]) || $right !== 1 || count($ans) < 2) {
                $counts['skippedtype']++;
                continue;
            }
            $q->meta = self::read_meta($q, $tags[(int) $q->id] ?? [], (string) $q->catname, $ans);
            $out[(int) $q->id] = $q;
        }
        return [$out, $counts];
    }

    /**
     * Usable questions per strand code for a category, as the form needs on save.
     *
     * @param int $categoryid
     * @param bool $recursive
     * @param string|null $ceiling
     * @return int[] code => usable questions
     */
    public static function preview_strands(int $categoryid, bool $recursive, ?string $ceiling): array {
        [$questions] = self::load_questions(self::category_ids($categoryid, $recursive));
        $max = self::pool_max_gse($ceiling);
        $out = [];
        foreach ($questions as $q) {
            $gse = $q->meta->gse ?? (50.0 + 10.0 * $q->meta->b);
            if ($max !== null && $gse > $max + 1e-9) {
                continue;
            }
            $code = (string) $q->meta->strand;
            $out[$code] = ($out[$code] ?? 0) + 1;
        }
        return $out;
    }

    /**
     * Item row fields for the metadata columns.
     *
     * @param \stdClass $meta
     * @return array
     */
    protected static function meta_fields(\stdClass $meta): array {
        return [
            'strand'        => $meta->strand,
            'gse'           => $meta->gse,
            'bucket'        => $meta->bucket,
            'calibstatus'   => $meta->calibstatus,
            'exposuregroup' => $meta->exposuregroup,
            'passagekey'    => $meta->passagekey,
            'wordcount'     => (int) $meta->wordcount,
        ];
    }

    /**
     * Whether a sync would change a stored item row.
     *
     * Numbers are compared at the column's stored decimals, so a value the
     * database rounds does not count as a change on every refresh and an
     * unchanged bank reports nothing updated.
     *
     * @param \stdClass $row stored mhcat_items row
     * @param \stdClass $upd fields the sync would write, with id
     * @return bool
     */
    protected static function row_differs(\stdClass $row, \stdClass $upd): bool {
        foreach ((array) $upd as $field => $value) {
            if ($field === 'id') {
                continue;
            }
            $old = $row->$field ?? null;
            if (is_numeric($old) && is_numeric($value)) {
                $places = $field === 'gse' ? 1 : 4;
                if (round((float) $old, $places) != round((float) $value, $places)) {
                    return true;
                }
            } else if ((string) $old !== (string) $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Import new questions and refresh existing rows.
     *
     * On save ($refreshparams false) a, b and c of existing rows are never
     * overwritten, so hand edits and uploads survive. Refresh re-reads them.
     *
     * @param \stdClass $mhcat
     * @param bool $refreshparams
     * @return \stdClass summary
     */
    public static function sync(\stdClass $mhcat, bool $refreshparams): \stdClass {
        global $DB;
        $summary = self::empty_summary();
        if (empty($mhcat->id) || empty($mhcat->questioncategoryid)) {
            return $summary;
        }
        $catids = self::category_ids((int) $mhcat->questioncategoryid, !empty($mhcat->includesubcategories));
        [$questions, $counts] = self::load_questions($catids);
        $summary->skippedtype = $counts['skippedtype'];
        $summary->skippedhidden = $counts['skippedhidden'];

        $existing = $DB->get_records('mhcat_items', ['catquizid' => $mhcat->id], '', '*');
        $byq = [];
        foreach ($existing as $row) {
            $byq[(int) $row->questionid] = $row;
        }
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        foreach ($questions as $qid => $q) {
            $meta = $q->meta;
            if (isset($byq[$qid])) {
                $row = $byq[$qid];
                $upd = (object) (['id' => $row->id] + self::meta_fields($meta));
                if ($refreshparams) {
                    $upd->difficulty = $meta->b;
                    $upd->discrimination = $meta->a;
                    $upd->guessing = $meta->c;
                    $upd->irtsource = $meta->irtsource;
                }
                if (self::row_differs($row, $upd)) {
                    $upd->timemodified = $now;
                    $DB->update_record('mhcat_items', $upd);
                    $summary->updated++;
                }
            } else {
                $ins = (object) ([
                    'catquizid'         => $mhcat->id,
                    'questionid'        => $qid,
                    'difficulty'        => $meta->b,
                    'discrimination'    => $meta->a,
                    'guessing'          => $meta->c,
                    'status'            => 1,
                    'irtsource'         => $meta->irtsource,
                    'timesadministered' => 0,
                    'timescorrect'      => 0,
                    'timecreated'       => $now,
                    'timemodified'      => $now,
                ] + self::meta_fields($meta));
                $DB->insert_record('mhcat_items', $ins);
                $summary->added++;
            }
        }
        $transaction->allow_commit();
        self::fill_summary($summary, $mhcat, $questions);
        return $summary;
    }

    /**
     * Refresh the metadata columns of existing rows only (no new rows, no
     * parameters), as the upgrade step needs.
     *
     * @param \stdClass $mhcat
     * @return int rows updated
     */
    public static function refresh_metadata(\stdClass $mhcat): int {
        global $DB;
        $rows = $DB->get_records('mhcat_items', ['catquizid' => $mhcat->id], '', 'id, questionid, irtsource');
        if (empty($rows)) {
            return 0;
        }
        $byq = [];
        foreach ($rows as $r) {
            $byq[(int) $r->questionid] = $r;
        }
        $catids = $DB->get_fieldset_sql(
            "SELECT DISTINCT qbe.questioncategoryid
               FROM {question_versions} qv
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
               JOIN {mhcat_items} i ON i.questionid = qv.questionid
              WHERE i.catquizid = ?",
            [$mhcat->id]
        );
        [$questions] = self::load_questions(array_map('intval', $catids));
        $n = 0;
        foreach ($byq as $qid => $row) {
            if (!isset($questions[$qid])) {
                continue;
            }
            $meta = $questions[$qid]->meta;
            $upd = (object) (['id' => $row->id] + self::meta_fields($meta));
            if (empty($row->irtsource)) {
                $upd->irtsource = $meta->irtsource;
            }
            $DB->update_record('mhcat_items', $upd);
            $n++;
        }
        return $n;
    }

    /**
     * A summary with every key present.
     *
     * @return \stdClass
     */
    protected static function empty_summary(): \stdClass {
        return (object) [
            'added' => 0, 'updated' => 0, 'skippedtype' => 0, 'skippedhidden' => 0,
            'perstrand' => [], 'percalib' => [], 'passagegroups' => [], 'persource' => [],
            'disagreements' => [], 'abovepool' => 0, 'quotaproblems' => [], 'total' => 0,
        ];
    }

    /**
     * Counts over the activity's rows after a sync.
     *
     * @param \stdClass $summary
     * @param \stdClass $mhcat
     * @param array $questions questionid => record with meta (for disagreements)
     */
    protected static function fill_summary(\stdClass $summary, \stdClass $mhcat, array $questions): void {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT i.id, i.questionid, i.strand, i.gse, i.difficulty, i.calibstatus, i.passagekey,
                    i.irtsource, i.status, q.name
               FROM {mhcat_items} i
          LEFT JOIN {question} q ON q.id = i.questionid
              WHERE i.catquizid = ?",
            [$mhcat->id]
        );
        $max = self::pool_max_gse($mhcat->reportceiling ?? null);
        $usable = [];
        $groups = [];
        foreach ($rows as $r) {
            if ((int) $r->status === self::STATUS_REMOVED) {
                continue;
            }
            $summary->total++;
            $code = (string) $r->strand;
            $summary->perstrand[$code] = ($summary->perstrand[$code] ?? 0) + 1;
            $cs = (string) ($r->calibstatus ?? '');
            $summary->percalib[$cs] = ($summary->percalib[$cs] ?? 0) + 1;
            $src = (string) ($r->irtsource ?? '');
            $summary->persource[$src] = ($summary->persource[$src] ?? 0) + 1;
            $gse = $r->gse !== null ? (float) $r->gse : 50.0 + 10.0 * (float) $r->difficulty;
            if ($max !== null && $gse > $max + 1e-9) {
                $summary->abovepool++;
            } else if ((int) $r->status === 1) {
                $usable[$code] = ($usable[$code] ?? 0) + 1;
            }
            if (!empty($r->passagekey)) {
                $groups[$r->passagekey][] = (string) $r->name;
            }
            if (isset($questions[(int) $r->questionid]) && $questions[(int) $r->questionid]->meta->disagree) {
                $summary->disagreements[] = (string) $r->name;
            }
        }
        foreach ($groups as $key => $names) {
            if (count($names) > 1) {
                sort($names);
                $summary->passagegroups[$key] = $names;
            }
        }
        ksort($summary->perstrand);
        $summary->usable = $usable;
        foreach (self::quotas_or_empty($mhcat->strandquotas ?? '') as $code => $quota) {
            $have = $usable[$code] ?? 0;
            if ($have < $quota) {
                $summary->quotaproblems[$code] = ['have' => $have, 'need' => $quota];
            }
        }
    }

    /**
     * Display label per strand code: the most common category name among its items.
     *
     * @param int $catquizid
     * @return string[] code => label
     */
    public static function strand_labels(int $catquizid): array {
        global $DB;
        // Only a unique first column is needed, so the DML helper builds it for either database.
        $key = $DB->sql_concat('i.strand', "'|'", 'qc.name');
        $rows = $DB->get_records_sql(
            "SELECT $key AS k, i.strand, qc.name, COUNT(1) AS n
               FROM {mhcat_items} i
               JOIN {question_versions} qv ON qv.questionid = i.questionid
               JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
               JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
              WHERE i.catquizid = ? AND i.strand IS NOT NULL
           GROUP BY i.strand, qc.name",
            [$catquizid]
        );
        $best = [];
        foreach ($rows as $r) {
            if (!isset($best[$r->strand]) || $r->n > $best[$r->strand][1]) {
                $best[$r->strand] = [$r->name, (int) $r->n];
            }
        }
        $out = [];
        foreach ($best as $code => $v) {
            $out[$code] = $v[0] !== '' ? $v[0] : $code;
        }
        $codes = $DB->get_fieldset_sql("SELECT DISTINCT strand FROM {mhcat_items}
                                         WHERE catquizid = ? AND strand IS NOT NULL", [$catquizid]);
        foreach ($codes as $code) {
            $out[$code] = $out[$code] ?? $code;
        }
        return $out;
    }

    // Parameter upload.

    /**
     * Parse an uploaded parameter CSV: question name, a, b, c, calibration status.
     * A header row is recognized by a non-numeric b and skipped.
     *
     * @param string $content
     * @return array[] each [name, a, b, c, status]
     * @throws \moodle_exception err_paramcsv
     */
    public static function parse_parameter_csv(string $content): array {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $rows = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, ',', '"', '\\');
            if (count($cells) < 4) {
                throw new \moodle_exception('err_paramcsv', 'mhcat', '', $i + 1);
            }
            $cells = array_map('trim', $cells);
            if ($i === 0 && !is_numeric($cells[2])) {
                continue;
            }
            foreach ([1, 2, 3] as $k) {
                if (!is_numeric($cells[$k])) {
                    throw new \moodle_exception('err_paramcsv', 'mhcat', '', $i + 1);
                }
            }
            $a = (float) $cells[1];
            $c = (float) $cells[3];
            if ($cells[0] === '' || $a <= 0 || $a > 5 || $c < 0 || $c >= 1 || abs((float) $cells[2]) > 6) {
                throw new \moodle_exception('err_paramcsv', 'mhcat', '', $i + 1);
            }
            $rows[] = ['name' => $cells[0], 'a' => $a, 'b' => (float) $cells[2], 'c' => $c,
                'status' => substr(clean_param($cells[4] ?? '', PARAM_ALPHANUMEXT), 0, 30)];
        }
        if (empty($rows)) {
            throw new \moodle_exception('err_paramcsv', 'mhcat', '', 0);
        }
        return $rows;
    }

    /**
     * Item rows a parameter upload would touch, keyed by question name.
     *
     * @param \stdClass $mhcat
     * @param bool $allactivities
     * @param string[] $names
     * @param int|null $skipped set to the number of other activities left out because the user cannot manage their items
     * @return array name => list of item rows (with catquizid)
     */
    protected static function rows_by_name(\stdClass $mhcat, bool $allactivities, array $names, ?int &$skipped = null): array {
        global $DB;
        $out = [];
        $skipped = 0;
        if (empty($names)) {
            return $out;
        }
        foreach (array_chunk(array_values(array_unique($names)), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'nm');
            $where = "q.name $in";
            if (!$allactivities) {
                $where .= ' AND i.catquizid = :cq';
                $params['cq'] = $mhcat->id;
            }
            $rs = $DB->get_recordset_sql(
                "SELECT i.id, i.catquizid, i.difficulty, i.discrimination, i.guessing, i.calibstatus, q.name
                   FROM {mhcat_items} i
                   JOIN {question} q ON q.id = i.questionid
                  WHERE $where",
                $params
            );
            foreach ($rs as $r) {
                $out[$r->name][] = $r;
            }
            $rs->close();
        }
        if ($allactivities) {
            // The page checked the capability only in the uploader's own activity; another
            // center's activities are written only where the uploader may manage items there.
            $allowed = [(int) $mhcat->id => true];
            foreach ($out as $name => $list) {
                $out[$name] = array_values(array_filter($list, function ($r) use (&$allowed, &$skipped) {
                    $id = (int) $r->catquizid;
                    if (!isset($allowed[$id])) {
                        $allowed[$id] = self::can_manage_items($id);
                        if (!$allowed[$id]) {
                            $skipped++;
                        }
                    }
                    return $allowed[$id];
                }));
            }
        }
        return $out;
    }

    /**
     * Whether the current user may manage the items of a CAT Quiz.
     *
     * @param int $catquizid
     * @return bool
     */
    protected static function can_manage_items(int $catquizid): bool {
        $cm = get_coursemodule_from_instance('mhcat', $catquizid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return false;
        }
        return has_capability('mod/mhcat:manageitems', \context_module::instance($cm->id));
    }

    /**
     * What an upload would do on this activity.
     *
     * @param \stdClass $mhcat
     * @param array[] $rows from parse_parameter_csv()
     * @return \stdClass matched, unmatched, changed, largest (up to ten [name, oldb, newb, delta]), unmatchednames,
     *     otheractivities (other CAT Quizzes "apply to every activity" would write), skippedactivities (left out: no right)
     */
    public static function preview_parameters(\stdClass $mhcat, array $rows): \stdClass {
        $byname = self::rows_by_name($mhcat, false, array_column($rows, 'name'));
        $out = (object) ['matched' => 0, 'unmatched' => 0, 'changed' => 0, 'largest' => [], 'unmatchednames' => [],
            'otheractivities' => 0, 'skippedactivities' => 0];
        $skipped = 0;
        $others = [];
        foreach (self::rows_by_name($mhcat, true, array_column($rows, 'name'), $skipped) as $list) {
            foreach ($list as $item) {
                if ((int) $item->catquizid !== (int) $mhcat->id) {
                    $others[(int) $item->catquizid] = true;
                }
            }
        }
        $out->otheractivities = count($others);
        $out->skippedactivities = $skipped;
        $deltas = [];
        foreach ($rows as $r) {
            if (empty($byname[$r['name']])) {
                $out->unmatched++;
                $out->unmatchednames[] = $r['name'];
                continue;
            }
            $out->matched++;
            $item = $byname[$r['name']][0];
            $changed = abs((float) $item->difficulty - $r['b']) > 0.00005
                || abs((float) $item->discrimination - $r['a']) > 0.00005
                || abs((float) $item->guessing - $r['c']) > 0.00005
                || ($r['status'] !== '' && $r['status'] !== (string) $item->calibstatus);
            if ($changed) {
                $out->changed++;
            }
            $deltas[] = ['name' => $r['name'], 'oldb' => (float) $item->difficulty, 'newb' => $r['b'],
                'delta' => $r['b'] - (float) $item->difficulty];
        }
        usort($deltas, fn($x, $y) => abs($y['delta']) <=> abs($x['delta']));
        $out->largest = array_slice($deltas, 0, 10);
        return $out;
    }

    /**
     * Write uploaded parameters.
     *
     * @param \stdClass $mhcat
     * @param array[] $rows from parse_parameter_csv()
     * @param bool $allactivities every CAT Quiz on the site whose items carry these names
     * @return \stdClass updated (rows), activities (count), unmatched, skipped (activities left out: no right to manage items)
     */
    public static function apply_parameters(\stdClass $mhcat, array $rows, bool $allactivities): \stdClass {
        global $DB;
        $skipped = 0;
        $byname = self::rows_by_name($mhcat, $allactivities, array_column($rows, 'name'), $skipped);
        $out = (object) ['updated' => 0, 'activities' => 0, 'unmatched' => 0, 'skipped' => $skipped];
        $activities = [];
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        foreach ($rows as $r) {
            if (empty($byname[$r['name']])) {
                $out->unmatched++;
                continue;
            }
            foreach ($byname[$r['name']] as $item) {
                $upd = (object) [
                    'id' => $item->id,
                    'difficulty' => $r['b'],
                    'discrimination' => $r['a'],
                    'guessing' => $r['c'],
                    'irtsource' => 'upload',
                    'timemodified' => $now,
                ];
                if ($r['status'] !== '') {
                    $upd->calibstatus = $r['status'];
                }
                $DB->update_record('mhcat_items', $upd);
                $out->updated++;
                $activities[$item->catquizid] = true;
            }
        }
        $transaction->allow_commit();
        $out->activities = count($activities);
        return $out;
    }

    /**
     * Whether any row of this activity carries uploaded parameters, so the
     * items page can warn before "Refresh parameters" overwrites them.
     *
     * @param int $catquizid
     * @return int rows with irtsource upload
     */
    public static function count_uploaded(int $catquizid): int {
        global $DB;
        return $DB->count_records('mhcat_items', ['catquizid' => $catquizid, 'irtsource' => 'upload']);
    }
}
