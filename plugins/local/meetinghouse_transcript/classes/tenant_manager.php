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
 * Manages tenant lifecycle: create, read, update, disable.
 *
 * A tenant is an organization/client on the platform. Each tenant
 * owns cohorts, has admin users, and gets isolated data views.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class tenant_manager {
    /**
     * Create a new tenant.
     *
     * @param object $data name, shortname, contactname, contactemail, maxstudents.
     * @return int Tenant ID.
     */
    public static function create_tenant(object $data): int {
        global $DB;

        $tenant = new \stdClass();
        $tenant->name = $data->name;
        $tenant->shortname = $data->shortname;
        $tenant->logo = $data->logo ?? null;
        $tenant->headercolor = $data->headercolor ?? '#003366';
        $tenant->accentcolor = $data->accentcolor ?? '#0066CC';
        $tenant->footertext = $data->footertext ?? '';
        $tenant->domain = $data->domain ?? '';
        $tenant->contactname = $data->contactname ?? '';
        $tenant->contactemail = $data->contactemail ?? '';
        $tenant->maxstudents = $data->maxstudents ?? 0;
        $tenant->active = 1;
        $tenant->timecreated = time();
        $tenant->timemodified = time();

        return $DB->insert_record('local_meetinghouse_transcript_tenants', $tenant);
    }

    /**
     * Get a tenant by ID.
     *
     * @param int $tenantid
     * @return object|null
     */
    public static function get_tenant(int $tenantid): ?object {
        global $DB;
        return $DB->get_record('local_meetinghouse_transcript_tenants', ['id' => $tenantid]) ?: null;
    }

    /**
     * Get all active tenants.
     */
    public static function get_active_tenants(): array {
        global $DB;
        return $DB->get_records('local_meetinghouse_transcript_tenants', ['active' => 1], 'name ASC');
    }

    /**
     * Get all tenants (including inactive).
     */
    public static function get_all_tenants(): array {
        global $DB;
        return $DB->get_records('local_meetinghouse_transcript_tenants', null, 'name ASC');
    }

    /**
     * Update a tenant.
     *
     * @param object $data
     */
    public static function update_tenant(object $data): void {
        global $DB;
        $data->timemodified = time();
        $DB->update_record('local_meetinghouse_transcript_tenants', $data);
    }

    /**
     * Enable or disable a tenant.
     *
     * @param int $tenantid
     * @param bool $active
     */
    public static function set_active(int $tenantid, bool $active): void {
        global $DB;
        $DB->update_record('local_meetinghouse_transcript_tenants', (object) [
            'id' => $tenantid,
            'active' => $active ? 1 : 0,
            'timemodified' => time(),
        ]);
    }

    // Cohort mapping.

    /**
     * Assign a cohort to a tenant.
     *
     * @param int $tenantid
     * @param int $cohortid
     */
    public static function assign_cohort(int $tenantid, int $cohortid): void {
        global $DB;
        if (
            !$DB->record_exists(
                'local_meetinghouse_transcript_tenant_cohorts',
                ['tenantid' => $tenantid, 'cohortid' => $cohortid]
            )
        ) {
            $DB->insert_record('local_meetinghouse_transcript_tenant_cohorts', (object) [
                'tenantid' => $tenantid,
                'cohortid' => $cohortid,
            ]);
        }
    }

    /**
     * Remove a cohort from a tenant.
     *
     * @param int $tenantid
     * @param int $cohortid
     */
    public static function unassign_cohort(int $tenantid, int $cohortid): void {
        global $DB;
        $DB->delete_records('local_meetinghouse_transcript_tenant_cohorts', [
            'tenantid' => $tenantid,
            'cohortid' => $cohortid,
        ]);
    }

    /**
     * Get all cohort IDs belonging to a tenant.
     *
     * @param int $tenantid
     * @return array
     */
    public static function get_tenant_cohort_ids(int $tenantid): array {
        global $DB;
        return $DB->get_fieldset_select(
            'local_meetinghouse_transcript_tenant_cohorts',
            'cohortid',
            'tenantid = ?',
            [$tenantid]
        );
    }

    /**
     * Get all cohorts belonging to a tenant (full records).
     *
     * @param int $tenantid
     * @return array
     */
    public static function get_tenant_cohorts(int $tenantid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT c.*
               FROM {cohort} c
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = c.id
              WHERE tc.tenantid = :tid
           ORDER BY c.name ASC",
            ['tid' => $tenantid]
        );
    }

    /**
     * Get the tenant a cohort belongs to (if any).
     *
     * Nothing stops a cohort being given to two schools; the first link made
     * then answers, without the DML notice a second row would raise.
     *
     * @param int $cohortid
     * @return object|null
     */
    public static function get_cohort_tenant(int $cohortid): ?object {
        global $DB;
        return $DB->get_record_sql(
            "SELECT t.*
               FROM {local_meetinghouse_transcript_tenants} t
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.tenantid = t.id
              WHERE tc.cohortid = :cid
           ORDER BY tc.id ASC",
            ['cid' => $cohortid],
            IGNORE_MULTIPLE
        ) ?: null;
    }

    /**
     * The active school a student belongs to through a cohort, newest membership first.
     *
     * @param int $userid
     * @return object|null Tenant record
     */
    public static function get_user_school(int $userid): ?object {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT t.*
               FROM {local_meetinghouse_transcript_tenants} t
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.tenantid = t.id
               JOIN {cohort_members} cm ON cm.cohortid = tc.cohortid
              WHERE cm.userid = :uid AND t.active = 1
           ORDER BY cm.timeadded DESC, cm.id DESC",
            ['uid' => $userid],
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    // User mapping.

    /**
     * Assign a user as a tenant admin/manager.
     *
     * @param int $tenantid
     * @param int $userid
     * @param string $role 'admin' or 'manager'.
     */
    public static function assign_user(int $tenantid, int $userid, string $role = 'manager'): void {
        global $DB;

        $existing = $DB->get_record('local_meetinghouse_transcript_tenant_users', [
            'tenantid' => $tenantid, 'userid' => $userid,
        ]);

        if ($existing) {
            $DB->update_record('local_meetinghouse_transcript_tenant_users', (object) [
                'id' => $existing->id,
                'role' => $role,
            ]);
        } else {
            $DB->insert_record('local_meetinghouse_transcript_tenant_users', (object) [
                'tenantid' => $tenantid,
                'userid' => $userid,
                'role' => $role,
                'timecreated' => time(),
            ]);
        }
    }

    /**
     * Remove a user from a tenant.
     *
     * @param int $tenantid
     * @param int $userid
     */
    public static function unassign_user(int $tenantid, int $userid): void {
        global $DB;
        $DB->delete_records('local_meetinghouse_transcript_tenant_users', [
            'tenantid' => $tenantid,
            'userid' => $userid,
        ]);
    }

    /**
     * Get the tenant(s) a user belongs to.
     *
     * @param int $userid
     *
     * @return object[] Tenant records.
     */
    public static function get_user_tenants(int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT t.*, tu.role AS userrole
               FROM {local_meetinghouse_transcript_tenants} t
               JOIN {local_meetinghouse_transcript_tenant_users} tu ON tu.tenantid = t.id
              WHERE tu.userid = :uid AND t.active = 1
           ORDER BY t.name ASC",
            ['uid' => $userid]
        );
    }

    /**
     * Get the user's role within a tenant.
     *
     * @param int $tenantid
     * @param int $userid
     *
     * @return string|null 'admin', 'manager', or null if not a member.
     */
    public static function get_user_role(int $tenantid, int $userid): ?string {
        global $DB;
        return $DB->get_field('local_meetinghouse_transcript_tenant_users', 'role', [
            'tenantid' => $tenantid,
            'userid' => $userid,
        ]) ?: null;
    }

    /**
     * Get all users assigned to a tenant.
     *
     * @param int $tenantid
     * @return array
     */
    public static function get_tenant_users(int $tenantid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.email, tu.role, tu.timecreated
               FROM {user} u
               JOIN {local_meetinghouse_transcript_tenant_users} tu ON tu.userid = u.id
              WHERE tu.tenantid = :tid AND u.deleted = 0
           ORDER BY tu.role ASC, u.lastname ASC",
            ['tid' => $tenantid]
        );
    }

    // Tenant stats.

    /**
     * Get summary stats for a tenant.
     *
     * @param int $tenantid
     * @return object
     */
    public static function get_tenant_stats(int $tenantid): object {
        global $DB;

        $cohortids = self::get_tenant_cohort_ids($tenantid);
        $stats = new \stdClass();
        $stats->cohort_count = count($cohortids);
        $stats->admin_count = $DB->count_records(
            'local_meetinghouse_transcript_tenant_users',
            ['tenantid' => $tenantid]
        );

        if (empty($cohortids)) {
            $stats->student_count = 0;
            $stats->transcript_count = 0;
            return $stats;
        }

        [$insql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED);
        $stats->student_count = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT userid) FROM {cohort_members} WHERE cohortid {$insql}",
            $params
        );

        $stats->transcript_count = $DB->count_records_sql(
            "SELECT COUNT(*) FROM {local_meetinghouse_transcript_issues} ti
               JOIN {cohort_members} cm ON cm.userid = ti.userid
              WHERE cm.cohortid {$insql}",
            $params
        );

        return $stats;
    }
}
