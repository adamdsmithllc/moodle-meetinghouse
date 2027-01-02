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
 * Makeup exams: one student sits one exam paper again, or for the first
 * time, at a time of their own.
 *
 * A makeup on computer is a user override on the quiz: its own window, its
 * own working time and one attempt more than the student has used. The quiz
 * itself is never changed, so the class keeps the settings it had. The quiz
 * is the paper's own, or a different one where the class's paper is spent.
 * A makeup on paper or an oral one is the same row without a quiz.
 *
 * Moodle works out the closing time of every open attempt on a quiz again
 * whenever one of its overrides is saved. A leftover date on any other
 * override can then end the attempt of somebody who is still writing, so
 * nothing here writes to a quiz while anyone has an attempt open on it.
 *
 * The override is taken back once the makeup is over. Left in place, its
 * closing time would shut the student out of the same quiz the next time
 * their class sits it.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use mod_quiz\local\override_manager;
use moodle_exception;
use stdClass;

/**
 * Schedules, changes, cancels and closes makeup exams.
 */
class exam_makeup_manager {
    /** The table the makeups are kept in. */
    public const TABLE = 'local_meetinghouse_transcript_exam_makeups';

    /** Capability to schedule one: on the whole site, or in the course of one's own classes. */
    public const CAPABILITY = 'local/meetinghouse_transcript:schedulemakeups';

    /** Arranged, and not yet closed by the nightly task. */
    public const SCHEDULED = 'scheduled';
    /** Called off. */
    public const CANCELLED = 'cancelled';
    /** Over, and its override taken back. */
    public const CLOSED = 'closed';

    /** Longest working time accepted, in minutes. */
    public const MAX_DURATION = 600;

    /** Seconds the override stays after the window, so a late look at the attempt meets the same settings. */
    private const KEEP_OVERRIDE = DAYSECS;

    /** Override fields a makeup sets, and puts back when it is taken off. */
    private const FIELDS = ['timeopen', 'timeclose', 'duedate', 'timelimit', 'attempts', 'reason', 'reasonformat'];

    // Who may schedule, and for whom.

    /**
     * Classes this person may schedule makeups for: every class of their
     * school's exam schemes with the capability on the whole site, else the
     * classes they teach themselves.
     *
     * @param int $userid Defaults to the current user
     * @return stdClass[] {schemeid, cohortid, cohortname, groupid, groupname, courseid}, by class name
     */
    public static function classes_for(int $userid = 0): array {
        global $DB, $USER;

        $userid = $userid ?: (int)$USER->id;
        $cohorts = exam_schedule_engine::visible_cohorts($userid);
        if (!$cohorts) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', array_keys($cohorts)), SQL_PARAMS_NAMED, 'co');
        $sql = "SELECT sg.id, s.id AS schemeid, s.cohortid, co.name AS cohortname, g.id AS groupid,
                       g.name AS groupname, g.courseid
                  FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                  JOIN {cohort} co ON co.id = s.cohortid AND co.visible = 1
                  JOIN {groups} g ON g.id = sg.groupid
                 WHERE s.cohortid $insql
              ORDER BY g.name, co.name";
        $rows = $DB->get_records_sql($sql, $params);
        if (has_capability(self::CAPABILITY, \context_system::instance(), $userid)) {
            return array_values($rows);
        }
        $member = array_flip(array_map(
            'intval',
            $DB->get_fieldset_select('groups_members', 'groupid', 'userid = ?', [$userid])
        ));
        return array_values(array_filter($rows, static function ($row) use ($userid, $member) {
            $context = \context_course::instance((int)$row->courseid, IGNORE_MISSING);
            return $context && has_capability(self::CAPABILITY, $context, $userid)
                && (isset($member[(int)$row->groupid])
                    || in_array($userid, exam_schedule_engine::group_teachers((int)$row->groupid, time()), true));
        }));
    }

