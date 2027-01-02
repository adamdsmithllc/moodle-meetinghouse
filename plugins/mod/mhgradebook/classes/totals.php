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
 * Works out an exam's score from its parts and writes it to the exam scheme.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\exam_scheme_engine;
use stdClass;

/**
 * The score of an exam from the marks on its parts.
 *
 * The score is a whole percent of the exam, and it exists only when every part has a mark. A part without one counts
 * zero only when the exam is over for the student's class, somebody of the class has a mark on that part, the student
 * has a mark on another part, and no makeup of theirs is still to come. Nothing else ever turns a blank into a zero.
 */
class totals {
    /**
     * The result of one student on one exam. Reads and writes nothing.
     *
     * @param stdClass[] $parts id => part
     * @param stdClass[] $marks part id => mark
     * @param int[] $missed Parts without a mark that count zero
     * @param float $maxscore The exam's maximum
     * @return stdClass {pct, score: null until every part counts; sofar: whole percent on the parts that count, null for none}
     */
    public static function result(array $parts, array $marks, array $missed, float $maxscore): stdClass {
        $points = 0.0;
        $shares = 0.0;
        $complete = structure::shares_valid($parts);
        foreach ($parts as $id => $part) {
            $mark = $marks[$id] ?? null;
            if (!$mark && !in_array($id, $missed, true)) {
                $complete = false;
                continue;
            }
            $points += ($mark ? self::counted($mark) : 0.0) / (float) $part->maxscore * (float) $part->share;
            $shares += (float) $part->share;
        }
        $pct = $complete ? self::whole($points) : null;
        return (object) [
            'pct' => $pct,
            'score' => $pct === null ? null : round($pct / 100 * $maxscore, 2),
            'sofar' => $marks && $shares > 0 ? self::whole($points / $shares * 100) : null,
        ];
    }

    /**
     * The mark that counts: what was earned, or zero under a flag.
     *
     * @param stdClass $mark
     * @return float
     */
    public static function counted(stdClass $mark): float {
        return $mark->flagged ? 0.0 : (float) $mark->score;
    }

    /**
     * A whole percent, a half going up. Rounded twice because shares and maximums divide into long fractions.
     *
     * @param float $pct
     * @return float
     */
    public static function whole(float $pct): float {
        return round(round($pct, 6), 0, PHP_ROUND_HALF_UP);
    }

