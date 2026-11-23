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
 * Capability test for the report pages that mapped coordinators open.
 *
 * Coordinator, client and lead teacher roles are often assigned in a course or
 * a category, not for the whole site, and a capability asked for in the system
 * context does not see those. The cohort mapping and the school scope on each
 * page decide what is shown; this only answers whether the person holds the
 * right anywhere they hold a role.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class report_access {
    /**
     * Whether the user holds the capability in the system context or in any
     * context where a role is assigned to them.
     *
     * @param string $capability
     * @param int|null $userid Defaults to the current user
     * @return bool
     */
    public static function can(string $capability, ?int $userid = null): bool {
        global $DB, $USER;
        $userid = $userid ?? (int) $USER->id;
        if (has_capability($capability, \context_system::instance(), $userid)) {
            return true;
        }
        $contextids = $DB->get_fieldset_select(
            'role_assignments',
            'DISTINCT contextid',
            'userid = :userid',
            ['userid' => $userid]
        );
        foreach ($contextids as $contextid) {
            $context = \context::instance_by_id((int) $contextid, IGNORE_MISSING);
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
     * @throws \required_capability_exception
     */
    public static function require_can(string $capability): void {
        if (!self::can($capability)) {
            throw new \required_capability_exception(\context_system::instance(), $capability, 'nopermissions', '');
        }
    }
}
