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
 * Hourly task of mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook\task;

/**
 * Reads every linked mark again and brings the exam scores in line.
 *
 * Grades arrive through an event as they are given. This run finds what no event tells: a grade deleted with a reset, a
 * makeup that is over, and an exam that has closed, after which a missed part counts zero.
 */
class sync_marks extends \core\task\scheduled_task {
    /**
     * Name shown to administrators.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_sync', 'mhgradebook');
    }

    /**
     * Run it.
     */
    public function execute(): void {
        mtrace('mod_mhgradebook: ' . \mod_mhgradebook\sync::all() . ' marks changed');
    }
}
