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
 * Schedule a makeup exam, or change one.
 *
 * Two steps for a new one: the paper, then who sits it, when and how. The
 * second step takes several students, for a session that gathers everyone
 * who missed a paper; each gets a makeup of their own.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\form\exam_makeup_form;

require_login(null, false);

$id = optional_param('id', 0, PARAM_INT);
$key = optional_param('paper', '', PARAM_ALPHANUMEXT);

$component = 'local_meetinghouse_transcript';
$listurl = new moodle_url('/local/meetinghouse_transcript/exam_makeups.php');
$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_makeup_edit.php');
$title = get_string($id ? 'makeup_edit' : 'makeup_new', $component);
$PAGE->set_url($baseurl, array_filter(['id' => $id, 'paper' => $key]));
$PAGE->set_context(context_system::instance());
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->set_pagelayout('admin');
$PAGE->navbar->add(get_string('makeups', $component), $listurl);
$PAGE->navbar->add($title);

$classes = exam_makeup_manager::classes_for();
if (!$classes) {
    throw new moodle_exception('makeup_noclasses', $component, new moodle_url('/my/'));
}
$papers = exam_makeup_manager::papers($classes);

$row = null;
if ($id) {
    $row = $DB->get_record(exam_makeup_manager::TABLE, ['id' => $id]);
    if (!$row || !exam_makeup_manager::can_change($row, $classes)) {
        throw new moodle_exception('makeup_err_notyours', $component, $listurl);
    }
    $key = exam_makeup_manager::paper_key($row);
    if (!isset($papers[$key])) {
        // The schedule no longer has this sitting. The makeup still names
        // its exam and class, which is all a change needs.
        foreach ($papers as $paper) {
            if ((int)$paper->examid === (int)$row->examid && (int)$paper->groupid === (int)$row->groupid) {
                $papers[$key] = clone $paper;
                foreach (['part', 'component', 'mode', 'duration', 'cmid'] as $field) {
                    $papers[$key]->$field = $row->$field;
                }
                break;
            }
        }
    }
}

if ($key === '' || !isset($papers[$key])) {
    $byclass = [];
    foreach ($papers as $paper) {
        $class = format_string($paper->groupname) . ' (' . format_string($paper->cohortname) . ')';
        $byclass[$class][$paper->key] = exam_makeup_manager::paper_label($paper->examname, $paper->part, $paper->component)
            . ($paper->sittingdate ? ' - ' . userdate(
                (int)$paper->sittingdate,
                get_string('strftimedateshort'),
                core_date::get_server_timezone()
            ) : '');
    }
    $options = [];
    foreach ($byclass as $class => $choices) {
        $options[] = [$class => $choices];
    }
    echo $OUTPUT->header();
    if (!$options) {
        echo $OUTPUT->notification(get_string('makeup_nopapers', $component), 'info');
    } else {
        $select = new single_select($baseurl, 'paper', $options, '', ['' => get_string('choosedots')]);
        $select->set_label(get_string('makeup_pickpaper', $component));
        echo $OUTPUT->render($select);
    }
    echo $OUTPUT->footer();
    die();
}

$paper = $papers[$key];
$students = $row ? [] : exam_makeup_manager::students($paper);
$cm = $paper->cmid ? get_coursemodule_from_id('quiz', (int)$paper->cmid) : null;
$staff = exam_schedule_engine::pickable_staff(!is_siteadmin());
// The class's own teachers are offered even where no roster names them, and
// someone already on the makeup stays on its list.
$staffids = exam_schedule_engine::group_teachers((int)$paper->groupid, time());
if ($row && $row->invigilatorid) {
    $staffids[] = (int)$row->invigilatorid;
}
$staff += \core\user::get_users_by_id(array_diff($staffids, array_keys($staff)));
$rooms = exam_schedule_engine::pickable_rooms();
if ($row && $row->roomid) {
    $rooms += array_intersect_key(exam_schedule_engine::rooms(), [(int)$row->roomid => true]);
}

