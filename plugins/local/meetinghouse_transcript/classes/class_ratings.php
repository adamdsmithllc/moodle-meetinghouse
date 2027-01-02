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
 * Teachers' ratings of their students, with a note, for the client report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use stdClass;

/**
 * Teachers' ratings of their students, with a note, for the client report.
 *
 * Not to be taken for student_feedback, where students rate their teachers.
 *
 * One row for a student, a class group and a teacher, updated in place. A row
 * points at a label of the scale, and a label that somebody has been given is
 * never changed: new words or a new color make a new label and the old one is
 * offered no more. So a rating always prints as it was given.
 *
 * Who counts as a teacher of a class is decided here, once, so that the rating
 * page, the requests and the teacher's dashboard agree.
 */
class class_ratings {
    /** The ratings. */
    public const TABLE = 'local_meetinghouse_transcript_class_ratings';

    /** The scales. */
    public const LABELS = 'local_meetinghouse_transcript_class_rating_labels';

    /** Capability of a teacher, in the course. */
    public const GIVE = 'local/meetinghouse_transcript:giveclassratings';

    /** Capability of the office, on the whole site. */
    public const MANAGE = 'local/meetinghouse_transcript:manageclassratings';

    /** The hub's mark on a group place or a role it gave somebody who only covers a class. */
    private const COVER = 'local_meetinghouse_hub';

    // The scale.

    /**
     * The ratings a school's teachers choose from, in order.
     *
     * @param int $tenantid The school, 0 for the scale of the schools without their own
     * @return stdClass[] by label id: id, tenantid, label, color (six hex digits or null)
     */
    public static function scale(int $tenantid): array {
        global $DB;
        $scale = $DB->get_records(self::LABELS, ['tenantid' => $tenantid, 'offered' => 1], 'sortorder, id');
        return $scale || !$tenantid ? $scale : self::scale(0);
    }

    /**
     * Ratings of a school that are offered no more and that students still have.
     *
     * @param int $tenantid
     * @return stdClass[] by label id
     */
    public static function kept(int $tenantid): array {
        global $DB;
        return $DB->get_records(self::LABELS, ['tenantid' => $tenantid, 'offered' => 0], 'sortorder, id');
    }

