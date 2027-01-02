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
 * What was done to the results of the class, newest first.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\gradebook;
use mod_mhgradebook\output\history_page;
use mod_mhgradebook\page;

$userid = optional_param('user', 0, PARAM_INT);
$examid = optional_param('exam', 0, PARAM_INT);
$number = optional_param('page', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'history', ['user' => $userid, 'exam' => $examid], 'history');
if ($examid) {
    gradebook::require_exam($gradebook, $examid);
}
$context = history_page::context($gradebook, $userid, $examid, max(0, $number));
if ($userid && !isset(gradebook::roster($gradebook)[$userid])) {
    throw new moodle_exception('err_noaccess', 'mhgradebook');
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_mhgradebook/history_page', $context);
echo $OUTPUT->paging_bar($context['count'], $number, history_page::PER_PAGE, $PAGE->url);
echo $OUTPUT->footer();
