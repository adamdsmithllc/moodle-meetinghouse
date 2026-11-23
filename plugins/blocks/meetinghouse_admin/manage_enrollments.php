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
 * Enrollment management - bulk role changes, multi-course enrollment, student status.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('moodle/site:config', context_system::instance());

$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/manage_enrollments.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('manage_enrollments', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('manage_enrollments', 'block_meetinghouse_admin'));

// Process form submissions.
$action = optional_param('action', '', PARAM_ALPHA);
$messages = [];

if ($action && confirm_sesskey()) {
    switch ($action) {
        case 'changerole':
            $messages = block_meetinghouse_admin_process_role_change();
            break;
        case 'enrol':
            $messages = block_meetinghouse_admin_process_enrolment();
            break;
        case 'suspend':
            $messages = block_meetinghouse_admin_process_status_change(1); // 1 = suspended.
            break;
        case 'unsuspend':
            $messages = block_meetinghouse_admin_process_status_change(0); // 0 = active.
            break;
    }
}

// Get data for the page.
$allcourses = block_meetinghouse_admin_get_all_courses();
$allroles = block_meetinghouse_admin_get_program_roles();
$syscontext = context_system::instance();
$activetab = optional_param('tab', 'roles', PARAM_ALPHA);

// Selected courses for loading enrollments.
$selectedcourses = optional_param_array('courseids', [], PARAM_INT);
$selecteduser = optional_param('userid', 0, PARAM_INT);

echo $OUTPUT->header();

// Show messages.
foreach ($messages as $msg) {
    $type = $msg['type'] ?? 'info';
    echo $OUTPUT->notification($msg['text'], $type);
}

// Navigation tabs.
$tabs = [
    'roles' => get_string('tab_bulk_roles', 'block_meetinghouse_admin'),
    'enrol' => get_string('tab_multi_enrol', 'block_meetinghouse_admin'),
    'status' => get_string('tab_student_status', 'block_meetinghouse_admin'),
];

echo '<ul class="nav nav-tabs mb-4" role="tablist">';
foreach ($tabs as $id => $label) {
    $active = ($id === $activetab) ? ' active' : '';
    echo '<li class="nav-item" role="presentation">';
    // Moodle 4.4 and 4.5 ship Bootstrap 4 (data-toggle); 5.x ships Bootstrap 5 (data-bs-toggle).
    echo '<a class="nav-link' . $active . '" data-toggle="tab" data-bs-toggle="tab" href="#tab-' . $id . '" '
        . 'role="tab">' . $label . '</a>';
    echo '</li>';
}
echo '</ul>';

echo '<div class="tab-content">';

// TAB 1: Bulk Role Change.
$active1 = ($activetab === 'roles') ? ' show active' : '';
echo '<div class="tab-pane fade' . $active1 . '" id="tab-roles" role="tabpanel">';

echo '<div class="card mb-4"><div class="card-body">';
echo '<h5 class="card-title">' . get_string('bulk_role_change', 'block_meetinghouse_admin') . '</h5>';
echo '<p class="text-muted small">' . get_string('bulk_role_desc', 'block_meetinghouse_admin') . '</p>';

// Step 1: Select courses.
echo '<form method="post" action="">';
echo '<input type="hidden" name="tab" value="roles">';
echo '<div class="mb-3">';
echo '<label class="form-label fw-bold">' . get_string('select_courses', 'block_meetinghouse_admin') . '</label>';
echo '<select name="courseids[]" multiple class="form-select" size="8" id="role-course-select">';
foreach ($allcourses as $c) {
    $sel = in_array($c->id, $selectedcourses) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $sel . '>' . get_string('course_with_shortname', 'block_meetinghouse_admin', [
        'shortname' => format_string($c->shortname, true, ['context' => $syscontext]),
        'fullname' => format_string($c->fullname, true, ['context' => $syscontext]),
    ]) . '</option>';
}
echo '</select>';
echo '<div class="form-text">' . get_string('hold_ctrl', 'block_meetinghouse_admin') . '</div>';
echo '</div>';
echo '<button type="submit" class="btn btn-outline-primary btn-sm">'
    . get_string('load_enrollments', 'block_meetinghouse_admin') . '</button>';
echo '</form>';