$form = new exam_makeup_form($baseurl->out(false), [
    'paper' => $paper,
    'row' => $row,
    'studentname' => $row ? fullname(core_user::get_user((int)$row->userid, '*', MUST_EXIST)) : '',
    'students' => $students,
    'quizname' => $cm ? format_string($cm->name) : '',
    'quizzes' => exam_makeup_manager::quizzes($paper),
    'rooms' => array_map([exam_schedule_engine::class, 'room_label'], $rooms),
    'staff' => array_map('fullname', $staff),
]);

if ($form->is_cancelled()) {
    redirect($listurl);
}

$refused = [];
if ($data = $form->get_data()) {
    $settings = (object)[
        'mode' => in_array($data->delivery, ['same', 'other'], true) ? exam_schedule_engine::MODE_COMPUTER : $data->delivery,
        'cmid' => ['same' => (int)$paper->cmid, 'other' => (int)($data->othercmid ?? 0)][$data->delivery] ?? 0,
        'start' => (int)$data->start,
        'duration' => (int)$data->duration,
        'roomid' => (int)($data->roomid ?? 0),
        'roomname' => $data->roomname,
        'invigilatorid' => (int)($data->invigilatorid ?? 0),
        'notes' => $data->notes,
    ];
    $userids = $row ? [(int)$row->userid] : array_keys(array_filter($data->students));
    // Read before saving: the makeup about to be given is not an attempt used.
    $cautions = exam_makeup_manager::cautions($paper, $settings->cmid, $userids);
    $saved = [];
    foreach ($userids as $userid) {
        try {
            $makeup = exam_makeup_manager::save($paper, (int)$userid, $settings, $row);
            $saved[] = $makeup;
        } catch (moodle_exception $e) {
            $name = $row ? '' : fullname($students[$userid]) . ': ';
            $refused[] = $name . $e->getMessage();
        }
    }
    if ($saved) {
        $message = get_string($row ? 'makeup_msg_changed' : 'makeup_msg_scheduled', $component, count($saved));
        if ($settings->mode === exam_schedule_engine::MODE_COMPUTER) {
            [$open, $close] = exam_makeup_manager::window(end($saved));
            $message .= ' ' . get_string('makeup_msg_window', $component, (object)[
                'open' => userdate($open, get_string('strftimedaydatetime', 'langconfig'), core_date::get_server_timezone()),
                'close' => userdate($close, get_string('strftimedaydatetime', 'langconfig'), core_date::get_server_timezone()),
            ]);
        }
        \core\notification::success($message);
        foreach ($cautions as $caution) {
            \core\notification::warning($caution);
        }
        foreach ($refused as $line) {
            \core\notification::error(s($line));
        }
        redirect($listurl);
    }
} else if (!$form->is_submitted()) {
    if ($row) {
        $form->set_data([
            'start' => exam_quiz_manager::scheduled_start($row),
            'duration' => (int)$row->duration,
            'delivery' => $row->mode !== exam_schedule_engine::MODE_COMPUTER ? $row->mode
                : ((int)$row->cmid === (int)$paper->cmid ? 'same' : 'other'),
            'othercmid' => (int)$row->cmid,
            'roomid' => (int)$row->roomid,
            'roomname' => (string)$row->roomname,
            'invigilatorid' => (int)$row->invigilatorid,
            'notes' => (string)$row->notes,
        ]);
    } else {
        // The next full hour is a start nobody has to clear first.
        $form->set_data([
            'start' => (int)(ceil(time() / HOURSECS) * HOURSECS),
            'duration' => (int)$paper->duration ?: 60,
            'delivery' => $cm ? 'same' : ($paper->mode === exam_schedule_engine::MODE_ORAL ? 'oral' : 'paper'),
            'invigilatorid' => isset($staff[$USER->id]) ? (int)$USER->id : 0,
        ]);
    }
}

echo $OUTPUT->header();
foreach ($refused as $line) {
    echo $OUTPUT->notification(s($line), 'error');
}
if (!$row && !$students) {
    echo $OUTPUT->notification(get_string('makeup_nostudents', $component), 'info');
    echo $OUTPUT->continue_button($baseurl);
} else {
    $form->display();
}
echo $OUTPUT->footer();
