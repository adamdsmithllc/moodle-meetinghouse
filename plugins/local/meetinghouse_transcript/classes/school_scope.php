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

namespace local_meetinghouse_transcript;

/**
 * School (tenant) partition for the report and admin pages.
 *
 * The exam pages already follow this rule through tenant_context: a site
 * admin sees every cohort; a member of an active school sees that school's
 * cohorts and what hangs off them; everyone else sees nothing. Staff who
 * were removed from a school but kept their role, and members of a school
 * that has been switched off, fall into the last group because
 * tenant_manager::get_user_tenants() only returns active memberships.
 *
 * This class wraps tenant_context so the older pages can apply the same
 * rule with one call each, and short-circuits the site admin case so a
 * site with hundreds of cohorts never builds an IN () list for someone
 * who may see all of them anyway.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class school_scope {
    /** @var tenant_context|null Cached context for the current user. */
    private static ?tenant_context $current = null;

    /** @var int Cached user id the context above belongs to. */
    private static int $currentuser = 0;

    /** @var int[]|null Cached result of own_course_ids(). */
    private static ?array $owncourses = null;

    /** @var int User id the cached course list belongs to. */
    private static int $owncoursesuser = 0;

    /**
     * Tenant context for the current user, built once per request.
     */
    public static function context(): tenant_context {
        global $USER;
        if (self::$current === null || self::$currentuser !== (int)$USER->id) {
            self::$current = tenant_context::current();
            self::$currentuser = (int)$USER->id;
        }
        return self::$current;
    }

    /**
     * Whether the viewer is bounded by a school at all. Only a site admin
     * is not.
     */
    public static function is_scoped(): bool {
        return !self::context()->is_super_admin();
    }

    /**
     * Cohorts the viewer may see, keyed by id, name order.
     *
     * @param string $fields Field list for the site admin query; school
     *                       members always get full records.
     * @return array id => cohort
     */
    public static function cohorts(string $fields = '*'): array {
        global $DB;
        if (!self::is_scoped()) {
            return $DB->get_records('cohort', null, 'name ASC', $fields);
        }
        return self::context()->get_visible_cohorts();
    }

    /**
     * Ids of the cohorts the viewer may see. Empty for a scoped viewer in
     * no school, which every caller treats as "show nothing".
     *
     * @return int[]
     */
    public static function cohort_ids(): array {
        return array_map('intval', self::context()->get_visible_cohort_ids());
    }

    /**
     * Keep only the cohorts the viewer may see from an id-keyed list.
     *
     * @param array $cohorts id => cohort
     * @return array
     */
    public static function filter_cohorts(array $cohorts): array {
        if (!self::is_scoped()) {
            return $cohorts;
        }
        $allowed = array_flip(self::cohort_ids());
        return array_filter($cohorts, fn($id) => isset($allowed[(int)$id]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * May the viewer see this cohort? A crafted id from another school
     * must behave exactly like a cohort that does not exist.
     *
     * @param int $cohortid
     * @return bool
     */
    public static function can_see_cohort(int $cohortid): bool {
        return $cohortid > 0 && self::context()->can_see_cohort($cohortid);
    }

    /**
     * May the viewer see this user as a student of one of their cohorts?
     *
     * @param int $userid
     * @return bool
     */
    public static function can_see_user(int $userid): bool {
        return self::context()->can_see_user($userid);
    }

    /**
     * Those of some cohorts that are in the same school as another one. Without a viewer: for work that reads a student's
     * results in several programs, and must not take one school's into another. Cohorts in no school go together.
     *
     * @param int $cohortid
     * @param int[] $cohortids
     * @return int[]
     */
    public static function of_same_school(int $cohortid, array $cohortids): array {
        global $DB;
        $cohortids = array_values(array_unique(array_map('intval', $cohortids)));
        [$insql, $params] = $DB->get_in_or_equal(array_merge($cohortids, [$cohortid]));
        $schools = [];
        foreach (
            $DB->get_records_select(
                'local_meetinghouse_transcript_tenant_cohorts',
                "cohortid $insql",
                $params,
                '',
                'id, cohortid, tenantid'
            ) as $row
        ) {
            $schools[(int)$row->cohortid][] = (int)$row->tenantid;
        }
        $own = $schools[$cohortid] ?? [];
        return array_values(array_filter($cohortids, static fn($id) => $id === $cohortid
            || ($own ? (bool)array_intersect($own, $schools[$id] ?? []) : !isset($schools[$id]))));
    }

    /**
     * Whether a scoped viewer has nothing to see at all, so a page should
     * print the notice and stop.
     */
    public static function is_empty(): bool {
        return self::is_scoped() && !self::cohort_ids();
    }

    /**
     * The notice a scoped viewer with no cohorts gets: no school, or a
     * school with no cohorts yet. Same wording as the exam pages.
     */
    public static function empty_notice(): string {
        $member = self::context()->has_tenant();
        return get_string($member ? 'exam_schoolempty' : 'exam_noschool', 'local_meetinghouse_transcript');
    }

    /**
     * SQL fragment restricting a user id column to students of the
     * viewer's cohorts. Returns an empty fragment for a site admin and a
     * never-true fragment for a scoped viewer with no cohorts.
     *
     * @param string $usercolumn Column holding the user id, e.g. "a.userid"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function user_in_sql(string $usercolumn, string $prefix = 'ss'): array {
        global $DB;
        if (!self::is_scoped()) {
            return ['', []];
        }
        $ids = self::cohort_ids();
        if (!$ids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, $prefix);
        $sql = "EXISTS (SELECT 1 FROM {cohort_members} {$prefix}cm
                         WHERE {$prefix}cm.userid = {$usercolumn} AND {$prefix}cm.cohortid {$insql})";
        return [$sql, $params];
    }

    /**
     * SQL fragment restricting a user id column to staff of the viewer's
     * school: people listed in local_meetinghouse_transcript_tenant_users for that school.
     * Staff pickers (coordinators, clients, teachers, invigilators) use
     * this so a school never sees another school's people. Empty for a
     * site admin, never-true for a scoped viewer in no school.
     *
     * @param string $usercolumn Column holding the user id, e.g. "u.id"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function staff_in_sql(string $usercolumn, string $prefix = 'st'): array {
        if (!self::is_scoped()) {
            return ['', []];
        }
        global $DB;
        // Staff of every active school the viewer belongs to, matching the
        // cohort set tenant_context gives a member of two schools.
        $tenantids = self::context()->get_tenant_ids();
        if (!$tenantids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_map('intval', $tenantids), SQL_PARAMS_NAMED, "{$prefix}tenant");
        $sql = "EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_tenant_users} {$prefix}tu
                         WHERE {$prefix}tu.userid = {$usercolumn} AND {$prefix}tu.tenantid {$insql})";
        return [$sql, $params];
    }

    /**
     * Same as user_in_sql() for a cohort id column.
     *
     * @param string $cohortcolumn Column holding the cohort id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function cohort_in_sql(string $cohortcolumn, string $prefix = 'sc'): array {
        global $DB;
        if (!self::is_scoped()) {
            return ['', []];
        }
        $ids = self::cohort_ids();
        if (!$ids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, $prefix);
        return ["{$cohortcolumn} {$insql}", $params];
    }

    /**
     * Whether a group is a class of the viewer's school: at least one of its
     * members sits in a cohort the viewer may see. This is what separates the
     * two schools' classes on a shared course.
     *
     * @param int $groupid
     * @return bool
     */
    public static function can_see_group(int $groupid): bool {
        global $DB;
        if ($groupid <= 0) {
            return false;
        }
        if (!self::is_scoped()) {
            return true;
        }
        [$sql, $params] = self::user_in_sql('gm.userid', 'sgm');
        $params['sggroupid'] = $groupid;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {groups_members} gm WHERE gm.groupid = :sggroupid AND $sql",
            $params
        );
    }

    /**
     * Courses whose whole body of learners belongs to the viewer: their
     * school's cohort members are enrolled and no other school's are. A
     * course-wide figure such as an exam's psychometrics cannot be split by
     * school, so a course two schools share is left to a site admin, as the
     * quiz map already does. Read from enrolments rather than exam sittings
     * because a quiz can be flagged before any sitting is scheduled.
     *
     * @return int[] Empty for a scoped viewer in no school. Not for site admins.
     */
    private static function own_course_ids(): array {
        global $DB, $USER;
        if (self::$owncourses !== null && self::$owncoursesuser === (int)$USER->id) {
            return self::$owncourses;
        }
        $mine = self::cohort_ids();
        $ids = [];
        if ($mine) {
            $enrolled = "SELECT DISTINCT e.courseid
                           FROM {enrol} e
                           JOIN {user_enrolments} ue ON ue.enrolid = e.id
                           JOIN {cohort_members} cm ON cm.userid = ue.userid";
            [$insql, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'ocm');
            $own = $DB->get_fieldset_sql("$enrolled WHERE cm.cohortid $insql", $params);
            [$outsql, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'ocf', false);
            $foreign = $DB->get_fieldset_sql(
                "$enrolled JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
                  WHERE tc.cohortid $outsql",
                $params
            );
            $ids = array_map('intval', array_values(array_diff($own, $foreign)));
        }
        self::$owncourses = $ids;
        self::$owncoursesuser = (int)$USER->id;
        return $ids;
    }

    /**
     * Course categories for a picker: every category for a site admin, else
     * only those holding a course of the viewer's school, falling back to the
     * site default so a school with no course yet can still create one.
     * Categories carry no school, so a full list prints every school's name.
     *
     * @return array id => name, as core_course_category::make_categories_list()
     */
    public static function course_categories(): array {
        global $DB;
        $all = \core_course_category::make_categories_list();
        if (!self::is_scoped()) {
            return $all;
        }
        $catids = [];
        if ($own = self::own_course_ids()) {
            [$insql, $params] = $DB->get_in_or_equal($own, SQL_PARAMS_NAMED, 'occ');
            $catids = $DB->get_fieldset_sql("SELECT DISTINCT category FROM {course} WHERE id $insql", $params);
        }
        if (!$catids) {
            $catids = [\core_course_category::get_default()->id];
        }
        return array_intersect_key($all, array_flip(array_map('intval', $catids)));
    }

    /**
     * May the viewer see course-wide figures for this course?
     *
     * @param int $courseid
     * @return bool
     */
    public static function owns_course(int $courseid): bool {
        return !self::is_scoped() || in_array($courseid, self::own_course_ids(), true);
    }

    /**
     * SQL fragment restricting a course id column to the courses owns_course()
     * accepts. Empty for a site admin, never-true for a viewer with none.
     *
     * @param string $coursecolumn Column holding the course id, e.g. "q.course"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function course_in_sql(string $coursecolumn, string $prefix = 'sco'): array {
        global $DB;
        if (!self::is_scoped()) {
            return ['', []];
        }
        $ids = self::own_course_ids();
        if (!$ids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, $prefix);
        return ["{$coursecolumn} {$insql}", $params];
    }

    /** @var bool|null Cached answer of hub_has_owner() for this request. */
    private static ?bool $hubowner = null;

    /**
     * Whether the hub's campuses and branches carry a school. False when the
     * hub is not installed or predates the school link; callers then leave
     * those rows unscoped, as they were before the link existed.
     *
     * This is what lets the two plugins be deployed in either order: nothing
     * here names the column unless the hub has added it.
     */
    public static function hub_has_owner(): bool {
        global $DB;
        if (self::$hubowner === null) {
            $dbman = $DB->get_manager();
            $has = true;
            foreach (['local_meetinghouse_hub_campuses', 'local_meetinghouse_hub_branches'] as $table) {
                if (!$dbman->table_exists($table) || !$dbman->field_exists($table, 'tenantid')) {
                    $has = false;
                    break;
                }
            }
            self::$hubowner = $has;
        }
        return self::$hubowner;
    }

    /**
     * Schools whose hub rows the viewer may see besides the shared ones.
     * Empty for a scoped viewer in no active school.
     *
     * @return int[]
     */
    private static function owner_tenant_ids(): array {
        return array_map('intval', self::context()->get_tenant_ids());
    }

    /**
     * May the viewer see or pick a hub row owned by this school id
     * (0 = shared)? True for a site admin. A shared row still needs
     * membership of some active school, as the 2026-10-01 ruling says.
     *
     * @param int $tenantid
     * @return bool
     */
    public static function can_see_owner(int $tenantid): bool {
        if (!self::is_scoped()) {
            return true;
        }
        $mine = self::owner_tenant_ids();
        if (!$mine) {
            return false;
        }
        return $tenantid === 0 || in_array($tenantid, $mine, true);
    }

    /**
     * SQL fragment restricting a hub school column (local_meetinghouse_hub_campuses.tenantid,
     * local_meetinghouse_hub_branches.tenantid) to rows the viewer may see: their schools'
     * and the shared ones (0). Empty for a site admin and when
     * hub_has_owner() is false; never-true for a scoped viewer in no school.
     *
     * @param string $tenantcolumn Column holding the school id, e.g. "b.tenantid"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function owner_in_sql(string $tenantcolumn, string $prefix = 'so'): array {
        global $DB;
        if (!self::is_scoped() || !self::hub_has_owner()) {
            return ['', []];
        }
        $mine = self::owner_tenant_ids();
        if (!$mine) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_merge([0], $mine), SQL_PARAMS_NAMED, $prefix);
        return ["{$tenantcolumn} {$insql}", $params];
    }

    /**
     * SQL fragment restricting a hub client id column to clients whose
     * branch the viewer may see. A client has no school of its own; it
     * follows its branch. Same empty and never-true cases as owner_in_sql().
     *
     * @param string $clientcolumn Column holding the client id, e.g. "c.id"
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string $sql, array $params]
     */
    public static function client_in_sql(string $clientcolumn, string $prefix = 'scl'): array {
        [$ownersql, $params] = self::owner_in_sql("{$prefix}b.tenantid", $prefix);
        if ($ownersql === '' || $ownersql === '1=0') {
            return [$ownersql, $params];
        }
        $sql = "EXISTS (SELECT 1 FROM {local_meetinghouse_hub_clients} {$prefix}c
                          JOIN {local_meetinghouse_hub_branches} {$prefix}b ON {$prefix}b.id = {$prefix}c.branchid
                         WHERE {$prefix}c.id = {$clientcolumn} AND {$ownersql})";
        return [$sql, $params];
    }

    /**
     * May the viewer see this hub client? True for a site admin and when
     * hub_has_owner() is false. A client that does not exist, or whose
     * branch is gone, is not seen by a scoped viewer.
     *
     * @param int $clientid
     * @return bool
     */
    public static function can_see_client(int $clientid): bool {
        global $DB;
        if (!self::is_scoped() || !self::hub_has_owner()) {
            return true;
        }
        $tenantid = $DB->get_field_sql(
            "SELECT b.tenantid
               FROM {local_meetinghouse_hub_clients} c
               JOIN {local_meetinghouse_hub_branches} b ON b.id = c.branchid
              WHERE c.id = :id",
            ['id' => $clientid]
        );
        if ($tenantid === false) {
            return false;
        }
        return self::can_see_owner((int)$tenantid);
    }
}
