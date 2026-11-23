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
 * Lists every mod_mhcat activity in a course.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$course = get_course($id);
require_login($course);

$PAGE->set_url('/mod/mhcat/index.php', ['id' => $id]);
$PAGE->set_title(get_string('modulenameplural', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mhcat'));

$catquizzes = get_all_instances_in_course('mhcat', $course);
if (empty($catquizzes)) {
    notice(
        get_string('thereareno', 'moodle', get_string('modulenameplural', 'mhcat')),
        new moodle_url('/course/view.php', ['id' => $course->id])
    );
}

$table = new html_table();
$table->head = [get_string('col_name', 'mhcat'), get_string('index_items', 'mhcat')];
$table->attributes['class'] = 'generaltable';

foreach ($catquizzes as $cq) {
    $link = html_writer::link(
        new moodle_url('/mod/mhcat/view.php', ['id' => $cq->coursemodule]),
        format_string($cq->name)
    );
    $table->data[] = [$link, (int) $cq->minitems . '-' . (int) $cq->maxitems];
}

echo html_writer::table($table);
echo $OUTPUT->footer();
