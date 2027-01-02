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
 * Tells the transcript course of a program that one of its classes has changed.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Tells the transcript course of a program that one of its classes has changed.
 *
 * Moodle has an event for a place in a group and none for a class or a schedule
 * row, so the pages that write those say so here. The hub runs without the
 * transcript plugin, which owns the course.
 */
class transcript_link {
    /**
     * A class was made, changed, ended or deleted, or its teachers were.
     *
     * @param int $groupid the class group
     */
    public static function class_changed(int $groupid): void {
        if (class_exists('\\local_meetinghouse_transcript\\transcript_course_builder')) {
            \local_meetinghouse_transcript\transcript_course_builder::class_changed($groupid);
        }
    }

    /**
     * Whether a course is the transcript course of a program. Its groups stand for classes that study
     * elsewhere, so none is made there.
     *
     * @param int $courseid
     * @return bool
     */
    public static function is_transcript_course(int $courseid): bool {
        static $known = [];
        return $known[$courseid] ??= class_exists('\\local_meetinghouse_transcript\\transcript_course')
            && \local_meetinghouse_transcript\transcript_course::cohorts_for_courses([$courseid]);
    }
}
