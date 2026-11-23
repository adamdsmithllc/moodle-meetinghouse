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
 * Admin preview of the student, teacher, and coordinator blocks.
 *
 * Lets admins pick a user and see the block output as that user would
 * see it on their own dashboard. Useful for QA, training, and debugging
 * role-specific UI.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();
$syscontext = context_system::instance();
if (!is_siteadmin()) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_preview_blocks', 'local_meetinghouse_transcript')
    );
}

$role = optional_param('role', 'student', PARAM_ALPHA); // One of student, teacher or coordinator.
$previewuserid = optional_param('previewuserid', 0, PARAM_INT);

$PAGE->set_url('/local/meetinghouse_transcript/block_previews.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('block_previews', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('block_previews', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('block_previews', 'local_meetinghouse_transcript'));

echo html_writer::tag(
    'p',
    get_string('bp_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted']
);

// Role tabs.
$roletabs = [
    'student' => get_string('bp_student', 'local_meetinghouse_transcript'),
    'teacher' => get_string('bp_teacher', 'local_meetinghouse_transcript'),
    'coordinator' => get_string('bp_coordinator', 'local_meetinghouse_transcript'),
];
echo html_writer::start_tag('ul', ['class' => 'nav nav-tabs mb-3']);
foreach ($roletabs as $key => $label) {
    $url = new moodle_url($PAGE->url, ['role' => $key]);
    $active = $role === $key ? ' active' : '';
    echo html_writer::start_tag('li', ['class' => 'nav-item']);
    echo html_writer::link(
        $url,
        s($label),
        ['class' => 'nav-link' . $active]
    );
    echo html_writer::end_tag('li');
}
echo html_writer::end_tag('ul');

// Build user picker list for current role.
$userlist = [];
if ($role === 'student') {
    // Anyone enrolled as student in any course.
    $userlist = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
           FROM {user} u
           JOIN {role_assignments} ra ON ra.userid = u.id
           JOIN {role} r ON r.id = ra.roleid
          WHERE r.shortname IN ('student', 'pm_student')
            AND u.deleted = 0 AND u.suspended = 0
       ORDER BY u.firstname ASC, u.lastname ASC",
        [],
        0,
        500
    );
} else if ($role === 'teacher') {
    $userlist = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
           FROM {user} u
           JOIN {role_assignments} ra ON ra.userid = u.id
           JOIN {role} r ON r.id = ra.roleid
          WHERE r.shortname IN ('teacher', 'editingteacher', 'pm_teacher')
            AND u.deleted = 0 AND u.suspended = 0
       ORDER BY u.firstname ASC, u.lastname ASC",
        [],
        0,
        500
    );
} else if ($role === 'coordinator') {
    $userlist = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
           FROM {user} u
           JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.userid = u.id
          WHERE u.deleted = 0 AND u.suspended = 0
       ORDER BY u.firstname ASC, u.lastname ASC",
        [],
        0,
        500
    );
}

if (empty($userlist)) {
    echo $OUTPUT->notification(
        get_string('bp_no_users_for_role', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Default to first user when nothing selected.
if ($previewuserid <= 0 || !isset($userlist[$previewuserid])) {
    $previewuserid = (int) array_key_first($userlist);
}

// User picker form.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-2 align-items-end mb-4',
]);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'role', 'value' => $role,
]);

$opts = [];
foreach ($userlist as $u) {
    // The html_writer::select() method prints option labels as they are.
    $opts[$u->id] = s(trim($u->firstname . ' ' . $u->lastname)
        . ($u->email ? ' (' . $u->email . ')' : ''));
}
echo html_writer::start_div();
echo html_writer::tag(
    'label',
    get_string('bp_pick_user', 'local_meetinghouse_transcript'),
    ['for' => 'previewuserid', 'class' => 'form-label small mb-1']
);
echo html_writer::select(
    $opts,
    'previewuserid',
    $previewuserid,
    false,
    ['id' => 'previewuserid', 'class' => 'form-select form-select-sm']
);
echo html_writer::end_div();
echo html_writer::tag(
    'button',
    get_string('apply', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::end_tag('form');

// Render the chosen block.
$target = $userlist[$previewuserid];
$label = trim($target->firstname . ' ' . $target->lastname);
echo html_writer::tag(
    'p',
    get_string('bp_previewing_as', 'local_meetinghouse_transcript', s($label)),
    ['class' => 'small text-muted']
);

echo html_writer::start_div('card');
echo html_writer::start_div('card-header bg-light fw-semibold');
echo s($roletabs[$role] ?? '');
echo html_writer::end_div();
echo html_writer::start_div('card-body');

// The three blocks are separate plugins: say so when one is not installed.
if (
    !in_array($role, ['student', 'teacher', 'coordinator'], true)
        || \core_component::get_component_directory('block_meetinghouse_' . $role) === null
) {
    echo html_writer::tag(
        'p',
        get_string('bp_block_not_installed', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo $OUTPUT->footer();
    exit;
}

try {
    switch ($role) {
        case 'student':
            block_load_class('meetinghouse_student');
            $block = new block_meetinghouse_student();
            $html = $block->render_for_user($previewuserid);
            break;
        case 'teacher':
            block_load_class('meetinghouse_teacher');
            $block = new block_meetinghouse_teacher();
            $html = $block->render_for_user($previewuserid);
            break;
        case 'coordinator':
            block_load_class('meetinghouse_coordinator');
            $block = new block_meetinghouse_coordinator();
            $html = $block->render_for_user($previewuserid);
            break;
        default:
            $html = '';
    }

    if (trim($html) === '') {
        echo html_writer::tag(
            'p',
            get_string('bp_empty_block', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted']
        );
    } else {
        echo $html;
    }
} catch (\Throwable $e) {
    echo $OUTPUT->notification(
        get_string('bp_render_error', 'local_meetinghouse_transcript', s($e->getMessage())),
        'error'
    );
}

echo html_writer::end_div(); // Closes card-body.
echo html_writer::end_div(); // Closes card.

echo html_writer::tag(
    'p',
    get_string('bp_note', 'local_meetinghouse_transcript'),
    ['class' => 'small text-muted mt-3']
);

echo $OUTPUT->footer();
