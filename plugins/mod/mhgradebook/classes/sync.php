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
 * Reads marks from the linked quizzes and assignments.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\grade_transfer_engine;
use moodle_exception;
use stdClass;

/**
 * Keeps the marks of linked parts in line with the Moodle gradebook.
 *
 * The figure read is the final grade of the quiz or the assignment, so a change made in the gradebook by hand comes along.
 * It is never written over a typed, a carried or a flagged mark, nor over any mark of a released scheme.
 *
 * One sitting counts once. The same quiz can be exam 1 for one class and exam 4 for another, and a student who moves
 * between them has sat it once, so a sitting that already counts for another exam is not taken again.
 */
class sync {
    /** @var array|null Grade item id => [module, instance id] of everything a mark is read from. */
    private static ?array $items = null;

    /**
     * Forget which grade items matter, after links have changed.
     */
    public static function forget_links(): void {
        self::$items = null;
    }

    /**
     * A final grade changed somewhere on the site.
     *
     * @param int $itemid
     * @param int $userid
     */
    public static function on_grade(int $itemid, int $userid): void {
        global $DB;

        [$modname, $instanceid] = self::items()[$itemid] ?? ['', 0];
        if (!$instanceid) {
            return;
        }
        $examids = $DB->get_fieldset_sql(
            "SELECT DISTINCT p.examid
               FROM {mhgradebook_parts} p
               JOIN {mhgradebook_sources} s ON s.partid = p.id
              WHERE s.modname = ? AND s.instanceid = ?",
            [$modname, $instanceid]
        );
        if ($modname === 'quiz') {
            $examids = array_merge($examids, $DB->get_fieldset_sql(
                "SELECT DISTINCT mk.examid
                   FROM {" . exam_makeup_manager::TABLE . "} mk
                   JOIN {course_modules} cm ON cm.id = mk.cmid
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                  WHERE cm.instance = ? AND mk.userid = ?",
                [$instanceid, $userid]
            ));
        }
        foreach (array_unique(array_map('intval', $examids)) as $examid) {
            self::exam($examid, [$userid]);
        }
    }

    /**
     * The grade items a mark can come from, read once: most grade events on a site have nothing to do with an exam.
     *
     * @return array grade item id => [module, instance id]
     */
    private static function items(): array {
        global $DB;

        if (self::$items === null) {
            self::$items = [];
            $rows = $DB->get_recordset_sql(
                "SELECT gi.id, gi.itemmodule, gi.iteminstance
                   FROM {grade_items} gi
                  WHERE gi.itemtype = 'mod' AND gi.itemnumber = 0
                    AND (EXISTS (SELECT 1 FROM {mhgradebook_sources} s
                                  WHERE s.modname = gi.itemmodule AND s.instanceid = gi.iteminstance)
                         OR (gi.itemmodule = 'quiz'
                             AND EXISTS (SELECT 1
                                           FROM {" . exam_makeup_manager::TABLE . "} mk
                                           JOIN {course_modules} cm ON cm.id = mk.cmid
                                          WHERE cm.instance = gi.iteminstance AND cm.course = gi.courseid)))"
            );
            foreach ($rows as $row) {
                self::$items[(int) $row->id] = [$row->itemmodule, (int) $row->iteminstance];
            }
            $rows->close();
        }
        return self::$items;
    }

    /**
     * Read every exam a gradebook shows again, for everybody who sits it.
     *
     * @param stdClass $gb From gradebook::get()
     * @return int Marks changed
     */
    public static function gradebook(stdClass $gb): int {
        if (!access::can_type($gb)) {
            throw new moodle_exception('err_notype', 'mhgradebook');
        }
        $changed = 0;
        foreach (gradebook::schemes($gb) as $scheme) {
            foreach (array_keys($scheme->exams) as $examid) {
                $changed += self::exam($examid);
            }
        }
        return $changed;
    }

    /**
     * Read every exam with parts on the site again, for the hourly task.
     *
     * @return int Marks changed
     */
    public static function all(): int {
        global $DB;

        $changed = 0;
        foreach ($DB->get_fieldset_sql("SELECT DISTINCT examid FROM {mhgradebook_parts} ORDER BY examid") as $examid) {
            try {
                $changed += self::exam((int) $examid);
            } catch (\Throwable $e) {
                // One broken exam must not keep the others waiting for ever.
                mtrace('mod_mhgradebook: exam ' . $examid . ' not read: ' . $e->getMessage());
            }
        }
        return $changed;
    }

