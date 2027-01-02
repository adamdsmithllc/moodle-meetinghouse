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
 * Marks on the parts of an exam: typing, locking, the integrity flag and the history.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\grade_transfer_engine;
use moodle_exception;
use stdClass;

/**
 * Every change a person makes to a mark goes through here.
 *
 * Rights and the lock are those of the exam scores: whoever typed a mark may change it for half an hour after its first
 * save, then only somebody who may unlock exam scores. A mark read from a quiz or an assignment, or carried from an
 * earlier class, has no such half hour. Once the scheme is released a mark that stands is never changed.
 */
class marks {
    /** Typed by a person. */
    public const TYPED = 'typed';
    /** Read from a linked quiz. */
    public const QUIZ = 'quiz';
    /** Read from a linked assignment. */
    public const ASSIGN = 'assign';
    /** Read from the quiz a makeup was sat on. */
    public const MAKEUP = 'makeup';
    /** Came along from the student's earlier class. */
    public const CARRIED = 'carried';

    /**
     * Does a mark follow a quiz or an assignment?
     *
     * @param stdClass $row
     * @return bool
     */
    public static function is_synced(stdClass $row): bool {
        return in_array($row->origin, [self::QUIZ, self::ASSIGN, self::MAKEUP], true);
    }

    /**
     * The marks of some students on some parts.
     *
     * @param int[] $partids
     * @param int[]|null $userids Null for everybody
     * @return array userid => part id => row
     */
    public static function of(array $partids, ?array $userids = null): array {
        global $DB;

        if (!$partids || $userids === []) {
            return [];
        }
        [$sql, $params] = $DB->get_in_or_equal($partids, SQL_PARAMS_NAMED, 'p');
        $select = "partid $sql";
        if ($userids !== null) {
            [$sql, $more] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $select .= " AND userid $sql";
            $params += $more;
        }
        $out = [];
        foreach ($DB->get_records_select('mhgradebook_scores', $select, $params) as $row) {
            $out[(int) $row->userid][(int) $row->partid] = $row;
        }
        return $out;
    }

    /**
     * Why a mark cannot be typed now.
     *
     * @param stdClass $exam From structure::exam()
     * @param stdClass|null $row The mark that stands
     * @param stdClass|null $total The student's exam score in the store
     * @param bool $unlock Whether the person may unlock exam scores
     * @param int $userid The person
     * @return string String key, empty when it can be typed
     */
    public static function refusal(stdClass $exam, ?stdClass $row, ?stdClass $total, bool $unlock, int $userid): string {
        if (($total && $total->flagged) || ($row && $row->flagged)) {
            return 'err_flagged';
        }
        if (!$row) {
            return '';
        }
        if ($exam->state === 'released') {
            return 'err_released_mark';
        }
        $own = $row->origin === self::TYPED && (int) $row->gradedby === $userid && $row->lockedat
            && time() - (int) $row->lockedat < exam_scheme_engine::GRACE_SECONDS;
        return $unlock || !$row->locked || $own ? '' : 'err_locked';
    }

    /**
     * Type marks for one exam of a class.
     *
     * Only cells that were changed on the page are written, and a cell that somebody or something else has changed since
     * the page was drawn is refused, so an old figure never replaces a newer one.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @param array $new part id => userid => text as typed; empty text takes the mark away
     * @param array $drawn The same cells as the page showed them
     * @return stdClass {saved, unchanged, errors: list of {userid, partid, code: string key, message}}
     */
    public static function save(stdClass $gb, int $examid, array $new, array $drawn): stdClass {
        $exam = gradebook::require_exam($gb, $examid);
        if (!access::can_type($gb)) {
            throw new moodle_exception('err_notype', 'mhgradebook');
        }
        $parts = structure::parts($examid);
        if (!structure::shares_valid($parts)) {
            throw new moodle_exception('err_noshares', 'mhgradebook');
        }
        $students = gradebook::gradeable($gb, $exam);
        $unlock = access::can_unlock($gb);
        return exam_lock::run(
            $examid,
            static fn() => self::save_cells($exam, $parts, $students, $unlock, $new, $drawn)
        );
    }