// Step 2: Show enrollments if courses selected.
if (!empty($selectedcourses) && $activetab === 'roles') {
    $enrollments = block_meetinghouse_admin_get_enrollments_for_courses($selectedcourses);

    if (empty($enrollments)) {
        echo '<div class="alert alert-info mt-3">'
            . get_string('no_enrollments', 'block_meetinghouse_admin') . '</div>';
    } else {
        echo '<form method="post" action="" class="mt-4">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="changerole">';
        echo '<input type="hidden" name="tab" value="roles">';
        // Preserve course selection.
        foreach ($selectedcourses as $cid) {
            echo '<input type="hidden" name="courseids[]" value="' . $cid . '">';
        }

        echo '<div class="d-flex align-items-center gap-3 mb-3">';
        echo '<div>';
        echo '<label class="form-label fw-bold mb-1">'
            . get_string('new_role', 'block_meetinghouse_admin') . '</label>';
        echo '<select name="newroleid" class="form-select form-select-sm" required>';
        echo '<option value="">' . get_string('choose_role', 'block_meetinghouse_admin') . '</option>';
        foreach ($allroles as $r) {
            echo '<option value="' . $r->id . '">' . get_string(
                'role_with_shortname',
                'block_meetinghouse_admin',
                ['name' => role_get_name($r), 'shortname' => s($r->shortname)]
            ) . '</option>';
        }
        echo '</select>';
        echo '</div>';
        echo '<div class="pt-4">';
        echo '<button type="submit" class="btn btn-primary btn-sm">'
            . get_string('apply_role_change', 'block_meetinghouse_admin') . '</button>';
        echo '</div>';
        echo '</div>';

        echo '<div class="table-responsive">';
        echo '<table class="table table-sm table-hover">';
        echo '<thead><tr>';
        echo '<th><input type="checkbox" id="select-all-roles" title="' . s(get_string('selectall'))
            . '" aria-label="' . s(get_string('selectall')) . '"></th>';
        echo '<th>' . get_string('user') . '</th>';
        echo '<th>' . get_string('email') . '</th>';
        echo '<th>' . get_string('course') . '</th>';
        echo '<th>' . get_string('role') . '</th>';
        echo '<th>' . get_string('status') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($enrollments as $e) {
            $statusclass = ($e->status == 0) ? 'text-success' : 'text-muted';
            $statustext = ($e->status == 0)
                ? get_string('active', 'block_meetinghouse_admin')
                : get_string('suspended', 'block_meetinghouse_admin');

            echo '<tr>';
            echo '<td><input type="checkbox" name="enrolids[]" value="'
                . $e->userid . '-' . $e->courseid . '-' . $e->roleid . '"></td>';
            echo '<td>' . s(fullname($e)) . '</td>';
            echo '<td class="small text-muted">' . s($e->email) . '</td>';
            echo '<td>' . format_string($e->shortname, true, ['context' => $syscontext]) . '</td>';
            echo '<td><span class="badge bg-secondary">' . role_get_name($e->roleobj) . '</span></td>';
            echo '<td><span class="' . $statusclass . '">' . $statustext . '</span></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
        echo '</form>';
    }
}

echo '</div></div>'; // End card.
echo '</div>'; // End tab-roles.

// TAB 2: Multi-Course Enrollment.
$active2 = ($activetab === 'enrol') ? ' show active' : '';
echo '<div class="tab-pane fade' . $active2 . '" id="tab-enrol" role="tabpanel">';

echo '<div class="card mb-4"><div class="card-body">';
echo '<h5 class="card-title">' . get_string('multi_course_enrol', 'block_meetinghouse_admin') . '</h5>';
echo '<p class="text-muted small">' . get_string('multi_enrol_desc', 'block_meetinghouse_admin') . '</p>';

echo '<form method="post" action="">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="enrol">';
echo '<input type="hidden" name="tab" value="enrol">';

// User search.
echo '<div class="mb-3">';
echo '<label class="form-label fw-bold">' . get_string('select_user', 'block_meetinghouse_admin') . '</label>';
$allusers = block_meetinghouse_admin_get_all_users();
echo '<select name="userid" class="form-select" required id="enrol-user-select">';
echo '<option value="">' . get_string('choose_user', 'block_meetinghouse_admin') . '</option>';
foreach ($allusers as $u) {
    $sel = ($u->id == $selecteduser) ? ' selected' : '';
    echo '<option value="' . $u->id . '"' . $sel . '>' . get_string(
        'user_with_email',
        'block_meetinghouse_admin',
        ['name' => s(fullname($u)), 'email' => s($u->email)]
    ) . '</option>';
}
echo '</select>';
echo '</div>';

// Course selection.
echo '<div class="mb-3">';
echo '<label class="form-label fw-bold">' . get_string('select_courses', 'block_meetinghouse_admin') . '</label>';
echo '<select name="courseids[]" multiple class="form-select" size="8" required>';
foreach ($allcourses as $c) {
    echo '<option value="' . $c->id . '">' . get_string('course_with_shortname', 'block_meetinghouse_admin', [
        'shortname' => format_string($c->shortname, true, ['context' => $syscontext]),
        'fullname' => format_string($c->fullname, true, ['context' => $syscontext]),
    ]) . '</option>';
}
echo '</select>';
echo '<div class="form-text">' . get_string('hold_ctrl', 'block_meetinghouse_admin') . '</div>';
echo '</div>';

// Role selection.
echo '<div class="mb-3">';
echo '<label class="form-label fw-bold">' . get_string('role') . '</label>';
echo '<select name="roleid" class="form-select" required>';
echo '<option value="">' . get_string('choose_role', 'block_meetinghouse_admin') . '</option>';
foreach ($allroles as $r) {
    echo '<option value="' . $r->id . '">' . get_string(
        'role_with_shortname',
        'block_meetinghouse_admin',
        ['name' => role_get_name($r), 'shortname' => s($r->shortname)]
    ) . '</option>';
}
echo '</select>';
echo '</div>';

echo '<button type="submit" class="btn btn-primary">'
    . get_string('enrol_user', 'block_meetinghouse_admin') . '</button>';
echo '</form>';

echo '</div></div>'; // End card.
echo '</div>'; // End tab-enrol.

// TAB 3: Student Status (Active / Suspended).
$active3 = ($activetab === 'status') ? ' show active' : '';
echo '<div class="tab-pane fade' . $active3 . '" id="tab-status" role="tabpanel">';

echo '<div class="card mb-4"><div class="card-body">';
echo '<h5 class="card-title">' . get_string('student_status', 'block_meetinghouse_admin') . '</h5>';
echo '<p class="text-muted small">' . get_string('student_status_desc', 'block_meetinghouse_admin') . '</p>';

// Step 1: Select courses.
echo '<form method="post" action="">';
echo '<input type="hidden" name="tab" value="status">';
echo '<div class="mb-3">';
echo '<label class="form-label fw-bold">' . get_string('select_courses', 'block_meetinghouse_admin') . '</label>';
echo '<select name="courseids[]" multiple class="form-select" size="8">';
foreach ($allcourses as $c) {
    $sel = in_array($c->id, $selectedcourses) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $sel . '>' . get_string('course_with_shortname', 'block_meetinghouse_admin', [
        'shortname' => format_string($c->shortname, true, ['context' => $syscontext]),
        'fullname' => format_string($c->fullname, true, ['context' => $syscontext]),
    ]) . '</option>';
}
echo '</select>';
echo '<div class="form-text">' . get_string('hold_ctrl', 'block_meetinghouse_admin') . '</div>';
echo '</div>';
echo '<button type="submit" class="btn btn-outline-primary btn-sm">'
    . get_string('load_enrollments', 'block_meetinghouse_admin') . '</button>';
echo '</form>';

// Step 2: Show students with status.
if (!empty($selectedcourses) && $activetab === 'status') {
    $enrollments = block_meetinghouse_admin_get_enrollments_for_courses($selectedcourses);

    if (empty($enrollments)) {
        echo '<div class="alert alert-info mt-3">'
            . get_string('no_enrollments', 'block_meetinghouse_admin') . '</div>';
    } else {
        // Suspend form.
        echo '<div class="d-flex gap-2 mt-4 mb-3">';

        echo '<form method="post" action="" class="d-inline">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="suspend">';
        echo '<input type="hidden" name="tab" value="status">';
        foreach ($selectedcourses as $cid) {
            echo '<input type="hidden" name="courseids[]" value="' . $cid . '">';
        }
        echo '<input type="hidden" name="selected_ueids" value="" id="suspend-ueids">';
        echo '<button type="submit" class="btn btn-warning btn-sm" data-mh-collect="suspend-ueids">'
            . get_string('set_former', 'block_meetinghouse_admin') . '</button>';
        echo '</form>';

        echo '<form method="post" action="" class="d-inline">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="unsuspend">';
        echo '<input type="hidden" name="tab" value="status">';
        foreach ($selectedcourses as $cid) {
            echo '<input type="hidden" name="courseids[]" value="' . $cid . '">';
        }
        echo '<input type="hidden" name="selected_ueids" value="" id="unsuspend-ueids">';
        echo '<button type="submit" class="btn btn-success btn-sm" data-mh-collect="unsuspend-ueids">'
            . get_string('set_current', 'block_meetinghouse_admin') . '</button>';
        echo '</form>';

        echo '</div>';

        echo '<div class="table-responsive">';
        echo '<table class="table table-sm table-hover">';
        echo '<thead><tr>';
        echo '<th><input type="checkbox" id="select-all-status" title="' . s(get_string('selectall'))
            . '" aria-label="' . s(get_string('selectall')) . '"></th>';
        echo '<th>' . get_string('user') . '</th>';
        echo '<th>' . get_string('email') . '</th>';
        echo '<th>' . get_string('course') . '</th>';
        echo '<th>' . get_string('role') . '</th>';
        echo '<th>' . get_string('status') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($enrollments as $e) {
            if ($e->status == 0) {
                $badge = '<span class="badge bg-success">'
                    . get_string('current_student_label', 'block_meetinghouse_admin') . '</span>';
            } else {
                $badge = '<span class="badge bg-secondary">'
                    . get_string('former_student_label', 'block_meetinghouse_admin') . '</span>';
            }

            echo '<tr>';
            echo '<td><input type="checkbox" class="status-check" name="ueids[]" value="'
                . $e->ueid . '"></td>';
            echo '<td>' . s(fullname($e)) . '</td>';
            echo '<td class="small text-muted">' . s($e->email) . '</td>';
            echo '<td>' . format_string($e->shortname, true, ['context' => $syscontext]) . '</td>';
            echo '<td>' . role_get_name($e->roleobj) . '</td>';
            echo '<td>' . $badge . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
    }
}

echo '</div></div>'; // End card.
echo '</div>'; // End tab-status.

echo '</div>'; // End tab-content.

// Select-all boxes and status form collection.
$PAGE->requires->js_call_amd('block_meetinghouse_admin/manage_enrollments', 'init');

echo $OUTPUT->footer();

// Helper functions.

/**
 * Every course except the site course, by short name.
 *
 * @return array Course records
 */
function block_meetinghouse_admin_get_all_courses(): array {
    global $DB;
    return $DB->get_records_select(
        'course',
        'id != :siteid',
        ['siteid' => SITEID],
        'shortname ASC',
        'id, shortname, fullname, category'
    );
}

/**
 * The program and standard roles the page offers.
 *
 * @return array Role records
 */
function block_meetinghouse_admin_get_program_roles(): array {
    global $DB;
    // Get our custom roles plus standard roles.
    $roles = $DB->get_records_select(
        'role',
        "shortname IN ('pm_student', 'pm_teacher', 'pm_coordinator', 'pm_client',
                        'student', 'teacher', 'editingteacher', 'manager',
                        'coursecreator', 'noneditingteacher')",
        null,
        'sortorder ASC'
    );
    return $roles;
}

/**
 * Active users other than the guest, by last name.
 *
 * @return array User records
 */
function block_meetinghouse_admin_get_all_users(): array {
    global $DB;
    // The fullname() call needs every name field, or it raises a developer notice.
    $namefields = implode(', ', \core_user\fields::get_name_fields());
    return $DB->get_records_select(
        'user',
        'deleted = 0 AND suspended = 0 AND id > 1',
        null,
        'lastname ASC, firstname ASC',
        'id, ' . $namefields . ', email, username'
    );
}

/**
 * Enrollments and role assignments in the given courses.
 *
 * @param array $courseids Course ids
 * @return array Enrollment records
 */
function block_meetinghouse_admin_get_enrollments_for_courses(array $courseids): array {
    global $DB;

    if (empty($courseids)) {
        return [];
    }

    [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cid');

    $uid = $DB->sql_concat('ue.id', "'-'", 'ra.id');
    // The fullname() call needs every name field, or it raises a developer notice.
    $namefields = implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));

    $sql = "SELECT {$uid} AS uid,
                   ue.id AS ueid,
                   u.id AS userid, {$namefields}, u.email,
                   c.id AS courseid, c.shortname,
                   r.id AS roleid, r.shortname AS roleshortname,
                   ue.status
              FROM {user_enrolments} ue
              JOIN {enrol} e ON e.id = ue.enrolid
              JOIN {user} u ON u.id = ue.userid
              JOIN {course} c ON c.id = e.courseid
              JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :ctxlevel
              JOIN {role_assignments} ra ON ra.userid = u.id AND ra.contextid = ctx.id
              JOIN {role} r ON r.id = ra.roleid
             WHERE e.courseid {$insql}
               AND u.deleted = 0
          ORDER BY c.shortname ASC, u.lastname ASC, u.firstname ASC";

    $params['ctxlevel'] = CONTEXT_COURSE;
    $records = $DB->get_records_sql($sql, $params);

    // Attach role objects for display.
    $rolecache = [];
    foreach ($records as $rec) {
        if (!isset($rolecache[$rec->roleid])) {
            $rolecache[$rec->roleid] = $DB->get_record('role', ['id' => $rec->roleid]);
        }
        $rec->roleobj = $rolecache[$rec->roleid];
    }

    return $records;
}

