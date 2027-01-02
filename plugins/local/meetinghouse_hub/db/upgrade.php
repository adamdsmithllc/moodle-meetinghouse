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
 * Upgrade steps for local_meetinghouse_hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrade steps for local_meetinghouse_hub.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_meetinghouse_hub_upgrade($oldversion) {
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

    if ($oldversion < 2026111301) {
        // Rules that lived in code become settings. A running site is seeded
        // with what it showed before; a new install starts from the empty
        // defaults in settings.php.

        // The yearly PD target was this year's full-time row for every teacher.
        if (
            get_config('local_meetinghouse_hub', 'pdtargethours') === false
                && $dbman->table_exists('local_meetinghouse_hub_pd_targets')
        ) {
            $target = $DB->get_field(
                'local_meetinghouse_hub_pd_targets',
                'targethours',
                ['contracttype' => 'fulltime', 'year' => (int) date('Y')],
                IGNORE_MULTIPLE
            );
            if ($target !== false && $target !== null) {
                set_config('pdtargethours', (float) $target, 'local_meetinghouse_hub');
            }
        }

        // The class lists printed these profile fields where they existed: all
        // three on the client version, the native name on the class version.
        $existing = $DB->get_fieldset_select(
            'user_info_field',
            'shortname',
            "shortname IN ('id_number', 'native_name', 'rank')"
        );
        if (get_config('local_meetinghouse_hub', 'clientlistfields') === false) {
            // With the old column order and widths, so the printed list does not change.
            $legacy = ['id_number' => 'id_number:30', 'native_name' => 'native_name:55', 'rank' => 'rank:30'];
            $client = array_intersect_key($legacy, array_flip($existing));
            if ($client) {
                $order = [];
                if (isset($client['id_number'])) {
                    $order[] = $client['id_number'];
                }
                $order[] = 'fullname:55';
                foreach (['native_name', 'rank'] as $sn) {
                    if (isset($client[$sn])) {
                        $order[] = $client[$sn];
                    }
                }
                set_config('clientlistfields', implode(',', $order), 'local_meetinghouse_hub');
            }
        }
        if (get_config('local_meetinghouse_hub', 'classlistfields') === false && in_array('native_name', $existing, true)) {
            set_config('classlistfields', 'native_name', 'local_meetinghouse_hub');
        }

        // The hub's own work week never shipped; the core teachingweek setting replaces it.
        unset_config('workweek', 'local_meetinghouse_hub');

        upgrade_plugin_savepoint(true, 2026111301, 'local', 'meetinghouse_hub');
    }

    if ($oldversion < 2026120900) {
        // Teacher absences marks the cover rows an absence makes, so that
        // shortening or cancelling the absence takes back those and no others.
        $table = new xmldb_table('local_meetinghouse_hub_coverage');
        $field = new xmldb_field('leaveid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'requestid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('leaveid_idx', XMLDB_INDEX_NOTUNIQUE, ['leaveid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026120900, 'local', 'meetinghouse_hub');
    }

    if ($oldversion < 2027010260) {
        // No schema change: the new version makes Moodle read the task that ends classes.
        upgrade_plugin_savepoint(true, 2027010260, 'local', 'meetinghouse_hub');
    }

    return true;
}
