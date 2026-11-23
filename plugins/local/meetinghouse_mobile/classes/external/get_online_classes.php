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

namespace local_meetinghouse_mobile\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_meetinghouse_mobile\online_classes;

/**
 * local_meetinghouse_mobile_get_online_classes: the caller's online class sessions.
 *
 * The sessions run from yesterday through the next seven days, as teacher or student.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class get_online_classes extends external_api {
    /**
     * Parameters for execute: none.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * The caller's online class sessions.
     *
     * @return array
     */
    public static function execute(): array {
        global $USER;
        self::validate_parameters(self::execute_parameters(), []);
        self::validate_context(\context_system::instance());

        return ['sessions' => online_classes::sessions_for_user($USER, time())];
    }

    /**
     * Return structure for execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sessions' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Session id; may exceed 32 bits'),
                'classname' => new external_value(PARAM_TEXT, 'Course and class group'),
                'title' => new external_value(PARAM_TEXT, 'Period name'),
                'starts' => new external_value(PARAM_INT, 'Start, Unix time'),
                'ends' => new external_value(PARAM_INT, 'End, Unix time'),
                'role' => new external_value(PARAM_ALPHA, 'teacher or student'),
                'joinurl' => new external_value(PARAM_RAW, 'Meeting room URL, with a signed token when the site has one'),
                'displayname' => new external_value(PARAM_TEXT, 'Name shown in the meeting'),
                'bookurl' => new external_value(PARAM_URL, 'Page the class follows now'),
                'canjoin' => new external_value(PARAM_BOOL, 'From 15 minutes before the start until the end'),
            ])),
        ]);
    }
}
