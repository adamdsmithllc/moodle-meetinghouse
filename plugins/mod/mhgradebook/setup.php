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
 * The parts of an exam, their shares, and the quizzes and assignments that mark them.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\access;
use mod_mhgradebook\gradebook;
use mod_mhgradebook\output\setup_page;
use mod_mhgradebook\page;

$examid = required_param('exam', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'setup', ['exam' => $examid], 'setup');
$exam = gradebook::require_exam($gradebook, $examid);
if (!access::can_set_up($gradebook)) {
    throw new moodle_exception('err_noaccess', 'mhgradebook');
}

$lines = null;
$error = '';
if (page::posted()) {
    $links = optional_param('links', 0, PARAM_BOOL);
    $lines = $links ? null : setup_page::posted_parts();
    try {
        $links ? setup_page::save_links($examid) : setup_page::save_parts($examid, $lines);
        page::leave($PAGE->url, get_string($links ? 'linkssaved' : 'partssaved', 'mhgradebook'));
    } catch (moodle_exception $e) {
        $error = $e->getMessage();
    }
}

$context = setup_page::context($gradebook, $exam, $lines, optional_param('propose', false, PARAM_BOOL));
$PAGE->requires->js_call_amd('mod_mhgradebook/shares', 'init');
echo $OUTPUT->header();
if ($error !== '') {
    echo $OUTPUT->notification($error, \core\output\notification::NOTIFY_ERROR);
}
echo $OUTPUT->render_from_template('mod_mhgradebook/setup_page', $context);
echo $OUTPUT->footer();
