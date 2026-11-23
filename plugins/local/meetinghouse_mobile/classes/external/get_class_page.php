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
use core_external\external_single_structure;
use core_external\external_value;
use local_meetinghouse_mobile\online_classes;

/**
 * local_meetinghouse_mobile_get_class_page: the page a class follows now.
 *
 * The student app polls it during a class.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class get_class_page extends external_api {
    /**
     * Parameters for execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'Session id from get_online_classes'),
        ]);
    }

    /**
     * The page the caller's class follows now.
     *
     * @param int $sessionid Session id from get_online_classes
     * @return array
     */
    public static function execute(int $sessionid): array {
        global $USER, $DB;
        $params = self::validate_parameters(self::execute_parameters(), ['sessionid' => $sessionid]);
        self::validate_context(\context_system::instance());

        $classid = online_classes::class_from_session_id((int) $params['sessionid']);
        if (online_classes::role_in_class((int) $USER->id, $classid, time()) === null) {
            throw new \moodle_exception('notinclass', 'local_meetinghouse_mobile');
        }
        $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid], 'id, courseid', MUST_EXIST);
        [$url, $changed] = online_classes::class_page($class);

        return ['url' => $url, 'changed' => $changed];
    }

    /**
     * Return structure for execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'url' => new external_value(PARAM_URL, 'Absolute URL on this site'),
            'changed' => new external_value(PARAM_INT, 'When the teacher last set it, 0 for never'),
        ]);
    }
}