/**
 * Apply the bulk role change submitted on tab 1.
 *
 * @return array Messages, each with type and text
 */
function block_meetinghouse_admin_process_role_change(): array {
    global $DB;

    $enrolids = optional_param_array('enrolids', [], PARAM_RAW);
    $newroleid = required_param('newroleid', PARAM_INT);
    $messages = [];
    $count = 0;

    if (empty($enrolids)) {
        return [['type' => 'warning', 'text' => get_string('no_users_selected', 'block_meetinghouse_admin')]];
    }

    // Validate role.
    $newrole = $DB->get_record('role', ['id' => $newroleid]);
    if (!$newrole) {
        return [['type' => 'error', 'text' => get_string('invalid_role', 'block_meetinghouse_admin')]];
    }

    foreach ($enrolids as $entry) {
        // Format: userid-courseid-oldroleid.
        $parts = explode('-', $entry);
        if (count($parts) !== 3) {
            continue;
        }

        $userid = (int)$parts[0];
        $courseid = (int)$parts[1];
        $oldroleid = (int)$parts[2];

        $context = context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            continue;
        }

        // Remove old role assignment.
        role_unassign($oldroleid, $userid, $context->id);

        // Assign new role.
        role_assign($newroleid, $userid, $context->id);

        $count++;
    }

    if ($count > 0) {
        $messages[] = [
            'type' => 'success',
            'text' => get_string('roles_changed', 'block_meetinghouse_admin', [
                'count' => $count,
                'role' => role_get_name($newrole),
            ]),
        ];
    }

    return $messages;
}

