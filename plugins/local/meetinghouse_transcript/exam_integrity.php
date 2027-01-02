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
 * Academic integrity flags on exam scores.
 *
 * With an exam and a student: flag that score, add evidence, or lift the flag.
 * Without: every flag in force and every flag lifted, for the viewer's school.
 * The score earned stays on the record and counts as zero while the flag stands.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_integrity;
use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:flagintegrity', $syscontext);

$examid = optional_param('examid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);

$component = 'local_meetinghouse_transcript';
$PAGE->set_url(exam_integrity::url($examid, $userid));
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('es_int_title', $component));
$PAGE->set_heading(get_string('es_int_title', $component));
$PAGE->set_pagelayout('admin');

if (!$examid) {
    echo $OUTPUT->header();
    if (school_scope::is_empty()) {
        echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
        echo $OUTPUT->footer();
        exit;
    }
    $line = fn(stdClass $row, string $finding, int $time): array => [
        'student' => exam_integrity::name($row, 'u_'),
        'program' => format_string($row->cohortname),
        'exam' => format_string(trim($row->level . ' ' . $row->examname)),
        'score' => format_float((float) $row->score, 2, true, true),
        'max' => format_float((float) $row->maxscore, 2, true, true),
        'finding' => $finding,
        'by' => exam_integrity::name($row, 'b_'),
        'when' => $time ? userdate($time, get_string('strftimedatetimeshort', 'langconfig')) : '',
        'url' => exam_integrity::url((int) $row->examid, (int) $row->userid)->out(false),
    ];
    $inforce = array_map(
        fn($row) => $line($row, (string) $row->flagnote, (int) $row->timeflagged) + ['files' => $row->files ?: '-'],
        exam_integrity::in_force()
    );
    $lifted = array_map(
        fn($row) => $line($row, $row->finding, (int) $row->timechanged) + ['why' => (string) $row->note],
        exam_integrity::lifted()
    );
    if (count($inforce) + count($lifted) > 10) {
        $PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
    }
    echo $OUTPUT->render_from_template($component . '/exam_integrity', [
        'inforce' => $inforce,
        'hasinforce' => (bool) $inforce,
        'lifted' => $lifted,
        'haslifted' => (bool) $lifted,
        'filter' => count($inforce) + count($lifted) > 10,
    ]);
    echo $OUTPUT->footer();
    exit;
}

// A missing exam, another school's exam and a student without a score there all read the same.
$exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $examid]);
$scheme = $exam ? exam_scheme_engine::get_scheme((int) $exam->schemeid) : null;
$grade = $DB->get_record('local_meetinghouse_transcript_exam_grades', ['examid' => $examid, 'userid' => $userid]);
$student = core_user::get_user($userid);
if (
    !$scheme || !$grade || !$student || $student->deleted
        || !school_scope::can_see_cohort((int) $scheme->cohortid)
) {
    throw new moodle_exception('es_err_no_grade', $component);
}

$flagged = (int) $grade->flagged === 1;
$back = has_capability('local/meetinghouse_transcript:enterexamgrades', $syscontext)
    ? new moodle_url('/local/meetinghouse_transcript/enter_grades.php', ['schemeid' => $scheme->id])
    : exam_integrity::url();
$form = new \local_meetinghouse_transcript\form\exam_integrity_form(
    $PAGE->url,
    ['examid' => $examid, 'userid' => $userid, 'flagged' => $flagged]
);
if ($form->is_cancelled()) {
    redirect($back);
}
if ($data = $form->get_data()) {
    $message = '';
    if (!empty($data->flag)) {
        exam_scheme_engine::flag_integrity($examid, $userid, $data->note);
        $message = 'es_int_flagged';
    } else if (!empty($data->lift)) {
        exam_scheme_engine::lift_integrity($examid, $userid, $data->note);
        $message = 'es_int_lifted';
    } else if (!empty($data->savefiles)) {
        $message = 'es_int_filessaved';
    }
    if ($message !== '') {
        file_save_draft_area_files(
            $data->evidence,
            $syscontext->id,
            $component,
            exam_integrity::FILEAREA,
            (int) $grade->id,
            exam_integrity::FILE_OPTIONS
        );
        redirect(
            $message === 'es_int_filessaved' ? $PAGE->url : $back,
            get_string($message, $component),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}
$draft = file_get_submitted_draft_itemid('evidence');
file_prepare_draft_area(
    $draft,
    $syscontext->id,
    $component,
    exam_integrity::FILEAREA,
    (int) $grade->id,
    exam_integrity::FILE_OPTIONS
);
$form->set_data(['evidence' => $draft]);

$flagger = $flagged && $grade->flaggedby ? core_user::get_user($grade->flaggedby) : null;
echo $OUTPUT->header();
echo $OUTPUT->render_from_template($component . '/exam_integrity_score', [
    'listurl' => exam_integrity::url()->out(false),
    'student' => fullname($student),
    'program' => format_string($DB->get_field('cohort', 'name', ['id' => $scheme->cohortid])),
    'exam' => format_string(trim($exam->level . ' ' . $exam->name)),
    'score' => exam_integrity::score_html($grade),
    'max' => format_float((float) $exam->maxscore, 2, true, true),
    'flagged' => $flagged,
    'finding' => (string) $grade->flagnote,
    'by' => $flagger ? fullname($flagger) : '',
    'when' => $flagged && $grade->timeflagged
        ? userdate((int) $grade->timeflagged, get_string('strftimedatetimeshort', 'langconfig')) : '',
    'released' => $scheme->state === 'released',
]);
$form->display();
echo $OUTPUT->footer();
