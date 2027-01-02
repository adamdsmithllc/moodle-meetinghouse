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
 * The whole class on every exam.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\output;

use mod_mhgradebook\access;
use mod_mhgradebook\gradebook;
use mod_mhgradebook\marks;
use mod_mhgradebook\page;
use moodle_url;
use stdClass;

/**
 * The class page and its file.
 */
class class_page {
    /** Students on a page before it offers a box to find one. */
    public const LONG = 10;

    /**
     * Why there is no table, or what it leaves out, with the next step for those who can take it.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass|null $grid From gradebook::grid(); null when the viewer does not see the class
     * @return array List of {text, url, link}
     */
    public static function notices(stdClass $gb, ?stdClass $grid): array {
        $system = \context_system::instance();
        $notice = fn(string $text, string $url = '', string $link = ''): array => [
            'text' => $text, 'url' => $url, 'link' => $link === '' ? '' : get_string($link, 'mhgradebook')];
        $schemeurl = has_capability('local/meetinghouse_transcript:manageexamschemes', $system)
            ? (new moodle_url('/local/meetinghouse_transcript/exam_schemes.php'))->out(false) : '';
        $settings = has_capability('moodle/course:manageactivities', $gb->context)
            ? (new moodle_url('/course/modedit.php', ['update' => $gb->cm->id]))->out(false) : '';
        $why = access::notice($gb);
        if ($why !== '') {
            return [$gb->groupid && $gb->cohortid ? $notice($why) : $notice($why, $settings, 'next_settings')];
        }
        $out = [];
        $schemes = gradebook::schemes($gb);
        if (!$schemes) {
            $out[] = $notice(get_string($gb->cohortid ? 'noscheme' : 'noprogram', 'mhgradebook'), $schemeurl, 'next_scheme');
        } else if (!array_filter($schemes, static fn($scheme) => $scheme->exams)) {
            $out[] = $notice(get_string('noexams', 'mhgradebook'), $schemeurl, 'next_scheme');
        }
        if (!$grid->students) {
            $members = has_capability('moodle/course:managegroups', $gb->context)
                ? (new moodle_url('/group/members.php', ['group' => $gb->groupid]))->out(false) : '';
            $out[] = $notice(get_string('nostudents', 'mhgradebook'), $members, 'next_members');
        }
        if ($grid->waiting) {
            $out[] = $notice(get_string('waiting', 'mhgradebook'));
        }
        return $out;
    }

    /**
     * The page.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $grid From gradebook::grid()
     * @param int[] $open Exams whose parts are shown
     * @return array For the template class_page
     */
    public static function context(stdClass $gb, stdClass $grid, array $open): array {
        $ids = self::ids($gb, $grid);
        $schemes = [];
        $last = array_key_last($grid->schemes);
        foreach ($grid->students ? $grid->schemes : [] as $schemeid => $scheme) {
            $heads = [];
            $subheads = [];
            foreach ($scheme->exams as $examid => $exam) {
                $opened = $exam->parts && in_array($examid, $open, true);
                $others = $opened ? array_diff($open, [$examid]) : array_merge($open, [$examid]);
                $heads[] = [
                    'name' => $exam->name,
                    'url' => page::url($gb, 'exam', ['exam' => $examid])->out(false),
                    'weight' => get_string('weight', 'mhgradebook', cells::number($exam->weight)),
                    'notready' => $exam->parts && !$exam->sharesvalid,
                    'parts' => count($exam->parts),
                    'opened' => $opened,
                    'span' => $opened ? count($exam->parts) + 1 : 1,
                    'toggleurl' => page::url($gb, 'grid', ['open' => implode(',', $others)])->out(false) . '#scheme' . $schemeid,
                ];
                foreach ($opened ? $exam->parts : [] as $part) {
                    $subheads[] = ['name' => $part->name, 'detail' => get_string('partdetail', 'mhgradebook', (object) [
                        'max' => cells::number($part->maxscore), 'share' => cells::number($part->share)])];
                }
                if ($opened) {
                    $subheads[] = ['name' => get_string('result', 'mhgradebook'), 'detail' => ''];
                }
            }
            $rows = [];
            foreach ($grid->students as $userid => $student) {
                $rows[] = [
                    'name' => $student->fullname,
                    'url' => page::url($gb, 'results', ['user' => $userid])->out(false),
                    'idnumber' => $ids ? $student->idnumber : '',
                    'cells' => self::cells($scheme, $grid->cells[$userid], $open),
                    'total' => cells::total($grid->totals[$userid][$schemeid]),
                ];
            }
            $schemes[] = [
                'id' => $schemeid,
                'courses' => implode(', ', $scheme->courses),
                'released' => $scheme->released,
                'show' => $schemeid === $last || array_intersect($open, array_keys($scheme->exams)),
                'heads' => $heads,
                'subheads' => $subheads,
                'twolines' => (bool) $subheads,
                'rows' => $rows,
            ];
        }
        $linked = self::linked($grid);
        return [
            'nav' => page::nav($gb, 'grid'),
            'notices' => self::notices($gb, $grid),
            'schemes' => $schemes,
            'ids' => $ids,
            'summary' => !$schemes ? '' : get_string('classsummary', 'mhgradebook', (object) ['students' => count($grid->students),
                'exams' => array_sum(array_map(static fn($scheme) => count($scheme->exams), $grid->schemes))]),
            'filter' => $schemes && count($grid->students) > self::LONG,
            'csvurl' => $schemes ? page::url($gb, 'grid', ['download' => 'csv'])->out(false) : '',
            'sync' => $linked && $grid->can->type ? self::sync($gb) : null,
        ];
    }

