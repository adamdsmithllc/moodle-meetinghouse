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
 * The student roster of a hub class, as the class list page prints it.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The student roster of a hub class, as the class list page prints it.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class class_list {
    /**
     * One custom profile field of a user, or null when it is empty or missing.
     *
     * @param int $userid
     * @param string $shortname Short name of the profile field
     * @return string|null
     */
    public static function profile_field(int $userid, string $shortname): ?string {
        global $DB;
        $val = $DB->get_field_sql(
            "SELECT uid.data FROM {user_info_data} uid
               JOIN {user_info_field} uif ON uif.id = uid.fieldid AND uif.shortname = :sn
              WHERE uid.userid = :uid",
            ['uid' => $userid, 'sn' => $shortname]
        );
        return $val ?: null;
    }

    /** @var string The word in a list setting that stands for the student's name column. */
    public const NAME_COLUMN = 'fullname';

    /**
     * A list setting, entry by entry. An entry is a profile field short name
     * or the word fullname (where the name column goes), optionally followed
     * by a colon and a PDF column width in millimeters, as in
     * id_number:30,fullname:55,native_name:55,rank:30. The width lets a site
     * that printed these lists before the setting existed keep its layout.
     *
     * @param string $version 'client' or 'class'
     * @return array[] each with key (string) and width (float or null)
     */
    public static function entries(string $version): array {
        $setting = $version === 'class' ? 'classlistfields' : 'clientlistfields';
        $entries = [];
        foreach (explode(',', (string) get_config('local_meetinghouse_hub', $setting)) as $raw) {
            $parts = explode(':', trim($raw), 2);
            $key = trim($parts[0]);
            if ($key === '' || isset($entries[$key])) {
                continue;
            }
            $width = isset($parts[1]) && is_numeric(trim($parts[1])) ? (float) trim($parts[1]) : null;
            $entries[$key] = ['key' => $key, 'width' => $width !== null && $width > 0 ? $width : null];
        }
        return array_values($entries);
    }

    /**
     * The printed columns between the number and the notes, in order: the name
     * column where the setting puts it (first when it does not say) and each
     * profile field that exists.
     *
     * @param string $version 'client' or 'class'
     * @param string $nameheading Heading of the name column
     * @return array[] each with key, heading and width (float or null)
     */
    public static function layout(string $version, string $nameheading): array {
        $fields = self::columns($version);
        $layout = [];
        $hasname = false;
        foreach (self::entries($version) as $entry) {
            if ($entry['key'] === self::NAME_COLUMN) {
                $layout[] = ['key' => self::NAME_COLUMN, 'heading' => $nameheading, 'width' => $entry['width']];
                $hasname = true;
            } else if (isset($fields[$entry['key']])) {
                $layout[] = ['key' => $entry['key'], 'heading' => $fields[$entry['key']], 'width' => $entry['width']];
            }
        }
        if (!$hasname) {
            array_unshift($layout, ['key' => self::NAME_COLUMN, 'heading' => $nameheading, 'width' => null]);
        }
        return $layout;
    }

    /**
     * The profile fields a version of the class list prints, from its setting.
     *
     * The client version reads clientlistfields and the class version
     * classlistfields: comma-separated profile field short names, printed in
     * that order. A name that matches no profile field is skipped.
     *
     * @param string $version 'client' or 'class'
     * @return string[] short name => column heading (the field's own name, formatted)
     */
    public static function columns(string $version): array {
        global $DB;
        $wanted = [];
        foreach (self::entries($version) as $entry) {
            if ($entry['key'] !== self::NAME_COLUMN) {
                $wanted[$entry['key']] = true;
            }
        }
        if (!$wanted) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($wanted), SQL_PARAMS_NAMED, 'sn');
        $names = $DB->get_records_select_menu('user_info_field', "shortname $insql", $params, '', 'shortname, name');
        $columns = [];
        foreach (array_keys($wanted) as $sn) {
            if (isset($names[$sn])) {
                $columns[$sn] = format_string($names[$sn], true, ['context' => \context_system::instance()]);
            }
        }
        return $columns;
    }

    /**
     * A class with its teachers and its current students.
     *
     * @param int $classid
     * @param string[] $fields profile field short names to load for each student into $student->fields
     * @return \stdClass|null The class row with teachers, students and studentcount, or null when it does not exist
     */
    public static function load_roster(int $classid, array $fields = []): ?\stdClass {
        global $DB;

        $cl = $DB->get_record_sql(
            "SELECT cl.*, co.shortname AS courseshortname, co.fullname AS coursefullname,
                    g.name AS groupname,
                    sh.name AS shiftname, sh.starttime, sh.endtime,
                    camp.name AS campusname, bld.name AS buildingname, rm.name AS roomname,
                    br.shortname AS branchshort
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {course} co ON co.id = cl.courseid
          LEFT JOIN {groups} g ON g.id = cl.groupid
               JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
          LEFT JOIN {local_meetinghouse_hub_campuses} camp ON camp.id = cl.campusid
          LEFT JOIN {local_meetinghouse_hub_buildings} bld ON bld.id = cl.buildingid
          LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = cl.roomid
          LEFT JOIN {local_meetinghouse_hub_branches} br ON br.id = cl.branchid
              WHERE cl.id = :id",
            ['id' => $classid]
        );
        if (!$cl) {
            return null;
        }
        if ($cl->groupname === null) {
            $cl->groupname = get_string('groupdeleted', 'local_meetinghouse_hub');
        }

        // The fullname() call wants every name field the site may be configured to show.
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;

        // Teachers.
        $teachers = $DB->get_records_sql(
            "SELECT DISTINCT u.id, $namefields
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {user} u ON u.id = sc.userid
              WHERE sc.classid = :classid
                AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now)
              ORDER BY u.firstname ASC, u.lastname ASC",
            ['classid' => $classid, 'now' => \local_meetinghouse_core\schedule_day::today()]
        );
        $cl->teachers = [];
        foreach ($teachers as $t) {
            $cl->teachers[] = fullname($t);
        }

        $params = ['groupid' => $cl->groupid, 'classid2' => $classid];

        // Staff must not print as students even when the schedule does not name
        // them, and a staff member enrolled as a learner elsewhere must not lose
        // their place on a roster they belong to.
        $staffexclude = '';
        $staffroles = $DB->get_fieldset_select(
            'role',
            'id',
            "archetype IN ('editingteacher', 'teacher', 'manager', 'coursecreator')"
        );
        $ctxids = \context_course::instance($cl->courseid)->get_parent_context_ids(true);
        if ($staffroles && $ctxids) {
            [$rsql, $rparams] = $DB->get_in_or_equal($staffroles, SQL_PARAMS_NAMED, 'srole');
            [$csql, $cparams] = $DB->get_in_or_equal($ctxids, SQL_PARAMS_NAMED, 'sctx');
            $staffexclude = " AND NOT EXISTS (
                    SELECT 1 FROM {role_assignments} ra
                     WHERE ra.userid = u.id AND ra.roleid $rsql AND ra.contextid $csql
                )";
            $params = $params + $rparams + $cparams;
        }

        // Retiring a student from a class keeps their group membership, because
        // that is what keeps their grades for the level resolving. Group
        // membership alone therefore overstates the roster: require a live
        // student role in this course, and drop anyone holding the
        // former-student role in case that role carries the student archetype.
        $params['rctxlevel'] = CONTEXT_COURSE;
        $params['rcourseid'] = $cl->courseid;
        $activeonly = " AND EXISTS (
                    SELECT 1
                      FROM {role_assignments} sra
                      JOIN {context} sctx ON sctx.id = sra.contextid
                                         AND sctx.contextlevel = :rctxlevel
                                         AND sctx.instanceid = :rcourseid
                      JOIN {role} sr ON sr.id = sra.roleid AND sr.archetype = 'student'
                     WHERE sra.userid = u.id
                )";

        if (method_exists('\\local_meetinghouse_transcript\\promotion_engine', 'former_role_exclusion_sql')) {
            $params['fcourseid'] = $cl->courseid;
            [$formersql, $formerparams] =
                \local_meetinghouse_transcript\promotion_engine::former_role_exclusion_sql('u.id', ':fcourseid');
            $activeonly .= $formersql;
            $params += $formerparams;
        }

        // Students - alphabetical by firstname. Exclude assigned teachers.
        $students = $DB->get_records_sql(
            "SELECT u.id, $namefields, u.email
               FROM {user} u
               JOIN {groups_members} gm ON gm.userid = u.id
              WHERE gm.groupid = :groupid AND u.deleted = 0
                AND u.id NOT IN (
                    SELECT DISTINCT sc.userid FROM {local_meetinghouse_hub_schedule} sc
                     WHERE sc.classid = :classid2
                )
                $staffexclude
                $activeonly
              ORDER BY u.firstname ASC, u.lastname ASC",
            $params
        );

        // Former Student and dismissal are not roles, so the test above misses them.
        if (class_exists('\\local_meetinghouse_transcript\\student_status')) {
            $students = array_diff_key($students, \local_meetinghouse_transcript\student_status::inactive_in_course(
                (int) $cl->courseid,
                array_keys($students)
            ));
        }

        $values = [];
        if ($fields && $students) {
            [$uinsql, $uparams] = $DB->get_in_or_equal(array_keys($students), SQL_PARAMS_NAMED, 'u');
            [$finsql, $fparams] = $DB->get_in_or_equal(array_values($fields), SQL_PARAMS_NAMED, 'f');
            $rs = $DB->get_recordset_sql(
                "SELECT uid.id, uid.userid, uif.shortname, uid.data
                   FROM {user_info_data} uid
                   JOIN {user_info_field} uif ON uif.id = uid.fieldid
                  WHERE uid.userid $uinsql AND uif.shortname $finsql",
                $uparams + $fparams
            );
            foreach ($rs as $row) {
                $values[(int) $row->userid][$row->shortname] = $row->data;
            }
            $rs->close();
        }

        $cl->students = [];
        $num = 1;
        foreach ($students as $u) {
            $s = new \stdClass();
            $s->num = $num++;
            $s->name = fullname($u);
            $s->fields = [];
            foreach ($fields as $sn) {
                $val = $values[(int) $u->id][$sn] ?? '';
                $s->fields[$sn] = ($val === '' || $val === null) ? null : (string) $val;
            }
            $cl->students[] = $s;
        }
        $cl->studentcount = count($cl->students);

        return $cl;
    }
}
