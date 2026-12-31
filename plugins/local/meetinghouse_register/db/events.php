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
 * Core deletions this plugin's link rows point at.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\\core\\event\\cohort_deleted',
        'callback'  => '\\local_meetinghouse_register\\observer::cohort_deleted',
    ],
    [
        'eventname' => '\\core\\event\\course_deleted',
        'callback'  => '\\local_meetinghouse_register\\observer::course_deleted',
    ],
    [
        'eventname' => '\\core\\event\\user_loggedin',
        'callback'  => '\\local_meetinghouse_register\\observer::user_loggedin',
    ],
];
