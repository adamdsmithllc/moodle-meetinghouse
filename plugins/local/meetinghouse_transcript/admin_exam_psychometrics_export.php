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
 * Export the admin-tier exam psychometric report.
 *
 * Presents the export options (format, identified vs anonymised,
 * section selection, cut score) alongside a per-section indicator of
 * whether an AI analysis has been generated and cached yet, then
 * streams the assembled document.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\report_export;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:viewexamreview_admin', $syscontext);

$quizid = required_param('quizid', PARAM_INT);
$cutpct = optional_param('cutpct', 60, PARAM_INT);
$go     = optional_param('go', 0, PARAM_INT);

$quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name, course', MUST_EXIST);
// The export can carry an identified copy, so the same school rule as the report.
if (!\local_meetinghouse_transcript\school_scope::owns_course((int) $quiz->course)) {
    throw new moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_view_exam_report', 'local_meetinghouse_transcript')
    );
}

$baseurl = new moodle_url(
    '/local/meetinghouse_transcript/admin_exam_psychometrics_export.php',
    ['quizid' => $quizid, 'cutpct' => $cutpct]
);
$reporturl = new moodle_url(
    '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
    ['quizid' => $quizid, 'view' => 'landing']
);

if ($go && confirm_sesskey()) {
    $format = optional_param('format', 'html', PARAM_ALPHA);
    $pii    = optional_param('pii', 0, PARAM_INT);
    $views  = optional_param_array('views', [], PARAM_ALPHA);

    $valid = array_keys(report_export::SECTIONS);
    $views = array_values(array_intersect($views, $valid));
    if (empty($views)) {
        $views = $valid;
    }

    \local_meetinghouse_transcript\event\examreview_exported::create([
        'context'  => $syscontext,
        'objectid' => $quizid,
        'other'    => [
            'format' => $format === 'pdf' ? 'pdf' : 'html',
            'copy'   => $pii ? 'identified' : 'anonymised',
        ],
    ])->trigger();

    if ($format === 'pdf') {
        report_export::stream_pdf($quizid, (float) $cutpct, (bool) $pii, $views);
    } else {
        report_export::stream_html($quizid, (float) $cutpct, (bool) $pii, $views);
    }
    exit;
}

$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('examrev_export_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_export_title', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($quiz->name, true, ['context' => $syscontext]), 3);

$nav = \local_meetinghouse_transcript\examreview\report_renderer::admin_nav_payload(
    $quizid,
    'export'
);
echo $OUTPUT->render_from_template(
    'local_meetinghouse_transcript/examreview/admin_nav',
    $nav
);

echo html_writer::tag(
    'p',
    get_string('examrev_export_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted']
);

$status = report_export::commentary_status($quizid, $cutpct);

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $baseurl->out(false),
]);
echo html_writer::empty_tag(
    'input',
    ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]
);
echo html_writer::empty_tag(
    'input',
    ['type' => 'hidden', 'name' => 'go', 'value' => 1]
);

echo html_writer::start_div('row');

// Left column: section picker with AI analysis status.
echo html_writer::start_div('col-md-7');
echo html_writer::tag(
    'h5',
    get_string('examrev_export_sections', 'local_meetinghouse_transcript'),
    ['class' => 'mb-2']
);
echo '<table class="table table-sm align-middle">';
echo '<thead><tr class="text-muted small">';
echo '<th>' . get_string('examrev_export_include', 'local_meetinghouse_transcript') . '</th>';
echo '<th>' . get_string('examrev_export_section', 'local_meetinghouse_transcript') . '</th>';
echo '<th>' . get_string('examrev_export_aistatus', 'local_meetinghouse_transcript') . '</th>';
echo '</tr></thead><tbody>';
foreach ($status as $s) {
    echo '<tr>';
    echo '<td>' . html_writer::empty_tag('input', [
        'type'    => 'checkbox',
        'name'    => 'views[]',
        'value'   => $s['view'],
        'checked' => 'checked',
        'class'   => 'form-check-input',
        'id'      => 'view-' . $s['view'],
    ]) . '</td>';
    echo '<td><label class="mb-0" for="view-' . s($s['view']) . '">'
        . s($s['label']) . '</label></td>';
    if ($s['has']) {
        echo '<td class="small text-success">'
            . get_string('examrev_export_ai_ready', 'local_meetinghouse_transcript')
            . ' <span class="text-muted">' . s($s['time_str']);
        if ($s['model'] !== '') {
            echo ' - ' . s($s['model']);
        }
        echo '</span></td>';
    } else {
        echo '<td class="small text-muted">'
            . get_string('examrev_export_ai_none', 'local_meetinghouse_transcript')
            . ' <a href="' . s($s['gen_url']) . '">'
            . get_string('examrev_export_ai_gen', 'local_meetinghouse_transcript')
            . '</a></td>';
    }
    echo '</tr>';
}
echo '</tbody></table>';
echo html_writer::end_div();

