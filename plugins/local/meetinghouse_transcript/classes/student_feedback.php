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
 * What students said about a teacher in Feedback surveys, as figures only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * What students said about a teacher in Feedback surveys, as figures only.
 *
 * Every Feedback activity in a course of a program is one survey about one
 * teacher. Only rated multiple choice questions are read: a written answer
 * never leaves the activity. No figure rests on fewer students than the
 * minimum, and none can be worked out from the figures beside it. While a
 * program runs, a teacher sees their classes together, never one of them.
 */
class student_feedback {
    /** Fewest students behind any figure, whatever the setting says. */
    public const MIN_RESPONSES = 3;

    /** Roles of the suite that carry the teacher archetype without teaching. */
    public const OFFICE_ROLES = ['pm_coordinator', 'pm_client', 'pm_leadteacher'];

    /** @var array|null surveys(), for this request */
    private static ?array $surveys = null;

    /** @var stdClass[] classes of the surveys' programs by group id, each with cohortids */
    private static array $classes = [];

    /** @var array cohort id => when the program ended, or null */
    private static array $ends = [];

    /** @var array group id => [user id => true], those who taught the class */
    private static array $teachers = [];

    /**
     * Fewest students behind any figure on these pages.
     *
     * @return int
     */
    public static function minimum(): int {
        return max(self::MIN_RESPONSES, (int) get_config('local_meetinghouse_transcript', 'feedback_minimum'));
    }

    // Surveys and their teachers.

    /**
     * Every survey: each Feedback activity in a course of a program.
     *
     * @return stdClass[] cmid => {cmid, feedbackid, courseid, course, name, groupids (the classes asked), cohortids,
     *     teacherid (0 when not matched), reason (why not)}
     */
    public static function surveys(): array {
        global $DB;

        if (self::$surveys !== null) {
            return self::$surveys;
        }
        self::$surveys = [];
        $rows = $DB->get_records_sql(
            "SELECT cm.id AS cmid, f.id AS feedbackid, f.course AS courseid, c.shortname AS course, f.name, f.timeclose,
                    cm.idnumber, cm.availability
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'feedback' AND m.visible = 1
               JOIN {feedback} f ON f.id = cm.instance
               JOIN {course} c ON c.id = f.course
              WHERE cm.deletioninprogress = 0 AND f.course <> :siteid
           ORDER BY f.name, cm.id",
            ['siteid' => SITEID]
        );
        $bycourse = $rows ? self::cohorts_of_courses(array_unique(array_column($rows, 'courseid'))) : [];
        $rows = array_filter($rows, static fn($row) => isset($bycourse[$row->courseid]));
        if (!$rows) {
            return [];
        }
        $cohortids = array_unique(array_merge(...array_values($bycourse)));
        self::$ends = program_classes::ends($cohortids);
        foreach (program_classes::of($cohortids) as $cohortid => $classes) {
            foreach ($classes as $groupid => $class) {
                self::$classes[$groupid] ??= (object) ['groupid' => $groupid, 'courseid' => $class->courseid,
                    'name' => $class->name, 'start' => $class->start, 'cohortids' => []];
                self::$classes[$groupid]->cohortids[] = $cohortid;
            }
        }
        self::$teachers = self::teachers_of(array_keys(self::$classes));
        $people = \core\user::get_users_by_id(array_keys(array_replace([], ...array_values(self::$teachers))));
        $named = self::people_by_idnumber(array_filter(array_map(static fn($row) => trim((string) $row->idnumber), $rows)));
        $roles = self::course_roles(array_unique(array_column($rows, 'courseid')));

        foreach ($rows as $cmid => $row) {
            $survey = (object) ['cmid' => (int) $cmid, 'feedbackid' => (int) $row->feedbackid,
                'courseid' => (int) $row->courseid, 'course' => format_string($row->course), 'name' => format_string($row->name),
                'timeclose' => (int) $row->timeclose, 'cohortids' => $bycourse[$row->courseid]];
            // A level course has classes of its own; a course that only gathers a program's cohort asks them all.
            $all = array_filter(self::$classes, static fn($class) => $class->courseid === $survey->courseid);
            $all = $all ?: array_filter(
                self::$classes,
                static fn($class) => (bool) array_intersect($class->cohortids, $survey->cohortids)
            );
            // In a transcript course the restriction names the course's own group of a class.
            $asked = array_merge([], ...array_map(
                [transcript_course::class, 'class_groups'],
                self::restricted_groups((string) $row->availability)
            ));
            $asked = array_intersect($asked, array_keys($all));
            $survey->groupids = array_values($asked) ?: array_keys($all);
            $survey->cohortids = array_values(array_intersect(array_unique(array_merge(
                [],
                ...array_map(static fn($groupid) => self::$classes[$groupid]->cohortids, $survey->groupids)
            )), $survey->cohortids)) ?: $survey->cohortids;
            [$survey->teacherid, $survey->reason] = self::match(
                trim((string) $row->idnumber),
                $row->name,
                $survey,
                $people,
                $named,
                $roles[$survey->courseid]['student'] ?? []
            );
            self::$surveys[(int) $cmid] = $survey;
        }
        return self::$surveys;
    }

