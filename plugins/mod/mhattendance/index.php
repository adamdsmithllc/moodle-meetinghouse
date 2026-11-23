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
 * Lists every mod_mhattendance activity in a course.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT); // Course ID.
$course = get_course($id);
require_login($course);

$PAGE->set_url('/mod/mhattendance/index.php', ['id' => $id]);
$PAGE->set_title(get_string('modulenameplural', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('modulenameplural', 'mhattendance'));

$instances = get_all_instances_in_course('mhattendance', $course);

if (empty($instances)) {
    echo $OUTPUT->notification(get_string('no_instances', 'mhattendance'), 'info');
    echo $OUTPUT->footer();
    die();
}

$table = new html_table();
$table->head = [
    get_string('name'),
    get_string('sessions_per_day', 'mhattendance'),
    get_string('startdate', 'mhattendance'),
    get_string('enddate', 'mhattendance'),
];
$table->attributes['class'] = 'table table-striped';

foreach ($instances as $inst) {
    $link = html_writer::link(
        new moodle_url('/mod/mhattendance/view.php', ['id' => $inst->coursemodule]),
        format_string($inst->name)
    );
    $table->data[] = [
        $link,
        $inst->sessions_per_day,
        userdate($inst->startdate, get_string('strftimedate', 'langconfig')),
        userdate($inst->enddate, get_string('strftimedate', 'langconfig')),
    ];
}

echo html_writer::table($table);
echo $OUTPUT->footer();
