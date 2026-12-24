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

namespace block_meetinghouse_admin\local;

/**
 * Builds the exam session report: every attempt in a window with the sign-in
 * and the machines behind it.
 *
 * A machine is known by the seat stamp the lab put on it, and by the browser's
 * own device cookie where there is no stamp.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class exam_sessions {
    /** Seconds before the window in which a sign-in still counts: people sign in before the exam opens. */
    public const LOOKBACK = 3 * HOURSECS;

    /** The language component of every string used here. */
    private const COMPONENT = 'block_meetinghouse_admin';

    /**
     * Build the report for the viewer's people.
     *
     * @param int $from Window start
     * @param int $to Window end
     * @param bool $examsonly Leave out the quizzes that do not count as exams
     * @param int $courseid Only this course's rows, 0 for all
     * @return \stdClass {rows, students, courses (id => name), left (attempts left out as no exam), shared, capture}
     */
    public static function build(int $from, int $to, bool $examsonly, int $courseid): \stdClass {
        $attempts = self::attempts($from, $to);
        $all = count($attempts);
        if ($examsonly) {
            $attempts = array_filter($attempts, fn($a) => (int) $a->isexam === 1);
        }
        $left = $all - count($attempts);
        $courses = [];
        foreach ($attempts as $a) {
            $courses[(int) $a->courseid] = format_string($a->coursename, true, ['escape' => false]);
        }
        \core_collator::asort($courses);
        if ($courseid) {
            $attempts = array_filter($attempts, fn($a) => (int) $a->courseid === $courseid);
        }

        [$logins, $machines, $users] = self::logins(array_column($attempts, 'userid'), $from - self::LOOKBACK, $to);
        $capture = (bool) get_config('block_meetinghouse_admin', 'enablelogincapture') || $logins;
        $calendar = new exam_calendar(array_column($attempts, 'cmid'));

        $rows = [];
        foreach ($attempts as $a) {
            $uid = (int) $a->userid;
            $start = (int) $a->timestart;
            $finish = (int) $a->timefinish;
            $mine = $logins[$uid] ?? [];
            // The sign-in that owns the attempt is the latest before it began.
            // Where there is none, the first one after it is shown as such.
            $before = array_filter($mine, fn($login) => (int) $login->timecreated <= $start);
            $owning = end($before) ?: ($mine[0] ?? null);
            $rows[] = (object) [
                'userid' => $uid,
                'name' => fullname($a),
                'username' => $a->username,
                'quiz' => format_string($a->quizname, true, ['escape' => false]),
                'course' => format_string($a->coursename, true, ['escape' => false]),
                'sitting' => $calendar->describe_attempt((int) $a->cmid, $uid, $start),
                'login' => $owning ? (int) $owning->timecreated : 0,
                'late' => $owning && !$before,
                'machine' => $owning ? $owning->machine : '',
                'machines' => array_values($machines[$uid] ?? []),
                'logins' => count($mine),
                'start' => $start,
                'finish' => $finish,
                'state' => quiz_attempt_state_name($a->state),
                'minutes' => $finish ? (int) round(($finish - $start) / MINSECS) : null,
                'flags' => self::flags($mine, $machines[$uid] ?? [], $users, $capture),
            ];
        }

        $shared = [];
        foreach (array_filter($users, fn($uids) => count($uids) > 1) as $machine => $uids) {
            $names = [];
            foreach ($rows as $row) {
                if (isset($uids[$row->userid])) {
                    $names[$row->userid] = $row->name . ' (' . $row->username . ')';
                }
            }
            $shared[$machine] = array_values($names);
        }
        ksort($shared, SORT_NATURAL);

        return (object) ['rows' => $rows, 'students' => count(array_unique(array_column($rows, 'userid'))),
            'courses' => $courses, 'left' => $left, 'shared' => $shared, 'capture' => $capture];
    }

    /**
     * Attempts of the viewer's people that overlap the window, by first name.
     *
     * @param int $from
     * @param int $to
     * @return \stdClass[]
     */
    private static function attempts(int $from, int $to): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        [$examsql, $examparams] = exam_calendar::exam_sql('q.id', 'cm.id', 'ex');
        [$scopesql, $scopeparams] = school::and_person('qa.userid', 'ses');
        [$coursesql, $courseparams] = exam_calendar::course_sql('c.id', 'mine');
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        // Attempts made ahead for students who have not begun carry no start.
        // One never handed in carries no finish, so it counts for the day it
        // began and until it was last written to, not for every window since.
        return $DB->get_records_sql(
            "SELECT qa.id, qa.userid, qa.timestart, qa.timefinish, qa.state, q.name AS quizname, cm.id AS cmid,
                    c.id AS courseid, c.fullname AS coursename, u.username, $namefields,
                    CASE WHEN $examsql THEN 1 ELSE 0 END AS isexam
               FROM {quiz_attempts} qa
               JOIN {quiz} q ON q.id = qa.quiz
               JOIN {course} c ON c.id = q.course
               JOIN {course_modules} cm ON cm.instance = q.id
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
               JOIN {user} u ON u.id = qa.userid
              WHERE $coursesql AND qa.preview = 0 AND qa.state <> :notstarted
                AND qa.timestart > 0 AND qa.timestart <= :towin
                AND (qa.timefinish >= :fromwin
                     OR (qa.timefinish = 0 AND (qa.timestart >= :began OR qa.timemodified >= :touched)))$scopesql
           ORDER BY u.firstname, u.lastname, u.id, qa.timestart, qa.id",
            $examparams + $scopeparams + $courseparams + ['notstarted' => \mod_quiz\quiz_attempt::NOT_STARTED,
                'towin' => $to, 'fromwin' => $from, 'began' => $from - DAYSECS, 'touched' => $from]
        );
    }

    /**
     * The sign-ins on record for these people, with the machine of each.
     *
     * @param int[] $userids
     * @param int $from
     * @param int $to
     * @return array [user id => sign-ins in time order, user id => machine => machine, machine => user id => true]
     */
    private static function logins(array $userids, int $from, int $to): array {
        global $DB;

        if (!$userids) {
            return [[], [], []];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_unique($userids), SQL_PARAMS_NAMED, 'u');
        $records = $DB->get_records_sql(
            "SELECT id, userid, seat, device, timecreated
               FROM {block_meetinghouse_admin_login_env}
              WHERE userid $insql AND timecreated BETWEEN :fromenv AND :toenv
           ORDER BY timecreated, id",
            $params + ['fromenv' => $from, 'toenv' => $to]
        );

        // A browser seen under one seat stamp is that seat on every sign-in,
        // so a cleared stamp does not turn one machine into two.
        $seats = [];
        foreach ($records as $r) {
            $r->seat = trim((string) $r->seat);
            $r->device = trim((string) $r->device);
            if ($r->seat !== '' && $r->device !== '') {
                $seats[$r->device][$r->seat] = $r->seat;
            }
        }

        $logins = [];
        $machines = [];
        $users = [];
        foreach ($records as $r) {
            $seat = $r->seat;
            if ($seat === '' && count($seats[$r->device] ?? []) === 1) {
                $seat = reset($seats[$r->device]);
            }
            $r->machine = $seat;
            if ($seat === '' && $r->device !== '') {
                $r->machine = get_string('examsessions_browser', self::COMPONENT, substr($r->device, 0, 8));
            }
            $uid = (int) $r->userid;
            $logins[$uid][] = $r;
            if ($r->machine !== '') {
                $machines[$uid][$r->machine] = $r->machine;
                $users[$r->machine][$uid] = true;
            }
        }
        return [$logins, $machines, $users];
    }

    /**
     * What on this person's sign-ins is worth a look.
     *
     * @param \stdClass[] $logins Their sign-ins
     * @param string[] $machines Their machines
     * @param array $users machine => user id => true
     * @param bool $capture Whether sign-ins were being recorded at all
     * @return string[]
     */
    private static function flags(array $logins, array $machines, array $users, bool $capture): array {
        $flags = [];
        if (count($machines) > 1) {
            $flags[] = get_string('examsessions_flag_machines', self::COMPONENT);
        }
        if (!$logins && $capture) {
            $flags[] = get_string('examsessions_flag_nologin', self::COMPONENT);
        } else if ($logins && !$machines) {
            $flags[] = get_string('examsessions_flag_nomachine', self::COMPONENT);
        }
        foreach ($machines as $machine) {
            if (count($users[$machine]) > 1) {
                $flags[] = get_string('examsessions_flag_shared', self::COMPONENT, $machine);
            }
        }
        return $flags;
    }
}
