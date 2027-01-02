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
 * The button that reads the marks of the class from its quizzes and assignments again.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\gradebook;
use mod_mhgradebook\page;
use mod_mhgradebook\sync;

[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'sync');
$examid = optional_param('exam', 0, PARAM_INT);
if (!page::posted()) {
    redirect(page::url($gradebook, 'grid'));
}
if ($examid) {
    gradebook::require_exam($gradebook, $examid);
}
$changed = sync::gradebook($gradebook);
$back = optional_param('back', '', PARAM_ALPHA);
page::leave(
    page::url($gradebook, $examid && in_array($back, ['exam', 'setup'], true) ? $back : 'grid', ['exam' => $examid]),
    get_string($changed ? 'synced' : 'syncednothing', 'mhgradebook', $changed)
);
