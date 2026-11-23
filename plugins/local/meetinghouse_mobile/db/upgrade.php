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
 * Upgrade steps.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Run the upgrade steps.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_meetinghouse_mobile_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2026111200) {
        // Marketplace rule: plugin tables carry the plugin's frankenstyle name.
        $dbman = $DB->get_manager();
        $renames = [
            'mh_mobile_classpage' => 'local_meetinghouse_mobile_classpage',
        ];
        foreach ($renames as $old => $new) {
            $table = new xmldb_table($old);
            if ($dbman->table_exists($table) && !$dbman->table_exists(new xmldb_table($new))) {
                $dbman->rename_table($table, $new);
            }
        }
        upgrade_plugin_savepoint(true, 2026111200, 'local', 'meetinghouse_mobile');
    }

    return true;
}