    /**
     * Whether this person gets the makeups page: anyone who may schedule for
     * a whole school, even before it has an exam scheme, so they can find it;
     * otherwise someone with classes to schedule for, a makeup of their own,
     * or one they invigilate.
     *
     * @param int $userid Defaults to the current user
     * @return bool
     */
    public static function can_open(int $userid = 0): bool {
        global $DB, $USER;

        $userid = $userid ?: (int)$USER->id;
        if (!$userid || isguestuser($userid)) {
            return false;
        }
        return has_capability(self::CAPABILITY, \context_system::instance(), $userid)
            || $DB->record_exists_select(self::TABLE, 'userid = ? OR invigilatorid = ?', [$userid, $userid])
            || self::classes_for($userid);
    }

    /**
     * May the current user change this makeup?
     *
     * @param stdClass $row
     * @param stdClass[]|null $classes classes_for(), when the caller has it
     * @return bool
     */
    public static function can_change(stdClass $row, ?array $classes = null): bool {
        global $DB;

        $schemeid = (int)$DB->get_field('local_meetinghouse_transcript_exams', 'schemeid', ['id' => $row->examid]);
        foreach ($classes ?? self::classes_for() as $class) {
            if ((int)$class->groupid === (int)$row->groupid && (int)$class->schemeid === $schemeid) {
                return true;
            }
        }
        return false;
    }

    // Papers.

    /**
     * The exam papers of these classes: each sitting on the exam schedule,
     * and each exam of the scheme that has no sitting there, so a school
     * that keeps no exam schedule can still arrange a makeup.
     *
     * @param stdClass[] $classes From classes_for()
     * @return stdClass[] key => {key, examid, examname, number, part, component, mode, duration, cmid,
     *                    sittingdate} and the class's fields
     */
    public static function papers(array $classes): array {
        global $DB;

        if (!$classes) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique(array_column($classes, 'schemeid')), SQL_PARAMS_NAMED, 'sc');
        $exams = [];
        $order = 'schemeid, sortorder, id';
        foreach ($DB->get_records_select('local_meetinghouse_transcript_exams', "schemeid $insql", $params, $order) as $exam) {
            $exam->number = count($exams[(int)$exam->schemeid] ?? []) + 1;
            $exams[(int)$exam->schemeid][(int)$exam->id] = $exam;
        }
        $sittings = [];
        $records = $DB->get_records_sql(
            "SELECT st.*
               FROM {local_meetinghouse_transcript_exam_sittings} st
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              WHERE e.schemeid $insql AND st.status <> 'orphaned'
           ORDER BY st.sittingdate, st.starttime, st.part, st.component",
            $params
        );
        foreach ($records as $sitting) {
            $sittings[(int)$sitting->examid][(int)$sitting->groupid][] = $sitting;
        }

