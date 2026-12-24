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
 * Exam schedule engine.
 *
 * Turns a cohort's program schedule into exam sittings and owns every
 * read and write on local_meetinghouse_transcript_exam_sittings and
 * local_meetinghouse_transcript_exam_invigilators.
 *
 * The exams are the rows of the cohort's exam scheme. The program
 * schedule only says when each one falls: an exam cell holding 2 means
 * the second exam of the scheme that week, and 2a / 2b split it over two
 * weeks (one exam, one weight, two sittings). Which sittings every exam
 * gets, and when in the week, comes from the exam timetable setting.
 *
 * The hub plugin is optional for this plugin, so every read of a hub table
 * is guarded and degrades to "no answer" rather than failing.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * Exam schedule engine.
 */
class exam_schedule_engine {
    /** Delivery modes. Only computer sittings are delivered by a quiz. */
    public const MODE_COMPUTER = 'computer';
    /** Paper sitting. */
    public const MODE_PAPER    = 'paper';
    /** Oral sitting. */
    public const MODE_ORAL     = 'oral';
    /** Every delivery mode. */
    public const MODES = [self::MODE_COMPUTER, self::MODE_PAPER, self::MODE_ORAL];

    /** Invigilator roles. */
    public const ROLE_PROCTOR  = 'proctor';
    /** Examiner invigilator role. */
    public const ROLE_EXAMINER = 'examiner';

    /** Fields the operator may hand-set. Regeneration never overwrites a
     *  field listed in a sitting's manualfields. */
    public const EDITABLE = ['sittingdate', 'starttime', 'duration', 'roomid',
        'roomname', 'mode', 'gradeentryid', 'gradecheckid'];

    /** Same tolerance the exam scheme engine uses for its weight check. */
    public const WEIGHT_TOLERANCE = 0.01;

    /** One computer sitting on the week's end date at the start of the
     *  class's first timeslot: the least a site needs to get going. */
    public const DEFAULT_TIMETABLE = 'EXAM|computer|0|slot1|60|0';

    // Timetable.

