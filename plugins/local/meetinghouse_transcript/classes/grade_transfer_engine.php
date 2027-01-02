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
 * Carries exam grades across schemes when a student moves between groups.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Carry exam grades across schemes when a student is moved between
 * scheme-attached groups.
 *
 * Problem
 * -------
 * Exam grades in local_meetinghouse_transcript_exam_grades are keyed by
 * (examid, userid). Exams belong to schemes, schemes attach to groups
 * via local_meetinghouse_transcript_exam_scheme_groups. The report's grade loader
 * surfaces a grade only when the user is in groups_members for one of
 * those scheme-attached groups. When a student is moved from a scheme-1
 * group to a scheme-2 group, the scheme-1 grades stay attached to
 * scheme-1's exam ids and become invisible under scheme 2.
 *
 * "Scheme-displaced": the user has grades in scheme X but is no longer
 * in any group attached to scheme X.
 *
 * This engine finds scheme-displaced grades and copies them into
 * matching exams of one destination scheme: the one of the student's own
 * cohort when the class serves several, so a student's grades never split
 * across schemes. Exams are matched by position in their scheme and name,
 * then by a name unique in both schemes, then repeated names copy for
 * copy. Position alone is the last resort and only when the names allow
 * it: schemes that share any exam name are one naming family, and in a
 * family an exam whose name the destination lacks stays unmatched rather
 * than landing on a differently numbered exam. Schemes with no name in
 * common pair on equal sortorder, so a deleted first exam does not shift
 * every later grade up a slot. Each destination exam takes at most one
 * grade, and the newest grade for an exam wins when a student moved more
 * than once. Scores are rescaled when source and destination maxscore
 * differ. An academic integrity flag comes along with its note and its
 * evidence, so a move never gives a voided score back. Only results of
 * the school the new class belongs to are carried.
 *
 * Carried rows are written locked, like an entered grade, so a later
 * entry or sync cannot overwrite them without the unlock capability. The
 * source row is never modified.
 *
 * The student can have a row there already, above all after a return to
 * an earlier class. Then the newer of the two copies stands:
 *
 * none              the score goes across as carried; as parts when some
 *                   are still missing, one is flagged, or some are
 *                   marked there
 * computed          part by part: empty parts are filled, newer marks and
 *                   flags replace older ones, and the score follows. A
 *                   newer typed or carried score is written over it
 * typed or carried  a newer score that differs is written over it
 * flagged           stays as it is, unless the newer word is that the flag
 *                   was lifted; a flag newer than an unflagged row goes on
 * released scheme   a score or mark that stands does not change and an
 *                   empty part is filled; a flag goes on or off all the same
 *
 * When the row there is the newer one it stays as it is.
 *
 * An exam can also be half marked, when the exam gradebook holds marks on
 * some of its parts. It is matched in the same way, and its parts go across
 * instead of a score, so that the class the student joins can mark the rest.
 */
class grade_transfer_engine {
    /** Outcome codes recorded per source grade. */
    const OUTCOME_CARRIED  = 'carried';
    /** No destination exam matched the source exam. */
    const OUTCOME_NOEXAM   = 'noexam';
    /** A newer grade for the same exam was carried instead. */
    const OUTCOME_TAKEN    = 'taken';
    /** The destination exam already holds a grade for the student. */
    const OUTCOME_EXISTING = 'existing';
    /** The destination scheme is released and the grade was never released. */
    const OUTCOME_RELEASED = 'released';
    /** The destination exam already holds the grade, and is under the newer integrity flag now. */
    const OUTCOME_FLAGGED  = 'flagged';
    /** The destination exam already holds the grade, and its integrity flag was lifted since. */
    const OUTCOME_LIFTED   = 'lifted';

    /** What the history writes when it is known of a copy whether it is flagged. */
    private const FLAG_ACTIONS = ['integrity_flag', 'integrity_lift', 'grade_carry', 'parts_carry'];

