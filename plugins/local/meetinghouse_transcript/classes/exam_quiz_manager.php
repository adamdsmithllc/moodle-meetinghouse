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
 * Exam quiz manager.
 *
 * Binds exam sittings to the quizzes that deliver them, and writes the
 * settings for those quizzes in bulk. The two halves meet at
 * local_meetinghouse_transcript_exam_sittings.cmid.
 *
 * The quiz map half answers "which quiz is exam 2, component EXAM, in
 * this course" once, for every cohort that will ever sit it. Bindings are
 * keyed on course, scheme exam number, part and component, none of which
 * belong to one cohort, so a new cohort's generated schedule picks up its
 * quizzes with no further work.
 *
 * The settings half takes the bound sittings and writes the open time,
 * close time, time limit and password onto the quiz itself, plus the
 * group access restriction on the course module. Several classes sitting
 * one exam share one quiz, and so share one window and one password.
 *
 * The settings go on the quiz rather than into group overrides. An
 * override leaves the quiz's own dates in place, and those are what
 * teachers and the course page show, so a quiz shut to make its overrides
 * stick reads as closed to everyone who looks at it. Moodle also applies a
 * group override only through a group of the quiz's own course, which a
 * class sitting a paper filed in another course never has. The cost is
 * one window per quiz: two classes sitting one paper at different times
 * cannot both be served, and the settings page refuses rather than
 * choosing between them.
 *
 * Authority is local/meetinghouse_transcript:manageexamsettings at system
 * level. The plugin performs the write itself rather than deferring to
 * course level quiz capabilities, because the people who run the exam
 * calendar hold a system role and not a role in every course. Every write
 * is recorded in local_meetinghouse_transcript_exam_applylog against the user who asked.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * Quiz map and bulk quiz settings for exam sittings.
 */
class exam_quiz_manager {
    /** Minutes the quiz opens before the scheduled start: long enough for
     *  a room to be seated and logged in. */
    public const DEFAULT_OPEN_LEAD = 10;

    /** Minutes the quiz stays open past the scheduled finish. Covers a late
     *  start without extending anyone's working time, since the time limit
     *  is what bounds the attempt. */
    public const DEFAULT_CLOSE_LAG = 15;

    /** A quiz window opening within this many seconds of a sitting's start
     *  belongs to that sitting; further out it is another round's. */
    public const CONFIGURED_SPAN = 12 * HOURSECS;

    // Quiz map.

    /**
     * Is this sitting one that a quiz delivers?
     *
     * @param stdClass $sitting
     * @return bool
     */
    public static function needs_quiz(stdClass $sitting): bool {
        return ($sitting->mode ?? '') === exam_schedule_engine::MODE_COMPUTER;
    }

    /**
     * May a student see their review of this quiz yet? A quiz bound to a
     * paper of a scheme the student sits under waits for that scheme's
     * release; a quiz bound to no scheme of theirs is not gated.
     *
     * @param int $quizid
     * @param int $userid
     * @return bool
     */
    public static function released_to_student(int $quizid, int $userid): bool {
        global $DB;
        $cm = get_coursemodule_from_instance('quiz', $quizid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return true;
        }
        $schemes = $DB->get_records_sql(
            "SELECT DISTINCT s.id, s.state
               FROM {local_meetinghouse_transcript_exam_quizmap} qm
               JOIN {groups} g ON g.courseid = qm.courseid
               JOIN {groups_members} gm ON gm.groupid = g.id AND gm.userid = :uid
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = g.id
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
              WHERE qm.cmid = :cmid AND qm.active = 1",
            ['uid' => $userid, 'cmid' => (int)$cm->id]
        );
        if (!$schemes) {
            return true;
        }
        foreach ($schemes as $scheme) {
            if ($scheme->state === 'released') {
                return true;
            }
        }
        return false;
    }

    /**
     * Which course a class sits in.
     *
     * @param int $groupid
     * @return int|null
     */
    public static function course_for_group(int $groupid): ?int {
        global $DB;
        $courseid = $DB->get_field('groups', 'courseid', ['id' => $groupid]);
        return $courseid ? (int)$courseid : null;
    }

    /**
     * 1-based position of an exam in its scheme, which is the number the
     * program schedule and the quiz names use for it.
     *
     * @param int $examid
     * @return int|null
     */
    public static function exam_number(int $examid): ?int {
        global $DB;

        static $cache = [];
        if (!array_key_exists($examid, $cache)) {
            $cache[$examid] = null;
            $schemeid = $DB->get_field('local_meetinghouse_transcript_exams', 'schemeid', ['id' => $examid]);
            if ($schemeid) {
                foreach (exam_scheme_engine::get_exams((int)$schemeid) as $i => $exam) {
                    if ((int)$exam->id === $examid) {
                        $cache[$examid] = $i + 1;
                        break;
                    }
                }
            }
        }
        return $cache[$examid];
    }

    /**
     * Scheme and name of an exam.
     *
     * @param int $examid
     * @return stdClass|null {id, schemeid, name}
     */
    public static function exam_record(int $examid): ?stdClass {
        global $DB;

        static $cache = [];
        if (!array_key_exists($examid, $cache)) {
            $cache[$examid] = $DB->get_record(
                'local_meetinghouse_transcript_exams',
                ['id' => $examid],
                'id, schemeid, name'
            ) ?: null;
        }
        return $cache[$examid];
    }

    /**
     * Map key of one paper.
     *
     * @param int    $examnumber
     * @param string $part
     * @param string $component
     * @return string
     */
    public static function slot_key(int $examnumber, string $part, string $component): string {
        return $examnumber . '|' . strtolower($part) . '|' . strtoupper($component);
    }

