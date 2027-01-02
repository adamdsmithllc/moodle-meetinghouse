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
 * Event observers that tidy the hub's rows when Moodle deletes a group, course or cohort.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The hub's own rows when Moodle deletes a group, a course or a cohort.
 *
 * Only hub tables are written, and a class's own days on its program's
 * shared register. A core deletion carries none of the warning
 * the hub's End and Delete buttons give, so what those withdraw (group
 * membership, the teaching role, the register) is left for the admin to
 * do here, and the Classes page says so.
 */
class observer {
    /**
     * A class whose group is gone is ended and its schedule rows closed, as End does; the link is cleared.
     *
     * @param \core\event\group_deleted $event
     * @return void
     */
    public static function group_deleted(\core\event\group_deleted $event): void {
        global $DB;
        $now = time();
        foreach ($DB->get_records('local_meetinghouse_hub_classes', ['groupid' => (int) $event->objectid]) as $class) {
            $class->groupid = 0;
            if ($class->status !== 'ended') {
                $class->status = 'ended';
                $class->enddate = $class->enddate ?: \local_meetinghouse_core\schedule_day::today();
            }
            $class->timemodified = $now;
            $DB->update_record('local_meetinghouse_hub_classes', $class);
            // On a program's shared register only this class's days end, or it would stay on the overdue list.
            if ($class->attendanceid && class_register::is_on_shared((int) $class->attendanceid)) {
                class_register::sync($class, (int) $class->attendanceid);
            }
            // Ended as of today, by the rule every page ends rows by; only the
            // rows themselves are written, as this method says above.
            $ids = $DB->get_fieldset_select('local_meetinghouse_hub_schedule', 'id', 'classid = :classid', [
                'classid' => (int) $class->id,
            ]);
            schedule_writer::end_rows($ids, null, false);
        }
    }

    /**
     * A deleted course took its groups, contexts and registers with it; the class rows go too.
     *
     * @param \core\event\course_deleted $event
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        foreach ($DB->get_records('local_meetinghouse_hub_classes', ['courseid' => (int) $event->objectid]) as $class) {
            $DB->delete_records('local_meetinghouse_hub_schedule', ['classid' => (int) $class->id]);
            $DB->delete_records('local_meetinghouse_hub_classes', ['id' => (int) $class->id]);
            if ($class->attendanceid && class_register::is_on_shared((int) $class->attendanceid)) {
                class_register::class_deleted($class);
            }
        }
    }

    /**
     * A deleted cohort anchors no program and no mock.
     *
     * @param \core\event\cohort_deleted $event
     * @return void
     */
    public static function cohort_deleted(\core\event\cohort_deleted $event): void {
        global $DB;
        $cohortid = (int) $event->objectid;
        $DB->set_field('local_meetinghouse_hub_programs', 'cohortid', null, ['cohortid' => $cohortid]);
        $DB->delete_records('local_meetinghouse_hub_cohort_mock', ['cohortid' => $cohortid]);
    }
}
