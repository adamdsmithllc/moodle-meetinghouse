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
 * One exam for the class, where its marks are typed.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\gradebook;
use mod_mhgradebook\output\exam_page;
use mod_mhgradebook\page;

$examid = required_param('exam', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'exam', ['exam' => $examid], 'exam');
$exam = gradebook::require_exam($gradebook, $examid);

$result = null;
if (page::posted()) {
    $result = exam_page::save($gradebook, $examid);
    if (!$result->errors) {
        page::leave($PAGE->url, get_string($result->saved ? 'saved' : 'savednothing', 'mhgradebook', $result->saved));
    }
}

$context = exam_page::context($gradebook, gradebook::grid($gradebook, $examid), $exam, $result);
if ($context['fields']) {
    $PAGE->requires->js_call_amd('mod_mhgradebook/marks', 'init');
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_mhgradebook/exam_page', $context);
echo $OUTPUT->footer();
