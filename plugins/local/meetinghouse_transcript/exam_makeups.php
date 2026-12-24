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
 * Makeup exams: the list, and calling one off.
 *
 * Staff who may schedule them see those of their classes; an invigilator
 * sees the ones they invigilate; a student sees their own.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_schedule_engine;

require_login(null, false);

$window = optional_param('window', 'upcoming', PARAM_ALPHA);
$cancelid = optional_param('cancel', 0, PARAM_INT);
if (!in_array($window, ['upcoming', 'past', 'all'], true)) {
    $window = 'upcoming';
}

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_makeups.php');
$editurl = new moodle_url('/local/meetinghouse_transcript/exam_makeup_edit.php');
$PAGE->set_url($baseurl, $window !== 'upcoming' ? ['window' => $window] : []);
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('makeups', $component));
$PAGE->set_heading(get_string('makeups', $component));
$PAGE->set_pagelayout('admin');

if (!exam_makeup_manager::can_open()) {
    throw new moodle_exception('makeup_nothing', $component, new moodle_url('/my/'));
}
$classes = exam_makeup_manager::classes_for();

if ($cancelid && data_submitted()) {
    require_sesskey();
    $row = $DB->get_record(exam_makeup_manager::TABLE, ['id' => $cancelid]);
    if (!$row || !exam_makeup_manager::can_change($row, $classes)) {
        throw new moodle_exception('makeup_err_notyours', $component, $baseurl);
    }
    try {
        exam_makeup_manager::cancel($row);
        $message = get_string('makeup_msg_cancelled', $component);
        $type = \core\output\notification::NOTIFY_SUCCESS;
    } catch (moodle_exception $e) {
        $message = $e->getMessage();
        $type = \core\output\notification::NOTIFY_ERROR;
    }
    redirect($baseurl, $message, null, $type);
}

$tz = core_date::get_server_timezone();
$rows = [];
foreach (exam_makeup_manager::rows($classes, $window) as $row) {
    $computer = $row->mode === exam_schedule_engine::MODE_COMPUTER;
    $taken = $row->status !== exam_makeup_manager::CANCELLED && exam_makeup_manager::is_taken($row);
    $over = exam_makeup_manager::window($row)[1] <= time();
    if ($row->status === exam_makeup_manager::CANCELLED) {
        $state = 'cancelled';
    } else if ($taken) {
        $state = 'taken';
    } else {
        // Nothing here knows whether a paper or oral makeup was attended.
        $state = $over ? ($computer ? 'missed' : 'over') : 'scheduled';
    }
    $open = $state === 'scheduled' && exam_makeup_manager::can_change($row, $classes);
    // The quiz's page is for the student and for staff in its course; its
    // name is all an invigilator from outside the course needs.
    $cm = $computer ? get_coursemodule_from_id('quiz', (int)$row->cmid) : null;
    $student = (object)[];
    $staff = (object)[];
    foreach (\core_user\fields::get_name_fields() as $field) {
        $student->$field = $row->{'student' . $field};
        $staff->$field = $row->{'staff' . $field};
    }
    $rows[] = [
        'id' => (int)$row->id,
        'date' => userdate((int)$row->sittingdate, get_string('strftimedaydate', 'langconfig'), $tz),
        'time' => exam_makeup_manager::clock((int)$row->starttime),
        'length' => get_string('sched_minutes', $component, (int)$row->duration),
        'student' => fullname($student),
        'class' => format_string($row->groupname),
        'exam' => exam_makeup_manager::paper_label($row->examname, $row->part, $row->component),
        'mode' => get_string('sched_mode_' . $row->mode, $component),
        'quiz' => $cm ? format_string($cm->name) : '',
        'quizurl' => $cm && has_capability('mod/quiz:view', context_module::instance((int)$cm->id))
            ? (new moodle_url('/mod/quiz/view.php', ['id' => (int)$cm->id]))->out(false) : '',
        'place' => exam_makeup_manager::place($row),
        'invigilator' => $row->invigilatorid ? fullname($staff) : '',
        'notes' => (string)$row->notes,
        'state' => get_string('makeup_state_' . $state, $component),
        'statetone' => ['scheduled' => 'primary', 'taken' => 'success', 'missed' => 'warning'][$state] ?? 'secondary',
        'editurl' => $open ? (new moodle_url($editurl, ['id' => (int)$row->id]))->out(false) : '',
        'cancelconfirm' => get_string('makeup_cancel_confirm', $component, (object)[
            'student' => fullname($student),
            'exam' => exam_makeup_manager::paper_label($row->examname, $row->part, $row->component),
        ]),
    ];
}

$tabs = [];
foreach (['upcoming', 'past', 'all'] as $option) {
    $tabs[] = [
        'label' => get_string('sched_window_' . $option, $component),
        'url' => (new moodle_url($baseurl, ['window' => $option]))->out(false),
        'active' => $option === $window,
    ];
}

echo $OUTPUT->header();
if (!$classes && has_capability(exam_makeup_manager::CAPABILITY, context_system::instance())) {
    echo $OUTPUT->notification(get_string('makeup_noclasses', $component), 'info');
}
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/exam_makeups', [
    'canschedule' => (bool)$classes,
    'newurl' => $editurl->out(false),
    'actionurl' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'tabs' => $tabs,
    'rows' => $rows,
    'hasrows' => (bool)$rows,
]);
echo $OUTPUT->footer();
