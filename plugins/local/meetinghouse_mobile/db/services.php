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
 * Web service functions for the Meetinghouse Android app.
 *
 * Every function joins the official mobile service, because only that
 * service's token can mint the autologin key the app opens H5P and course
 * pages with. No capability is listed: each function scopes its answer to
 * the caller the way the matching web page does.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_meetinghouse_mobile_get_dashboards' => [
        'classname'     => 'local_meetinghouse_mobile\external\get_dashboards',
        'methodname'    => 'execute',
        'description'   => 'The Meetinghouse dashboards this user sees, as data.',
        'type'          => 'read',
        'loginrequired' => true,
        'services'      => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'local_meetinghouse_mobile_get_online_classes' => [
        'classname'     => 'local_meetinghouse_mobile\external\get_online_classes',
        'methodname'    => 'execute',
        'description'   => 'This user\'s online class sessions from yesterday through the next 7 days.',
        'type'          => 'read',
        'loginrequired' => true,
        'services'      => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'local_meetinghouse_mobile_set_class_page' => [
        'classname'     => 'local_meetinghouse_mobile\external\set_class_page',
        'methodname'    => 'execute',
        'description'   => 'A teacher sets the page on this site that the class follows.',
        'type'          => 'write',
        'loginrequired' => true,
        'services'      => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'local_meetinghouse_mobile_get_class_page' => [
        'classname'     => 'local_meetinghouse_mobile\external\get_class_page',
        'methodname'    => 'execute',
        'description'   => 'The page the class follows now, for a teacher or student of the class.',
        'type'          => 'read',
        'loginrequired' => true,
        'services'      => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'local_meetinghouse_mobile_log_screen_capture' => [
        'classname'     => 'local_meetinghouse_mobile\external\log_screen_capture',
        'methodname'    => 'execute',
        'description'   => 'The app reports that this user took a screenshot or was recording the screen.',
        'type'          => 'write',
        'loginrequired' => true,
        'services'      => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
];
