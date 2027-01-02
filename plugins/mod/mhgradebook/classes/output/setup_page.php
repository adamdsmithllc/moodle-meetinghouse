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
 * The parts of an exam and what marks them.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\output;

use mod_mhgradebook\gradebook;
use mod_mhgradebook\marks;
use mod_mhgradebook\page;
use mod_mhgradebook\proposals;
use mod_mhgradebook\structure;
use moodle_url;
use stdClass;

/**
 * The page that sets up one exam.
 *
 * What the schedule and the quiz map suggest is filled in and called a proposal until the person saves it.
 */
class setup_page {
    /** Empty lines for more parts. */
    private const EMPTY_LINES = 3;

    /** The fields of a part, as the form names them. */
    private const FIELDS = ['id', 'order', 'code', 'name', 'maxscore', 'share', 'removed'];

    /**
     * The lines of the parts form as they were sent.
     *
     * @return stdClass[] List of {id, order, code, name, maxscore, share, removed}, texts as typed
     */
    public static function posted_parts(): array {
        $columns = [];
        foreach (self::FIELDS as $field) {
            $columns[$field] = optional_param_array('p' . $field, [], PARAM_RAW_TRIMMED);
        }
        $out = [];
        foreach (array_keys($columns['code']) as $i) {
            $line = new stdClass();
            foreach (self::FIELDS as $field) {
                $line->$field = clean_param((string) ($columns[$field][$i] ?? ''), PARAM_TEXT);
            }
            $out[] = $line;
        }
        return $out;
    }

    /**
     * Save the parts.
     *
     * @param int $examid
     * @param stdClass[] $lines From posted_parts()
     */
    public static function save_parts(int $examid, array $lines): void {
        $rows = [];
        foreach ($lines as $i => $line) {
            if ($line->removed || (!$line->id && $line->code . $line->name . $line->maxscore . $line->share === '')) {
                continue;
            }
            $rows[] = ['place' => [$line->order === '' ? PHP_INT_MAX : (int) $line->order, $i], 'id' => (int) $line->id,
                'code' => $line->code === '' ? $line->name : $line->code, 'name' => $line->name,
                // What is no number is no maximum, and the engine says so.
                'maxscore' => (float) unformat_float($line->maxscore, true), 'share' => self::share($line->share)];
        }
        usort($rows, static fn($one, $other) => $one['place'] <=> $other['place']);
        structure::save_parts($examid, $rows);
    }

    /**
     * A share as typed.
     *
     * @param string $text
     * @return float Under 0, which the engine refuses, for what is no number
     */
    private static function share(string $text): float {
        $share = unformat_float($text, true);
        return $share === false ? -1.0 : (float) $share;
    }

    /**
     * Save which quizzes and assignments mark the parts.
     *
     * @param int $examid
     */
    public static function save_links(int $examid): void {
        $partof = [];
        foreach (optional_param_array('link', [], PARAM_INT) as $key => $partid) {
            // A dash in the name of the field, since a colon is not kept in one.
            $partof[str_replace('-', ':', clean_param((string) $key, PARAM_ALPHANUMEXT))] = (int) $partid;
        }
        structure::save_exam_links($examid, $partof);
    }

    /**
     * The page.
     *
     * @param stdClass $gb From gradebook::get()
     * @param stdClass $exam From gradebook::require_exam()
     * @param stdClass[]|null $lines The parts form as sent, when it could not be saved
     * @param bool $propose Put papers of the schedule that are no part yet in the table
     * @return array For the template setup_page
     */
    public static function context(stdClass $gb, stdClass $exam, ?array $lines, bool $propose): array {
        $examid = (int) $exam->id;
        $parts = structure::parts($examid);
        $released = $exam->state === 'released';
        $proposed = $released ? [] : proposals::parts($gb, $examid);
        $sum = array_sum(array_map(static fn($part) => (float) $part->share, $parts));
        $linked = (bool) array_filter($parts, static fn($part) => $part->sources);
        return [
            'nav' => page::nav($gb, 'setup', $examid),
            'name' => $exam->name,
            'backurl' => page::url($gb, 'exam', ['exam' => $examid])->out(false),
            'url' => page::url($gb, 'setup', ['exam' => $examid])->out(false),
            'sesskey' => sesskey(),
            'released' => $released,
            'lines' => self::lines($parts, $parts && !$propose ? [] : $proposed, $lines, $released),
            'proposed' => $proposed && (!$parts || $propose) && $lines === null,
            'missing' => $parts && !$propose ? implode(', ', array_column($proposed, 'name')) : '',
            'proposeurl' => page::url($gb, 'setup', ['exam' => $examid, 'propose' => 1])->out(false),
            'hasparts' => (bool) $parts,
            'sharesok' => structure::shares_valid($parts),
            'sum' => cells::number($sum),
            'links' => $parts ? self::links($gb, $exam, $parts, $released) : null,
            'sync' => $linked && !$released ? class_page::sync($gb, 'setup', $examid) : null,
        ];
    }

