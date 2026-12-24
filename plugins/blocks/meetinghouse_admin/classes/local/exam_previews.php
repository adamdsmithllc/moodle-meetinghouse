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
 * Builds the exam preview report: every preview staff opened on an exam quiz,
 * how far they went, what became of it, and where it falls against the exam.
 *
 * Read from the standard log. Moodle deletes a person's earlier preview of a
 * quiz when they start another, and everyone's when the quiz is edited, and
 * logs neither, so a preview that is gone is explained by the same person's
 * next one where there is one.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class exam_previews {
    /** The language component of every string used here. */
    private const COMPONENT = 'block_meetinghouse_admin';

    /** Attempts looked up in the log at a time. */
    private const CHUNK = 500;

    /** @var array course id => role id => the course's name for it */
    private array $rolenames = [];

    /** @var array "course:user" => role names */
    private array $roles = [];

    /**
     * Build the report for the viewer's people.
     *
     * @param int $from Range start
     * @param int $to Range end
     * @param bool $examsonly Leave out the quizzes that do not count as exams
     * @param int $courseid Only this course's rows, 0 for all
     * @param int $userid Only this person's rows, 0 for all
     * @return \stdClass {rows, summary (per person), courses (id => name), people (id => name), left}
     */
    public static function build(int $from, int $to, bool $examsonly, int $courseid, int $userid): \stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quizzes = self::quizzes($examsonly);
        [$starts, $next, $left] = self::starts($quizzes, $from, $to);
        $courses = [];
        foreach ($starts as $s) {
            $quiz = $quizzes[(int) $s->contextinstanceid];
            $courses[(int) $quiz->courseid] = format_string($quiz->coursename, true, ['escape' => false]);
        }
        \core_collator::asort($courses);
        $users = $DB->get_records_list('user', 'id', array_unique(array_column($starts, 'userid')));
        $people = array_map(fn($user) => $user->deleted
            ? get_string('exampreviews_deleteduser', self::COMPONENT, fullname($user)) : fullname($user), $users);
        \core_collator::asort($people);

        $starts = array_filter($starts, fn($s) => (!$userid || (int) $s->userid === $userid)
            && (!$courseid || (int) $quizzes[(int) $s->contextinstanceid]->courseid === $courseid));
        $activity = self::activity($starts);
        $attempts = $DB->get_records_list(
            'quiz_attempts',
            'id',
            array_keys($starts),
            '',
            'id, userid, state, timefinish, currentpage'
        );
        $cmids = array_unique(array_column($starts, 'contextinstanceid'));
        $pages = self::page_counts(array_map(fn($cmid) => (int) $quizzes[(int) $cmid]->quizid, $cmids));
        $calendar = new exam_calendar($cmids);

        $report = new self();
        $rows = [];
        foreach ($starts as $id => $s) {
            $uid = (int) $s->userid;
            $cmid = (int) $s->contextinstanceid;
            $quiz = $quizzes[$cmid];
            $start = (int) $s->timecreated;
            $attempt = $attempts[$id] ?? null;
            $attempt = $attempt && (int) $attempt->userid === $uid ? $attempt : null;
            $labels = [];
            foreach ($calendar->entries($cmid) as $entry) {
                $labels[] = (object) ['text' => exam_calendar::label($entry), 'own' => $calendar->is_own($entry, $uid)];
            }
            [$when, $bucket] = $calendar->place($cmid, $uid, $start);
            $rows[] = (object) (self::reading($start, $activity[$id] ?? null, $attempt, $pages[(int) $quiz->quizid] ?? 1) + [
                'userid' => $uid,
                'cmid' => $cmid,
                'name' => $people[$uid] ?? get_string('loginaudit_userid', self::COMPONENT, $uid),
                'username' => $users[$uid]->username ?? '',
                'roles' => $report->roles_now((int) $quiz->courseid, $uid),
                'course' => $courses[(int) $quiz->courseid],
                'quiz' => format_string($quiz->name, true, ['escape' => false]),
                'start' => $start,
                'fate' => self::fate($attempt, $next[$id] ?? 0),
                'sittings' => $labels,
                'when' => $when,
                'bucket' => $bucket,
            ]);
        }

        return (object) ['rows' => $rows, 'summary' => self::summary($rows), 'courses' => $courses,
            'people' => $people, 'left' => $left];
    }

    /**
     * Since when the standard log has rows; 0 for an empty log, null when the
     * store is switched off.
     *
     * @return int|null
     */
    public static function log_since(): ?int {
        global $DB;
        $stores = array_map('trim', explode(',', (string) get_config('tool_log', 'enabled_stores')));
        return in_array('logstore_standard', $stores, true)
            ? (int) $DB->get_field_sql("SELECT MIN(timecreated) FROM {logstore_standard_log}") : null;
    }

    /**
     * The quizzes the viewer may read previews of.
     *
     * @param bool $examsonly
     * @return \stdClass[] by course module id
     */
    private static function quizzes(bool $examsonly): array {
        global $DB;
        $where = '';
        $params = [];
        if ($examsonly) {
            [$sql, $params] = exam_calendar::exam_sql('q.id', 'cm.id', 'ex');
            $where .= " AND $sql";
        }
        [$coursesql, $courseparams] = exam_calendar::course_sql('q.course', 'mine');
        return $DB->get_records_sql(
            "SELECT cm.id AS cmid, q.id AS quizid, q.name, c.id AS courseid, c.fullname AS coursename
               FROM {quiz} q
               JOIN {course} c ON c.id = q.course
               JOIN {course_modules} cm ON cm.instance = q.id AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE $coursesql$where",
            $params + $courseparams
        );
    }

    /**
     * First pass over the log: the previews begun, and nothing else. Every
     * page a student opens in an attempt sits under the same component, so
     * one read of it all would follow the students and not the previews.
     *
     * Read up to now, not to the end of the range, so that the preview that
     * replaced a late one is known.
     *
     * @param \stdClass[] $quizzes By course module id
     * @param int $from
     * @param int $to
     * @return array [attempt id => log row, attempt id => when the same person's next preview began, number left out]
     */
    private static function starts(array $quizzes, int $from, int $to): array {
        global $DB;
        $starts = [];
        $next = [];
        $left = 0;
        $courseids = array_unique(array_map('intval', array_column($quizzes, 'courseid')));
        if (!$courseids || self::log_since() === null) {
            return [$starts, $next, $left];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'co');
        [$scopesql, $scopeparams] = school::and_person('l.userid', 'pre');
        // The columns courseid, anonymous and timecreated are one index of the log.
        $rs = $DB->get_recordset_sql(
            "SELECT l.id, l.userid, l.objectid, l.contextinstanceid, l.courseid, l.timecreated
               FROM {logstore_standard_log} l
              WHERE l.courseid $insql AND l.anonymous = 0 AND l.timecreated BETWEEN :fromlog AND :tolog
                AND l.eventname = :started$scopesql
           ORDER BY l.timecreated, l.id",
            $params + $scopeparams + ['fromlog' => $from, 'tolog' => max($to, time()),
                'started' => '\\mod_quiz\\event\\attempt_preview_started']
        );
        $last = [];
        foreach ($rs as $s) {
            $key = $s->userid . ':' . $s->contextinstanceid;
            if (isset($last[$key])) {
                $next[$last[$key]] = (int) $s->timecreated;
            }
            $last[$key] = (int) $s->objectid;
            if ((int) $s->timecreated > $to) {
                continue;
            }
            if (isset($quizzes[(int) $s->contextinstanceid])) {
                $starts[(int) $s->objectid] = $s;
            } else {
                $left++;
            }
        }
        $rs->close();
        return [$starts, $next, $left];
    }

    /**
     * Second pass: what each of these previews did next, looked up by attempt.
     *
     * @param \stdClass[] $starts By attempt id
     * @return array attempt id => {views, pages, summary, reviewed, last}
     */
    private static function activity(array $starts): array {
        global $DB;
        $activity = [];
        $viewed = '\\mod_quiz\\event\\attempt_viewed';
        $reviewed = '\\mod_quiz\\event\\attempt_reviewed';
        [$eventsql, $eventparams] = $DB->get_in_or_equal(
            [$viewed, '\\mod_quiz\\event\\attempt_summary_viewed', $reviewed],
            SQL_PARAMS_NAMED,
            'ev'
        );
        foreach (array_chunk($starts, self::CHUNK, true) as $chunk) {
            $courseids = array_unique(array_column($chunk, 'courseid'));
            [$coursesql, $courseparams] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'co');
            [$idsql, $idparams] = $DB->get_in_or_equal(array_keys($chunk), SQL_PARAMS_NAMED, 'at');
            $rs = $DB->get_recordset_sql(
                "SELECT id, eventname, objectid, other, timecreated
                   FROM {logstore_standard_log}
                  WHERE courseid $coursesql AND anonymous = 0 AND timecreated >= :fromlog
                    AND eventname $eventsql AND objectid $idsql AND relateduserid = userid
               ORDER BY timecreated, id",
                $courseparams + $idparams + $eventparams + ['fromlog' => min(array_column($chunk, 'timecreated'))]
            );
            foreach ($rs as $e) {
                $seen = $activity[(int) $e->objectid] ??= (object) ['views' => 0, 'pages' => [], 'summary' => false,
                    'reviewed' => false, 'last' => 0];
                $seen->last = (int) $e->timecreated;
                if ($e->eventname === $viewed) {
                    $seen->views++;
                    $other = \logstore_standard\log\store::decode_other($e->other);
                    $seen->pages[(int) ($other['page'] ?? 0)] = true;
                } else if ($e->eventname === $reviewed) {
                    $seen->reviewed = true;
                } else {
                    $seen->summary = true;
                }
            }
            $rs->close();
        }
        return $activity;
    }

    /**
     * How many pages each quiz has.
     *
     * @param int[] $quizids
     * @return array quiz id => pages
     */
    private static function page_counts(array $quizids): array {
        global $DB;
        if (!$quizids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($quizids, SQL_PARAMS_NAMED, 'qz');
        return $DB->get_records_sql_menu(
            "SELECT quizid, MAX(page) AS pages FROM {quiz_slots} WHERE quizid $insql GROUP BY quizid",
            $params
        );
    }

    /**
     * How long a preview stayed open, how much was seen and how it ended.
     *
     * @param int $start
     * @param \stdClass|null $seen From activity(), null when no page was opened
     * @param \stdClass|null $attempt The attempt while it is on the site
     * @param int $pages Pages in the quiz
     * @return array {open, pages, finished}
     */
    private static function reading(int $start, ?\stdClass $seen, ?\stdClass $attempt, int $pages): array {
        $views = $seen ? $seen->views : 0;
        $viewed = $seen ? $seen->pages : [];
        // The log names the page the attempt was on before each request, so
        // the last page reached is known only from the attempt itself.
        if ($attempt && $views) {
            $viewed[(int) $attempt->currentpage] = true;
        }
        $finish = $attempt ? (int) $attempt->timefinish : 0;
        $last = max($start, $finish, $seen ? $seen->last : 0);
        $minutes = (int) round(($last - $start) / MINSECS);
        if ($finish || ($seen && ($seen->summary || $seen->reviewed))) {
            $open = get_string('exampreviews_minutes', self::COMPONENT, $minutes);
        } else {
            $open = $last > $start
                ? get_string('exampreviews_leftopen_seen', self::COMPONENT, exam_calendar::format($last))
                : get_string('exampreviews_leftopen', self::COMPONENT);
        }
        $key = 'exampreviews_unfinished';
        if ($seen && $seen->reviewed) {
            $key = 'exampreviews_reviewed';
        } else if ($finish) {
            $key = 'exampreviews_finished';
        } else if ($seen && $seen->summary) {
            $key = 'exampreviews_summary';
        }
        return [
            'open' => $open,
            'pages' => get_string('exampreviews_pages', self::COMPONENT, (object) [
                'seen' => count($viewed), 'pages' => max(1, $pages), 'views' => $views]),
            'finished' => get_string($key, self::COMPONENT),
        ];
    }

    /**
     * What became of the attempt.
     *
     * @param \stdClass|null $attempt
     * @param int $next When the same person's next preview of the quiz began, 0 for none
     * @return string
     */
    private static function fate(?\stdClass $attempt, int $next): string {
        if ($attempt) {
            return get_string('exampreviews_onsite', self::COMPONENT, quiz_attempt_state_name($attempt->state));
        }
        return $next ? get_string('exampreviews_replaced', self::COMPONENT, exam_calendar::format($next))
            : get_string('exampreviews_gone', self::COMPONENT);
    }

    /**
     * The roles a person holds in the course now, as the course names them.
     *
     * @param int $courseid
     * @param int $userid
     * @return string
     */
    private function roles_now(int $courseid, int $userid): string {
        $key = $courseid . ':' . $userid;
        if (!isset($this->roles[$key])) {
            $context = \context_course::instance($courseid);
            $this->rolenames[$courseid] ??= role_get_names($context, ROLENAME_ALIAS, true);
            $names = is_siteadmin($userid) ? [get_string('exampreviews_siteadmin', self::COMPONENT)] : [];
            foreach (get_user_roles($context, $userid) as $assignment) {
                $names[] = $this->rolenames[$courseid][(int) $assignment->roleid];
            }
            $this->roles[$key] = implode(', ', array_unique($names)) ?: get_string('exampreviews_norole', self::COMPONENT);
        }
        return $this->roles[$key];
    }

    /**
     * One line a person.
     *
     * @param \stdClass[] $rows In time order
     * @return \stdClass[] {name, previews, quizzes, first, last, before, during, after}, by name
     */
    private static function summary(array $rows): array {
        $people = [];
        foreach ($rows as $row) {
            $person = $people[$row->userid] ??= (object) ['name' => $row->name, 'previews' => 0, 'quizzes' => [],
                'first' => $row->start, 'last' => 0, 'before' => 0, 'during' => 0, 'after' => 0];
            $person->previews++;
            $person->quizzes[$row->cmid] = true;
            $person->last = $row->start;
            if ($row->bucket !== '') {
                $person->{$row->bucket}++;
            }
        }
        foreach ($people as $person) {
            $person->quizzes = count($person->quizzes);
        }
        \core_collator::asort_objects_by_property($people, 'name');
        return array_values($people);
    }
}
