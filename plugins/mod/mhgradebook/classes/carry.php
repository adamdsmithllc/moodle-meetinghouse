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
 * What the exam scheme calls when a student moves or an exam is deleted.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\grade_transfer_engine;
use stdClass;

/**
 * Called by name from local_meetinghouse_transcript, which works the same without this plugin.
 *
 * Marks on parts hang on an exam, so within one scheme a move changes nothing. Into another scheme the marks are copied
 * beside the exam scores that plugin carries; the old rows stay where they were earned.
 */
class carry {
    /**
     * The exams a student has some parts of but not all. Their score, if one is there at all, has zeros for blanks in it
     * that a makeup in the new class can still fill, so the parts go along and not the score.
     *
     * @param int $userid
     * @return int[] exam id => when the latest of its marks was given, flagged or cleared of a flag
     */
    public static function half_marked(int $userid): array {
        global $DB;

        $flags = $DB->get_records_sql_menu(
            "SELECT examid, MAX(timechanged) AS latest
               FROM {mhgradebook_history}
              WHERE userid = ? AND action IN ('flag', 'lift')
           GROUP BY examid",
            [$userid]
        );
        $half = $DB->get_records_sql_menu(
            "SELECT p.examid, MAX(COALESCE(s.timegraded, 0)) AS latest
               FROM {mhgradebook_parts} p
          LEFT JOIN {mhgradebook_scores} s ON s.partid = p.id AND s.userid = :userid
           GROUP BY p.examid
             HAVING COUNT(s.id) > 0
                AND COUNT(s.id) < COUNT(p.id)",
            ['userid' => $userid]
        );
        foreach ($half as $examid => $latest) {
            $half[$examid] = max((int) $latest, (int) ($flags[$examid] ?? 0));
        }
        return $half;
    }

