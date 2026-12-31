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
 * Upgrade steps for local_meetinghouse_register.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrade steps for local_meetinghouse_register.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_meetinghouse_register_upgrade($oldversion) {
    global $DB;

    // No upgrade steps yet. New savepoints are injected here surgically.
    if ($oldversion < 2026111200) {
        // Marketplace rule: plugin tables carry the plugin's frankenstyle name.
        $dbman = $DB->get_manager();
        $renames = [
            'local_mhregister_links' => 'local_meetinghouse_register_links',
            'local_mhregister_signups' => 'local_meetinghouse_register_signups',
        ];
        foreach ($renames as $old => $new) {
            $table = new xmldb_table($old);
            if ($dbman->table_exists($table) && !$dbman->table_exists(new xmldb_table($new))) {
                $dbman->rename_table($table, $new);
            }
        }
        upgrade_plugin_savepoint(true, 2026111200, 'local', 'meetinghouse_register');
    }

    if ($oldversion < 2026111301) {
        // Registrants always got pm_student at system level before this
        // setting existed; a running site keeps that until its admin says otherwise.
        if (get_config('local_meetinghouse_register', 'assignsystemrole') === false) {
            set_config('assignsystemrole', 1, 'local_meetinghouse_register');
        }
        upgrade_plugin_savepoint(true, 2026111301, 'local', 'meetinghouse_register');
    }

    if ($oldversion < 2026122800) {
        // A link may enrol into several courses, and may open the short form for leads.
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_meetinghouse_register_links');
        $fields = [
            new xmldb_field('extracourses', XMLDB_TYPE_TEXT, null, null, null, null, null, 'cohortid'),
            new xmldb_field('leadform', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'extracourses'),
            new xmldb_field('intro', XMLDB_TYPE_TEXT, null, null, null, null, null, 'leadform'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122800, 'local', 'meetinghouse_register');
    }

    if ($oldversion < 2026122802) {
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_meetinghouse_register_signups');
        $field = new xmldb_field('completed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'timecreated');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Until now a registration was counted, and its owner told, at once.
        $DB->set_field('local_meetinghouse_register_signups', 'completed', 1);
        // Accounts still waiting for their address: this plugin's page confirms manual accounts.
        $DB->execute("UPDATE {user}
                         SET auth = 'manual'
                       WHERE confirmed = 0 AND deleted = 0 AND auth = 'email'
                             AND id IN (SELECT userid FROM {local_meetinghouse_register_signups})");
        upgrade_plugin_savepoint(true, 2026122802, 'local', 'meetinghouse_register');
    }

    return true;
}
