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
use local_meetinghouse_mobile\dashboards;
use local_meetinghouse_mobile\online_classes;

/**
 * local_meetinghouse_mobile_get_dashboards: the dashboard blocks as data.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class get_dashboards extends external_api {
    /**
     * Parameters for execute: none.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * The caller's dashboard blocks and the features the site offers.
     *
     * @return array
     */
    public static function execute(): array {
        self::validate_parameters(self::execute_parameters(), []);
        self::validate_context(\context_system::instance());

        return [
            'dashboards' => dashboards::for_current_user(),
            'features' => ['onlineclasses' => online_classes::enabled()],
        ];
    }

    /**
     * Return structure for execute.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dashboards' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_ALPHA, 'student, teacher, leadteacher, coordinator or admin'),
                'title' => new external_value(PARAM_TEXT, 'Block title'),
                'sections' => new external_multiple_structure(new external_single_structure([
                    'heading' => new external_value(PARAM_TEXT, 'Section heading'),
                    'items' => new external_multiple_structure(new external_single_structure([
                        'type' => new external_value(PARAM_ALPHA, 'stat, row, link or notice'),
                        'label' => new external_value(PARAM_TEXT, 'Label'),
                        'value' => new external_value(PARAM_TEXT, 'Value, may be empty'),
                        'detail' => new external_value(PARAM_TEXT, 'Detail line, may be empty'),
                        'url' => new external_value(PARAM_URL, 'Absolute URL on this site, may be empty'),
                        'icon' => new external_value(PARAM_ALPHA, 'Icon key'),
                        'tone' => new external_value(PARAM_ALPHA, 'Empty, good, warn or bad'),
                    ])),
                ])),
            ])),
            'features' => new external_single_structure([
                'onlineclasses' => new external_value(PARAM_BOOL, 'A meeting server is set'),
            ]),
        ]);
    }
}
