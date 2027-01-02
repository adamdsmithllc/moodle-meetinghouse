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
 * Marks and results in words.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\output;

use local_meetinghouse_transcript\exam_scheme_engine;
use mod_mhgradebook\totals;
use stdClass;

/**
 * Turns the cells of gradebook::grid() into what the template mark prints.
 *
 * Where a figure comes from is always written out: a color or an icon alone tells some readers nothing.
 */
class cells {
    /**
     * A figure for people.
     *
     * @param float|string|null $number
     * @return string
     */
    public static function number($number): string {
        return $number === null ? '' : format_float((float) $number, 2, true, true);
    }

    /**
     * The mark on one part.
     *
     * @param stdClass $part From gradebook::cell()
     * @return array {value, flagged, blank, words}
     */
    public static function part(stdClass $part): array {
        $words = [];
        if ($part->missed) {
            $words[] = get_string('missed', 'mhgradebook');
        } else if (!empty($part->origin)) {
            $words[] = get_string('origin_' . $part->origin, 'mhgradebook');
        }
        return self::line($part->score === null ? '' : self::number($part->score), $part->flagged, $words);
    }

    /**
     * The result of one exam, in percent.
     *
     * @param stdClass $cell From gradebook::cell()
     * @param stdClass $exam With maxscore and parts
     * @return array {value, flagged, blank, words}
     */
    public static function result(stdClass $cell, stdClass $exam): array {
        if ($cell->status === 'partial') {
            $marked = count(array_filter($cell->parts, static fn($part) => $part->score !== null));
            return self::line($cell->sofar === null ? '' : self::number($cell->sofar) . '%', false, [
                get_string('sofar', 'mhgradebook', (object) ['marked' => $marked, 'parts' => count($exam->parts)])]);
        }
        if ($cell->status === 'none') {
            return self::line('', false, []);
        }
        $max = (float) $exam->maxscore;
        // Under a flag this is the score earned, which the template strikes through.
        $pct = $max > 0 ? totals::whole($cell->score / $max * 100) : 0.0;
        return self::line(self::number($pct) . '%', $cell->flagged, [self::source($cell, (bool) $exam->parts)]);
    }

    /**
     * Where the score of an exam comes from.
     *
     * @param stdClass $cell
     * @param bool $parts Whether the exam has parts
     * @return string
     */
    public static function source(stdClass $cell, bool $parts): string {
        if ($cell->source === exam_scheme_engine::SOURCE_TYPED) {
            return get_string($parts ? 'source_over' : 'origin_typed', 'mhgradebook');
        }
        return get_string($cell->source === exam_scheme_engine::SOURCE_PARTS ? 'source_parts' : 'origin_carried', 'mhgradebook');
    }

    /**
     * What the exams of a scheme add up to for one student.
     *
     * @param stdClass $total From gradebook::sum_up()
     * @return array {value, flagged, blank, words}
     */
    public static function total(stdClass $total): array {
        return self::line($total->total === null ? '' : self::number($total->total) . '%', false, $total->total === null
            || $total->complete ? [] : [get_string('totalsofar', 'mhgradebook', self::number($total->weight))]);
    }

    /**
     * The fields the template reads.
     *
     * @param string $value
     * @param bool $flagged
     * @param string[] $words
     * @return array
     */
    private static function line(string $value, bool $flagged, array $words): array {
        return ['value' => $value, 'flagged' => $flagged, 'blank' => $value === '' && !$words, 'words' => $words];
    }
}
