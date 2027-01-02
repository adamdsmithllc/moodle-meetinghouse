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
use local_meetinghouse_transcript\rating_scales;

/**
 * What the template of one rating scale needs.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class rating_scale_view {
    /** @var string[] Languages written from right to left, by their first subtag. */
    private const RTL = ['ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'ks', 'ps', 'sd', 'ug', 'ur', 'yi'];

    /**
     * One version of a scale.
     *
     * @param \stdClass $version As rating_scales::get_version() gives it
     * @return array
     */
    public static function context(\stdClass $version): array {
        $content = $version->content;
        $html = rating_scale_format::html(...);
        $pairs = static fn(array $rows, string $field): array => array_map(
            static fn($row) => ['name' => $html($row['name']), 'text' => $html($row[$field])],
            $rows
        );
        $bands = [];
        foreach ($content['bands'] as $band) {
            $bands[] = ['score' => $html($band['score']), 'name' => $html($band['name'])];
        }
        $criteria = [];
        foreach ($content['criteria'] as $criterion) {
            $cells = [];
            foreach ($bands as $i => $band) {
                $cells[] = $band + ['text' => $html($criterion['descriptors'][$i] ?? '')];
            }
            $criteria[] = ['name' => $html($criterion['name']), 'about' => $html($criterion['about']), 'cells' => $cells];
        }
        $groups = [];
        foreach ($content['groups'] as $group) {
            $groups[] = ['name' => $html($group['name']), 'about' => $html($group['about']), 'covers' => $html($group['covers']),
                'examples' => array_map($html, $group['examples'])];
        }
        $language = str_replace('_', '-', $content['language']);
        return [
            'label' => rating_scales::label($version->skill, $version->scalelevel),
            'note' => $html($content['note']),
            'language' => $language,
            'direction' => in_array(strtolower(strtok($language, '-')), self::RTL, true) ? 'rtl' : 'ltr',
            'uilanguage' => str_replace('_', '-', current_language()),
            'overall' => $html($content['overall']),
            'bands' => $bands,
            'bandcount' => count($bands),
            'criteria' => $criteria,
            'hasgroups' => (bool) $groups,
            'groups' => $groups,
            'groupnote' => $html($content['groupnote']),
            'hasrules' => (bool) $content['rules'],
            'rules' => array_map($html, $content['rules']),
            'haszero' => (bool) $content['conditions'],
            'zerolead' => $html($content['zerolead']),
            'conditions' => $pairs($content['conditions'], 'text'),
            'haszeronotes' => (bool) $content['zeronotes'],
            'zeronotes' => array_map($html, $content['zeronotes']),
            'hassources' => (bool) $content['sources'],
            'sources' => $pairs($content['sources'], 'text'),
            'credit' => $html($content['credit']),
        ];
    }

    /**
     * Which version this is and since when, in one line.
     *
     * @param \stdClass $version
     * @return string Plain text
     */
    public static function version_line(\stdClass $version): string {
        $component = 'local_meetinghouse_transcript';
        if (!$version->timepublished) {
            return get_string('rscale_version_draft', $component);
        }
        $format = get_string('strftimedate', 'langconfig');
        return get_string($version->timeended ? 'rscale_version_ended' : 'rscale_version_current', $component, (object) [
            'version' => $version->version,
            'from' => userdate($version->timepublished, $format),
            'to' => userdate($version->timeended, $format),
        ]);
    }
}