    /**
     * Core: carry the user's scheme-displaced grades into one of the
     * supplied destination schemes.
     *
     * @param int   $userid
     * @param int[] $destschemeids  Schemes of the class the user joined; one of them receives the grades.
     * @param int   $actorid        User to credit as gradedby on inserts.
     * @param bool  $execute        false = plan only, true = insert.
     * @return \stdClass {
     *   transfers: stdClass[]  per-grade plan with src/dst exam + scores
     *   unmatched: stdClass[]  per-grade plan of what was left behind, with a reason
     *   dst_schemeid: int      scheme that received the grades (0 when nothing to do)
     *   skipped_inscheme: int  grade not displaced (user still in scheme)
     *   skipped_existing: int  destination already has a grade row, which stays
     *   skipped_unmatched: int no matching exam in the destination scheme
     *   inserted: int          scores actually written (0 when !execute)
     *   partly: stdClass[]     per-exam plan of exams whose parts go across, and the score follows from them
     * }
     */
    public static function carry_over_to_schemes(
        int $userid,
        array $destschemeids,
        int $actorid,
        bool $execute = false
    ): \stdClass {
        global $DB;

        $r = (object)[
            'transfers'         => [],
            'unmatched'         => [],
            'dst_schemeid'      => 0,
            'skipped_inscheme'  => 0,
            'skipped_existing'  => 0,
            'skipped_unmatched' => 0,
            'inserted'          => 0,
            'partly'            => [],
        ];

        if (empty($destschemeids)) {
            return $r;
        }

        // 1. All exam grades the user owns, with scheme + exam context.
        $grades = $DB->get_records_sql(
            "SELECT eg.id AS gradeid, eg.examid, eg.score, eg.timegraded,
                    eg.source, eg.flagged, eg.flaggedby, eg.timeflagged, eg.flagnote,
                    e.name AS examname, e.sortorder, e.maxscore AS srcmax,
                    s.id AS schemeid, s.state AS srcstate, s.cohortid
               FROM {local_meetinghouse_transcript_exam_grades}   eg
               JOIN {local_meetinghouse_transcript_exams}         e ON e.id = eg.examid
               JOIN {local_meetinghouse_transcript_exam_schemes}  s ON s.id = e.schemeid
              WHERE eg.userid = :uid",
            ['uid' => $userid]
        );
        $halfmarked = exam_parts::half_marked($userid);
        $grades = self::with_half_marked($grades, $halfmarked);
        if (empty($grades)) {
            return $r;
        }

        // 2. One destination scheme takes all of the student's grades, those of its own school: what
        // the person earned in another school is not this one's to read.
        $schemesof = static fn($rows) => array_values(array_unique(array_map(fn($g) => (int)$g->schemeid, $rows)));
        $destschemeids = array_values(array_unique(array_map('intval', $destschemeids)));
        sort($destschemeids);
        $destschemeid = self::pick_destination_scheme($userid, $destschemeids, $schemesof($grades));
        $r->dst_schemeid = $destschemeid;
        $destscheme = $DB->get_record('local_meetinghouse_transcript_exam_schemes', ['id' => $destschemeid], 'id, cohortid, state');
        $deststate = (string) ($destscheme->state ?? '');
        $school = school_scope::of_same_school(
            (int) ($destscheme->cohortid ?? 0),
            array_map(static fn($g) => (int)$g->cohortid, $grades)
        );
        $grades = array_filter($grades, static fn($g) => in_array((int)$g->cohortid, $school, true));
        if (!$grades) {
            return $r;
        }
        $gradeschemeids = $schemesof($grades);

        // Newest first: when the student has moved before, the copy made on
        // the last move (or a grade or a flag changed since) outranks the
        // original in the first class, so it claims the destination exam first.
        $said = self::flag_times($userid);
        $order = static fn($g) => [max((int)$g->timegraded, $said[(int)$g->examid] ?? 0), (int)$g->gradeid];
        usort($grades, static fn($a, $b) => $order($b) <=> $order($a));

        // 3. Of those schemes, which ones is the user still in (any group)?
        [$sin, $sparams] = $DB->get_in_or_equal(
            $gradeschemeids,
            SQL_PARAMS_NAMED,
            'sc'
        );
        $covered = $DB->get_records_sql(
            "SELECT DISTINCT sg.schemeid AS schemeid
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {groups_members} gm ON gm.groupid = sg.groupid
              WHERE gm.userid = :uid
                AND sg.schemeid $sin",
            array_merge(['uid' => $userid], $sparams)
        );
        $coveredset = [];
        foreach ($covered as $c) {
            $coveredset[(int)$c->schemeid] = true;
        }

        // Every exam of the schemes involved, with its position and a name
        // key folded the same way for every alphabet.
        $schemeids = array_values(array_unique(array_merge($gradeschemeids, [$destschemeid])));
        [$nin, $nparams] = $DB->get_in_or_equal($schemeids, SQL_PARAMS_NAMED, 'nm');
        $byscheme = [];
        $info = [];
        $count = [];
        foreach (
            $DB->get_records_select(
                'local_meetinghouse_transcript_exams',
                "schemeid $nin",
                $nparams,
                'schemeid ASC, sortorder ASC, id ASC',
                'id, schemeid, name, sortorder, maxscore'
            ) as $exam
        ) {
            $sid = (int)$exam->schemeid;
            $exam->key = self::name_key((string)$exam->name);
            $exam->rank = count($byscheme[$sid] ?? []) + 1;
            $byscheme[$sid][] = $exam;
            $info[(int)$exam->id] = $exam;
            $count[$sid][$exam->key] = ($count[$sid][$exam->key] ?? 0) + 1;
            $exam->occurrence = $count[$sid][$exam->key];
        }
        $destexams = $byscheme[$destschemeid] ?? [];
        $taken = [];
        $existing = self::rows_on($userid, array_map(static fn($exam) => (int)$exam->id, $destexams));

        $now = time();
        foreach ($grades as $g) {
            // Not displaced: user still in this scheme's population.
            if (isset($coveredset[(int)$g->schemeid])) {
                $r->skipped_inscheme++;
                continue;
            }
            // Avoid self-moves: source scheme is also in destination set.
            if (in_array((int)$g->schemeid, $destschemeids, true)) {
                $r->skipped_inscheme++;
                continue;
            }
            $src = $info[(int)$g->examid] ?? null;
            $srcscheme = (int)$g->schemeid;
            $plan = (object)[
                'gradeid'      => (int)$g->gradeid,
                'src_schemeid' => $srcscheme,
                'src_examid'   => (int)$g->examid,
                'src_examname' => (string)$g->examname,
                'src_sortorder' => (int)$g->sortorder,
                'src_score'    => $g->score === null ? null : (float)$g->score,
                'src_max'      => (float)$g->srcmax,
                'dst_schemeid' => $destschemeid,
                'dst_examid'   => null,
                'dst_examname' => null,
                'dst_max'      => null,
                'dst_score'    => null,
                'outcome'      => self::OUTCOME_NOEXAM,
            ];
            $free = array_values(array_filter($destexams, static fn($de) => !isset($taken[(int)$de->id])));
            // Same naming family: the two schemes share at least one name.
            $family = count(array_intersect_key($count[$srcscheme] ?? [], $count[$destschemeid] ?? [])) > 0;

            $match = null;
            // Pass 1: same position and same name.
            foreach ($src ? $free : [] as $de) {
                if ($de->rank === $src->rank && $de->key === $src->key) {
                    $match = $de;
                    break;
                }
            }
            // Pass 2: the same name, unique on both sides, wherever it sits.
            if (!$match && $src && ($count[$srcscheme][$src->key] ?? 0) === 1) {
                foreach ($free as $de) {
                    if ($de->key === $src->key && ($count[$destschemeid][$de->key] ?? 0) === 1) {
                        $match = $de;
                        break;
                    }
                }
            }
            // Pass 2b: a name both schemes repeat the same number of times,
            // matched copy for copy: the second "Progress test" is the
            // second, wherever the other exams around it sit.
            if (
                !$match && $src && ($count[$srcscheme][$src->key] ?? 0) > 1
                    && ($count[$destschemeid][$src->key] ?? 0) === $count[$srcscheme][$src->key]
            ) {
                foreach ($free as $de) {
                    if ($de->key === $src->key && $de->occurrence === $src->occurrence) {
                        $match = $de;
                        break;
                    }
                }
            }
            // Pass 3, same family: the destination knows this name but the
            // copies did not line up, so fall back to position, unless the
            // names point elsewhere: the destination exam's own name belongs
            // to an exam of the source scheme it has no spare copy for. A
            // name the destination lacks is never placed by position; with
            // a deletion on each side that would put the grade on a
            // differently numbered exam.
            if (!$match && $src && $family && isset($count[$destschemeid][$src->key])) {
                foreach ($free as $de) {
                    if ($de->rank !== $src->rank) {
                        continue;
                    }
                    if (
                        $de->key !== $src->key
                            && isset($count[$srcscheme][$de->key])
                            && ($count[$destschemeid][$de->key] ?? 0) <= $count[$srcscheme][$de->key]
                    ) {
                        continue;
                    }
                    $match = $de;
                    break;
                }
            }
            // Pass 3, no name in common: the numbering is all there is, so
            // pair on the stored sortorder, which survives a deletion where
            // the rank among remaining exams does not.
            if (!$match && $src && !$family) {
                foreach ($free as $de) {
                    if ((int)$de->sortorder === (int)$src->sortorder) {
                        $match = $de;
                        break;
                    }
                }
            }

            // A grade still in a draft scheme was never released. Carried into a
            // released scheme it would be published, locked, by the move alone.
            $unpublished = $deststate === 'released' && (string)$g->srcstate !== 'released';
            $there = $match ? $existing[(int)$match->id] ?? null : null;
            if ($unpublished && !$there) {
                $plan->outcome = self::OUTCOME_RELEASED;
                $r->skipped_unmatched++;
                $r->unmatched[] = $plan;
                if ($match && $execute) {
                    exam_parts::copy((int)$g->examid, (int)$match->id, $userid, $actorid, true);
                }
                continue;
            }
            if (!$match) {
                // A free exam of this name or position existed before a newer
                // grade claimed it: report that, not a missing exam.
                $plan->outcome = self::slot_taken($src, $destexams, $taken, $family)
                    ? self::OUTCOME_TAKEN : self::OUTCOME_NOEXAM;
                $r->skipped_unmatched++;
                $r->unmatched[] = $plan;
                continue;
            }
            $taken[(int)$match->id] = true;
            $plan->dst_examid = (int)$match->id;
            $plan->dst_examname = (string)$match->name;
            $plan->dst_max = (float)$match->maxscore;

            $asparts = self::goes_as_parts($g, $there, (int)$match->id, $userid, isset($halfmarked[(int)$g->examid]));
            if ($there) {
                $change = self::compare($g, $there, $plan, $asparts, $deststate === 'released', $said);
                if ($execute) {
                    self::bring_in_line($g, $there, $plan, $change, $asparts, $actorid);
                    if (!$there->flagged || $change->flag) {
                        exam_parts::copy((int)$g->examid, (int)$match->id, $userid, $actorid, $unpublished);
                    }
                    $r->inserted += (int)($change->score && !$asparts);
                }
                if ($change->flag) {
                    $plan->outcome = $g->flagged ? self::OUTCOME_FLAGGED : self::OUTCOME_LIFTED;
                    $r->unmatched[] = $plan;
                } else if ($asparts && !$there->flagged && !$unpublished) {
                    $r->partly[] = $plan;
                } else if ($change->score) {
                    $plan->outcome = self::OUTCOME_CARRIED;
                    $r->transfers[] = $plan;
                } else {
                    $plan->outcome = $unpublished ? self::OUTCOME_RELEASED : self::OUTCOME_EXISTING;
                    $r->skipped_existing++;
                    $r->unmatched[] = $plan;
                }
                continue;
            }
            // The parts go across, and the score follows from them in the new class. Under a flag the score goes too: it
            // is what the flag voids, and it is worked out again when the flag is lifted.
            if ($asparts && !$g->flagged) {
                $r->partly[] = $plan;
                if ($execute) {
                    if ($g->gradeid) {
                        $note = self::origin_note($plan);
                        self::log_history((int)$match->id, $userid, $destschemeid, $actorid, 'parts_carry', null, null, $note);
                    }
                    exam_parts::copy((int)$g->examid, (int)$match->id, $userid, $actorid);
                }
                continue;
            }
            if ($g->score === null) {
                $r->skipped_unmatched++;
                $r->unmatched[] = $plan;
                continue;
            }

            $score = self::rescaled($plan);
            $plan->dst_score = $score;
            $plan->outcome = self::OUTCOME_CARRIED;
            $r->transfers[] = $plan;

            if ($execute) {
                // Locked on write, like a grade typed in: only the unlock
                // capability can open the cell again.
                $rec = new \stdClass();
                $rec->examid       = (int)$match->id;
                $rec->userid       = $userid;
                $rec->score        = $score;
                $rec->gradedby     = $actorid;
                $rec->timegraded   = $now;
                $rec->locked       = 1;
                $rec->lockedat     = $now;
                $rec->source       = $asparts ? exam_scheme_engine::SOURCE_PARTS : exam_scheme_engine::SOURCE_CARRIED;
                $rec->flagged      = (int)$g->flagged;
                $rec->flaggedby    = $g->flaggedby;
                $rec->timeflagged  = $g->timeflagged;
                $rec->flagnote     = $g->flagnote;
                $rec->timecreated  = $now;
                $rec->timemodified = $now;
                try {
                    exam_scheme_engine::together(static function () use ($DB, $rec, $g, $plan, $actorid): void {
                        $newid = (int)$DB->insert_record('local_meetinghouse_transcript_exam_grades', $rec);
                        self::log_carry($plan, $rec->userid, $actorid, null);
                        if ((int)$g->flagged === 1) {
                            self::log_flag($g, $plan, $rec->userid, $actorid, $rec->score);
                            exam_integrity::copy_evidence((int)$g->gradeid, $newid);
                        }
                    });
                } catch (\dml_write_exception $e) {
                    // Somebody typed a score there since it was read, and the other students still have to be moved.
                    if (!self::rows_on($userid, [(int)$match->id])) {
                        throw $e;
                    }
                    array_pop($r->transfers);
                    $plan->dst_score = null;
                    $plan->outcome = self::OUTCOME_EXISTING;
                    $r->skipped_existing++;
                    $r->unmatched[] = $plan;
                    continue;
                }
                exam_parts::copy((int)$g->examid, (int)$match->id, $userid, $actorid);
                $r->inserted++;
            }
        }

        return $r;
    }

