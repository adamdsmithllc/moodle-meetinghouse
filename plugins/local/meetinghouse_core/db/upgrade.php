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
 * Upgrade steps for local_meetinghouse_core.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrade function. Add savepoint blocks here when bumping version.
 *
 * @param int $oldversion Previous version
 * @return bool Always true on success
 */
function xmldb_local_meetinghouse_core_upgrade($oldversion) {
    // 1.0.0 (2026111300) is the oldest version an upgrade can start from. The
    // steps before it carried one early site's data forward and were taken out
    // before the first release.
    // Held in a variable because this is a refusal, not an upgrade step, and has no savepoint.
    $oldest = 2026111300;
    if ($oldversion < $oldest) {
        throw new \moodle_exception('upgradetooold', 'local_meetinghouse_core', '', '1.0.0');
    }

    if ($oldversion < 2026111301) {
        // The teaching week used to be Sunday to Thursday in code. A site that is
        // already running keeps that; only a new install follows the site calendar.
        if (get_config('local_meetinghouse_core', 'teachingweek') === false) {
            set_config('teachingweek', \local_meetinghouse_core\teaching_week::LEGACY, 'local_meetinghouse_core');
        }
        upgrade_plugin_savepoint(true, 2026111301, 'local', 'meetinghouse_core');
    }

    return true;
}
