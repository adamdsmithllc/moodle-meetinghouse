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

namespace local_meetinghouse_transcript\output;

use local_meetinghouse_transcript\rating_scale_format;

/**
 * The plain form that changes a draft: what its template needs, and a scale
 * read back from what was posted.
 *
 * Every field sits in one flat array f, as optional_param_array() takes no
 * nested ones: f[band_0_score], f[crit_2_d_4] for criterion 2 at band 4.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class rating_scale_editor {
    /** @var string[] Single fields, and whether each holds one text or a list with one entry on a line. */
    private const SINGLE = [
        'note' => false, 'language' => false, 'credit' => false, 'overall' => false, 'groupnote' => false, 'zerolead' => false,
        'rules' => true, 'zeronotes' => true,
    ];

    /** @var array Rows that can be added: list => [prefix of its fields, fields]. */
    private const ROWS = [
        'bands' => ['band', ['score', 'name']],
        'criteria' => ['crit', ['name', 'about']],
        'groups' => ['group', ['name', 'about', 'covers', 'examples']],
        'conditions' => ['cond', ['name', 'text']],
        'sources' => ['source', ['name', 'text']],
    ];

    /**
     * The lists an "add" button exists for.
     *
     * @return string[]
     */
    public static function lists(): array {
        return array_keys(self::ROWS);
    }

    /**
     * Put an empty row at the end of a list.
     *
     * @param array $content
     * @param string $list One of lists()
     * @return array
     */
    public static function add_row(array $content, string $list): array {
        if (count($content[$list]) >= rating_scale_format::MAXROWS) {
            return $content;
        }
        $row = array_fill_keys(self::ROWS[$list][1], '');
        if ($list === 'criteria') {
            $row['descriptors'] = array_fill(0, count($content['bands']), '');
        } else if ($list === 'groups') {
            $row['examples'] = [];
        } else if ($list === 'bands') {
            foreach ($content['criteria'] as &$criterion) {
                $criterion['descriptors'][] = '';
            }
        }
        $content[$list][] = $row;
        return $content;
    }

    /**
     * Read the posted fields as a scale. Rows ticked for removal are left out,
     * and bands and criteria are put in the order of their numbers.
     *
     * @param string[] $f The posted array f
     * @return array
     */
    public static function from_post(array $f): array {
        $content = rating_scale_format::blank();
        foreach (self::SINGLE as $field => $islist) {
            $content[$field] = $islist ? self::lines($f[$field] ?? '') : rating_scale_format::tidy($f[$field] ?? '');
        }
        $bands = self::order($f, 'band', 'score');
        foreach (self::ROWS as $list => [$prefix, $fields]) {
            foreach (self::order($f, $prefix, $fields[0]) as $i) {
                $row = [];
                foreach ($fields as $field) {
                    $value = $f["{$prefix}_{$i}_{$field}"] ?? '';
                    $row[$field] = $field === 'examples' ? self::lines($value) : rating_scale_format::tidy($value);
                }
                if ($list === 'criteria') {
                    $row['descriptors'] = array_map(
                        static fn($b) => rating_scale_format::tidy($f["crit_{$i}_d_{$b}"] ?? ''),
                        $bands
                    );
                }
                $content[$list][] = $row;
            }
        }
        return $content;
    }

    /**
     * What the template needs.
     *
     * @param array $content
     * @return array
     */
    public static function context(array $content): array {
        $context = [];
        foreach (self::SINGLE as $field => $islist) {
            $context[$field] = $islist ? implode("\n", $content[$field]) : $content[$field];
        }
        foreach (self::ROWS as $list => [$prefix, $fields]) {
            $context[$list] = [];
            foreach ($content[$list] as $i => $row) {
                $item = ['index' => $i, 'number' => $i + 1];
                foreach ($fields as $field) {
                    $item[$field] = $field === 'examples' ? implode("\n", $row[$field]) : $row[$field];
                }
                if ($list === 'criteria') {
                    $item['cells'] = [];
                    foreach ($content['bands'] as $b => $band) {
                        $item['cells'][] = ['band' => $b, 'label' => trim($band['score'] . ' ' . $band['name']) ?: '#' . ($b + 1),
                            'descriptor' => $row['descriptors'][$b] ?? ''];
                    }
                }
                $context[$list][] = $item;
            }
        }
        return $context;
    }

    /**
     * The posted rows of one kind that stay, by their position number.
     *
     * @param string[] $f
     * @param string $prefix
     * @param string $first A field every row of the kind has
     * @return int[] Indexes of the rows
     */
    private static function order(array $f, string $prefix, string $first): array {
        $position = [];
        for ($i = 0; isset($f["{$prefix}_{$i}_{$first}"]); $i++) {
            if (empty($f["{$prefix}_{$i}_remove"])) {
                // A row without a usable number keeps the place it had.
                $given = $f["{$prefix}_{$i}_order"] ?? '';
                $position[$i] = is_numeric($given) ? (float) $given : $i + 1;
            }
        }
        asort($position);
        return array_keys($position);
    }

    /**
     * One entry for each line that is not empty.
     *
     * @param string $text
     * @return string[]
     */
    private static function lines(string $text): array {
        $lines = array_map(rating_scale_format::tidy(...), preg_split('/\R/u', $text) ?: []);
        return array_values(array_filter($lines, static fn($line) => $line !== ''));
    }
}
