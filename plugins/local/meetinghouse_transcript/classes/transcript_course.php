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
 * The transcript course of a program and the classes laid out in it.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Reads which group of a transcript course stands for which class.
 *
 * A class studies in the course of its level, where its group, its exam scheme
 * and its quizzes are. The transcript course holds what is on record for the whole
 * program, and has a group of its own for each class. Classes that share
 * a name in successive courses share one group, so a class that moves up
 * a level stays in its place.
 */
class transcript_course {
    /** The link table. */
    private const TABLE = 'local_meetinghouse_transcript_course_classes';

    /** The transcript course of each program. */
    public const COURSES = 'local_meetinghouse_transcript_courses';

    /** The class groups a transcript course keeps, and the section of each. */
    public const GROUPS = 'local_meetinghouse_transcript_course_groups';

    /**
     * The transcript course of a program that has been laid out by class.
     *
     * @param int $cohortid
     * @return int Course id, 0 when there is none
     */
    public static function id_for_cohort(int $cohortid): int {
        global $DB;
        return (int) $DB->get_field(self::COURSES, 'courseid', ['cohortid' => $cohortid]) ?: (int) $DB->get_field_sql(
            "SELECT MIN(courseid) FROM {" . self::TABLE . "} WHERE cohortid = ?",
            [$cohortid]
        );
    }