    /**
     * Does an exam go across as the marks on its parts, from which the new class works out the score?
     *
     * So that a part that is still missing can be marked there, a flag on a part lifted, and a newer mark that is there
     * already counts. A half-marked exam whose score students have seen goes across as it is.
     *
     * @param \stdClass $g The grade, with a null score when there are only marks on some parts
     * @param \stdClass|null $there The student's row on the other exam
     * @param int $toexamid
     * @param int $userid
     * @param bool $half Are some parts without a mark?
     * @return bool
     */
    private static function goes_as_parts(\stdClass $g, ?\stdClass $there, int $toexamid, int $userid, bool $half): bool {
        if ($g->score !== null && $g->source !== exam_scheme_engine::SOURCE_PARTS) {
            return false;
        }
        $fromexamid = (int)$g->examid;
        if ($g->score === null || ($there && $there->source === exam_scheme_engine::SOURCE_PARTS)) {
            return exam_parts::fits($fromexamid, $toexamid, $userid);
        }
        return $half ? (string)$g->srcstate !== 'released' && exam_parts::fits($fromexamid, $toexamid, $userid)
            : (exam_parts::has_marks($fromexamid, $userid, true) || exam_parts::has_marks($toexamid, $userid))
                && exam_parts::fits($fromexamid, $toexamid, $userid, true);
    }