    /**
     * The binding of one paper in a course.
     *
     * @param int    $courseid
     * @param int    $examnumber
     * @param string $part
     * @param string $component
     * @return stdClass|null {id, cmid, examsnapshot}
     */
    public static function lookup(int $courseid, int $examnumber, string $part, string $component): ?stdClass {
        global $DB;
        // Joined to the course's own quiz modules, so a row saved before
        // bindings were confined to the course is never handed to the
        // settings page.
        $sql = "SELECT qm.id, qm.cmid, qm.examsnapshot
                  FROM {local_meetinghouse_transcript_exam_quizmap} qm
                  JOIN {course_modules} cm ON cm.id = qm.cmid AND cm.course = qm.courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                 WHERE qm.courseid = :courseid AND qm.examnumber = :examnumber
                       AND qm.part = :part AND qm.component = :component
                       AND qm.active = 1 AND cm.deletioninprogress = 0";
        $binding = $DB->get_record_sql($sql, [
            'courseid'   => $courseid,
            'examnumber' => $examnumber,
            'part'       => strtolower($part),
            'component'  => strtoupper($component),
        ]);
        return $binding ?: null;
    }

    /**
     * What a binding records about the exams it was chosen for.
     *
     * Each scheme's exam at the number, by id, plus the names they carried,
     * so a cohort added later with a copy of the scheme is recognized by
     * name.
     *
     * @param stdClass $slot From slots_in_course()
     * @return string JSON
     */
    public static function exam_snapshot(stdClass $slot): string {
        $exams = [];
        foreach ($slot->exams as $schemeid => $exam) {
            $exams[(string)$schemeid] = (int)$exam->examid;
        }
        ksort($exams);
        // Names are array keys upstream, so a name like "2" arrives as an int.
        return json_encode(['exams' => $exams, 'names' => array_map('strval', array_values($slot->examnames))]);
    }

    /**
     * Fingerprint of the exams at a paper's number, posted back with the
     * quiz map so a save can tell the exams changed after the page was drawn.
     *
     * @param stdClass $slot From slots_in_course()
     * @return string
     */
    public static function slot_signature(stdClass $slot): string {
        return sha1(self::exam_snapshot($slot));
    }

    /**
     * A scheme's exams in their numbered order.
     *
     * @param int $schemeid
     * @return stdClass[]|null {id, name, sortorder}; null when the scheme no longer exists
     */
    private static function scheme_exams(int $schemeid): ?array {
        global $DB;

        static $cache = [];
        if (!array_key_exists($schemeid, $cache)) {
            $cache[$schemeid] = null;
            if ($DB->record_exists('local_meetinghouse_transcript_exam_schemes', ['id' => $schemeid])) {
                $cache[$schemeid] = array_map(static fn($exam) => (object)[
                    'id'        => (int)$exam->id,
                    'name'      => (string)$exam->name,
                    'sortorder' => (int)$exam->sortorder,
                ], array_values(exam_scheme_engine::get_exams($schemeid)));
            }
        }
        return $cache[$schemeid];
    }

    /**
     * Does an exam sit after a gap left by a deleted exam?
     *
     * Exams are only ever added at the end of a scheme, numbered from one,
     * and a deletion leaves a gap in the sort order, so an exam whose
     * position differs from its sort order sits after a deleted one. Its
     * number may then differ from the one quiz names were written for, so
     * names are not trusted for it. Sort order values are never rewritten,
     * so the gap stays in the scheme and this cannot be lost by unbinding
     * a paper.
     *
     * @param int $schemeid
     * @param int $examid
     * @return bool True also when the exam is gone
     */
    public static function exam_shifted(int $schemeid, int $examid): bool {
        foreach (self::scheme_exams($schemeid) ?? [] as $index => $exam) {
            if ($exam->id === $examid) {
                return $exam->sortorder !== $index + 1;
            }
        }
        return true;
    }

    /**
     * Was this binding chosen for a different exam than the one a scheme
     * now has at the number?
     *
     * The map is keyed on the exam's position, so an exam inserted, deleted
     * or moved in a scheme puts another exam at the number. A scheme the
     * binding knows is judged by exam id. A scheme it does not know yet, a
     * cohort added later with a copy of the scheme, is judged by name, which
     * is not trusted for an exam after a deleted one, nor when a known
     * scheme has another exam of that name at the number: the name would
     * then point at two papers. A binding saved before snapshots were kept
     * is trusted.
     *
     * @param stdClass $binding Carrying examsnapshot
     * @param int      $schemeid
     * @param int      $examid
     * @param string   $examname
     * @param int      $examnumber The number the binding is for
     * @return bool
     */
    public static function binding_stale_for(
        stdClass $binding,
        int $schemeid,
        int $examid,
        string $examname,
        int $examnumber
    ): bool {
        $snapshot = json_decode((string)($binding->examsnapshot ?? ''), true);
        if (!is_array($snapshot)) {
            return false;
        }
        $exams = is_array($snapshot['exams'] ?? null) ? $snapshot['exams'] : [];
        if (isset($exams[$schemeid])) {
            return (int)$exams[$schemeid] !== $examid;
        }
        if (self::exam_shifted($schemeid, $examid)) {
            return true;
        }
        $names = array_map('strval', is_array($snapshot['names'] ?? null) ? $snapshot['names'] : []);
        foreach ($exams as $knownscheme => $knownexam) {
            $current = self::scheme_exams((int)$knownscheme)[$examnumber - 1] ?? null;
            if (!$current) {
                continue;
            }
            if ($current->id === (int)$knownexam) {
                // Still the exam the quiz was chosen for, whatever it is called now.
                $names[] = $current->name;
            } else if ($current->name === $examname) {
                return true;
            }
        }
        return !in_array($examname, $names, true);
    }

