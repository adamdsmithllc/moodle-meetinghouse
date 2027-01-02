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
 * Upgrade steps for block_meetinghouse_admin.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrade steps for block_meetinghouse_admin.
 *
 * @param int $oldversion Version being upgraded from
 * @return bool
 */
function xmldb_block_meetinghouse_admin_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    // 1.0.0 (2026111300) is the oldest version an upgrade can start from. The
    // steps before it carried one early site's data forward and were taken out
    // before the first release.
    // Held in a variable because this is a refusal, not an upgrade step, and has no savepoint.
    $oldest = 2026111300;
    if ($oldversion < $oldest) {
        throw new \moodle_exception('upgradetooold', 'local_meetinghouse_core', '', '1.0.0');
    }

    if ($oldversion < 2027010260) {
        // A holiday can be for a school or for one class, not only for a program.
        $table = new xmldb_table('block_meetinghouse_admin_holidays');
        foreach (['tenantid' => 'timecreated', 'classgroupid' => 'tenantid'] as $name => $after) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_block_savepoint(true, 2027010260, 'meetinghouse_admin');
    }

    return true;
}
