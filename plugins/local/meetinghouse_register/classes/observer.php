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
 * Event observer that switches off a partner link whose cohort or course is deleted.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register;

/**
 * A partner link whose cohort or course is deleted is switched off, with its
 * ids kept so Manage links can say what happened. Left enabled, it would
 * quietly route the partner's registrants to the site defaults.
 */
class observer {
    /**
     * Switch off the links that send registrants to the deleted cohort.
     *
     * @param \core\event\cohort_deleted $event
     * @return void
     */
    public static function cohort_deleted(\core\event\cohort_deleted $event): void {
        self::disable(['cohortid' => (int) $event->objectid]);
    }

    /**
     * Switch off the links whose registrants start in the deleted course, and
     * take it out of the other links' lists of more courses.
     *
     * @param \core\event\course_deleted $event
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        self::disable(['courseid' => (int) $event->objectid]);
        local\link_manager::forget_extra_course((int) $event->objectid);
    }

    /**
     * The first login of a registrant completes the registration.
     *
     * @param \core\event\user_loggedin $event
     * @return void
     */
    public static function user_loggedin(\core\event\user_loggedin $event): void {
        local\registrar::complete((int) $event->objectid);
    }

    /**
     * Switch off the enabled links that match the conditions, keeping their ids.
     *
     * @param array $conditions Link field values to match
     * @return void
     */
    private static function disable(array $conditions): void {
        global $DB;
        foreach ($DB->get_records('local_meetinghouse_register_links', $conditions + ['enabled' => 1], '', 'id') as $link) {
            $DB->update_record('local_meetinghouse_register_links', (object) [
                'id' => (int) $link->id, 'enabled' => 0, 'timemodified' => time(),
            ]);
        }
    }
}