    /**
     * Whether any survey is about this teacher.
     *
     * @param int $userid
     * @return bool
     */
    public static function has_survey(int $userid): bool {
        return in_array($userid, array_column(self::surveys(), 'teacherid'), true);
    }

    /**
     * The programs each course serves: by a register, an exam scheme, a cohort enrollment or a class.
     *
     * @param int[] $courseids
     * @return array course id => cohort ids; courses of no program are left out
     */
    private static function cohorts_of_courses(array $courseids): array {
        global $DB;

        $params = [];
        foreach (['cca', 'ccb', 'ccc', 'ccd'] as $i => $prefix) {
            [$in[$i], $more] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, $prefix);
            $params += $more;
        }
        $rows = $DB->get_recordset_sql(
            "SELECT a.course AS courseid, a.cohortid
               FROM {mhattendance} a
              WHERE a.course $in[0] AND a.cohortid > 0
              UNION
             SELECT g.courseid, s.cohortid
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {groups} g ON g.id = sg.groupid
              WHERE g.courseid $in[1]
              UNION
             SELECT e.courseid, e.customint1 AS cohortid
               FROM {enrol} e
              WHERE e.enrol = 'cohort' AND e.courseid $in[2]
              UNION
             SELECT g.courseid, l.cohortid
               FROM {local_meetinghouse_transcript_course_classes} l
               JOIN {groups} g ON g.id = l.classgroupid
              WHERE g.courseid $in[3]",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->courseid][] = (int) $row->cohortid;
        }
        $rows->close();
        $programs = program_classes::ends(array_merge([], ...array_values($out)));
        return array_filter(array_map(
            static fn($cohortids) => array_values(array_filter($cohortids, static fn($id) => array_key_exists($id, $programs))),
            $out
        ));
    }

    /**
     * The groups named in an activity's access restriction: the classes a survey was opened to.
     *
     * @param string $availability JSON
     * @return int[]
     */
    private static function restricted_groups(string $availability): array {
        $ids = [];
        $nodes = [json_decode($availability)];
        while ($nodes) {
            $node = array_pop($nodes);
            if (is_object($node)) {
                if (($node->type ?? '') === 'group' && !empty($node->id)) {
                    $ids[] = (int) $node->id;
                }
                array_push($nodes, ...($node->c ?? []));
            }
        }
        return array_unique($ids);
    }

    /**
     * Everyone who taught each class: on the hub's schedule at any time, or in
     * the group with a teaching role in the course. Someone who only covers a
     * class for a while is not its teacher.
     *
     * @param int[] $groupids
     * @return array group id => [user id => true]
     */
    private static function teachers_of(array $groupids): array {
        global $DB;

        $out = [];
        if (!$groupids) {
            return $out;
        }
        [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'tog');
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_schedule')) {
            [$in2, $params2] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'toh');
            $rows = $DB->get_recordset_sql(
                "SELECT s.userid, s.groupid
                   FROM {local_meetinghouse_hub_schedule} s
                  WHERE s.groupid $in
                  UNION
                 SELECT s.userid, c.groupid
                   FROM {local_meetinghouse_hub_schedule} s
                   JOIN {local_meetinghouse_hub_classes} c ON c.id = s.classid
                  WHERE c.groupid $in2",
                $params + $params2
            );
            foreach ($rows as $row) {
                $out[(int) $row->groupid][(int) $row->userid] = true;
            }
            $rows->close();
        }
        [$notin, $roleparams] = $DB->get_in_or_equal(self::OFFICE_ROLES, SQL_PARAMS_NAMED, 'tor', false);
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT gm.groupid, gm.userid
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
               JOIN {context} ctx ON ctx.contextlevel = :level AND ctx.instanceid = g.courseid
               JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = gm.userid
               JOIN {role} r ON r.id = ra.roleid AND r.archetype IN ('teacher', 'editingteacher') AND r.shortname $notin
              WHERE gm.groupid $in AND gm.component <> 'local_meetinghouse_hub'",
            ['level' => CONTEXT_COURSE] + $params + $roleparams
        );
        foreach ($rows as $row) {
            $out[(int) $row->groupid][(int) $row->userid] = true;
        }
        $rows->close();
        return $out;
    }

    /**
     * The people an activity's ID number can name.
     *
     * @param string[] $idnumbers
     * @return array lowercase username or user ID number => user ids
     */
    private static function people_by_idnumber(array $idnumbers): array {
        global $DB;

        if (!$idnumbers) {
            return [];
        }
        $names = array_unique(array_map([\core_text::class, 'strtolower'], $idnumbers));
        [$in1, $params1] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED, 'pba');
        [$in2, $params2] = $DB->get_in_or_equal($names, SQL_PARAMS_NAMED, 'pbb');
        $users = $DB->get_records_select(
            'user',
            "deleted = 0 AND (username $in1 OR LOWER(idnumber) $in2)",
            $params1 + $params2,
            '',
            'id, username, idnumber'
        );
        $out = [];
        foreach ($users as $user) {
            foreach (array_unique([$user->username, \core_text::strtolower($user->idnumber)]) as $name) {
                $out[$name][] = (int) $user->id;
            }
        }
        return $out;
    }

    /**
     * Who is staff and who is a student in each course.
     *
     * @param int[] $courseids
     * @return array course id => ['staff' => [user id => true], 'student' => [user id => true]]
     */
    private static function course_roles(array $courseids): array {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cr');
        $rows = $DB->get_recordset_sql(
            "SELECT DISTINCT ctx.instanceid AS courseid, ra.userid, r.archetype
               FROM {role_assignments} ra
               JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
               JOIN {role} r ON r.id = ra.roleid
              WHERE ctx.instanceid $in
                AND r.archetype IN ('student', 'teacher', 'editingteacher', 'manager', 'coursecreator')",
            ['level' => CONTEXT_COURSE] + $params
        );
        $out = [];
        foreach ($rows as $row) {
            $kind = $row->archetype === 'student' ? 'student' : 'staff';
            $out[(int) $row->courseid][$kind][(int) $row->userid] = true;
        }
        $rows->close();
        return $out;
    }

    /**
     * The teacher a survey is about.
     *
     * The activity's ID number decides, when it has one. Else the name after a
     * title such as Ms. in the survey's name, or its last part after a dash,
     * has to fit exactly one teacher of the classes asked.
     *
     * @param string $idnumber the activity's ID number
     * @param string $name the activity's name
     * @param stdClass $survey with groupids
     * @param stdClass[] $people user records of all teachers
     * @param array $named people_by_idnumber()
     * @param array $students students of the course, by user id
     * @return array [teacher id or 0, reason when 0]
     */
    private static function match(
        string $idnumber,
        string $name,
        stdClass $survey,
        array $people,
        array $named,
        array $students
    ): array {
        $why = static fn(string $key, string $a = ''): array => [0, get_string(
            'stfb_reason_' . $key,
            'local_meetinghouse_transcript',
            $a
        )];
        if ($idnumber !== '') {
            $found = $named[\core_text::strtolower($idnumber)] ?? [];
            if (count($found) !== 1) {
                return $why($found ? 'idnumbermany' : 'idnumber', $idnumber);
            }
            // Those who answer must never be shown the answers.
            return isset($students[$found[0]]) ? $why('idnumberstudent', $idnumber) : [$found[0], ''];
        }
        $wanted = self::title_name($name);
        if ($wanted === '') {
            return $why('noname');
        }
        $fits = [];
        $taught = array_values(array_intersect_key(self::$teachers, array_flip($survey->groupids)));
        foreach (array_keys(array_replace([], ...$taught)) as $userid) {
            $user = $people[$userid] ?? null;
            $words = $user && !$user->deleted ? self::words(implode(' ', [$user->firstname, $user->middlename, $user->lastname,
                $user->alternatename])) : [];
            if ($words && !array_diff(self::words($wanted), $words)) {
                $fits[] = (int) $userid;
            }
        }
        return count($fits) === 1 ? [$fits[0], ''] : $why($fits ? 'many' : 'nomatch', $wanted);
    }

    /**
     * The teacher's name in a survey's name.
     *
     * @param string $name
     * @return string '' when it has none
     */
    private static function title_name(string $name): string {
        if (preg_match('/\b(?:mr|mrs|ms|miss|dr)\.?\s+([^-\x{2013}\x{2014}]+)$/iu', trim($name), $matches)) {
            return trim($matches[1]);
        }
        $parts = preg_split('/\s+[-\x{2013}\x{2014}]\s+/u', trim($name));
        return count($parts) > 1 ? trim(end($parts)) : '';
    }

    /**
     * The words of a name, in lower case.
     *
     * @param string $text
     * @return string[]
     */
    private static function words(string $text): array {
        return preg_split('/[^\p{L}\p{N}]+/u', \core_text::strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    // Answers.

    /**
     * The answers to some surveys, each student's latest in each.
     *
     * @param stdClass[] $surveys from surveys()
     * @return stdClass {responses (list of {cmid, teacherid, userid, groupid, cohortid, ratings (question key => rating)}),
     *     questions (key => {text, min, max, good (the lowest rating that counts as positive)})}
     */
    private static function answers(array $surveys): stdClass {
        global $DB;

        $out = (object) ['responses' => [], 'questions' => []];
        if (!$surveys) {
            return $out;
        }
        [$in, $params] = $DB->get_in_or_equal(array_column($surveys, 'feedbackid'), SQL_PARAMS_NAMED, 'fb');
        $items = [];
        $rated = "feedback $in AND typ = 'multichoicerated'";
        foreach ($DB->get_records_select('feedback_item', $rated, $params, 'feedback, position, id') as $item) {
            if ($question = self::question($item)) {
                $items[(int) $item->id] = $question;
                $out->questions[$question->key] ??= $question;
            }
        }
        $roles = self::course_roles(array_unique(array_column($surveys, 'courseid')));
        $bysurvey = array_column($surveys, null, 'feedbackid');
        $latest = [];
        $rows = $DB->get_records_select(
            'feedback_completed',
            "feedback $in",
            $params,
            'timemodified, id',
            'id, feedback, userid, timemodified'
        );
        foreach ($rows as $row) {
            $survey = $bysurvey[$row->feedback];
            $userid = (int) $row->userid;
            if ($userid && !isset($roles[$survey->courseid]['staff'][$userid]) && !is_siteadmin($userid)) {
                $latest[$row->feedback . '-' . $userid] = (object) ['id' => (int) $row->id, 'cmid' => $survey->cmid,
                    'teacherid' => $survey->teacherid, 'userid' => $userid, 'time' => (int) $row->timemodified, 'ratings' => []];
            }
        }
        if (!$latest || !$items) {
            return $out;
        }
        $responses = array_column($latest, null, 'id');
        $rows = $DB->get_recordset_sql(
            "SELECT v.id, v.completed, v.item, v.value
               FROM {feedback_value} v
               JOIN {feedback_item} i ON i.id = v.item
              WHERE i.feedback $in AND i.typ = 'multichoicerated'",
            $params
        );
        foreach ($rows as $row) {
            $question = $items[(int) $row->item] ?? null;
            $rating = $question->ratings[(int) $row->value] ?? null;
            if ($rating !== null && isset($responses[(int) $row->completed])) {
                $responses[(int) $row->completed]->ratings[$question->key] = $rating;
            }
        }
        $rows->close();
        $out->responses = array_values(array_filter($responses, static fn($response) => (bool) $response->ratings));
        self::add_classes($out->responses);
        return $out;
    }

    /**
     * A rated question, read from its Feedback item.
     *
     * The same question in two surveys is one: by its label, else by its text,
     * and only on the same scale.
     *
     * @param stdClass $item feedback_item row
     * @return stdClass|null {key, text, ratings (choice number => rating), min, max, good}
     */
    private static function question(stdClass $item): ?stdClass {
        $choices = preg_replace(['/^[a-z]?>>>>>/', '/<<<<<.*$/s'], '', (string) $item->presentation);
        $ratings = [];
        foreach (explode('|', $choices) as $i => $line) {
            $rating = trim(explode('####', $line, 2)[0]);
            if (strpos($line, '####') !== false && is_numeric($rating)) {
                $ratings[$i + 1] = (float) $rating;
            }
        }
        if (!$ratings) {
            return null;
        }
        $text = trim(strip_tags(format_string($item->name)));
        $label = trim((string) $item->label);
        $scale = array_values(array_unique($ratings));
        rsort($scale);
        return (object) [
            'key' => md5(\core_text::strtolower($label !== '' ? $label : $text) . '|' . max($ratings) . '|' . min($ratings)),
            'text' => $text,
            'ratings' => $ratings,
            'min' => min($ratings),
            'max' => max($ratings),
            // The two best answers of a scale of four or more; of a shorter one, only the best.
            'good' => count($scale) >= 4 ? $scale[1] : $scale[0],
        ];
    }

    /**
     * Tell each response the class it came from and that class's program.
     *
     * The class is the one of the survey's classes the student sits in, or was
     * last moved out of. A student keeps the group of every class they had, so
     * of several it is the teacher's own, and of those the one that had started
     * last when they answered; 0 when it still cannot be told.
     *
     * @param stdClass[] $responses changed in place
     */
    private static function add_classes(array $responses): void {
        global $DB;

        if (!$responses) {
            return;
        }
        [$in, $params] = $DB->get_in_or_equal(array_unique(array_column($responses, 'userid')), SQL_PARAMS_NAMED, 'ac');
        $lookup = static function (string $sql) use ($DB, $params): array {
            $out = [];
            $rows = $DB->get_recordset_sql($sql, $params);
            foreach ($rows as $row) {
                $out[(int) $row->userid][] = (int) $row->ref;
            }
            $rows->close();
            return $out;
        };
        $groups = $lookup("SELECT userid, groupid AS ref FROM {groups_members} WHERE userid $in");
        $cohorts = $lookup("SELECT userid, cohortid AS ref FROM {cohort_members} WHERE userid $in ORDER BY timeadded, id");
        $moved = $lookup("SELECT userid, sourcegroupid AS ref
                            FROM {local_meetinghouse_transcript_promotions}
                           WHERE userid $in
                        ORDER BY timepromoted, id");
        foreach ($responses as $response) {
            $survey = self::$surveys[$response->cmid];
            $userid = $response->userid;
            $in = array_intersect($survey->groupids, $groups[$userid] ?? []);
            if (count($in) > 1) {
                $taught = static fn($groupid) => isset(self::$teachers[$groupid][$survey->teacherid]);
                $in = array_filter($in, $taught) ?: $in;
                $starts = array_map(static fn($groupid) => self::$classes[$groupid]->start, array_combine($in, $in));
                $starts = array_filter($starts, static fn($start) => $start <= $response->time);
                $in = $starts ? array_keys($starts, max($starts), true) : $in;
            } else if (!$in) {
                $in = array_slice(array_intersect($moved[$userid] ?? [], $survey->groupids), -1);
            }
            $response->groupid = count($in) === 1 ? (int) reset($in) : 0;
            $served = $response->groupid ? self::$classes[$response->groupid]->cohortids : $survey->cohortids;
            $own = array_values(array_intersect($cohorts[$userid] ?? [], $served)) ?: $served;
            // Which of two programs a student with no known class answered for cannot be told either.
            $response->cohortid = count($own) === 1 || $response->groupid ? (int) end($own) : 0;
        }
    }

    // Figures.

    /**
     * Add up some responses.
     *
     * @param stdClass[] $responses
     * @param stdClass[] $questions
     * @return stdClass {students, responses, questions (key => {students, n, sum, good})}
     */
    private static function tally(array $responses, array $questions): stdClass {
        $tally = (object) ['students' => count(array_unique(array_column($responses, 'userid'))),
            'responses' => count($responses), 'questions' => []];
        $who = [];
        foreach ($responses as $response) {
            foreach ($response->ratings as $key => $rating) {
                $sum = $tally->questions[$key] ??= (object) ['students' => 0, 'n' => 0, 'sum' => 0.0, 'good' => 0];
                $sum->n++;
                $sum->sum += $rating;
                $sum->good += $rating >= $questions[$key]->good ? 1 : 0;
                $who[$key][$response->userid] = true;
                $sum->students = count($who[$key]);
            }
        }
        return $tally;
    }

    /**
     * The figures of a tally that rest on enough students.
     *
     * The overall figures come from the questions shown and no others, so they
     * give nothing away about a question left out.
     *
     * @param stdClass $tally
     * @param stdClass[] $questions
     * @return stdClass {enough, average ('' when the questions' scales differ), positive, questions (key => {average,
     *     positive, n})}
     */
    private static function figures(stdClass $tally, array $questions): stdClass {
        $min = self::minimum();
        $out = (object) ['enough' => false, 'average' => '', 'positive' => '', 'questions' => []];
        $scales = [];
        [$n, $sum, $good] = [0, 0.0, 0];
        foreach ($tally->questions as $key => $q) {
            if ($q->students < $min) {
                continue;
            }
            $question = $questions[$key];
            $out->questions[$key] = (object) ['average' => self::average($q->sum / $q->n, $question->max),
                'positive' => round(100 * $q->good / $q->n) . '%', 'n' => $q->n];
            $scales[$question->min . '|' . $question->max] = $question->max;
            [$n, $sum, $good] = [$n + $q->n, $sum + $q->sum, $good + $q->good];
        }
        if ($n) {
            $out->enough = true;
            $out->average = count($scales) === 1 ? self::average($sum / $n, reset($scales)) : '';
            $out->positive = round(100 * $good / $n) . '%';
        }
        return $out;
    }

    /**
     * An average with the top of its scale: "4.2 / 5".
     *
     * @param float $average
     * @param float $max
     * @return string
     */
    private static function average(float $average, float $max): string {
        return format_float($average, 1) . ' / ' . format_float($max, -1);
    }

    /**
     * Responses keyed by one of their fields.
     *
     * @param stdClass[] $responses
     * @param string $field
     * @return array value => responses
     */
    private static function by(array $responses, string $field): array {
        $out = [];
        foreach ($responses as $response) {
            $out[$response->$field][] = $response;
        }
        return $out;
    }

    // Pages, as data for the template.

    /**
     * One teacher's results.
     *
     * @param int $teacherid
     * @param bool $overseer a site administrator, who also sees a running program's classes
     * @return array sections for the template
     */
    public static function teacher_page(int $teacherid, bool $overseer): array {
        $surveys = array_filter(self::surveys(), static fn($survey) => $survey->teacherid === $teacherid);
        if (!$surveys) {
            return [['notes' => [self::str('none')]]];
        }
        $answers = self::answers($surveys);
        $ended = static fn($response) => (self::$ends[$response->cohortid] ?? null) !== null;
        $running = array_values(array_filter($answers->responses, static fn($response) => !$ended($response)));
        // While a survey still takes answers, a teacher who looks after each one could tell who said what.
        $held = $overseer ? [] : array_filter($surveys, static fn($survey) => $survey->timeclose > time());
        $shown = static fn($response) => !isset($held[$response->cmid]);
        $sections = [];
        $counts = array_count_values(array_column($running, 'cmid'));
        // A survey nobody has answered is listed where the teacher has a class it may still be answered in.
        $open = array_filter($surveys, static fn($survey) => isset($counts[$survey->cmid]) || array_filter(
            $survey->groupids,
            static fn($groupid) => isset(self::$teachers[$groupid][$teacherid]) && array_filter(
                self::$classes[$groupid]->cohortids,
                static fn($cohortid) => self::$ends[$cohortid] === null
            )
        ));
        if ($open) {
            $section = ['heading' => self::str('current'), 'hasitems' => true, 'items' => array_values(array_map(
                static fn($survey) => $survey->name . ': ' . self::str('responses_n', $counts[$survey->cmid] ?? 0)
                    . (isset($held[$survey->cmid]) ? '. ' . self::str('open_until', self::day($survey->timeclose)) : ''),
                $open
            ))];
            $running = array_values(array_filter($running, $shown));
            $classes = array_filter(array_unique(array_column($running, 'groupid')));
            if ($running && !$overseer && count($classes) < 2) {
                $section['notes'] = [self::str('oneclass')];
            } else if ($running || !$held) {
                $section += self::question_table(self::tally($running, $answers->questions), $answers->questions);
            }
            $sections[] = $section;
            if ($overseer && $running) {
                $sections[] = ['subheading' => self::str('byclass')]
                    + self::class_table(self::by($running, 'groupid'), $answers->questions, true);
            }
        }
        $programs = self::by(array_filter(array_filter($answers->responses, $ended), $shown), 'cohortid');
        uksort($programs, static fn($a, $b) => self::$ends[$b] <=> self::$ends[$a]);
        $names = self::cohort_names(array_keys($programs));
        foreach ($programs as $cohortid => $responses) {
            $sections[] = ['heading' => self::str('program_ended', (object) ['program' => $names[$cohortid],
                'date' => self::day(self::$ends[$cohortid])])]
                + self::class_table(self::by($responses, 'groupid'), $answers->questions, $overseer);
            $sections[] = self::question_table(self::tally($responses, $answers->questions), $answers->questions);
        }
        return $sections ?: [['notes' => [self::str('noresponses')]]];
    }

    /**
     * Average and positive share per question, or a note when too few students answered.
     *
     * @param stdClass $tally
     * @param stdClass[] $questions
     * @return array part of a section
     */
    private static function question_table(stdClass $tally, array $questions): array {
        $figures = self::figures($tally, $questions);
        if (!$figures->enough) {
            return ['notes' => [$tally->responses ? self::str('toofew', self::minimum()) : self::str('noresponses')]];
        }
        $rows = [];
        foreach (array_intersect_key($questions, $tally->questions) as $key => $question) {
            $f = $figures->questions[$key] ?? null;
            $rows[] = self::row(
                [s($question->text)],
                $f ? [$f->average, $f->positive, $f->n] : ['', '', self::str('toofew_short')]
            );
        }
        $rows[] = self::row([self::str('overall')], [$figures->average, $figures->positive, $tally->responses], true);
        return self::table([self::str('question')], [self::str('average'), self::str('positive'), self::str('responses')], $rows);
    }

    /**
     * How each class rated the teacher.
     *
     * Where the classes with too few answers could be worked out from the
     * whole program's figures less the others, the smallest of the others is
     * held back with them.
     *
     * @param array $byclass group id => responses
     * @param stdClass[] $questions
     * @param bool $overseer
     * @return array part of a section
     */
    private static function class_table(array $byclass, array $questions, bool $overseer): array {
        $min = self::minimum();
        $tallies = array_map(static fn($responses) => self::tally($responses, $questions), $byclass);
        uasort($tallies, static fn($a, $b) => $a->students <=> $b->students);
        $held = [];
        $hidden = 0;
        foreach ($tallies as $groupid => $tally) {
            if ($tally->students < $min || (!$overseer && $hidden > 0 && $hidden < $min)) {
                $held[$groupid] = true;
                $hidden += $tally->students;
            }
        }
        $sizes = self::class_sizes(array_keys($byclass));
        uksort($tallies, static fn($a, $b) => strnatcasecmp(self::class_name($a), self::class_name($b)));
        $rows = [];
        foreach ($tallies as $groupid => $tally) {
            $figures = self::figures($tally, $questions);
            $cells = [$figures->average, $figures->positive];
            if (!$figures->enough) {
                $cells = [self::str('toofew_short'), ''];
            } else if (isset($held[$groupid])) {
                $cells = [self::str('held'), ''];
            }
            $rows[] = self::row(
                [self::class_name($groupid)],
                array_merge([self::answered($tally, $sizes[$groupid] ?? 0)], $cells)
            );
        }
        return self::table([self::str('class')], [self::str('answered'), self::str('average'), self::str('positive')], $rows);
    }

    /**
     * For a site administrator: the teachers with a survey, and the surveys no teacher was found for.
     *
     * @param int $teacherid the one picked
     * @return array teachers and unmatched, for the template
     */
    public static function picker(int $teacherid): array {
        $ids = array_filter(array_unique(array_column(self::surveys(), 'teacherid')));
        $names = array_map('fullname', \core\user::get_users_by_id($ids));
        \core_collator::asort($names);
        $unmatched = array_filter(self::surveys(), static fn($survey) => !$survey->teacherid);
        return [
            'teachers' => array_map(static fn($id, $name) => ['value' => $id, 'label' => $name,
                'selected' => $id === $teacherid], array_keys($names), $names),
            'hasunmatched' => (bool) $unmatched,
            'unmatched' => array_values(array_map(static fn($survey) => ['name' => $survey->name, 'course' => $survey->course,
                'reason' => $survey->reason, 'url' => (new \moodle_url(
                    '/course/modedit.php',
                    ['update' => $survey->cmid, 'return' => 1]
                ))->out(false)], $unmatched)),
        ];
    }

    /**
     * For a site administrator: every client, then a client's programs, a program's classes, a class's teachers.
     *
     * @param \moodle_url $url the page
     * @param int $clientid -1 for every client, 0 for programs without one
     * @param int $cohortid
     * @param int $groupid
     * @return array crumbs and sections for the template
     */
    public static function overview(\moodle_url $url, int $clientid, int $cohortid, int $groupid): array {
        $answers = self::answers(self::surveys());
        $responses = $answers->responses;
        if (!$responses) {
            return ['sections' => [['notes' => [self::str('noresponses')]]]];
        }
        [$clientof, $clients] = self::clients(array_unique(array_column($responses, 'cohortid')));
        foreach ($responses as $response) {
            $response->clientid = $clientof[$response->cohortid] ?? 0;
        }
        if ($groupid) {
            $responses = array_values(array_filter($responses, static fn($r) => $r->groupid === $groupid
                && (!$cohortid || $r->cohortid === $cohortid)));
            $cohortid = $cohortid ?: ($responses[0]->cohortid ?? 0);
        } else if ($cohortid) {
            $responses = array_values(array_filter($responses, static fn($r) => $r->cohortid === $cohortid));
        } else if ($clientid >= 0) {
            $responses = array_values(array_filter($responses, static fn($r) => $r->clientid === $clientid));
        }
        $clientid = $cohortid ? ($clientof[$cohortid] ?? 0) : $clientid;
        $cohorts = self::cohort_names(array_column($answers->responses, 'cohortid'));
        $teachers = array_map(
            static fn($user) => s(fullname($user)),
            \core\user::get_users_by_id(array_filter(array_unique(array_column($answers->responses, 'teacherid'))))
        ) + [0 => self::str('noteacher')];
        $link = static fn(string $name, array $params): string => \html_writer::link(new \moodle_url($url, $params), $name);

        $crumbs = [$link(self::str('allclients'), [])];
        if ($clientid >= 0) {
            $crumbs[] = $link($clients[$clientid] ?? $clients[0], ['client' => $clientid]);
        }
        if ($cohortid) {
            $crumbs[] = $link($cohorts[$cohortid] ?? '', ['cohort' => $cohortid]);
        }
        if ($groupid) {
            $crumbs[] = self::class_name($groupid);
        }
        $state = static fn(int $id): string => ($end = self::$ends[$id] ?? null)
            ? get_string('return_ended', 'local_meetinghouse_transcript', self::day($end))
            : get_string('return_running', 'local_meetinghouse_transcript');
        $sections = [];
        if (!$responses) {
            $sections[] = ['notes' => [self::str('noresponses')]];
        } else if ($groupid) {
            $sections[] = self::level(self::by($responses, 'teacherid'), $answers->questions, 'teacher', 'teachers', $teachers);
            $sections[] = self::teacher_columns(self::by($responses, 'teacherid'), $answers->questions, $teachers);
        } else if ($cohortid) {
            $byclass = self::by($responses, 'groupid');
            $names = [];
            $taught = [];
            foreach ($byclass as $id => $rows) {
                $names[$id] = $id ? $link(self::class_name($id), ['group' => $id, 'cohort' => $cohortid]) : self::class_name(0);
                $taught[$id] = implode(', ', array_intersect_key($teachers, self::by($rows, 'teacherid')));
            }
            $sections[] = self::level($byclass, $answers->questions, 'class', 'byclass', $names, self::str('teachers'), $taught)
                + ['notes' => [$state($cohortid)]];
            $sections[] = self::level(self::by($responses, 'teacherid'), $answers->questions, 'teacher', 'teachers', $teachers);
        } else if ($clientid >= 0) {
            $names = [];
            foreach ($cohorts as $id => $name) {
                $names[$id] = $id ? $link($name, ['cohort' => $id]) : $name;
            }
            $sections[] = self::level(
                self::by($responses, 'cohortid'),
                $answers->questions,
                'program',
                'programs',
                $names,
                self::str('status'),
                array_combine(array_keys($names), array_map($state, array_keys($names)))
            );
        } else {
            $names = [];
            foreach ($clients as $id => $name) {
                $names[$id] = $link($name, ['client' => $id]);
            }
            $sections[] = self::level(self::by($responses, 'clientid'), $answers->questions, 'client', 'clients', $names);
        }
        if ($responses && !$groupid) {
            $sections[] = ['subheading' => self::str('questions')]
                + self::question_table(self::tally($responses, $answers->questions), $answers->questions);
        }
        return ['hascrumbs' => true, 'crumbs' => $crumbs, 'sections' => $sections];
    }

    /**
     * One level of the overview: a row for each client, program, class or teacher.
     *
     * @param array $groups id => responses
     * @param stdClass[] $questions
     * @param string $column string key of the first column
     * @param string $heading string key of the heading
     * @param string[] $names id => name as HTML
     * @param string $extrahead heading of one more column
     * @param string[] $extra id => its text
     * @return array a section
     */
    private static function level(
        array $groups,
        array $questions,
        string $column,
        string $heading,
        array $names,
        string $extrahead = '',
        array $extra = []
    ): array {
        uksort($groups, static fn($a, $b) => strnatcasecmp(strip_tags($names[$a] ?? ''), strip_tags($names[$b] ?? '')));
        $rows = [];
        foreach ($groups as $id => $responses) {
            $tally = self::tally($responses, $questions);
            $figures = self::figures($tally, $questions);
            $rows[] = self::row(
                $extra ? [$names[$id] ?? '-', $extra[$id] ?? ''] : [$names[$id] ?? '-'],
                [$tally->students, $figures->enough ? $figures->average : self::str('toofew_short'), $figures->positive]
            );
        }
        return ['subheading' => self::str($heading)] + self::table(
            $extra ? [self::str($column), $extrahead] : [self::str($column)],
            [self::str('answered'), self::str('average'), self::str('positive')],
            $rows
        );
    }

    /**
     * A class's questions, with a pair of columns for each teacher.
     *
     * @param array $byteacher teacher id => responses
     * @param stdClass[] $questions
     * @param string[] $teachers id => name
     * @return array a section
     */
    private static function teacher_columns(array $byteacher, array $questions, array $teachers): array {
        $figures = array_map(static fn($responses) => self::figures(self::tally($responses, $questions), $questions), $byteacher);
        $asked = array_fill_keys(array_keys(array_merge([], ...array_column(array_merge([], ...$byteacher), 'ratings'))), true);
        $head = [];
        foreach (array_keys($figures) as $id) {
            $head[] = $teachers[$id] . ': ' . self::str('average');
            $head[] = $teachers[$id] . ': ' . self::str('positive');
        }
        $rows = [];
        foreach (array_intersect_key($questions, $asked) as $key => $question) {
            $cells = [];
            foreach ($figures as $figure) {
                array_push($cells, $figure->questions[$key]->average ?? '-', $figure->questions[$key]->positive ?? '-');
            }
            $rows[] = self::row([s($question->text)], $cells);
        }
        return ['subheading' => self::str('questions')] + self::table([self::str('question')], $head, $rows);
    }

    /**
     * Each program's client, from the hub's program records.
     *
     * @param int[] $cohortids
     * @return array [cohort id => client id, client id => name, with 0 for none]
     */
    private static function clients(array $cohortids): array {
        global $DB;

        $of = [];
        $names = [0 => self::str('noclient')];
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_programs')) {
            [$in, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, 'cl');
            $rows = $DB->get_records_sql(
                "SELECT p.id, p.cohortid, c.id AS clientid, c.name
                   FROM {local_meetinghouse_hub_programs} p
                   JOIN {local_meetinghouse_hub_clients} c ON c.id = p.clientid
                  WHERE p.cohortid $in
               ORDER BY p.id",
                $params
            );
            foreach ($rows as $row) {
                $of[(int) $row->cohortid] ??= (int) $row->clientid;
                $names[(int) $row->clientid] = format_string($row->name);
            }
        }
        return [$of, $names];
    }

    /**
     * Program names.
     *
     * @param int[] $cohortids
     * @return string[] cohort id => name; 0 for answers whose program cannot be told
     */
    private static function cohort_names(array $cohortids): array {
        global $DB;

        $rows = $DB->get_records_list('cohort', 'id', array_unique($cohortids), 'name', 'id, name');
        return array_map(static fn($row) => format_string($row->name), $rows)
            + (in_array(0, $cohortids) ? [0 => self::str('noprogram')] : []);
    }

    /**
     * How many students each class has, those who have left it since included.
     *
     * @param int[] $groupids
     * @return int[] group id => students
     */
    private static function class_sizes(array $groupids): array {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($groupids ?: [0], SQL_PARAMS_NAMED, 'cs');
        $sizes = [];
        foreach ($DB->get_records_select('groups_members', "groupid $in", $params, '', 'id, groupid, userid') as $row) {
            if (!isset(self::$teachers[(int) $row->groupid][(int) $row->userid])) {
                $sizes[(int) $row->groupid] = ($sizes[(int) $row->groupid] ?? 0) + 1;
            }
        }
        return $sizes;
    }

    /**
     * A class's name.
     *
     * @param int $groupid 0 for answers whose class cannot be told
     * @return string
     */
    private static function class_name(int $groupid): string {
        return self::$classes[$groupid]->name ?? self::str('noclass');
    }

    /**
     * How many students answered, out of the class where that is known.
     *
     * @param stdClass $tally
     * @param int $size
     * @return string
     */
    private static function answered(stdClass $tally, int $size): string {
        return $size < $tally->students ? (string) $tally->students
            : self::str('answered_of', (object) ['n' => $tally->students, 'size' => $size]);
    }

    /**
     * A table for the template: text columns, then figures on the right.
     *
     * @param string[] $texts headings
     * @param string[] $figures headings
     * @param array[] $rows from row()
     * @return array
     */
    private static function table(array $texts, array $figures, array $rows): array {
        return ['table' => ['head' => self::row($texts, $figures)['cells'], 'rows' => $rows]];
    }

    /**
     * A row for the template.
     *
     * @param string[] $texts as HTML
     * @param array $figures
     * @param bool $strong
     * @return array
     */
    private static function row(array $texts, array $figures, bool $strong = false): array {
        return ['strong' => $strong, 'cells' => array_merge(
            array_map(static fn($text) => ['html' => $text, 'figure' => false], $texts),
            array_map(static fn($text) => ['html' => (string) $text, 'figure' => true], $figures)
        )];
    }

    /**
     * A date for the page.
     *
     * @param int $time
     * @return string
     */
    private static function day(int $time): string {
        return \local_meetinghouse_core\schedule_day::format($time, get_string('strftimedate', 'langconfig'));
    }

    /**
     * One of this page's strings.
     *
     * @param string $key without its prefix
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string('stfb_' . $key, 'local_meetinghouse_transcript', $a);
    }
}