    /**
     * What of a grade is newer than the row the student already has on the other exam.
     *
     * @param \stdClass $g
     * @param \stdClass $there
     * @param \stdClass $plan
     * @param bool $asparts
     * @param bool $released Is the other scheme released?
     * @param int[] $said From flag_times()
     * @return \stdClass {flag: the flag or its lifting comes across, score: the score does}
     */
    private static function compare(
        \stdClass $g,
        \stdClass $there,
        \stdClass $plan,
        bool $asparts,
        bool $released,
        array $said
    ): \stdClass {
        $when = static fn($row) => max((int)$row->timeflagged, $said[(int)$row->examid] ?? 0);
        $flag = $g->gradeid && $when($g) >= $when($there) && ((int)$g->flagged !== (int)$there->flagged
            || ((int)$g->flagged === 1 && (int)$g->timeflagged !== (int)$there->timeflagged));
        $score = $g->score !== null && !$released && ($flag || !$there->flagged) && (int)$g->timegraded >= (int)$there->timegraded;
        if ($score) {
            $computed = $there->source === exam_scheme_engine::SOURCE_PARTS;
            $same = self::same_result(
                (float)$g->score,
                (float)$g->srcmax,
                (float)$there->score,
                $plan->dst_max,
                $g->source === exam_scheme_engine::SOURCE_CARRIED
            );
            // Two computed scores: the marks are compared one by one and the score follows, unless a flag holds it still.
            $score = $asparts && $computed ? !$same && (int)$g->flagged === 1 : !$same || $asparts;
        }
        return (object)['flag' => $flag, 'score' => $score];
    }