    /**
     * save() once the rights are checked and nobody else is writing.
     *
     * @param stdClass $exam From structure::exam()
     * @param stdClass[] $parts
     * @param int[] $students
     * @param bool $unlock Whether the person may unlock exam scores
     * @param array $new
     * @param array $drawn
     * @return stdClass As save() returns it
     */
    private static function save_cells(
        stdClass $exam,
        array $parts,
        array $students,
        bool $unlock,
        array $new,
        array $drawn
    ): stdClass {
        global $USER;

        $examid = (int) $exam->id;
        $rows = self::of(array_keys($parts), $students);
        $totals = totals::stored($examid, $students);
        $result = (object) ['saved' => 0, 'unchanged' => 0, 'errors' => []];
        $filled = [];
        $cleared = [];
        foreach ($new as $partid => $cells) {
            foreach ($cells as $userid => $text) {
                $part = $parts[$partid] ?? null;
                $row = $rows[$userid][$partid] ?? null;
                try {
                    if (!$part || !in_array((int) $userid, $students, true)) {
                        throw new moodle_exception('err_notinclass', 'mhgradebook');
                    }
                    $score = self::number((string) $text, (float) $part->maxscore);
                    $shown = self::number((string) ($drawn[$partid][$userid] ?? ''), INF);
                    if (!self::differ($score, $shown)) {
                        $result->unchanged++;
                        continue;
                    }
                    $current = $row ? (float) $row->score : null;
                    if (!self::differ($score, $current)) {
                        $result->unchanged++;
                        continue;
                    }
                    if (self::differ($shown, $current)) {
                        throw new moodle_exception('err_changed', 'mhgradebook', '', $row ? self::fmt($row->score) : '-');
                    }
                    $why = self::refusal($exam, $row, $totals[$userid] ?? null, $unlock, (int) $USER->id);
                    if (!$why && $score === null && self::is_synced($row)) {
                        $why = 'err_clearsynced';
                    }
                    if ($why) {
                        throw new moodle_exception($why, 'mhgradebook');
                    }
                    self::write($exam, $part, (int) $userid, $score, $row);
                    $result->saved++;
                    if (!$row) {
                        $filled[] = (int) $userid;
                    } else if ($score === null) {
                        $cleared[] = (int) $userid;
                    }
                } catch (moodle_exception $e) {
                    $result->errors[] = (object) ['userid' => (int) $userid, 'partid' => (int) $partid,
                        'code' => $e->errorcode, 'message' => $e->getMessage()];
                }
            }
        }
        if ($result->saved) {
            if ($cleared) {
                sync::exam($examid, $cleared);
            }
            // The whole class: the first mark on a part can turn the blanks of a closed exam into zeros.
            totals::refresh($examid, null, $filled);
        }
        return $result;
    }

    /**
     * Write, change or take away one typed mark.
     *
     * @param stdClass $exam
     * @param stdClass $part
     * @param int $userid
     * @param float|null $score
     * @param stdClass|null $row The mark that stands
     */
    private static function write(stdClass $exam, stdClass $part, int $userid, ?float $score, ?stdClass $row): void {
        global $DB, $USER;

        $now = time();
        $tx = $DB->start_delegated_transaction();
        try {
            if ($score === null) {
                $DB->delete_records('mhgradebook_scores', ['id' => $row->id]);
                $action = 'clear';
            } else {
                // The half hour runs from the first save, or saving again would keep a cell open for ever.
                $first = $row && $row->origin === self::TYPED && $row->locked && $row->lockedat ? (int) $row->lockedat : $now;
                $record = (object) [
                    'partid' => $part->id, 'userid' => $userid, 'score' => $score, 'origin' => self::TYPED,
                    'modname' => null, 'instanceid' => null, 'timesat' => $row ? (int) $row->timesat : 0,
                    'gradedby' => (int) $USER->id, 'timegraded' => $now, 'locked' => 1, 'lockedat' => $first,
                    'timemodified' => $now,
                ];
                if ($row) {
                    $record->id = $row->id;
                    $DB->update_record('mhgradebook_scores', $record);
                    $action = $row->origin === self::TYPED ? 'change' : 'typeover';
                } else {
                    $record->timecreated = $now;
                    $DB->insert_record('mhgradebook_scores', $record);
                    $action = 'set';
                }
            }
            self::log($exam, $part, $userid, $action, $row ? (float) $row->score : null, $score, null);
            $tx->allow_commit();
        } catch (\dml_write_exception $e) {
            try {
                $tx->rollback($e);
            } catch (\dml_write_exception $again) {
                // The rollback throws what it was given; what is wanted is the reason.
                $e = $again;
            }
            // A quiz was handed in, and its mark read, between the reading of the cell and the writing of it.
            $taken = $row ? null : $DB->get_record('mhgradebook_scores', ['partid' => $part->id, 'userid' => $userid]);
            throw $taken ? new moodle_exception('err_changed', 'mhgradebook', '', self::fmt($taken->score)) : $e;
        }
    }

