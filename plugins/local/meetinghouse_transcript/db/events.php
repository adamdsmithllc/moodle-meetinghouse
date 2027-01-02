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
 * Core deletions that this plugin's rows point at, and changes a transcript course follows.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\\core\\event\\group_deleted',
        'callback'  => '\\local_meetinghouse_transcript\\observer::group_deleted',
    ],
    [
        'eventname' => '\\core\\event\\cohort_deleted',
        'callback'  => '\\local_meetinghouse_transcript\\observer::cohort_deleted',
    ],
    [
        'eventname' => '\\core\\event\\course_deleted',
        'callback'  => '\\local_meetinghouse_transcript\\observer::course_deleted',
    ],
    [
        'eventname' => '\\core\\event\\group_member_added',
        'callback'  => '\\local_meetinghouse_transcript\\observer::group_member_added',
    ],
    [
        'eventname' => '\\core\\event\\group_member_removed',
        'callback'  => '\\local_meetinghouse_transcript\\observer::group_member_removed',
    ],
    [
        'eventname' => '\\core\\event\\user_enrolment_created',
        'callback'  => '\\local_meetinghouse_transcript\\observer::user_enrolment_created',
    ],
    [
        'eventname' => '\\core\\event\\user_enrolment_updated',
        'callback'  => '\\local_meetinghouse_transcript\\observer::user_enrolment_updated',
    ],
    [
        'eventname' => '\\core\\event\\role_assigned',
        'callback'  => '\\local_meetinghouse_transcript\\observer::role_changed',
    ],
    [
        'eventname' => '\\core\\event\\role_unassigned',
        'callback'  => '\\local_meetinghouse_transcript\\observer::role_changed',
    ],
];