    /**
     * The programs whose transcript course is among these courses.
     *
     * @param int[] $courseids
     * @return int[] course id => cohort id, the newest course first
     */
    public static function cohorts_for_courses(array $courseids): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($courseids);
        return array_map('intval', $DB->get_records_select_menu(
            self::COURSES,
            "courseid $in",
            $params,
            'id DESC',
            'courseid, cohortid'
        ));
    }

    /**
     * The one register of a program, in its transcript course.
     *
     * @param int $cohortid
     * @return int mhattendance instance id, 0 when there is none
     */
    public static function register_id(int $cohortid): int {
        global $DB;
        return (int) $DB->get_field_sql(
            "SELECT MIN(a.id)
               FROM {" . self::COURSES . "} tc
               JOIN {mhattendance} a ON a.course = tc.courseid AND (a.groupid = 0 OR a.groupid IS NULL)
              WHERE tc.cohortid = ?",
            [$cohortid]
        );
    }

    /**
     * SQL that is true for a group that is not a transcript course's. Such a group
     * lists a class a second time, so whoever counts or offers classes leaves it out.
     *
     * @param string $group Column with the group id
     * @return string
     */
    public static function not_record_group_sql(string $group): string {
        return "NOT EXISTS (SELECT 1 FROM {" . self::TABLE . "} rgc WHERE rgc.groupid = $group)
                AND NOT EXISTS (SELECT 1 FROM {" . self::GROUPS . "} rgg WHERE rgg.groupid = $group)";
    }

    /**
     * The groups of a transcript course that stand for classes.
     *
     * @param int $courseid
     * @return int[] group id => the id of its section, 0 when it has none
     */
    public static function record_groups(int $courseid): array {
        global $DB;
        return array_map('intval', $DB->get_records_menu(self::GROUPS, ['courseid' => $courseid], 'groupid', 'groupid, sectionid'))
            + array_fill_keys($DB->get_fieldset_select(self::TABLE, 'groupid', 'courseid = ?', [$courseid]), 0);
    }

    /**
     * The class groups of a transcript course that take attendance on the program's register: those with a
     * class that has its days there now and, until the first class has, those with a class still running
     * that has no register of its own in the course it studies in.
     *
     * @param int $courseid
     * @param int $memberid Only groups this person is in, 0 for all
     * @return int[] group ids
     */
    public static function groups_on_register(int $courseid, int $memberid = 0): array {
        global $DB;
        $cohortid = self::cohorts_for_courses([$courseid])[$courseid] ?? 0;
        $registerid = $cohortid ? self::register_id($cohortid) : 0;
        if ($registerid && \mod_mhattendance\shared_register::is_shared($registerid)) {
            $groupids = array_values(array_filter(
                \mod_mhattendance\shared_register::group_ids($registerid),
                static fn($groupid) => \mod_mhattendance\shared_register::is_running($registerid, $groupid)
            ));
        } else {
            $classes = $cohortid ? program_classes::of([$cohortid])[$cohortid] : [];
            // A group with an exam scheme and no class of the hub takes no attendance anywhere.
            $hub = '\\local_meetinghouse_hub\\class_register';
            $running = array_filter($classes, static fn($class) => !$class->over && !$class->registerid
                && (!class_exists($hub) || $hub::standing($class->groupid) === 'open'));
            $groupids = array_values(array_unique(array_intersect_key(self::links($cohortid), $running)));
        }
        return $memberid ? array_values(array_intersect($groupids, $DB->get_fieldset_select(
            'groups_members',
            'groupid',
            'userid = ?',
            [$memberid]
        ))) : $groupids;
    }

    /**
     * Say that a group of a transcript course stands for a class.
     *
     * @param int $courseid
     * @param int $cohortid
     * @param int $groupid
     * @param int $classgroupid
     */
    public static function link(int $courseid, int $cohortid, int $groupid, int $classgroupid): void {
        global $DB;
        $DB->insert_record(self::TABLE, (object) ['courseid' => $courseid, 'cohortid' => $cohortid, 'groupid' => $groupid,
            'classgroupid' => $classgroupid, 'timecreated' => time()]);
    }

    /**
     * The group that stands for a class in its program's transcript course.
     *
     * @param int $classgroupid The class group in the course the class studies in
     * @return int Group id in the transcript course, 0 when the class has none
     */
    public static function group_for_class(int $classgroupid): int {
        global $DB;
        return (int) $DB->get_field_sql(
            "SELECT MAX(groupid) FROM {" . self::TABLE . "} WHERE classgroupid = ?",
            [$classgroupid]
        );
    }

    /**
     * The class groups that a group stands for. A group that is itself a class
     * group, in a course never laid out this way, stands for itself.
     *
     * @param int $groupid
     * @return int[]
     */
    public static function class_groups(int $groupid): array {
        global $DB;
        if ($groupid <= 0) {
            return [];
        }
        $ids = $DB->get_fieldset_select(self::TABLE, 'classgroupid', 'groupid = ?', [$groupid]);
        return $ids ? array_map('intval', $ids) : [$groupid];
    }

    /**
     * The links of a program: which group stands for which class.
     *
     * @param int $cohortid
     * @return array class group id => group id in the transcript course
     */
    public static function links(int $cohortid): array {
        global $DB;
        return array_map('intval', $DB->get_records_menu(self::TABLE, ['cohortid' => $cohortid], 'id', 'classgroupid, groupid'));
    }

    /**
     * The links of a transcript course: which of its groups stands for which class.
     *
     * @param int $courseid
     * @return array class group id => group id in this course
     */
    public static function links_in_course(int $courseid): array {
        global $DB;
        return array_map('intval', $DB->get_records_menu(self::TABLE, ['courseid' => $courseid], 'id', 'classgroupid, groupid'));
    }

    /**
     * Forget the links of a deleted group, on either side.
     *
     * @param int $groupid
     */
    public static function forget_group(int $groupid): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'groupid = ? OR classgroupid = ?', [$groupid, $groupid]);
        $DB->delete_records(self::GROUPS, ['groupid' => $groupid]);
    }

    /**
     * Forget the links of a deleted course or cohort.
     *
     * @param string $column courseid or cohortid
     * @param int $id
     */
    public static function forget(string $column, int $id): void {
        global $DB;
        if (!in_array($column, ['courseid', 'cohortid'], true)) {
            throw new \coding_exception('courseid or cohortid');
        }
        $DB->delete_records(self::TABLE, [$column => $id]);
        $courseid = $column === 'courseid' ? $id : (int) $DB->get_field(self::COURSES, 'courseid', ['cohortid' => $id]);
        $DB->delete_records(self::GROUPS, ['courseid' => $courseid]);
        $DB->delete_records(self::COURSES, [$column => $id]);
    }
}
