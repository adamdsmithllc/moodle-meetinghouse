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
 * One exam for the class, with its fields.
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
 * The page where the marks of one exam are typed.
 *
 * Every field goes out with the figure it was drawn with, so that the engine can tell what was changed on the page from
 * what was changed elsewhere in the meantime.
 */
class exam_page {
    /**
     * Save what was typed.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @return stdClass {saved, unchanged, errors: as in marks::save(), with typed: the text of the cell}
     */
    public static function save(stdClass $gb, int $examid): stdClass {
        $new = self::cells('m');
        $drawn = self::cells('d');
        $result = (object) ['saved' => 0, 'unchanged' => 0, 'errors' => []];
        // Part 0 is the exam as a whole: an exam without parts is one field for each student.
        $whole = $new[0] ?? [];
        unset($new[0]);
        $done = [];
        if ($new) {
            $done[] = marks::save($gb, $examid, $new, $drawn);
        }
        if ($whole || !$new) {
            $done[] = marks::save_totals($gb, $examid, $whole, $drawn[0] ?? [], optional_param('reason', '', PARAM_TEXT));
            $new[0] = $whole;
        }
        foreach ($done as $one) {
            $result->saved += $one->saved;
            $result->unchanged += $one->unchanged;
            foreach ($one->errors as $error) {
                $error->typed = $new[$error->partid][$error->userid] ?? '';
                $result->errors[] = $error;
            }
        }
        return $result;
    }

    /**
     * Posted cells. They are named with the part and the student in one key, since a form field of two levels cannot be read.
     *
     * @param string $name
     * @return array part id => userid => text
     */
    private static function cells(string $name): array {
        $out = [];
        foreach (optional_param_array($name, [], PARAM_RAW_TRIMMED) as $key => $text) {
            if (preg_match('/^(\d+)_(\d+)$/', (string) $key, $found)) {
                $out[(int) $found[1]][(int) $found[2]] = $text;
            }
        }
        return $out;
    }

    /**
     * The page.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $grid From gradebook::grid() for this exam
     * @param stdClass $exam From gradebook::require_exam()
     * @param stdClass|null $result From save(), when something could not be saved
     * @return array For the template exam_page
     */
    public static function context(stdClass $gb, stdClass $grid, stdClass $exam, ?stdClass $result): array {
        $scheme = reset($grid->schemes) ?: null;
        $examid = (int) $exam->id;
        $shown = $scheme->exams[$examid] ?? null;
        $errors = [];
        foreach ($result->errors ?? [] as $error) {
            $errors[$error->partid . '_' . $error->userid] = $error;
        }
        $parts = [];
        foreach ($shown->parts ?? [] as $part) {
            $parts[] = ['name' => $part->name, 'detail' => get_string('partdetail', 'mhgradebook', (object) [
                'max' => cells::number($part->maxscore), 'share' => cells::number($part->share)])];
        }
        $rows = [];
        $fields = false;
        $reason = false;
        foreach ($shown ? $grid->students : [] as $userid => $student) {
            $cell = $grid->cells[$userid][$examid];
            $row = ['name' => $student->fullname, 'url' => page::url($gb, 'results', ['user' => $userid])->out(false),
                'cells' => []];
            foreach ($cell->parts as $partid => $part) {
                $row['cells'][] = self::part($gb, $grid->can, $shown, $student, $cell, $partid, $errors);
            }
            $row['result'] = self::result($gb, $grid->can, $shown, $student, $cell, $errors);
            foreach (array_merge($row['cells'], [$row['result']]) as $one) {
                $fields = $fields || isset($one['field']);
            }
            $reason = $reason || (isset($row['result']['field']) && $cell->row && $grid->can->unlock);
            $rows[] = $row;
        }
        $linked = $shown && !$scheme->released && array_filter($shown->parts, static fn($part) => $part->sources);
        return [
            'nav' => page::nav($gb, 'exam', $examid),
            'name' => $exam->name,
            'courses' => $scheme ? implode(', ', $scheme->courses) : '',
            'released' => $scheme && $scheme->released,
            'draft' => $scheme && !$scheme->released,
            'weight' => get_string('weight', 'mhgradebook', cells::number($exam->weight)),
            'max' => $parts || !$shown ? '' : get_string('outof', 'mhgradebook', cells::number($exam->maxscore)),
            'notices' => self::notices($gb, $grid, $exam, $shown),
            'parts' => $parts,
            'hasparts' => (bool) $parts,
            'rows' => $rows,
            'hasrows' => (bool) $rows,
            'filter' => count($rows) > class_page::LONG,
            'fields' => $fields,
            'reason' => $reason,
            'url' => page::url($gb, 'exam', ['exam' => $examid])->out(false),
            'sesskey' => sesskey(),
            'setupurl' => $grid->can->setup ? page::url($gb, 'setup', ['exam' => $examid])->out(false) : '',
            'scalesurl' => page::scales_url($gb, (string) $exam->level),
            'sync' => $linked && $grid->can->type ? class_page::sync($gb, 'exam', $examid) : null,
            'refused' => $errors ? self::refused($grid, $shown, $result) : null,
        ];
    }