    /**
     * Write what compare() found newer into the row the student already has.
     *
     * @param \stdClass $g
     * @param \stdClass $there
     * @param \stdClass $plan
     * @param \stdClass $change From compare()
     * @param bool $asparts
     * @param int $actorid
     */
    private static function bring_in_line(
        \stdClass $g,
        \stdClass $there,
        \stdClass $plan,
        \stdClass $change,
        bool $asparts,
        int $actorid
    ): void {
        if (!$change->flag && !$change->score) {
            return;
        }
        $now = time();
        $rec = (object)['id' => $there->id, 'timemodified' => $now];
        if ($change->score) {
            $plan->dst_score = $rec->score = self::rescaled($plan);
            $rec->source = $asparts ? exam_scheme_engine::SOURCE_PARTS : exam_scheme_engine::SOURCE_CARRIED;
            $rec->gradedby = $actorid;
            $rec->timegraded = $now;
            $rec->locked = 1;
            $rec->lockedat = $now;
        }
        if ($change->flag) {
            foreach (['flagged', 'flaggedby', 'timeflagged', 'flagnote'] as $field) {
                $rec->$field = $g->$field;
            }
        }
        exam_scheme_engine::together(static function () use ($rec, $g, $there, $plan, $change, $actorid): void {
            global $DB;
            $DB->update_record('local_meetinghouse_transcript_exam_grades', $rec);
            if ($change->score) {
                self::log_carry($plan, (int)$there->userid, $actorid, (float)$there->score);
            }
            if ($change->flag) {
                self::log_flag($g, $plan, (int)$there->userid, $actorid, (float)($rec->score ?? $there->score));
                exam_integrity::copy_evidence((int)$g->gradeid, (int)$there->id);
            }
        });
    }