        $papers = [];
        foreach ($classes as $class) {
            foreach ($exams[(int)$class->schemeid] ?? [] as $examid => $exam) {
                $bare = (object)['part' => '', 'component' => '', 'mode' => exam_schedule_engine::MODE_PAPER,
                    'duration' => null, 'cmid' => null, 'sittingdate' => null];
                foreach ($sittings[$examid][(int)$class->groupid] ?? [$bare] as $sitting) {
                    $paper = clone $class;
                    $paper->examid = $examid;
                    $paper->examname = $exam->name;
                    $paper->number = $exam->number;
                    foreach (['part', 'component', 'mode', 'duration', 'cmid', 'sittingdate'] as $field) {
                        $paper->$field = $sitting->$field;
                    }
                    $paper->key = self::paper_key($paper);
                    $papers[$paper->key] = $paper;
                }
            }
        }
        return $papers;
    }

    /**
     * What names one paper of one class, in a URL and in a form.
     *
     * @param stdClass $paper A paper or a makeup row
     * @return string
     */
    public static function paper_key(stdClass $paper): string {
        return (int)$paper->examid . '-' . (int)$paper->groupid . '-' . $paper->part . '-' . $paper->component;
    }

    /**
     * A paper as the pages print it: the scheme's exam name, with the part
     * and component where the schedule has them.
     *
     * @param string $examname
     * @param string $part
     * @param string $component
     * @return string
     */
    public static function paper_label(string $examname, string $part, string $component): string {
        $detail = trim(strtoupper($part) . ' ' . $component);
        return format_string($examname) . ($detail !== '' ? ', ' . $detail : '');
    }

    /**
     * Students of the class who can be given a makeup of this paper, with
     * what each already has on it.
     *
     * @param stdClass $paper
     * @return stdClass[] userid => user carrying attempts and grade (the row with score and flagged, null for none)
     */
    public static function students(stdClass $paper): array {
        global $DB;

        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $users = $DB->get_records_sql(
            "SELECT u.id, $namefields
               FROM {user} u
               JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :g
               JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :c
              WHERE u.deleted = 0
           ORDER BY u.firstname, u.lastname, u.id",
            ['g' => (int)$paper->groupid, 'c' => (int)$paper->cohortid]
        );
        $ids = array_map('intval', array_keys($users));
        $users = array_diff_key(
            $users,
            student_status::inactive_in_course((int)$paper->courseid, $ids, (int)$paper->cohortid)
        );
        $grades = $DB->get_records(
            'local_meetinghouse_transcript_exam_grades',
            ['examid' => (int)$paper->examid],
            '',
            'userid, score, flagged'
        );
        $cm = self::quiz_module((int)$paper->cmid);
        foreach ($users as $id => $user) {
            $user->attempts = $cm ? self::attempts_used((int)$cm->instance, (int)$id) : 0;
            $user->grade = $grades[$id] ?? null;
        }
        return $users;
    }

    /**
     * Quizzes of the class's course, for a makeup on a different paper.
     *
     * @param stdClass $paper
     * @return array cmid => name
     */
    public static function quizzes(stdClass $paper): array {
        $out = [];
        foreach (get_fast_modinfo((int)$paper->courseid)->get_instances_of('quiz') as $cm) {
            if (!$cm->deletioninprogress && (int)$cm->id !== (int)$paper->cmid) {
                $out[(int)$cm->id] = $cm->get_formatted_name();
            }
        }
        \core_collator::asort($out);
        return $out;
    }

    // Writing.

    /**
     * Schedule a makeup, or change one.
     *
     * @param stdClass $paper From papers()
     * @param int $userid
     * @param stdClass $data {mode, cmid, start (timestamp), duration (minutes), roomid, roomname, invigilatorid, notes}
     * @param stdClass|null $row The makeup being changed
     * @return stdClass The saved row
     * @throws moodle_exception When it cannot be done; nothing is written then
     */
    public static function save(stdClass $paper, int $userid, stdClass $data, ?stdClass $row = null): stdClass {
        global $DB, $USER;

        if ($row && ($row->status !== self::SCHEDULED || self::is_taken($row))) {
            throw self::refusal('makeup_err_notopen');
        }
        $computer = $data->mode === exam_schedule_engine::MODE_COMPUTER;
        $new = (object)[
            'examid' => (int)$paper->examid,
            'groupid' => (int)$paper->groupid,
            'part' => (string)$paper->part,
            'component' => (string)$paper->component,
            'userid' => $userid,
            'mode' => $data->mode,
            'cmid' => $computer ? (int)$data->cmid : null,
            'duration' => (int)$data->duration,
            'roomid' => ((int)$data->roomid) ?: null,
            'roomname' => trim((string)$data->roomname) !== '' ? \core_text::substr(trim($data->roomname), 0, 100) : null,
            'invigilatorid' => ((int)$data->invigilatorid) ?: null,
            'notes' => trim((string)$data->notes) !== '' ? trim($data->notes) : null,
            'status' => self::SCHEDULED,
            'usermodified' => (int)$USER->id,
            'timemodified' => time(),
        ];
        [$new->sittingdate, $new->starttime] = self::day_and_minutes((int)$data->start);
        if ($new->duration < 1 || $new->duration > self::MAX_DURATION) {
            throw self::refusal('makeup_err_duration', self::MAX_DURATION);
        }
        if (self::window($new)[1] <= time()) {
            throw self::refusal('makeup_err_past');
        }

        $before = $row ? clone $row : null;
        $tx = $DB->start_delegated_transaction();
        try {
            self::clear_earlier($new, $row ? (int)$row->id : 0);
            $samequiz = $row && $row->overrideid && (int)$row->cmid === (int)$new->cmid;
            if ($row && !$samequiz) {
                self::take_back($row);
            }
            $new->overrideid = null;
            $new->overrideprior = null;
            $new->overridewritten = null;
            if ($computer) {
                self::open_quiz($new, $samequiz ? $row : null);
            }
            if ($row) {
                $new->id = $row->id;
                $new->timecreated = $row->timecreated;
                $DB->update_record(self::TABLE, $new);
            } else {
                $new->timecreated = time();
                $new->id = $DB->insert_record(self::TABLE, $new);
            }
            $tx->allow_commit();
        } catch (\Throwable $e) {
            // The rollback throws the exception it is given.
            $tx->rollback($e);
        }
        if ($computer && exam_preview_lock::is_on()) {
            exam_preview_lock::reconcile();
        }
        notify::makeup_safe($before, $new);
        return $new;
    }

    /**
     * Call a makeup off and give the quiz back the settings it had for this
     * student.
     *
     * @param stdClass $row
     * @throws moodle_exception When it is over, already sat, or somebody is writing on the quiz
     */
    public static function cancel(stdClass $row): void {
        global $DB, $USER;

        if ($row->status !== self::SCHEDULED || self::is_taken($row)) {
            throw self::refusal('makeup_err_notopen');
        }
        $before = clone $row;
        $tx = $DB->start_delegated_transaction();
        try {
            self::take_back($row);
            self::set_status($row, self::CANCELLED, (int)$USER->id);
            $tx->allow_commit();
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }
        notify::makeup_safe($before, $row);
    }

    /**
     * Close every makeup that ended more than a day ago, and take its
     * override back. One whose quiz somebody is writing on waits for the
     * next run.
     *
     * @return array [closed, waiting]
     */
    public static function close_finished(): array {
        global $DB;

        $closed = 0;
        $waiting = 0;
        foreach ($DB->get_records(self::TABLE, ['status' => self::SCHEDULED], 'sittingdate, id') as $row) {
            if (self::window($row)[1] + self::KEEP_OVERRIDE > time()) {
                continue;
            }
            $tx = $DB->start_delegated_transaction();
            try {
                self::take_back($row);
                self::set_status($row, self::CLOSED);
                $tx->allow_commit();
                $closed++;
            } catch (\Throwable $e) {
                try {
                    $tx->rollback($e);
                } catch (moodle_exception $e) {
                    mtrace('local_meetinghouse_transcript: makeup ' . $row->id . ' left open: ' . $e->getMessage());
                }
                $waiting++;
            }
        }
        return [$closed, $waiting];
    }

    /**
     * Drop the makeups of exams or classes that are being deleted, each with
     * its override. Call it while the exam and its scheme are still there:
     * the student and the invigilator of one still to come are told it is off.
     *
     * @param string $select
     * @param array $params
     */
    public static function drop(string $select, array $params): void {
        global $DB;

        foreach ($DB->get_records_select(self::TABLE, $select, $params) as $row) {
            [$open, $close] = self::window($row);
            // With the quiz gone first, as when a course is deleted, nobody
            // can say whether a makeup that has begun was sat.
            $unknown = $open <= time() && $row->mode === exam_schedule_engine::MODE_COMPUTER && !self::quiz_module((int)$row->cmid);
            $tell = $row->status === self::SCHEDULED && $close > time() && !$unknown && !self::is_taken($row);
            try {
                self::take_back($row);
            } catch (moodle_exception $e) {
                // Somebody is writing on the quiz. Their attempt matters more
                // than a leftover override, which staff can remove by hand.
                debugging('local_meetinghouse_transcript makeup ' . $row->id . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
            $DB->delete_records(self::TABLE, ['id' => $row->id]);
            if ($tell) {
                $off = clone $row;
                $off->status = self::CANCELLED;
                notify::makeup_safe($row, $off);
            }
        }
    }

    // Reading.

    /**
     * When the student may be in the exam. On computer this is the quiz's
     * window, open a little before the start and shut a little after the
     * end, as for a class; otherwise the start and the end.
     *
     * @param stdClass $row
     * @return int[] [open, close]
     */
    public static function window(stdClass $row): array {
        if ($row->mode === exam_schedule_engine::MODE_COMPUTER) {
            return exam_quiz_manager::default_window($row);
        }
        $start = exam_quiz_manager::scheduled_start($row);
        return [$start, $start + (int)$row->duration * MINSECS];
    }

    /**
     * Has the student started the quiz inside this makeup's window?
     *
     * @param stdClass $row
     * @return bool
     */
    public static function is_taken(stdClass $row): bool {
        global $DB;

        $cm = $row->mode === exam_schedule_engine::MODE_COMPUTER ? self::quiz_module((int)$row->cmid) : null;
        if (!$cm) {
            return false;
        }
        [$open, $close] = self::window($row);
        return $DB->record_exists_select(
            'quiz_attempts',
            'quiz = :quiz AND userid = :userid AND preview = 0 AND timestart BETWEEN :open AND :close',
            ['quiz' => (int)$cm->instance, 'userid' => (int)$row->userid, 'open' => $open, 'close' => $close]
        );
    }

    /**
     * Makeups on the page for the current user: those of the classes they
     * may schedule for, their own, and those they invigilate.
     *
     * @param stdClass[] $classes From classes_for()
     * @param string $window upcoming, past or all
     * @return stdClass[] Rows with exam, class, student and invigilator names, soonest first
     */
    public static function rows(array $classes, string $window = 'upcoming'): array {
        global $DB, $USER;

        $where = 'm.userid = :me1 OR m.invigilatorid = :me2';
        $params = ['me1' => (int)$USER->id, 'me2' => (int)$USER->id];
        foreach ($classes as $i => $class) {
            $where .= " OR (m.groupid = :g$i AND e.schemeid = :s$i)";
            $params["g$i"] = (int)$class->groupid;
            $params["s$i"] = (int)$class->schemeid;
        }
        $student = \core_user\fields::for_name()->get_sql('u', false, 'student', '', false)->selects;
        $staff = \core_user\fields::for_name()->get_sql('i', false, 'staff', '', false)->selects;
        $rows = $DB->get_records_sql(
            "SELECT m.*, e.name AS examname, g.name AS groupname, $student, $staff
               FROM {" . self::TABLE . "} m
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = m.examid
               JOIN {groups} g ON g.id = m.groupid
               JOIN {user} u ON u.id = m.userid
          LEFT JOIN {user} i ON i.id = m.invigilatorid
              WHERE $where
           ORDER BY m.sittingdate, m.starttime, u.firstname, u.lastname, m.id",
            $params
        );
        $now = time();
        return array_filter($rows, static function ($row) use ($window, $now) {
            $upcoming = $row->status === self::SCHEDULED && self::window($row)[1] > $now;
            return $window === 'all' || $upcoming === ($window === 'upcoming');
        });
    }

    /**
     * A student's makeups still to come, for the dashboards.
     *
     * @param int $userid
     * @return stdClass[] {exam, when, url}, soonest first
     */
    public static function upcoming_for(int $userid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT m.*, e.name AS examname
               FROM {" . self::TABLE . "} m
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = m.examid
              WHERE m.userid = :uid AND m.status = :status
           ORDER BY m.sittingdate, m.starttime, m.id",
            ['uid' => $userid, 'status' => self::SCHEDULED]
        );
        $out = [];
        foreach ($rows as $row) {
            if (self::window($row)[1] > time()) {
                $out[] = (object)[
                    'exam' => self::paper_label($row->examname, $row->part, $row->component),
                    'when' => self::when($row),
                    'url' => self::student_url($row),
                ];
            }
        }
        return $out;
    }

    /**
     * Where the student goes for this makeup: the quiz, or the makeups page.
     *
     * @param stdClass $row
     * @return \moodle_url
     */
    public static function student_url(stdClass $row): \moodle_url {
        return $row->mode === exam_schedule_engine::MODE_COMPUTER && $row->cmid
            ? new \moodle_url('/mod/quiz/view.php', ['id' => (int)$row->cmid])
            : new \moodle_url('/local/meetinghouse_transcript/exam_makeups.php');
    }

    /**
     * Day, start and place in one line, on the site's clock.
     *
     * @param stdClass $row
     * @return string Plain text
     */
    public static function when(stdClass $row): string {
        return get_string('notify_sitting_when', 'local_meetinghouse_transcript', (object)[
            'day' => userdate(
                (int)$row->sittingdate,
                get_string('strftimedaydate', 'langconfig'),
                \core_date::get_server_timezone()
            ),
            'start' => self::clock((int)$row->starttime),
            'place' => self::place($row) ?: get_string('notify_sitting_noroom', 'local_meetinghouse_transcript'),
        ]);
    }

    /**
     * The room, or the place typed in; empty when neither is set.
     *
     * @param stdClass $row
     * @return string Plain text
     */
    public static function place(stdClass $row): string {
        $place = trim((string)$row->roomname);
        if ($place === '' && $row->roomid) {
            $room = exam_schedule_engine::rooms()[(int)$row->roomid] ?? null;
            $place = $room ? exam_schedule_engine::room_label($room) : '';
        }
        return $place;
    }

    /**
     * Minutes from midnight as a clock time.
     *
     * @param int $minutes
     * @return string
     */
    public static function clock(int $minutes): string {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    /**
     * What the person scheduling should know about the quiz, though none of
     * it stops the makeup.
     *
     * @param stdClass $paper
     * @param int $cmid
     * @param int[] $userids
     * @return string[]
     */
    public static function cautions(stdClass $paper, int $cmid, array $userids): array {
        global $DB;

        $cm = self::quiz_module($cmid);
        if (!$cm) {
            return [];
        }
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], 'id, name, timeclose, grademethod', MUST_EXIST);
        $out = [];
        // A second paper left open lets the whole class read it.
        if ($cmid !== (int)$paper->cmid && (!$quiz->timeclose || $quiz->timeclose > time())) {
            $out[] = get_string('makeup_caution_open', 'local_meetinghouse_transcript', format_string($quiz->name));
        }
        $again = array_filter($userids, static fn($id) => self::attempts_used((int)$quiz->id, (int)$id) > 0);
        if ($again && in_array((int)$quiz->grademethod, [(int)QUIZ_GRADEAVERAGE, (int)QUIZ_ATTEMPTFIRST], true)) {
            $out[] = get_string('makeup_caution_grading', 'local_meetinghouse_transcript', (object)[
                'quiz' => format_string($quiz->name), 'method' => quiz_get_grading_option_name($quiz->grademethod)]);
        }
        return $out;
    }

    // The quiz.

    /**
     * Open the quiz to the student for this makeup, and note on the row what
     * was there before and what was written.
     *
     * @param stdClass $new The makeup, with its day, start and duration; changed in place
     * @param stdClass|null $row The same makeup as saved, when its override is being moved
     */
    private static function open_quiz(stdClass $new, ?stdClass $row): void {
        global $DB;

        $userid = (int)$new->userid;
        [$quiz, $context] = self::writable_quiz((int)$new->cmid);
        if (
            !\core_availability\info_module::is_user_visible((int)$new->cmid, $userid)
                || !has_capability('mod/quiz:attempt', $context, $userid)
        ) {
            throw self::refusal('makeup_err_noaccess', format_string($quiz->name));
        }

        $current = $DB->get_record('quiz_overrides', ['quiz' => $quiz->id, 'userid' => $userid]) ?: null;
        if ($row) {
            $prior = $row->overrideprior;
        } else {
            $prior = $current ? json_encode(self::fields($current)) : null;
        }
        // A student given longer than the class keeps the longer time; 0 is
        // no limit, and then the closing time alone ends the attempt.
        $extra = $prior !== null ? json_decode($prior)->timelimit : null;
        $limit = $new->duration * MINSECS;
        if ($extra !== null) {
            $limit = (int)$extra === 0 ? 0 : max($limit, (int)$extra);
            $new->duration = max($new->duration, (int)ceil($limit / MINSECS));
        }
        [$open, $close] = self::window($new);

        $effective = quiz_update_effective_access(clone $quiz, $userid);
        $allowed = (int)$effective->attempts;
        $needed = self::attempts_used((int)$quiz->id, $userid) + 1;
        $attempts = $allowed === 0 ? 0 : max($allowed, $needed);

        $form = [
            'quiz' => (int)$quiz->id,
            'userid' => $userid,
            'timeopen' => $open,
            'timeclose' => $close,
            'duedate' => empty($effective->duedate) ? null : 0,
            'timelimit' => $limit,
            'attempts' => $attempts,
            'password' => $current->password ?? null,
            'reason' => get_string('makeup_overridereason', 'local_meetinghouse_transcript'),
            'reasonformat' => FORMAT_PLAIN,
        ];
        if ($current) {
            $form['id'] = (int)$current->id;
        }
        $new->overrideid = (new override_manager($quiz, $context))->save_override($form);
        $new->overrideprior = $prior;
        $new->overridewritten = json_encode(self::fields(
            $DB->get_record('quiz_overrides', ['id' => $new->overrideid], '*', MUST_EXIST)
        ));

        // Moodle drops an override value that equals the quiz's own, and a
        // class override then fills the gap. What the student really gets is
        // read back, so a makeup is never announced with the wrong window.
        $got = quiz_update_effective_access(clone $quiz, $userid);
        if (
            (int)$got->timeopen !== $open || (int)$got->timeclose !== $close
                || (int)$got->timelimit !== $limit || (int)$got->attempts !== $attempts
        ) {
            throw self::refusal('makeup_err_classoverride', format_string($quiz->name));
        }
        exam_quiz_manager::log([
            'cmid' => (int)$new->cmid,
            'quizid' => (int)$quiz->id,
            'groupid' => (int)$new->groupid,
            'action' => 'makeup',
            'timeopen' => $open,
            'timeclose' => $close,
            'timelimit' => $limit,
            'detail' => 'user ' . $userid,
        ]);
    }

    /**
     * Take the makeup's override off the quiz: the one it replaced comes
     * back, or it is deleted. An override somebody has changed by hand since
     * is theirs, and stays.
     *
     * @param stdClass $row
     * @throws moodle_exception When somebody is writing on the quiz
     */
    private static function take_back(stdClass $row): void {
        global $DB;

        if (!$row->overrideid || !self::quiz_module((int)$row->cmid)) {
            return;
        }
        $current = $DB->get_record('quiz_overrides', ['id' => (int)$row->overrideid]);
        if (!$current || json_encode(self::fields($current)) !== $row->overridewritten) {
            return;
        }
        [$quiz, $context] = self::writable_quiz((int)$row->cmid);
        $manager = new override_manager($quiz, $context);
        if ($row->overrideprior !== null) {
            $manager->save_override(['id' => (int)$current->id, 'quiz' => (int)$quiz->id, 'userid' => (int)$row->userid,
                'password' => $current->password] + (array)json_decode($row->overrideprior));
        } else {
            $manager->delete_overrides([$current]);
        }
        exam_quiz_manager::log([
            'cmid' => (int)$row->cmid,
            'quizid' => (int)$quiz->id,
            'groupid' => (int)$row->groupid,
            'action' => 'makeupend',
            'detail' => 'user ' . (int)$row->userid,
        ]);
    }

    /**
     * A quiz an override may be written to now.
     *
     * @param int $cmid
     * @return array [quiz carrying cmid, module context]
     * @throws moodle_exception When it is gone, or somebody has an attempt open on it
     */
    private static function writable_quiz(int $cmid): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $cm = self::quiz_module($cmid);
        if (!$cm) {
            throw self::refusal('makeup_err_noquiz');
        }
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $quiz->cmid = (int)$cm->id;
        $live = exam_quiz_manager::live_attempts((int)$quiz->id);
        if ($live) {
            throw self::refusal('makeup_err_live', (object)['quiz' => format_string($quiz->name), 'count' => $live]);
        }
        return [$quiz, \context_module::instance((int)$cm->id)];
    }

    /**
     * Another makeup of the student on the same paper or the same quiz: one
     * still to come refuses this one, and one that is over is closed first,
     * so its override is not taken for the student's own.
     *
     * @param stdClass $new
     * @param int $exceptid The makeup being changed
     */
    private static function clear_earlier(stdClass $new, int $exceptid): void {
        global $DB;

        foreach ($DB->get_records(self::TABLE, ['userid' => $new->userid, 'status' => self::SCHEDULED]) as $other) {
            if (
                (int)$other->id === $exceptid
                    || (self::paper_key($other) !== self::paper_key($new) && (!$new->cmid || (int)$other->cmid !== $new->cmid))
            ) {
                continue;
            }
            if (self::window($other)[1] > time()) {
                throw self::refusal('makeup_err_already', self::when($other));
            }
            self::take_back($other);
            self::set_status($other, self::CLOSED);
        }
    }

    /**
     * The quiz's course module, or null when there is none any more.
     *
     * @param int $cmid
     * @return stdClass|null
     */
    private static function quiz_module(int $cmid): ?stdClass {
        global $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $cm = $cmid ? get_coursemodule_from_id('quiz', $cmid, 0, false, IGNORE_MISSING) : null;
        return $cm && !$cm->deletioninprogress ? $cm : null;
    }

    /**
     * Attempts the student has used on a quiz, previews apart.
     *
     * @param int $quizid
     * @param int $userid
     * @return int
     */
    private static function attempts_used(int $quizid, int $userid): int {
        global $DB;
        return $DB->count_records('quiz_attempts', ['quiz' => $quizid, 'userid' => $userid, 'preview' => 0]);
    }

    /**
     * The fields of an override a makeup sets. The password is left out: a
     * makeup never changes it, and it is not copied out of the quiz's table.
     *
     * @param stdClass $override
     * @return array
     */
    private static function fields(stdClass $override): array {
        $out = [];
        foreach (self::FIELDS as $field) {
            $value = $override->$field;
            $out[$field] = $value === null || $field === 'reason' ? $value : (int)$value;
        }
        return $out;
    }

    /**
     * Write a makeup's state.
     *
     * @param stdClass $row Changed in place
     * @param string $status
     * @param int $userid Who did it, 0 for the nightly task
     */
    private static function set_status(stdClass $row, string $status, int $userid = 0): void {
        global $DB;

        $row->status = $status;
        $row->overrideid = null;
        $row->timemodified = time();
        $update = ['id' => $row->id, 'status' => $status, 'overrideid' => null, 'timemodified' => $row->timemodified];
        if ($userid) {
            $update['usermodified'] = $userid;
        }
        $DB->update_record(self::TABLE, (object)$update);
    }

    /**
     * A moment as the exam schedule stores it: midnight of the day on the
     * site's clock, and minutes from midnight.
     *
     * @param int $time
     * @return int[]
     */
    private static function day_and_minutes(int $time): array {
        $date = new \DateTime('@' . $time);
        $date->setTimezone(\core_date::get_server_timezone_object());
        $minutes = (int)$date->format('G') * 60 + (int)$date->format('i');
        $date->setTime(0, 0, 0);
        return [$date->getTimestamp(), $minutes];
    }

    /**
     * A refusal the page prints.
     *
     * @param string $key
     * @param mixed $a
     * @return moodle_exception
     */
    private static function refusal(string $key, $a = null): moodle_exception {
        return new moodle_exception($key, 'local_meetinghouse_transcript', '', $a);
    }
}
