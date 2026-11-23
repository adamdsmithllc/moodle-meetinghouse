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

namespace local_meetinghouse_hub;

/**
 * School (tenant) partition for the hub's cohort, class and program pages.
 *
 * The rule the exam pages already follow: a site admin sees every cohort; a
 * member of an active school sees that school's cohorts and whatever hangs
 * off them; everyone else sees nothing. A hub class reaches a school through
 * its group: the group's members sit in a cohort and that cohort is assigned
 * to the school. A program reaches a school through its own cohortid.
 *
 * Campuses and branches carry their school in their own tenantid column,
 * and everything under them follows: buildings and rooms their campus,
 * clients and portfolios their branch. 0 means shared by every school: a
 * member of any active school sees and uses a shared row, and only a site
 * admin changes it, so one school can never rename or delete a room another
 * school teaches in.
 *
 * Schools live in local_meetinghouse_transcript, which the hub does not
 * depend on, so every lookup is guarded. Without that plugin no school can
 * exist and there is nothing to partition by, so the pages stay unscoped
 * rather than going blank for everyone.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
final class school_scope {
    /** @var int The viewer's user id. */
    private int $userid;
    /** @var bool Whether the viewer is a site admin. */
    private bool $admin;
    /** @var bool Whether the transcript plugin's schools exist on this site. */
    private bool $partitioned;
    /** @var bool Whether the viewer is a member of an active school. */
    private bool $member = false;
    /** @var int[]|null Cohort ids of the viewer's school; null until loaded. */
    private ?array $cohortids = null;
    /** @var int[] Ids of every active school the viewer belongs to. */
    private array $tenantids = [];
    /** @var array|null Every school record by id; null until first needed. */
    private ?array $schools = null;

    /**
     * Load the viewer's schools and cohorts.
     *
     * @param int $userid
     */
    private function __construct(int $userid) {
        $this->userid = $userid;
        $this->admin = is_siteadmin($userid);
        $this->partitioned = class_exists('\\local_meetinghouse_transcript\\tenant_context');
        if ($this->partitioned && !$this->admin) {
            $tc = \local_meetinghouse_transcript\tenant_context::for_user($userid);
            $this->member = $tc->has_tenant();
            // A member of two schools sees both, as tenant_context's cohort set does.
            if (method_exists($tc, 'get_tenant_ids')) {
                $this->tenantids = array_map('intval', $tc->get_tenant_ids());
            } else if ($tc->get_tenant_id()) {
                $this->tenantids = [(int) $tc->get_tenant_id()];
            }
            $this->cohortids = array_map('intval', $tc->get_visible_cohort_ids());
        }
    }

    /**
     * The scope of one viewer.
     *
     * @param int $userid Defaults to the current user
     * @return self
     */
    public static function for_user(int $userid = 0): self {
        global $USER;
        return new self($userid ?: (int)$USER->id);
    }

    /**
     * Site admins, and every viewer where no school can exist, see everything.
     *
     * @return bool
     */
    public function sees_all(): bool {
        return $this->admin || !$this->partitioned;
    }

    /**
     * Member of an active school.
     *
     * @return bool
     */
    public function has_school(): bool {
        return $this->member;
    }

    /**
     * True when the viewer is partitioned down to nothing at all.
     *
     * @return bool
     */
    public function sees_nothing(): bool {
        return !$this->sees_all() && empty($this->cohortids);
    }

    /**
     * Cohort ids the viewer may see. Empty for a viewer who sees nothing;
     * every cohort for one who sees all.
     *
     * @return int[]
     */
    public function cohort_ids(): array {
        global $DB;
        if ($this->sees_all()) {
            return array_map('intval', $DB->get_fieldset_select('cohort', 'id', '1=1'));
        }
        return $this->cohortids ?? [];
    }

    /**
     * Cohort records the viewer may pick from, by name.
     *
     * @return array id => record with id and name
     */
    public function cohorts(): array {
        global $DB;
        if ($this->sees_all()) {
            return $DB->get_records('cohort', null, 'name ASC', 'id, name');
        }
        if (empty($this->cohortids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->cohortids, SQL_PARAMS_NAMED, 'sc');
        return $DB->get_records_select('cohort', "id $insql", $params, 'name ASC', 'id, name');
    }

    /**
     * May the viewer see this cohort?
     *
     * @param int $cohortid
     * @return bool
     */
    public function can_see_cohort(int $cohortid): bool {
        if ($cohortid <= 0) {
            return false;
        }
        return $this->sees_all() || in_array($cohortid, $this->cohortids ?? [], true);
    }

    /**
     * Cohorts the viewer is a member of. The pages that let a client or
     * teacher look at their own cohort keep that view whatever school they
     * are in, so callers union this with cohorts().
     *
     * @return array id => record with id and name
     */
    public function own_cohorts(): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.name
               FROM {cohort} c
               JOIN {cohort_members} cm ON cm.cohortid = c.id
              WHERE cm.userid = :uid
           ORDER BY c.name ASC",
            ['uid' => $this->userid]
        );
    }

    /**
     * SQL restricting hub classes to the viewer's school, for a query that
     * exposes the class's group id under $groupexpr (for example cl.groupid).
     * A class belongs to the school of the cohort its group members sit in,
     * the staff cohort aside, which is how the class list derives a class's
     * cohort. A class whose group has no cohort member belongs to no school.
     *
     * @param string $groupexpr Column or expression holding the group id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [sql fragment, params]
     */
    public function class_sql(string $groupexpr, string $prefix = 'scope'): array {
        global $DB;
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        if (empty($this->cohortids)) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->cohortids, SQL_PARAMS_NAMED, $prefix);
        $sql = "EXISTS (SELECT 1
                          FROM {groups_members} {$prefix}gm
                          JOIN {cohort_members} {$prefix}cm ON {$prefix}cm.userid = {$prefix}gm.userid
                          JOIN {cohort} {$prefix}c ON {$prefix}c.id = {$prefix}cm.cohortid
                                                   AND {$prefix}c.name <> :{$prefix}staff
                         WHERE {$prefix}gm.groupid = $groupexpr
                           AND {$prefix}cm.cohortid $insql)";
        $params[$prefix . 'staff'] = \local_meetinghouse_core\staff_cohort::name();
        return [$sql, $params];
    }

    /**
     * As class_sql(), for the pages that manage classes rather than read
     * them. A group's school is normally read off its student members, but
     * a class is usually created before anyone is in the group. A group
     * with no cohort member yet is therefore judged by its course instead:
     * the course enrols one of the viewer's cohorts (cohort sync) or holds
     * students from one of them, which is how a cohort-linked program
     * reaches a course. A group that does hold students of another school
     * stays refused.
     *
     * @param string $groupexpr Column or expression holding the group id
     * @param string $courseexpr Column or expression holding the course id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [sql fragment, params]
     */
    public function class_or_course_sql(string $groupexpr, string $courseexpr, string $prefix): array {
        global $DB;
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        $cohortids = $this->cohort_ids();
        if (empty($cohortids)) {
            return ['1=0', []];
        }
        [$membersql, $params] = $this->class_sql($groupexpr, $prefix . 'm');
        [$insql1, $p1] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, $prefix . 'e');
        [$insql2, $p2] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED, $prefix . 'u');
        $sql = "($membersql
                 OR (NOT EXISTS (SELECT 1
                                   FROM {groups_members} {$prefix}gm
                                   JOIN {cohort_members} {$prefix}cm ON {$prefix}cm.userid = {$prefix}gm.userid
                                   JOIN {cohort} {$prefix}c ON {$prefix}c.id = {$prefix}cm.cohortid
                                                            AND {$prefix}c.name <> :{$prefix}staff
                                  WHERE {$prefix}gm.groupid = $groupexpr)
                     AND (EXISTS (SELECT 1 FROM {enrol} {$prefix}en
                                   WHERE {$prefix}en.courseid = $courseexpr
                                     AND {$prefix}en.enrol = 'cohort'
                                     AND {$prefix}en.customint1 $insql1)
                          OR EXISTS (SELECT 1
                                       FROM {user_enrolments} {$prefix}ue
                                       JOIN {enrol} {$prefix}en2 ON {$prefix}en2.id = {$prefix}ue.enrolid
                                       JOIN {cohort_members} {$prefix}cm2 ON {$prefix}cm2.userid = {$prefix}ue.userid
                                      WHERE {$prefix}en2.courseid = $courseexpr
                                        AND {$prefix}cm2.cohortid $insql2))))";
        return [$sql, $params + $p1 + $p2 + [$prefix . 'staff' => \local_meetinghouse_core\staff_cohort::name()]];
    }

    /**
     * SQL that is true unless the class behind a group demonstrably belongs to
     * a school the viewer is not in. For lists of a teacher's own classes,
     * where hiding a class that is theirs is worse than a strict test: a new
     * class with nobody in it yet, or one whose students sit in a cohort that
     * no school owns, still shows. A class is another school's when its group
     * holds that school's students and none of the viewer's, or, while it
     * holds no school's students at all, when its branch belongs to another
     * school.
     *
     * @param string $groupexpr Column or expression holding the group id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [sql fragment, params]
     */
    public function not_foreign_class_sql(string $groupexpr, string $prefix): array {
        global $DB;
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        if (!$this->tenantids || empty($this->cohortids)) {
            return ['1=0', []];
        }
        $staff = \local_meetinghouse_core\staff_cohort::name();
        [$othersql, $params] = $DB->get_in_or_equal($this->tenantids, SQL_PARAMS_NAMED, $prefix . 'o', false);
        [$minesql, $p2] = $DB->get_in_or_equal($this->cohortids, SQL_PARAMS_NAMED, $prefix . 'm');
        [$branchsql, $p3] = $DB->get_in_or_equal(array_merge([0], $this->tenantids), SQL_PARAMS_NAMED, $prefix . 'b', false);
        $params += $p2 + $p3 + [$prefix . 'st1' => $staff, $prefix . 'st2' => $staff, $prefix . 'st3' => $staff];
        // Students of the group who sit in a cohort that some school owns (alias suffix keeps the three uses apart).
        $students = static fn(string $a, string $staffparam): string =>
            "FROM {groups_members} {$prefix}{$a}gm
             JOIN {cohort_members} {$prefix}{$a}cm ON {$prefix}{$a}cm.userid = {$prefix}{$a}gm.userid
             JOIN {cohort} {$prefix}{$a}c ON {$prefix}{$a}c.id = {$prefix}{$a}cm.cohortid
                                        AND {$prefix}{$a}c.name <> :{$staffparam}
             JOIN {local_meetinghouse_transcript_tenant_cohorts} {$prefix}{$a}tc
                  ON {$prefix}{$a}tc.cohortid = {$prefix}{$a}cm.cohortid
            WHERE {$prefix}{$a}gm.groupid = $groupexpr";
        $sql = "NOT ((EXISTS (SELECT 1 " . $students('x', $prefix . 'st1') . " AND {$prefix}xtc.tenantid $othersql)
                      AND NOT EXISTS (SELECT 1 " . $students('y', $prefix . 'st2') . " AND {$prefix}ycm.cohortid $minesql))
                     OR (NOT EXISTS (SELECT 1 " . $students('z', $prefix . 'st3') . ")
                         AND EXISTS (SELECT 1
                                       FROM {local_meetinghouse_hub_classes} {$prefix}k
                                       JOIN {local_meetinghouse_hub_branches} {$prefix}br ON {$prefix}br.id = {$prefix}k.branchid
                                      WHERE {$prefix}k.groupid = $groupexpr
                                        AND {$prefix}br.tenantid $branchsql)))";
        return [$sql, $params];
    }

    /**
     * May the viewer see the hub class with this id?
     *
     * @param int $classid
     * @return bool
     */
    public function can_see_class(int $classid): bool {
        global $DB;
        if ($classid <= 0) {
            return false;
        }
        if ($this->sees_all()) {
            return $DB->record_exists('local_meetinghouse_hub_classes', ['id' => $classid]);
        }
        [$sql, $params] = $this->class_sql('cl.groupid');
        $params['classid'] = $classid;
        return $DB->record_exists_sql(
            "SELECT 1 FROM {local_meetinghouse_hub_classes} cl WHERE cl.id = :classid AND $sql",
            $params
        );
    }

    /**
     * May the viewer attach a class to this group? Same test as can_see_class.
     *
     * @param int $groupid
     * @return bool
     */
    public function can_see_group(int $groupid): bool {
        global $DB;
        if ($groupid <= 0) {
            return false;
        }
        if ($this->sees_all()) {
            return true;
        }
        [$sql, $params] = $this->class_sql('g.id');
        $params['groupid'] = $groupid;
        return $DB->record_exists_sql("SELECT 1 FROM {groups} g WHERE g.id = :groupid AND $sql", $params);
    }

    /**
     * SQL restricting a cohort id column to the viewer's school.
     *
     * @param string $cohortexpr Column or expression holding the cohort id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [sql fragment, params]
     */
    public function cohort_sql(string $cohortexpr, string $prefix = 'scoh'): array {
        global $DB;
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        if (empty($this->cohortids)) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->cohortids, SQL_PARAMS_NAMED, $prefix);
        return ["$cohortexpr $insql", $params];
    }

    /**
     * SQL restricting a user id column to the staff of the viewer's school.
     * Staff are the people a school holds through its membership table, not
     * the students in its cohorts, so a teacher, coordinator or invigilator
     * picker offers a non-admin only colleagues of their own school. Staff
     * removed from the school, or in no school, are nobody's colleagues.
     *
     * @param string $userexpr Column or expression holding the user id
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [sql fragment, params]
     */
    public function staff_sql(string $userexpr, string $prefix = 'sst'): array {
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        global $DB;
        if (!$this->tenantids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->tenantids, SQL_PARAMS_NAMED, "{$prefix}tid");
        $sql = "EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_tenant_users} {$prefix}tu
                         WHERE {$prefix}tu.userid = $userexpr AND {$prefix}tu.tenantid {$insql})";
        return [$sql, $params];
    }

    /**
     * May the viewer pick or act on this user as staff of their school?
     *
     * @param int $userid
     * @return bool
     */
    public function can_see_staff(int $userid): bool {
        global $DB;
        if ($userid <= 0) {
            return false;
        }
        if ($this->sees_all()) {
            return true;
        }
        if (!$this->tenantids) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($this->tenantids, SQL_PARAMS_NAMED, 'sstt');
        $params['sstuser'] = $userid;
        return $DB->record_exists_select(
            'local_meetinghouse_transcript_tenant_users',
            "tenantid {$insql} AND userid = :sstuser",
            $params
        );
    }

    /**
     * Ids of the active schools the viewer belongs to. Empty for a site
     * admin, who is bounded by none, and where no school can exist.
     *
     * @return int[]
     */
    public function tenant_ids(): array {
        return $this->sees_all() ? [] : $this->tenantids;
    }

    /**
     * SQL restricting a school column (local_meetinghouse_hub_campuses.tenantid,
     * local_meetinghouse_hub_branches.tenantid). By default the rows the viewer may see and
     * pick: their schools' and the shared ones (0). With $ownonly the rows
     * the viewer may change, since a shared row is a site admin's to change.
     *
     * @param string $tenantexpr Column or expression holding the school id
     * @param string $prefix Parameter name prefix, unique within the query
     * @param bool $ownonly Leave the shared rows out
     * @return array [sql fragment, params]
     */
    public function owner_sql(string $tenantexpr, string $prefix = 'sown', bool $ownonly = false): array {
        global $DB;
        if ($this->sees_all()) {
            return ['1=1', []];
        }
        if (!$this->tenantids) {
            return ['1=0', []];
        }
        [$insql, $params] = $DB->get_in_or_equal($this->tenantids, SQL_PARAMS_NAMED, $prefix);
        if ($ownonly) {
            return ["$tenantexpr $insql", $params];
        }
        return ["($tenantexpr $insql OR $tenantexpr = 0)", $params];
    }

    /**
     * May the viewer see or pick a row owned by this school id (0 = shared)?
     *
     * @param int $tenantid
     * @return bool
     */
    public function can_see_owner(int $tenantid): bool {
        if ($this->sees_all()) {
            return true;
        }
        if (!$this->tenantids) {
            return false;
        }
        return $tenantid === 0 || in_array($tenantid, $this->tenantids, true);
    }

    /**
     * May the viewer change a row owned by this school id? Never a shared row unless they see all.
     *
     * @param int $tenantid
     * @return bool
     */
    public function can_edit_owner(int $tenantid): bool {
        if ($this->sees_all()) {
            return true;
        }
        return $tenantid > 0 && in_array($tenantid, $this->tenantids, true);
    }

    /**
     * The school column of the campus this row hangs off, or null when the
     * row or a parent is missing.
     *
     * @param string $level 'campus', 'building' or 'room'
     * @param int $id Id of the row at that level
     * @return int|null
     */
    public function location_owner(string $level, int $id): ?int {
        global $DB;
        if ($id <= 0) {
            return null;
        }
        switch ($level) {
            case 'campus':
                $sql = "SELECT c.tenantid FROM {local_meetinghouse_hub_campuses} c WHERE c.id = :id";
                break;
            case 'building':
                $sql = "SELECT c.tenantid
                          FROM {local_meetinghouse_hub_buildings} b
                          JOIN {local_meetinghouse_hub_campuses} c ON c.id = b.campusid
                         WHERE b.id = :id";
                break;
            case 'room':
                $sql = "SELECT c.tenantid
                          FROM {local_meetinghouse_hub_rooms} r
                          JOIN {local_meetinghouse_hub_buildings} b ON b.id = r.buildingid
                          JOIN {local_meetinghouse_hub_campuses} c ON c.id = b.campusid
                         WHERE r.id = :id";
                break;
            default:
                return null;
        }
        $owner = $DB->get_field_sql($sql, ['id' => $id]);
        return $owner === false ? null : (int)$owner;
    }

    /**
     * May the viewer see the campus, building or room with this id?
     *
     * @param string $level 'campus', 'building' or 'room'
     * @param int $id
     * @return bool
     */
    public function can_see_location(string $level, int $id): bool {
        $owner = $this->location_owner($level, $id);
        return $owner !== null && $this->can_see_owner($owner);
    }

    /**
     * May the viewer change the campus, building or room with this id?
     *
     * @param string $level 'campus', 'building' or 'room'
     * @param int $id
     * @return bool
     */
    public function can_edit_location(string $level, int $id): bool {
        $owner = $this->location_owner($level, $id);
        return $owner !== null && $this->can_edit_owner($owner);
    }

    /**
     * May a class be put in this campus, building and room? Each id given
     * must be one the viewer may pick and must hang off the one before it.
     * Null or 0 means not chosen. The chain is checked for a site admin too,
     * because a room filed under the wrong building is wrong for everyone.
     *
     * @param int|null $campusid
     * @param int|null $buildingid
     * @param int|null $roomid
     * @return bool
     */
    public function can_use_location(?int $campusid, ?int $buildingid, ?int $roomid): bool {
        return $this->resolve_location($campusid, $buildingid, $roomid) !== null;
    }

    /**
     * As can_use_location(), but returns the full chain to store, so a room
     * posted without its building or campus is saved with them and the
     * stored row never carries a room whose parents are blank.
     *
     * @param int|null $campusid
     * @param int|null $buildingid
     * @param int|null $roomid
     * @return array|null [campusid, buildingid, roomid], each null when not
     *     chosen, or null when the viewer may not use the location
     */
    public function resolve_location(?int $campusid, ?int $buildingid, ?int $roomid): ?array {
        global $DB;
        $campusid = (int)$campusid;
        $buildingid = (int)$buildingid;
        $roomid = (int)$roomid;
        if ($roomid > 0) {
            $room = $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $roomid], 'id, buildingid');
            if (!$room || ($buildingid > 0 && (int)$room->buildingid !== $buildingid)) {
                return null;
            }
            $buildingid = (int)$room->buildingid;
        }
        if ($buildingid > 0) {
            $building = $DB->get_record('local_meetinghouse_hub_buildings', ['id' => $buildingid], 'id, campusid');
            if (!$building || ($campusid > 0 && (int)$building->campusid !== $campusid)) {
                return null;
            }
            $campusid = (int)$building->campusid;
        }
        if ($campusid > 0 && !$this->can_see_location('campus', $campusid)) {
            return null;
        }
        return [$campusid ?: null, $buildingid ?: null, $roomid ?: null];
    }

    /**
     * Campuses the viewer may pick from, by sortorder.
     *
     * @return array id => record, tenantid included
     */
    public function campuses(): array {
        global $DB;
        [$sql, $params] = $this->owner_sql('tenantid', 'scamp');
        return $DB->get_records_select('local_meetinghouse_hub_campuses', $sql, $params, 'sortorder ASC, name ASC');
    }

    /**
     * Branches the viewer may pick from or filter by, by sortorder.
     *
     * @return array id => record, tenantid included
     */
    public function branches(): array {
        global $DB;
        [$sql, $params] = $this->owner_sql('tenantid', 'sbr');
        return $DB->get_records_select('local_meetinghouse_hub_branches', $sql, $params, 'sortorder ASC, name ASC');
    }

    /**
     * The school id of a branch, or null when the branch is missing.
     *
     * @param int $branchid
     * @return int|null
     */
    private function branch_owner(int $branchid): ?int {
        global $DB;
        if ($branchid <= 0) {
            return null;
        }
        $owner = $DB->get_field('local_meetinghouse_hub_branches', 'tenantid', ['id' => $branchid]);
        return $owner === false ? null : (int)$owner;
    }

    /**
     * May the viewer see this branch?
     *
     * @param int $branchid
     * @return bool
     */
    public function can_see_branch(int $branchid): bool {
        $owner = $this->branch_owner($branchid);
        return $owner !== null && $this->can_see_owner($owner);
    }

    /**
     * May the viewer change this branch?
     *
     * @param int $branchid
     * @return bool
     */
    public function can_edit_branch(int $branchid): bool {
        $owner = $this->branch_owner($branchid);
        return $owner !== null && $this->can_edit_owner($owner);
    }

    /**
     * A client follows its branch, so its school is its branch's.
     *
     * @param int $clientid
     * @return int|null
     */
    private function client_owner(int $clientid): ?int {
        global $DB;
        if ($clientid <= 0) {
            return null;
        }
        $owner = $DB->get_field_sql(
            "SELECT b.tenantid
               FROM {local_meetinghouse_hub_clients} c
               JOIN {local_meetinghouse_hub_branches} b ON b.id = c.branchid
              WHERE c.id = :id",
            ['id' => $clientid]
        );
        return $owner === false ? null : (int)$owner;
    }

    /**
     * May the viewer see this client?
     *
     * @param int $clientid
     * @return bool
     */
    public function can_see_client(int $clientid): bool {
        $owner = $this->client_owner($clientid);
        return $owner !== null && $this->can_see_owner($owner);
    }

    /**
     * May the viewer change this client?
     *
     * @param int $clientid
     * @return bool
     */
    public function can_edit_client(int $clientid): bool {
        $owner = $this->client_owner($clientid);
        return $owner !== null && $this->can_edit_owner($owner);
    }

    /**
     * The portfolio exists, hangs off $clientid when one is given, and its client may be seen.
     *
     * @param int $portfolioid
     * @param int $clientid 0 for any client
     * @return bool
     */
    public function can_see_portfolio(int $portfolioid, int $clientid = 0): bool {
        global $DB;
        if ($portfolioid <= 0) {
            return false;
        }
        $owner = $DB->get_field('local_meetinghouse_hub_portfolios', 'clientid', ['id' => $portfolioid]);
        if ($owner === false || ($clientid > 0 && (int)$owner !== $clientid)) {
            return false;
        }
        return $this->can_see_client((int)$owner);
    }

    /**
     * May the viewer change this portfolio? Its client decides.
     *
     * @param int $portfolioid
     * @return bool
     */
    public function can_edit_portfolio(int $portfolioid): bool {
        global $DB;
        if ($portfolioid <= 0) {
            return false;
        }
        $owner = $DB->get_field('local_meetinghouse_hub_portfolios', 'clientid', ['id' => $portfolioid]);
        return $owner !== false && $this->can_edit_client((int)$owner);
    }

    /**
     * Every school record, switched off ones included, keyed by id. Loaded
     * once per request because the pages label one row after another.
     */
    private function all_schools(): array {
        if ($this->schools === null) {
            $this->schools = $this->partitioned
                ? \local_meetinghouse_transcript\tenant_manager::get_all_tenants()
                : [];
        }
        return $this->schools;
    }

    /**
     * Schools the viewer may give a new campus or branch, id => name. A
     * viewer who sees all gets 0 (shared) and every school, switched off
     * ones marked; a member gets their own. Empty where no school can
     * exist, and the pages then show no School field.
     *
     * @return array int => string
     */
    public function school_options(): array {
        if (!$this->partitioned) {
            return [];
        }
        $options = [];
        if ($this->sees_all()) {
            $options[0] = get_string('school_shared', 'local_meetinghouse_hub');
            foreach ($this->all_schools() as $school) {
                $name = format_string($school->name, true, ['context' => \context_system::instance()]);
                $options[(int)$school->id] = $school->active
                    ? $name
                    : get_string('school_switchedoff', 'local_meetinghouse_hub', $name);
            }
            return $options;
        }
        $schools = $this->all_schools();
        foreach ($this->tenantids as $tid) {
            if (isset($schools[$tid])) {
                $options[$tid] = format_string($schools[$tid]->name, true, ['context' => \context_system::instance()]);
            }
        }
        return $options;
    }

    /**
     * The school a new campus or branch gets from the posted value, or null
     * when the viewer may not use it. A member of one school who posts
     * nothing gets that school, since the form shows them no choice.
     *
     * @param int $posted School id from the form
     * @return int|null
     */
    public function new_owner(int $posted): ?int {
        global $DB;
        if (!$this->partitioned) {
            return 0;
        }
        if ($this->sees_all()) {
            if ($posted === 0) {
                return 0;
            }
            return $DB->record_exists('local_meetinghouse_transcript_tenants', ['id' => $posted]) ? $posted : null;
        }
        if ($posted === 0 && count($this->tenantids) === 1) {
            return $this->tenantids[0];
        }
        return ($posted > 0 && in_array($posted, $this->tenantids, true)) ? $posted : null;
    }

    /**
     * Name to print beside a row: the school's name, or the shared label for 0.
     *
     * @param int $tenantid
     * @return string
     */
    public function owner_label(int $tenantid): string {
        if ($tenantid === 0) {
            return get_string('school_sharedbadge', 'local_meetinghouse_hub');
        }
        $schools = $this->all_schools();
        if (!isset($schools[$tenantid])) {
            // Schools are switched off, never deleted, so this is a row
            // whose school is gone from under it; the id is all there is.
            return '#' . $tenantid;
        }
        $name = format_string($schools[$tenantid]->name, true, ['context' => \context_system::instance()]);
        return $schools[$tenantid]->active
            ? $name
            : get_string('school_switchedoff', 'local_meetinghouse_hub', $name);
    }

    /**
     * Notice for a viewer in no school on a page that is not about cohorts.
     *
     * @return string
     */
    public function noschool_message(): string {
        return get_string('school_none', 'local_meetinghouse_hub');
    }

    /**
     * Notice for an attempt to change a shared row.
     *
     * @return string
     */
    public function shared_message(): string {
        return get_string('school_sharedreadonly', 'local_meetinghouse_hub');
    }

    /**
     * Why a partitioned viewer sees no cohorts: the same notice the exam
     * pages show, owned by the transcript plugin because the schools are.
     */
    public function empty_message(): string {
        return get_string($this->member ? 'exam_schoolempty' : 'exam_noschool', 'local_meetinghouse_transcript');
    }

    /**
     * Notice for an id that names a cohort, class or program outside the viewer's school.
     *
     * @return string
     */
    public function foreign_message(): string {
        return get_string('school_notyours', 'local_meetinghouse_hub');
    }
}
