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
 * Upgrade steps for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrades the mhattendance module from an older version.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_mhattendance_upgrade($oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026041700) {
        // Add 'finalized' flag to attendance records so teachers can draft
        // entries and submit them once confirmed. Existing records are
        // backfilled to finalized=1 (the historical behavior was always-final).
        $table = new xmldb_table('mhattendance_records');
        $field = new xmldb_field(
            'finalized',
            XMLDB_TYPE_INTEGER,
            '1',
            null,
            XMLDB_NOTNULL,
            null,
            '1',
            'takenby'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Explicitly mark existing rows finalized (the DEFAULT 1 covers new
        // columns; this is belt-and-braces for any pre-existing drafts).
        $DB->execute("UPDATE {mhattendance_records} SET finalized = 1 WHERE finalized IS NULL");

        upgrade_plugin_savepoint(true, 2026041700, 'mod', 'mhattendance');
    }

    if ($oldversion < 2026042001) {
        // Add 'timefinalized' to track when a record was first locked as final.
        // Teachers get an edit window (default 18 hours) from this time before
        // the record becomes immutable. Backfill existing finalized rows with
        // their timecreated - conservative: if the row is old, it's already
        // past the window and behaves exactly like before.
        $table = new xmldb_table('mhattendance_records');
        $field = new xmldb_field(
            'timefinalized',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'timecreated'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $DB->execute("UPDATE {mhattendance_records}
                         SET timefinalized = timecreated
                       WHERE finalized = 1 AND timefinalized = 0");

        upgrade_plugin_savepoint(true, 2026042001, 'mod', 'mhattendance');
    }

    return true;
}