    /**
     * Parse exam timetable text.
     *
     * @param string $text
     * @return array [code => line object, error strings]
     */
    public static function parse_timetable(string $text): array {
        $lines = [];
        $errors = [];
        $n = 0;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $raw) {
            $n++;
            $line = trim($raw);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $ok = count($parts) === 6
                && preg_match('/^[A-Z0-9]{1,20}$/', $parts[0])
                && in_array($parts[1], self::MODES, true)
                && preg_match('/^-?\d{1,2}$/', $parts[2])
                && preg_match('/^(?:([01]?\d|2[0-3]):([0-5]\d)|slot([1-9]\d?))$/', $parts[3])
                && preg_match('/^\d{1,3}$/', $parts[4])
                && in_array($parts[5], ['0', '1'], true);
            if (!$ok) {
                $errors[] = get_string(
                    'sched_err_timetable_line',
                    'local_meetinghouse_transcript',
                    (object)['line' => $n, 'text' => $line]
                );
                continue;
            }
            if (isset($lines[$parts[0]])) {
                $errors[] = get_string(
                    'sched_err_timetable_dupe',
                    'local_meetinghouse_transcript',
                    (object)['line' => $n, 'text' => $parts[0]]
                );
                continue;
            }
            $spec = new stdClass();
            $spec->code = $parts[0];
            $spec->mode = $parts[1];
            $spec->dayoffset = (int)$parts[2];
            $spec->slot = null;
            $spec->start = null;
            if (strpos($parts[3], 'slot') === 0) {
                $spec->slot = (int)substr($parts[3], 4);
            } else {
                $spec->start = self::parse_clock($parts[3]);
            }
            $spec->duration = (int)$parts[4];
            $spec->perstudent = (int)$parts[5];
            $lines[$spec->code] = $spec;
        }
        return [$lines, $errors];
    }

    /**
     * The site's exam timetable. Bad lines are skipped here and reported
     * by the page, so one typo does not stop the whole schedule.
     *
     * @return array [code => line object, error strings]
     */
    public static function timetable(): array {
        $text = get_config('local_meetinghouse_transcript', 'examtimetable');
        if ($text === false || trim((string)$text) === '') {
            $text = self::DEFAULT_TIMETABLE;
        }
        return self::parse_timetable((string)$text);
    }

    /**
     * "HH:MM" to minutes from midnight.
     *
     * @param string|null $clock
     * @return int|null
     */
    public static function parse_clock(?string $clock): ?int {
        if ($clock === null || !preg_match('/^\s*(\d{1,2}):(\d{2})/', $clock, $m)) {
            return null;
        }
        return ((int)$m[1] * 60) + (int)$m[2];
    }

    // Program schedule.

    /**
     * Read the exam cells of a cohort's program schedule.
     *
     * Book, level and content cells are free text and never parsed; only
     * the exam cell carries meaning, and anything in it that is not an
     * exam number is reported rather than guessed at.
     *
     * @param int $cohortid
     * @return array|null null when the cohort has no schedule, else a
     *                    list of tracks: {index, name, entries[], bad[]}
     */
    public static function derive_for_cohort(int $cohortid): ?array {
        global $DB;

        $record = $DB->get_record('local_meetinghouse_transcript_schedules', ['cohortid' => $cohortid]);
        if (!$record) {
            return null;
        }
        $data = json_decode((string)$record->scheduledata, true);
        if (!is_array($data) || empty($data['weeks'])) {
            return null;
        }
        $names = array_values((array)($data['tracks'] ?? []));
        $count = count($names);
        foreach ($data['weeks'] as $week) {
            $count = max($count, count((array)($week['tracks'] ?? [])));
        }

        $tracks = [];
        for ($i = 0; $i < $count; $i++) {
            $tracks[$i] = (object)[
                'index' => $i,
                'name' => trim((string)($names[$i] ?? '')) !== ''
                    ? trim((string)$names[$i]) : (string)($i + 1),
                'entries' => [],
                'bad' => [],
            ];
        }

        $lastday = \local_meetinghouse_core\teaching_week::last_day();
        $lastdayname = self::weekday_name($lastday);
        foreach ($data['weeks'] as $w => $week) {
            $weeklabel = trim((string)($week['week'] ?? '')) !== ''
                ? trim((string)$week['week']) : (string)($w + 1);
            // The stored key is 'thursday' from the original format; it holds
            // the date of the teaching week's last day.
            $thursday = trim((string)($week['thursday'] ?? ''));
            $anchor = self::parse_date($thursday);
            // An exam week whose date is missing, cannot be read, or does
            // not fall on the week's last teaching day, is reported on each
            // track that sits an exam in it; otherwise its sittings would
            // simply come out undated or on the wrong days with nothing in
            // the check list.
            $datefault = null;
            if ($thursday === '') {
                $datefault = 'nodate';
            } else if ($anchor === null) {
                $datefault = 'baddate';
            } else if ($anchor !== null && self::weekday($anchor) !== $lastday) {
                $datefault = 'notthursday';
                $anchor = null;
            }
            foreach ((array)($week['tracks'] ?? []) as $i => $cell) {
                $exam = trim((string)($cell['exam'] ?? ''));
                if ($exam === '' || !isset($tracks[$i])) {
                    continue;
                }
                if (!preg_match('/^\s*(\d+)\s*([ab])?\s*$/i', $exam, $m) || (int)$m[1] < 1) {
                    $tracks[$i]->bad[] = (object)['week' => $weeklabel, 'cell' => $exam];
                    continue;
                }
                if ($datefault !== null) {
                    $tracks[$i]->bad[] = (object)['week' => $weeklabel, 'cell' => $thursday, 'kind' => $datefault,
                        'day' => $lastdayname];
                }
                $percent = trim((string)($cell['percent'] ?? ''));
                $percent = rtrim($percent, '% ');
                $tracks[$i]->entries[] = (object)[
                    'examnumber' => (int)$m[1],
                    'part' => strtolower($m[2] ?? ''),
                    'week' => $weeklabel,
                    'anchor' => $anchor,
                    'content' => trim((string)($cell['content'] ?? '')),
                    'level' => trim((string)($cell['level'] ?? '')),
                    'percent' => is_numeric($percent) ? (float)$percent : null,
                    'cell' => $exam,
                ];
            }
        }
        return array_values($tracks);
    }

    /**
     * A schedule date cell to local midnight in the site timezone.
     *
     * @param string $text
     * @return int|null
     */
    public static function parse_date(string $text): ?int {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        $tz = \core_date::get_server_timezone_object();
        // Numeric cells are read against a fixed list, day first: left to
        // DateTime, 05/11/2026 is May and 29/10/2026 is nothing at all.
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $text, $tz);
            $errors = \DateTime::getLastErrors();
            if ($date && (!$errors || (!$errors['warning_count'] && !$errors['error_count']))) {
                return self::sane_year($date);
            }
        }
        if (!preg_match('/[a-z]/i', $text)) {
            return null;
        }
        try {
            $date = new \DateTime($text, $tz);
        } catch (\Exception $e) {
            return null;
        }
        $date->setTime(0, 0, 0);
        return self::sane_year($date);
    }

    /**
     * A parsed cell is only a date when its year is one a program can run
     * in: the Y format takes 29/10/26 as the year 26, which would otherwise
     * date a sitting eighteen centuries ago without a word in the check list.
     *
     * @param \DateTime $date
     * @return int|null
     */
    private static function sane_year(\DateTime $date): ?int {
        $year = (int)$date->format('Y');
        if ($year < 1970 || $year > 2100) {
            return null;
        }
        return $date->getTimestamp();
    }

    /**
     * Shift a midnight timestamp by whole days in the site timezone, so a
     * daylight saving change inside the offset does not move the day.
     *
     * @param int $midnight
     * @param int $days
     * @return int
     */
    private static function add_days(int $midnight, int $days): int {
        if (!$days) {
            return $midnight;
        }
        $date = new \DateTime('@' . $midnight);
        $date->setTimezone(\core_date::get_server_timezone_object());
        $date->modify(($days > 0 ? '+' : '') . $days . ' days');
        $date->setTime(0, 0, 0);
        return $date->getTimestamp();
    }

    /**
     * Full name of a weekday in the viewer's language.
     *
     * @param int $dow 0 = Sunday to 6 = Saturday
     * @return string
     */
    public static function weekday_name(int $dow): string {
        $keys = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
        return get_string($keys[$dow % 7], 'calendar');
    }

    /**
     * Weekday (0 = Sunday) of a timestamp in the site timezone.
     *
     * @param int $time
     * @return int
     */
    private static function weekday(int $time): int {
        $date = new \DateTime('@' . $time);
        $date->setTimezone(\core_date::get_server_timezone_object());
        return (int)$date->format('w');
    }

    // Cohort structure.

    /**
     * Every group the cohort's exam schemes cover, with the track it is on.
     *
     * A schedule with one track needs no placing: every class follows it.
     *
     * @param int $cohortid
     * @param int $trackcount Tracks in the program schedule
     * @return array groupid => {linkid, groupid, groupname, courseid, schemeid, track, effectivetrack}
     */
    public static function scheme_groups(int $cohortid, int $trackcount): array {
        global $DB;

        $sql = "SELECT sg.id AS linkid, sg.groupid, sg.schemeid, sg.track,
                       g.name AS groupname, g.courseid
                  FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                  JOIN {groups} g ON g.id = sg.groupid
                 WHERE s.cohortid = :cohortid
              ORDER BY g.name";
        $out = [];
        foreach ($DB->get_records_sql($sql, ['cohortid' => $cohortid]) as $row) {
            $track = $row->track === null ? null : (int)$row->track;
            if ($track === null && $trackcount === 1) {
                $track = 0;
            }
            if ($track !== null && $track >= $trackcount) {
                $track = null;
            }
            $row->effectivetrack = $track;
            $out[(int)$row->groupid] = $row;
        }
        return $out;
    }

    /**
     * Exams of each scheme of a cohort, in scheme order.
     *
     * @param int $cohortid
     * @return array schemeid => stdClass[] (0-based, so exam N is [N - 1])
     */
    public static function scheme_exams(int $cohortid): array {
        global $DB;

        $out = [];
        foreach ($DB->get_records('local_meetinghouse_transcript_exam_schemes', ['cohortid' => $cohortid], 'id') as $scheme) {
            $out[(int)$scheme->id] = exam_scheme_engine::get_exams((int)$scheme->id);
        }
        return $out;
    }

    // Planning.

    /**
     * The sittings one schedule entry implies for one group.
     *
     * @param stdClass $exam      Scheme exam row
     * @param stdClass $entry     Schedule entry from derive_for_cohort()
     * @param int      $groupid
     * @param array    $timetable From timetable()
     * @return stdClass[]
     */
    public static function plan_sittings(
        stdClass $exam,
        stdClass $entry,
        int $groupid,
        array $timetable
    ): array {
        $out = [];
        foreach ($timetable as $spec) {
            $date = $entry->anchor !== null ? self::add_days((int)$entry->anchor, $spec->dayoffset) : null;
            [$entryid, $checkid] = $date ? self::suggest_staff($groupid, $date) : [null, null];

            $sitting = new stdClass();
            $sitting->examid = (int)$exam->id;
            $sitting->groupid = $groupid;
            $sitting->part = $entry->part;
            $sitting->component = $spec->code;
            $sitting->mode = $spec->mode;
            $sitting->sittingdate = $date;
            $sitting->starttime = $spec->slot !== null ? self::slot_start($groupid, $spec->slot) : $spec->start;
            $sitting->duration = $spec->duration;
            $sitting->perstudent = $spec->perstudent;
            // An oral exam runs in the class's own room. A computer or
            // paper sitting needs a lab or a hall, which the class record
            // cannot answer, so those are left for the operator.
            $sitting->roomid = $spec->mode === self::MODE_ORAL ? self::class_roomid($groupid) : null;
            $sitting->roomname = null;
            $sitting->gradeentryid = $entryid;
            $sitting->gradecheckid = $checkid;
            $sitting->status = 'draft';
            $out[] = $sitting;
        }
        return $out;
    }

    /**
     * Every sitting the program schedule implies for a cohort.
     *
     * @param int $cohortid
     * @return array|null [planned sittings keyed examid|groupid|part|component,
     *                    derived tracks, scheme groups, scheme exams], null without a schedule
     */
    public static function plan_cohort(int $cohortid): ?array {
        $tracks = self::derive_for_cohort($cohortid);
        if ($tracks === null) {
            return null;
        }
        [$timetable] = self::timetable();
        $groups = self::scheme_groups($cohortid, count($tracks));
        $exams = self::scheme_exams($cohortid);

        $planned = [];
        foreach ($groups as $groupid => $group) {
            if ($group->effectivetrack === null) {
                continue;
            }
            $schemeexams = $exams[(int)$group->schemeid] ?? [];
            foreach ($tracks[$group->effectivetrack]->entries as $entry) {
                $exam = $schemeexams[$entry->examnumber - 1] ?? null;
                if (!$exam) {
                    continue;
                }
                foreach (self::plan_sittings($exam, $entry, $groupid, $timetable) as $sitting) {
                    $sitting->examnumber = $entry->examnumber;
                    $sitting->content = $entry->content;
                    $key = self::key($sitting);
                    if (!isset($planned[$key])) {
                        $planned[$key] = $sitting;
                    }
                }
            }
        }
        return [$planned, $tracks, $groups, $exams];
    }

    /**
     * Identity of a sitting.
     *
     * @param stdClass $sitting
     * @return string
     */
    public static function key(stdClass $sitting): string {
        return (int)$sitting->examid . '|' . (int)$sitting->groupid . '|'
            . (string)$sitting->part . '|' . (string)$sitting->component;
    }

    /**
     * Saved sittings of a cohort's scheme exams.
     *
     * @param int $cohortid
     * @return array key => sitting row (with groupname)
     */
    public static function saved_sittings(int $cohortid): array {
        global $DB;

        $sql = "SELECT st.*, g.name AS groupname
                  FROM {local_meetinghouse_transcript_exam_sittings} st
                  JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                  JOIN {groups} g ON g.id = st.groupid
                 WHERE s.cohortid = :cohortid";
        $out = [];
        foreach ($DB->get_records_sql($sql, ['cohortid' => $cohortid]) as $row) {
            $out[self::key($row)] = $row;
        }
        return $out;
    }

    /**
     * Build or refresh the whole exam schedule for a cohort.
     *
     * Idempotent: existing sittings keep every hand-set field, and saved
     * sittings the schedule no longer implies are marked orphaned, never
     * deleted, because the operator may already have staffed them.
     *
     * @param int $cohortid
     * @return array [created, updated, preserved]
     */
    public static function generate_for_cohort(int $cohortid): array {
        $plan = self::plan_cohort($cohortid);
        if ($plan === null) {
            return [0, 0, 0, 0, 0, 0];
        }
        return self::sync_sittings($plan[0], self::saved_sittings($cohortid));
    }

    /**
     * Persist planned sittings against the saved ones.
     *
     * @param array $planned  key => planned sitting
     * @param array $existing key => saved row
     * @return array [created, updated, preserved, unconfirmed, windows moved, windows left for Exam settings]
     */
    public static function sync_sittings(array $planned, array $existing): array {
        global $DB;

        $now = time();
        $created = 0;
        $updated = 0;
        $preserved = 0;
        $unconfirmed = 0;
        $windows = 0;
        $kept = 0;
        $fields = ['examid', 'groupid', 'part', 'component', 'mode', 'sittingdate', 'starttime',
            'duration', 'perstudent', 'roomid', 'roomname', 'gradeentryid', 'gradecheckid', 'status'];

        foreach ($planned as $key => $sitting) {
            if (!isset($existing[$key])) {
                $record = new stdClass();
                foreach ($fields as $field) {
                    $record->$field = $sitting->$field;
                }
                $record->cmid = null;
                $record->manualfields = '';
                $record->notes = null;
                $record->timecreated = $now;
                $record->timemodified = $now;
                $record->id = $DB->insert_record('local_meetinghouse_transcript_exam_sittings', $record);
                self::apply_default_invigilators($record);
                exam_quiz_manager::bind_sitting($record);
                $created++;
                continue;
            }

            $row = $existing[$key];
            unset($existing[$key]);
            $before = clone $row;
            $movedconfirmed = false;
            $manual = self::manual_list($row);
            // Staff follow the day the sitting will actually have, which is
            // the hand-set date when there is one, and never put a hand-set
            // grade entry on the check as well.
            $probe = clone $row;
            if (!in_array('sittingdate', $manual, true)) {
                $probe->sittingdate = $sitting->sittingdate;
            }
            [$sitting->gradeentryid, $sitting->gradecheckid] = self::staff_for($probe);
            // The class room goes only on an oral sitting, judged on the
            // mode the sitting will actually have, and never over a place
            // somebody typed.
            $mode = in_array('mode', $manual, true) ? (string)$row->mode : (string)$sitting->mode;
            $typed = trim((string)(in_array('roomname', $manual, true) ? $row->roomname : $sitting->roomname)) !== '';
            $sitting->roomid = ($mode === self::MODE_ORAL && !$typed) ? self::class_roomid((int)$row->groupid) : null;
            $dirty = false;
            $moved = false;
            $oldmode = (string)$row->mode;
            foreach (self::EDITABLE as $field) {
                if (in_array($field, $manual, true)) {
                    $preserved++;
                    continue;
                }
                if ($row->$field != $sitting->$field) {
                    $row->$field = $sitting->$field;
                    $dirty = true;
                    if (in_array($field, ['sittingdate', 'starttime', 'duration', 'mode'], true)) {
                        $moved = true;
                    }
                }
            }
            // A confirmed sitting the schedule moved is a different sitting:
            // it needs confirming again, and the quiz settings applied for the
            // old day no longer fit, which the Exam settings page then shows.
            if ($moved && $row->status === 'confirmed') {
                $row->status = 'draft';
                $unconfirmed++;
                $movedconfirmed = true;
            }
            // The quiz follows the mode, as it does on Save all: a sitting
            // that leaves computer drops its quiz rather than carrying one
            // it no longer delivers, and one that comes back is rebound.
            if ($oldmode !== (string)$row->mode && !empty($row->cmid)) {
                $row->cmid = null;
                $dirty = true;
            }
            if ((int)$row->perstudent !== (int)$sitting->perstudent) {
                $row->perstudent = $sitting->perstudent;
                $dirty = true;
            }
            // Back in the schedule after being dropped from it.
            if ($row->status === 'orphaned') {
                $row->status = 'draft';
                $dirty = true;
            }
            if ($dirty) {
                $row->timemodified = $now;
                unset($row->groupname);
                $DB->update_record('local_meetinghouse_transcript_exam_sittings', $row);
                $updated++;
                // A moved sitting went back to draft and is told on its next
                // confirm; one still confirmed may have taken a new class room.
                notify::sitting_safe(notify::sitting_state($before), (int)$row->id);
            }
            // Re-run on every sync so a sitting whose date moved to a
            // different weekday picks up that day's teachers, and counted,
            // so a staffing change is not reported as nothing updated.
            if (self::apply_default_invigilators($row) && !$dirty) {
                $updated++;
            }
            exam_quiz_manager::bind_sitting($row);
            // The window applied to the quiz for the old day was this sitting's:
            // it follows the move, as Exam settings would set it, or is left
            // for that page when attempts are in progress or the quiz changed.
            if ($movedconfirmed && !empty($before->cmid)) {
                $outcome = (int)$row->cmid === (int)$before->cmid ? self::move_quiz_window($before, $row) : -1;
                if ($outcome === 1) {
                    $windows++;
                } else if ($outcome === -1) {
                    $kept++;
                }
            }
        }

        foreach ($existing as $orphan) {
            if ($orphan->status !== 'orphaned') {
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'status', 'orphaned', ['id' => $orphan->id]);
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'timemodified', $now, ['id' => $orphan->id]);
            }
        }

        return [$created, $updated, $preserved, $unconfirmed, $windows, $kept];
    }

    /**
     * Move a quiz's window with the sitting it was applied for, as the Exam
     * settings page would set it for the new day: the default lead and lag
     * around the new start, the time limit and password kept. Logged like a
     * write from that page.
     *
     * @param stdClass $before The sitting as it was
     * @param stdClass $after  The sitting as it is now, on the same quiz
     * @return int 1 moved; 0 the quiz's window was not this sitting's; -1 left, attempts in progress
     */
    public static function move_quiz_window(stdClass $before, stdClass $after): int {
        global $DB;

        $cm = get_coursemodule_from_id('quiz', (int)$after->cmid, 0, false, IGNORE_MISSING);
        if (!$cm || $cm->deletioninprogress) {
            return 0;
        }
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance]);
        if (!$quiz || !exam_quiz_manager::configured_for($quiz, $before)) {
            return 0;
        }
        if (exam_quiz_manager::live_attempts((int)$quiz->id) > 0) {
            return -1;
        }
        [$open, $close] = exam_quiz_manager::default_window($after);
        if (!$open) {
            return 0;
        }
        $settings = [
            'timeopen'  => $open,
            'timeclose' => $close,
            'timelimit' => (int)$quiz->timelimit,
            'password'  => (string)$quiz->password,
        ];
        if (exam_quiz_manager::write_quiz_settings($quiz, $cm, $settings)) {
            exam_quiz_manager::log([
                'sittingid'   => (int)$after->id,
                'cmid'        => (int)$cm->id,
                'quizid'      => (int)$quiz->id,
                'groupid'     => (int)$after->groupid,
                'action'      => 'settings',
                'timeopen'    => $open,
                'timeclose'   => $close,
                'timelimit'   => (int)$quiz->timelimit ?: null,
                'passwordset' => (string)$quiz->password !== '' ? 1 : 0,
                'detail'      => 'moved with the sitting by the schedule regeneration',
            ]);
        }
        return 1;
    }

    /**
     * Set every sitting of a cohort aside as orphaned, as a schedule that no
     * longer exists implies none of them.
     *
     * @param int $cohortid
     * @return int Sittings orphaned
     */
    public static function orphan_cohort(int $cohortid): int {
        global $DB;
        $now = time();
        $n = 0;
        foreach (self::saved_sittings($cohortid) as $row) {
            if ($row->status !== 'orphaned') {
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'status', 'orphaned', ['id' => $row->id]);
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'timemodified', $now, ['id' => $row->id]);
                $n++;
            }
        }
        return $n;
    }


    /**
     * Hand-set fields of a sitting.
     *
     * @param stdClass $sitting
     * @return string[]
     */
    public static function manual_list(stdClass $sitting): array {
        return array_values(array_filter(explode(',', (string)($sitting->manualfields ?? ''))));
    }

    /**
     * Record that a field was hand-set, so regeneration leaves it alone.
     *
     * @param stdClass $sitting
     * @param string   $field
     */
    public static function mark_manual(stdClass $sitting, string $field): void {
        $manual = self::manual_list($sitting);
        if (!in_array($field, $manual, true)) {
            $manual[] = $field;
        }
        $sitting->manualfields = implode(',', $manual);
    }

    /**
     * Delete orphaned sittings of a cohort that carry no hand-set work.
     * Never called by regeneration; the page leaves orphans visible.
     *
     * @param int $cohortid
     * @return array [deleted, kept]
     */
    public static function purge_orphans(int $cohortid): array {
        global $DB;

        $deleted = 0;
        $kept = 0;
        foreach (self::saved_sittings($cohortid) as $row) {
            if ($row->status !== 'orphaned') {
                continue;
            }
            if (trim((string)$row->manualfields) !== '') {
                $kept++;
                continue;
            }
            $DB->delete_records('local_meetinghouse_transcript_exam_invigilators', ['sittingid' => $row->id]);
            $DB->delete_records('local_meetinghouse_transcript_exam_sittings', ['id' => $row->id]);
            $deleted++;
        }
        return [$deleted, $kept];
    }

    // Staffing.

    /**
     * Invigilator role for a sitting's mode.
     *
     * @param string $mode
     * @return string
     */
    public static function role_for_mode(string $mode): string {
        return $mode === self::MODE_ORAL ? self::ROLE_EXAMINER : self::ROLE_PROCTOR;
    }

    /**
     * Put the teachers rostered to the class that day on the sitting.
     *
     * Replaces the list, so a sitting moved to another weekday drops the old
     * day's teachers and a mode change moves everyone to the new role.
     * Once the list has been set by hand its people are kept, so a
     * deliberate removal is not undone by the next regeneration, and a
     * sitting with no date has no rota to take; in both cases only their
     * duty follows a mode change.
     *
     * @param stdClass $sitting
     * @return bool Whether the list or its roles were written
     */
    public static function apply_default_invigilators(stdClass $sitting): bool {
        global $DB;

        if (empty($sitting->id)) {
            return false;
        }
        $role = self::role_for_mode((string)$sitting->mode);
        $existing = $DB->get_records(
            'local_meetinghouse_transcript_exam_invigilators',
            ['sittingid' => $sitting->id],
            'userid',
            'id, userid, role'
        );
        $samerole = !array_filter($existing, static fn($r) => $r->role !== $role);
        $current = array_map(static fn($r) => (int)$r->userid, array_values($existing));
        if (in_array('invigilators', self::manual_list($sitting), true) || empty($sitting->sittingdate)) {
            if ($samerole) {
                return false;
            }
            self::set_invigilators((int)$sitting->id, $current, $role);
            return true;
        }
        $rostered = self::rostered_on((int)$sitting->groupid, (int)$sitting->sittingdate);
        sort($rostered);
        if ($current === $rostered && $samerole) {
            return false;
        }
        self::set_invigilators((int)$sitting->id, $rostered, $role);
        return true;
    }

    /**
     * Replace the invigilator list on a sitting.
     *
     * @param int    $sittingid
     * @param int[]  $userids
     * @param string $role
     */
    public static function set_invigilators(
        int $sittingid,
        array $userids,
        string $role = self::ROLE_PROCTOR
    ): void {
        global $DB;

        $DB->delete_records('local_meetinghouse_transcript_exam_invigilators', ['sittingid' => $sittingid]);
        $now = time();
        foreach (array_unique(array_filter(array_map('intval', $userids))) as $userid) {
            $DB->insert_record('local_meetinghouse_transcript_exam_invigilators', (object)[
                'sittingid' => $sittingid,
                'userid' => $userid,
                'role' => $role,
                'timecreated' => $now,
            ]);
        }
    }

    /**
     * Invigilators for a set of sittings.
     *
     * @param int[] $sittingids
     * @return array sittingid => records carrying every name field
     */
    public static function invigilators_for(array $sittingids): array {
        global $DB;

        $sittingids = array_values(array_filter(array_map('intval', $sittingids)));
        if (!$sittingids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($sittingids, SQL_PARAMS_NAMED);
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $sql = "SELECT i.id, i.sittingid, i.userid, i.role, $namefields
                  FROM {local_meetinghouse_transcript_exam_invigilators} i
                  JOIN {user} u ON u.id = i.userid
                 WHERE i.sittingid $insql
              ORDER BY u.firstname, u.lastname";
        $out = [];
        foreach ($DB->get_records_sql($sql, $params) as $row) {
            $out[(int)$row->sittingid][] = $row;
        }
        return $out;
    }

    /**
     * SQL fragment matching hub schedule rows for a group, whether the
     * row names the group directly or only through its class.
     *
     * @return string
     */
    private static function group_rows_sql(): string {
        return "(s.groupid = :g1 OR s.classid IN (SELECT c.id FROM {local_meetinghouse_hub_classes} c WHERE c.groupid = :g2))
                AND s.effectivefrom <= :d1
                AND (s.effectiveto IS NULL OR s.effectiveto = 0 OR s.effectiveto >= :d2)";
    }

    /**
     * Teachers rostered to a group on the weekday a date falls on.
     *
     * @param int $groupid
     * @param int $date
     * @return int[]
     */
    public static function rostered_on(int $groupid, int $date): array {
        global $DB;

        $dbman = $DB->get_manager();
        if (
            !$date || !$dbman->table_exists('local_meetinghouse_hub_schedule')
            || !$dbman->table_exists('local_meetinghouse_hub_classes')
        ) {
            return [];
        }
        $sql = "SELECT DISTINCT s.userid
                  FROM {local_meetinghouse_hub_schedule} s
                  JOIN {user} u ON u.id = s.userid AND u.deleted = 0
                 WHERE s.dayofweek = :dow AND " . self::group_rows_sql() . "
              ORDER BY s.userid";
        $records = $DB->get_records_sql($sql, ['dow' => self::weekday($date), 'g1' => $groupid,
            'g2' => $groupid, 'd1' => $date, 'd2' => \local_meetinghouse_core\schedule_day::midnight($date)]);
        return array_map('intval', array_keys($records));
    }

    /**
     * Teachers rostered to a group on any day around a date.
     *
     * @param int $groupid
     * @param int $date
     * @return int[]
     */
    public static function group_teachers(int $groupid, int $date): array {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_meetinghouse_hub_schedule') || !$dbman->table_exists('local_meetinghouse_hub_classes')) {
            return [];
        }
        $date = $date ?: time();
        $sql = "SELECT DISTINCT s.userid
                  FROM {local_meetinghouse_hub_schedule} s
                  JOIN {user} u ON u.id = s.userid AND u.deleted = 0
                 WHERE " . self::group_rows_sql() . "
              ORDER BY s.userid";
        $records = $DB->get_records_sql($sql, ['g1' => $groupid, 'g2' => $groupid,
            'd1' => $date, 'd2' => \local_meetinghouse_core\schedule_day::midnight($date)]);
        return array_map('intval', array_keys($records));
    }

    /**
     * Grade entry and check for a sitting on its own date.
     *
     * A person set by hand stays, and nobody set by hand for one duty is
     * suggested for the other as well.
     *
     * @param stdClass $sitting Carrying groupid, sittingdate, gradeentryid, gradecheckid, manualfields
     * @return array [gradeentryid, gradecheckid]
     */
    public static function staff_for(stdClass $sitting): array {
        $manual = self::manual_list($sitting);
        $date = (int)$sitting->sittingdate;
        [$entry, $check] = $date ? self::suggest_staff((int)$sitting->groupid, $date) : [null, null];
        if (in_array('gradeentryid', $manual, true)) {
            $entry = !empty($sitting->gradeentryid) ? (int)$sitting->gradeentryid : null;
            $others = array_values(array_diff(
                self::group_teachers((int)$sitting->groupid, $date),
                $entry ? [$entry] : []
            ));
            $check = $others ? reset($others) : null;
        }
        if (in_array('gradecheckid', $manual, true)) {
            $check = !empty($sitting->gradecheckid) ? (int)$sitting->gradecheckid : null;
            if (!in_array('gradeentryid', $manual, true) && $check !== null && $entry === $check) {
                $onday = array_values(array_diff(
                    $date ? self::rostered_on((int)$sitting->groupid, $date) : [],
                    [$check]
                ));
                $entry = $onday ? reset($onday) : null;
            }
        }
        return [$entry, $check];
    }

    /**
     * Grade entry is whoever is rostered that day; grade check is another
     * teacher of the class. Nulls when the roster does not answer.
     *
     * @param int $groupid
     * @param int $date
     * @return array [gradeentryid, gradecheckid]
     */
    public static function suggest_staff(int $groupid, int $date): array {
        $onday = self::rostered_on($groupid, $date);
        $entry = $onday ? reset($onday) : null;
        $others = array_values(array_diff(self::group_teachers($groupid, $date), $entry ? [$entry] : []));
        return [$entry, $others ? reset($others) : null];
    }

    /**
     * Who the staff pickers offer: the whole active roster for a site admin;
     * for a school's lead, the school's own people (members through the tenant
     * list) who hold a teaching or staff role anywhere, or sit on the roster.
     *
     * The save path checks a post against the same list, so the school rule
     * does not live in the select markup alone.
     *
     * @param bool $scoped Limit to the editor's schools
     * @return array id => user record with name fields
     */
    public static function pickable_staff(bool $scoped): array {
        global $DB;
        static $cache = [];

        if (isset($cache[(int)$scoped])) {
            return $cache[(int)$scoped];
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rostertable = $DB->get_manager()->table_exists('local_meetinghouse_hub_roster');
        $faculty = [];
        if ($scoped) {
            $schoolids = tenant_context::current()->get_tenant_ids();
            if ($schoolids) {
                [$insql, $params] = $DB->get_in_or_equal($schoolids, SQL_PARAMS_NAMED, 'sch');
                $staffroles = ['editingteacher', 'teacher', 'manager', 'coursecreator'];
                [$rolesql, $roleparams] = $DB->get_in_or_equal($staffroles, SQL_PARAMS_NAMED, 'arch');
                $onroster = $rostertable
                    ? "OR EXISTS (SELECT 1 FROM {local_meetinghouse_hub_roster} r
                                          WHERE r.userid = u.id AND r.status = 'active')" : '';
                $sql = "SELECT u.id, $namefields
                          FROM {user} u
                         WHERE u.deleted = 0
                           AND EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_tenant_users} tu
                                        WHERE tu.userid = u.id AND tu.tenantid $insql)
                           AND (EXISTS (SELECT 1 FROM {role_assignments} ra
                                          JOIN {role} ro ON ro.id = ra.roleid
                                         WHERE ra.userid = u.id AND ro.archetype $rolesql) $onroster)
                      ORDER BY u.firstname, u.lastname";
                $faculty = $DB->get_records_sql($sql, $params + $roleparams);
            }
        } else if ($rostertable) {
            $sql = "SELECT u.id, $namefields
                      FROM {local_meetinghouse_hub_roster} r
                      JOIN {user} u ON u.id = r.userid
                     WHERE r.status = :status AND u.deleted = 0
                  ORDER BY u.firstname, u.lastname";
            $faculty = $DB->get_records_sql($sql, ['status' => 'active']);
        }
        $cache[(int)$scoped] = $faculty;
        return $faculty;
    }

    /**
     * Is this user teaching anything today, by the hub roster?
     *
     * @param int $userid
     * @return bool
     */
    public static function is_rostered_staff(int $userid): bool {
        global $DB;

        if (!$DB->get_manager()->table_exists('local_meetinghouse_hub_schedule')) {
            return false;
        }
        $now = time();
        return $DB->record_exists_select(
            'local_meetinghouse_hub_schedule',
            'userid = :uid AND effectivefrom <= :n1 AND (effectiveto IS NULL OR effectiveto = 0 OR effectiveto >= :n2)',
            ['uid' => $userid, 'n1' => $now, 'n2' => \local_meetinghouse_core\schedule_day::today()]
        );
    }

    // Classes and rooms.

    /**
     * The active hub class of a group.
     *
     * @param int $groupid
     * @return stdClass|null
     */
    public static function class_for_group(int $groupid): ?stdClass {
        global $DB;

        static $cache = [];
        if (array_key_exists($groupid, $cache)) {
            return $cache[$groupid];
        }
        $class = null;
        if ($groupid && $DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            $class = $DB->get_record_select(
                'local_meetinghouse_hub_classes',
                'groupid = :g AND status = :s',
                ['g' => $groupid, 's' => 'active'],
                '*',
                IGNORE_MULTIPLE
            ) ?: null;
        }
        $cache[$groupid] = $class;
        return $class;
    }

    /**
     * The room the group's class normally meets in.
     *
     * @param int $groupid
     * @return int|null
     */
    public static function class_roomid(int $groupid): ?int {
        $class = self::class_for_group($groupid);
        return $class && !empty($class->roomid) ? (int)$class->roomid : null;
    }

    /**
     * Start of the Nth timeslot of the class's shift.
     *
     * @param int $groupid
     * @param int $n 1-based
     * @return int|null Minutes from midnight
     */
    public static function slot_start(int $groupid, int $n): ?int {
        global $DB;

        static $cache = [];
        $key = $groupid . '|' . $n;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $result = null;
        $class = self::class_for_group($groupid);
        if ($class && $class->shiftid && $DB->get_manager()->table_exists('local_meetinghouse_hub_timeslots')) {
            $slots = array_values($DB->get_records(
                'local_meetinghouse_hub_timeslots',
                ['shiftid' => $class->shiftid],
                'sortorder, starttime',
                'id, starttime, sortorder'
            ));
            if (isset($slots[$n - 1])) {
                $result = self::parse_clock($slots[$n - 1]->starttime);
            }
        }
        $cache[$key] = $result;
        return $result;
    }

    /**
     * Rooms an exam can be put in: labs first inside each building, rooms
     * marked other and every room of a mock building left out.
     *
     * @return array id => {id, name, floor, capacity, roomtype, building, campus, campuscount}
     */
    public static function rooms(): array {
        global $DB;

        static $rooms = null;
        if ($rooms !== null) {
            return $rooms;
        }
        $rooms = [];
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_meetinghouse_hub_rooms') || !$dbman->table_exists('local_meetinghouse_hub_buildings')) {
            return $rooms;
        }
        // The campus's school is only read where the hub has the column, so
        // this plugin can run ahead of or behind the hub.
        $ownerfield = school_scope::hub_has_owner() ? ', c.tenantid' : '';
        $sql = "SELECT r.id, r.name, r.floor, r.capacity, r.roomtype,
                       b.name AS building, c.name AS campus{$ownerfield}
                  FROM {local_meetinghouse_hub_rooms} r
                  JOIN {local_meetinghouse_hub_buildings} b ON b.id = r.buildingid
             LEFT JOIN {local_meetinghouse_hub_campuses} c ON c.id = b.campusid
                 WHERE b.ismock = 0 AND r.roomtype <> :other
              ORDER BY c.sortorder, c.name, b.sortorder, b.name,
                       CASE r.roomtype WHEN 'lab' THEN 0 WHEN 'classroom' THEN 1 ELSE 2 END,
                       r.sortorder, r.name";
        $rooms = $DB->get_records_sql($sql, ['other' => 'other']);
        $campuses = [];
        foreach ($rooms as $room) {
            $campuses[(string)$room->campus] = true;
        }
        foreach ($rooms as $room) {
            $room->campuscount = count($campuses);
        }
        return $rooms;
    }

    /**
     * Rooms the viewer may put a sitting in: rooms() held to the campuses of
     * their schools and the shared ones. Labels and seat warnings keep using
     * rooms(), because a sitting's own room is printed whoever looks at it,
     * students included, and they are in no school.
     *
     * A room whose building has lost its campus has no school to test, so a
     * scoped viewer is not offered it; only a site admin can repair it.
     *
     * @return array id => room, in rooms() order
     */
    public static function pickable_rooms(): array {
        $rooms = self::rooms();
        if (!school_scope::is_scoped() || !school_scope::hub_has_owner()) {
            return $rooms;
        }
        return array_filter($rooms, function ($room) {
            return isset($room->tenantid) && school_scope::can_see_owner((int)$room->tenantid);
        });
    }

    /**
     * Label for a room: building and room, with the campus when a site
     * has more than one.
     *
     * @param stdClass $room
     * @return string
     */
    public static function room_label(stdClass $room): string {
        $parts = [];
        if (!empty($room->campuscount) && $room->campuscount > 1 && trim((string)$room->campus) !== '') {
            $parts[] = trim((string)$room->campus);
        }
        if (trim((string)($room->building ?? '')) !== '') {
            $parts[] = trim((string)$room->building);
        }
        $parts[] = trim((string)$room->name);
        return implode(' - ', $parts);
    }

    /**
     * Does the assigned room hold the class?
     *
     * @param int|null $roomid
     * @param int      $headcount
     * @return string|null Warning text, or null when it fits
     */
    public static function seat_warning(?int $roomid, int $headcount): ?string {
        global $DB;

        if (!$roomid || !$DB->get_manager()->table_exists('local_meetinghouse_hub_rooms')) {
            return null;
        }
        $rooms = self::rooms();
        $room = $rooms[$roomid] ?? null;
        if (!$room) {
            $room = $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $roomid]);
            if ($room) {
                $room->building = '';
            }
        }
        if (!$room || empty($room->capacity) || $headcount <= (int)$room->capacity) {
            return null;
        }
        return get_string('sched_issue_seats', 'local_meetinghouse_transcript', (object)[
            'room' => self::room_label($room),
            'cap' => (int)$room->capacity,
            'count' => $headcount,
        ]);
    }

    /**
     * Student headcounts for a set of groups. Staff are group members too,
     * so anyone holding a staff-archetype role in the course is left out.
     *
     * @param int[] $groupids
     * @return array groupid => count
     */
    public static function headcounts(array $groupids): array {
        global $DB;

        $groupids = array_values(array_unique(array_filter(array_map('intval', $groupids))));
        if (!$groupids) {
            return [];
        }
        $out = array_fill_keys($groupids, 0);
        [$ginsql, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');

        $roleids = [];
        foreach (['editingteacher', 'teacher', 'manager', 'coursecreator'] as $archetype) {
            foreach (get_archetype_roles($archetype) as $role) {
                $roleids[(int)$role->id] = (int)$role->id;
            }
        }
        $ctxids = [];
        foreach ($DB->get_fieldset_sql("SELECT DISTINCT courseid FROM {groups} WHERE id $ginsql", $gparams) as $courseid) {
            $ctx = \context_course::instance((int)$courseid, IGNORE_MISSING);
            if ($ctx) {
                $ctxids[] = (int)$ctx->id;
            }
        }

        if (!$roleids || !$ctxids) {
            $sql = "SELECT groupid, COUNT(DISTINCT userid) AS total
                      FROM {groups_members}
                     WHERE groupid $ginsql
                  GROUP BY groupid";
            foreach ($DB->get_records_sql($sql, $gparams) as $row) {
                $out[(int)$row->groupid] = (int)$row->total;
            }
            return $out;
        }

        [$cinsql, $cparams] = $DB->get_in_or_equal($ctxids, SQL_PARAMS_NAMED, 'c');
        [$rinsql, $rparams] = $DB->get_in_or_equal(array_values($roleids), SQL_PARAMS_NAMED, 'r');
        $sql = "SELECT gm.groupid, COUNT(DISTINCT gm.userid) AS total
                  FROM {groups_members} gm
                 WHERE gm.groupid $ginsql
                   AND NOT EXISTS (
                       SELECT 1 FROM {role_assignments} ra
                        WHERE ra.userid = gm.userid AND ra.contextid $cinsql AND ra.roleid $rinsql)
              GROUP BY gm.groupid";
        foreach ($DB->get_records_sql($sql, array_merge($gparams, $cparams, $rparams)) as $row) {
            $out[(int)$row->groupid] = (int)$row->total;
        }
        return $out;
    }

    // Validation.

    /**
     * Check one track against the exam schemes of the classes on it.
     *
     * @param stdClass $track        From derive_for_cohort()
     * @param array    $schemeexams  schemeid => exams, for the schemes to check against
     * @return array List of ['exam' => label or '', 'message' => string]
     */
    public static function validate_track(stdClass $track, array $schemeexams): array {
        $issues = [];
        $component = 'local_meetinghouse_transcript';

        foreach ($track->bad as $bad) {
            $key = ['baddate' => 'sched_issue_baddate', 'notthursday' => 'sched_issue_notthursday',
                'nodate' => 'sched_issue_nodate'][$bad->kind ?? ''] ?? 'sched_issue_badcell';
            $issues[] = ['exam' => '', 'message' => get_string($key, $component, $bad)];
        }

        $seen = [];
        $percent = [];
        foreach ($track->entries as $entry) {
            $key = $entry->examnumber . $entry->part;
            if (isset($seen[$key])) {
                $issues[] = ['exam' => strtoupper($key),
                    'message' => get_string('sched_issue_duplicate', $component)];
            }
            $seen[$key] = true;
            if ($entry->percent !== null) {
                $percent[$entry->examnumber] = ($percent[$entry->examnumber] ?? 0) + $entry->percent;
            }
        }

        foreach ($schemeexams as $exams) {
            $count = count($exams);
            foreach ($track->entries as $entry) {
                if ($entry->examnumber > $count) {
                    $issues[] = ['exam' => '', 'message' => get_string(
                        'sched_issue_noexam',
                        $component,
                        (object)['week' => $entry->week, 'number' => $entry->examnumber]
                    )];
                }
            }
            $numbers = array_map(static fn($e) => $e->examnumber, $track->entries);
            foreach (array_values($exams) as $i => $exam) {
                $number = $i + 1;
                if (!in_array($number, $numbers, true)) {
                    $issues[] = ['exam' => (string)$number,
                        'message' => get_string('sched_issue_unscheduled', $component, (string)$exam->name)];
                    continue;
                }
                if (
                    isset($percent[$number])
                        && abs($percent[$number] - (float)$exam->weight) > self::WEIGHT_TOLERANCE
                ) {
                    $issues[] = ['exam' => (string)$number,
                        'message' => get_string('sched_issue_weightcell', $component, (object)[
                            'cell' => format_float($percent[$number], 2, true, true),
                            'weight' => format_float((float)$exam->weight, 2, true, true),
                        ])];
                }
            }
        }

        // Duplicate unscheduled or out-of-range lines appear once per
        // scheme on a track shared by classes of two schemes.
        $unique = [];
        foreach ($issues as $issue) {
            $unique[$issue['exam'] . '|' . $issue['message']] = $issue;
        }
        return array_values($unique);
    }

    // Access.

    /**
     * May this person see the exam schedule at all? Builders always can;
     * everyone else only once it is published, because a draft showing
     * the wrong room or date is worse than showing nothing.
     *
     * @param int $userid Defaults to the current user
     * @return bool
     */
    public static function can_view(int $userid = 0): bool {
        global $USER;

        $userid = $userid ?: (int)$USER->id;
        if (!$userid || isguestuser($userid)) {
            return false;
        }
        if (
            has_capability(
                'local/meetinghouse_transcript:manageexamschedule',
                \context_system::instance(),
                $userid
            )
        ) {
            return true;
        }
        return (bool)get_config('local_meetinghouse_transcript', 'examschedule_published');
    }

    /**
     * Cohorts a viewer may schedule or read exams for.
     *
     * Partitioned as the dashboards are: only a site admin sees every
     * cohort; anyone else sees the cohorts of the active school (tenant)
     * they belong to, and nothing when they belong to none. A school is
     * kept apart even from staff who were taken out of it but kept a role.
     *
     * @param int $userid Defaults to the current user
     * @return array id => cohort, by name
     */
    public static function visible_cohorts(int $userid = 0): array {
        global $USER;

        return tenant_context::for_user($userid ?: (int)$USER->id)->get_visible_cohorts();
    }

    /**
     * Why someone who is not a site admin sees no cohorts: no school, or a
     * school that has none yet.
     *
     * @param int $userid Defaults to the current user
     * @return string
     */
    public static function no_cohorts_message(int $userid = 0): string {
        global $USER;

        $member = tenant_context::for_user($userid ?: (int)$USER->id)->has_tenant();
        return get_string($member ? 'exam_schoolempty' : 'exam_noschool', 'local_meetinghouse_transcript');
    }
}
