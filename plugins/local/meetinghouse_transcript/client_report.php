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
 * Client report.
 *
 * Pick a client, pick cohorts under that client, generate a workbook or
 * a landscape PDF: the dashboard first, then one sheet or page per class.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewclientreport', $context);

$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/client_report.php'));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('cr_client_report', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('cr_client_report', 'local_meetinghouse_transcript'));

$PAGE->requires->js_call_amd('local_meetinghouse_transcript/client_report', 'init');

global $DB, $OUTPUT;

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('cr_client_report', 'local_meetinghouse_transcript'));

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

$dbman = $DB->get_manager();
foreach (['local_meetinghouse_hub_clients', 'local_meetinghouse_hub_programs', 'local_meetinghouse_hub_portfolios'] as $table) {
    if (!$dbman->table_exists($table)) {
        echo $OUTPUT->notification(get_string('cp_schema_missing', 'local_meetinghouse_transcript'), 'warning');
        echo $OUTPUT->footer();
        exit;
    }
}

// A scoped viewer is offered only the clients the cohorts web service will
// answer for: under their own or a shared branch, with a program, through a
// portfolio, on one of their cohorts.
$where = ['COALESCE(c.ismock, 0) = 0'];
$params = [];
[$clientsql, $clientparams] = school_scope::client_in_sql('c.id', 'crc');
if ($clientsql !== '') {
    $where[] = $clientsql;
    $params += $clientparams;
}
[$cohortsql, $cohortparams] = school_scope::cohort_in_sql('crp.cohortid', 'crh');
if ($cohortsql !== '') {
    $where[] = "EXISTS (SELECT 1 FROM {local_meetinghouse_hub_programs} crp
                          JOIN {local_meetinghouse_hub_portfolios} crpo ON crpo.id = crp.portfolioid
                         WHERE crpo.clientid = c.id AND {$cohortsql})";
    $params += $cohortparams;
}
$clients = $DB->get_records_sql(
    "SELECT c.id, c.name, c.shortname
       FROM {local_meetinghouse_hub_clients} c
      WHERE " . implode(' AND ', $where) . "
   ORDER BY c.name ASC",
    $params
);

echo html_writer::tag(
    'p',
    get_string('cr_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-4']
);

if (empty($clients)) {
    echo $OUTPUT->notification(
        get_string('cr_no_clients', 'local_meetinghouse_transcript'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

$formurl = new moodle_url('/local/meetinghouse_transcript/client_report_xlsx.php');
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $formurl->out(false),
    'id'     => 'client-report-form',
    'class'  => 'mt-3',
]);
echo html_writer::empty_tag('input', [
    'type'  => 'hidden',
    'name'  => 'sesskey',
    'value' => sesskey(),
]);

// Step 0: report type.
echo html_writer::start_div('mb-4');
echo html_writer::tag(
    'label',
    get_string('cr_report_type', 'local_meetinghouse_transcript'),
    ['class' => 'form-label fw-bold']
);
echo html_writer::start_div('d-flex flex-column gap-2 ps-1');
$types = [
    'formative' => [
        'label' => get_string('cr_type_formative', 'local_meetinghouse_transcript'),
        'desc'  => get_string('cr_type_formative_desc', 'local_meetinghouse_transcript'),
    ],
    'summative' => [
        'label' => get_string('cr_type_summative', 'local_meetinghouse_transcript'),
        'desc'  => get_string('cr_type_summative_desc', 'local_meetinghouse_transcript'),
    ],
];
foreach ($types as $val => $meta) {
    $id = 'cr-type-' . $val;
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', [
        'class'   => 'form-check-input',
        'type'    => 'radio',
        'name'    => 'reporttype',
        'id'      => $id,
        'value'   => $val,
        'checked' => $val === 'formative' ? 'checked' : null,
    ]);
    echo html_writer::tag(
        'label',
        '<strong>' . s($meta['label']) . '</strong>'
        . '<br><span class="text-muted small">' . s($meta['desc']) . '</span>',
        ['class' => 'form-check-label', 'for' => $id]
    );
    echo html_writer::end_div();
}
echo html_writer::end_div();
echo html_writer::end_div();

