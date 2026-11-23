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
 * differ.
 *
 * Carried rows are written locked, like an entered grade, so a later
 * entry or sync cannot overwrite them without the unlock capability. The
 * engine never overwrites an existing grade row (uq_exam_user would
 * block it anyway) and never modifies the source row.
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
     *   skipped_existing: int  destination already has a grade row
     *   skipped_unmatched: int no matching exam in the destination scheme
     *   inserted: int          rows actually inserted (0 when !execute)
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
        ];

        if (empty($destschemeids)) {
            return $r;
        }

        // 1. All exam grades the user owns, with scheme + exam context.
        // Newest first: when the student has moved before, the copy made on
        // the last move (or a grade changed since) outranks the original in
        // the first class, so it claims the destination exam first.
        $grades = $DB->get_records_sql(
            "SELECT eg.id AS gradeid, eg.examid, eg.score, eg.timegraded,
                    e.name AS examname, e.sortorder, e.maxscore AS srcmax,
                    s.id AS schemeid, s.state AS srcstate
               FROM {local_meetinghouse_transcript_exam_grades}   eg
               JOIN {local_meetinghouse_transcript_exams}         e ON e.id = eg.examid
               JOIN {local_meetinghouse_transcript_exam_schemes}  s ON s.id = e.schemeid
              WHERE eg.userid = :uid
           ORDER BY eg.timegraded DESC, eg.id DESC",
            ['uid' => $userid]
        );
        if (empty($grades)) {
            return $r;
        }

        // 2. Of those schemes, which ones is the user still in (any group)?
        $gradeschemeids = array_values(array_unique(array_map(
            fn($g) => (int)$g->schemeid,
            $grades
        )));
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

        // 3. One destination scheme takes all of the student's grades.
        $destschemeids = array_values(array_unique(array_map('intval', $destschemeids)));
        sort($destschemeids);
        $destschemeid = self::pick_destination_scheme($userid, $destschemeids, $gradeschemeids);
        $r->dst_schemeid = $destschemeid;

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
        $deststate = (string) $DB->get_field('local_meetinghouse_transcript_exam_schemes', 'state', ['id' => $destschemeid]);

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
                'src_score'    => (float)$g->score,
                'src_max'      => (float)$g->srcmax,
                'dst_schemeid' => $destschemeid,
                'dst_examid'   => null,
                'dst_examname' => null,
                'dst_max'      => null,
                'dst_score'    => null,
                'outcome'      => self::OUTCOME_NOEXAM,
            ];
            // A grade still in a draft scheme was never released. Carried into a
            // released scheme it would be published, locked, by the move alone.
            if ($deststate === 'released' && (string)$g->srcstate !== 'released') {
                $plan->outcome = self::OUTCOME_RELEASED;
                $r->skipped_unmatched++;
                $r->unmatched[] = $plan;
                continue;
            }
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

            if (
                $DB->record_exists(
                    'local_meetinghouse_transcript_exam_grades',
                    ['examid' => (int)$match->id, 'userid' => $userid]
                )
            ) {
                $plan->outcome = self::OUTCOME_EXISTING;
                $r->skipped_existing++;
                $r->unmatched[] = $plan;
                continue;
            }

            $score = (float)$g->score;
            $srcmax = (float)$g->srcmax;
            $dstmax = (float)$match->maxscore;
            if ($srcmax > 0 && abs($dstmax - $srcmax) > 0.001) {
                $score = round($score * ($dstmax / $srcmax), 2);
            }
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
                $rec->timecreated  = $now;
                $rec->timemodified = $now;
                $DB->insert_record('local_meetinghouse_transcript_exam_grades', $rec);
                $r->inserted++;
                self::log_history(
                    (int)$match->id,
                    $userid,
                    $destschemeid,
                    $actorid,
                    $score,
                    'carried from exam ' . (int)$g->examid . ' (' . $plan->src_examname
                    . ', scheme ' . $srcscheme . '), score ' . $plan->src_score . '/' . $srcmax
                );
            }
        }

        return $r;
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
     * Carried grades appear in the exam grade audit trail next to the
     * entered ones. Never blocks the carry itself.
     *
     * @param int $examid
     * @param int $userid
     * @param int $schemeid
     * @param int $actorid
     * @param float $score
     * @param string $note
     */
    private static function log_history(
        int $examid,
        int $userid,
        int $schemeid,
        int $actorid,
        float $score,
        string $note
    ): void {
        global $DB;
        try {
            $DB->insert_record('local_meetinghouse_transcript_exam_grade_history', (object)[
                'examid'      => $examid,
                'userid'      => $userid,
                'schemeid'    => $schemeid,
                'action'      => 'grade_carry',
                'oldscore'    => null,
                'newscore'    => $score,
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
     * student and exam by exam, with the reason, followed by a link to the
     * record. Empty string when every grade was carried.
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
        $items = [];
        foreach ($leftbehind as $userid => $plans) {
            $plans = array_filter($plans, fn($p) => $p->outcome !== self::OUTCOME_TAKEN);
            if (!$plans) {
                continue;
            }
            $user = $DB->get_record('user', ['id' => $userid]);
            $name = $user ? fullname($user) : get_string('unknownuser');
            $exams = [];
            foreach ($plans as $p) {
                $exams[] = get_string('carry_left_item', 'local_meetinghouse_transcript', (object)[
                    'exam'   => format_string($p->src_examname),
                    'score'  => self::fmt($p->src_score) . '/' . self::fmt($p->src_max),
                    'reason' => get_string('carry_reason_' . $p->outcome, 'local_meetinghouse_transcript'),
                ]);
            }
            $items[] = \html_writer::tag('li', s($name) . ': ' . implode('; ', $exams));
        }
        if (!$items) {
            return '';
        }
        $url = new \moodle_url('/local/meetinghouse_transcript/carry_log.php', ['batch' => $batch]);
        return \html_writer::div(
            get_string('carry_left_behind', 'local_meetinghouse_transcript')
            . \html_writer::tag('ul', implode('', $items))
            . \html_writer::link($url, get_string('carry_record_link', 'local_meetinghouse_transcript')),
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
