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
 * The task that ends classes whose last day is past.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub\task;

use local_meetinghouse_hub\class_register;
use local_meetinghouse_hub\closeout;

/**
 * Ends every class the day after its end date.
 *
 * A class used to stay active until someone pressed End, whatever its end date said, and its
 * teachers kept their access to the course. This ends it as the End button does, in one and the
 * same function. A class without an end date runs on.
 *
 * The same run gives a class that was made before its students came the program they are in, with its holidays.
 * It reads the classes once a night, where an event would be asked for every student who is put in one.
 */
class end_classes extends \core\task\scheduled_task {
    /**
     * Task name shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_end_classes', 'local_meetinghouse_hub');
    }

    /**
     * End the classes whose last day is past.
     */
    public function execute(): void {
        try {
            foreach (class_register::name_programs() as $name) {
                mtrace('local_meetinghouse_hub: ' . $name . ' now has students, so its program and its holidays are known.');
            }
        } catch (\Throwable $e) {
            mtrace('local_meetinghouse_hub: could not name the program of a class: ' . $e->getMessage());
        }
        $ended = 0;
        $failed = [];
        foreach (closeout::due() as $class) {
            $label = 'class ' . $class->id . ' (' . ($class->groupname ?? '?') . ', ' . ($class->coursename ?? '?') . ')';
            try {
                $withdrawn = closeout::end_class((int) $class->id, true);
            } catch (\Throwable $e) {
                // One class that cannot be ended must not keep the others open.
                $failed[] = $label;
                mtrace('local_meetinghouse_hub: could not end ' . $label . ': ' . $e->getMessage());
                continue;
            }
            if ($withdrawn === null) {
                continue;
            }
            $ended++;
            mtrace('local_meetinghouse_hub: ended ' . $label . ', last day '
                . \local_meetinghouse_core\schedule_day::format((int) $class->enddate, '%Y-%m-%d')
                . ', withdrew ' . count($withdrawn) . ' access grant(s).');
            foreach ($withdrawn as $line) {
                mtrace('  ' . $line);
            }
        }
        mtrace('local_meetinghouse_hub: ended ' . $ended . ' class(es) whose end date had passed.');
        if ($failed) {
            throw new \moodle_exception('end_classes_failed', 'local_meetinghouse_hub', '', implode(', ', $failed));
        }
    }
}
