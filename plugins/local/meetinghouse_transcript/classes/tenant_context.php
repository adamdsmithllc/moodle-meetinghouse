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
 * Tenant scoping context.
 *
 * Determines what the current user can access based on their tenant
 * membership. Super admins see everything. Tenant admins/managers
 * see only their tenant's cohorts, students, and data.
 *
 * Usage:
 *   $tc = tenant_context::current();
 *   if ($tc->is_super_admin()) { ... see everything ... }
 *   $cohorts = $tc->get_visible_cohorts();
 *   $cohortids = $tc->get_visible_cohort_ids();
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class tenant_context {
    /** @var int The user this context describes. */
    private int $userid;
    /** @var int|null The first school the user belongs to, or null for none. */
    private ?int $tenantid;
    /** @var int[] Every active school the user belongs to, name order. */
    private array $tenantids;
    /** @var string|null The user's role in the first school. */
    private ?string $role;
    /** @var object|null The first school's record. */
    private ?object $tenant;
    /** @var bool Whether the user is a site admin. */
    private bool $superadmin;

    /**
     * Load the schools the user belongs to.
     *
     * @param int $userid
     */
    private function __construct(int $userid) {
        $this->userid = $userid;
        $this->superadmin = is_siteadmin($userid);
        $this->tenantid = null;
        $this->tenantids = [];
        $this->role = null;
        $this->tenant = null;

        // Find the user's tenant  -  safely handle missing tables.
        try {
            global $DB;
            $dbman = $DB->get_manager();
            if ($dbman->table_exists('local_meetinghouse_transcript_tenant_users')) {
                $tenants = tenant_manager::get_user_tenants($userid);
                if (!empty($tenants)) {
                    // The first school names the context (branding, role);
                    // what the user may see is the union of all of them.
                    $first = reset($tenants);
                    $this->tenantid = (int) $first->id;
                    $this->tenantids = array_map('intval', array_keys($tenants));
                    $this->role = $first->userrole;
                    $this->tenant = $first;
                }
            }
        } catch (\Throwable $e) {
            // Tables may not exist yet. That's fine.
            debugging('tenant_context: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Get the tenant context for the current logged-in user.
     */
    public static function current(): self {
        global $USER;
        return new self($USER->id);
    }

    /**
     * Get the tenant context for a specific user.
     *
     * @param int $userid
     * @return self
     */
    public static function for_user(int $userid): self {
        return new self($userid);
    }

    /**
     * Is this user a super admin (platform owner)?
     */
    public function is_super_admin(): bool {
        return $this->superadmin;
    }

    /**
     * Is this user a tenant admin?
     */
    public function is_tenant_admin(): bool {
        return $this->role === 'admin';
    }

    /**
     * Is this user a tenant manager?
     */
    public function is_tenant_manager(): bool {
        return $this->role === 'manager' || $this->role === 'admin';
    }

    /**
     * Does this user belong to any tenant?
     */
    public function has_tenant(): bool {
        return $this->tenantid !== null;
    }

    /**
     * Get the tenant ID (null for super admin with no tenant).
     */
    public function get_tenant_id(): ?int {
        return $this->tenantid;
    }

    /**
     * Ids of every active tenant the user belongs to, name order; empty
     * for a user in none. A site admin in no school gets an empty list too.
     *
     * @return int[]
     */
    public function get_tenant_ids(): array {
        return $this->tenantids;
    }

    /**
     * Get the tenant object.
     */
    public function get_tenant(): ?object {
        return $this->tenant;
    }

    /**
     * Get the user's role within their tenant.
     */
    public function get_role(): ?string {
        return $this->role;
    }

    /**
     * Get cohort IDs this user can see.
     *
     * Super admins see all cohorts.
     * Tenant users see only their tenant's cohorts.
     */
    public function get_visible_cohort_ids(): array {
        global $DB;

        if ($this->superadmin) {
            return $DB->get_fieldset_select('cohort', 'id', '1=1');
        }

        $ids = [];
        foreach ($this->tenantids as $tenantid) {
            foreach (tenant_manager::get_tenant_cohort_ids($tenantid) as $cohortid) {
                $ids[(int)$cohortid] = (int)$cohortid;
            }
        }

        return array_values($ids);
    }

    /**
     * Get cohort records this user can see.
     */
    public function get_visible_cohorts(): array {
        global $DB;

        if ($this->superadmin) {
            return $DB->get_records('cohort', null, 'name ASC');
        }

        $cohorts = [];
        foreach ($this->tenantids as $tenantid) {
            $cohorts += tenant_manager::get_tenant_cohorts($tenantid);
        }
        uasort($cohorts, static fn($a, $b) => strcoll((string)$a->name, (string)$b->name) ?: ($a->id <=> $b->id));

        return $cohorts;
    }

    /**
     * Check if a specific cohort is visible to this user.
     *
     * @param int $cohortid
     * @return bool
     */
    public function can_see_cohort(int $cohortid): bool {
        if ($this->superadmin) {
            return true;
        }
        return in_array($cohortid, $this->get_visible_cohort_ids());
    }

    /**
     * Get all student user IDs visible to this user.
     */
    public function get_visible_student_ids(): array {
        global $DB;

        $cohortids = $this->get_visible_cohort_ids();
        if (empty($cohortids)) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED);
        return $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {cohort_members} WHERE cohortid {$insql}",
            $params
        );
    }

    /**
     * Check if a specific user is visible to this tenant context.
     *
     * @param int $userid
     * @return bool
     */
    public function can_see_user(int $userid): bool {
        if ($this->superadmin) {
            return true;
        }
        return in_array($userid, $this->get_visible_student_ids());
    }

    /**
     * Get branding for the current context.
     *
     * Returns tenant-specific branding if the user belongs to a tenant,
     * otherwise falls back to global settings.
     */
    public function get_branding(): object {
        $branding = new \stdClass();

        if ($this->tenant) {
            $branding->institution = $this->tenant->name;
            $branding->headercolor = $this->tenant->headercolor;
            $branding->accentcolor = $this->tenant->accentcolor;
            $branding->footertext = $this->tenant->footertext;
        } else {
            $branding->institution = get_config('local_meetinghouse_transcript', 'institution') ?: '';
            $branding->headercolor = get_config('local_meetinghouse_transcript', 'headercolor') ?: '#003366';
            $branding->accentcolor = get_config('local_meetinghouse_transcript', 'accentcolor') ?: '#0066CC';
            $branding->footertext = get_config('local_meetinghouse_transcript', 'footertext') ?: '';
        }

        return $branding;
    }

    /**
     * Require that the current user can view a specific cohort.
     * Throws an exception if not authorized.
     *
     * @param int $cohortid
     */
    public function require_cohort_access(int $cohortid): void {
        if (!$this->can_see_cohort($cohortid)) {
            throw new \moodle_exception(
                'nopermissions',
                'error',
                '',
                get_string('nopermission_view_cohort', 'local_meetinghouse_transcript')
            );
        }
    }
}
