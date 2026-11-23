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
 * Who may open a teacher's own hub pages.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Who may open a teacher's own hub pages: my schedule, the dashboard,
 * availability, PD, leave and the three request pages.
 *
 * Every one of those pages asks here, so the rule is the same on all of them:
 *
 * - a site admin, or a holder of the hub's manage capabilities in the system
 *   context, may;
 * - anyone else must be faculty (teaching_role::is_teacher(): on the roster,
 *   or holding a teaching role somewhere), whatever their roles say. A site
 *   installed before 2026111301 still gives viewown, editavailability and
 *   submitpd to every login through the authenticated user role, because
 *   Moodle never re-applies a changed archetype, so the capability alone
 *   cannot tell staff apart there;
 * - faculty then need the page's capability in the system context, or in a
 *   context where they hold their teaching role. The teaching role is given
 *   in course contexts, so the course is where a new install's teacher
 *   archetypes give it. A teacher on the roster with no class yet has no such
 *   context, and the roster entry, made by a holder of manage, stands for it:
 *   availability is what a teacher fills in before they are scheduled.
 */
class staff_access {
    /** Capabilities whose holders in the system context may open every teacher page for themselves. */
    public const MANAGE_CAPS = ['local/meetinghouse_hub:manage', 'local/meetinghouse_hub:manageschedule'];

    /**
     * May this user open a teacher's own page guarded by this capability?
     *
     * @param string $capability one of local/meetinghouse_hub:viewown, editavailability, submitpd
     * @param int|null $userid defaults to the current user
     * @return bool
     */
    public static function can(string $capability, ?int $userid = null): bool {
        global $USER, $DB;

        $userid = $userid ?? (int) $USER->id;
        if ($userid <= 0 || isguestuser($userid)) {
            return false;
        }
        $syscontext = \context_system::instance();
        if (is_siteadmin($userid) || has_any_capability(self::MANAGE_CAPS, $syscontext, $userid)) {
            return true;
        }

        $onroster = $DB->record_exists('local_meetinghouse_hub_roster', ['userid' => $userid]);
        $contextids = teaching_role::teaching_context_ids($userid);
        if (!$onroster && !$contextids) {
            return false;
        }
        if ($onroster || has_capability($capability, $syscontext, $userid)) {
            return true;
        }
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id($contextid, IGNORE_MISSING);
            if ($context && has_capability($capability, $context, $userid)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Stop the page unless the current user passes can().
     *
     * @param string $capability
     * @param string $actionkey hub string naming the action for the error, or '' to name the capability
     * @return void
     * @throws \moodle_exception
     */
    public static function require_page(string $capability, string $actionkey = ''): void {
        if (self::can($capability)) {
            return;
        }
        if ($actionkey !== '') {
            throw new \moodle_exception('nopermissions', 'error', '', get_string($actionkey, 'local_meetinghouse_hub'));
        }
        throw new \required_capability_exception(\context_system::instance(), $capability, 'nopermissions', '');
    }
}
