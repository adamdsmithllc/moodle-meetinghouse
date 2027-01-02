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
 * Event observers of mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

/**
 * Keeps marks in step with grades, and takes out links to things that are deleted.
 */
class observer {
    /**
     * A final grade changed somewhere on the site.
     *
     * @param \core\event\user_graded $event
     */
    public static function user_graded(\core\event\user_graded $event): void {
        try {
            if ($event->relateduserid && !empty($event->other['itemid'])) {
                sync::on_grade((int) $event->other['itemid'], (int) $event->relateduserid);
            }
        } catch (\Throwable $e) {
            // Whoever is grading has done nothing wrong, and the hourly task reads the grade again.
            debugging('mod_mhgradebook: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A quiz or an assignment is gone. Its link goes; the marks read from it stay, because the exam was sat.
     *
     * @param \core\event\course_module_deleted $event
     */
    public static function course_module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;
        $modname = (string) ($event->other['modulename'] ?? '');
        if (in_array($modname, structure::MODULES, true)) {
            $DB->delete_records('mhgradebook_sources', [
                'modname' => $modname, 'instanceid' => (int) $event->other['instanceid']]);
            sync::forget_links();
        }
    }

    /**
     * A course is gone with everything in it.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('mhgradebook_sources', ['courseid' => (int) $event->objectid]);
        sync::forget_links();
    }

    /**
     * A class group is gone: its gradebook is for no class until somebody sets one.
     *
     * @param \core\event\group_deleted $event
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        global $DB;
        $DB->set_field('mhgradebook', 'groupid', 0, ['groupid' => (int) $event->objectid]);
    }

    /**
     * A program's cohort is gone.
     *
     * @param \core\event\cohort_deleted $event
     */
    public static function cohort_deleted(\core\event\cohort_deleted $event): void {
        global $DB;
        $DB->set_field('mhgradebook', 'cohortid', 0, ['cohortid' => (int) $event->objectid]);
    }
}
