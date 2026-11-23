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
use local_meetinghouse_mobile\event\screen_capture_detected;
use local_meetinghouse_mobile\online_classes;

/**
 * local_meetinghouse_mobile_log_screen_capture: the app reports a screenshot or recording.
 *
 * It writes one line to the site log against the caller. Detection only: the
 * app decides nothing on the answer.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class log_screen_capture extends external_api {
    /**
     * Parameters for execute.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'kind' => new external_value(PARAM_ALPHA, 'screenshot or recording'),
            'url' => new external_value(PARAM_RAW, 'Page of this site on screen at the time, empty for none', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Log the caller's screenshot or recording.
     *
     * @param string $kind screenshot or recording
     * @param string $url Page of this site on screen at the time, empty for none
     * @return array
     */
    public static function execute(string $kind, string $url = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), ['kind' => $kind, 'url' => $url]);
        $context = \context_system::instance();
        self::validate_context($context);

        if (!in_array($params['kind'], ['screenshot', 'recording'], true)) {
            throw new \invalid_parameter_exception('kind must be screenshot or recording');
        }
        // The log keeps an address only when it is a page of this site, so the app cannot write free text into it.
        $page = $params['url'] === '' ? null : online_classes::site_url((string) $params['url']);
        screen_capture_detected::create([
            'context' => $context,
            'other' => ['kind' => $params['kind'], 'url' => $page ?? ''],
        ])->trigger();

        return ['ok' => true];
    }

    /**
     * Return structure for execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Always true'),
        ]);
    }
}