    /**
     * The button that reads quizzes and assignments again.
     *
     * @param stdClass $gb
     * @param string $back Page to come back to
     * @param int $examid
     * @return array For the template sync
     */
    public static function sync(stdClass $gb, string $back = 'grid', int $examid = 0): array {
        return ['url' => page::url($gb, 'sync')->out(false), 'sesskey' => sesskey(), 'back' => $back, 'exam' => $examid];
    }

    /**
     * Does any exam of the class read a quiz or an assignment?
     *
     * @param stdClass $grid
     * @return bool
     */
    private static function linked(stdClass $grid): bool {
        foreach ($grid->schemes as $scheme) {
            foreach ($scheme->exams as $exam) {
                if (!$scheme->released && array_filter($exam->parts, static fn($part) => $part->sources)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Are there ID numbers to show, and may this person read them?
     *
     * @param stdClass $gb
     * @param stdClass $grid
     * @return bool
     */
    private static function ids(stdClass $gb, stdClass $grid): bool {
        return has_capability('moodle/site:viewuseridentity', $gb->context)
            && array_filter($grid->students, static fn($student) => trim((string) $student->idnumber) !== '');
    }

    /**
     * One student's line in one scheme.
     *
     * @param stdClass $scheme
     * @param stdClass[] $cells exam id => cell
     * @param int[] $open
     * @return array[] For the template mark
     */
    private static function cells(stdClass $scheme, array $cells, array $open): array {
        $out = [];
        foreach ($scheme->exams as $examid => $exam) {
            $cell = $cells[$examid];
            if ($exam->parts && in_array($examid, $open, true)) {
                foreach ($cell->parts as $part) {
                    $out[] = cells::part($part);
                }
            }
            $out[] = cells::result($cell, $exam);
        }
        return $out;
    }

    /**
     * The table as rows of a file: every part, what each exam comes to, and where that is from.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $grid From gradebook::grid()
     * @return array[]
     */
    public static function csv_rows(stdClass $gb, stdClass $grid): array {
        $str = static fn(string $key, $a = null): string => get_string($key, 'mhgradebook', $a);
        $ids = self::ids($gb, $grid);
        $head = array_merge([$str('student')], $ids ? [get_string('idnumber')] : []);
        foreach ($grid->schemes as $scheme) {
            $level = count($grid->schemes) > 1 ? self::plain(implode(', ', $scheme->courses)) . ', ' : '';
            foreach ($scheme->exams as $exam) {
                foreach ($exam->parts as $part) {
                    $head[] = $level . $str('csv_part', (object) [
                        'exam' => $exam->name, 'part' => $part->name, 'max' => marks::fmt($part->maxscore)]);
                }
                foreach (['csv_result', 'csv_sofar', 'csv_about'] as $column) {
                    $head[] = $level . $str($column, $exam->name);
                }
            }
            $head[] = $level . $str('csv_total');
        }
        $rows = [$head];
        foreach ($grid->students as $userid => $student) {
            $row = array_merge([$student->fullname], $ids ? [$student->idnumber] : []);
            foreach ($grid->schemes as $schemeid => $scheme) {
                foreach ($scheme->exams as $examid => $exam) {
                    $cell = $grid->cells[$userid][$examid];
                    foreach ($cell->parts as $part) {
                        $row[] = marks::fmt($part->counted);
                    }
                    array_push($row, marks::fmt($cell->pct), marks::fmt($cell->sofar), self::about($cell, $exam));
                }
                $row[] = marks::fmt($grid->totals[$userid][$schemeid]->total);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * What a reader of the file must know about a result: where it is from, what was flagged, what was missed.
     *
     * @param stdClass $cell
     * @param stdClass $exam
     * @return string
     */
    private static function about(stdClass $cell, stdClass $exam): string {
        $out = $cell->source === '' ? [] : [cells::source($cell, (bool) $exam->parts)];
        if ($cell->flagged) {
            $out[] = get_string('csv_flagged', 'mhgradebook', marks::fmt($cell->score));
        }
        foreach ($cell->parts as $partid => $part) {
            $name = $exam->parts[$partid]->name . ': ';
            if ($part->flagged) {
                $out[] = $name . get_string('csv_flagged', 'mhgradebook', marks::fmt($part->score));
            } else if ($part->missed) {
                $out[] = $name . get_string('missed', 'mhgradebook');
            }
        }
        return implode('; ', $out);
    }

    /**
     * Text without the entities of a formatted name.
     *
     * @param string $formatted
     * @return string
     */
    private static function plain(string $formatted): string {
        return html_entity_decode($formatted, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Send the file and stop.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $grid From gradebook::grid()
     */
    public static function send_csv(stdClass $gb, stdClass $grid): never {
        $rows = self::csv_rows($gb, $grid);
        $name = self::plain(gradebook::class_name($gb)) . '-' . userdate(time(), '%Y%m%d');
        \core\session\manager::write_close();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . clean_filename($name . '.csv') . '"');
        header('Cache-Control: private, must-revalidate, max-age=0');
        $out = fopen('php://output', 'w');
        // The byte order mark is what makes a spreadsheet read accented names correctly.
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($out, array_map(static function (string $text): string {
                // A name that begins like a formula would run as one in a spreadsheet.
                return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
            }, $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }
}