    /**
     * The exam scores the scheme holds.
     *
     * @param int $examid
     * @param int[] $userids
     * @return stdClass[] userid => row
     */
    public static function stored(int $examid, array $userids): array {
        global $DB;

        if (!$userids) {
            return [];
        }
        [$sql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $out = [];
        $select = "examid = :examid AND userid $sql";
        $params['examid'] = $examid;
        foreach ($DB->get_records_select('local_meetinghouse_transcript_exam_grades', $select, $params) as $row) {
            $out[(int) $row->userid] = $row;
        }
        return $out;
    }

    /**
     * The class each student of a scheme is in: the one of its groups they joined last.
     *
     * @param int $schemeid
     * @return int[] userid => group id
     */
    public static function classes(int $schemeid): array {
        global $DB;

        $out = [];
        $rows = $DB->get_recordset_sql(
            "SELECT gm.id, gm.userid, gm.groupid
               FROM {groups_members} gm
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = gm.groupid
              WHERE sg.schemeid = ?
           ORDER BY gm.timeadded, gm.id",
            [$schemeid]
        );
        foreach ($rows as $row) {
            $out[(int) $row->userid] = (int) $row->groupid;
        }
        $rows->close();
        return $out;
    }

    /**
     * For which classes the exam is over: every sitting of the class is past, or, for a class without sittings, every
     * linked quiz it sits has closed. A class with neither is never closed, since nothing says that it is.
     *
     * @param int $examid
     * @param stdClass[] $parts
     * @param int[] $groupids
     * @return array group id => true
     */
    public static function closed(int $examid, array $parts, array $groupids): array {
        global $DB;

        if (!$groupids) {
            return [];
        }
        $now = time();
        $ends = [];
        $sittings = $DB->get_records_select(
            'local_meetinghouse_transcript_exam_sittings',
            "examid = :examid AND status <> 'orphaned'",
            ['examid' => $examid]
        );
        foreach ($sittings as $sitting) {
            $ends[(int) $sitting->groupid][] = self::sitting_end($sitting);
        }
        $without = array_diff($groupids, array_keys($ends));
        if ($without) {
            $ends += self::quiz_ends($parts, $without);
        }
        $out = [];
        foreach ($groupids as $groupid) {
            // A sitting without a date, and a quiz that never closes, stand as 0: not over.
            if (!empty($ends[$groupid]) && min($ends[$groupid]) > 0 && max($ends[$groupid]) < $now) {
                $out[$groupid] = true;
            }
        }
        return $out;
    }

    /**
     * When a sitting is over.
     *
     * @param stdClass $sitting
     * @return int 0 when it has no date
     */
    private static function sitting_end(stdClass $sitting): int {
        if (!$sitting->sittingdate) {
            return 0;
        }
        if ($sitting->mode === exam_schedule_engine::MODE_COMPUTER) {
            return exam_quiz_manager::default_window($sitting)[1];
        }
        // An oral exam takes its minutes for each student in turn, so only the end of the day is sure.
        $start = exam_quiz_manager::scheduled_start($sitting);
        return $sitting->perstudent || !$sitting->duration
            ? (int) $sitting->sittingdate + DAYSECS : $start + (int) $sitting->duration * MINSECS;
    }

    /**
     * When the linked quizzes of some classes close, each class by the quizzes of its own course that let it in.
     *
     * @param stdClass[] $parts
     * @param int[] $groupids
     * @return array group id => close times, 0 for a quiz without one
     */
    private static function quiz_ends(array $parts, array $groupids): array {
        global $DB;

        $quizids = [];
        foreach ($parts as $part) {
            foreach ($part->sources as $source) {
                if ($source->modname === 'quiz') {
                    $quizids[] = (int) $source->instanceid;
                }
            }
        }
        if (!$quizids) {
            return [];
        }
        [$qsql, $params] = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'q');
        [$gsql, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
        $rows = $DB->get_recordset_sql(
            "SELECT q.id, g.id AS groupid, cm.availability, COALESCE(o.timeclose, q.timeclose) AS timeclose
               FROM {quiz} q
               JOIN {course_modules} cm ON cm.instance = q.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
               JOIN {groups} g ON g.courseid = q.course
          LEFT JOIN {quiz_overrides} o ON o.quiz = q.id AND o.groupid = g.id
              WHERE q.id $qsql AND g.id $gsql",
            $params + $gparams
        );
        $out = [];
        foreach ($rows as $row) {
            if (exam_quiz_manager::group_admitted((string) $row->availability, (int) $row->groupid)) {
                $out[(int) $row->groupid][] = (int) $row->timeclose;
            }
        }
        $rows->close();
        return $out;
    }

    /**
     * Which blanks of an exam count zero.
     *
     * @param stdClass $exam From structure::exam()
     * @param stdClass[] $parts
     * @param int[] $userids Students to answer for
     * @param array|null $classes From classes(), when the caller has it
     * @return array userid => part ids
     */
    public static function missed(stdClass $exam, array $parts, array $userids, ?array $classes = null): array {
        global $DB;

        if (!$parts || !$userids) {
            return [];
        }
        $classes ??= self::classes((int) $exam->schemeid);
        $closed = self::closed((int) $exam->id, $parts, array_values(array_unique($classes)));
        if (!$closed) {
            return [];
        }
        $marks = marks::of(array_keys($parts));
        $sat = [];
        foreach ($marks as $userid => $own) {
            foreach ($own as $partid => $mark) {
                // A mark somebody brought along says nothing about what this class sat.
                if ($mark->origin !== marks::CARRIED && isset($classes[$userid])) {
                    $sat[$classes[$userid]][$partid] = true;
                }
            }
        }
        $waiting = array_flip($DB->get_fieldset(exam_makeup_manager::TABLE, 'userid', [
            'examid' => $exam->id, 'status' => exam_makeup_manager::SCHEDULED]));
        $out = [];
        foreach ($userids as $userid) {
            $groupid = $classes[$userid] ?? 0;
            if (!isset($closed[$groupid]) || isset($waiting[$userid]) || empty($marks[$userid])) {
                continue;
            }
            $blank = array_keys(array_diff_key($parts, $marks[$userid]));
            $missed = array_values(array_filter($blank, static fn($id) => isset($sat[$groupid][$id])));
            if ($missed) {
                $out[$userid] = $missed;
            }
        }
        return $out;
    }

    /**
     * Bring the scores the scheme holds for an exam in line with the marks on its parts.
     *
     * In a released scheme a score changes only for the students named in $late; one that is not there yet is written,
     * and none is taken away: a makeup arranged after the release fills the blank and does not take the score back first.
     *
     * @param int $examid
     * @param int[]|null $userids Null for every student of the scheme
     * @param int[] $late Students whose part was filled or flagged just now
     * @return int Scores changed
     */
    public static function refresh(int $examid, ?array $userids = null, array $late = []): int {
        return exam_lock::run($examid, static fn() => self::bring_in_line($examid, $userids, $late));
    }

    /**
     * refresh() while nobody else is writing.
     *
     * @param int $examid
     * @param int[]|null $userids
     * @param int[] $late
     * @return int Scores changed
     */
    private static function bring_in_line(int $examid, ?array $userids, array $late): int {
        $exam = structure::exam($examid);
        if (!$exam) {
            return 0;
        }
        $students = exam_scheme_engine::get_population((object) ['id' => $exam->schemeid, 'cohortid' => $exam->cohortid]);
        if ($userids !== null) {
            $students = array_values(array_intersect($students, $userids));
        }
        $parts = structure::parts($examid);
        $marks = marks::of(array_keys($parts), $students);
        $missed = self::missed($exam, $parts, array_keys($marks));
        $stored = self::stored($examid, $students);
        $changed = 0;
        foreach ($students as $userid) {
            $row = $stored[$userid] ?? null;
            $own = $marks[$userid] ?? [];
            if ((!$row && !$own) || ($row && ($row->source !== exam_scheme_engine::SOURCE_PARTS || $row->flagged))) {
                continue;
            }
            $score = self::result($parts, $own, $missed[$userid] ?? [], (float) $exam->maxscore)->score;
            if (marks::differ($score, $row ? (float) $row->score : null)) {
                $through = !$row || in_array($userid, $late, true);
                $changed += (int) exam_scheme_engine::set_from_parts($examid, $userid, $score, $through);
            }
        }
        return $changed;
    }
}