    /**
     * Which of some students have a mark on a part of any exam of a scheme.
     *
     * @param int $schemeid
     * @param int[] $userids
     * @return int[] user ids
     */
    public static function with_marks(int $schemeid, array $userids): array {
        global $DB;

        [$sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u', true, 0);
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT s.userid
               FROM {mhgradebook_scores} s
               JOIN {mhgradebook_parts} p ON p.id = s.partid
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = p.examid
              WHERE e.schemeid = :schemeid AND s.userid $sql",
            $params + ['schemeid' => $schemeid]
        ));
    }

    /**
     * Has a student a mark on a part of an exam?
     *
     * @param int $examid
     * @param int $userid
     * @param bool $flagged Only one under an integrity flag
     * @return bool
     */
    public static function has_marks(int $examid, int $userid, bool $flagged = false): bool {
        $marks = marks::of(array_keys(structure::parts($examid)), [$userid])[$userid] ?? [];
        return (bool) array_filter($marks, static fn($mark) => !$flagged || $mark->flagged);
    }

    /**
     * Which part of the new exam takes each part the student has a mark on.
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @return array old part id => [old part, its mark, new part or null]
     */
    private static function pairs(int $fromexamid, int $toexamid, int $userid): array {
        $from = structure::parts($fromexamid);
        $to = structure::parts($toexamid);
        $out = [];
        foreach (marks::of(array_keys($from), [$userid])[$userid] ?? [] as $partid => $mark) {
            $match = structure::same_part($from[$partid], $to);
            if ($match) {
                unset($to[(int) $match->id]);
            }
            $out[$partid] = [$from[$partid], $mark, $match];
        }
        return $out;
    }

    /**
     * Has the new exam a part for every part the student has a mark on?
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @param bool $whole Whether these marks must also leave no part of the new exam empty
     * @return bool
     */
    public static function fits(int $fromexamid, int $toexamid, int $userid, bool $whole = false): bool {
        $pairs = self::pairs($fromexamid, $toexamid, $userid);
        $parts = structure::parts($toexamid);
        return $pairs && !array_filter($pairs, static fn($pair) => $pair[2] === null)
            && structure::shares_valid($parts) && (!$whole || count($pairs) === count($parts));
    }

    /**
     * Copy a student's marks on the parts of one exam to the same parts of another, on the new maximums.
     *
     * A flagged mark comes across flagged, with its note. Where the part already has a mark the newer of the two stands, and
     * the newer word on a flag, whichever way it goes. In a released scheme a mark that stands does not change, but a flag
     * does not wait for that.
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @param int $actorid Who moves the student
     * @param bool $flagsonly The marks were never released and the scheme they would go to is
     */
    public static function copy(int $fromexamid, int $toexamid, int $userid, int $actorid, bool $flagsonly = false): void {
        exam_lock::run(
            $toexamid,
            static fn() => self::copy_marks($fromexamid, $toexamid, $userid, $actorid, $flagsonly),
            false
        );
    }

    /**
     * copy() while nobody else is writing.
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @param int $actorid
     * @param bool $flagsonly
     */
    private static function copy_marks(int $fromexamid, int $toexamid, int $userid, int $actorid, bool $flagsonly): void {
        global $DB;

        $exam = structure::exam($toexamid);
        $pairs = self::pairs($fromexamid, $toexamid, $userid);
        $toids = array_keys(structure::parts($toexamid));
        $there = marks::of($toids, [$userid])[$userid] ?? [];
        $said = self::flag_times(array_merge(array_keys($pairs), $toids), $userid);
        $frozen = $flagsonly || $exam->state === 'released';
        $changed = false;
        foreach ($pairs as [$old, $mark, $new]) {
            $have = $new ? $there[(int) $new->id] ?? null : null;
            if (!$new || (!$have && $flagsonly)) {
                continue;
            }
            $score = round((float) $mark->score / (float) $old->maxscore * (float) $new->maxscore, 2);
            $flag = $have && self::newer_flag($mark, $have, $said);
            // The mark under a flag that stays is evidence.
            $take = !$have || (!$frozen && ($flag || !$have->flagged) && (int) $mark->timegraded >= (int) $have->timegraded
                && !grade_transfer_engine::same_result(
                    (float) $mark->score,
                    (float) $old->maxscore,
                    (float) $have->score,
                    (float) $new->maxscore,
                    $mark->origin === marks::CARRIED
                ));
            if (!$take && !$flag) {
                continue;
            }
            $now = time();
            $record = (object) ['timemodified' => $now];
            if ($take) {
                $record = (object) [
                    'partid' => $new->id, 'userid' => $userid, 'score' => $score, 'origin' => marks::CARRIED,
                    'modname' => $mark->modname, 'instanceid' => $mark->instanceid, 'timesat' => $mark->timesat,
                    'gradedby' => $actorid, 'timegraded' => $now, 'locked' => 1, 'lockedat' => null, 'timemodified' => $now,
                ];
            }
            if (!$have || $flag) {
                foreach (['flagged', 'flaggedby', 'timeflagged', 'flagnote'] as $field) {
                    $record->$field = $mark->$field;
                }
            }
            $write = static function () use ($DB, $exam, $new, $old, $mark, $have, $record, $take, $flag, $actorid, $userid): void {
                if ($have) {
                    $record->id = $have->id;
                    $DB->update_record('mhgradebook_scores', $record);
                } else {
                    $record->timecreated = $record->timemodified;
                    $DB->insert_record('mhgradebook_scores', $record);
                }
                $stands = $take ? $record->score : (float) $have->score;
                $note = get_string('carriednote', 'mhgradebook', (object) [
                    'score' => marks::fmt($mark->score), 'max' => marks::fmt($old->maxscore), 'examid' => $old->examid]);
                if ($take) {
                    marks::log($exam, $new, $userid, 'carry', $have ? (float) $have->score : null, $stands, $note, $actorid);
                }
                if ($flag && $mark->flagged) {
                    marks::log($exam, $new, $userid, 'flag', $stands, 0.0, $mark->flagnote, $actorid);
                } else if ($flag) {
                    marks::log($exam, $new, $userid, 'lift', 0.0, $stands, $note, $actorid);
                }
            };
            try {
                exam_scheme_engine::together($write);
                $changed = true;
            } catch (\dml_write_exception $e) {
                // Somebody marked the part since it was read, and a mark given there just now is the newer one.
                if ($have || !$DB->record_exists('mhgradebook_scores', ['partid' => $new->id, 'userid' => $userid])) {
                    throw $e;
                }
            }
        }
        totals::refresh($toexamid, [$userid], $changed ? [$userid] : []);
    }

    /**
     * Does a mark that comes along say something newer about a flag than the mark that is there?
     *
     * @param stdClass $mark
     * @param stdClass $have
     * @param int[] $said From flag_times()
     * @return bool
     */
    private static function newer_flag(stdClass $mark, stdClass $have, array $said): bool {
        $when = static fn($row) => max((int) $row->timeflagged, $said[(int) $row->partid] ?? 0);
        $differ = (int) $mark->flagged !== (int) $have->flagged
            || ($mark->flagged && (int) $mark->timeflagged !== (int) $have->timeflagged);
        return $differ && $when($mark) >= $when($have);
    }

    /**
     * When somebody last said whether a student's mark on a part is flagged: by flagging or lifting, or by copying the mark.
     *
     * @param int[] $partids
     * @param int $userid
     * @return int[] part id => time
     */
    private static function flag_times(array $partids, int $userid): array {
        global $DB;

        [$sql, $params] = $DB->get_in_or_equal($partids, SQL_PARAMS_QM, 'param', true, 0);
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT partid, MAX(timechanged) AS latest
               FROM {mhgradebook_history}
              WHERE partid $sql AND userid = ? AND action IN ('flag', 'lift', 'carry')
           GROUP BY partid",
            array_merge($params, [$userid])
        ));
    }

    /**
     * Where the exams of some classes are typed part by part: see gradebook::entry_urls().
     *
     * @param int[] $groupids
     * @param int[] $examids
     * @return array group id => exam id => address
     */
    public static function entry_urls(array $groupids, array $examids): array {
        return gradebook::entry_urls($groupids, $examids);
    }

    /**
     * The flag on an exam's score was lifted. Nothing changed the marks below it while it was on, so now they catch up with
     * their quizzes and assignments, and the score with the marks.
     *
     * In a released scheme a mark that stands does not move, so the student has the score back that was flagged. Only
     * a part that is still empty is filled.
     *
     * @param int $examid
     * @param int $userid
     */
    public static function flag_lifted(int $examid, int $userid): void {
        exam_lock::run($examid, static function () use ($examid, $userid): void {
            sync::exam($examid, [$userid]);
            totals::refresh($examid, [$userid], [$userid]);
        }, false);
    }

    /**
     * Remove the parts, links and marks of exams that are being deleted. The history stays.
     *
     * @param int[] $examids
     */
    public static function forget_exams(array $examids): void {
        global $DB;

        foreach (structure::parts_of($examids) as $examid => $parts) {
            $exam = structure::exam($examid);
            foreach (marks::of(array_keys($parts)) as $userid => $own) {
                foreach ($own as $partid => $row) {
                    marks::log($exam, $parts[$partid], $userid, 'exam_delete', (float) $row->score, null, null);
                }
            }
            $DB->delete_records_list('mhgradebook_scores', 'partid', array_keys($parts));
            $DB->delete_records_list('mhgradebook_sources', 'partid', array_keys($parts));
            $DB->delete_records('mhgradebook_parts', ['examid' => $examid]);
            marks::log($exam, null, null, 'exam_delete', null, null, null);
        }
        sync::forget_links();
    }
}
