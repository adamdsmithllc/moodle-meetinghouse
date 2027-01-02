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
 * Events the Exam gradebook listens to.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\\core\\event\\user_graded',
        'callback'  => '\\mod_mhgradebook\\observer::user_graded',
        // Outside the transaction that saved the grade: a failure here must never undo it.
        'internal'  => false,
    ],
    [
        'eventname' => '\\core\\event\\course_module_deleted',
        'callback'  => '\\mod_mhgradebook\\observer::course_module_deleted',
    ],
    [
        'eventname' => '\\core\\event\\course_deleted',
        'callback'  => '\\mod_mhgradebook\\observer::course_deleted',
    ],
    [
        'eventname' => '\\core\\event\\group_deleted',
        'callback'  => '\\mod_mhgradebook\\observer::group_deleted',
    ],
    [
        'eventname' => '\\core\\event\\cohort_deleted',
        'callback'  => '\\mod_mhgradebook\\observer::cohort_deleted',
    ],
];