    /**
     * Read the marks of one exam again, and bring its scores in line.
     *
     * @param int $examid
     * @param int[]|null $userids Null for every student of the scheme
     * @return int Marks changed
     */
    public static function exam(int $examid, ?array $userids = null): int {
        return exam_lock::run($examid, static fn() => self::read_exam($examid, $userids));
    }

    /**
     * exam() while nobody else is writing.
     *
     * @param int $examid
     * @param int[]|null $userids
     * @return int Marks changed
     */
    private static function read_exam(int $examid, ?array $userids): int {
        $exam = structure::exam($examid);
        $parts = $exam ? structure::parts($examid) : [];
        if (!structure::shares_valid($parts)) {
            return 0;
        }
        $students = exam_scheme_engine::get_population((object) ['id' => $exam->schemeid, 'cohortid' => $exam->cohortid]);
        if ($userids !== null) {
            $students = array_values(array_intersect($students, $userids));
        }
        if (!$students) {
            return 0;
        }
        // An exam score under a flag is evidence, and so are the marks it was made of.
        $flagged = array_filter(totals::stored($examid, $students), static fn($row) => (bool) $row->flagged);
        $students = array_values(array_diff($students, array_keys($flagged)));
        if (!$students) {
            return 0;
        }
        $rows = marks::of(array_keys($parts), $students);
        $found = self::candidates($exam, $parts, $students, $rows);
        $changed = 0;
        $late = [];
        foreach ($students as $userid) {
            foreach ($parts as $partid => $part) {
                $row = $rows[$userid][$partid] ?? null;
                if ($row && ($exam->state === 'released' || $row->flagged || !marks::is_synced($row))) {
                    continue;
                }
                $best = $found->best[$partid][$userid] ?? null;
                if (!$best && !($row && self::is_gone($row, $found))) {
                    continue;
                }
                if (self::write($exam, $part, $userid, $best, $row)) {
                    $changed++;
                    if (!$row) {
                        $late[] = $userid;
                    }
                }
            }
        }
        totals::refresh($examid, $userids === null ? null : $students, $late);
        return $changed;
    }

    /**
     * Was the grade a mark came from taken away in Moodle? A quiz that was deleted is no reason to lose a result.
     *
     * @param stdClass $row
     * @param stdClass $found From candidates()
     * @return bool
     */
    private static function is_gone(stdClass $row, stdClass $found): bool {
        $key = $row->modname . ':' . $row->instanceid;
        return isset($found->read[$key]) && !isset($found->grades[$key][(int) $row->userid]);
    }

    /**
     * Write or take away one mark. A cell that somebody filled since it was read is left to them.
     *
     * @param stdClass $exam
     * @param stdClass $part
     * @param int $userid
     * @param stdClass|null $grade From candidates(), null when there is none any more
     * @param stdClass|null $row The mark that stands
     * @return bool Whether anything changed
     */
    private static function write(stdClass $exam, stdClass $part, int $userid, ?stdClass $grade, ?stdClass $row): bool {
        global $DB;

        $old = $row ? (float) $row->score : null;
        if (!$grade) {
            exam_scheme_engine::together(static function () use ($DB, $exam, $part, $userid, $row, $old): void {
                $DB->delete_records('mhgradebook_scores', ['id' => $row->id]);
                marks::log($exam, $part, $userid, 'sync_clear', $old, null, null, 0);
            });
            return true;
        }
        $max = (float) $part->maxscore;
        // From the item's own floor: the first step of a scale is 1 and is worth nothing.
        $score = ($grade->finalgrade - $grade->grademin) / ($grade->grademax - $grade->grademin) * $max;
        $score = round(min(max($score, 0), $max), 2);
        if (
            $row && !marks::differ($score, $old) && $row->origin === $grade->origin && $row->modname === $grade->modname
                && (int) $row->instanceid === $grade->instanceid && (int) $row->timesat === $grade->timesat
        ) {
            return false;
        }
        $now = time();
        $record = (object) [
            'partid' => $part->id, 'userid' => $userid, 'score' => $score, 'origin' => $grade->origin,
            'modname' => $grade->modname, 'instanceid' => $grade->instanceid, 'timesat' => $grade->timesat,
            'gradedby' => 0, 'timegraded' => $grade->timegraded ?: $now, 'locked' => 1, 'lockedat' => null, 'timemodified' => $now,
        ];
        $changed = !$row || marks::differ($score, $old);
        $write = static function () use ($DB, $exam, $part, $row, $record, $old, $changed, $grade): void {
            if ($row) {
                $record->id = $row->id;
                $DB->update_record('mhgradebook_scores', $record);
            } else {
                $record->timecreated = $record->timemodified;
                $DB->insert_record('mhgradebook_scores', $record);
            }
            if ($changed) {
                $action = $row ? 'sync_change' : 'sync_set';
                marks::log($exam, $part, (int) $record->userid, $action, $old, $record->score, $grade->itemname, 0);
            }
        };
        try {
            exam_scheme_engine::together($write);
        } catch (\dml_write_exception $e) {
            if ($row || !$DB->record_exists('mhgradebook_scores', ['partid' => $part->id, 'userid' => $userid])) {
                throw $e;
            }
            return false;
        }
        return $changed;
    }

