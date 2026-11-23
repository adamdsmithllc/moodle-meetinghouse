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
 * Manage schools (tenants).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();
require_capability('moodle/site:config', $context); // Super admin only.

$action = optional_param('action', '', PARAM_ALPHA);
$tenantid = optional_param('tenantid', 0, PARAM_INT);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/tenants.php'));
$PAGE->set_title(get_string('manage_tenants', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('manage_tenants', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// Actions.
if (data_submitted() && confirm_sesskey()) {
    switch ($action) {
        case 'create':
            $data = new stdClass();
            $data->name = required_param('name', PARAM_TEXT);
            $data->shortname = required_param('shortname', PARAM_ALPHANUMEXT);
            $data->contactname = optional_param('contactname', '', PARAM_TEXT);
            $data->contactemail = optional_param('contactemail', '', PARAM_EMAIL);
            $data->maxstudents = optional_param('maxstudents', 0, PARAM_INT);
            $data->headercolor = optional_param('headercolor', '#003366', PARAM_TEXT);
            $data->accentcolor = optional_param('accentcolor', '#0066CC', PARAM_TEXT);

            $newid = \local_meetinghouse_transcript\tenant_manager::create_tenant($data);
            redirect($PAGE->url, get_string('tenant_created', 'local_meetinghouse_transcript', s($data->name)));
            break;

        case 'toggle':
            $tenant = \local_meetinghouse_transcript\tenant_manager::get_tenant($tenantid);
            if ($tenant) {
                \local_meetinghouse_transcript\tenant_manager::set_active($tenantid, !$tenant->active);
            }
            redirect($PAGE->url);
            break;

        case 'addcohort':
            $cohortid = required_param('cohortid', PARAM_INT);
            \local_meetinghouse_transcript\tenant_manager::assign_cohort($tenantid, $cohortid);
            redirect(
                new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $tenantid]),
                get_string('cohort_assigned', 'local_meetinghouse_transcript')
            );
            break;

        case 'removecohort':
            $cohortid = required_param('cohortid', PARAM_INT);
            \local_meetinghouse_transcript\tenant_manager::unassign_cohort($tenantid, $cohortid);
            redirect(new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $tenantid]));
            break;

        case 'adduser':
            $userid = required_param('userid', PARAM_INT);
            $role = required_param('role', PARAM_ALPHA);
            if (!$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
                redirect(
                    new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $tenantid]),
                    get_string('tenant_user_unknown', 'local_meetinghouse_transcript', $userid),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }
            \local_meetinghouse_transcript\tenant_manager::assign_user($tenantid, $userid, $role);
            redirect(
                new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $tenantid]),
                get_string('user_assigned', 'local_meetinghouse_transcript')
            );
            break;

        case 'removeuser':
            $userid = required_param('userid', PARAM_INT);
            \local_meetinghouse_transcript\tenant_manager::unassign_user($tenantid, $userid);
            redirect(new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $tenantid]));
            break;
    }
}

echo $OUTPUT->header();

