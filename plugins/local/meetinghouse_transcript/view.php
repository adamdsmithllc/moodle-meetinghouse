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
 * View one student's transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();
// Generate sends its Screen choice here, so the right that opens Generate opens this; the
// manager-only right to view others' transcripts still does too.
if (
    !has_capability('local/meetinghouse_transcript:generate', $context)
        && !has_capability('local/meetinghouse_transcript:viewothers', $context)
) {
    throw new required_capability_exception($context, 'local/meetinghouse_transcript:generate', 'nopermissions', '');
}

$userparam = required_param('users', PARAM_TEXT);
$codesparam = optional_param('codes', '', PARAM_TEXT);
$fieldsparam = optional_param('fields', '', PARAM_TEXT);
$coursesparam = optional_param('courses', '', PARAM_TEXT);

$userids = array_values(array_filter(explode(',', $userparam), 'is_numeric'));
$codes = $codesparam === '' ? [] : explode(',', $codesparam);
// The id list comes in by URL, so a school member is held to their own
// school's students; another school's id is refused like a crafted one.
foreach ($userids as $userid) {
    if (!\local_meetinghouse_transcript\school_scope::can_see_user((int) $userid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_user', 'local_meetinghouse_transcript'));
    }
}
$fields = $fieldsparam ? explode(',', $fieldsparam) : [];
$courseids = $coursesparam ? array_filter(explode(',', $coursesparam), 'is_numeric') : [];

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/view.php', [
    'users' => $userparam, 'codes' => $codesparam, 'fields' => $fieldsparam, 'courses' => $coursesparam,
]));
$PAGE->set_title(get_string('view_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('view_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('report');
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');

echo $OUTPUT->header();

foreach ($userids as $i => $userid) {
    $data = \local_meetinghouse_transcript\data_collector::collect_student_data((int) $userid, $courseids, $fields);
    $student = $data['student'] ?? null;
    if (!$student) {
        continue;
    }

    // The code Generate recorded for this student; a code that is not theirs, or an old link
    // without one, shows the page as a preview with no code.
    $verifycode = clean_param($codes[$i] ?? '', PARAM_ALPHANUMEXT);
    if (
        $verifycode !== '' && !$DB->record_exists(
            'local_meetinghouse_transcript_issues',
            ['verifycode' => $verifycode, 'userid' => (int) $userid, 'supersededat' => null]
        )
    ) {
        $verifycode = '';
    }
    // This page shows the student of today. After a change of name the code belongs to a paper with the
    // old one, and a new paper needs a code of its own.
    if ($verifycode !== '') {
        $docname = $DB->get_field('local_meetinghouse_transcript_issues', 'docname', ['verifycode' => $verifycode]);
        $now = \local_meetinghouse_transcript\transcript_pdf::issue_details((int) $userid, 'screen', $fields);
        if ($docname !== null && $docname !== $now['docname']) {
            $verifycode = '';
        }
    }

    $has = fn($key) => empty($fields) || in_array($key, $fields);
    $orna = fn($score) => \local_meetinghouse_transcript\transcript_pdf::score_or_na((string) $score);
    $hub = $data['hub'] ?? null;

    $ctx = [
        'verifycode' => $verifycode,
        'show_name_en' => $has('name_en'), 'name_en' => $student->name_en,
        'show_native_name' => $has('native_name') && !empty($student->native_name),
        'native_name' => $student->native_name,
        'show_id_type' => $has('id_type') && !empty($student->id_type),
        'id_type' => $student->id_type,
        'show_id_number' => $has('id_number') && !empty($student->id_number),
        'id_number' => $student->id_number,
        'show_group' => $has('group_name') && !empty($data['cohorts']),
        'group_name' => implode(', ', array_map(fn($c) => $c->name, $data['cohorts'] ?? [])),
        'show_program_dates' => $has('program_dates') && isset($data['program_dates']),
        'program_start' => isset($data['program_dates']) && $data['program_dates']->start_date
            ? userdate($data['program_dates']->start_date, get_string('strftimedate', 'langconfig')) : '',
        'program_end' => isset($data['program_dates']) && $data['program_dates']->end_date
            ? userdate($data['program_dates']->end_date, get_string('strftimedate', 'langconfig')) : '',
        'show_placement' => $has('placement'), 'placements' => [], 'has_placements' => false,
        'show_issue_date' => $has('issue_date'),
        'issue_date' => userdate(time(), get_string('strftimedate', 'langconfig')),

        // Hub data.
        'show_attendance' => $has('attendance') && $hub && isset($hub->attendance) && $hub->attendance->total_sessions > 0,
        'show_behavior' => $has('behavior') && $hub && isset($hub->behavior),

        // Academic courses.
        'courses' => [], 'has_courses' => false,
    ];

    // Attendance from hub.
    if ($ctx['show_attendance']) {
        $att = $hub->attendance;
        $ctx['att_total'] = $att->total_sessions;
        $ctx['att_present'] = $att->present;
        $ctx['att_absent'] = $att->absent;
        $ctx['att_late'] = $att->late;
        $ctx['att_pct'] = $att->attendance_pct;
    }

    // Behavior from hub.
    if ($ctx['show_behavior']) {
        $beh = $hub->behavior;
        $ctx['beh_incidents'] = $beh->incident_count;
        $ctx['beh_deduction'] = $beh->total_deduction;
        $ctx['beh_pct'] = $beh->behavior_score;
    }

    // Placements.
    if ($has('placement')) {
        foreach ($data['placement'] ?? [] as $p) {
            $ctx['placements'][] = [
                'quizname'          => $p->quizname ?? '-',
                'date'              => userdate($p->timecreated, get_string('strftimedate', 'langconfig')),
                'show_cefr'         => $has('placement_cefr'),
                'cefr'              => $p->cefr_computed ?? $p->cefrlevel ?? '-',
                'cefr_sub'          => $p->cefr_sub ?? $p->cefr_computed ?? $p->cefrlevel ?? '-',
                'show_gse'          => $has('placement_gse'),
                'gse'               => $p->gse_computed ?? $p->gselevel ?? '-',
                'show_ielts'        => $has('placement_ielts'),
                'ielts'             => $orna($p->ielts ?? '-'),
                'show_toefl'        => $has('placement_toefl'),
                'toefl'             => $orna($p->toefl ?? '-'),
                'show_toefl_legacy' => $has('placement_toefl_legacy'),
                'toefl_legacy'      => $orna($p->toefl_legacy ?? '-'),
            ];
        }
        $ctx['has_placements'] = !empty($ctx['placements']);
    }

    // Academic courses (textbook courses with grades).
    foreach ($data['academic_courses'] ?? [] as $course) {
        $cd = [
            'classname' => format_string($course->course->fullname),
            'show_exams' => $has('exams') && isset($course->grades) && !empty($course->grades->items),
            'exams' => [],
            'show_final_grade' => $has('final_grade') && isset($course->grades) && $course->grades->course_total,
        ];

        if ($cd['show_exams']) {
            foreach ($course->grades->items as $item) {
                if (($item->itemmodule ?? '') === 'mhattendance') {
                    continue;
                }
                $cd['exams'][] = [
                    'name' => $item->itemname ?? $item->itemmodule,
                    'grade' => $item->finalgrade !== null ? format_float($item->finalgrade, 1) : '-',
                    'max_score' => format_float($item->grademax, 0),
                    'pct' => $item->pct !== null ? $item->pct . '%' : '-',
                    'weight' => '',
                ];
            }
        }

        if ($cd['show_final_grade']) {
            $cd['final_grade'] = format_float($course->grades->course_total->pct ?? 0, 1);
        }

        // Remove show_attendance and show_behavior from per-course (they're in hub now).
        $cd['show_attendance'] = false;
        $cd['show_behavior'] = false;

        $ctx['courses'][] = $cd;
    }
    $ctx['has_courses'] = !empty($ctx['courses']);

    // Final program grade.
    $coursegrades = [];
    foreach ($data['academic_courses'] ?? [] as $c) {
        if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
            $coursegrades[] = $c->grades->course_total->pct;
        }
    }
    $ctx['show_final_program_grade'] = $has('final_grade') && !empty($coursegrades);
    if ($ctx['show_final_program_grade']) {
        $avg = round(array_sum($coursegrades) / count($coursegrades), 1);
        $deduction = ($hub && isset($hub->behavior)) ? $hub->behavior->total_deduction : 0;
        $ctx['final_program_grade'] = max(0, round($avg - $deduction, 1));
        $ctx['final_program_deduction'] = $deduction;
    }

    // Exams that count as zero, as the PDF states them.
    $ctx['integrity'] = array_map(fn($flag) => [
        'exam' => format_string(trim($flag->level . ' ' . $flag->examname)),
        'line' => get_string('es_int_pdfline', 'local_meetinghouse_transcript', (object) [
            'score' => format_float((float) $flag->score, 2, true, true),
            'max' => format_float((float) $flag->maxscore, 2, true, true),
            'date' => userdate((int) $flag->timeflagged, get_string('strftimedate', 'langconfig')),
        ]),
        'finding' => (string) $flag->flagnote,
    ], $has('final_grade') ? ($data['exam_scheme_total']->integrity ?? []) : []);
    $ctx['show_integrity'] = !empty($ctx['integrity']);

    // End level.
    $ctx['show_end_level'] = $has('end_level_cefr') || $has('end_level_gse');
    if ($ctx['show_end_level']) {
        $current = \local_meetinghouse_transcript\data_collector::get_current_placement($userid);
        $ctx['show_end_cefr'] = $has('end_level_cefr');
        $ctx['end_cefr'] = $current ? ($current->cefr_computed ?? $current->cefrlevel ?? '-') : '-';
        $ctx['show_end_gse'] = $has('end_level_gse');
        $ctx['end_gse'] = $current ? ($current->gse_computed ?? $current->gselevel ?? '-') : '-';
        $ctx['end_valid_until'] = $current
            ? \local_meetinghouse_transcript\transcript_pdf::valid_until((int) $current->timecreated) : '';
    }

    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/transcript_view', $ctx);

    echo html_writer::start_div('d-flex gap-2 my-3 d-print-none');
    echo html_writer::tag('button', get_string('print', 'local_meetinghouse_transcript'), [
        'type' => 'button', 'class' => 'btn btn-secondary', 'data-mh-print' => '1',
    ]);
    echo html_writer::end_div();

    if (count($userids) > 1) {
        echo html_writer::empty_tag('hr', ['class' => 'my-4']);
    }
}

echo $OUTPUT->footer();
