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
 * local_meetinghouse_mobile_set_class_page: a teacher sends the class to a page on this site.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class set_class_page extends external_api {
    /**
     * Parameters for execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'Session id from get_online_classes'),
            'url' => new external_value(PARAM_RAW, 'Absolute URL of a page on this site'),
        ]);
    }

    /**
     * Send the caller's class to a page on this site.
     *
     * @param int $sessionid Session id from get_online_classes
     * @param string $url Absolute URL of a page on this site
     * @return array
     */
    public static function execute(int $sessionid, string $url): array {
        global $USER;
        $params = self::validate_parameters(self::execute_parameters(), ['sessionid' => $sessionid, 'url' => $url]);
        self::validate_context(\context_system::instance());

        $now = time();
        $classid = online_classes::class_from_session_id((int) $params['sessionid']);
        // A student, a stranger and a class id from another school all get the same answer.
        if (online_classes::role_in_class((int) $USER->id, $classid, $now) !== 'teacher') {
            throw new \moodle_exception('notclassteacher', 'local_meetinghouse_mobile');
        }
        $clean = online_classes::site_url((string) $params['url']);
        if ($clean === null) {
            throw new \moodle_exception('notsiteurl', 'local_meetinghouse_mobile');
        }
        online_classes::set_class_page($classid, $clean, (int) $USER->id, $now);

        return ['ok' => true];
    }

    /**
     * Return structure for execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Stored'),
        ]);
    }
}