// Right column: format, copy type, cut score.
echo html_writer::start_div('col-md-5');

echo html_writer::tag(
    'h5',
    get_string('examrev_export_copy', 'local_meetinghouse_transcript'),
    ['class' => 'mb-2']
);
echo html_writer::start_div('form-check mb-2');
echo html_writer::empty_tag('input', [
    'type' => 'radio', 'name' => 'pii', 'value' => 0, 'id' => 'pii-0',
    'class' => 'form-check-input', 'checked' => 'checked',
]);
echo html_writer::tag(
    'label',
    '<strong>' . get_string('examrev_export_anon', 'local_meetinghouse_transcript')
    . '</strong><br><span class="text-muted small">'
    . get_string('examrev_export_anon_desc', 'local_meetinghouse_transcript')
    . '</span>',
    ['class' => 'form-check-label', 'for' => 'pii-0']
);
echo html_writer::end_div();
echo html_writer::start_div('form-check mb-3');
echo html_writer::empty_tag('input', [
    'type' => 'radio', 'name' => 'pii', 'value' => 1, 'id' => 'pii-1',
    'class' => 'form-check-input',
]);
echo html_writer::tag(
    'label',
    '<strong>' . get_string('examrev_export_ident', 'local_meetinghouse_transcript')
    . '</strong><br><span class="text-muted small">'
    . get_string('examrev_export_ident_desc', 'local_meetinghouse_transcript')
    . '</span>',
    ['class' => 'form-check-label', 'for' => 'pii-1']
);
echo html_writer::end_div();

echo html_writer::tag(
    'h5',
    get_string('examrev_export_format', 'local_meetinghouse_transcript'),
    ['class' => 'mb-2']
);
echo html_writer::start_div('form-check');
echo html_writer::empty_tag('input', [
    'type' => 'radio', 'name' => 'format', 'value' => 'html',
    'id' => 'fmt-html', 'class' => 'form-check-input', 'checked' => 'checked',
]);
echo html_writer::tag(
    'label',
    get_string('examrev_export_html', 'local_meetinghouse_transcript'),
    ['class' => 'form-check-label', 'for' => 'fmt-html']
);
echo html_writer::end_div();
echo html_writer::start_div('form-check mb-3');
echo html_writer::empty_tag('input', [
    'type' => 'radio', 'name' => 'format', 'value' => 'pdf',
    'id' => 'fmt-pdf', 'class' => 'form-check-input',
]);
echo html_writer::tag(
    'label',
    get_string('examrev_export_pdf', 'local_meetinghouse_transcript'),
    ['class' => 'form-check-label', 'for' => 'fmt-pdf']
);
echo html_writer::end_div();

echo html_writer::start_div('mb-3');
echo html_writer::tag(
    'label',
    get_string('examrev_export_cut', 'local_meetinghouse_transcript'),
    ['class' => 'form-label mb-1', 'for' => 'cutpct']
);
echo html_writer::empty_tag('input', [
    'type' => 'number', 'name' => 'cutpct', 'value' => $cutpct,
    'min' => 0, 'max' => 100, 'id' => 'cutpct',
    'class' => 'form-control form-control-sm', 'style' => 'max-width: 120px;',
]);
echo html_writer::tag(
    'div',
    get_string('examrev_export_cut_help', 'local_meetinghouse_transcript'),
    ['class' => 'form-text']
);
echo html_writer::end_div();

echo html_writer::empty_tag('input', [
    'type' => 'submit', 'class' => 'btn btn-primary',
    'value' => get_string('examrev_export_go', 'local_meetinghouse_transcript'),
]);
echo ' ' . html_writer::link(
    $reporturl,
    get_string('examrev_export_back', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-link']
);

echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

echo $OUTPUT->footer();
