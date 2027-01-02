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
 * The results of one student.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\output;

use mod_mhgradebook\gradebook;
use mod_mhgradebook\page;
use stdClass;

/**
 * One student's exams in every class of the program, for the student and for the staff of the class.
 *
 * Everything comes from gradebook::student_results(), which leaves out what the reader may not know.
 */
class results_page {
    /**
     * The page.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $results From gradebook::student_results()
     * @return array For the template results_page
     */
    public static function context(stdClass $gb, stdClass $results): array {
        $schemes = [];
        $level = '';
        foreach ($results->schemes as $schemeid => $scheme) {
            $exams = [];
            foreach ($scheme->exams as $exam) {
                $level = $exam->level ?: $level;
                $exams[] = self::exam($gb, $exam, $results->own);
            }
            $schemes[] = [
                'id' => $schemeid,
                'courses' => implode(', ', $scheme->courses),
                'draft' => !$scheme->released,
                'when' => $scheme->released && $scheme->releasedat
                    ? userdate((int) $scheme->releasedat, get_string('strftimedate', 'langconfig')) : '',
                'total' => cells::total($scheme->total),
                'exams' => $exams,
            ];
        }
        // The class somebody is in now comes first; the store lists the oldest first.
        return [
            'nav' => $results->own ? null : page::nav($gb, 'results'),
            'student' => $results->own ? '' : gradebook::roster($gb)[$results->userid]->fullname,
            'own' => $results->own,
            'schemes' => array_reverse($schemes),
            'hasschemes' => (bool) $schemes,
            'scalesurl' => page::scales_url($gb, (string) $level),
        ];
    }

    /**
     * One exam with its parts.
     *
     * @param stdClass $gb
     * @param stdClass $exam
     * @param bool $own
     * @return array
     */
    private static function exam(stdClass $gb, stdClass $exam, bool $own): array {
        $cell = $exam->cell;
        $result = cells::result($cell, $exam);
        // How a score came about is for the staff; the student sees what it is made of in the parts.
        if ($own && $cell->status === 'done') {
            $result['words'] = [];
        }
        $parts = [];
        foreach ($cell->parts as $partid => $part) {
            $mark = cells::part($part);
            $parts[] = [
                'name' => $exam->parts[$partid]->name,
                'mark' => $mark,
                'max' => cells::number($exam->parts[$partid]->maxscore),
                'share' => cells::number($exam->parts[$partid]->share),
                'note' => (string) ($part->flagnote ?? ''),
            ];
        }
        return [
            'name' => $exam->name,
            'url' => $own ? '' : page::url($gb, 'exam', ['exam' => $exam->id])->out(false),
            'weight' => get_string('weight', 'mhgradebook', cells::number($exam->weight)),
            'result' => $result,
            'parts' => $parts,
            'hasparts' => (bool) $parts,
            'note' => (string) ($cell->flagnote ?? ''),
        ];
    }
}
