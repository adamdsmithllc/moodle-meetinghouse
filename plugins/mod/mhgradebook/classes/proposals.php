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
 * Suggests the parts of an exam and their quizzes from the exam schedule and the quiz map.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_scheme_engine;
use moodle_exception;
use stdClass;

/**
 * Suggestions only: nothing here writes. A person looks at them, changes what is wrong and saves through structure.
 */
class proposals {
    /**
     * The exam, for somebody who may set up its parts.
     *
     * @param stdClass $gb
     * @param int $examid
     * @return stdClass
     */
    private static function exam(stdClass $gb, int $examid): stdClass {
        $exam = gradebook::require_exam($gb, $examid);
        if (!access::can_set_up($gb)) {
            throw new moodle_exception('err_noaccess', 'mhgradebook');
        }
        return $exam;
    }

    /**
     * Parts for an exam, one for each paper its classes sit on the exam schedule, in the order they are sat.
     *
     * The maximum is what the paper's quiz is marked out of, when the schedule names one. Shares are the school's to
     * decide, so they are left empty, except that an exam with a single part is that part.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @return stdClass[] List of {code, name, maxscore (null when not known), share (null when not known)}, without the
     *                    parts the exam already has
     */
    public static function parts(stdClass $gb, int $examid): array {
        $exam = self::exam($gb, $examid);
        $out = [];
        $maximum = [];
        foreach (structure::activities((int) $exam->schemeid) as $activity) {
            $maximum[$activity->modname . ':' . $activity->instanceid] = $activity->maxscore;
        }
        foreach (self::papers($exam) as $code => $paper) {
            $out[$code] = (object) ['code' => $code, 'name' => $code, 'maxscore' => null, 'share' => null];
            foreach ($paper->quizzes as $quizid) {
                $out[$code]->maxscore ??= $maximum['quiz:' . $quizid] ?? null;
            }
        }
        $have = structure::parts($examid);
        if (count($out) === 1 && !$have) {
            reset($out)->share = 100.0;
        }
        foreach ($have as $part) {
            unset($out[structure::code('', $part->code)]);
        }
        return array_values($out);
    }

    /**
     * Links for the parts an exam has, from the quizzes its sittings are on and the quiz map of each class's course.
     *
     * @param stdClass $gb From gradebook::get()
     * @param int $examid
     * @return array part id => list from structure::activities(), without the links it has and quizzes another part has
     */
    public static function links(stdClass $gb, int $examid): array {
        $exam = self::exam($gb, $examid);
        $activities = structure::activities((int) $exam->schemeid);
        $papers = self::papers($exam);
        $out = [];
        $used = [];
        foreach (structure::parts($examid) as $partid => $part) {
            foreach ($papers[structure::code('', $part->code)]->quizzes ?? [] as $quizid) {
                $activity = $activities['quiz:' . $quizid] ?? null;
                if ($activity && !$activity->partid && !isset($used[$quizid])) {
                    $used[$quizid] = true;
                    $out[$partid][] = $activity;
                }
            }
        }
        return $out;
    }

    /**
     * The papers of an exam on the exam schedule, over all classes of its scheme, with the quizzes that deliver them.
     *
     * @param stdClass $exam
     * @return stdClass[] code => {quizzes: quiz ids}, in the order they are sat
     */
    private static function papers(stdClass $exam): array {
        global $DB;

        $sittings = $DB->get_records_sql(
            "SELECT st.id, st.part, st.component, st.mode, st.cmid, g.courseid
               FROM {local_meetinghouse_transcript_exam_sittings} st
               JOIN {groups} g ON g.id = st.groupid
              WHERE st.examid = ? AND st.status <> 'orphaned'
           ORDER BY st.sittingdate, st.starttime, st.part, st.component, st.id",
            [$exam->id]
        );
        $number = exam_quiz_manager::exam_number((int) $exam->id);
        $cmids = [];
        foreach ($sittings as $sitting) {
            $code = structure::code($sitting->part, $sitting->component);
            if ($code === '') {
                continue;
            }
            $cmids[$code] ??= [];
            if ($sitting->cmid) {
                $cmids[$code][] = (int) $sitting->cmid;
            } else if ($number && exam_quiz_manager::needs_quiz($sitting)) {
                $bound = exam_quiz_manager::lookup((int) $sitting->courseid, $number, $sitting->part, $sitting->component);
                // The map goes by the exam's place in the scheme, which another exam may have had when the quiz was chosen.
                if (
                    $bound && !exam_quiz_manager::binding_stale_for(
                        $bound,
                        (int) $exam->schemeid,
                        (int) $exam->id,
                        (string) $exam->name,
                        $number
                    )
                ) {
                    $cmids[$code][] = (int) $bound->cmid;
                }
            }
        }
        $all = array_unique(array_merge([], ...array_values($cmids)));
        $quizof = $all ? $DB->get_records_list('course_modules', 'id', $all, '', 'id, instance') : [];
        $out = [];
        foreach ($cmids as $code => $ids) {
            $quizzes = array_map(static fn($id) => (int) ($quizof[$id]->instance ?? 0), array_unique($ids));
            $out[$code] = (object) ['quizzes' => array_values(array_filter(array_unique($quizzes)))];
        }
        return $out;
    }
}
