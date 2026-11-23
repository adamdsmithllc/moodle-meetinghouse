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
 * Backup activity task for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/mod/mhattendance/backup/moodle2/backup_mhattendance_stepslib.php');

/**
 * Backup task that adds the mhattendance structure step.
 */
class backup_mhattendance_activity_task extends backup_activity_task {
    /**
     * The activity has no settings of its own.
     */
    protected function define_my_settings(): void {
    }

    /**
     * Adds the structure step.
     */
    protected function define_my_steps(): void {
        $this->add_step(new backup_mhattendance_activity_structure_step(
            'mhattendance_structure',
            'mhattendance.xml'
        ));
    }

    /**
     * Encode links to this module so they can be pointed at the restored copy.
     *
     * @param string $content
     * @return string
     */
    public static function encode_content_links($content): string {
        global $CFG;

        $base = preg_quote($CFG->wwwroot, '/');

        $search = '/(' . $base . '\/mod\/mhattendance\/index.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@MHATTENDANCEINDEX*$2@$', $content);

        $search = '/(' . $base . '\/mod\/mhattendance\/view.php\?id\=)([0-9]+)/';
        $content = preg_replace($search, '$@MHATTENDANCEVIEWBYID*$2@$', $content);

        return $content;
    }
}
