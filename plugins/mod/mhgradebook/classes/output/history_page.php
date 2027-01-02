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
 * What was done to the results of a class.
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
 * The history, newest first.
 */
class history_page {
    /** Lines on a page. */
    public const PER_PAGE = 50;

    /**
     * The page.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $userid Only this student; 0 for the class
     * @param int $examid Only this exam; 0 for all
     * @param int $page
     * @return array For the template history_page, and count
     */
    public static function context(stdClass $gb, int $userid, int $examid, int $page): array {
        [$rows, $count] = gradebook::history($gb, $userid, $examid, $page, self::PER_PAGE);
        $students = gradebook::roster($gb);
        $people = self::people($rows);
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = [
                'when' => userdate((int) $row->timechanged, get_string('strftimedatetimeshort', 'langconfig')),
                'student' => $row->userid ? ($students[$row->userid]->fullname ?? '') : get_string('wholeclass', 'mhgradebook'),
                'what' => (string) $row->label,
                'action' => self::action($row),
                'old' => cells::number($row->oldscore),
                'new' => cells::number($row->newscore),
                'moved' => $row->oldscore !== null || $row->newscore !== null,
                'note' => (string) $row->note,
                // A mark that came by itself has nobody behind it, and least of all the student who handed in the quiz.
                'by' => $row->changedby ? ($people[$row->changedby] ?? '') : get_string('byitself', 'mhgradebook'),
            ];
        }
        return [
            'nav' => page::nav($gb, 'history'),
            'url' => page::url($gb, 'history')->out(false),
            'id' => $gb->cm->id,
            'students' => array_values(array_map(static fn($student) => ['id' => $student->id, 'name' => $student->fullname,
                'selected' => (int) $student->id === $userid], $students)),
            'exams' => self::exams($gb, $examid),
            'rows' => $lines,
            'hasrows' => (bool) $lines,
            'count' => $count,
            'filtered' => $userid || $examid,
        ];
    }

    /**
     * What was done, in words.
     *
     * @param stdClass $row
     * @return string
     */
    private static function action(stdClass $row): string {
        $key = ((int) $row->origin === 1 ? 'score_' : 'action_') . $row->action;
        return get_string_manager()->string_exists($key, 'mhgradebook') ? get_string($key, 'mhgradebook') : $row->action;
    }

    /**
     * The names of the people who made the changes.
     *
     * @param stdClass[] $rows
     * @return string[] userid => full name
     */
    private static function people(array $rows): array {
        global $DB;
        $ids = array_filter(array_unique(array_column($rows, 'changedby')));
        $fields = implode(', ', \core_user\fields::for_name()->get_required_fields());
        return array_map('fullname', $DB->get_records_list('user', 'id', $ids, '', 'id, ' . $fields));
    }

    /**
     * The exams to choose from, with their level when there is more than one.
     *
     * @param stdClass $gb
     * @param int $examid The one chosen
     * @return array[]
     */
    private static function exams(stdClass $gb, int $examid): array {
        $schemes = gradebook::schemes($gb);
        $out = [];
        foreach ($schemes as $scheme) {
            $level = count($schemes) > 1 ? html_entity_decode(implode(', ', $scheme->courses), ENT_QUOTES, 'UTF-8') . ': ' : '';
            foreach ($scheme->exams as $id => $exam) {
                $out[] = ['id' => $id, 'name' => $level . $exam->name, 'selected' => $id === $examid];
            }
        }
        return $out;
    }
}