// The file: a workbook to go on with, or pages to send or print.
echo html_writer::start_tag('fieldset', ['class' => 'mb-4']);
echo html_writer::tag('legend', get_string('crp_file', 'local_meetinghouse_transcript'), ['class' => 'form-label fw-bold fs-6']);
foreach (['xlsx', 'pdf'] as $val) {
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', [
        'class'   => 'form-check-input',
        'type'    => 'radio',
        'name'    => 'fileformat',
        'id'      => 'cr-file-' . $val,
        'value'   => $val,
        'checked' => $val === 'xlsx' ? 'checked' : null,
    ]);
    echo html_writer::tag('label', get_string('crp_file_' . $val, 'local_meetinghouse_transcript'), [
        'class' => 'form-check-label', 'for' => 'cr-file-' . $val,
    ]);
    echo html_writer::end_div();
}
echo html_writer::end_tag('fieldset');

// English exams taken elsewhere: off unless ticked; verified results only (ruling X5).
echo html_writer::start_div('mb-4 form-check');
echo html_writer::empty_tag('input', [
    'class' => 'form-check-input',
    'type'  => 'checkbox',
    'name'  => 'extexams',
    'id'    => 'cr-extexams',
    'value' => 1,
]);
echo html_writer::tag(
    'label',
    s(get_string('extexam_client_include', 'local_meetinghouse_transcript'))
    . '<br><span class="text-muted small">' . s(get_string(
        'extexam_client_include_help',
        'local_meetinghouse_transcript',
        \local_meetinghouse_transcript\extexam\verification::verifier_name()
    )) . '</span>',
    ['class' => 'form-check-label', 'for' => 'cr-extexams']
);
echo html_writer::end_div();

// Step 1: client.
echo html_writer::start_div('mb-4');
echo html_writer::tag(
    'label',
    get_string('cr_client', 'local_meetinghouse_transcript'),
    ['for' => 'cr-client', 'class' => 'form-label fw-bold']
);
$clientopts = ['' => get_string('choosedots')];
foreach ($clients as $c) {
    $clientopts[$c->id] = format_string($c->name);
}
echo html_writer::select($clientopts, 'clientid', '', false, [
    'id'    => 'cr-client',
    'class' => 'form-select',
    'required' => 'required',
]);
echo html_writer::end_div();

// Step 2: cohorts (AJAX-populated).
echo html_writer::start_div('mb-4', ['id' => 'cr-cohorts-wrap', 'style' => 'display:none;']);
echo html_writer::tag(
    'label',
    get_string('cr_cohorts', 'local_meetinghouse_transcript'),
    ['class' => 'form-label fw-bold']
);
echo html_writer::div('', 'border rounded p-3 bg-light', [
    'id'    => 'cr-cohorts',
    'style' => 'max-height:300px; overflow-y:auto;',
]);
echo html_writer::tag(
    'small',
    get_string('cr_cohorts_help', 'local_meetinghouse_transcript'),
    ['class' => 'form-text text-muted']
);
echo html_writer::end_div();

// Step 3: submit.
echo html_writer::start_div('mt-4', ['id' => 'cr-submit-wrap', 'style' => 'display:none;']);
echo html_writer::tag('button', get_string('cr_generate', 'local_meetinghouse_transcript'), [
    'type'  => 'submit',
    'class' => 'btn btn-primary',
    'id'    => 'cr-submit',
]);
if (has_capability(class_ratings::MANAGE, $context)) {
    echo ' ' . html_writer::tag('button', get_string('crnote_button', 'local_meetinghouse_transcript'), [
        'type'  => 'submit',
        'class' => 'btn btn-secondary',
        'formaction' => (new moodle_url('/local/meetinghouse_transcript/client_report_notes.php'))->out(false),
    ]);
}
echo html_writer::end_div();

echo html_writer::end_tag('form');

echo $OUTPUT->footer();
