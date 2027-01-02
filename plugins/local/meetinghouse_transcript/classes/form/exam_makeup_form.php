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
 * The form that schedules or changes a makeup exam.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

use local_meetinghouse_transcript\exam_integrity;
use local_meetinghouse_transcript\exam_makeup_manager;
use local_meetinghouse_transcript\exam_schedule_engine;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

/**
 * Who sits the makeup, when, how and where.
 *
 * Custom data: paper (from exam_makeup_manager::papers()), row (the makeup
 * being changed, or null), studentname (of that makeup), students (from
 * exam_makeup_manager::students()), quizname (the paper's own quiz, empty
 * when it has none), quizzes, rooms and staff (each id => name).
 */
class exam_makeup_form extends \moodleform {
    /**
     * Build the form.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = $this->_customdata;
        $paper = $c['paper'];
        $str = static fn(string $key, $a = null): string => get_string($key, 'local_meetinghouse_transcript', $a);

        $mform->addElement('hidden', 'paper', $paper->key);
        $mform->setType('paper', PARAM_ALPHANUMEXT);
        $mform->addElement('hidden', 'id', $c['row'] ? (int)$c['row']->id : 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement(
            'static',
            'papername',
            $str('sched_col_exam'),
            exam_makeup_manager::paper_label($paper->examname, $paper->part, $paper->component)
        );
        $mform->addElement('static', 'classname', $str('sched_col_group'), format_string($paper->groupname));

        if ($c['row']) {
            $mform->addElement('static', 'studentname', $str('makeup_student'), s($c['studentname']));
        } else {
            $boxes = [];
            foreach ($c['students'] as $userid => $student) {
                $detail = [];
                if ($c['quizname'] !== '') {
                    $detail[] = $student->attempts
                        ? $str('makeup_attempts', $student->attempts) : $str('makeup_noattempt');
                }
                if ($student->grade) {
                    $detail[] = $str('makeup_score', exam_integrity::score_html($student->grade));
                }
                $label = s(fullname($student)) . ($detail ? ' (' . implode(', ', $detail) . ')' : '');
                $boxes[] = $mform->createElement('advcheckbox', $userid, '', $label);
            }
            $mform->addGroup($boxes, 'students', $str('makeup_students'), \html_writer::div('', 'w-100'));
            $mform->addRule('students', null, 'required');
        }

        $mform->addElement('date_time_selector', 'start', $str('makeup_start'), [
            'timezone' => \core_date::get_server_timezone(),
            'step' => 5,
        ]);
        $mform->addElement('text', 'duration', $str('makeup_duration'), ['size' => 4]);
        $mform->setType('duration', PARAM_INT);

        $delivery = [];
        if ($c['quizname'] !== '') {
            $delivery['same'] = $str('makeup_same', $c['quizname']);
        }
        if ($c['quizzes']) {
            $delivery['other'] = $str('makeup_other');
        }
        foreach ([exam_schedule_engine::MODE_PAPER, exam_schedule_engine::MODE_ORAL] as $mode) {
            $delivery[$mode] = $str('makeup_on' . $mode);
        }
        $mform->addElement('select', 'delivery', $str('makeup_delivery'), $delivery);
        $mform->addHelpButton('delivery', 'makeup_delivery', 'local_meetinghouse_transcript');
        if ($c['quizzes']) {
            $mform->addElement(
                'select',
                'othercmid',
                $str('makeup_otherquiz'),
                [0 => get_string('choosedots')] + $c['quizzes']
            );
            $mform->hideIf('othercmid', 'delivery', 'neq', 'other');
        }

        $mform->addElement(
            'select',
            'roomid',
            $str('sched_col_location'),
            [0 => $str('sched_room_none')] + $c['rooms']
        );
        $mform->addElement('text', 'roomname', $str('sched_room_other'), ['size' => 40, 'maxlength' => 100]);
        $mform->setType('roomname', PARAM_TEXT);
        $mform->addElement(
            'autocomplete',
            'invigilatorid',
            $str('makeup_invigilator'),
            [0 => $str('makeup_noinvigilator')] + $c['staff']
        );
        $mform->addElement('textarea', 'notes', $str('makeup_notes'), ['rows' => 3, 'cols' => 50]);
        $mform->setType('notes', PARAM_TEXT);

        $this->add_action_buttons(true, $str($c['row'] ? 'makeup_save' : 'makeup_schedule'));
    }

    /**
     * Check what the page can answer without touching the quiz.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        if (!$this->_customdata['row'] && !array_filter($data['students'] ?? [])) {
            $errors['students'] = get_string('makeup_err_nostudent', 'local_meetinghouse_transcript');
        }
        if ($data['duration'] < 1 || $data['duration'] > exam_makeup_manager::MAX_DURATION) {
            $errors['duration'] = get_string(
                'makeup_err_duration',
                'local_meetinghouse_transcript',
                exam_makeup_manager::MAX_DURATION
            );
        }
        if ($data['delivery'] === 'other' && empty($data['othercmid'])) {
            $errors['othercmid'] = get_string('makeup_err_pickquiz', 'local_meetinghouse_transcript');
        }
        return $errors;
    }
}
