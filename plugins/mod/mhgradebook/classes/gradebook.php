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
 * What an Exam gradebook shows: the exams and students of its class, and one student's results.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\student_status;
use local_meetinghouse_transcript\transcript_course;
use moodle_exception;
use stdClass;

/**
 * Reads for the pages.
 *
 * Each function that gives out results checks by itself who is asking, so a page cannot forget to. A gradebook object
 * comes from get() or from_cm() and remembers its schemes and its class for the length of the request.
 */
class gradebook {
    /**
     * A gradebook with its context, program and class.
     *
     * @param int $id Instance id
     * @return stdClass The instance with cm, context, cohortid worked out, classgroups (ids of the class's groups in the
     *                  courses it studies in) and courseids (those courses)
     */
    public static function get(int $id): stdClass {
        [, $cm] = get_course_and_cm_from_instance($id, 'mhgradebook', 0, -1);
        return self::from_cm($cm);
    }

    /**
     * The same from a course module.
     *
     * @param \cm_info|stdClass $cm
     * @return stdClass
     */
    public static function from_cm($cm): stdClass {
        global $DB;

        $gb = $DB->get_record('mhgradebook', ['id' => $cm->instance], '*', MUST_EXIST);
        $gb->cm = $cm;
        $gb->context = \context_module::instance((int) $cm->id);
        $gb->groupid = (int) $gb->groupid;
        $gb->classgroups = transcript_course::class_groups($gb->groupid);
        $groups = $DB->get_records_list('groups', 'id', $gb->classgroups, '', 'id, courseid');
        $gb->courseids = array_values(array_unique(array_map('intval', array_column($groups, 'courseid'))));
        $gb->cohortid = (int) $gb->cohortid ?: self::cohort_of($gb);
        return $gb;
    }

