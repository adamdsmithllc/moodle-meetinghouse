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
 * Current courses: every class being taught now, with its students and
 * teachers, and the actions staff take on a class, in one place.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

use block_meetinghouse_admin\local\current_courses;
use block_meetinghouse_admin\output\current_courses_page;
use local_meetinghouse_transcript\school_scope;

require_once(__DIR__ . '/../../config.php');

require_login();
$context = context_system::instance();
if (!current_courses::can_view()) {
    require_capability(current_courses::CAP_MOVE, $context);
}

$filters = [
    'cohort' => optional_param('cohort', 0, PARAM_INT),
    'course' => optional_param('course', 0, PARAM_INT),
    'teacher' => optional_param('teacher', 0, PARAM_INT),
    'ended' => optional_param('ended', 0, PARAM_BOOL),
];
$groupid = optional_param('group', 0, PARAM_INT);
$panel = optional_param('panel', 'students', PARAM_ALPHA);
$url = new moodle_url('/blocks/meetinghouse_admin/current_courses.php', array_filter($filters));

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('currentcourses', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('currentcourses', 'block_meetinghouse_admin'));

// Classes, shifts and schedules are the Teacher Hub's, which this block does not require.
$hashub = class_exists('\\local_meetinghouse_hub\\school_scope');
if (!$hashub || school_scope::is_empty()) {
    if (data_submitted()) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_school', 'local_meetinghouse_transcript'));
    }
    echo $OUTPUT->header();
    echo $OUTPUT->notification(
        $hashub ? school_scope::empty_notice() : get_string('cc_nohub', 'block_meetinghouse_admin'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

$courses = new current_courses();

$action = optional_param('action', '', PARAM_ALPHA);
if ($action !== '' && data_submitted()) {
    require_sesskey();
    $result = null;
    if ($action === 'move') {
        $result = $courses->move(
            $groupid,
            required_param('state', PARAM_ALPHANUM),
            optional_param_array('userids', [], PARAM_INT),
            optional_param('togroup', 0, PARAM_INT)
        );
    } else if ($action === 'promote') {
        $result = $courses->promote(
            $groupid,
            required_param('state', PARAM_ALPHANUM),
            optional_param_array('userids', [], PARAM_INT),
            (object) [
                'courseid' => optional_param('destcourse', 0, PARAM_INT),
                'groupid' => optional_param('destgroup', 0, PARAM_INT),
                'name' => optional_param('newgroupname', '', PARAM_TEXT),
                'sourceaction' => optional_param('sourceaction', '', PARAM_ALPHA),
            ]
        );
    } else if ($action === 'message') {
        $result = $courses->message(
            $groupid,
            required_param('token', PARAM_ALPHANUM),
            optional_param('subject', '', PARAM_TEXT),
            optional_param('body', '', PARAM_TEXT)
        );
    }
    if ($result) {
        $back = new moodle_url($url, ['group' => $groupid, 'panel' => $result->done ? 'students' : $action]);
        redirect($back, $result->message, null, $result->type);
    }
}

$page = new current_courses_page($courses, $url, $filters, $groupid, $panel);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('block_meetinghouse_admin/current_courses', $page->export_for_template($OUTPUT));
$PAGE->requires->js_call_amd('block_meetinghouse_admin/row_filter', 'init', ['mh-cc-search', '#mh-cc-table tr.mh-cc-class', '']);
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
if ($panel === 'promote') {
    $PAGE->requires->js_call_amd(
        'local_meetinghouse_transcript/group_picker',
        'init',
        ['mh-cc-destcourse', 'mh-cc-destgroup', true]
    );
}
if ($panel === 'email') {
    $PAGE->requires->js_call_amd('core/copy_to_clipboard');
}
echo $OUTPUT->footer();