    /**
     * The grade that counts for each part and student.
     *
     * @param stdClass $exam
     * @param stdClass[] $parts
     * @param int[] $students
     * @param array $rows The marks that stand, from marks::of()
     * @return stdClass {best: part id => userid => grade, grades: 'module:ID' => userid => grade, read: 'module:ID' => true}
     */
    private static function candidates(stdClass $exam, array $parts, array $students, array $rows): stdClass {
        $makeups = self::makeups($exam, $parts, $students);
        $links = [];
        foreach ($parts as $partid => $part) {
            foreach ($part->sources as $source) {
                $links[$partid][$source->modname . ':' . (int) $source->instanceid] = true;
            }
        }
        $keys = $links ? array_merge(...array_map('array_keys', array_values($links))) : [];
        $found = self::grades(array_merge($keys, array_column($makeups, 'key')), $students);
        $found->best = [];

        foreach ($makeups as $makeup) {
            $grade = $found->grades[$makeup->key][$makeup->userid] ?? null;
            // A grade from before the makeup was for something else.
            if (!$grade || $grade->timesat < $makeup->open) {
                continue;
            }
            $best = $found->best[$makeup->partid][$makeup->userid] ?? null;
            if (!$best || $grade->timesat > $best->timesat) {
                $grade = clone $grade;
                $grade->origin = marks::MAKEUP;
                $found->best[$makeup->partid][$makeup->userid] = $grade;
            }
        }

        $taken = self::taken($exam, $students, $keys);
        $spans = self::spans((int) $exam->cohortid, $students, $keys);
        foreach ($links as $partid => $own) {
            $latest = [];
            foreach (array_keys($own) as $key) {
                foreach ($found->grades[$key] ?? [] as $userid => $grade) {
                    if (isset($found->best[$partid][$userid])) {
                        continue;
                    }
                    $row = $rows[$userid][$partid] ?? null;
                    $same = $row && $row->modname . ':' . $row->instanceid === $key && (int) $row->timesat === $grade->timesat;
                    if (!$same && !self::belongs($grade, $key, $taken[$userid] ?? [], $spans[$userid][$key] ?? null)) {
                        continue;
                    }
                    $best = $latest[$userid] ?? null;
                    if (!$best || [$grade->timesat, $grade->id] > [$best->timesat, $best->id]) {
                        $latest[$userid] = $grade;
                    }
                }
            }
            $found->best[$partid] = ($found->best[$partid] ?? []) + $latest;
        }
        return $found;
    }

    /**
     * Does a sitting belong to this exam, as far as the student's other exams and programs tell?
     *
     * @param stdClass $grade
     * @param string $key 'module:ID'
     * @param array $taken From taken(), for the student
     * @param int[]|null $span From spans(), for the student and the key
     * @return bool
     */
    private static function belongs(stdClass $grade, string $key, array $taken, ?array $span): bool {
        if ($span && ($grade->timesat < $span[0] || ($span[1] && $grade->timesat >= $span[1]))) {
            return false;
        }
        foreach ($taken[$key] ?? [] as [$from, $to]) {
            if ($grade->timesat >= $from && $grade->timesat <= $to) {
                return false;
            }
        }
        return true;
    }

