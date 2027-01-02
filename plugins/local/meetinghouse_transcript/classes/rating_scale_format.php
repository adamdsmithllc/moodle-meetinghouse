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
 * The shape of one rating scale: reading it from an import file, checking it,
 * writing it back to a file.
 *
 * Inside the plugin a scale is one array: note, language, credit, overall,
 * bands [score, name], criteria [name, about, descriptors in band order],
 * groups [name, about, covers, examples], groupnote, rules, zerolead,
 * conditions [name, text], zeronotes, sources [name, text]. In a file the
 * descriptors are keyed by the score of their band, so that a file with a
 * missing one can say which. The file format is described on the page where a
 * school loads its scales (string rscale_format_doc).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class rating_scale_format {
    /** @var string What a file says it is. */
    public const FORMAT = 'meetinghouse-rating-scales';

    /** @var int The version of the file format this class reads and writes. */
    public const FORMATVERSION = 1;

    /** @var string[] The skills a scale can be for. */
    public const SKILLS = ['speaking', 'writing'];

    /** @var int Most rows of one kind, so that the form stays under the server's limit on fields. */
    public const MAXROWS = 30;

    /** @var int Longest level name, as the table holds it. */
    public const MAXLEVEL = 50;

    /** @var string[] The problems found in the file being read. */
    private array $errors = [];

    /**
     * An empty scale.
     *
     * @return array
     */
    public static function blank(): array {
        return [
            'note' => '', 'language' => 'en', 'credit' => '', 'overall' => '', 'bands' => [], 'criteria' => [],
            'groups' => [], 'groupnote' => '', 'rules' => [], 'zerolead' => '', 'conditions' => [], 'zeronotes' => [],
            'sources' => [],
        ];
    }

    /**
     * Read an import file.
     *
     * @param string $json The file's text
     * @return array [list of [skill, level, content], list of problems]; no scales when there is a problem
     */
    public static function read_file(string $json): array {
        $reader = new self();
        $scales = $reader->read($json);
        return [$reader->errors ? [] : $scales, $reader->errors];
    }

    /**
     * Write scales as an import file.
     *
     * @param array $scales List of [skill, level, content]
     * @return string
     */
    public static function write_file(array $scales): string {
        $out = [];
        foreach ($scales as [$skill, $level, $content]) {
            $scores = array_column($content['bands'], 'score');
            $criteria = [];
            foreach ($content['criteria'] as $criterion) {
                // An object even when the scores run 0, 1, 2, which PHP would write as a list.
                $criterion['descriptors'] = (object) array_combine($scores, $criterion['descriptors']);
                $criteria[] = $criterion;
            }
            $out[] = [
                'skill' => $skill, 'level' => $level, 'note' => $content['note'], 'language' => $content['language'],
                'credit' => $content['credit'], 'overall' => $content['overall'], 'bands' => $content['bands'],
                'criteria' => $criteria,
                'errors' => ['groups' => $content['groups'], 'note' => $content['groupnote']],
                'rules' => $content['rules'],
                'zero' => ['lead' => $content['zerolead'], 'conditions' => $content['conditions'],
                    'notes' => $content['zeronotes']],
                'sources' => $content['sources'],
            ];
        }
        return json_encode(
            ['format' => self::FORMAT, 'formatversion' => self::FORMATVERSION, 'scales' => $out],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }

    /**
     * What keeps a scale from being published, each with its place in the scale.
     *
     * @param array $content
     * @return string[] Plain text
     */
    public static function problems(array $content): array {
        $errors = [];
        $add = static function (string $key, $a = null, string $at = '') use (&$errors): void {
            $errors[] = ($at === '' ? '' : $at . ': ') . self::str($key, $a);
        };
        $text = static function (string $value, string $label, string $at = '', bool $needed = true) use ($add): void {
            if ($value === '') {
                if ($needed) {
                    $add('rscale_err_empty', self::str($label), $at);
                }
            } else if (!self::markup_ok($value)) {
                $add('rscale_err_markup', self::str($label), $at);
            }
        };

        $text($content['overall'], 'rscale_f_overall');
        $text($content['note'], 'rscale_f_note', '', false);
        $text($content['credit'], 'rscale_f_credit', '', false);
        if (!preg_match('/^[a-z]{2,3}([_-][a-z0-9]+)*$/i', $content['language'])) {
            $add('rscale_err_language', $content['language']);
        }
        foreach (['bands', 'criteria', 'groups', 'rules', 'conditions', 'zeronotes', 'sources'] as $list) {
            if (count($content[$list]) > self::MAXROWS) {
                $add('rscale_err_toomany', (object) ['what' => self::str('rscale_f_' . $list), 'max' => self::MAXROWS]);
            }
        }

        if (!$content['bands']) {
            $add('rscale_err_nobands');
        }
        $seen = [];
        foreach ($content['bands'] as $i => $band) {
            $at = self::place('band', $i, $band['score']);
            $text($band['score'], 'rscale_f_score', $at);
            $text($band['name'], 'rscale_f_bandname', $at, false);
            if ($band['score'] !== '' && isset($seen['band' . $band['score']])) {
                $add('rscale_err_banddup', $band['score'], $at);
            }
            $seen['band' . $band['score']] = true;
        }

        if (!$content['criteria']) {
            $add('rscale_err_nocriteria');
        }
        foreach ($content['criteria'] as $i => $criterion) {
            $at = self::place('criterion', $i, $criterion['name']);
            $text($criterion['name'], 'rscale_f_name', $at);
            $text($criterion['about'], 'rscale_f_about', $at, false);
            $key = 'criterion' . \core_text::strtolower($criterion['name']);
            if ($criterion['name'] !== '' && isset($seen[$key])) {
                $add('rscale_err_criteriondup', null, $at);
            }
            $seen[$key] = true;
            foreach ($content['bands'] as $b => $band) {
                $descriptor = $criterion['descriptors'][$b] ?? '';
                if ($descriptor === '') {
                    $add('rscale_err_nodescriptor', $band['score'] === '' ? '#' . ($b + 1) : $band['score'], $at);
                } else if (!self::markup_ok($descriptor)) {
                    $add('rscale_err_markupband', $band['score'], $at);
                }
            }
        }

        foreach ($content['groups'] as $i => $group) {
            $at = self::place('group', $i, $group['name']);
            $text($group['name'], 'rscale_f_name', $at);
            $text($group['about'], 'rscale_f_about', $at, false);
            $text($group['covers'], 'rscale_f_covers', $at);
            foreach ($group['examples'] as $example) {
                $text($example, 'rscale_f_examples', $at, false);
            }
        }
        $text($content['groupnote'], 'rscale_f_groupnote', '', false);
        foreach ($content['rules'] as $i => $rule) {
            $text($rule, 'rscale_f_rules', self::place('rule', $i));
        }
        $text($content['zerolead'], 'rscale_f_zerolead', '', (bool) $content['conditions']);
        foreach ($content['conditions'] as $i => $condition) {
            $at = self::place('condition', $i, $condition['name']);
            $text($condition['name'], 'rscale_f_name', $at);
            $text($condition['text'], 'rscale_f_text', $at);
        }
        foreach ($content['zeronotes'] as $note) {
            $text($note, 'rscale_f_zeronotes', '', false);
        }
        foreach ($content['sources'] as $i => $source) {
            $at = self::place('source', $i, $source['name']);
            $text($source['name'], 'rscale_f_name', $at);
            $text($source['text'], 'rscale_f_text', $at);
        }
        return $errors;
    }

    /**
     * A piece of a scale as HTML: italics and bold kept, everything else escaped.
     *
     * @param string $text
     * @return string
     */
    public static function html(string $text): string {
        $html = s($text);
        // A draft can hold a tag that is not closed yet, which would run on over the page.
        return self::markup_ok($text) ? preg_replace('~&lt;(/?[ib])&gt;~', '<$1>', $html) : $html;
    }

    /**
     * One line of text: no line breaks, no doubled spaces.
     *
     * @param string $text
     * @return string
     */
    public static function tidy(string $text): string {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /**
     * Whether the only tags are i and b, each closed.
     *
     * @param string $text
     * @return bool
     */
    private static function markup_ok(string $text): bool {
        $open = [];
        preg_match_all('~<(/?)([a-z!][^>]*)>?~i', $text, $tags, PREG_SET_ORDER);
        foreach ($tags as [$whole, $slash, $name]) {
            if (!in_array($whole, ["<{$slash}i>", "<{$slash}b>"], true)) {
                return false;
            }
            if ($slash === '') {
                $open[] = $name;
            } else if (array_pop($open) !== $name) {
                return false;
            }
        }
        return !$open;
    }

    /**
     * Name one place in a scale.
     *
     * @param string $what scale, band, criterion, group, rule, condition or source
     * @param int $index Counted from 0
     * @param string $name What the place is called, if it has a name
     * @return string
     */
    private static function place(string $what, int $index, string $name = ''): string {
        return self::str('rscale_at_' . $what, $index + 1) . ($name === '' ? '' : ' (' . $name . ')');
    }

    /**
     * Short form of get_string().
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'local_meetinghouse_transcript', $a);
    }

    /**
     * Note one problem.
     *
     * @param string $at Place in the file, or an empty string
     * @param string $key String key
     * @param mixed $a
     */
    private function error(string $at, string $key, $a = null): void {
        $this->errors[] = ($at === '' ? '' : $at . ': ') . self::str($key, $a);
    }

    /**
     * Read the whole file.
     *
     * @param string $json
     * @return array List of [skill, level, content]
     */
    private function read(string $json): array {
        // Windows editors put a byte order mark in front, which is not JSON.
        $json = preg_replace('/^\xEF\xBB\xBF/', '', $json);
        $data = json_decode($json, true);
        if (json_last_error() === JSON_ERROR_UTF8) {
            $this->error('', 'rscale_err_utf8');
            return [];
        }
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->error('', 'rscale_err_json', self::syntax_error_place($json));
            return [];
        }
        if (
            !is_array($data) || ($data['format'] ?? '') !== self::FORMAT
                || ($data['formatversion'] ?? 0) !== self::FORMATVERSION
        ) {
            $this->error('', 'rscale_err_format', (object) ['format' => self::FORMAT, 'version' => self::FORMATVERSION]);
            return [];
        }
        $this->known($data, ['format', 'formatversion', 'scales'], '');
        $nodes = $this->items($data, 'scales', '');
        if (!$nodes && !$this->errors) {
            $this->error('', 'rscale_err_noscales');
        }
        $scales = [];
        $seen = [];
        foreach ($nodes as $i => $node) {
            $skill = is_string($node['skill'] ?? null) ? $node['skill'] : '';
            $level = is_string($node['level'] ?? null) ? self::tidy($node['level']) : '';
            $at = self::place('scale', $i, trim($skill . ' ' . $level));
            if (!in_array($skill, self::SKILLS, true)) {
                $this->error($at, 'rscale_err_skill', $skill);
            }
            if ($problem = self::level_problem($level)) {
                $this->errors[] = $at . ': ' . $problem;
            }
            $key = $skill . ' ' . \core_text::strtolower($level);
            if (isset($seen[$key])) {
                $this->error($at, 'rscale_err_duplicate');
            }
            $seen[$key] = true;
            $before = count($this->errors);
            $content = $this->scale($node, $at);
            // A field of the wrong kind reads as empty: one report of it is enough.
            if (count($this->errors) === $before) {
                foreach (self::problems($content) as $problem) {
                    $this->errors[] = $at . ', ' . $problem;
                }
            }
            $scales[] = [$skill, $level, $content];
        }
        return $scales;
    }

    /**
     * What is wrong with a level's name, or an empty string.
     *
     * @param string $level
     * @return string
     */
    public static function level_problem(string $level): string {
        if ($level === '') {
            return self::str('rscale_err_empty', self::str('rscale_f_level'));
        }
        if (\core_text::strlen($level) > self::MAXLEVEL || $level !== strip_tags($level)) {
            return self::str('rscale_err_level', self::MAXLEVEL);
        }
        return '';
    }

    /**
     * Read one scale of the file.
     *
     * @param array $node
     * @param string $at
     * @return array
     */
    private function scale(array $node, string $at): array {
        $this->known($node, ['skill', 'level', 'note', 'language', 'credit', 'overall', 'bands', 'criteria', 'errors', 'rules',
            'zero', 'sources'], $at);
        $content = self::blank();
        foreach (['note', 'credit', 'overall'] as $key) {
            $content[$key] = $this->text($node, $key, $at);
        }
        $content['language'] = $this->text($node, 'language', $at) ?: 'en';
        $content['bands'] = $this->rows($node, 'bands', ['score', 'name'], 'band', $at);
        $content['rules'] = $this->texts($node, 'rules', $at);
        $content['sources'] = $this->rows($node, 'sources', ['name', 'text'], 'source', $at);

        // Two bands of one score would show up below as descriptors without a band, far from the mistake.
        $scores = array_column($content['bands'], 'score');
        foreach (array_diff_key($scores, array_unique($scores)) as $i => $score) {
            $this->error($at . ', ' . self::place('band', $i, $score), 'rscale_err_banddup', $score);
        }
        foreach ($this->items($node, 'criteria', $at) as $i => $item) {
            $place = $at . ', ' . self::place('criterion', $i, is_string($item['name'] ?? null) ? $item['name'] : '');
            $this->known($item, ['name', 'about', 'descriptors'], $place);
            $given = $this->items($item, 'descriptors', $place, false);
            $descriptors = [];
            foreach ($content['bands'] as $band) {
                $descriptors[] = $this->text($given, $band['score'], $place);
                unset($given[$band['score']]);
            }
            foreach ($scores === array_unique($scores) ? array_keys($given) : [] as $score) {
                $this->error($place, 'rscale_err_unknownband', $score);
            }
            $content['criteria'][] = ['name' => $this->text($item, 'name', $place),
                'about' => $this->text($item, 'about', $place), 'descriptors' => $descriptors];
        }

        $errors = $this->items($node, 'errors', $at, false);
        $this->known($errors, ['groups', 'note'], $at . ', errors');
        $content['groupnote'] = $this->text($errors, 'note', $at . ', errors');
        foreach ($this->items($errors, 'groups', $at . ', errors') as $i => $item) {
            $place = $at . ', ' . self::place('group', $i, is_string($item['name'] ?? null) ? $item['name'] : '');
            $this->known($item, ['name', 'about', 'covers', 'examples'], $place);
            $content['groups'][] = ['name' => $this->text($item, 'name', $place), 'about' => $this->text($item, 'about', $place),
                'covers' => $this->text($item, 'covers', $place), 'examples' => $this->texts($item, 'examples', $place)];
        }

        $zero = $this->items($node, 'zero', $at, false);
        $this->known($zero, ['lead', 'conditions', 'notes'], $at . ', zero');
        $content['zerolead'] = $this->text($zero, 'lead', $at . ', zero');
        $content['conditions'] = $this->rows($zero, 'conditions', ['name', 'text'], 'condition', $at);
        $content['zeronotes'] = $this->texts($zero, 'notes', $at . ', zero');
        return $content;
    }

    /**
     * Report fields the format does not have: most often a name typed wrong.
     *
     * @param array $node
     * @param string[] $keys
     * @param string $at
     */
    private function known(array $node, array $keys, string $at): void {
        foreach (array_diff(array_keys($node), $keys) as $key) {
            $this->error($at, 'rscale_err_unknownfield', $key);
        }
    }

    /**
     * A text field. Numbers are taken as text, so that a score may be written 5 or "5".
     *
     * @param array $node
     * @param string $key
     * @param string $at
     * @return string
     */
    private function text(array $node, string $key, string $at): string {
        $value = $node[$key] ?? '';
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            $this->error($at, 'rscale_err_nottext', $key);
            return '';
        }
        return self::tidy((string) $value);
    }

    /**
     * A field that is a list of objects, or one object.
     *
     * @param array $node
     * @param string $key
     * @param string $at
     * @param bool $list True for a list of objects
     * @return array
     */
    private function items(array $node, string $key, string $at, bool $list = true): array {
        $value = $node[$key] ?? [];
        if (!is_array($value) || ($list && (!array_is_list($value) || array_filter($value, static fn($v) => !is_array($v))))) {
            $this->error($at, $list ? 'rscale_err_notlist' : 'rscale_err_notobject', $key);
            return [];
        }
        return $value;
    }

    /**
     * A list of objects that hold text fields only.
     *
     * @param array $node
     * @param string $key
     * @param string[] $fields
     * @param string $what Name of the place, see place()
     * @param string $at
     * @return array
     */
    private function rows(array $node, string $key, array $fields, string $what, string $at): array {
        $rows = [];
        foreach ($this->items($node, $key, $at) as $i => $item) {
            $place = $at . ', ' . self::place($what, $i);
            $this->known($item, $fields, $place);
            $row = [];
            foreach ($fields as $field) {
                $row[$field] = $this->text($item, $field, $place);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * A list of texts.
     *
     * @param array $node
     * @param string $key
     * @param string $at
     * @return string[]
     */
    private function texts(array $node, string $key, string $at): array {
        $value = $node[$key] ?? [];
        if (!is_array($value) || !array_is_list($value) || array_filter($value, static fn($v) => !is_string($v))) {
            $this->error($at, 'rscale_err_nottexts', $key);
            return [];
        }
        return array_map(self::tidy(...), $value);
    }

    /**
     * Where a file stops being JSON. PHP says only that it does, and a comma
     * too many in a file of a thousand lines is not found by looking.
     *
     * @param string $json
     * @return \stdClass line and column, counted from 1
     */
    private static function syntax_error_place(string $json): \stdClass {
        $token = '~\G\s*("(?:[^"\\\\\x00-\x1f]|\\\\(?:["\\\\/bfnrt]|u[0-9a-fA-F]{4}))*+"'
            . '|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null|[{}\[\],:])~';
        $stack = [];
        // What may come next: a value, a key, a colon, or a comma or closing bracket.
        $expect = 'value';
        $empty = false;
        $pos = 0;
        while (preg_match($token, $json, $m, PREG_OFFSET_CAPTURE, $pos)) {
            [$text, $start] = $m[1];
            $close = $text === '}' || $text === ']';
            $value = !$close && !in_array($text, [',', ':'], true);
            $ok = match ($expect) {
                'value' => $value || ($text === ']' && $empty),
                'key' => $text[0] === '"' || ($text === '}' && $empty),
                'colon' => $text === ':',
                default => $stack && ($text === ',' || $text === end($stack)),
            };
            if (!$ok) {
                $pos = $start;
                break;
            }
            $pos = $start + strlen($text);
            $empty = false;
            if ($close) {
                array_pop($stack);
                $expect = 'more';
            } else if ($text === '{' || $text === '[') {
                $stack[] = $text === '{' ? '}' : ']';
                $expect = $text === '{' ? 'key' : 'value';
                $empty = true;
            } else if ($text === ',') {
                $expect = end($stack) === '}' ? 'key' : 'value';
            } else if ($text === ':') {
                $expect = 'value';
            } else {
                $expect = $expect === 'key' ? 'colon' : 'more';
            }
        }
        $pos += strspn($json, " \t\r\n", $pos);
        $before = substr($json, 0, $pos);
        return (object) [
            'line' => substr_count($before, "\n") + 1,
            'column' => $pos - (int) strrpos("\n" . $before, "\n") + 1,
        ];
    }
}
