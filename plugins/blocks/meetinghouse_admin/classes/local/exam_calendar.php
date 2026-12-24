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

use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\school_scope;

/**
 * The class sittings and makeups a set of quizzes delivers, and where a
 * moment falls against them. Shared by the exam session and exam preview
 * reports.
 *
 * Only sittings and makeups of exam schemes of the viewer's cohorts are
 * read, so on a course two schools share neither sees the other's dates.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class exam_calendar {
    /** The language component of every string used here. */
    private const COMPONENT = 'block_meetinghouse_admin';

    /** @var array course module id => entries in time order */
    private array $entries = [];

    /** @var array group id => user id => true */
    private array $members = [];

    /** @var array "group id:day" => user ids of the teachers scheduled for the class */
    private array $teachers = [];

    /**
     * Read the sittings and makeups of these quizzes.
     *
     * @param int[] $cmids Course module ids
     */
    public function __construct(array $cmids) {
        global $DB;

        $cmids = array_values(array_unique(array_map('intval', $cmids)));
        if (!$cmids) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cal');
        [$scopesql, $scopeparams] = self::scope('s.cohortid', 'cals');
        $from = "JOIN {local_meetinghouse_transcript_exams} e ON e.id = t.examid
                 JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                 JOIN {groups} g ON g.id = t.groupid
                WHERE t.sittingdate > 0 AND t.cmid $insql $scopesql";
        $sittings = $DB->get_records_sql(
            "SELECT t.id, t.cmid, t.groupid, t.mode, t.sittingdate, t.starttime, t.duration, t.part, t.component,
                    g.name AS groupname, e.name AS examname
               FROM {local_meetinghouse_transcript_exam_sittings} t
               $from AND t.status <> 'orphaned'",
            $params + $scopeparams
        );
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $makeups = $DB->get_records_sql(
            "SELECT t.id, t.cmid, t.groupid, t.mode, t.sittingdate, t.starttime, t.duration, t.part, t.component,
                    t.userid, g.name AS groupname, e.name AS examname, $namefields
               FROM {local_meetinghouse_transcript_exam_makeups} t
               JOIN {user} u ON u.id = t.userid
               $from AND t.status <> :cancelled",
            $params + $scopeparams + ['cancelled' => exam_makeup_manager::CANCELLED]
        );

        foreach ($sittings as $row) {
            $this->add($row, 0, '', exam_quiz_manager::default_window($row));
        }
        foreach ($makeups as $row) {
            $this->add($row, (int) $row->userid, fullname($row), exam_makeup_manager::window($row));
        }
        foreach ($this->entries as &$entries) {
            usort($entries, fn($a, $b) => [$a->start, $a->class] <=> [$b->start, $b->class]);
        }
        unset($entries);

        $groupids = array_unique(array_merge(array_column($sittings, 'groupid'), array_column($makeups, 'groupid')));
        if ($groupids) {
            [$insql, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'calg');
            $rs = $DB->get_recordset_select('groups_members', "groupid $insql", $params, '', 'id, groupid, userid');
            foreach ($rs as $member) {
                $this->members[(int) $member->groupid][(int) $member->userid] = true;
            }
            $rs->close();
        }
    }

    /**
     * SQL that is true for a quiz that counts as an exam: one marked so on
     * the page that classifies quizzes, or one a sitting or makeup of the
     * viewer's classes is held on, since a makeup may use any quiz of the
     * course.
     *
     * @param string $quizcolumn Column holding the quiz id
     * @param string $cmcolumn Column holding the course module id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function exam_sql(string $quizcolumn, string $cmcolumn, string $prefix): array {
        $sql = "EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_examrev_flagged} {$prefix}f
                         WHERE {$prefix}f.quizid = $quizcolumn)";
        $params = [$prefix . 'orphaned' => 'orphaned', $prefix . 'cancelled' => exam_makeup_manager::CANCELLED];
        foreach (['sittings' => 'orphaned', 'makeups' => 'cancelled'] as $table => $dead) {
            $alias = $prefix . $table[0];
            [$scopesql, $scopeparams] = self::scope("{$alias}s.cohortid", $alias);
            $params += $scopeparams;
            $sql .= " OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_{$table}} {$alias}t
                                   JOIN {local_meetinghouse_transcript_exams} {$alias}e ON {$alias}e.id = {$alias}t.examid
                                   JOIN {local_meetinghouse_transcript_exam_schemes} {$alias}s ON {$alias}s.id = {$alias}e.schemeid
                                  WHERE {$alias}t.cmid = $cmcolumn AND {$alias}t.status <> :{$prefix}{$dead} $scopesql)";
        }
        return ["($sql)", $params];
    }

    /**
     * SQL that is true for a course the viewer's reports may name: one with
     * students of their school in it, or with no school's. Staff do not count,
     * or a teacher of two schools would open each one's courses to the other.
     *
     * @param string $coursecolumn Column holding the course id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params], always true for a site admin
     */
    public static function course_sql(string $coursecolumn, string $prefix): array {
        global $DB;
        if (!school::is_scoped()) {
            return ['1 = 1', []];
        }
        $tenantids = school::tenant_ids();
        if (!$tenantids) {
            return ['1 = 0', []];
        }
        $students = "SELECT 1
                       FROM {enrol} {$prefix}e
                       JOIN {user_enrolments} {$prefix}ue ON {$prefix}ue.enrolid = {$prefix}e.id
                       JOIN {cohort_members} {$prefix}cm ON {$prefix}cm.userid = {$prefix}ue.userid
                       JOIN {local_meetinghouse_transcript_tenant_cohorts} {$prefix}tc
                            ON {$prefix}tc.cohortid = {$prefix}cm.cohortid
                      WHERE {$prefix}e.courseid = $coursecolumn";
        [$insql, $params] = $DB->get_in_or_equal($tenantids, SQL_PARAMS_NAMED, $prefix);
        return ["(EXISTS ($students AND {$prefix}tc.tenantid $insql) OR NOT EXISTS ($students))", $params];
    }

    /**
     * The name of a course picked in a filter that has nothing to show.
     *
     * @param int $courseid
     * @return string
     * @throws \moodle_exception When it is not the viewer's to see, the same as when it does not exist
     */
    public static function course_name(int $courseid): string {
        global $DB;
        [$sql, $params] = self::course_sql('c.id', 'cn');
        $name = $DB->get_field_sql("SELECT c.fullname FROM {course} c WHERE c.id = :id AND $sql", $params + ['id' => $courseid]);
        if ($name === false) {
            throw new \moodle_exception('invalidcourseid');
        }
        return format_string($name, true, ['escape' => false]);
    }

    /**
     * Everything held on this quiz, in time order.
     *
     * @param int $cmid
     * @return \stdClass[] {groupid, class, exam, userid (0 for a class sitting), student, day, timed,
     *                    start, open, close}
     */
    public function entries(int $cmid): array {
        return $this->entries[$cmid] ?? [];
    }

    /**
     * Is this the person's own class: one the hub's schedule has them
     * teaching around that day, or a group they belong to?
     *
     * @param \stdClass $entry From entries()
     * @param int $userid
     * @return bool
     */
    public function is_own(\stdClass $entry, int $userid): bool {
        if (isset($this->members[$entry->groupid][$userid])) {
            return true;
        }
        $key = $entry->groupid . ':' . $entry->day;
        $this->teachers[$key] ??= exam_schedule_engine::group_teachers($entry->groupid, $entry->day);
        return in_array($userid, $this->teachers[$key], true);
    }

    /**
     * What a student's attempt was sat as: their makeup when it began in the
     * makeup's window, else the sitting of their class, else outside it.
     *
     * @param int $cmid
     * @param int $userid
     * @param int $time When the attempt began
     * @return string
     */
    public function describe_attempt(int $cmid, int $userid, int $time): string {
        $mine = array_filter($this->entries($cmid), fn($entry) => $entry->userid === $userid
            || (!$entry->userid && isset($this->members[$entry->groupid][$userid])));
        if (!$mine) {
            return get_string('examsessions_nositting', self::COMPONENT);
        }
        $within = array_filter($mine, fn($entry) => self::holds($entry, $time));
        $makeups = array_filter($within, fn($entry) => $entry->userid);
        if ($within) {
            return self::label(reset($makeups) ?: reset($within));
        }
        return get_string('examsessions_outside', self::COMPONENT, self::label(self::nearest($mine, $time)));
    }

    /**
     * Where the start of a staff member's preview falls against the exam.
     *
     * Inside the window of a makeup it is the makeup's, however far off the
     * class's own sitting is. Otherwise it is measured against the sitting of
     * their own class, a makeup on this quiz when the class sat another one,
     * and only then against the nearest sitting of any class.
     *
     * @param int $cmid
     * @param int $userid
     * @param int $time When the preview began
     * @return array [text, before|during|after or '' when it has no place]
     */
    public function place(int $cmid, int $userid, int $time): array {
        $pools = ['own' => [], 'ownmakeup' => [], 'other' => [], 'othermakeup' => []];
        foreach ($this->entries($cmid) as $entry) {
            $pools[($this->is_own($entry, $userid) ? 'own' : 'other') . ($entry->userid ? 'makeup' : '')][] = $entry;
        }
        foreach (['own', 'ownmakeup', 'othermakeup'] as $pool) {
            $within = array_filter($pools[$pool], fn($entry) => $entry->timed && self::holds($entry, $time));
            if ($within) {
                return [get_string('exampreviews_during', self::COMPONENT, self::name(self::nearest($within, $time))), 'during'];
            }
        }
        foreach ($pools as $pool => $entries) {
            if ($entries) {
                [$text, $bucket] = self::relative(self::nearest($entries, $time), $time);
                if ($pool === 'other' || $pool === 'othermakeup') {
                    $text = get_string('exampreviews_nearest', self::COMPONENT, $text);
                }
                return [$text, $bucket];
            }
        }
        return [get_string('exampreviews_nositting', self::COMPONENT), ''];
    }

    /**
     * One entry as the reports list it: whose it is, the paper, the day and the time.
     *
     * @param \stdClass $entry From entries()
     * @return string
     */
    public static function label(\stdClass $entry): string {
        $when = self::format($entry->start, $entry->timed ? '%a %Y-%m-%d %H:%M' : '%a %Y-%m-%d');
        return get_string($entry->userid ? 'examcalendar_makeuplabel' : 'examcalendar_sittinglabel', self::COMPONENT, (object) [
            'class' => $entry->class, 'exam' => $entry->exam, 'student' => $entry->student, 'when' => $when]);
    }

    /**
     * A time in the site timezone, as the sibling pages show it.
     *
     * @param int $time
     * @param string $format
     * @return string
     */
    public static function format(int $time, string $format = '%Y-%m-%d %H:%M'): string {
        return userdate($time, $format, forensics_engine::zone(), false);
    }

    /**
     * Midnight of a typed day in the site timezone; the fallback when it is
     * not a day.
     *
     * @param string $value As a date field sends it
     * @param string $fallback Anything DateTime reads
     * @return \DateTime
     */
    public static function day(string $value, string $fallback = 'today'): \DateTime {
        $zone = new \DateTimeZone(forensics_engine::zone());
        $day = \DateTime::createFromFormat('!Y-m-d', $value, $zone);
        return $day && $day->format('Y-m-d') === $value ? $day : new \DateTime($fallback, $zone);
    }

    /**
     * Keep one row of either table.
     *
     * @param \stdClass $row
     * @param int $userid The student of a makeup, 0 for a class sitting
     * @param string $student
     * @param int[] $window [open, close]
     */
    private function add(\stdClass $row, int $userid, string $student, array $window): void {
        $paper = trim(strtoupper($row->part) . ' ' . $row->component);
        $this->entries[(int) $row->cmid][] = (object) [
            'groupid' => (int) $row->groupid,
            'class' => format_string($row->groupname, true, ['escape' => false]),
            'exam' => format_string($row->examname, true, ['escape' => false]) . ($paper === '' ? '' : ' (' . $paper . ')'),
            'userid' => $userid,
            'student' => $student,
            'day' => (int) $row->sittingdate,
            // A sitting may be on the schedule before its hour is known.
            'timed' => $row->starttime !== null,
            'start' => exam_quiz_manager::scheduled_start($row),
            'open' => $window[0],
            'close' => $window[1],
        ];
    }

    /**
     * SQL holding a scheme's cohort to the viewer's, ready to append.
     *
     * @param string $column
     * @param string $prefix
     * @return array [string $sql, array $params]
     */
    private static function scope(string $column, string $prefix): array {
        [$sql, $params] = school_scope::cohort_in_sql($column, $prefix);
        return [$sql === '' ? '' : "AND $sql", $params];
    }

    /**
     * Does the moment fall in the entry's window? One with no hour holds its
     * whole day.
     *
     * @param \stdClass $entry
     * @param int $time
     * @return bool
     */
    private static function holds(\stdClass $entry, int $time): bool {
        return $entry->timed ? $time >= $entry->open && $time <= $entry->close : self::days_between($entry->start, $time) === 0;
    }

    /**
     * The entry whose start is closest to a moment.
     *
     * @param \stdClass[] $entries Not empty
     * @param int $time
     * @return \stdClass
     */
    private static function nearest(array $entries, int $time): \stdClass {
        usort($entries, fn($a, $b) => abs($a->start - $time) <=> abs($b->start - $time));
        return $entries[0];
    }

    /**
     * An entry inside a sentence: the sitting of a class, or the makeup of a
     * student.
     *
     * @param \stdClass $entry
     * @return string
     */
    private static function name(\stdClass $entry): string {
        return get_string($entry->userid ? 'examcalendar_makeupof' : 'examcalendar_sittingof', self::COMPONENT, $entry);
    }

    /**
     * Calendar days from one moment to another in the site timezone.
     *
     * @param int $from
     * @param int $to
     * @return int Negative when $to is the earlier day
     */
    private static function days_between(int $from, int $to): int {
        // Compared as plain dates, so a clock change between them never makes a day short.
        $day = fn(int $time) => new \DateTime(self::format($time, '%Y-%m-%d'), new \DateTimeZone('UTC'));
        return (int) $day($from)->diff($day($to))->format('%r%a');
    }

    /**
     * Where a moment falls against one entry.
     *
     * @param \stdClass $entry
     * @param int $time
     * @return array [text, before|during|after or '']
     */
    private static function relative(\stdClass $entry, int $time): array {
        $name = self::name($entry);
        $days = self::days_between($entry->start, $time);
        if (!$entry->timed && $days === 0) {
            return [get_string('exampreviews_sameday', self::COMPONENT, $name), ''];
        }
        if ($entry->timed && self::holds($entry, $time)) {
            return [get_string('exampreviews_during', self::COMPONENT, $name), 'during'];
        }
        $bucket = $time < $entry->start ? 'before' : 'after';
        $suffix = [0 => '_sameday', 1 => '_day'][abs($days)] ?? '_days';
        return [get_string('exampreviews_' . $bucket . $suffix, self::COMPONENT, (object) [
            'days' => abs($days), 'name' => $name]), $bucket];
    }
}