    /**
     * The program of a class whose gradebook names none: the only one that has an exam scheme for it.
     *
     * @param stdClass $gb
     * @return int 0 when there is none, or more than one
     */
    private static function cohort_of(stdClass $gb): int {
        global $DB;

        if (!$gb->classgroups) {
            return 0;
        }
        [$sql, $params] = $DB->get_in_or_equal($gb->classgroups);
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT s.cohortid
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
              WHERE sg.groupid $sql",
            $params
        );
        return count($ids) === 1 ? (int) reset($ids) : 0;
    }

    /**
     * The name of the class.
     *
     * @param stdClass $gb From get()
     * @return string Formatted
     */
    public static function class_name(stdClass $gb): string {
        return $gb->groupid ? format_string((string) groups_get_group_name($gb->groupid), true, ['context' => $gb->context]) : '';
    }

    /**
     * The exam schemes of the class with their exams, the newest level last. Structure only, no results.
     *
     * @param stdClass $gb From get()
     * @return stdClass[] scheme id => scheme with courses (short names) and exams (id => exam)
     */
    public static function schemes(stdClass $gb): array {
        global $DB;

        if (isset($gb->schemes)) {
            return $gb->schemes;
        }
        $gb->schemes = [];
        if (!$gb->classgroups || !$gb->cohortid) {
            return [];
        }
        [$sql, $params] = $DB->get_in_or_equal($gb->classgroups, SQL_PARAMS_NAMED, 'g');
        $rows = $DB->get_records_sql(
            "SELECT s.*
               FROM {local_meetinghouse_transcript_exam_schemes} s
              WHERE s.cohortid = :cohortid
                AND EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                             WHERE sg.schemeid = s.id AND sg.groupid $sql)
           ORDER BY s.timecreated, s.id",
            $params + ['cohortid' => $gb->cohortid]
        );
        $gb->schemes = self::with_exams($rows);
        return $gb->schemes;
    }

    /**
     * Schemes with their exams and the courses their classes study in.
     *
     * @param stdClass[] $schemes id => scheme
     * @return stdClass[]
     */
    private static function with_exams(array $schemes): array {
        global $DB;

        if (!$schemes) {
            return [];
        }
        foreach ($schemes as $scheme) {
            $scheme->exams = [];
            $scheme->courses = [];
        }
        $ids = array_keys($schemes);
        $exams = $DB->get_records_list('local_meetinghouse_transcript_exams', 'schemeid', $ids, 'schemeid, sortorder, id');
        foreach ($exams as $exam) {
            $schemes[$exam->schemeid]->exams[(int) $exam->id] = $exam;
        }
        [$sql, $params] = $DB->get_in_or_equal($ids);
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT sg.schemeid, c.id, c.shortname
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {groups} g ON g.id = sg.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE sg.schemeid $sql
           ORDER BY c.shortname",
            $params
        );
        foreach ($rows as $row) {
            $schemes[$row->schemeid]->courses[(int) $row->id] = format_string($row->shortname);
        }
        $rows->close();
        return $schemes;
    }

    /**
     * An exam this gradebook shows, for somebody who may see its class. Any other id is refused like one that does not exist.
     *
     * @param stdClass $gb From get()
     * @param int $examid
     * @return stdClass From structure::exam()
     */
    public static function require_exam(stdClass $gb, int $examid): stdClass {
        access::require_class($gb);
        foreach (self::schemes($gb) as $scheme) {
            if (isset($scheme->exams[$examid])) {
                return structure::exam($examid);
            }
        }
        throw new moodle_exception('err_noaccess', 'mhgradebook');
    }

    /**
     * The students of the class: in its group now and in its program, without staff and without the dismissed.
     *
     * Somebody who left is still here while there is a result of theirs to show. Names only: no results, so no check.
     *
     * @param stdClass $gb From get()
     * @return stdClass[] userid => {id, idnumber, name fields, fullname}, by name
     */
    public static function roster(stdClass $gb): array {
        global $DB;

        if (isset($gb->roster)) {
            return $gb->roster;
        }
        $gb->roster = [];
        if (!$gb->groupid || !$gb->cohortid) {
            return [];
        }
        $staff = array_keys(get_archetype_roles('editingteacher') + get_archetype_roles('teacher')
            + get_archetype_roles('manager') + get_archetype_roles('coursecreator'));
        [$rsql, $params] = $DB->get_in_or_equal($staff, SQL_PARAMS_NAMED, 'r', true, 0);
        [$csql, $cparams] = $DB->get_in_or_equal(array_merge($gb->courseids, [(int) $gb->course]), SQL_PARAMS_NAMED, 'c');
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $users = $DB->get_records_sql(
            "SELECT u.id, u.idnumber, $names
               FROM {user} u
               JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :groupid
               JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
              WHERE u.deleted = 0
                AND NOT EXISTS (SELECT 1
                                  FROM {role_assignments} ra
                                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
                                 WHERE ra.userid = u.id AND ra.roleid $rsql AND ctx.instanceid $csql)",
            $params + $cparams + ['groupid' => $gb->groupid, 'cohortid' => $gb->cohortid, 'level' => CONTEXT_COURSE]
        );
        $ids = array_map('intval', array_keys($users));
        $users = array_diff_key($users, student_status::dismissed($ids, $gb->cohortid));
        $left = self::left($gb->courseids, array_map('intval', array_keys($users)));
        if ($left) {
            $users = array_diff_key($users, array_diff_key($left, self::with_results($gb, array_keys($left))));
        }
        $order = [];
        foreach ($users as $id => $user) {
            $user->fullname = fullname($user);
            $order[$id] = $user->fullname;
        }
        \core_collator::asort($order);
        foreach (array_keys($order) as $id) {
            $gb->roster[$id] = $users[$id];
        }
        return $gb->roster;
    }

    /**
     * Students who have left: a suspended account, or no live place in any course of the class.
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @return array userid => true
     */
    private static function left(array $courseids, array $userids): array {
        global $DB;

        if (!$userids) {
            return [];
        }
        $former = [];
        $live = [];
        [$sql, $params] = $DB->get_in_or_equal($userids);
        foreach ($courseids as $courseid) {
            $gone = student_status::former_in_course($courseid, $userids);
            $former += $gone;
            $enrolled = $DB->get_fieldset_sql(
                "SELECT DISTINCT ue.userid
                   FROM {user_enrolments} ue
                   JOIN {enrol} e ON e.id = ue.enrolid
                  WHERE ue.userid $sql AND e.courseid = ?",
                array_merge($params, [$courseid])
            );
            $live += array_diff_key(array_fill_keys($enrolled, true), $gone);
        }
        return array_diff_key($former, $live) + student_status::suspended($userids);
    }

    /**
     * Which of some students have a result on any exam the gradebook shows.
     *
     * @param stdClass $gb
     * @param int[] $userids
     * @return array userid => true
     */
    private static function with_results(stdClass $gb, array $userids): array {
        global $DB;

        $examids = [];
        foreach (self::schemes($gb) as $scheme) {
            $examids = array_merge($examids, array_keys($scheme->exams));
        }
        if (!$examids) {
            return [];
        }
        [$e1, $p1] = $DB->get_in_or_equal($examids);
        [$u1, $q1] = $DB->get_in_or_equal($userids);
        return array_fill_keys($DB->get_fieldset_sql(
            "SELECT eg.userid FROM {local_meetinghouse_transcript_exam_grades} eg WHERE eg.examid $e1 AND eg.userid $u1
              UNION
             SELECT s.userid FROM {mhgradebook_scores} s JOIN {mhgradebook_parts} p ON p.id = s.partid
              WHERE p.examid $e1 AND s.userid $u1",
            array_merge($p1, $q1, $p1, $q1)
        ), true);
    }

    /**
     * The students of the class who can have a mark on an exam: those its scheme covers.
     *
     * @param stdClass $gb From get()
     * @param stdClass $exam With schemeid and cohortid
     * @return int[]
     */
    public static function gradeable(stdClass $gb, stdClass $exam): array {
        $population = exam_scheme_engine::get_population((object) ['id' => $exam->schemeid, 'cohortid' => $exam->cohortid]);
        return array_values(array_intersect(array_map('intval', array_keys(self::roster($gb))), $population));
    }

    /**
     * The whole class on every exam, for somebody who may see the class.
     *
     * @param stdClass $gb From get()
     * @param int $examid Only this exam; 0 for all
     * @return stdClass {
     *   schemes: scheme id => scheme with courses, released and exams: id => exam with parts (id => part with sources),
     *            sharesvalid, closed (is it over for this class)
     *   students: userid => from roster()
     *   cells: userid => exam id => from cell()
     *   totals: userid => scheme id => from sum_up(), for all exams only
     *   can: {type, unlock, flag, setup, history}
     *   waiting: schemes left out because the viewer may see released results only
     * }
     */
    public static function grid(stdClass $gb, int $examid = 0): stdClass {
        global $USER;

        access::require_class($gb);
        $can = (object) [
            'type' => access::can_type($gb),
            'unlock' => access::can_unlock($gb),
            'flag' => access::can_flag($gb),
            'setup' => access::can_set_up($gb),
            'history' => access::can_see_history($gb),
        ];
        $students = self::roster($gb);
        $ids = array_map('intval', array_keys($students));
        $drafts = access::can_see_drafts($gb);
        $out = (object) [
            'schemes' => [],
            'students' => $students,
            'cells' => array_fill_keys($ids, []),
            'totals' => [],
            'can' => $can,
            'waiting' => 0,
        ];
        foreach (self::schemes($gb) as $schemeid => $scheme) {
            $scheme = clone $scheme;
            $scheme->released = $scheme->state === 'released';
            if (!$scheme->released && !$drafts) {
                $out->waiting++;
                continue;
            }
            if ($examid) {
                $scheme->exams = array_intersect_key($scheme->exams, [$examid => true]);
            }
            if (!$scheme->exams) {
                continue;
            }
            $out->schemes[$schemeid] = $scheme;
            $covered = array_flip(exam_scheme_engine::get_population($scheme));
            $classes = totals::classes($schemeid);
            $own = array_values(array_unique(array_intersect_key($classes, $students)));
            $partsof = structure::parts_of(array_keys($scheme->exams));
            foreach ($scheme->exams as $id => $exam) {
                $exam = clone $exam;
                $exam->cohortid = $scheme->cohortid;
                $exam->state = $scheme->state;
                $exam->parts = $partsof[$id] ?? [];
                $exam->sharesvalid = structure::shares_valid($exam->parts);
                $closed = totals::closed($id, $exam->parts, $own);
                $exam->closed = $own && count($closed) === count($own);
                $scheme->exams[$id] = $exam;
                $stored = totals::stored($id, $ids);
                $marks = marks::of(array_keys($exam->parts), $ids);
                $missed = totals::missed($exam, $exam->parts, array_keys($marks), $classes);
                foreach ($ids as $userid) {
                    $cell = self::cell($exam, $marks[$userid] ?? [], $missed[$userid] ?? [], $stored[$userid] ?? null);
                    $cell->covered = isset($covered[$userid]);
                    self::set_editable($cell, $exam, $can, (int) $USER->id);
                    $out->cells[$userid][$id] = $cell;
                }
            }
            foreach ($examid ? [] : $ids as $userid) {
                $out->totals[$userid][$schemeid] = self::sum_up($scheme->exams, $out->cells[$userid]);
            }
        }
        return $out;
    }

    /**
     * What the exams of a scheme add up to for one student, as exam_scheme_engine::compute_total() does it, without a
     * query for every student.
     *
     * @param stdClass[] $exams id => exam
     * @param stdClass[] $cells exam id => from cell()
     * @return stdClass {total: percent, null without a score; weight: of the exams in it; complete: whether all are}
     */
    private static function sum_up(array $exams, array $cells): stdClass {
        $out = (object) ['total' => null, 'weight' => 0.0, 'complete' => true];
        foreach ($exams as $id => $exam) {
            if ($cells[$id]->counted === null) {
                $out->complete = false;
                continue;
            }
            $max = (float) $exam->maxscore;
            $out->total += $max > 0 ? $cells[$id]->counted / $max * (float) $exam->weight : 0.0;
            $out->weight += (float) $exam->weight;
        }
        $out->total = $out->total === null ? null : round($out->total, 2);
        return $out;
    }

    /**
     * One student on one exam.
     *
     * @param stdClass $exam With parts
     * @param stdClass[] $marks part id => mark
     * @param int[] $missed From totals::missed()
     * @param stdClass|null $row The score the scheme holds
     * @return stdClass {
     *   score: as it stands in the scheme, null for none; counted: 0 under a flag; pct: whole percent that counts;
     *   source: typed, parts, carried or empty; flagged; flagnote;
     *   sofar: whole percent on the parts marked, while there is no score; status: none, partial, done;
     *   row: the scheme's row;
     *   parts: part id => {score, counted, pct, origin, flagged, flagnote, missed, row}
     * }
     */
    private static function cell(stdClass $exam, array $marks, array $missed, ?stdClass $row): stdClass {
        $max = (float) $exam->maxscore;
        $counted = $row ? exam_scheme_engine::counted($row) : null;
        $cell = (object) [
            'score' => $row ? (float) $row->score : null,
            'counted' => $counted,
            'pct' => $row && $max > 0 ? totals::whole($counted / $max * 100) : null,
            'source' => $row->source ?? '',
            'flagged' => $row && $row->flagged,
            'flagnote' => $row->flagnote ?? null,
            'sofar' => $row ? null : totals::result($exam->parts, $marks, $missed, $max)->sofar,
            'status' => $row ? 'done' : ($marks ? 'partial' : 'none'),
            'row' => $row,
            'parts' => [],
        ];
        foreach ($exam->parts as $id => $part) {
            $mark = $marks[$id] ?? null;
            $cell->parts[$id] = (object) [
                'score' => $mark ? (float) $mark->score : null,
                'counted' => $mark ? totals::counted($mark) : null,
                'pct' => $mark ? round(totals::counted($mark) / (float) $part->maxscore * 100, 1) : null,
                'origin' => $mark->origin ?? '',
                'flagged' => $mark && $mark->flagged,
                'flagnote' => $mark->flagnote ?? null,
                'missed' => in_array($id, $missed, true),
                'row' => $mark,
            ];
        }
        return $cell;
    }

    /**
     * Say in a cell what the viewer can type into now: editable on the exam's score and on each part, and why not.
     *
     * @param stdClass $cell Changed in place
     * @param stdClass $exam
     * @param stdClass $can
     * @param int $userid The viewer
     */
    private static function set_editable(stdClass $cell, stdClass $exam, stdClass $can, int $userid): void {
        $open = $can->type && $cell->covered;
        foreach ($cell->parts as $part) {
            $part->refusal = marks::refusal($exam, $part->row, $cell->row, $can->unlock, $userid);
            $part->editable = $open && $exam->sharesvalid && $part->refusal === '';
        }
        $row = $cell->row;
        $own = $row && (int) $row->gradedby === $userid && $row->lockedat
            && time() - (int) $row->lockedat < exam_scheme_engine::GRACE_SECONDS;
        $cell->editable = $open && !$cell->flagged && (!$row || !$row->locked || $own || $can->unlock);
        // In a class with parts a score for the whole exam is the exception, so a page offers it and does not show a box.
        $cell->canreturn = $can->unlock && $row && !$row->flagged && $exam->state !== 'released' && $exam->sharesvalid
            && $row->source !== exam_scheme_engine::SOURCE_PARTS;
    }

    /**
     * One student's results in the program, in every class they have been in.
     *
     * A student gets their own results of released schemes. Staff who may see the class get every scheme of one of its
     * students, or the released ones when that is all they may see. Nobody else gets anything, and nothing in it says a
     * word about another student.
     *
     * @param stdClass $gb From get()
     * @param int $userid 0 for the current user's own results
     * @return stdClass {
     *   userid, own: whether these are the viewer's own
     *   schemes: scheme id => scheme with courses, released, releasedat, total (from sum_up())
     *            and exams: id => exam with parts and cell (see cell(); flag notes and rows only for staff)
     * }
     */
    public static function student_results(stdClass $gb, int $userid = 0): stdClass {
        global $DB, $USER;

        $own = !$userid || $userid === (int) $USER->id;
        $userid = $userid ?: (int) $USER->id;
        if ($own ? !has_capability('mod/mhgradebook:view', $gb->context) : !access::can_see_student($gb, $userid)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        $out = (object) ['userid' => $userid, 'own' => $own, 'schemes' => []];
        if (!$gb->cohortid) {
            return $out;
        }
        $released = $own || !access::can_see_drafts($gb);
        $schemes = $DB->get_records_sql(
            "SELECT s.*
               FROM {local_meetinghouse_transcript_exam_schemes} s
              WHERE s.cohortid = :cohortid" . ($released ? " AND s.state = 'released'" : "") . "
                AND (EXISTS (SELECT 1
                               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                               JOIN {groups_members} gm ON gm.groupid = sg.groupid
                              WHERE sg.schemeid = s.id AND gm.userid = :u1)
                     OR EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_exams} e
                                  JOIN {local_meetinghouse_transcript_exam_grades} eg ON eg.examid = e.id
                                 WHERE e.schemeid = s.id AND eg.userid = :u2)
                     OR EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_exams} e
                                  JOIN {mhgradebook_parts} p ON p.examid = e.id
                                  JOIN {mhgradebook_scores} sc ON sc.partid = p.id
                                 WHERE e.schemeid = s.id AND sc.userid = :u3))
           ORDER BY s.timecreated, s.id",
            ['cohortid' => $gb->cohortid, 'u1' => $userid, 'u2' => $userid, 'u3' => $userid]
        );
        foreach (self::with_exams($schemes) as $schemeid => $scheme) {
            $scheme->released = $scheme->state === 'released';
            $partsof = structure::parts_of(array_keys($scheme->exams));
            $classes = totals::classes($schemeid);
            foreach ($scheme->exams as $id => $exam) {
                $exam->parts = $partsof[$id] ?? [];
                $marks = marks::of(array_keys($exam->parts), [$userid])[$userid] ?? [];
                $missed = totals::missed($exam, $exam->parts, [$userid], $classes)[$userid] ?? [];
                $exam->cell = self::cell($exam, $marks, $missed, totals::stored($id, [$userid])[$userid] ?? null);
                if ($own) {
                    self::strip($exam);
                }
            }
            $scheme->total = self::sum_up($scheme->exams, array_map(static fn($exam) => $exam->cell, $scheme->exams));
            if ($own) {
                unset($scheme->createdby, $scheme->releasedby);
            }
            $out->schemes[$schemeid] = $scheme;
        }
        return $out;
    }

    /**
     * Take out of an exam what is for staff only: who marked and flagged, what they wrote, and where the marks come from.
     *
     * @param stdClass $exam Changed in place
     */
    private static function strip(stdClass $exam): void {
        unset($exam->cell->row, $exam->cell->flagnote);
        foreach ($exam->cell->parts as $part) {
            unset($part->row, $part->flagnote, $part->origin);
        }
        foreach ($exam->parts as $part) {
            unset($part->sources);
        }
    }

    /**
     * Where the exams of some classes are typed part by part, for the grade entry page of the exam schemes.
     *
     * @param int[] $groupids Classes
     * @param int[] $examids
     * @return array group id => exam id => address, for exams with parts in gradebooks the current user may open
     */
    public static function entry_urls(array $groupids, array $examids): array {
        global $DB;

        $withparts = array_keys(structure::parts_of($examids));
        if (!$withparts || !$groupids) {
            return [];
        }
        $classof = [];
        foreach ($groupids as $groupid) {
            $classof[$groupid] = $groupid;
            $classof[transcript_course::group_for_class($groupid) ?: $groupid] = $groupid;
        }
        [$sql, $params] = $DB->get_in_or_equal(array_keys($classof));
        $books = $DB->get_records_sql(
            "SELECT cm.id, cm.course, gb.groupid
               FROM {mhgradebook} gb
               JOIN {course_modules} cm ON cm.instance = gb.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhgradebook'
              WHERE gb.groupid $sql
           ORDER BY cm.id",
            $params
        );
        $out = [];
        foreach ($books as $book) {
            $cm = get_fast_modinfo((int) $book->course)->get_cm((int) $book->id);
            $gb = self::from_cm($cm);
            if (!$cm->uservisible || !access::can_see_class($gb)) {
                continue;
            }
            foreach (self::schemes($gb) as $scheme) {
                foreach (array_intersect($withparts, array_keys($scheme->exams)) as $examid) {
                    $out[$classof[$gb->groupid]][$examid] ??= new \moodle_url(
                        '/mod/mhgradebook/exam.php',
                        ['id' => $cm->id, 'exam' => $examid]
                    );
                }
            }
        }
        return $out;
    }

    /**
     * The changes made to the results of the class, newest first: marks on parts, parts and links, and the exam scores.
     *
     * For those who may unlock marks or set up the exams. Changes of a deleted exam are still here.
     *
     * @param stdClass $gb From get()
     * @param int $userid Only this student; 0 for the class
     * @param int $examid Only this exam; 0 for all
     * @param int $page
     * @param int $perpage
     * @return array [rows: {id, origin (1 exam score, 2 mark or parts), label, examid, userid, action, oldscore, newscore,
     *               note, changedby (0 when nobody decided it), timechanged}, count]
     */
    public static function history(stdClass $gb, int $userid = 0, int $examid = 0, int $page = 0, int $perpage = 50): array {
        global $DB;

        if (!access::can_see_history($gb)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        $students = array_map('intval', array_keys(self::roster($gb)));
        if ($userid) {
            $students = array_values(array_intersect($students, [$userid]));
        }
        $schemes = self::schemes($gb);
        $exams = [];
        foreach ($schemes as $scheme) {
            $exams = array_merge($exams, array_keys($scheme->exams));
        }
        [$us1, $p1] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'ua', true, 0);
        [$us2, $p2] = $DB->get_in_or_equal($students, SQL_PARAMS_NAMED, 'ub', true, 0);
        [$es, $p3] = $DB->get_in_or_equal($exams, SQL_PARAMS_NAMED, 'e', true, 0);
        [$ss, $p4] = $DB->get_in_or_equal(array_keys($schemes), SQL_PARAMS_NAMED, 's', true, 0);
        $params = $p1 + $p2 + $p3 + $p4 + ['cohortid' => $gb->cohortid];
        $whole1 = $userid ? '' : " OR (h.userid IS NULL AND h.examid $es)";
        $whole2 = $userid ? '' : ' OR h.userid IS NULL';
        $one1 = $one2 = '';
        if ($userid) {
            $params = array_diff_key($params, $p3);
        }
        if ($examid) {
            $one1 = ' AND h.examid = :x1';
            $one2 = ' AND h.examid = :x2';
            $params += ['x1' => $examid, 'x2' => $examid];
        }
        $fields = 'h.examid, h.userid, h.action, h.oldscore, h.newscore, h.note, h.changedby, h.timechanged';
        $union = "SELECT " . $DB->sql_concat("'p'", 'h.id') . " AS id, 2 AS origin, h.id AS rowid, h.label, $fields
                    FROM {mhgradebook_history} h
                   WHERE h.cohortid = :cohortid AND (h.userid $us1$whole1)$one1
               UNION ALL
                  SELECT " . $DB->sql_concat("'e'", 'h.id') . " AS id, 1 AS origin, h.id AS rowid, e.name AS label, $fields
                    FROM {local_meetinghouse_transcript_exam_grade_history} h
               LEFT JOIN {local_meetinghouse_transcript_exams} e ON e.id = h.examid
                   WHERE h.schemeid $ss AND (h.userid $us2$whole2)$one2";
        // Within one second the mark came first and the exam's score followed from it.
        $rows = $DB->get_records_sql(
            "SELECT a.* FROM ($union) a ORDER BY a.timechanged DESC, a.origin, a.rowid DESC",
            $params,
            $page * $perpage,
            $perpage
        );
        foreach ($rows as $row) {
            if ((int) $row->origin === 1 && in_array($row->action, ['parts_set', 'parts_clear'], true)) {
                // The store names whoever was at the keyboard, and that is the student when a quiz is handed in.
                $row->changedby = 0;
            }
        }
        return [array_values($rows), (int) $DB->count_records_sql("SELECT COUNT(*) FROM ($union) a", $params)];
    }
}