    /**
     * The computer makeups of an exam, each with the part it is for.
     *
     * @param stdClass $exam
     * @param stdClass[] $parts
     * @param int[] $students
     * @return stdClass[] {userid, partid, key, open}
     */
    private static function makeups(stdClass $exam, array $parts, array $students): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT mk.*, cm.instance
               FROM {" . exam_makeup_manager::TABLE . "} mk
               JOIN {course_modules} cm ON cm.id = mk.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE mk.examid = :examid AND mk.mode = :mode AND mk.status <> :cancelled
           ORDER BY mk.id",
            ['examid' => $exam->id, 'mode' => exam_schedule_engine::MODE_COMPUTER, 'cancelled' => exam_makeup_manager::CANCELLED]
        );
        $out = [];
        foreach ($rows as $row) {
            $partid = in_array((int) $row->userid, $students, true) ? self::makeup_part($row, $parts) : 0;
            if ($partid) {
                $out[] = (object) [
                    'userid' => (int) $row->userid,
                    'partid' => $partid,
                    'key' => 'quiz:' . $row->instance,
                    'open' => exam_makeup_manager::window($row)[0],
                ];
            }
        }
        return $out;
    }

    /**
     * Which part a makeup is for: the one whose code its paper has, else the one linked to its quiz or to the quiz the
     * class sat, else the only part a quiz can mark.
     *
     * @param stdClass $makeup With instance, the quiz id
     * @param stdClass[] $parts
     * @return int Part id, 0 when nothing says which
     */
    public static function makeup_part(stdClass $makeup, array $parts): int {
        global $DB;

        $code = structure::code((string) $makeup->part, (string) $makeup->component);
        $quizparts = [];
        foreach ($parts as $id => $part) {
            if ($code !== '' && structure::code('', $part->code) === $code) {
                return $id;
            }
            foreach ($part->sources as $source) {
                if ($source->modname === 'quiz') {
                    $quizparts[(int) $source->instanceid] = $id;
                }
            }
        }
        if (isset($quizparts[(int) $makeup->instance])) {
            return $quizparts[(int) $makeup->instance];
        }
        if ($code !== '') {
            $quizid = (int) $DB->get_field_sql(
                "SELECT cm.instance
                   FROM {local_meetinghouse_transcript_exam_sittings} st
                   JOIN {course_modules} cm ON cm.id = st.cmid
                  WHERE st.examid = ? AND st.groupid = ? AND st.part = ? AND st.component = ?",
                [$makeup->examid, $makeup->groupid, $makeup->part, $makeup->component]
            );
            return $quizparts[$quizid] ?? 0;
        }
        $only = array_unique($quizparts);
        if (!$only && count($parts) === 1) {
            return array_key_first($parts);
        }
        return count($only) === 1 ? reset($only) : 0;
    }

    /**
     * The final grades of some activities, each with the time it was sat.
     *
     * @param string[] $keys 'quiz:ID' or 'assign:ID'
     * @param int[] $students
     * @return stdClass {grades: key => userid => grade, read: key => true for each activity with a grade to read}
     */
    private static function grades(array $keys, array $students): stdClass {
        global $DB;

        $out = (object) ['grades' => [], 'read' => []];
        $ids = ['quiz' => [], 'assign' => []];
        foreach (array_unique($keys) as $key) {
            [$modname, $id] = explode(':', $key);
            $ids[$modname][] = (int) $id;
        }
        [$usql, $uparams] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'u');
        foreach (array_filter($ids) as $modname => $list) {
            [$isql, $iparams] = $DB->get_in_or_equal($list, SQL_PARAMS_NAMED, 'i');
            $sat = self::sat($modname, $list, $students);
            $items = $DB->get_records_select(
                'grade_items',
                "itemtype = 'mod' AND itemnumber = 0 AND itemmodule = :modname AND iteminstance $isql
                 AND gradetype IN (1, 2) AND grademax > grademin",
                $iparams + ['modname' => $modname],
                '',
                'id, iteminstance, itemname, grademin, grademax'
            );
            if (!$items) {
                continue;
            }
            foreach ($items as $item) {
                $out->read[$modname . ':' . $item->iteminstance] = true;
            }
            [$gsql, $gparams] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED, 'g');
            $rows = $DB->get_recordset_select(
                'grade_grades',
                "itemid $gsql AND userid $usql AND finalgrade IS NOT NULL",
                $gparams + $uparams,
                '',
                'id, itemid, userid, finalgrade, timemodified'
            );
            foreach ($rows as $row) {
                $item = $items[$row->itemid];
                $userid = (int) $row->userid;
                $out->grades[$modname . ':' . $item->iteminstance][$userid] = (object) [
                    'id' => (int) $row->id,
                    'modname' => $modname,
                    'instanceid' => (int) $item->iteminstance,
                    'itemname' => $item->itemname,
                    'origin' => $modname === 'quiz' ? marks::QUIZ : marks::ASSIGN,
                    'finalgrade' => (float) $row->finalgrade,
                    'grademin' => (float) $item->grademin,
                    'grademax' => (float) $item->grademax,
                    'timegraded' => (int) $row->timemodified,
                    'timesat' => $sat[(int) $item->iteminstance][$userid] ?? (int) $row->timemodified,
                ];
            }
            $rows->close();
        }
        return $out;
    }

    /**
     * When students handed in each quiz or assignment. Without an attempt or a submission the grade's own time stands in.
     *
     * @param string $modname
     * @param int[] $ids
     * @param int[] $students
     * @return array instance id => userid => time
     */
    private static function sat(string $modname, array $ids, array $students): array {
        global $DB;

        [$isql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'i');
        [$usql, $uparams] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'u');
        $sql = $modname === 'quiz'
            ? "SELECT quiz AS instanceid, userid, MAX(timefinish) AS sat
                 FROM {quiz_attempts}
                WHERE quiz $isql AND userid $usql AND preview = 0 AND state = 'finished'
             GROUP BY quiz, userid"
            : "SELECT assignment AS instanceid, userid, MAX(timemodified) AS sat
                 FROM {assign_submission}
                WHERE assignment $isql AND userid $usql AND status = 'submitted'
             GROUP BY assignment, userid";
        $out = [];
        $rows = $DB->get_recordset_sql($sql, $params + $uparams);
        foreach ($rows as $row) {
            $out[(int) $row->instanceid][(int) $row->userid] = (int) $row->sat;
        }
        $rows->close();
        return $out;
    }

    /**
     * Sittings of linked activities that already count for another exam: a mark there, or a makeup of another exam.
     *
     * An exam of the same name in another scheme is the same exam, which a student brings along when they change class.
     *
     * @param stdClass $exam
     * @param int[] $students
     * @param string[] $keys 'module:ID' of this exam's links
     * @return array userid => key => list of [from, to]
     */
    private static function taken(stdClass $exam, array $students, array $keys): array {
        global $DB;

        if (!$keys) {
            return [];
        }
        $keys = array_flip($keys);
        [$usql, $params] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'u');
        $params['examid'] = $exam->id;
        $out = [];
        $name = grade_transfer_engine::name_key($exam->name);
        $rows = $DB->get_recordset_sql(
            "SELECT s.userid, s.modname, s.instanceid, s.timesat, e.name
               FROM {mhgradebook_scores} s
               JOIN {mhgradebook_parts} p ON p.id = s.partid
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = p.examid
              WHERE p.examid <> :examid AND s.instanceid IS NOT NULL AND s.userid $usql",
            $params
        );
        foreach ($rows as $row) {
            $key = $row->modname . ':' . $row->instanceid;
            if (isset($keys[$key]) && grade_transfer_engine::name_key($row->name) !== $name) {
                $out[(int) $row->userid][$key][] = [0, (int) $row->timesat];
            }
        }
        $rows->close();
        $makeups = $DB->get_records_sql(
            "SELECT mk.*, cm.instance, e.name
               FROM {" . exam_makeup_manager::TABLE . "} mk
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = mk.examid
               JOIN {course_modules} cm ON cm.id = mk.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE mk.examid <> :examid AND mk.status <> :cancelled AND mk.userid $usql",
            $params + ['cancelled' => exam_makeup_manager::CANCELLED]
        );
        foreach ($makeups as $row) {
            if (isset($keys['quiz:' . $row->instance]) && grade_transfer_engine::name_key($row->name) !== $name) {
                [$open, $close] = exam_makeup_manager::window($row);
                $out[(int) $row->userid]['quiz:' . $row->instance][] = [$open, $close + DAYSECS];
            }
        }
        return $out;
    }

    /**
     * The time in which a sitting belongs to a program, for an activity that counts in more than one of a student's programs.
     *
     * A student who repeats a program sits the same quizzes again, and each sitting belongs to the program of its time.
     * So a sitting from before the student joined belongs to an earlier program that used the activity, or whose classes
     * studied in its course: that term can have been marked without links. But a sitting after the student joined a later
     * program is that program's only when it has a link to the activity. Both programs can be running, and a quiz that
     * one of them uses counts there.
     *
     * @param int $cohortid
     * @param int[] $students
     * @param string[] $keys 'module:ID' of the exam's links
     * @return array userid => key => [from, until (0 for no end)]
     */
    private static function spans(int $cohortid, array $students, array $keys): array {
        global $DB;

        [$usql, $params] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'u');
        $joined = [];
        $rows = $DB->get_recordset_sql(
            "SELECT cm.userid, cm.cohortid, cm.timeadded
               FROM {cohort_members} cm
              WHERE cm.userid $usql
                AND EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_schemes} s WHERE s.cohortid = cm.cohortid)",
            $params
        );
        foreach ($rows as $row) {
            $joined[(int) $row->userid][(int) $row->cohortid] = (int) $row->timeadded;
        }
        $rows->close();
        $joined = array_filter($joined, static fn($cohorts) => count($cohorts) > 1 && isset($cohorts[$cohortid]));
        if (!$joined || !$keys) {
            return [];
        }
        [$linked, $near] = self::programs_using($keys, array_keys($joined));
        $out = [];
        foreach ($joined as $userid => $cohorts) {
            $from = $cohorts[$cohortid];
            $earlier = array_filter($cohorts, static fn($time) => $time < $from);
            $later = array_filter($cohorts, static fn($time) => $time > $from);
            foreach ($keys as $key) {
                $users = ($linked[0][$key] ?? []) + ($linked[$userid][$key] ?? []);
                $after = array_intersect_key($later, $users);
                $before = array_intersect_key($earlier, $users + ($near[$key] ?? []));
                if ($before || $after) {
                    $out[$userid][$key] = [$before ? $from : 0, $after ? min($after) : 0];
                }
            }
        }
        return $out;
    }

    /**
     * The programs that read a mark from some activities, by a link or as the paper of a student's makeup, and those whose
     * classes study in the course of the activity.
     *
     * @param string[] $keys 'module:ID'
     * @param int[] $students
     * @return array [userid, 0 for everybody => key => cohort id => true, key => cohort id => true]
     */
    private static function programs_using(array $keys, array $students): array {
        global $DB;

        $ids = array_map(static fn($key) => (int) explode(':', $key)[1], $keys);
        [$isql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'i');
        $out = [];
        $links = $DB->get_recordset_sql(
            "SELECT DISTINCT src.modname, src.instanceid, s.cohortid
               FROM {mhgradebook_sources} src
               JOIN {mhgradebook_parts} p ON p.id = src.partid
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = p.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              WHERE src.instanceid $isql",
            $params
        );
        foreach ($links as $row) {
            $out[0][$row->modname . ':' . $row->instanceid][(int) $row->cohortid] = true;
        }
        $links->close();
        $near = [];
        $classes = $DB->get_recordset_sql(
            "SELECT DISTINCT src.modname, src.instanceid, s.cohortid
               FROM {mhgradebook_sources} src
               JOIN {groups} g ON g.courseid = src.courseid
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = g.id
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
              WHERE src.instanceid $isql",
            $params
        );
        foreach ($classes as $row) {
            $near[$row->modname . ':' . $row->instanceid][(int) $row->cohortid] = true;
        }
        $classes->close();
        [$usql, $uparams] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'u');
        $makeups = $DB->get_recordset_sql(
            "SELECT DISTINCT mk.userid, cm.instance, s.cohortid
               FROM {" . exam_makeup_manager::TABLE . "} mk
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = mk.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
               JOIN {course_modules} cm ON cm.id = mk.cmid
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE mk.status <> :cancelled AND cm.instance $isql AND mk.userid $usql",
            $params + $uparams + ['cancelled' => exam_makeup_manager::CANCELLED]
        );
        foreach ($makeups as $row) {
            $out[(int) $row->userid]['quiz:' . $row->instance][(int) $row->cohortid] = true;
        }
        $makeups->close();
        return [$out, $near];
    }
}