    /**
     * What a reader should know before the table.
     *
     * @param stdClass $gb
     * @param stdClass $grid
     * @param stdClass $exam
     * @param stdClass|null $shown The exam with its parts, null when the viewer must wait for the release
     * @return array List of {text, url, link}
     */
    private static function notices(stdClass $gb, stdClass $grid, stdClass $exam, ?stdClass $shown): array {
        if (!$shown) {
            return [['text' => get_string('examwaiting', 'mhgradebook'), 'url' => '', 'link' => '']];
        }
        $out = [];
        $released = $exam->state === 'released';
        $setup = $grid->can->setup && !$released ? page::url($gb, 'setup', ['exam' => $exam->id])->out(false) : '';
        if (!$shown->parts) {
            $out[] = ['text' => get_string('noparts', 'mhgradebook'), 'url' => $setup,
                'link' => get_string('next_parts', 'mhgradebook')];
        } else if (!$shown->sharesvalid) {
            $sum = array_sum(array_map(static fn($part) => (float) $part->share, $shown->parts));
            $out[] = ['text' => get_string('sharesbad', 'mhgradebook', cells::number($sum)), 'url' => $setup,
                'link' => get_string('next_shares', 'mhgradebook')];
        }
        if ($released && $grid->can->type) {
            $out[] = ['text' => get_string($shown->parts ? 'releasednote' : 'releasednote_whole', 'mhgradebook'),
                'url' => '', 'link' => ''];
        } else if ($shown->closed && $shown->parts) {
            $out[] = ['text' => get_string('closednote', 'mhgradebook'), 'url' => '', 'link' => ''];
        }
        return array_merge($out, $grid->students ? [] : class_page::notices($gb, $grid));
    }

    /**
     * The cell of one part: a field, or the mark and why it is not one.
     *
     * @param stdClass $gb
     * @param stdClass $can
     * @param stdClass $exam
     * @param stdClass $student
     * @param stdClass $cell From gradebook::cell()
     * @param int $partid
     * @param stdClass[] $errors By key of the cell
     * @return array
     */
    private static function part(
        stdClass $gb,
        stdClass $can,
        stdClass $exam,
        stdClass $student,
        stdClass $cell,
        int $partid,
        array $errors
    ): array {
        $part = $cell->parts[$partid];
        $label = $student->fullname . ', ' . $exam->parts[$partid]->name;
        $out = cells::part($part);
        if ($part->editable) {
            $out['field'] = self::field($partid . '_' . $student->id, $part->score, $label, $errors);
        } else if ($part->refusal === 'err_locked' && $can->type) {
            $out['words'][] = get_string('locked', 'mhgradebook');
        }
        $unlock = $can->unlock && $part->row && $part->row->locked && !$part->flagged && $exam->state !== 'released';
        if ($part->row && ($can->flag || $unlock)) {
            $key = $can->flag ? ($part->flagged ? 'liftlink' : 'flaglink') : 'unlocklink';
            $out['link'] = ['text' => get_string($key, 'mhgradebook'), 'for' => $label,
                'url' => page::url($gb, 'mark', ['part' => $partid, 'user' => $student->id])->out(false)];
        }
        return $out;
    }

