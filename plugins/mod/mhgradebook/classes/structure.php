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
 * The parts of an exam, their shares and the quizzes and assignments they are marked on.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\grade_transfer_engine;
use local_meetinghouse_transcript\school_scope;
use moodle_exception;
use stdClass;

/**
 * Reads and writes the parts of an exam.
 *
 * Parts belong to the exam of the scheme and not to one gradebook, so every class
 * of the scheme has the same parts and no class can give itself other shares.
 */
class structure {
    /** Activities a part can be marked on. */
    public const MODULES = ['quiz', 'assign'];

    /** How far from 100 the shares may add up to. */
    private const TOLERANCE = 0.01;

    /**
     * An exam with the fields of its scheme that matter here.
     *
     * @param int $examid
     * @return stdClass|null The exam row with cohortid and state added
     */
    public static function exam(int $examid): ?stdClass {
        global $DB;
        return $DB->get_record_sql(
            "SELECT e.*, s.cohortid, s.state
               FROM {local_meetinghouse_transcript_exams} e
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              WHERE e.id = ?",
            [$examid]
        ) ?: null;
    }

    /**
     * The parts of one exam, in order.
     *
     * @param int $examid
     * @return stdClass[] id => part with sources (link rows)
     */
    public static function parts(int $examid): array {
        return self::parts_of([$examid])[$examid] ?? [];
    }

    /**
     * The parts of several exams, in order.
     *
     * @param int[] $examids
     * @return array exam id => part id => part with sources (link rows); an exam without parts is absent
     */
    public static function parts_of(array $examids): array {
        global $DB;

        if (!$examids) {
            return [];
        }
        $out = [];
        $byid = [];
        foreach ($DB->get_records_list('mhgradebook_parts', 'examid', $examids, 'examid, sortorder, id') as $part) {
            $part->sources = [];
            $byid[(int) $part->id] = $part;
            $out[(int) $part->examid][(int) $part->id] = $part;
        }
        if ($byid) {
            foreach ($DB->get_records_list('mhgradebook_sources', 'partid', array_keys($byid), 'id') as $source) {
                $byid[(int) $source->partid]->sources[] = $source;
            }
        }
        return $out;
    }

    /**
     * Do the shares of an exam's parts add up to 100? Until they do no part counts and none can be marked.
     *
     * @param stdClass[] $parts
     * @return bool
     */
    public static function shares_valid(array $parts): bool {
        return $parts && abs(array_sum(array_map(static fn($p) => (float) $p->share, $parts)) - 100) <= self::TOLERANCE;
    }

    /**
     * A part code as the schedule's sittings give it: the half of a split exam, then the component.
     *
     * @param string $half a, b or empty
     * @param string $component
     * @return string
     */
    public static function code(string $half, string $component): string {
        return \core_text::strtoupper(trim(preg_replace('/\s+/u', ' ', $half . ' ' . $component)));
    }