if ($action === 'edit' && $tenantid) {
    // Edit tenant detail view.
    $tenant = \local_meetinghouse_transcript\tenant_manager::get_tenant($tenantid);
    if (!$tenant) {
        redirect($PAGE->url);
    }

    echo $OUTPUT->heading(format_string($tenant->name), 3);
    echo html_writer::link(
        $PAGE->url,
        '&laquo; ' . get_string('back_to_list', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-secondary mb-3']
    );

    // Stats.
    $stats = \local_meetinghouse_transcript\tenant_manager::get_tenant_stats($tenantid);
    echo html_writer::start_div('row g-3 mb-4');
    foreach (
        [
        [get_string('tenant_stat_cohorts', 'local_meetinghouse_transcript'), $stats->cohort_count],
        [get_string('tenant_stat_students', 'local_meetinghouse_transcript'), $stats->student_count],
        [get_string('tenant_stat_admins', 'local_meetinghouse_transcript'), $stats->admin_count],
        [get_string('tenant_stat_transcripts', 'local_meetinghouse_transcript'), $stats->transcript_count],
        ] as [$label, $value]
    ) {
        echo html_writer::start_div('col-md-3 col-6');
        echo html_writer::start_div('card text-center');
        echo html_writer::start_div('card-body p-2');
        echo html_writer::tag('div', $value, ['class' => 'h4 mb-0']);
        echo html_writer::tag('div', $label, ['class' => 'text-muted small']);
        echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
    }
    echo html_writer::end_div();

    // Assigned cohorts.
    echo $OUTPUT->heading(get_string('assigned_cohorts', 'local_meetinghouse_transcript'), 4);

    $assigned = \local_meetinghouse_transcript\tenant_manager::get_tenant_cohorts($tenantid);
    if ($assigned) {
        echo '<table class="table table-sm"><tbody>';
        foreach ($assigned as $c) {
            // The handler above acts on POST only, so a plain link would do nothing.
            $removeurl = new moodle_url($PAGE->url, [
                'action' => 'removecohort', 'tenantid' => $tenantid, 'cohortid' => $c->id,
            ]);
            $count = $DB->count_records('cohort_members', ['cohortid' => $c->id]);
            echo "<tr><td>" . get_string(
                'tenant_cohort_members',
                'local_meetinghouse_transcript',
                (object) ['name' => format_string($c->name), 'count' => $count]
            ) . "</td>"
                . "<td>" . $OUTPUT->single_button($removeurl, get_string('remove'), 'post') . "</td></tr>";
        }
        echo '</tbody></table>';
    }

    // Add cohort form.
    $assignedids = array_keys($assigned);
    $available = $DB->get_records('cohort', null, 'name ASC');
    $unassigned = array_filter($available, fn($c) => !in_array($c->id, $assignedids));

    if ($unassigned) {
        echo html_writer::start_tag('form', ['method' => 'post', 'class' => 'd-flex gap-2 mb-4']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'addcohort']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tenantid', 'value' => $tenantid]);

        $opts = [];
        foreach ($unassigned as $c) {
            $opts[$c->id] = format_string($c->name);
        }
        echo html_writer::select($opts, 'cohortid', '', ['' => '...'], ['class' => 'form-select form-select-sm w-auto']);
        echo html_writer::tag(
            'button',
            get_string('assign_cohort', 'local_meetinghouse_transcript'),
            ['type' => 'submit', 'class' => 'btn btn-sm btn-primary']
        );
        echo html_writer::end_tag('form');
    }

    // Assigned users.
    echo $OUTPUT->heading(get_string('tenant_users', 'local_meetinghouse_transcript'), 4);

    $users = \local_meetinghouse_transcript\tenant_manager::get_tenant_users($tenantid);
    // Membership names the school; the Moodle role is granted elsewhere, so
    // a member holding none of the school roles is marked.
    $schoolroleids = $DB->get_fieldset_select('role', 'id', "shortname IN ('pm_coordinator', 'pm_client', 'pm_leadteacher')");
    $hasschoolrole = function (int $userid) use ($schoolroleids, $context): bool {
        foreach ($schoolroleids as $roleid) {
            if (user_has_role_assignment($userid, (int) $roleid, $context->id)) {
                return true;
            }
        }
        return false;
    };
    if ($users) {
        echo '<table class="table table-sm"><thead><tr><th>' . get_string('name') . '</th><th>' . get_string('email') . '</th>'
            . '<th>' . get_string('role') . '</th><th></th></tr></thead><tbody>';
        $rolelabels = [
            'manager' => get_string('tenant_role_manager', 'local_meetinghouse_transcript'),
            'admin' => get_string('tenant_role_admin', 'local_meetinghouse_transcript'),
        ];
        foreach ($users as $u) {
            $removeurl = new moodle_url($PAGE->url, [
                'action' => 'removeuser', 'tenantid' => $tenantid, 'userid' => $u->id,
            ]);
            $badge = $u->role === 'admin' ? 'text-bg-danger' : 'text-bg-info';
            $norole = $hasschoolrole((int) $u->id) ? ''
                : ' <span class="badge text-bg-warning">'
                    . get_string('tenant_user_norole', 'local_meetinghouse_transcript') . '</span>';
            echo "<tr><td>" . s(fullname($u)) . "</td><td>" . s($u->email) . "</td>"
                . "<td><span class=\"badge {$badge}\">" . ($rolelabels[$u->role] ?? s($u->role)) . "</span>{$norole}</td>"
                . "<td>" . $OUTPUT->single_button($removeurl, get_string('remove'), 'post') . "</td></tr>";
        }
        echo '</tbody></table>';
    }

    // Add user form.
    echo html_writer::start_tag('form', ['method' => 'post', 'class' => 'd-flex gap-2 mb-4']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'adduser']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tenantid', 'value' => $tenantid]);
    echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'userid',
        'class' => 'form-control form-control-sm w-auto',
        'placeholder' => get_string('tenant_userid_placeholder', 'local_meetinghouse_transcript')]);
    echo html_writer::select(
        [
            'manager' => get_string('tenant_role_manager', 'local_meetinghouse_transcript'),
            'admin' => get_string('tenant_role_admin', 'local_meetinghouse_transcript'),
        ],
        'role',
        'manager',
        false,
        ['class' => 'form-select form-select-sm w-auto']
    );
    echo html_writer::tag(
        'button',
        get_string('assign_user', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-sm btn-primary']
    );
    echo html_writer::end_tag('form');
    echo html_writer::tag(
        'p',
        get_string(
            'tenant_user_access_note',
            'local_meetinghouse_transcript',
            (new moodle_url('/admin/roles/assign.php', ['contextid' => $context->id]))->out(false)
        ),
        ['class' => 'text-muted small']
    );
} else {
    // Tenant list.
    echo $OUTPUT->heading(get_string('manage_tenants', 'local_meetinghouse_transcript'), 3);

    $tenants = \local_meetinghouse_transcript\tenant_manager::get_all_tenants();

    if ($tenants) {
        echo '<table class="table table-striped"><thead><tr>'
            . '<th>' . get_string('name') . '</th><th>' . get_string('tenant_col_contact', 'local_meetinghouse_transcript')
            . '</th><th class="text-center">'
            . get_string('tenant_stat_cohorts', 'local_meetinghouse_transcript') . '</th>'
            . '<th class="text-center">' . get_string('tenant_stat_students', 'local_meetinghouse_transcript')
            . '</th><th>' . get_string('status') . '</th><th></th>'
            . '</tr></thead><tbody>';

        foreach ($tenants as $t) {
            $stats = \local_meetinghouse_transcript\tenant_manager::get_tenant_stats($t->id);
            $statusbadge = $t->active
                ? '<span class="badge text-bg-success">'
                    . get_string('tenant_status_active', 'local_meetinghouse_transcript') . '</span>'
                : '<span class="badge text-bg-secondary">'
                    . get_string('tenant_status_disabled', 'local_meetinghouse_transcript') . '</span>';
            $toggleurl = new moodle_url($PAGE->url, [
                'action' => 'toggle', 'tenantid' => $t->id, 'sesskey' => sesskey(),
            ]);
            $editurl = new moodle_url($PAGE->url, ['action' => 'edit', 'tenantid' => $t->id]);

            echo '<tr>'
                . '<td><a href="' . $editurl->out(false) . '"><strong>' . s($t->name) . '</strong></a>'
                . '<br><small class="text-muted">' . s($t->shortname) . '</small></td>'
                . '<td>' . s($t->contactname) . '<br><small>' . s($t->contactemail) . '</small></td>'
                . '<td class="text-center">' . $stats->cohort_count . '</td>'
                . '<td class="text-center">' . $stats->student_count . '</td>'
                . '<td>' . $statusbadge . '</td>'
                . '<td>'
                . '<a href="' . $editurl->out(false) . '" class="btn btn-sm btn-outline-primary me-1">'
                . get_string('edit') . '</a>'
                . '<form method="post" action="' . $PAGE->url->out(false) . '" class="d-inline">'
                . '<input type="hidden" name="sesskey" value="' . sesskey() . '">'
                . '<input type="hidden" name="action" value="toggle">'
                . '<input type="hidden" name="tenantid" value="' . $t->id . '">'
                . '<button type="submit" class="btn btn-sm btn-outline-secondary">'
                . ($t->active ? get_string('disable') : get_string('enable')) . '</button></form>'
                . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    // Create tenant form.
    echo $OUTPUT->heading(get_string('create_tenant', 'local_meetinghouse_transcript'), 4);

    echo html_writer::start_tag('form', ['method' => 'post', 'class' => 'mb-4']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'create']);

    echo html_writer::start_div('row g-3', ['style' => 'max-width:700px']);

    echo html_writer::start_div('col-md-6');
    echo html_writer::tag('label', get_string('tenant_name', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'name', 'required' => 'required',
        'class' => 'form-control', 'placeholder' => get_string('tenant_name_placeholder', 'local_meetinghouse_transcript')]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-3');
    echo html_writer::tag('label', get_string('tenant_shortname', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'shortname', 'required' => 'required',
        'class' => 'form-control', 'placeholder' => get_string('tenant_shortname_placeholder', 'local_meetinghouse_transcript')]);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-3');
    echo html_writer::tag('label', get_string('max_students', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'maxstudents', 'value' => '0',
        'class' => 'form-control', 'min' => '0']);
    echo html_writer::tag('small', get_string('zero_unlimited', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-4');
    echo html_writer::tag('label', get_string('contact_name', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'contactname', 'class' => 'form-control']);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-4');
    echo html_writer::tag('label', get_string('contact_email', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'email', 'name' => 'contactemail', 'class' => 'form-control']);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-2');
    echo html_writer::tag('label', get_string('header_color', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'color', 'name' => 'headercolor', 'value' => '#003366',
        'class' => 'form-control form-control-color']);
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-2');
    echo html_writer::tag('label', get_string('accent_color', 'local_meetinghouse_transcript'), ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'color', 'name' => 'accentcolor', 'value' => '#0066CC',
        'class' => 'form-control form-control-color']);
    echo html_writer::end_div();

    echo html_writer::start_div('col-12');
    echo html_writer::tag(
        'button',
        get_string('create_tenant', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-primary']
    );
    echo html_writer::end_div();

    echo html_writer::end_div();
    echo html_writer::end_tag('form');
}

echo $OUTPUT->footer();
