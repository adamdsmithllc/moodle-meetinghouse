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
 * The whole class on every exam, with each exam's parts on demand, and the same as a file.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\access;
use mod_mhgradebook\gradebook;
use mod_mhgradebook\output\class_page;
use mod_mhgradebook\page;

$open = optional_param('open', '', PARAM_SEQUENCE);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'grid', ['open' => $open]);
require_capability('mod/mhgradebook:viewgrades', $gradebook->context);

// Staff who do not see this class are told why, in words: it is their start page here.
$notice = access::notice($gradebook) !== '';
if (!$notice && optional_param('download', '', PARAM_ALPHA) === 'csv') {
    class_page::send_csv($gradebook, gradebook::grid($gradebook));
}
$context = $notice ? ['notices' => class_page::notices($gradebook, null)]
    : class_page::context($gradebook, gradebook::grid($gradebook), array_map('intval', array_filter(explode(',', $open))));

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_mhgradebook/class_page', $context);
echo $OUTPUT->footer();