    /**
     * Add a scheme matched by name to the binding's record.
     *
     * From then on that scheme is judged by exam id, so an exam it later
     * deletes, inserts or moves is caught like in any scheme the operator
     * bound directly.
     *
     * @param stdClass $binding From lookup()
     * @param stdClass $exam From exam_record()
     */
    private static function record_exam(stdClass $binding, stdClass $exam): void {
        global $DB;

        $snapshot = json_decode((string)($binding->examsnapshot ?? ''), true);
        if (!is_array($snapshot) || empty($binding->id)) {
            return;
        }
        $exams = [];
        foreach ((is_array($snapshot['exams'] ?? null) ? $snapshot['exams'] : []) as $schemeid => $examid) {
            $exams[(string)$schemeid] = (int)$examid;
        }
        if (isset($exams[(string)$exam->schemeid])) {
            return;
        }
        $exams[(string)$exam->schemeid] = (int)$exam->id;
        ksort($exams);
        $names = array_map('strval', is_array($snapshot['names'] ?? null) ? $snapshot['names'] : []);
        $binding->examsnapshot = json_encode(['exams' => $exams, 'names' => $names]);
        $DB->set_field(
            'local_meetinghouse_transcript_exam_quizmap',
            'examsnapshot',
            $binding->examsnapshot,
            ['id' => $binding->id]
        );
    }

    /**
     * The exams at a paper's number that its quiz was not chosen for.
     *
     * @param stdClass $binding Carrying examsnapshot
     * @param stdClass $slot From slots_in_course()
     * @return array schemeid => exam entry of the slot, empty when the binding holds for all
     */
    public static function stale_exams(stdClass $binding, stdClass $slot): array {
        $out = [];
        foreach ($slot->exams as $schemeid => $exam) {
            if (
                self::binding_stale_for(
                    $binding,
                    (int)$schemeid,
                    (int)$exam->examid,
                    (string)$exam->name,
                    (int)$slot->examnumber
                )
            ) {
                $out[$schemeid] = $exam;
            }
        }
        return $out;
    }