    /**
     * The lines of the parts form.
     *
     * @param stdClass[] $parts
     * @param stdClass[] $proposed
     * @param stdClass[]|null $typed
     * @param bool $released
     * @return array[]
     */
    private static function lines(array $parts, array $proposed, ?array $typed, bool $released): array {
        $lines = $typed;
        if ($lines === null) {
            $lines = [];
            foreach (array_merge(array_values($parts), $proposed) as $i => $part) {
                $lines[] = (object) ['id' => $part->id ?? '', 'order' => $i + 1, 'code' => $part->code, 'name' => $part->name,
                    'maxscore' => marks::fmt($part->maxscore), 'share' => self::exact($part->share), 'removed' => '',
                    'proposed' => empty($part->id)];
            }
            for ($i = 0; $i < ($released ? 0 : self::EMPTY_LINES); $i++) {
                $lines[] = (object) array_fill_keys(self::FIELDS, '');
            }
        }
        foreach ($lines as $i => $line) {
            $line->i = $i;
            $line->line = get_string('line', 'mhgradebook', $i + 1);
            $line->proposed ??= false;
        }
        return array_map(static fn($line) => (array) $line, array_values($lines));
    }

    /**
     * A share with the third decimal it may have.
     *
     * @param float|string|null $share
     * @return string
     */
    private static function exact($share): string {
        return $share === null ? '' : (string) round((float) $share, 3);
    }

    /**
     * Every quiz and assignment of the courses, with the part it marks.
     *
     * @param stdClass $gb
     * @param stdClass $exam
     * @param stdClass[] $parts
     * @param bool $released
     * @return array
     */
    private static function links(stdClass $gb, stdClass $exam, array $parts, bool $released): array {
        $proposed = [];
        foreach ($released ? [] : proposals::links($gb, (int) $exam->id) as $partid => $activities) {
            foreach ($activities as $activity) {
                $proposed[$activity->modname . ':' . $activity->instanceid] = $partid;
            }
        }
        $elsewhere = [];
        $exams = gradebook::schemes($gb)[$exam->schemeid]->exams;
        foreach (structure::parts_of(array_keys($exams)) as $examid => $others) {
            foreach ($others as $partid => $part) {
                $elsewhere[$partid] = $exams[$examid]->name . ', ' . $part->name;
            }
        }
        $rows = [[], [], []];
        foreach (structure::activities((int) $exam->schemeid) as $key => $activity) {
            $own = isset($parts[$activity->partid]) ? $activity->partid : 0;
            $taken = $activity->partid && !$own;
            $chosen = $own ?: ($proposed[$key] ?? 0);
            // First what marks a part or is proposed for one, last what is not for this exam.
            $rows[$chosen ? 0 : ($taken ? 2 : 1)][] = [
                'key' => str_replace(':', '-', $key),
                'name' => $activity->name,
                'kind' => get_string('origin_' . $activity->modname, 'mhgradebook'),
                'course' => $activity->coursename,
                'max' => cells::number($activity->maxscore),
                'taken' => $taken ? $elsewhere[$activity->partid] : '',
                'proposed' => $chosen && !$own,
                'part' => $own ? $parts[$own]->name : '',
                'options' => array_values(array_map(static fn($part) => [
                    'id' => $part->id, 'name' => $part->name, 'selected' => (int) $part->id === $chosen], $parts)),
            ];
        }
        $rows = array_merge(...$rows);
        return [
            'rows' => $rows,
            'hasrows' => (bool) $rows,
            'filter' => count($rows) > class_page::LONG,
            'proposed' => (bool) $proposed,
        ];
    }
}
