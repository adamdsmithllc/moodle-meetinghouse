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
 * Overdue attendance audit for one attendance activity.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:audit', $context);

// The audit is per class: on a register two classes share, a session one class took is still missing
// for the other. The page follows the same group choice as the register's other pages.
$resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
$groupid = \mod_mhattendance\api::resolve_group_selection($instance->id, $USER->id, $resolverequest);

$PAGE->set_url('/mod/mhattendance/audit.php', ['id' => $cm->id, 'groupid' => $groupid]);
$PAGE->set_title(get_string('audit_overdue', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('audit_overdue', 'mhattendance'));

$groupid = mhattendance_render_group_selector($instance->id, $PAGE->url, $groupid);

// One class, or every class the register serves; nobody's class has nothing to list.
$overdue = [];
if ($groupid >= 0) {
    $overdue = \mod_mhattendance\api::get_overdue_per_class($instance->id);
    if ($groupid > 0) {
        $overdue = array_values(array_filter($overdue, fn($e) => (int) $e->groupid === $groupid));
    }
}
$showclass = (bool) array_filter($overdue, fn($e) => (int) $e->groupid > 0);

if (empty($overdue)) {
    echo $OUTPUT->notification(get_string('no_overdue', 'mhattendance'), 'success');
} else {
    echo $OUTPUT->notification(
        get_string('overdue_count', 'mhattendance', count($overdue)),
        'warning'
    );

    $table = new html_table();
    $table->head = [
        get_string('date', 'mhattendance'),
        get_string('session_number', 'mhattendance'),
        get_string('time', 'mhattendance'),
        get_string('action', 'mhattendance'),
    ];
    if ($showclass) {
        array_splice($table->head, 1, 0, [get_string('group', 'mhattendance')]);
    }
    $table->attributes['class'] = 'table table-striped';

    foreach ($overdue as $entry) {
        $takeurl = new moodle_url('/mod/mhattendance/attendance.php', [
            'id' => $cm->id,
            'date' => $entry->sessdate,
            'session' => $entry->sessionnumber,
            'groupid' => $entry->groupid,
        ]);

        $row = [
            userdate($entry->sessdate, get_string('strftimedate', 'langconfig')),
            get_string('session_n', 'mhattendance', $entry->sessionnumber),
            get_string('session_range', 'mhattendance', ['start' => s($entry->starttime), 'end' => s($entry->endtime)]),
            html_writer::link(
                $takeurl,
                get_string('take_now', 'mhattendance'),
                ['class' => 'btn btn-sm btn-primary']
            ),
        ];
        if ($showclass) {
            array_splice($row, 1, 0, [s($entry->groupname)]);
        }
        $table->data[] = $row;
    }

    echo html_writer::table($table);
}

echo html_writer::tag('a', get_string('back_to_activity', 'mhattendance'), [
    'href' => new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id]),
    'class' => 'btn btn-secondary mt-3',
]);

echo $OUTPUT->footer();