    /**
     * A student's rows on some exams.
     *
     * @param int $userid
     * @param int[] $examids
     * @return \stdClass[] exam id => row
     */
    private static function rows_on(int $userid, array $examids): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($examids, SQL_PARAMS_NAMED, 'ex', true, 0);
        return $DB->get_records_select(
            'local_meetinghouse_transcript_exam_grades',
            "userid = :uid AND examid $insql",
            $params + ['uid' => $userid],
            '',
            'examid, id, userid, score, source, timegraded, flagged, flaggedby, timeflagged, flagnote'
        );
    }

    /**
     * When it was last said of each of a student's exams whether it is flagged: by a flag, by lifting it, or by a copy,
     * which has the flag as it was then.
     *
     * @param int $userid
     * @return int[] exam id => time
     */
    private static function flag_times(int $userid): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal(self::FLAG_ACTIONS, SQL_PARAMS_NAMED, 'ac');
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT examid, MAX(timechanged) AS latest
               FROM {local_meetinghouse_transcript_exam_grade_history}
              WHERE userid = :uid AND examid IS NOT NULL AND action $insql
           GROUP BY examid",
            $params + ['uid' => $userid]
        ));
    }

    /**
     * Are two scores the same result, each out of its own maximum?
     *
     * A copy of a copy can be off by what each maximum on its way rounded, and must not replace the score it came from.
     *
     * @param float $score
     * @param float $max
     * @param float $other
     * @param float $othermax
     * @param bool $copied Is the first a copy from an earlier class?
     * @return bool
     */
    public static function same_result(float $score, float $max, float $other, float $othermax, bool $copied): bool {
        if ($max <= 0 || $othermax <= 0) {
            return abs($score - $other) < 0.005;
        }
        $rounding = $copied || abs($max - $othermax) > 0.001 ? 0.0051 / $max + 0.0051 / $othermax : 0.004 / $max;
        return abs($score / $max - $other / $othermax) < $rounding + ($copied ? 0.001 : 0.0);
    }

    /**
     * The score of a plan on the new exam's maximum.
     *
     * @param \stdClass $plan
     * @return float
     */
    private static function rescaled(\stdClass $plan): float {
        return $plan->src_max > 0 && abs($plan->dst_max - $plan->src_max) > 0.001
            ? round($plan->src_score * ($plan->dst_max / $plan->src_max), 2) : $plan->src_score;
    }

    /**
     * Add the exams a student has only some parts of, which have no score yet, to the scores to carry.
     *
     * @param array $grades Scores
     * @param int[] $halfmarked From exam_parts::half_marked()
     * @return array The same with a row without a score for each such exam
     */
    private static function with_half_marked(array $grades, array $halfmarked): array {
        global $DB;

        $without = array_diff_key($halfmarked, array_flip(array_map(static fn($g) => (int)$g->examid, $grades)));
        if (!$without) {
            return $grades;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($without));
        $exams = $DB->get_records_sql(
            "SELECT e.id AS examid, e.name AS examname, e.sortorder, e.maxscore AS srcmax,
                    s.id AS schemeid, s.state AS srcstate, s.cohortid
               FROM {local_meetinghouse_transcript_exams} e
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              WHERE e.id $insql",
            $params
        );
        foreach ($exams as $exam) {
            $exam->gradeid = 0;
            $exam->score = null;
            $exam->source = exam_scheme_engine::SOURCE_PARTS;
            $exam->flagged = 0;
            $exam->timeflagged = null;
            $exam->timegraded = $without[(int)$exam->examid];
            $grades[] = $exam;
        }
        return $grades;
    }

    /**
     * Name key: case, leading zeros and runs of whitespace fold, so
     * "Exam 03", "exam 3" and "Exam  3" are one name.
     *
     * @param string $name
     * @return string
     */
    public static function name_key(string $name): string {
        $key = \core_text::strtolower(trim($name));
        $key = preg_replace('/\s+/u', ' ', $key);
        return preg_replace_callback('/\d+/', static fn($m) => (string)(int)$m[0], $key);
    }

    /**
     * The scheme that receives the grades when the class serves several
     * cohorts: the student's own. When the student belongs to more than
     * one of those cohorts, the one joined last is the current one; the
     * cohorts of the schemes the grades come from are never chosen over
     * another the student holds. Without any membership the first scheme
     * by id is used, as before.
     *
     * @param int   $userid
     * @param int[] $destschemeids  Sorted, unique.
     * @param int[] $gradeschemeids Schemes the student's grades belong to.
     */
    private static function pick_destination_scheme(
        int $userid,
        array $destschemeids,
        array $gradeschemeids
    ): int {
        global $DB;
        [$dsin, $dsparams] = $DB->get_in_or_equal($destschemeids, SQL_PARAMS_NAMED, 'ds');
        $own = $DB->get_records_sql(
            "SELECT s.id, s.cohortid, cm.timeadded
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {cohort_members} cm ON cm.cohortid = s.cohortid
              WHERE cm.userid = :uid AND s.id $dsin
           ORDER BY cm.timeadded DESC, s.id DESC",
            ['uid' => $userid] + $dsparams
        );
        if (!$own) {
            return (int)reset($destschemeids);
        }
        if (count($own) > 1 && $gradeschemeids) {
            [$gin, $gparams] = $DB->get_in_or_equal($gradeschemeids, SQL_PARAMS_NAMED, 'gs');
            $sourcecohorts = $DB->get_fieldset_select(
                'local_meetinghouse_transcript_exam_schemes',
                'cohortid',
                "id $gin",
                $gparams
            );
            $others = array_filter($own, static fn($o) => !in_array(
                (int)$o->cohortid,
                array_map('intval', $sourcecohorts),
                true
            ));
            if ($others) {
                $own = $others;
            }
        }
        return (int)reset($own)->id;
    }

    /**
     * Would this source exam have found a destination exam had none been
     * taken yet? Decides between "no exam" and "a newer grade got there
     * first" when a grade is left behind.
     *
     * @param \stdClass|null $src
     * @param array $destexams
     * @param array $taken
     * @param bool $family
     * @return bool
     */
    private static function slot_taken(?\stdClass $src, array $destexams, array $taken, bool $family): bool {
        if (!$src) {
            return false;
        }
        foreach ($destexams as $de) {
            if (!isset($taken[(int)$de->id])) {
                continue;
            }
            if ($de->key === $src->key) {
                return true;
            }
            if ($family && $de->rank === $src->rank) {
                return true;
            }
            if (!$family && (int)$de->sortorder === (int)$src->sortorder) {
                return true;
            }
        }
        return false;
    }

    /**
     * Where a plan's grade comes from, for the history.
     *
     * @param \stdClass $plan
     * @return string
     */
    private static function origin_note(\stdClass $plan): string {
        return 'carried from exam ' . $plan->src_examid . ' (' . $plan->src_examname . ', scheme ' . $plan->src_schemeid
            . '), score ' . $plan->src_score . '/' . $plan->src_max;
    }

    /**
     * The history's line for a carried score.
     *
     * @param \stdClass $plan
     * @param int $userid
     * @param int $actorid
     * @param float|null $old The score it was written over
     */
    private static function log_carry(\stdClass $plan, int $userid, int $actorid, ?float $old): void {
        self::log_history(
            $plan->dst_examid,
            $userid,
            $plan->dst_schemeid,
            $actorid,
            'grade_carry',
            $old,
            $plan->dst_score,
            self::origin_note($plan)
        );
    }

    /**
     * The history's line for a flag, or the lifting of one, that came along.
     *
     * @param \stdClass $g
     * @param \stdClass $plan
     * @param int $userid
     * @param int $actorid
     * @param float $score The score on the new exam
     */
    private static function log_flag(\stdClass $g, \stdClass $plan, int $userid, int $actorid, float $score): void {
        $on = (int)$g->flagged === 1;
        self::log_history(
            $plan->dst_examid,
            $userid,
            $plan->dst_schemeid,
            $actorid,
            $on ? 'integrity_flag' : 'integrity_lift',
            $on ? $score : 0.0,
            $on ? 0.0 : $score,
            $on ? (string)$g->flagnote : self::lift_note((int)$g->examid, $userid, $plan)
        );
    }

    /**
     * Why a flag was lifted in the class the student comes from.
     *
     * @param int $examid
     * @param int $userid
     * @param \stdClass $plan
     * @return string
     */
    private static function lift_note(int $examid, int $userid, \stdClass $plan): string {
        global $DB;
        $rows = $DB->get_records(
            'local_meetinghouse_transcript_exam_grade_history',
            ['examid' => $examid, 'userid' => $userid, 'action' => 'integrity_lift'],
            'id DESC',
            'id, note',
            0,
            1
        );
        return $rows ? (string)reset($rows)->note : self::origin_note($plan);
    }

    /**
     * Carried grades appear in the exam grade audit trail next to the
     * entered ones, and a flag that came along as a flag of its own. Never
     * blocks the carry itself.
     *
     * @param int $examid
     * @param int $userid
     * @param int $schemeid
     * @param int $actorid
     * @param string $action
     * @param float|null $old
     * @param float|null $new
     * @param string $note
     */
    private static function log_history(
        int $examid,
        int $userid,
        int $schemeid,
        int $actorid,
        string $action,
        ?float $old,
        ?float $new,
        string $note
    ): void {
        global $DB;
        try {
            $DB->insert_record('local_meetinghouse_transcript_exam_grade_history', (object)[
                'examid'      => $examid,
                'userid'      => $userid,
                'schemeid'    => $schemeid,
                'action'      => $action,
                'oldscore'    => $old,
                'newscore'    => $new,
                'changedby'   => $actorid,
                'note'        => $note,
                'timechanged' => time(),
            ]);
        } catch (\Throwable $e) {
            debugging('grade_transfer_engine: audit log write failed: '
                . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Write the record a user can reopen: one row per source grade, carried
     * or left behind, under a batch shared by one Move or Promote submit.
     *
     * @param \stdClass $r           Result of carry_over_to_schemes().
     * @param int       $userid      Student.
     * @param string    $action      'move' or 'promote'.
     * @param int|null  $fromgroupid Group the student left.
     * @param int       $togroupid   Group the student joined.
     * @param string    $batch       Batch token shared by the whole submit.
     * @param int       $actorid     Who moved the student.
     */
    public static function record(
        \stdClass $r,
        int $userid,
        string $action,
        ?int $fromgroupid,
        int $togroupid,
        string $batch,
        int $actorid
    ): void {
        global $DB;
        $now = time();
        foreach (array_merge($r->transfers, $r->unmatched) as $p) {
            if ($p->src_score === null) {
                // Marks on parts only: the exam gradebook keeps their history.
                continue;
            }
            $DB->insert_record('local_meetinghouse_transcript_grade_carry', (object)[
                'batch'       => $batch,
                'action'      => $action,
                'userid'      => $userid,
                'fromgroupid' => $fromgroupid,
                'togroupid'   => $togroupid,
                'srcschemeid' => $p->src_schemeid,
                'srcexamid'   => $p->src_examid,
                'srcexamname' => \core_text::substr($p->src_examname, 0, 255),
                'srcscore'    => $p->src_score,
                'srcmax'      => $p->src_max,
                'dstschemeid' => $p->dst_schemeid,
                'dstexamid'   => $p->dst_examid,
                'dstexamname' => $p->dst_examname === null ? null : \core_text::substr($p->dst_examname, 0, 255),
                'dstscore'    => $p->dst_score,
                'outcome'     => $p->outcome,
                'carriedby'   => $actorid,
                'timecarried' => $now,
            ]);
        }
    }

    /**
     * A fresh batch token for one Move or Promote submit.
     */
    public static function new_batch(): string {
        return random_string(24);
    }

    /**
     * The notice text for grades left behind in one submit, student by
     * student and exam by exam, with the reason, and for integrity flags that
     * changed on a grade the student already had there, followed by a link to
     * the record. Empty string when every grade was carried.
     *
     * Older copies superseded by a newer grade for the same exam
     * (OUTCOME_TAKEN) are not "left behind": the newer grade went across,
     * so nothing is missing and nothing needs entering by hand. They stay
     * out of this notice and appear only on the record page.
     *
     * The block is wrapped in its own div so it starts on a new line after
     * the success sentence it follows in the redirect notice.
     *
     * @param array  $leftbehind [userid => stdClass[] unmatched plans]
     * @param string $batch
     */
    public static function left_behind_notice(array $leftbehind, string $batch): string {
        global $DB;
        $lists = ['carry_flags' => [], 'carry_left_behind' => []];
        foreach ($leftbehind as $userid => $plans) {
            $plans = array_filter($plans, fn($p) => $p->outcome !== self::OUTCOME_TAKEN);
            if (!$plans) {
                continue;
            }
            $user = $DB->get_record('user', ['id' => $userid]);
            $name = $user ? fullname($user) : get_string('unknownuser');
            $exams = [];
            foreach ($plans as $p) {
                $list = in_array($p->outcome, [self::OUTCOME_FLAGGED, self::OUTCOME_LIFTED], true)
                    ? 'carry_flags' : 'carry_left_behind';
                $exams[$list][] = get_string('carry_left_item', 'local_meetinghouse_transcript', (object)[
                    'exam'   => format_string($p->src_examname),
                    'score'  => $p->src_score === null
                        ? get_string('carry_left_parts', 'local_meetinghouse_transcript')
                        : self::fmt($p->src_score) . '/' . self::fmt($p->src_max),
                    'reason' => get_string('carry_reason_' . $p->outcome, 'local_meetinghouse_transcript'),
                ]);
            }
            foreach ($exams as $list => $items) {
                $lists[$list][] = \html_writer::tag('li', s($name) . ': ' . implode('; ', $items));
            }
        }
        $lists = array_filter($lists);
        if (!$lists) {
            return '';
        }
        $text = '';
        foreach ($lists as $key => $items) {
            $text .= get_string($key, 'local_meetinghouse_transcript') . \html_writer::tag('ul', implode('', $items));
        }
        $url = new \moodle_url('/local/meetinghouse_transcript/carry_log.php', ['batch' => $batch]);
        return \html_writer::div(
            $text . \html_writer::link($url, get_string('carry_record_link', 'local_meetinghouse_transcript')),
            'mt-2'
        );
    }

    /**
     * Score without trailing zeros: 83 and 83.5, not 83.00.
     *
     * @param float|string|null $score
     * @return string
     */
    public static function fmt($score): string {
        if ($score === null) {
            return '';
        }
        return rtrim(rtrim(number_format((float)$score, 2, '.', ''), '0'), '.');
    }

    /**
     * Convenience: carry into a scheme attached to a single destination
     * group. Used by the Promote action after step 3.
     *
     * @param int $userid
     * @param int $destgroupid
     * @param int $actorid
     * @param bool $execute
     * @return \stdClass
     */
    public static function carry_over_for_dest_group(
        int $userid,
        int $destgroupid,
        int $actorid,
        bool $execute = false
    ): \stdClass {
        global $DB;
        $schemeids = $DB->get_fieldset_sql(
            "SELECT DISTINCT sg.schemeid
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
              WHERE sg.groupid = :gid",
            ['gid' => $destgroupid]
        );
        return self::carry_over_to_schemes(
            $userid,
            array_map('intval', $schemeids),
            $actorid,
            $execute
        );
    }

    /**
     * Convenience: carry into whichever schemes the user is currently in
     * (via any of their group memberships). Used by the CLI cleanup tool
     * when the move has already happened and there's no single explicit
     * destination.
     *
     * @param int $userid
     * @param int $actorid
     * @param bool $execute
     * @return \stdClass
     */
    public static function carry_over_to_current_schemes(
        int $userid,
        int $actorid,
        bool $execute = false
    ): \stdClass {
        global $DB;
        $schemeids = $DB->get_fieldset_sql(
            "SELECT DISTINCT sg.schemeid
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {groups_members} gm ON gm.groupid = sg.groupid
              WHERE gm.userid = :uid",
            ['uid' => $userid]
        );
        return self::carry_over_to_schemes(
            $userid,
            array_map('intval', $schemeids),
            $actorid,
            $execute
        );
    }
}
