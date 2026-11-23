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
 * Role setup page for the Program Manager Suite.
 *
 * Creates pm_student, pm_teacher, pm_coordinator, pm_client, pm_leadteacher and
 * pm_formerstudent from the definitions in classes/pm_roles.php.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/lib/accesslib.php');

require_login();
$context = context_system::instance();
require_capability('moodle/site:config', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/roles_setup.php'));
$PAGE->set_title(get_string('roles_setup', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('roles_setup', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$action = optional_param('action', '', PARAM_ALPHA);

// Handle installation.
if ($action === 'install' && confirm_sesskey()) {
    $definitions = \local_meetinghouse_transcript\pm_roles::definitions();
    $created = [];
    $skipped = [];
    $errors = [];

    foreach ($definitions as $key => $def) {
        // Check if role already exists.
        $existing = $DB->get_record('role', ['shortname' => $def['shortname']]);
        if ($existing) {
            $skipped[] = get_string(
                'roles_already_exists',
                'local_meetinghouse_transcript',
                (object) ['name' => $def['name'], 'shortname' => $def['shortname']]
            );
            continue;
        }

        try {
            // Create the role.
            $roleid = create_role($def['name'], $def['shortname'], $def['description'], $def['archetype']);

            // Set assignable contexts.
            set_role_contextlevels($roleid, $def['assignable']);

            // Apply capabilities.
            foreach ($def['allow'] as $cap) {
                if ($DB->record_exists('capabilities', ['name' => $cap])) {
                    assign_capability($cap, CAP_ALLOW, $roleid, $context->id, true);
                }
            }
            foreach ($def['prohibit'] as $cap) {
                if ($DB->record_exists('capabilities', ['name' => $cap])) {
                    assign_capability($cap, CAP_PROHIBIT, $roleid, $context->id, true);
                }
            }

            foreach (($def['prevent'] ?? []) as $cap) {
                if ($DB->record_exists('capabilities', ['name' => $cap])) {
                    assign_capability($cap, CAP_PREVENT, $roleid, $context->id, true);
                }
            }

            $created[] = $def['name'] . ' (' . $def['shortname'] . ')';

            // A site that has not named a former-student role yet gets this one (Adam, 2026-11-07).
            if (
                $def['shortname'] === \local_meetinghouse_transcript\pm_roles::FORMER_STUDENT
                    && (int) get_config('local_meetinghouse_transcript', 'completedroleid') <= 0
            ) {
                set_config('completedroleid', $roleid, 'local_meetinghouse_transcript');
            }
        } catch (\Exception $e) {
            $errors[] = s($def['name'] . ': ' . $e->getMessage());
        }
    }

    $msg = '';
    if (!empty($created)) {
        $msg .= get_string('roles_created', 'local_meetinghouse_transcript', implode(', ', $created));
    }
    if (!empty($skipped)) {
        $msg .= ' ' . get_string('roles_skipped', 'local_meetinghouse_transcript', implode(', ', $skipped));
    }
    if (!empty($errors)) {
        $msg .= ' ' . get_string('roles_errors', 'local_meetinghouse_transcript', implode('; ', $errors));
    }

    redirect(
        $PAGE->url,
        $msg,
        null,
        empty($errors) ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

if ($action === 'sync' && confirm_sesskey()) {
    $changed = 0;
    foreach (array_keys(\local_meetinghouse_transcript\pm_roles::definitions()) as $shortname) {
        $changed += \local_meetinghouse_transcript\pm_roles::sync($shortname);
    }
    redirect(
        $PAGE->url,
        get_string('roles_synced', 'local_meetinghouse_transcript', $changed),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Display page.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('roles_setup', 'local_meetinghouse_transcript'), 3);
echo html_writer::tag('p', get_string('roles_setup_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

$definitions = \local_meetinghouse_transcript\pm_roles::definitions();

// Show current status of each role.
$alldrift = [];
echo '<table class="table" style="max-width:900px"><thead><tr>'
    . '<th>' . get_string('roles_col_role', 'local_meetinghouse_transcript')
    . '</th><th>' . get_string('roles_col_shortname', 'local_meetinghouse_transcript')
    . '</th><th>' . get_string('description') . '</th><th>' . get_string('status') . '</th>'
    . '</tr></thead><tbody>';

foreach ($definitions as $key => $def) {
    $existing = $DB->get_record('role', ['shortname' => $def['shortname']]);
    if ($existing) {
        $drift = \local_meetinghouse_transcript\pm_roles::drift($def['shortname']);
        $alldrift += $drift ? [$def['shortname'] => $drift] : [];
        $status = '<span class="badge text-bg-success">'
            . get_string('roles_installed', 'local_meetinghouse_transcript') . '</span> '
            . html_writer::link(
                new moodle_url('/admin/roles/define.php', ['action' => 'view', 'roleid' => $existing->id]),
                get_string('roles_viewedit', 'local_meetinghouse_transcript'),
                ['class' => 'small']
            );
        $status .= $drift
            ? ' <span class="badge text-bg-warning">'
                . get_string('roles_drift_count', 'local_meetinghouse_transcript', count($drift)) . '</span>'
            : ' <span class="badge text-bg-light">' . get_string('roles_instep', 'local_meetinghouse_transcript') . '</span>';
    } else {
        $status = '<span class="badge text-bg-secondary">'
            . get_string('roles_notinstalled', 'local_meetinghouse_transcript') . '</span>';
    }

    echo '<tr>'
        . '<td><strong>' . s($def['name']) . '</strong></td>'
        . '<td><code>' . s($def['shortname']) . '</code></td>'
        . '<td class="small text-muted">' . s($def['description']) . '</td>'
        . '<td>' . $status . '</td>'
        . '</tr>';
}
echo '</tbody></table>';

// An admin reads exactly what the re-sync would change before pressing it,
// since a right removed here may be one a site set by hand.
if ($alldrift) {
    $labels = [
        CAP_ALLOW => get_string('allow', 'core_role'),
        CAP_PREVENT => get_string('prevent', 'core_role'),
        CAP_PROHIBIT => get_string('prohibit', 'core_role'),
        0 => get_string('roles_notset', 'local_meetinghouse_transcript'),
    ];
    echo $OUTPUT->heading(get_string('roles_drift_heading', 'local_meetinghouse_transcript'), 4);
    echo html_writer::tag('p', get_string('roles_drift_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);
    echo '<table class="table table-sm table-bordered" style="max-width:900px"><thead><tr>'
        . '<th>' . get_string('roles_col_role', 'local_meetinghouse_transcript')
        . '</th><th>' . get_string('capability', 'core_role')
        . '</th><th>' . get_string('roles_drift_now', 'local_meetinghouse_transcript') . '</th>'
        . '<th>' . get_string('roles_drift_after', 'local_meetinghouse_transcript') . '</th></tr></thead><tbody>';
    foreach ($alldrift as $shortname => $drift) {
        foreach ($drift as $cap => [$held, $wanted]) {
            echo '<tr><td><code>' . s($shortname) . '</code></td><td class="small">' . s($cap) . '</td>'
                . '<td>' . $labels[$held] . '</td><td>' . $labels[$wanted] . '</td></tr>';
        }
    }
    echo '</tbody></table>';
    echo html_writer::start_tag('form', ['method' => 'post', 'class' => 'mb-4']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'sync']);
    echo html_writer::tag('button', get_string('roles_sync', 'local_meetinghouse_transcript'), [
        'type' => 'submit', 'class' => 'btn btn-warning',
    ]);
    echo html_writer::end_tag('form');
}

// Permission summary table.
echo $OUTPUT->heading(get_string('roles_permissions_summary', 'local_meetinghouse_transcript'), 4);
echo '<table class="table table-sm table-bordered" style="max-width:900px"><thead><tr>'
    . '<th>' . get_string('capability', 'core_role') . '</th>';
foreach (['student', 'teacher', 'coordinator', 'client', 'leadteacher', 'formerstudent'] as $rolehead) {
    echo '<th>' . get_string('roles_head_' . $rolehead, 'local_meetinghouse_transcript') . '</th>';
}
echo '</tr></thead><tbody>';

$capabilities = [
    get_string('roles_cap_viewattendance', 'local_meetinghouse_transcript') => ['view', true, true, true, true, true, true],
    get_string('roles_cap_takeattendance', 'local_meetinghouse_transcript') => ['take', false, true, false, false, true, false],
    get_string('roles_cap_logbehavior', 'local_meetinghouse_transcript') => ['behavior', false, true, false, false, true, false],
    get_string('roles_cap_behaviortypes', 'local_meetinghouse_transcript') => ['types', false, false, false, false, false, false],
    get_string('roles_cap_entergrades', 'local_meetinghouse_transcript') => ['entergrades', false, true, true, false, true, false],
    get_string('roles_cap_generate', 'local_meetinghouse_transcript') => ['generate', false, false, true, true, true, false],
    get_string('roles_cap_viewall', 'local_meetinghouse_transcript') => ['viewall', false, false, true, true, true, false],
    get_string('roles_cap_absences', 'local_meetinghouse_transcript') => ['manageabsences', false, false, true, false, true, false],
    get_string('roles_cap_dashboards', 'local_meetinghouse_transcript') => ['dash', false, false, true, true, true, false],
    get_string('roles_cap_export', 'local_meetinghouse_transcript') => ['export', false, false, true, true, true, false],
    get_string('roles_cap_clientreport', 'local_meetinghouse_transcript') =>
        ['clientreport', false, false, false, true, false, false],
    get_string('extexam_role_view', 'local_meetinghouse_transcript') => ['extexamview', false, false, true, true, true, false],
    get_string('extexam_role_edit', 'local_meetinghouse_transcript') => ['extexamedit', false, false, true, false, false, false],
    get_string('extexam_role_verifycenter', 'local_meetinghouse_transcript') =>
        ['extexamverify', false, false, true, false, false, false],
    get_string('roles_cap_coursesettings', 'local_meetinghouse_transcript') => ['course', false, false, false, false, false, false],
    get_string('roles_cap_grades', 'local_meetinghouse_transcript') => ['grades', false, false, false, false, false, false],
    get_string('roles_cap_users', 'local_meetinghouse_transcript') => ['users', false, false, false, false, false, false],
    get_string('roles_cap_system', 'local_meetinghouse_transcript') => ['system', false, false, false, false, false, false],
];

foreach ($capabilities as $label => $capdata) {
    $check = '<span class="text-success">&#10003;</span>';
    $cross = '<span class="text-danger">&#10007;</span>';
    echo '<tr><td class="small">' . s($label) . '</td>';
    foreach (array_slice($capdata, 1) as $held) {
        echo '<td class="text-center">' . ($held ? $check : $cross) . '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table>';

// Install button.
$allinstalled = true;
foreach ($definitions as $def) {
    if (!$DB->record_exists('role', ['shortname' => $def['shortname']])) {
        $allinstalled = false;
        break;
    }
}

if (!$allinstalled) {
    echo html_writer::start_tag('form', ['method' => 'post']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'install']);
    echo html_writer::tag('button', get_string('install_roles', 'local_meetinghouse_transcript'), [
        'type' => 'submit', 'class' => 'btn btn-primary btn-lg',
    ]);
    echo html_writer::end_tag('form');
} else {
    echo $OUTPUT->notification(get_string('all_roles_installed', 'local_meetinghouse_transcript'), 'success');
}

echo $OUTPUT->footer();