    /**
     * Cohorts whose exam at a paper's number is no longer the one its
     * quiz was chosen for.
     *
     * @param stdClass $binding Carrying examsnapshot
     * @param stdClass $slot From slots_in_course()
     * @return string[] Cohort names, empty when the binding holds for all
     */
    public static function stale_cohorts(stdClass $binding, stdClass $slot): array {
        $out = [];
        foreach (self::stale_exams($binding, $slot) as $exam) {
            $out[$exam->cohort] = true;
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /**
     * What the schemes and the map's choices say about a paper's number.
     *
     * A quiz name says which number the quiz was made for, not which exam,
     * so once an exam here has moved to another number, or the map put a
     * quiz on another exam of the scheme, a name suggestion is not safe to
     * preselect.
     *
     * @param stdClass $slot From slots_in_course()
     * @param array    $map From map_for_course()
     * @return stdClass {shifted: bool, earlier: schemeid => cmids chosen for
     *         that scheme's exam here under another number, owned: cmid =>
     *         {cohort, exam} of another exam, still in one of the slot's
     *         schemes, that the quiz was chosen for}
     */
    public static function slot_history(stdClass $slot, array $map): stdClass {
        $out = (object)['shifted' => false, 'earlier' => [], 'owned' => []];
        foreach ($slot->exams as $schemeid => $exam) {
            if (self::exam_shifted((int)$schemeid, (int)$exam->examid)) {
                $out->shifted = true;
            }
        }
        foreach ($map as $record) {
            if (empty($record->active) || empty($record->cmid)) {
                continue;
            }
            $snapshot = json_decode((string)($record->examsnapshot ?? ''), true);
            $recorded = is_array($snapshot['exams'] ?? null) ? $snapshot['exams'] : [];
            foreach ($slot->exams as $schemeid => $exam) {
                if (!isset($recorded[$schemeid])) {
                    continue;
                }
                $recordedid = (int)$recorded[$schemeid];
                $cmid = (int)$record->cmid;
                if ($recordedid === (int)$exam->examid) {
                    // This very exam was bound under another number.
                    if ((int)$record->examnumber !== (int)$slot->examnumber) {
                        $out->shifted = true;
                        if (
                            (string)$record->part === (string)$slot->part
                                && (string)$record->component === (string)$slot->component
                        ) {
                            $out->earlier[$schemeid][$cmid] = $cmid;
                        }
                    }
                } else {
                    foreach (self::scheme_exams((int)$schemeid) ?? [] as $other) {
                        if ($other->id === $recordedid) {
                            $out->owned[$cmid] = (object)['cohort' => $exam->cohort, 'exam' => $other->name];
                            break;
                        }
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Whether a course module is a quiz that still exists.
     *
     * @param int $cmid
     * @return bool
     */
    private static function quiz_module_exists(int $cmid): bool {
        global $DB;

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE cm.id = :cmid AND cm.deletioninprogress = 0",
            ['cmid' => $cmid]
        );
    }

    /**
     * Whether the current user runs this course's exams.
     *
     * A course reached by typing its id is otherwise open to anyone holding
     * the system capability, whatever tenant it belongs to. The map and the
     * quiz settings are per course, so a course where a cohort the user
     * cannot see also sits is left to someone who sees every cohort in it.
     * Sittings left by a deleted cohort count for nobody.
     *
     * @param int $courseid
     * @return string ok; none when no cohort the user can see sits there; shared
     */
    public static function course_scope(int $courseid): string {
        global $DB;

        $cohortids = array_map('intval', array_keys(exam_schedule_engine::visible_cohorts()));
        if (!$courseid || !$cohortids) {
            return 'none';
        }
        $base = "SELECT 1
                   FROM {local_meetinghouse_transcript_exam_sittings} st
                   JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                   JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                   JOIN {cohort} co ON co.id = s.cohortid
                   JOIN {groups} g ON g.id = st.groupid
                  WHERE g.courseid = :courseid";
        [$insql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        if (!$DB->record_exists_sql("$base AND s.cohortid $insql", $params)) {
            return 'none';
        }
        [$outsql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'param', false);
        $params['courseid'] = $courseid;
        return $DB->record_exists_sql("$base AND st.status <> 'orphaned' AND s.cohortid $outsql", $params)
            ? 'shared' : 'ok';
    }

    /**
     * Is this course one whose exams the current user runs?
     *
     * @param int $courseid
     * @return bool
     */
    public static function course_in_scope(int $courseid): bool {
        return self::course_scope($courseid) === 'ok';
    }

    /**
     * Why a quiz may not be bound to a paper of a course, or null when it may.
     *
     * The settings page writes windows, a password and a group restriction
     * built from this course's groups onto whatever the binding names, so
     * only a live quiz module of this course is accepted, and only one
     * flagged as an exam. The quiz already bound is let through unflagged,
     * so unflagging it later does not make every save of the page fail.
     *
     * @param int $courseid
     * @param int $cmid
     * @param int $current cmid of the existing binding, zero when none
     * @return string|null Language string identifier of the reason
     */
    public static function binding_refusal(int $courseid, int $cmid, int $current = 0): ?string {
        global $DB;

        $cm = get_coursemodule_from_id('', $cmid, 0, false, IGNORE_MISSING);
        if (!$cm || $cm->deletioninprogress) {
            return 'quizmap_refuse_missing';
        }
        if ($cm->modname !== 'quiz') {
            return 'quizmap_refuse_notquiz';
        }
        if ((int)$cm->course !== $courseid) {
            return 'quizmap_refuse_othercourse';
        }
        if (
            $cmid !== $current
            && !$DB->record_exists('local_meetinghouse_transcript_examrev_flagged', ['quizid' => $cm->instance])
        ) {
            return 'quizmap_refuse_unflagged';
        }
        return null;
    }

    /**
     * Every map row of a course, papers set to no quiz included.
     *
     * @param int $courseid
     * @return array slot_key => record
     */
    public static function map_for_course(int $courseid): array {
        global $DB;
        $out = [];
        $records = $DB->get_records(
            'local_meetinghouse_transcript_exam_quizmap',
            ['courseid' => $courseid],
            'examnumber, part, component'
        );
        foreach ($records as $record) {
            $out[self::slot_key((int)$record->examnumber, $record->part, $record->component)] = $record;
        }
        return $out;
    }

    /**
     * A map row's state as the quiz map posts it back: the bound quiz, -2
     * for a paper set to no quiz, 0 for no row. A row set to no quiz after
     * a page was drawn must read as a change, so it cannot share 0 with an
     * empty row.
     *
     * @param stdClass|null $record From map_for_course()
     * @return int
     */
    public static function map_state(?stdClass $record): int {
        if (!$record) {
            return 0;
        }
        return (int)$record->active === 1 ? (int)$record->cmid : -2;
    }

    /**
     * Create, update or remove one binding.
     *
     * @param int    $courseid
     * @param int    $examnumber
     * @param string $part
     * @param string $component
     * @param int    $cmid Zero sets the paper to no quiz
     * @param stdClass|null $slot The paper from slots_in_course(), whose exams are recorded
     * @return bool True when the map actually changed
     */
    public static function set_binding(
        int $courseid,
        int $examnumber,
        string $part,
        string $component,
        int $cmid,
        ?stdClass $slot = null
    ): bool {
        global $DB, $USER;

        $key = [
            'courseid'   => $courseid,
            'examnumber' => $examnumber,
            'part'       => strtolower($part),
            'component'  => strtoupper($component),
        ];
        $existing = $DB->get_record('local_meetinghouse_transcript_exam_quizmap', $key);

        $now = time();
        $snapshot = $slot ? self::exam_snapshot($slot) : null;
        if ($cmid <= 0) {
            // Kept as an inactive row rather than deleted, so a paper set to
            // no quiz on purpose is not offered a name suggestion again,
            // which any later save of the page would bind.
            if ($existing) {
                if ((int)$existing->active === 0) {
                    return false;
                }
                $existing->active = 0;
                $existing->usermodified = $USER->id;
                $existing->timemodified = $now;
                $DB->update_record('local_meetinghouse_transcript_exam_quizmap', $existing);
                return true;
            }
            $record = (object)$key;
            $record->cmid = 0;
            $record->examsnapshot = $snapshot;
            $record->active = 0;
            $record->usermodified = $USER->id;
            $record->timecreated = $now;
            $record->timemodified = $now;
            $DB->insert_record('local_meetinghouse_transcript_exam_quizmap', $record);
            return true;
        }

        if ($existing) {
            if (
                (int)$existing->cmid === $cmid && (int)$existing->active === 1
                    && (string)$existing->examsnapshot === (string)$snapshot
            ) {
                return false;
            }
            $existing->cmid = $cmid;
            $existing->examsnapshot = $snapshot;
            $existing->active = 1;
            $existing->usermodified = $USER->id;
            $existing->timemodified = $now;
            $DB->update_record('local_meetinghouse_transcript_exam_quizmap', $existing);
            return true;
        }

        $record = (object)$key;
        $record->cmid = $cmid;
        $record->examsnapshot = $snapshot;
        $record->active = 1;
        $record->usermodified = $USER->id;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $DB->insert_record('local_meetinghouse_transcript_exam_quizmap', $record);
        return true;
    }

    /**
     * Stamp the mapped quiz onto a sitting.
     *
     * Skipped when the operator picked a quiz by hand (cmid in
     * manualfields), so regeneration never undoes a deliberate choice of a
     * different paper for one class.
     *
     * @param stdClass $sitting Carrying id, examid, groupid, part, component, mode
     * @param bool $store Write the binding to the sitting row, or only set it on the object
     * @return bool True when a binding was written
     */
    public static function bind_sitting(stdClass $sitting, bool $store = true): bool {
        global $DB;

        if (empty($sitting->id) || !self::needs_quiz($sitting)) {
            return false;
        }
        if (in_array('cmid', exam_schedule_engine::manual_list($sitting), true)) {
            return false;
        }
        $courseid = self::course_for_group((int)$sitting->groupid);
        $number = self::exam_number((int)$sitting->examid);
        if (!$courseid || !$number) {
            return false;
        }
        $binding = self::lookup($courseid, $number, (string)$sitting->part, (string)$sitting->component);
        if (!$binding) {
            // The paper was unbound: a quiz left on the sitting would still
            // be offered, and written to, by the settings page. A quiz the
            // course still binds for this very exam under another number
            // (the exam moved down after a deletion) was chosen for it and
            // stays, as the stale branch below keeps it.
            if (
                !empty($sitting->cmid) && !self::bound_for_exam(
                    $courseid,
                    (int)$sitting->cmid,
                    (int)$sitting->examid,
                    (string)$sitting->part,
                    (string)$sitting->component
                )
            ) {
                if ($store) {
                    $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'cmid', null, ['id' => $sitting->id]);
                }
                $sitting->cmid = null;
            }
            return false;
        }
        $exam = self::exam_record((int)$sitting->examid);
        if (
            $exam && self::binding_stale_for(
                $binding,
                (int)$exam->schemeid,
                (int)$exam->id,
                (string)$exam->name,
                $number
            )
        ) {
            // The quiz was chosen for another exam that sat at this number,
            // so it is not given to this one. A quiz the sitting already has
            // was given for its own exam and stays, unless it was deleted.
            if (!empty($sitting->cmid) && !self::quiz_module_exists((int)$sitting->cmid)) {
                if ($store) {
                    $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'cmid', null, ['id' => $sitting->id]);
                }
                $sitting->cmid = null;
            }
            return false;
        }
        if ($store && $exam) {
            self::record_exam($binding, $exam);
        }
        $cmid = (int)$binding->cmid;
        if ((int)($sitting->cmid ?? 0) === $cmid) {
            return false;
        }
        if ($store) {
            $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'cmid', $cmid, ['id' => $sitting->id]);
        }
        $sitting->cmid = $cmid;
        return true;
    }

    /**
     * Whether the course has a live binding of this quiz recorded for the exam.
     *
     * @param int    $courseid
     * @param int    $cmid
     * @param int    $examid
     * @param string $part
     * @param string $component
     * @return bool
     */
    private static function bound_for_exam(
        int $courseid,
        int $cmid,
        int $examid,
        string $part,
        string $component
    ): bool {
        global $DB;

        $exam = self::exam_record($examid);
        if (!$exam || !self::quiz_module_exists($cmid)) {
            return false;
        }
        $rows = $DB->get_records('local_meetinghouse_transcript_exam_quizmap', ['courseid' => $courseid, 'cmid' => $cmid,
            'part' => strtolower($part), 'component' => strtoupper($component), 'active' => 1]);
        foreach ($rows as $row) {
            $snapshot = json_decode((string)$row->examsnapshot, true);
            $exams = is_array($snapshot['exams'] ?? null) ? $snapshot['exams'] : [];
            if ((int)($exams[(string)$exam->schemeid] ?? 0) === (int)$exam->id) {
                return true;
            }
        }
        return false;
    }

    /**
     * Re-run binding across every sitting of a cohort.
     *
     * @param int $cohortid
     * @return int Sittings newly bound
     */
    public static function bind_cohort(int $cohortid): int {
        $bound = 0;
        foreach (exam_schedule_engine::saved_sittings($cohortid) as $sitting) {
            if (self::bind_sitting($sitting)) {
                $bound++;
            }
        }
        return $bound;
    }

    /**
     * Every quiz site wide that has been flagged as an exam.
     *
     * The flag table is the gate, so practice quizzes never reach a
     * picker. The quiz map asks for one course only: the settings page
     * builds group restrictions from the class's own course, so a paper
     * filed under another course cannot be bound.
     *
     * @param int $courseid Only this course's quizzes; zero for the whole site
     * @return array cmid => {cmid, quizid, name, courseid, coursename, courseshort}
     */
    public static function all_exam_quizzes(int $courseid = 0): array {
        global $DB;

        $sql = "SELECT cm.id AS cmid, q.id AS quizid, q.name,
                       cm.course AS courseid,
                       c.fullname AS coursename, c.shortname AS courseshort
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                  JOIN {quiz} q ON q.id = cm.instance
                  JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
                  JOIN {course} c ON c.id = cm.course
                 WHERE cm.deletioninprogress = 0" . ($courseid ? " AND cm.course = :courseid" : "") . "
              ORDER BY c.fullname, q.name";
        return $DB->get_records_sql($sql, ['courseid' => $courseid]);
    }

    /**
     * Every paper the schedules have produced for classes of a course.
     *
     * Slots come only from saved sittings, never from hand entry, so the
     * map can never disagree with the schedule about which papers exist.
     *
     * @param int $courseid
     * @return array slot_key => {examnumber, part, component, examnames, exams, sittings, cohorts}
     */
    public static function slots_in_course(int $courseid): array {
        return self::slots_where('g.courseid = :courseid', ['courseid' => $courseid]);
    }

    /**
     * The papers one class is scheduled to sit. Always a subset of its
     * course's slots, which lets the save path validate against the course.
     *
     * @param int $groupid
     * @return array Same shape as slots_in_course()
     */
    public static function slots_in_group(int $groupid): array {
        return self::slots_where('st.groupid = :groupid', ['groupid' => $groupid]);
    }

    /**
     * Shared reader behind the two slot lists.
     *
     * @param string $where
     * @param array  $params
     * @return array
     */
    private static function slots_where(string $where, array $params): array {
        global $DB;

        $sql = "SELECT st.id AS sittingid, st.examid, st.part, st.component, st.mode, st.cmid,
                       e.name AS examname, s.id AS schemeid, co.name AS cohortname
                  FROM {local_meetinghouse_transcript_exam_sittings} st
                  JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                  JOIN {cohort} co ON co.id = s.cohortid
                  JOIN {groups} g ON g.id = st.groupid
                 WHERE $where AND st.status <> 'orphaned'";
        $out = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            if (!self::needs_quiz($row)) {
                continue;
            }
            $number = self::exam_number((int)$row->examid);
            if (!$number) {
                continue;
            }
            $key = self::slot_key($number, (string)$row->part, (string)$row->component);
            if (!isset($out[$key])) {
                $out[$key] = (object)[
                    'examnumber' => $number,
                    'part'       => strtolower((string)$row->part),
                    'component'  => strtoupper((string)$row->component),
                    'examnames'  => [],
                    'exams'      => [],
                    'sittings'   => 0,
                    'cohorts'    => [],
                ];
            }
            $out[$key]->sittings++;
            $out[$key]->cohorts[$row->cohortname] = true;
            // Two cohorts' schemes can name their exam N differently.
            $out[$key]->examnames[$row->examname] = true;
            if (!isset($out[$key]->exams[(int)$row->schemeid])) {
                $out[$key]->exams[(int)$row->schemeid] = (object)[
                    'examid' => (int)$row->examid,
                    'name'   => (string)$row->examname,
                    'cohort'  => (string)$row->cohortname,
                    'cmids'   => [],
                    'unbound' => 0,
                ];
            }
            if (!empty($row->cmid)) {
                $out[$key]->exams[(int)$row->schemeid]->cmids[(int)$row->cmid] = (int)$row->cmid;
            } else {
                $out[$key]->exams[(int)$row->schemeid]->unbound++;
            }
        }
        foreach ($out as $slot) {
            $slot->cohorts = array_keys($slot->cohorts);
            sort($slot->cohorts);
            $slot->examnames = array_keys($slot->examnames);
            sort($slot->examnames);
        }
        uasort($out, function ($a, $b) {
            return [$a->examnumber, $a->part, $a->component] <=> [$b->examnumber, $b->part, $b->component];
        });
        return $out;
    }

    /**
     * Read a quiz name written in the neutral form, or nothing.
     *
     *   Exam 2 - EXAM
     *   Exam 2a - EXAM - Midterm reading v2
     *
     * Exam number (optionally a or b for a split exam), then a timetable
     * code, then optional free text, then an optional version marker. The
     * whole string is anchored: a loose read finds an exam number in any
     * cohort's copy name and offers a binding on a coincidence. A name that
     * does not commit to the form is left for the operator to bind by hand.
     *
     * @param string $name
     * @param array|null $codes Allowed component codes; null reads the timetable
     * @return array|null [examnumber, part, component, version] with version 0 when unmarked
     */
    public static function parse_canonical_name(string $name, ?array $codes = null): ?array {
        // Names are typed by people and pasted from documents: en dash, em
        // dash and non-breaking space mean nothing different from hyphen
        // and space. Byte escapes keep this source ASCII.
        $clean = str_replace(["\xe2\x80\x93", "\xe2\x80\x94", "\xc2\xa0"], ['-', '-', ' '], $name);
        $clean = rtrim(trim(preg_replace('/\s+/', ' ', $clean)), '.');

        $pattern = '/^Exam\s+0*(\d{1,2})\s*([ab])?\s*-\s*([A-Za-z0-9]{1,20})'
            . '(?:\s*-\s*(?:.*?))?'
            . '(?:\s*[-(]?\s*(?:version|ver|v)\s*\.?\s*(\d{1,2})\s*\)?)?$/i';
        if (!preg_match($pattern, $clean, $m)) {
            return null;
        }
        if ($codes === null) {
            [$timetable] = exam_schedule_engine::timetable();
            $codes = array_keys($timetable);
        }
        $component = strtoupper($m[3]);
        if (!in_array($component, $codes, true)) {
            return null;
        }
        $number = (int)$m[1];
        if ($number < 1) {
            return null;
        }
        return [$number, strtolower($m[2] ?? ''), $component, (int)($m[4] ?? 0)];
    }

    /**
     * Suggest a quiz for each paper the schedule has produced.
     *
     * Only exact reads of the neutral form among the course's own quizzes
     * are offered; where they differ only by version marker the lowest is
     * offered. Two quizzes
     * still claiming one paper are reported and neither is suggested,
     * because guessing puts a class in front of the wrong exam.
     *
     * @param int        $courseid
     * @param array|null $slots From slots_in_course(); read when null
     * @return array [suggestions slot_key => {cmid, name, strength}, conflicts slot_key => quiz[]]
     */
    public static function propose_bindings(int $courseid, ?array $slots = null): array {
        if ($slots === null) {
            $slots = self::slots_in_course($courseid);
        }
        [$timetable] = exam_schedule_engine::timetable();
        $codes = array_keys($timetable);

        $bykey = [];
        $versionof = [];
        // Only the course's own quizzes: a binding may not leave the course.
        foreach (self::all_exam_quizzes($courseid) as $quiz) {
            $parsed = self::parse_canonical_name((string)$quiz->name, $codes);
            if ($parsed === null) {
                continue;
            }
            [$number, $part, $component, $version] = $parsed;
            $versionof[(int)$quiz->cmid] = $version;
            $bykey[self::slot_key($number, $part, $component)][] = $quiz;
        }

        $suggestions = [];
        $conflicts = [];
        foreach ($slots as $key => $slot) {
            $matches = $bykey[$key] ?? [];
            if (!$matches) {
                continue;
            }
            if (count($matches) > 1) {
                $local = array_values(array_filter($matches, function ($quiz) use ($courseid) {
                    return (int)$quiz->courseid === $courseid;
                }));
                if ($local) {
                    $matches = $local;
                }
            }
            if (count($matches) > 1) {
                $versions = [];
                foreach ($matches as $quiz) {
                    $versions[] = $versionof[(int)$quiz->cmid] ?? 0;
                }
                // Two forms of one paper is a rule (lowest version), not a
                // guess; two unmarked copies, or one version twice, is.
                if (min($versions) > 0 && count(array_unique($versions)) === count($versions)) {
                    $byversion = array_combine($versions, $matches);
                    ksort($byversion, SORT_NUMERIC);
                    $matches = [reset($byversion)];
                }
            }
            if (count($matches) > 1) {
                $conflicts[$key] = $matches;
                continue;
            }
            $quiz = reset($matches);
            $suggestions[$key] = (object)[
                'cmid'     => (int)$quiz->cmid,
                'name'     => (string)$quiz->name,
                'strength' => 'exact',
            ];
        }
        return [$suggestions, $conflicts];
    }

    // Quiz settings.

    /**
     * When a sitting is scheduled to begin.
     *
     * @param stdClass $sitting Carrying sittingdate and starttime (minutes)
     * @return int Timestamp, zero when undated
     */
    public static function scheduled_start(stdClass $sitting): int {
        $date = (int)($sitting->sittingdate ?? 0);
        if ($date <= 0) {
            return 0;
        }
        // Set the clock in the site timezone rather than adding seconds,
        // so a sitting on a daylight saving change day still starts at the
        // time on the schedule.
        $minutes = (int)($sitting->starttime ?? 0);
        $dt = new \DateTime('@' . $date);
        $dt->setTimezone(\core_date::get_server_timezone_object());
        $dt->setTime(intdiv($minutes, 60), $minutes % 60);
        return $dt->getTimestamp();
    }

    /**
     * The window a sitting implies before any hand editing.
     *
     * @param stdClass $sitting
     * @return array [timeopen, timeclose], [0, 0] when undated
     */
    public static function default_window(stdClass $sitting): array {
        $begin = self::scheduled_start($sitting);
        if (!$begin) {
            return [0, 0];
        }
        $duration = (int)($sitting->duration ?? 60);
        if ($duration <= 0) {
            $duration = 60;
        }
        return [
            $begin - self::DEFAULT_OPEN_LEAD * MINSECS,
            $begin + ($duration + self::DEFAULT_CLOSE_LAG) * MINSECS,
        ];
    }

    /**
     * Are the dates on a quiz the ones for this sitting?
     *
     * One paper is sat by one cohort this month and another next term, so
     * dates on a quiz can belong to a round that has gone. Those must not
     * prefill the page or read as configured.
     *
     * @param stdClass $quiz Carrying timeopen
     * @param stdClass $sitting
     * @return bool
     */
    public static function configured_for(stdClass $quiz, stdClass $sitting): bool {
        $begin = self::scheduled_start($sitting);
        $open = (int)($quiz->timeopen ?? 0);
        return $begin > 0 && $open > 0 && abs($open - $begin) <= self::CONFIGURED_SPAN;
    }

    /**
     * Overrides still on a quiz. Reported and never removed: an extension
     * a teacher gave one student is an override too.
     *
     * @param int $quizid
     * @return int
     */
    public static function override_count(int $quizid): int {
        global $DB;
        return $DB->count_records('quiz_overrides', ['quiz' => $quizid]);
    }

    /**
     * Attempts in progress on a quiz, across every class, since the
     * settings belong to the quiz and reach everyone sitting it.
     *
     * @param int $quizid
     * @return int
     */
    public static function live_attempts(int $quizid): int {
        global $DB;
        return $DB->count_records_select(
            'quiz_attempts',
            "quiz = :quizid AND state IN ('inprogress', 'overdue') AND preview = 0",
            ['quizid' => $quizid]
        );
    }

    /**
     * What writing these settings would change on a quiz.
     *
     * @param stdClass $quiz
     * @param array    $settings timeopen, timeclose, timelimit, password
     * @return array field => [was, now]; a password is reported as 0 or 1
     *               so its value never reaches a page or the log
     */
    public static function settings_changes(stdClass $quiz, array $settings): array {
        $changes = [];
        foreach (['timeopen', 'timeclose', 'timelimit'] as $field) {
            $was = (int)$quiz->$field;
            $now = (int)$settings[$field];
            if ($was !== $now) {
                $changes[$field] = [$was, $now];
            }
        }
        $was = (string)$quiz->password;
        $now = (string)$settings['password'];
        if ($was !== $now) {
            $changes['password'] = [$was !== '' ? 1 : 0, $now !== '' ? 1 : 0];
        }
        return $changes;
    }

    /**
     * Write open time, close time, time limit and password onto a quiz.
     *
     * A targeted update rather than quiz_update_instance(), which expects
     * the whole settings form and would rewrite review options, feedback
     * and grading from whatever it was handed. What a save on the quiz's
     * own settings page does afterwards is repeated here, so the calendar,
     * the course page and any open attempt follow the new settings.
     *
     * @param stdClass $quiz Full quiz record, updated in place
     * @param stdClass $cm   Course module carrying name and modname
     * @param array    $settings
     * @return array The changes written, as settings_changes() gives them
     */
    public static function write_quiz_settings(stdClass $quiz, stdClass $cm, array $settings): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $changes = self::settings_changes($quiz, $settings);
        if (!$changes) {
            return [];
        }
        $update = (object)['id' => $quiz->id, 'timemodified' => time()];
        foreach (array_keys($changes) as $field) {
            $value = $field === 'password' ? (string)$settings[$field] : (int)$settings[$field];
            $update->$field = $value;
            $quiz->$field = $value;
        }
        $DB->update_record('quiz', $update);

        $quiz->coursemodule = (int)$cm->id;
        quiz_update_events($quiz);
        quiz_update_open_attempts(['quizid' => $quiz->id]);
        rebuild_course_cache((int)$quiz->course, true);
        \core\event\course_module_updated::create_from_cm($cm)->trigger();
        return $changes;
    }

    /**
     * The group access restriction a quiz should carry.
     *
     * The quiz dates decide when it opens; they do not hide it from other
     * classes. Classes already on the restriction stay on it, so a class
     * that sat the paper earlier can still reach its review. A module that
     * already carries a restriction this page did not write is left alone,
     * so a hand-built rule is never clobbered.
     *
     * @param int   $cmid
     * @param array $groupids Classes sitting the paper in this pass
     * @return stdClass|null {availability, groupids}; null when nothing changes
     */
    public static function availability_for(int $cmid, array $groupids): ?stdClass {
        global $DB, $CFG;

        if (empty($CFG->enableavailability)) {
            return null;
        }
        $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id, availability');
        if (!$cm) {
            return null;
        }
        if (!empty($cm->availability)) {
            $existing = json_decode($cm->availability, true);
            if (!is_array($existing)) {
                return null;
            }
            // Only "members of these groups" can be widened: a flat OR of
            // group conditions, or the single-group AND the activity form
            // saves. A negated tree or an AND of several means something
            // an OR allow-list would open up.
            $op = $existing['op'] ?? '';
            $conditions = $existing['c'] ?? [];
            if (!is_array($conditions) || !($op === '|' || ($op === '&' && count($conditions) === 1))) {
                return null;
            }
            foreach ($conditions as $condition) {
                if (($condition['type'] ?? '') !== 'group') {
                    return null;
                }
                $groupids[] = (int)($condition['id'] ?? 0);
            }
        }

        $groupids = array_filter(array_unique(array_map('intval', $groupids)));
        if (!$groupids) {
            return null;
        }
        // A deleted group drops off: nobody can belong to it any more.
        $groupids = array_map('intval', array_keys(
            $DB->get_records_list('groups', 'id', $groupids, 'id', 'id')
        ));
        if (!$groupids) {
            return null;
        }
        sort($groupids);

        $conditions = [];
        foreach ($groupids as $groupid) {
            $conditions[] = ['type' => 'group', 'id' => $groupid];
        }
        // An OR tree takes one show flag; Moodle rejects showc here and then
        // treats the activity as closed to every student.
        $availability = json_encode(['op' => '|', 'c' => $conditions, 'show' => false]);
        if ((string)$cm->availability === $availability) {
            return null;
        }
        return (object)['availability' => $availability, 'groupids' => $groupids];
    }

    /**
     * Whether a quiz's access rule lets a class in.
     *
     * Only a flat allow-list of groups, the shape availability_for()
     * writes or the single-group rule the activity form saves, can say no:
     * no rule admits everyone, and a hand-built tree is not judged here.
     *
     * @param string $availability course_modules.availability
     * @param int    $groupid
     * @return bool
     */
    public static function group_admitted(string $availability, int $groupid): bool {
        global $CFG;

        if (empty($CFG->enableavailability) || $availability === '') {
            return true;
        }
        $tree = json_decode($availability, true);
        if (!is_array($tree) || !is_array($tree['c'] ?? null)) {
            return true;
        }
        // The activity form saves one group as a single-condition AND;
        // that locks every other class out just as the OR list does.
        $op = $tree['op'] ?? '';
        if (!($op === '|' || ($op === '&' && count($tree['c']) === 1))) {
            return true;
        }
        foreach ($tree['c'] as $condition) {
            if (($condition['type'] ?? '') !== 'group') {
                return true;
            }
            if ((int)($condition['id'] ?? 0) === $groupid) {
                return true;
            }
        }
        return false;
    }

    /**
     * Write a restriction worked out by availability_for().
     *
     * @param int    $cmid
     * @param string $availability
     */
    public static function write_availability(int $cmid, string $availability): void {
        global $DB;
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $cmid]);
        rebuild_course_cache((int)$DB->get_field('course_modules', 'course', ['id' => $cmid]), true);
    }

    /**
     * Record a write, a skip or a failure. The password itself is never
     * stored; whether one was set answers what the log is for.
     *
     * @param array $fields
     */
    public static function log(array $fields): void {
        global $DB, $USER;
        $record = (object)array_merge([
            'sittingid'   => null,
            'cmid'        => 0,
            'quizid'      => 0,
            'groupid'     => null,
            'action'      => 'settings',
            'timeopen'    => null,
            'timeclose'   => null,
            'timelimit'   => null,
            'passwordset' => 0,
            'detail'      => null,
            'userid'      => $USER->id,
            'timeapplied' => time(),
        ], $fields);
        $DB->insert_record('local_meetinghouse_transcript_exam_applylog', $record);
    }

    /**
     * Recent writes for a quiz, newest first.
     *
     * @param int $cmid
     * @param int $limit
     * @return array
     */
    public static function recent_log(int $cmid, int $limit = 10): array {
        global $DB;
        return $DB->get_records(
            'local_meetinghouse_transcript_exam_applylog',
            ['cmid' => $cmid],
            'timeapplied DESC, id DESC',
            '*',
            0,
            $limit
        );
    }
}