    /**
     * Open a locked mark, so that whoever may type marks can change it.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $partid
     * @param int $userid
     * @param string $reason
     */
    public static function unlock(stdClass $gb, int $partid, int $userid, string $reason): void {
        global $DB;

        [$exam, $part, $row] = self::standing($gb, $partid, $userid);
        if (!access::can_unlock($gb)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        if ($exam->state === 'released' || $row->flagged) {
            throw new moodle_exception($row->flagged ? 'err_flagged' : 'err_released_mark', 'mhgradebook');
        }
        $now = time();
        $DB->update_record('mhgradebook_scores', (object) [
            'id' => $row->id, 'locked' => 0, 'lockedat' => null, 'timemodified' => $now]);
        self::log($exam, $part, $userid, 'unlock', (float) $row->score, (float) $row->score, trim($reason) ?: null);
    }

    /**
     * Count a mark on one part as zero for an academic integrity breach, or lift that. The mark earned stays on the record.
     *
     * A breach does not wait for a release, so this changes the exam's score in a released scheme too.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $partid
     * @param int $userid
     * @param bool $on
     * @param string $note What happened, or why it is lifted; required
     */
    public static function flag(stdClass $gb, int $partid, int $userid, bool $on, string $note): void {
        [$exam] = self::standing($gb, $partid, $userid);
        exam_lock::run((int) $exam->id, static fn() => self::set_flag($gb, $partid, $userid, $on, $note));
    }

    /**
     * flag() while nobody else is writing.
     *
     * @param stdClass $gb
     * @param int $partid
     * @param int $userid
     * @param bool $on
     * @param string $note
     */
    private static function set_flag(stdClass $gb, int $partid, int $userid, bool $on, string $note): void {
        global $DB, $USER;

        [$exam, $part, $row] = self::standing($gb, $partid, $userid);
        if (!access::can_flag($gb)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        $note = trim($note);
        if ($note === '') {
            throw new moodle_exception('es_err_flag_note', 'local_meetinghouse_transcript');
        }
        if ((bool) $row->flagged === $on) {
            return;
        }
        $total = totals::stored((int) $exam->id, [$userid])[$userid] ?? null;
        $why = self::flag_refusal($total);
        // Under a typed or carried score a flag can still be lifted, but not put on.
        if ($why === 'err_flagged' || ($why && $on)) {
            throw new moodle_exception($why, 'mhgradebook');
        }
        $now = time();
        $flag = (object) [
            'id' => $row->id,
            'flagged' => (int) $on,
            'flaggedby' => $on ? (int) $USER->id : null,
            'timeflagged' => $on ? $now : null,
            'flagnote' => $on ? $note : null,
            'timemodified' => $now,
        ];
        $score = (float) $row->score;
        exam_scheme_engine::together(static function () use ($DB, $flag, $exam, $part, $userid, $on, $score, $note): void {
            $DB->update_record('mhgradebook_scores', $flag);
            self::log($exam, $part, $userid, $on ? 'flag' : 'lift', $on ? $score : 0.0, $on ? 0.0 : $score, $note);
            totals::refresh((int) $exam->id, [$userid], [$userid]);
        });
    }

    /**
     * Why a part of an exam cannot be flagged now.
     *
     * @param stdClass|null $total The student's exam score in the store
     * @return string String key, empty when it can
     */
    public static function flag_refusal(?stdClass $total): string {
        if ($total && $total->flagged) {
            // What a flagged score was made of is part of the evidence.
            return 'err_flagged';
        }
        // Under a typed or carried score the flag would change nothing, and nobody would notice.
        return $total && $total->source !== exam_scheme_engine::SOURCE_PARTS ? 'err_flagtotal' : '';
    }

    /**
     * A mark that stands, of a student of the class, on a part of an exam the gradebook shows, for somebody who may see
     * the class.
     *
     * @param stdClass $gb
     * @param int $partid
     * @param int $userid
     * @return array [exam, part, row]
     */
    public static function standing(stdClass $gb, int $partid, int $userid): array {
        global $DB;

        $part = $DB->get_record('mhgradebook_parts', ['id' => $partid]);
        $exam = gradebook::require_exam($gb, $part ? (int) $part->examid : 0);
        $row = isset(gradebook::roster($gb)[$userid])
            ? $DB->get_record('mhgradebook_scores', ['partid' => $partid, 'userid' => $userid]) : null;
        if (!$row) {
            throw new moodle_exception('err_nomark', 'mhgradebook');
        }
        return [$exam, $part, $row];
    }

    /**
     * Type scores for a whole exam of a class: an exam without parts, or a score to stand over the parts.
     *
     * The score goes to the exam scheme with the scheme's own rules. A locked one is opened first for somebody who may.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @param array $new userid => text as typed
     * @param array $drawn The same cells as the page showed them
     * @param string $reason Why a locked score is changed
     * @return stdClass {saved, unchanged, errors: list of {userid, partid (0), code: string key, message}}
     */
    public static function save_totals(stdClass $gb, int $examid, array $new, array $drawn, string $reason = ''): stdClass {
        $exam = gradebook::require_exam($gb, $examid);
        if (!access::can_type($gb)) {
            throw new moodle_exception('err_notype', 'mhgradebook');
        }
        $students = gradebook::gradeable($gb, $exam);
        $unlock = access::can_unlock($gb);
        return exam_lock::run(
            $examid,
            static fn() => self::save_scores($exam, $students, $unlock, $new, $drawn, trim($reason))
        );
    }

    /**
     * save_totals() once the rights are checked and nobody else is writing.
     *
     * @param stdClass $exam From structure::exam()
     * @param int[] $students
     * @param bool $unlock Whether the person may unlock exam scores
     * @param array $new
     * @param array $drawn
     * @param string $reason
     * @return stdClass As save_totals() returns it
     */
    private static function save_scores(
        stdClass $exam,
        array $students,
        bool $unlock,
        array $new,
        array $drawn,
        string $reason
    ): stdClass {
        $examid = (int) $exam->id;
        $parts = structure::parts($examid);
        $totals = totals::stored($examid, $students);
        $result = (object) ['saved' => 0, 'unchanged' => 0, 'errors' => []];
        foreach ($new as $userid => $text) {
            $row = $totals[$userid] ?? null;
            try {
                if (!in_array((int) $userid, $students, true)) {
                    throw new moodle_exception('err_notinclass', 'mhgradebook');
                }
                $score = self::number((string) $text, (float) $exam->maxscore);
                $shown = self::number((string) ($drawn[$userid] ?? ''), INF);
                $current = $row ? (float) $row->score : null;
                if (!self::differ($score, $shown) || !self::differ($score, $current)) {
                    $result->unchanged++;
                    continue;
                }
                if (self::differ($shown, $current)) {
                    throw new moodle_exception('err_changed', 'mhgradebook', '', $row ? self::fmt($row->score) : '-');
                }
                if ($score === null) {
                    throw new moodle_exception($parts ? 'err_cleartotal' : 'err_clearwhole', 'mhgradebook');
                }
                if ($row && $row->locked && !$row->flagged && $unlock) {
                    exam_scheme_engine::unlock_cell($examid, (int) $userid, $reason);
                }
                self::set_score($examid, (int) $userid, $score, !$row);
                $result->saved++;
            } catch (moodle_exception $e) {
                $result->errors[] = (object) ['userid' => (int) $userid, 'partid' => 0,
                    'code' => $e->errorcode, 'message' => $e->getMessage()];
            }
        }
        return $result;
    }

    /**
     * Write a score for a whole exam through the scheme. Its own entry page can have filled the cell in the same second.
     *
     * @param int $examid
     * @param int $userid
     * @param float $score
     * @param bool $blank Whether there was no score yet when the cells were read
     */
    private static function set_score(int $examid, int $userid, float $score, bool $blank = true): void {
        try {
            exam_scheme_engine::set_grade($examid, $userid, $score);
        } catch (moodle_exception $e) {
            $taken = $blank ? totals::stored($examid, [$userid])[$userid] ?? null : null;
            throw $taken ? new moodle_exception('err_changed', 'mhgradebook', '', self::fmt($taken->score)) : $e;
        }
    }

    /**
     * Take a typed or carried exam score away, so that the parts count again.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @param int $userid
     * @param string $reason Required
     */
    public static function drop_total(stdClass $gb, int $examid, int $userid, string $reason): void {
        gradebook::require_exam($gb, $examid);
        if (!access::can_unlock($gb) || !isset(gradebook::roster($gb)[$userid])) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        if (trim($reason) === '') {
            throw new moodle_exception('err_reason', 'mhgradebook');
        }
        if (!structure::shares_valid(structure::parts($examid))) {
            // Nothing would take the place of the score.
            throw new moodle_exception('err_clearwhole', 'mhgradebook');
        }
        exam_lock::run($examid, static function () use ($examid, $userid, $reason): void {
            exam_scheme_engine::drop_typed_score($examid, $userid, trim($reason));
            totals::refresh($examid, [$userid]);
        });
    }

    /**
     * A figure as a person types it.
     *
     * @param string $text
     * @param float $max
     * @return float|null Null for empty text
     */
    private static function number(string $text, float $max): ?float {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $number = unformat_float($text, true);
        if ($number === false || $number === null || $number < 0 || $number > $max) {
            throw new moodle_exception('err_range', 'mhgradebook', '', self::fmt(is_infinite($max) ? null : $max));
        }
        return round((float) $number, 2);
    }

    /**
     * Are two figures different?
     *
     * @param float|null $one
     * @param float|null $other
     * @return bool
     */
    public static function differ(?float $one, ?float $other): bool {
        return $one === null || $other === null ? $one !== $other : abs($one - $other) >= 0.005;
    }

    /**
     * A figure without trailing zeros.
     *
     * @param float|string|null $score
     * @return string
     */
    public static function fmt($score): string {
        return grade_transfer_engine::fmt($score);
    }

    /**
     * Write a line of the history.
     *
     * @param stdClass $exam From structure::exam()
     * @param stdClass|null $part
     * @param int|null $userid The student, null for a change to the parts
     * @param string $action
     * @param float|null $old
     * @param float|null $new
     * @param string|null $note
     * @param int|null $actorid Null for the current user, 0 for the site itself
     */
    public static function log(
        stdClass $exam,
        ?stdClass $part,
        ?int $userid,
        string $action,
        ?float $old,
        ?float $new,
        ?string $note,
        ?int $actorid = null
    ): void {
        global $DB, $USER;

        $DB->insert_record('mhgradebook_history', (object) [
            'cohortid' => (int) $exam->cohortid,
            'examid' => (int) $exam->id,
            'partid' => $part ? (int) ($part->id ?? 0) : 0,
            'label' => \core_text::substr($exam->name . ($part ? ', ' . $part->name : ''), 0, 255),
            'userid' => $userid,
            'action' => $action,
            'oldscore' => $old,
            'newscore' => $new,
            'note' => $note,
            'changedby' => $actorid ?? (int) $USER->id,
            'timechanged' => time(),
        ]);
    }
}