    /**
     * The cell of the whole exam: a field when the exam has no parts, else what the parts come to.
     *
     * @param stdClass $gb
     * @param stdClass $can
     * @param stdClass $exam
     * @param stdClass $student
     * @param stdClass $cell From gradebook::cell()
     * @param stdClass[] $errors By key of the cell
     * @return array
     */
    private static function result(
        stdClass $gb,
        stdClass $can,
        stdClass $exam,
        stdClass $student,
        stdClass $cell,
        array $errors
    ): array {
        $out = cells::result($cell, $exam);
        $label = $student->fullname . ', ' . $exam->name;
        if (!$exam->parts) {
            // The field holds the score; the percent beside it would be a second figure for the same thing.
            $out['value'] = cells::number($cell->score);
            if ($cell->editable) {
                $out['field'] = self::field('0_' . $student->id, $cell->score, $label, $errors);
            } else if ($cell->row && !$cell->flagged && $can->type && $cell->covered) {
                $out['words'][] = get_string('locked', 'mhgradebook');
            }
            $url = $cell->row && $can->flag ? page::exam_flag_url((int) $exam->id, (int) $student->id) : '';
            $text = $cell->flagged ? 'liftlink' : 'flaglink';
        } else {
            $open = $cell->editable || $cell->canreturn || ($cell->row && $can->flag);
            $url = $open ? page::url($gb, 'total', ['exam' => $exam->id, 'user' => $student->id])->out(false) : '';
            $text = 'totallink';
        }
        if ($url !== '') {
            $out['link'] = ['text' => get_string($text, 'mhgradebook'), 'for' => $label, 'url' => $url];
        }
        return $out;
    }

    /**
     * A field for a mark.
     *
     * @param string $key Part and student
     * @param float|null $score As it stands
     * @param string $label
     * @param stdClass[] $errors
     * @return array
     */
    private static function field(string $key, ?float $score, string $label, array $errors): array {
        $drawn = marks::fmt($score);
        $error = $errors[$key] ?? null;
        // Text that is no mark stays in its field to be put right. In a cell somebody else has changed the newer figure
        // is shown instead, or sending the page again would write over it.
        $value = $error && $error->code === 'err_range' ? $error->typed : $drawn;
        return ['key' => $key, 'value' => $value, 'drawn' => $drawn, 'label' => $label, 'bad' => (bool) $error];
    }

    /**
     * The cells that were not saved, each with what was typed and why it was refused.
     *
     * @param stdClass $grid
     * @param stdClass|null $exam
     * @param stdClass $result From save()
     * @return array
     */
    private static function refused(stdClass $grid, ?stdClass $exam, stdClass $result): array {
        $list = [];
        foreach ($result->errors as $error) {
            $who = $grid->students[$error->userid]->fullname ?? get_string('unknownstudent', 'mhgradebook');
            $part = $exam->parts[$error->partid]->name ?? '';
            $list[] = [
                'cell' => $who . ($part === '' ? '' : ', ' . $part),
                'key' => $error->partid . '_' . $error->userid,
                'typed' => $error->typed === '' ? get_string('typednothing', 'mhgradebook')
                    : get_string('typed', 'mhgradebook', \core_text::substr($error->typed, 0, 30)),
                'why' => $error->message,
            ];
        }
        return ['count' => count($list), 'saved' => get_string('saved', 'mhgradebook', $result->saved), 'list' => $list];
    }
}