/**
 * Apply the multi-course enrollment submitted on tab 2.
 *
 * @return array Messages, each with type and text
 */
function block_meetinghouse_admin_process_enrolment(): array {
    global $DB;

    $userid = required_param('userid', PARAM_INT);
    $courseids = optional_param_array('courseids', [], PARAM_INT);
    $roleid = required_param('roleid', PARAM_INT);
    $messages = [];
    $count = 0;

    if (empty($courseids)) {
        return [['type' => 'warning', 'text' => get_string('no_courses_selected', 'block_meetinghouse_admin')]];
    }

    $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
    if (!$user) {
        return [['type' => 'error', 'text' => get_string('invalid_user', 'block_meetinghouse_admin')]];
    }

    $role = $DB->get_record('role', ['id' => $roleid]);
    if (!$role) {
        return [['type' => 'error', 'text' => get_string('invalid_role', 'block_meetinghouse_admin')]];
    }

    $enrolplugin = enrol_get_plugin('manual');
    if (!$enrolplugin) {
        return [['type' => 'error', 'text' => get_string('manualenrolunavailable', 'block_meetinghouse_admin')]];
    }

    foreach ($courseids as $courseid) {
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            continue;
        }

        // Get or create manual enrolment instance.
        $instances = $DB->get_records('enrol', [
            'courseid' => $courseid,
            'enrol' => 'manual',
        ], 'id ASC');

        $instance = reset($instances);
        if (!$instance) {
            // Create manual enrolment instance.
            $instanceid = $enrolplugin->add_instance($course);
            $instance = $DB->get_record('enrol', ['id' => $instanceid]);
        }

        // Check if already enrolled.
        $existing = $DB->get_record('user_enrolments', [
            'enrolid' => $instance->id,
            'userid' => $userid,
        ]);

        if ($existing) {
            // Already enrolled: the chosen role is added and the roles they
            // hold stay. Taking a role away is the Bulk Role Change tab's job,
            // where the operator sees which one goes.
            $context = context_course::instance($courseid);
            role_assign($roleid, $userid, $context->id);

            // Unsuspend if suspended.
            if ($existing->status == 1) {
                $enrolplugin->update_user_enrol($instance, (int) $existing->userid, ENROL_USER_ACTIVE);
            }
        } else {
            // New enrolment.
            $enrolplugin->enrol_user($instance, $userid, $roleid);
        }

        $count++;
    }

    // A school role reaches nothing until Manage schools names the school.
    if (
        $count > 0 && in_array($role->shortname, ['pm_coordinator', 'pm_client', 'pm_leadteacher'], true)
            && class_exists('\\local_meetinghouse_transcript\\tenant_manager')
            && !\local_meetinghouse_transcript\tenant_manager::get_user_tenants((int) $userid)
    ) {
        $messages[] = [
            'type' => 'warning',
            'text' => get_string('enrol_noschool_warning', 'block_meetinghouse_admin', [
                'user' => s(fullname($user)),
                'url' => (new moodle_url('/local/meetinghouse_transcript/tenants.php'))->out(),
            ]),
        ];
    }

    if ($count > 0) {
        $messages[] = [
            'type' => 'success',
            'text' => get_string('users_enrolled', 'block_meetinghouse_admin', [
                'user' => s(fullname($user)),
                'count' => $count,
                'role' => role_get_name($role),
            ]),
        ];
    }

    return $messages;
}

