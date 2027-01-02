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
 * Installation of mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Give the Meetinghouse roles their gradebook rights, as their definitions name them.
 *
 * Moodle copies a new right to every role by archetype after this has run, which would hand a teacher's rights to roles
 * that are not teachers, so the rights are loaded first and then set role by role.
 *
 * @return bool
 */
function xmldb_mhgradebook_install(): bool {
    global $DB;

    update_capabilities('mod_mhgradebook');
    if (!class_exists('\\local_meetinghouse_transcript\\pm_roles')) {
        return true;
    }
    $contextid = context_system::instance()->id;
    foreach (\local_meetinghouse_transcript\pm_roles::definitions() as $shortname => $unused) {
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $shortname]);
        foreach (\local_meetinghouse_transcript\pm_roles::drift($shortname) as $cap => [, $wanted]) {
            // The rest of a role's drift is for its owner to settle on the Role setup page.
            if (!str_starts_with($cap, 'mod/mhgradebook:')) {
                continue;
            }
            if ($wanted === 0) {
                unassign_capability($cap, $roleid, $contextid);
            } else {
                assign_capability($cap, $wanted, $roleid, $contextid, true);
            }
        }
    }
    return true;
}
