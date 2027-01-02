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
 * Log behavior entries for students in a class.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:logbehavior', $context);

// Resolve the teacher's group selection.
$resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
$groupid = \mod_mhattendance\api::resolve_group_selection(
    $instance->id,
    $USER->id,
    $resolverequest
);

$PAGE->set_url(
    '/mod/mhattendance/behavior.php',
    ['id' => $cm->id, 'groupid' => $groupid]
);
$PAGE->set_title(get_string('behavior', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));

// Preload the list of students visible to this teacher in this group.
$students = \mod_mhattendance\api::get_students($instance->id, $groupid);

// Handle form submission.
if (data_submitted() && confirm_sesskey()) {
    $userid = required_param('userid', PARAM_INT);

    // Enforce: teacher can only log behavior against students they can see.
    if (!isset($students[$userid])) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('log_behavior', 'mhattendance')
        );
    }

    $typeid = required_param('typeid', PARAM_INT);
    $sessdateraw = required_param('sessdate', PARAM_TEXT);
    $sessdate = strtotime($sessdateraw);
    if ($sessdate === false) {
        $sessdate = time();
    }
    $sessdate = usergetmidnight($sessdate);
    $sessionnumber = optional_param('sessionnumber', null, PARAM_INT);
    $notes = optional_param('notes', '', PARAM_TEXT);

    \mod_mhattendance\api::log_behavior(
        $instance->id,
        $userid,
        $typeid,
        $sessdate,
        $sessionnumber,
        $notes,
        $USER->id
    );

    redirect(
        new moodle_url('/mod/mhattendance/behavior.php', ['id' => $cm->id, 'groupid' => $groupid]),
        get_string('behavior_logged', 'mhattendance'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('log_behavior', 'mhattendance'));

// Group selector.
$groupid = mhattendance_render_group_selector($instance->id, $PAGE->url, $groupid);
// Re-resolve students in case the selector changed the effective group.
$students = \mod_mhattendance\api::get_students($instance->id, $groupid);

$types = \mod_mhattendance\api::get_behavior_types();
$sessions = \mod_mhattendance\api::get_sessions($instance->id, $groupid);

if (empty($types)) {
    echo $OUTPUT->notification(get_string('no_behavior_types', 'mhattendance'), 'warning');
} else {
    // Log incident form.
    echo html_writer::start_tag('form', [
        'method' => 'post',
        'action' => $PAGE->url->out(false),
        'class' => 'mb-4',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

    echo html_writer::start_div('row g-3');

    // Student selector.
    echo html_writer::start_div('col-md-4');
    echo html_writer::tag(
        'label',
        get_string('student', 'mhattendance'),
        ['for' => 'userid', 'class' => 'form-label']
    );
    $studentopts = [];
    foreach ($students as $s) {
        $studentopts[$s->id] = fullname($s);
    }
    echo html_writer::select(
        $studentopts,
        'userid',
        '',
        ['' => get_string('choosedots')],
        ['class' => 'form-select', 'id' => 'userid', 'required' => 'required']
    );
    echo html_writer::end_div();

    // Behavior type.
    echo html_writer::start_div('col-md-4');
    echo html_writer::tag(
        'label',
        get_string('infraction_type', 'mhattendance'),
        ['for' => 'typeid', 'class' => 'form-label']
    );
    $typeopts = [];
    foreach ($types as $t) {
        $typeopts[$t->id] = get_string(
            $t->compound ? 'type_option_compound' : 'type_option',
            'mhattendance',
            ['name' => format_string($t->name, true, ['context' => $context]), 'deduction' => s($t->deduction)]
        );
    }
    echo html_writer::select(
        $typeopts,
        'typeid',
        '',
        ['' => get_string('choosedots')],
        ['class' => 'form-select', 'id' => 'typeid', 'required' => 'required']
    );
    echo html_writer::end_div();

    // Date.
    echo html_writer::start_div('col-md-4');
    echo html_writer::tag(
        'label',
        get_string('date', 'mhattendance'),
        ['for' => 'sessdate', 'class' => 'form-label']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'date', 'name' => 'sessdate', 'id' => 'sessdate',
        'value' => date('Y-m-d'), 'class' => 'form-control', 'required' => 'required',
    ]);
    echo html_writer::end_div();

    // Session number.
    echo html_writer::start_div('col-md-3');
    echo html_writer::tag(
        'label',
        get_string('session_number', 'mhattendance'),
        ['for' => 'sessionnumber', 'class' => 'form-label']
    );
    $sessopts = ['' => get_string('any', 'mhattendance')];
    foreach ($sessions as $s) {
        $sessopts[$s->sessionnumber] = get_string('session_n', 'mhattendance', $s->sessionnumber);
    }
    echo html_writer::select(
        $sessopts,
        'sessionnumber',
        '',
        false,
        ['class' => 'form-select', 'id' => 'sessionnumber']
    );
    echo html_writer::end_div();

    // Notes.
    echo html_writer::start_div('col-md-9');
    echo html_writer::tag(
        'label',
        get_string('notes', 'mhattendance'),
        ['for' => 'notes', 'class' => 'form-label']
    );
    echo html_writer::tag('textarea', '', [
        'name' => 'notes', 'id' => 'notes', 'class' => 'form-control', 'rows' => 2,
        'placeholder' => get_string('notes_placeholder', 'mhattendance'),
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-12');
    echo html_writer::tag('button', get_string('log_incident', 'mhattendance'), [
        'type' => 'submit', 'class' => 'btn btn-warning',
    ]);
    echo html_writer::end_div();

    echo html_writer::end_div(); // Row.
    echo html_writer::end_tag('form');
}

// Recent incidents.
echo $OUTPUT->heading(get_string('recent_incidents', 'mhattendance'), 4);

if (empty($students)) {
    $allincidents = [];
} else {
    [$userinsql, $userinparams] = $DB->get_in_or_equal(array_keys($students), SQL_PARAMS_NAMED, 'uid');

    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $allincidents = $DB->get_records_sql(
        "SELECT b.*, bt.name AS typename, bt.deduction, bt.compound,
                $namefields
           FROM {mhattendance_behaviors} b
           JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
           JOIN {user} u ON u.id = b.userid
          WHERE b.instanceid = :iid
            AND b.userid {$userinsql}
       ORDER BY b.timecreated DESC",
        array_merge(['iid' => $instance->id], $userinparams),
        0,
        50
    );
}

if (empty($allincidents)) {
    echo $OUTPUT->notification(get_string('no_incidents', 'mhattendance'), 'info');
} else {
    $table = new html_table();
    $table->head = [
        get_string('student', 'mhattendance'),
        get_string('infraction_type', 'mhattendance'),
        get_string('deduction', 'mhattendance'),
        get_string('date', 'mhattendance'),
        get_string('notes', 'mhattendance'),
    ];
    $table->attributes['class'] = 'table table-striped';

    foreach ($allincidents as $inc) {
        $table->data[] = [
            fullname($inc),
            format_string($inc->typename, true, ['context' => $context]),
            get_string(
                $inc->compound ? 'deduction_value_compound' : 'deduction_value',
                'mhattendance',
                s($inc->deduction)
            ),
            userdate($inc->sessdate, get_string('strftimedate', 'langconfig')),
            s(shorten_text($inc->notes ?? '', 60)),
        ];
    }

    echo html_writer::table($table);
}

echo html_writer::tag('a', get_string('back_to_activity', 'mhattendance'), [
    'href' => new moodle_url(
        '/mod/mhattendance/view.php',
        ['id' => $cm->id, 'groupid' => $groupid]
    ),
    'class' => 'btn btn-secondary mt-2',
]);

echo $OUTPUT->footer();