/**
 * Set the status of the selected enrollments, submitted on tab 3.
 *
 * @param int $newstatus New enrollment status
 * @return array Messages, each with type and text
 */
function block_meetinghouse_admin_process_status_change(int $newstatus): array {
    global $DB;

    $ueidsraw = optional_param('selected_ueids', '', PARAM_RAW);
    $messages = [];

    if (empty($ueidsraw)) {
        return [['type' => 'warning', 'text' => get_string('no_users_selected', 'block_meetinghouse_admin')]];
    }

    $ueids = array_filter(array_map('intval', explode(',', $ueidsraw)));
    $count = 0;
    $synced = 0;

    foreach ($ueids as $ueid) {
        $ue = $DB->get_record('user_enrolments', ['id' => $ueid]);
        if (!$ue) {
            continue;
        }
        $instance = $DB->get_record('enrol', ['id' => $ue->enrolid]);
        $plugin = $instance ? enrol_get_plugin($instance->enrol) : null;
        if (!$plugin) {
            continue;
        }
        // Cohort sync turns this enrolment back on at its next run, so the mark
        // would quietly undo itself. Say so instead of pretending.
        if ($newstatus == ENROL_USER_SUSPENDED && $instance->enrol === 'cohort') {
            $synced++;
            continue;
        }

        $plugin->update_user_enrol($instance, (int) $ue->userid, $newstatus);
        $count++;
    }

    if ($synced > 0) {
        $messages[] = [
            'type' => 'warning',
            'text' => get_string('status_cohortsynced', 'block_meetinghouse_admin', $synced),
        ];
    }

    if ($count > 0) {
        $statuslabel = ($newstatus == 1)
            ? get_string('former_student_label', 'block_meetinghouse_admin')
            : get_string('current_student_label', 'block_meetinghouse_admin');

        $messages[] = [
            'type' => 'success',
            'text' => get_string('status_changed', 'block_meetinghouse_admin', [
                'count' => $count,
                'status' => $statuslabel,
            ]),
        ];
    }

    return $messages;
}