    /**
     * The part of an exam that is the same as a given part of another: by code, else by name.
     *
     * @param stdClass $part
     * @param stdClass[] $candidates
     * @return stdClass|null
     */
    public static function same_part(stdClass $part, array $candidates): ?stdClass {
        foreach ($candidates as $candidate) {
            if (self::code('', $candidate->code) === self::code('', $part->code)) {
                return $candidate;
            }
        }
        foreach ($candidates as $candidate) {
            if (grade_transfer_engine::name_key($candidate->name) === grade_transfer_engine::name_key($part->name)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * The exam, for somebody who may set up its parts now.
     *
     * @param int $examid
     * @return stdClass
     * @throws moodle_exception Without the scheme right, for another school's exam, and for a released scheme
     */
    private static function require_setup(int $examid): stdClass {
        require_capability('local/meetinghouse_transcript:manageexamschemes', \context_system::instance());
        $exam = self::exam($examid);
        if (!$exam || !school_scope::can_see_cohort((int) $exam->cohortid)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        if ($exam->state === 'released') {
            throw new moodle_exception('err_released', 'mhgradebook');
        }
        return $exam;
    }

    /**
     * Save the parts of an exam: those with an id are changed, the others added, and a part left out is removed.
     *
     * With marks on the exam the shares must add up to 100, a maximum somebody marked out of stays, and a part with
     * marks given by a person cannot go. The marks read from a quiz or an assignment follow a new maximum.
     *
     * @param int $examid
     * @param array $rows Lists of {id, code, name, maxscore, share}, in order
     */
    public static function save_parts(int $examid, array $rows): void {
        global $DB;

        $exam = self::require_setup($examid);
        $old = self::parts($examid);
        $rows = self::clean_rows($rows, $old);
        // Marks a person gave, or an earlier class did, were given out of the old maximum and nothing can read them again.
        $fixed = [];
        $any = false;
        $frozen = self::flagged_students($examid);
        if ($old) {
            $fields = 'id, partid, userid, origin, flagged';
            $scores = $DB->get_records_list('mhgradebook_scores', 'partid', array_keys($old), '', $fields);
            foreach ($scores as $s) {
                $any = true;
                if (!marks::is_synced($s) || $s->flagged || isset($frozen[(int) $s->userid])) {
                    $fixed[(int) $s->partid] = true;
                }
            }
        }
        if ($any && !self::shares_valid($rows)) {
            throw new moodle_exception('err_shares', 'mhgradebook', '', marks::fmt(array_sum(array_column($rows, 'share'))));
        }
        $kept = [];
        foreach ($rows as $row) {
            if ($row->id && isset($fixed[$row->id]) && abs($row->maxscore - (float) $old[$row->id]->maxscore) > 0.001) {
                throw new moodle_exception('err_maxlocked', 'mhgradebook', '', s($row->name));
            }
            $kept[$row->id] = true;
        }
        foreach (array_diff_key($old, $kept) as $id => $part) {
            if (isset($fixed[$id])) {
                throw new moodle_exception('err_partmarked', 'mhgradebook', '', s($part->name));
            }
        }

        $now = time();
        $tx = $DB->start_delegated_transaction();
        foreach (array_diff_key($old, $kept) as $id => $part) {
            self::withdraw($exam, $part, $part->sources);
            // What is left came from elsewhere: the quiz of a makeup, or one that was deleted.
            foreach ($DB->get_records('mhgradebook_scores', ['partid' => $id]) as $row) {
                marks::log($exam, $part, (int) $row->userid, 'part_delete', (float) $row->score, null, null);
            }
            $DB->delete_records('mhgradebook_scores', ['partid' => $id]);
            $DB->delete_records('mhgradebook_sources', ['partid' => $id]);
            $DB->delete_records('mhgradebook_parts', ['id' => $id]);
        }
        foreach ($rows as $order => $row) {
            $row->sortorder = $order + 1;
            $row->timemodified = $now;
            if ($row->id) {
                $DB->update_record('mhgradebook_parts', $row);
                self::rescale($exam, $old[$row->id], $row);
            } else {
                unset($row->id);
                $row->examid = $examid;
                $row->timecreated = $now;
                $DB->insert_record('mhgradebook_parts', $row);
            }
        }
        marks::log($exam, null, null, 'parts_save', null, null, implode('; ', array_map(
            static fn($r) => $r->code . ': ' . $r->name . ', ' . marks::fmt($r->maxscore) . ', ' . marks::fmt($r->share) . '%',
            $rows
        )));
        $tx->allow_commit();
        sync::forget_links();
        sync::exam($examid);
        totals::refresh($examid);
    }

    /**
     * Check the rows of a parts form and give them their types.
     *
     * @param array $rows
     * @param stdClass[] $old
     * @return stdClass[]
     */
    private static function clean_rows(array $rows, array $old): array {
        $out = [];
        $codes = [];
        $ids = [];
        foreach ($rows as $row) {
            $row = (object) $row;
            $clean = (object) [
                'id' => (int) ($row->id ?? 0),
                'code' => self::code('', (string) ($row->code ?? '')),
                'name' => trim((string) ($row->name ?? '')),
                'maxscore' => round((float) $row->maxscore, 2),
                'share' => round((float) $row->share, 3),
            ];
            $clean->name = $clean->name === '' ? $clean->code : $clean->name;
            if ($clean->id && (!isset($old[$clean->id]) || isset($ids[$clean->id]))) {
                throw new moodle_exception('err_noaccess', 'mhgradebook');
            }
            if ($clean->code === '' || \core_text::strlen($clean->code) > 30 || \core_text::strlen($clean->name) > 255) {
                throw new moodle_exception('err_partname', 'mhgradebook');
            }
            if (isset($codes[$clean->code])) {
                throw new moodle_exception('err_parttwice', 'mhgradebook', '', s($clean->code));
            }
            if ($clean->maxscore <= 0 || $clean->maxscore > 99999 || $clean->share < 0 || $clean->share > 100) {
                throw new moodle_exception('err_partfigures', 'mhgradebook', '', s($clean->name));
            }
            $codes[$clean->code] = true;
            if ($clean->id) {
                $ids[$clean->id] = true;
            }
            $out[] = $clean;
        }
        return $out;
    }

    /**
     * Put the synced marks of a part on its new maximum. A mark whose quiz is gone can no longer be read again.
     *
     * @param stdClass $exam
     * @param stdClass $old
     * @param stdClass $new
     */
    private static function rescale(stdClass $exam, stdClass $old, stdClass $new): void {
        global $DB;

        $oldmax = (float) $old->maxscore;
        if (abs($oldmax - $new->maxscore) < 0.001) {
            return;
        }
        foreach ($DB->get_records('mhgradebook_scores', ['partid' => $old->id]) as $row) {
            $score = round((float) $row->score / $oldmax * $new->maxscore, 2);
            $DB->update_record('mhgradebook_scores', (object) ['id' => $row->id, 'score' => $score, 'timemodified' => time()]);
            marks::log(
                $exam,
                $new,
                (int) $row->userid,
                'rescale',
                (float) $row->score,
                $score,
                marks::fmt($oldmax) . ' > ' . marks::fmt($new->maxscore)
            );
        }
    }

    /**
     * Save which quizzes and assignments a part is marked on.
     *
     * The marks read from a link that is taken off go with it, and the students are read again from the links that stay.
     *
     * @param int $partid
     * @param array $links Lists of {modname, instanceid}
     */
    public static function save_links(int $partid, array $links): void {
        global $DB;

        $part = $DB->get_record('mhgradebook_parts', ['id' => $partid]);
        $exam = self::require_setup($part ? (int) $part->examid : 0);
        $options = self::activities((int) $exam->schemeid);
        $wanted = [];
        foreach ($links as $link) {
            $link = (object) $link;
            $key = $link->modname . ':' . (int) $link->instanceid;
            if (!isset($options[$key])) {
                throw new moodle_exception('err_notinclass', 'mhgradebook');
            }
            // A quiz gives a student one mark, so it can stand for one paper of the program and no more.
            if ($options[$key]->partid && $options[$key]->partid !== $partid) {
                throw new moodle_exception('err_linkedtwice', 'mhgradebook', '', s($options[$key]->name));
            }
            $wanted[$key] = $options[$key];
        }
        $have = [];
        foreach ($DB->get_records('mhgradebook_sources', ['partid' => $partid]) as $source) {
            $have[$source->modname . ':' . (int) $source->instanceid] = $source;
        }
        $off = array_diff_key($have, $wanted);
        $on = array_diff_key($wanted, $have);
        if (!$off && !$on) {
            return;
        }
        $tx = $DB->start_delegated_transaction();
        self::withdraw($exam, $part, $off);
        $DB->delete_records_list('mhgradebook_sources', 'id', array_column($off, 'id'));
        foreach ($on as $activity) {
            $DB->insert_record('mhgradebook_sources', (object) [
                'partid' => $partid,
                'modname' => $activity->modname,
                'instanceid' => $activity->instanceid,
                'courseid' => $activity->courseid,
                'timecreated' => time(),
            ]);
        }
        // The names are formatted for a page, and the history keeps plain text.
        $names = html_entity_decode(implode('; ', array_column($wanted, 'name')), ENT_QUOTES, 'UTF-8');
        marks::log($exam, $part, null, 'links_save', null, null, $names);
        $tx->allow_commit();
        sync::forget_links();
        sync::exam((int) $exam->id);
        totals::refresh((int) $exam->id);
    }

    /**
     * Save which part of an exam each quiz and assignment marks. Links of other exams are left alone.
     *
     * @param int $examid
     * @param int[] $partof Key from activities() => part id, 0 for none; one that is not named stays as it is
     */
    public static function save_exam_links(int $examid, array $partof): void {
        $exam = self::require_setup($examid);
        $parts = self::parts($examid);
        if (array_diff(array_map('intval', $partof), array_keys($parts), [0])) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        $options = self::activities((int) $exam->schemeid);
        $now = [];
        foreach ($options as $key => $option) {
            if (isset($parts[$option->partid])) {
                $now[$option->partid][$key] = $option;
            }
        }
        $wanted = array_fill_keys(array_keys($parts), []);
        foreach ($now as $partid => $links) {
            $wanted[$partid] = array_diff_key($links, $partof);
        }
        foreach ($partof as $key => $partid) {
            if (!isset($options[$key])) {
                throw new moodle_exception('err_notinclass', 'mhgradebook');
            }
            if ($options[$key]->partid && !isset($parts[$options[$key]->partid]) && $partid) {
                throw new moodle_exception('err_linkedtwice', 'mhgradebook', '', s($options[$key]->name));
            }
            if ($partid) {
                $wanted[$partid][$key] = $options[$key];
            }
        }
        // What leaves a part goes first, since a quiz can only join a part once it has left the other.
        foreach ($now as $partid => $links) {
            self::save_links($partid, array_intersect_key($links, $wanted[$partid]));
        }
        foreach ($wanted as $partid => $links) {
            self::save_links($partid, $links);
        }
    }

    /**
     * Students whose score on an exam is under an integrity flag. The marks it was made of are evidence and stay.
     *
     * @param int $examid
     * @return array userid => true
     */
    private static function flagged_students(int $examid): array {
        global $DB;
        return array_fill_keys(array_map('intval', $DB->get_fieldset(
            'local_meetinghouse_transcript_exam_grades',
            'userid',
            ['examid' => $examid, 'flagged' => 1]
        )), true);
    }

    /**
     * Take away the marks a part read from some links. A flagged mark is evidence and stays, and so do the marks of a
     * flagged exam.
     *
     * @param stdClass $exam
     * @param stdClass $part
     * @param stdClass[] $links
     */
    private static function withdraw(stdClass $exam, stdClass $part, array $links): void {
        global $DB;

        $frozen = self::flagged_students((int) $exam->id);
        foreach ($links as $link) {
            $rows = $DB->get_records('mhgradebook_scores', [
                'partid' => $part->id, 'modname' => $link->modname, 'instanceid' => $link->instanceid, 'flagged' => 0]);
            foreach ($rows as $row) {
                if (marks::is_synced($row) && !isset($frozen[(int) $row->userid])) {
                    $DB->delete_records('mhgradebook_scores', ['id' => $row->id]);
                    marks::log($exam, $part, (int) $row->userid, 'link_off', (float) $row->score, null, null);
                }
            }
        }
    }

    /**
     * Every quiz and assignment a part of a scheme can be linked to: those in the courses its classes study in.
     *
     * @param int $schemeid
     * @return stdClass[] 'quiz:ID' or 'assign:ID' => {modname, instanceid, courseid, coursename, name, maxscore,
     *                    partid of the part in this scheme that has it, 0 for none}
     */
    public static function activities(int $schemeid): array {
        global $DB;

        $linked = [];
        $examids = array_column(exam_scheme_engine::get_exams($schemeid), 'id');
        foreach (self::parts_of($examids) as $parts) {
            foreach ($parts as $part) {
                foreach ($part->sources as $source) {
                    $linked[$source->modname . ':' . $source->instanceid] = (int) $part->id;
                }
            }
        }
        $out = [];
        foreach (self::MODULES as $modname) {
            $rows = $DB->get_records_sql(
                "SELECT i.id, i.name, i.course, i.grade, c.shortname
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                   JOIN {{$modname}} i ON i.id = cm.instance
                   JOIN {course} c ON c.id = cm.course
                  WHERE cm.deletioninprogress = 0
                    AND cm.course IN (SELECT g.courseid
                                        FROM {groups} g
                                        JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = g.id
                                       WHERE sg.schemeid = :schemeid)
               ORDER BY c.shortname, i.name, i.id",
                ['modname' => $modname, 'schemeid' => $schemeid]
            );
            foreach ($rows as $row) {
                $key = $modname . ':' . $row->id;
                $out[$key] = (object) [
                    'modname' => $modname,
                    'instanceid' => (int) $row->id,
                    'courseid' => (int) $row->course,
                    'coursename' => format_string($row->shortname),
                    'name' => format_string($row->name),
                    // A negative grade on an assignment names a scale, which has no points to take over.
                    'maxscore' => (float) $row->grade > 0 ? (float) $row->grade : null,
                    'partid' => $linked[$key] ?? 0,
                ];
            }
        }
        return $out;
    }
}
