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

    if ($oldversion < 2027010260) {
        // One register can serve several classes, each with its own first and last day and session times.
        $table = new xmldb_table('mhattendance_classes');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('instanceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('classgroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('classid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('startdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('enddate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('sessions_per_day', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '1');
        $table->add_field('days_of_week', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, '0,1,2,3,4');
        $table->add_field('switchdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('previousid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_instanceid', XMLDB_KEY_FOREIGN, ['instanceid'], 'mhattendance', ['id']);
        $table->add_index('ix_instance_group', XMLDB_INDEX_NOTUNIQUE, ['instanceid', 'groupid']);
        $table->add_index('ix_classgroup', XMLDB_INDEX_NOTUNIQUE, ['classgroupid']);
        $table->add_index('ix_class', XMLDB_INDEX_NOTUNIQUE, ['classid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mhattendance_sessions');
        $field = new xmldb_field('regclassid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'instanceid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // The new index first: it also serves the foreign key on instanceid, which needs one at all times.
        $index = new xmldb_index(
            'ix_instance_class_session',
            XMLDB_INDEX_UNIQUE,
            ['instanceid', 'regclassid', 'sessionnumber']
        );
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        $old = new xmldb_index('ix_instance_session', XMLDB_INDEX_UNIQUE, ['instanceid', 'sessionnumber']);
        if ($dbman->index_exists($table, $old)) {
            $dbman->drop_index($table, $old);
        }

        $table = new xmldb_table('mhattendance_records');
        $field = new xmldb_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timefinalized');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2027010260, 'mod', 'mhattendance');
    }

    return true;
}
