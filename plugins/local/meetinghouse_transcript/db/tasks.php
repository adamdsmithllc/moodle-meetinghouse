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
 * Scheduled tasks for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => 'local_meetinghouse_transcript\task\check_completion',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '5',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        // Friday 07:00: the digest closes the teaching week (Adam, 2026-11-07).
        'classname' => 'local_meetinghouse_transcript\task\send_weekly_digest',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '7',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '5',
    ],
    [
        // Refresh exam review aggregates and LLM commentary.
        // Runs Saturday 02:00 - exams typically run Wed/Thu, results
        // visible for weekend admin peek before review sessions next
        // week.
        'classname' => 'local_meetinghouse_transcript\task\refresh_exam_review',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '2',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '6',
    ],
    [
        // Closes finished makeup exams at night, when nobody is writing on
        // the quizzes whose settings it puts back.
        'classname' => 'local_meetinghouse_transcript\task\close_makeups',
        'blocking' => 0,
        'minute' => '20',
        'hour' => '1',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        // Hourly, because a new exam schedule makes exam papers without saving the quiz map.
        'classname' => 'local_meetinghouse_transcript\task\lock_exam_previews',
        'blocking' => 0,
        'minute' => '35',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
    [
        // After midnight, when a schedule row or a day of cover that ended yesterday has lapsed.
        'classname' => 'local_meetinghouse_transcript\task\repair_transcript_courses',
        'blocking' => 0,
        'minute' => '40',
        'hour' => '0',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
