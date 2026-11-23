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
 * Manage behavior types and their grade deductions.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$context = context_system::instance();
require_login();
require_capability('mod/mhattendance:managetypes', $context);

$action = optional_param('action', '', PARAM_ALPHA);

$PAGE->set_context($context);
$PAGE->set_url('/mod/mhattendance/behaviortypes.php');
$PAGE->set_title(get_string('manage_behavior_types', 'mhattendance'));
$PAGE->set_heading(get_string('manage_behavior_types', 'mhattendance'));
$PAGE->set_pagelayout('admin');

// Handle actions.
if ($action === 'add' && confirm_sesskey()) {
    $name = required_param('name', PARAM_TEXT);
    $deduction = required_param('deduction', PARAM_FLOAT);
    $compound = optional_param('compound', 0, PARAM_INT);

    $maxsort = $DB->get_field_sql("SELECT MAX(sortorder) FROM {mhattendance_beh_types}") ?? 0;

    $DB->insert_record('mhattendance_beh_types', (object) [
        'name' => $name,
        'deduction' => $deduction,
        'compound' => $compound,
        'active' => 1,
        'sortorder' => $maxsort + 1,
        'timecreated' => time(),
    ]);
    redirect($PAGE->url, get_string('type_added', 'mhattendance'));
}

if ($action === 'toggle' && confirm_sesskey()) {
    $typeid = required_param('typeid', PARAM_INT);
    $type = $DB->get_record('mhattendance_beh_types', ['id' => $typeid], '*', MUST_EXIST);
    $DB->update_record('mhattendance_beh_types', (object) [
        'id' => $typeid, 'active' => $type->active ? 0 : 1,
    ]);
    redirect($PAGE->url);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('manage_behavior_types', 'mhattendance'));

// Add new type form.
echo html_writer::start_tag('form', [
    'method' => 'post', 'action' => $PAGE->url->out(false), 'class' => 'mb-4',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'add']);

echo html_writer::start_div('row g-2 align-items-end');

echo html_writer::start_div('col-md-4');
echo html_writer::tag(
    'label',
    get_string('type_name', 'mhattendance'),
    ['for' => 'name', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type' => 'text', 'name' => 'name', 'id' => 'name',
    'class' => 'form-control', 'required' => 'required',
    'placeholder' => get_string('type_name_placeholder', 'mhattendance'),
]);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag(
    'label',
    get_string('deduction_pct', 'mhattendance'),
    ['for' => 'deduction', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type' => 'number', 'name' => 'deduction', 'id' => 'deduction',
    'class' => 'form-control', 'value' => '1', 'min' => '0.5', 'max' => '50', 'step' => '0.5',
]);
echo html_writer::end_div();

echo html_writer::start_div('col-md-3');
echo html_writer::tag('label', '&nbsp;', ['class' => 'form-label d-block']);
echo html_writer::checkbox(
    'compound',
    1,
    false,
    get_string('compound_desc', 'mhattendance'),
    ['class' => 'form-check-input']
);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag('label', '&nbsp;', ['class' => 'form-label d-block']);
echo html_writer::tag('button', get_string('add_type', 'mhattendance'), [
    'type' => 'submit', 'class' => 'btn btn-primary',
]);
echo html_writer::end_div();

echo html_writer::end_div();
echo html_writer::end_tag('form');

// List existing types.
$types = $DB->get_records('mhattendance_beh_types', null, 'sortorder ASC');

if ($types) {
    $table = new html_table();
    $table->head = [
        get_string('type_name', 'mhattendance'),
        get_string('deduction_pct', 'mhattendance'),
        get_string('compound', 'mhattendance'),
        get_string('status', 'mhattendance'),
        get_string('action', 'mhattendance'),
    ];
    $table->attributes['class'] = 'table table-striped';

    foreach ($types as $t) {
        $toggleurl = new moodle_url($PAGE->url, [
            'action' => 'toggle', 'typeid' => $t->id, 'sesskey' => sesskey(),
        ]);
        $statusbadge = $t->active
            ? html_writer::tag('span', get_string('active', 'mhattendance'), ['class' => 'badge text-bg-success'])
            : html_writer::tag('span', get_string('inactive', 'mhattendance'), ['class' => 'badge text-bg-secondary']);
        $togglelabel = $t->active
            ? get_string('deactivate', 'mhattendance')
            : get_string('activate', 'mhattendance');

        $table->data[] = [
            format_string($t->name, true, ['context' => $context]),
            s($t->deduction) . '%',
            $t->compound ? get_string('yes') : get_string('no'),
            $statusbadge,
            html_writer::link($toggleurl, $togglelabel, ['class' => 'btn btn-sm btn-outline-secondary']),
        ];
    }

    echo html_writer::table($table);
}

echo $OUTPUT->footer();