    /**
     * Store a school's scale.
     *
     * A label somebody has been given is left as it is. Its new wording or
     * color becomes a label of its own, and so does every label of a school
     * that used the common scale until now.
     *
     * @param int $tenantid
     * @param stdClass[] $rows In order: id (0 for a new one), label, color (six hex digits or null)
     */
    public static function save_scale(int $tenantid, array $rows): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $own = $DB->get_records(self::LABELS, ['tenantid' => $tenantid], 'offered DESC, id');
        $used = [];
        if ($own) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($own));
            $used = array_flip($DB->get_fieldset_select(self::TABLE, 'DISTINCT labelid', "labelid $in", $params));
        }
        $same = static fn($a, $b) => $a->label === $b->label && (string) $a->color === (string) $b->color;
        $claimed = [];
        // Rows that stand as they were first, so that no other row takes their label.
        foreach ($rows as $order => $row) {
            if (isset($own[$row->id]) && $same($own[$row->id], $row)) {
                $claimed[$order] = (int) $row->id;
            }
        }
        foreach ($rows as $order => $row) {
            $id = $claimed[$order] ?? 0;
            foreach ($id ? [] : $own as $label) {
                if (!in_array((int) $label->id, $claimed, true) && $same($label, $row)) {
                    $id = (int) $label->id;
                    break;
                }
            }
            if (!$id && isset($own[$row->id]) && !isset($used[$row->id]) && !in_array((int) $row->id, $claimed, true)) {
                $id = (int) $row->id;
            }
            $record = (object) ['tenantid' => $tenantid, 'label' => $row->label, 'color' => $row->color, 'sortorder' => $order,
                'offered' => 1];
            if ($id) {
                $DB->update_record(self::LABELS, (object) (['id' => $id] + (array) $record));
            } else {
                $id = (int) $DB->insert_record(self::LABELS, $record);
            }
            $claimed[$order] = $id;
        }
        foreach (array_diff(array_keys($own), $claimed) as $id) {
            if (isset($used[$id])) {
                $DB->set_field(self::LABELS, 'offered', 0, ['id' => $id]);
            } else {
                $DB->delete_records(self::LABELS, ['id' => $id]);
            }
        }
        $transaction->allow_commit();
    }

    /**
     * How many ratings each label has been given for.
     *
     * @param int[] $labelids
     * @return array label id => count
     */
    public static function uses(array $labelids): array {
        global $DB;
        if (!$labelids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($labelids);
        return array_map('intval', $DB->get_records_sql_menu(
            'SELECT labelid, COUNT(1) FROM {' . self::TABLE . "} WHERE labelid $in GROUP BY labelid",
            $params
        ));
    }

    /**
     * Black or white, whichever reads better on a color.
     *
     * @param string|null $color Six hex digits
     * @return string Six hex digits
     */
    public static function ink(?string $color): string {
        if ((string) $color === '') {
            return '000000';
        }
        // Relative luminance as WCAG defines it; at 0.179 both contrasts are equal.
        [$r, $g, $b] = array_map(static function ($part) {
            $part = hexdec($part) / 255;
            return $part <= 0.03928 ? $part / 12.92 : (($part + 0.055) / 1.055) ** 2.4;
        }, str_split($color, 2));
        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b > 0.179 ? '000000' : 'FFFFFF';
    }

    // Classes, their teachers and their students.

    /**
     * A class by its group. A group of a transcript course only stands for a
     * class, so it is none itself.
     *
     * @param int $groupid
     * @return stdClass|null id, name, courseid, course (short name)
     */
    public static function find(int $groupid): ?stdClass {
        return self::groups('g.id = :gid', ['gid' => $groupid])[$groupid] ?? null;
    }

    /**
     * Class groups by a condition, by course and name.
     *
     * @param string $where On {groups} g and {course} c
     * @param array $params
     * @return stdClass[] by group id: id, name, courseid, course
     */
    private static function groups(string $where, array $params): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT g.id, g.name, g.courseid, c.shortname AS course
               FROM {groups} g
               JOIN {course} c ON c.id = g.courseid
              WHERE $where
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_course_classes} tcc WHERE tcc.groupid = g.id)
           ORDER BY c.shortname, g.name, g.id",
            $params
        );
    }

    /**
     * The school of a class: the one that most of its members are students of.
     *
     * @param int $groupid
     * @return int 0 when they belong to none
     */
    public static function school_of(int $groupid): int {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT tc.tenantid, COUNT(DISTINCT gm.userid) AS members
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
              WHERE gm.groupid = ?
           GROUP BY tc.tenantid
           ORDER BY members DESC, tc.tenantid",
            [$groupid],
            0,
            1
        );
        return (int) (reset($rows)->tenantid ?? 0);
    }

    /**
     * The teachers of some classes: the current ones by name, then those who
     * may still rate although the class is no longer theirs.
     *
     * A teacher is in the class group with a teaching role in the course, has
     * an open account and the right to rate, and is staff of the school whose
     * students sit in the class: somebody taken out of a school keeps their
     * course roles. Whoever only covers the class for a day is not its teacher.
     *
     * A class that ends takes the place and the role from its teachers, and the
     * office asks for ratings about then. So while a request is open, the
     * people of taught() count as well.
     *
     * @param int[] $groupids
     * @param bool $asking The office is about to ask, so each class counts as asked about now
     * @return array group id => [user id => name]
     */
    public static function teachers(array $groupids, bool $asking = false): array {
        global $DB;

        $groupids = array_unique(array_filter(array_map('intval', $groupids)));
        if (!$groupids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'crg');
        [$notoffice, $roleparams] = $DB->get_in_or_equal(student_feedback::OFFICE_ROLES, SQL_PARAMS_NAMED, 'cro', false);
        [$staff, $staffparams] = self::staff_sql('gm.groupid');
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_recordset_sql(
            "SELECT gm.groupid, g.courseid, u.id, $names
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
               JOIN {user} u ON u.id = gm.userid AND u.deleted = 0 AND u.suspended = 0
              WHERE gm.groupid $in AND gm.component <> :cover1
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_course_classes} tcc WHERE tcc.groupid = g.id)
                AND EXISTS (SELECT 1
                              FROM {role_assignments} ra
                              JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
                              JOIN {role} r ON r.id = ra.roleid
                             WHERE ra.userid = u.id AND ctx.instanceid = g.courseid AND ra.component <> :cover2
                               AND r.archetype IN ('teacher', 'editingteacher') AND r.shortname $notoffice)
                AND $staff
           ORDER BY u.firstname, u.lastname, u.id",
            $params + $roleparams + $staffparams + ['cover1' => self::COVER, 'cover2' => self::COVER, 'level' => CONTEXT_COURSE]
        );
        $out = [];
        foreach ($rows as $row) {
            if (has_capability(self::GIVE, \context_course::instance((int) $row->courseid), (int) $row->id)) {
                $out[(int) $row->groupid][(int) $row->id] = fullname($row);
            }
        }
        $rows->close();
        foreach (self::taught($groupids, $asking) as $groupid => $people) {
            $out[$groupid] = ($out[$groupid] ?? []) + $people;
        }
        return $out;
    }

    /**
     * SQL that is true for a user u who is staff of the school whose students sit in a class, or a site administrator.
     *
     * @param string $group Column holding the class group
     * @return array [string $sql, array $params]
     */
    private static function staff_sql(string $group): array {
        global $CFG, $DB;
        [$admins, $params] = $DB->get_in_or_equal(explode(',', $CFG->siteadmins), SQL_PARAMS_NAMED, 'cra');
        return ["(u.id $admins
                     OR EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_tenant_users} tu
                                  JOIN {local_meetinghouse_transcript_tenants} t ON t.id = tu.tenantid AND t.active = 1
                                  JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.tenantid = t.id
                                  JOIN {cohort_members} cm ON cm.cohortid = tc.cohortid
                                  JOIN {groups_members} sgm ON sgm.userid = cm.userid AND sgm.userid <> tu.userid
                                 WHERE tu.userid = u.id AND sgm.groupid = $group))", $params];
    }

    /**
     * Who had each class on the hub's schedule when the office asked, for the classes with an open request.
     *
     * That is everybody who ever taught a class that was over by then. While a class still ran it is those who
     * taught it that day, and not a teacher who had handed it over before.
     *
     * @param int[] $groupids
     * @param bool $asking As for teachers()
     * @return array group id => [user id => name], by name
     */
    private static function taught(array $groupids, bool $asking): array {
        global $DB;

        [$in, $params] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'crt');
        $asked = $asking ? array_fill_keys($groupids, time()) : $DB->get_records_sql_menu(
            'SELECT groupid, MAX(timecreated) FROM {' . class_rating_request::TABLE . "}
              WHERE timeclosed = 0 AND groupid $in GROUP BY groupid",
            $params
        );
        if (!$asked || !self::has_schedule()) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($asked), SQL_PARAMS_NAMED, 'crt');
        [$staff, $staffparams] = self::staff_sql('cl.groupid');
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_recordset_sql(
            "SELECT s.id AS rowid, s.classid, s.effectiveto, s.timemodified, cl.status, cl.groupid, g.courseid, u.id, $names
               FROM {local_meetinghouse_hub_schedule} s
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = s.classid
               JOIN {groups} g ON g.id = cl.groupid
               JOIN {user} u ON u.id = s.userid AND u.deleted = 0 AND u.suspended = 0
              WHERE cl.groupid $in AND s.effectivefrom <= :now AND $staff
           ORDER BY u.firstname, u.lastname, u.id, s.id",
            $params + $staffparams + ['now' => time()]
        );
        $classes = [];
        foreach ($rows as $row) {
            $classes[(int) $row->classid][] = $row;
        }
        $rows->close();

        $out = [];
        foreach ($classes as $rows) {
            $time = (int) $asked[$rows[0]->groupid];
            $day = schedule_day::midnight($time);
            // A row ended by hand reads as ended the day before, so the time of the change tells what stood when asked.
            $stood = array_filter($rows, static fn($row) => !(int) $row->effectiveto || (int) $row->effectiveto >= $day
                || (int) $row->timemodified >= $time);
            $rows = $stood || $rows[0]->status !== 'ended' ? $stood : $rows;
            // A teacher has a row for each lesson of the week.
            foreach (array_column($rows, null, 'id') as $row) {
                if (self::could_rate((int) $row->courseid, (int) $row->id)) {
                    $out[(int) $row->groupid][(int) $row->id] = fullname($row);
                }
            }
        }
        return $out;
    }

    /**
     * Whether somebody who taught in a course had the right to rate there. The hub takes its teaching role back when
     * a class ends, so the role is asked, and not only the person.
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    private static function could_rate(int $courseid, int $userid): bool {
        $context = \context_course::instance($courseid);
        $roleid = (int) \local_meetinghouse_hub\teaching_role::resolve();
        [$allowed, $prohibited] = get_roles_with_cap_in_context($context, self::GIVE);
        return (isset($allowed[$roleid]) && !isset($prohibited[$roleid])) || has_capability(self::GIVE, $context, $userid);
    }

    /**
     * Whether the hub, which keeps the schedule, is installed.
     *
     * @return bool
     */
    private static function has_schedule(): bool {
        global $DB;
        return $DB->get_manager()->table_exists('local_meetinghouse_hub_schedule');
    }

    /**
     * SQL that is true when a person may be a teacher of a class, now or before. teachers() decides.
     *
     * @param string $group Column holding the class group
     * @param int $userid
     * @return array [string $now, string $before, array $params]
     */
    public static function candidate_sql(string $group, int $userid): array {
        $now = "EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.groupid = $group AND gm.userid = :crnow)";
        if (!self::has_schedule()) {
            return [$now, '1 = 0', ['crnow' => $userid]];
        }
        $before = "EXISTS (SELECT 1
                             FROM {local_meetinghouse_hub_schedule} hs
                             JOIN {local_meetinghouse_hub_classes} hc ON hc.id = hs.classid
                            WHERE hc.groupid = $group AND hs.userid = :crbefore)";
        return [$now, $before, ['crnow' => $userid, 'crbefore' => $userid]];
    }

    /**
     * The classes this person teaches now, and those they taught that the office still asks about, by course and name.
     *
     * @param int $userid
     * @return stdClass[] by group id, as find()
     */
    public static function my_classes(int $userid): array {
        [$now, $before, $params] = self::candidate_sql('g.id', $userid);
        $groups = self::groups(
            "($now OR ($before AND EXISTS (SELECT 1 FROM {" . class_rating_request::TABLE . "} r
                                            WHERE r.groupid = g.id AND r.timeclosed = 0)))",
            $params
        );
        $teachers = self::teachers(array_keys($groups));
        return array_filter($groups, static fn($group) => isset($teachers[(int) $group->id][$userid]));
    }

    /**
     * The students of a class that the viewer may see, by name: no staff of
     * the course, and nobody who has left.
     *
     * @param stdClass $class From find()
     * @return stdClass[] by user id: id and the name fields
     */
    public static function students(stdClass $class): array {
        global $DB;

        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$school, $params] = school_scope::user_in_sql('u.id', 'crs');
        $users = $DB->get_records_sql(
            "SELECT u.id, $names
               FROM {user} u
               JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :gid
              WHERE u.deleted = 0" . ($school === '' ? '' : " AND $school") . "
                AND NOT EXISTS (SELECT 1
                                  FROM {role_assignments} ra
                                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
                                  JOIN {role} r ON r.id = ra.roleid
                                 WHERE ra.userid = u.id AND ctx.instanceid = :cid
                                   AND r.archetype IN ('teacher', 'editingteacher', 'manager', 'coursecreator'))
           ORDER BY u.firstname, u.lastname, u.id",
            $params + ['gid' => (int) $class->id, 'cid' => (int) $class->courseid, 'level' => CONTEXT_COURSE]
        );
        return array_diff_key(
            $users,
            student_status::inactive_in_course((int) $class->courseid, array_map('intval', array_keys($users)))
        );
    }

    // The ratings.

    /**
     * Every rating and note on some classes.
     *
     * @param int[] $groupids
     * @return array group id => student id => teacher id (0, -1, and so on when their data was deleted) =>
     *     {labelid, label, color, ink, note, timemodified}; label is '' and color null when only a note was written
     */
    public static function for_groups(array $groupids): array {
        global $DB;

        $groupids = array_unique(array_filter(array_map('intval', $groupids)));
        if (!$groupids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($groupids);
        $rows = $DB->get_recordset_sql(
            'SELECT r.groupid, r.userid, r.teacherid, r.labelid, r.note, r.timemodified, l.label, l.color
               FROM {' . self::TABLE . '} r
          LEFT JOIN {' . self::LABELS . "} l ON l.id = r.labelid
              WHERE r.groupid $in
           ORDER BY r.id",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $teacherid = (int) $row->teacherid;
            // Two teachers whose data was deleted are two ratings still. They are counted for each student, so the
            // report has as many columns for them as one student has such ratings, and not one for each row.
            while (!(int) $row->teacherid && isset($out[(int) $row->groupid][(int) $row->userid][$teacherid])) {
                $teacherid--;
            }
            $out[(int) $row->groupid][(int) $row->userid][$teacherid] = (object) [
                'labelid' => (int) $row->labelid,
                'label' => (string) $row->label,
                'color' => $row->color ?: null,
                'ink' => self::ink($row->color),
                'note' => (string) $row->note,
                'timemodified' => (int) $row->timemodified,
            ];
        }
        $rows->close();
        return $out;
    }

    /**
     * Names of teachers who have rated, for the report: also of those who no
     * longer teach the class, because what they wrote still prints.
     *
     * @param int[] $teacherids
     * @return array user id => name, by name
     */
    public static function names(array $teacherids): array {
        global $DB;
        $teacherids = array_unique(array_map('intval', $teacherids));
        if (!$teacherids) {
            return [];
        }
        $fields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        $people = $DB->get_records_list('user', 'id', $teacherids, 'firstname, lastname, id', 'id, ' . $fields);
        $out = array_map(static fn($person) => fullname($person), $people);
        foreach (array_diff($teacherids, array_keys($out)) as $gone) {
            $out[$gone] = get_string('crate_formerteacher', 'local_meetinghouse_transcript');
        }
        return $out;
    }

    /**
     * Store one teacher's ratings of a class, all of them or none.
     *
     * A student with neither a rating nor a note has no row. A rating that is
     * not offered, because the office took it off the scale while the page was
     * open, leaves the student with the rating they had; the note is saved.
     *
     * @param stdClass $class From find()
     * @param int $teacherid
     * @param array $given student id => {labelid (0 for none), note}; the page checks who is a student
     * @return int[] students whose rating was not offered any more
     */
    public static function save(stdClass $class, int $teacherid, array $given): array {
        global $DB;

        $scale = self::scale(self::school_of((int) $class->id));
        $refused = [];
        $transaction = $DB->start_delegated_transaction();
        $rows = $DB->get_records(
            self::TABLE,
            ['groupid' => (int) $class->id, 'teacherid' => $teacherid],
            '',
            'userid, id, labelid, note'
        );
        foreach ($given as $userid => $new) {
            $row = $rows[$userid] ?? null;
            $labelid = (int) $new->labelid;
            $note = trim($new->note);
            if ($labelid && !isset($scale[$labelid]) && $labelid !== (int) ($row->labelid ?? 0)) {
                $labelid = (int) ($row->labelid ?? 0);
                $refused[] = (int) $userid;
            }
            if (!$labelid && $note === '') {
                if ($row) {
                    $DB->delete_records(self::TABLE, ['id' => $row->id]);
                }
                continue;
            }
            // The page posts every student. An unchanged row keeps the time the teacher last changed it.
            if ($row && $labelid === (int) $row->labelid && $note === (string) $row->note) {
                continue;
            }
            $record = (object) ['labelid' => $labelid ?: null, 'note' => $note, 'timemodified' => time()];
            if ($row) {
                $record->id = $row->id;
                $DB->update_record(self::TABLE, $record);
            } else {
                $record->groupid = (int) $class->id;
                $record->userid = (int) $userid;
                $record->teacherid = $teacherid;
                $record->timecreated = $record->timemodified;
                $DB->insert_record(self::TABLE, $record);
            }
        }
        $transaction->allow_commit();
        return $refused;
    }

    /**
     * Drop what points at a deleted group: without the class nothing prints it.
     *
     * @param int $groupid
     */
    public static function forget_group(int $groupid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['groupid' => $groupid]);
        $DB->delete_records(report_notes::TABLE, ['groupid' => $groupid]);
        class_rating_request::forget('groupid = ?', $groupid);
    }
}
