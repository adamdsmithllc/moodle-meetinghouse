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
 * Bulk enrol every member of a cohort into a course, optionally adding them all to a course-level group.
 *
 * Flow:
 *   1. GET                 - empty form.
 *   2. POST action=preview - validate, show preview + confirm button.
 *   3. POST action=execute - commit, show result, redirect with
 *                            success notice.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\bulk_enrol_engine;

require_login();
$syscontext = context_system::instance();
require_capability('moodle/site:config', $syscontext);

$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php'));
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('bulk_enrol_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('bulk_enrol_title', 'block_meetinghouse_admin'));
$PAGE->set_pagelayout('admin');

$action = optional_param('action', '', PARAM_ALPHA);

// Inputs (read once so preview and execute branches use identical values).
$cohortid       = optional_param('cohortid', 0, PARAM_INT);
$courseid       = optional_param('courseid', 0, PARAM_INT);
$roleid         = optional_param('roleid', 0, PARAM_INT);
$groupchoice    = optional_param('groupchoice', 'none', PARAM_ALPHA);
$existinggroup  = optional_param('existinggroupid', 0, PARAM_INT);
$newgroupname   = trim(optional_param('newgroupname', '', PARAM_TEXT));

// Translate the form's groupchoice radio into the engine's group ID.
$enginegroupid = bulk_enrol_engine::GROUP_NONE;
if ($groupchoice === 'existing' && $existinggroup > 0) {
    $enginegroupid = $existinggroup;
} else if ($groupchoice === 'new' && $newgroupname !== '') {
    $enginegroupid = bulk_enrol_engine::GROUP_NEW;
}

// Process execute first so we redirect on success.
if ($action === 'execute' && confirm_sesskey()) {
    $result = bulk_enrol_engine::execute(
        $cohortid,
        $courseid,
        $roleid,
        $enginegroupid,
        $newgroupname
    );

    if ($result->ok) {
        $msg = get_string('be_success', 'block_meetinghouse_admin', (object) [
            'enrolled'      => $result->will_enrol,
            'already'       => $result->already_enrolled,
            'group_added'   => $result->will_add_to_group,
            'cohort'        => format_string($result->cohort->name),
            'course'        => format_string($result->course->fullname),
        ]);
        if (!empty($result->group_target->id) && class_exists('\\local_meetinghouse_hub\\class_register')) {
            $missing = \local_meetinghouse_hub\class_register::missing_notice((int) $result->group_target->id);
            if ($missing !== '') {
                \core\notification::warning($missing);
            }
        }
        redirect(
            new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php'),
            $msg,
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    // Fall through to the page render below; we'll show the errors.
}

// Page render.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('bulk_enrol_title', 'block_meetinghouse_admin'), 3);
echo html_writer::tag(
    'p',
    get_string('bulk_enrol_description', 'block_meetinghouse_admin'),
    ['class' => 'text-muted']
);

// Show execute errors if we landed here from a failed execute.
if ($action === 'execute' && isset($result) && !$result->ok) {
    echo $OUTPUT->notification(
        get_string('be_failed', 'block_meetinghouse_admin') . ' '
        . implode(' ', $result->errors),
        'error'
    );
}

// Build pickers.
$cohorts = $DB->get_records_sql(
    "SELECT c.id, c.name, c.idnumber,
            (SELECT COUNT(1) FROM {cohort_members} cm WHERE cm.cohortid = c.id) AS members
       FROM {cohort} c
      WHERE c.visible = 1
   ORDER BY c.name ASC"
);

$courses = $DB->get_records_select(
    'course',
    'id != :siteid AND visible = 1',
    ['siteid' => SITEID],
    'shortname ASC',
    'id, shortname, fullname'
);

// Roles: every role that can be assigned at the course context.
$roles = $DB->get_records_sql(
    "SELECT r.id, r.shortname, r.name
       FROM {role} r
       JOIN {role_context_levels} rcl ON rcl.roleid = r.id
      WHERE rcl.contextlevel = :clvl
   ORDER BY r.sortorder ASC",
    ['clvl' => CONTEXT_COURSE]
);
// Default selection: student.
$studentdefault = 0;
foreach ($roles as $r) {
    if ($r->shortname === 'student') {
        $studentdefault = (int) $r->id;
        break;
    }
}

// Existing groups in destination course (only relevant once a course
// is picked - re-rendered via form GET round-trips).
$existinggroups = [];
if ($courseid > 0) {
    $existinggroups = $DB->get_records(
        'groups',
        ['courseid' => $courseid],
        'name ASC',
        'id, name'
    );
}

// Decide branch: preview vs blank form.
$showpreview = ($action === 'preview' && confirm_sesskey()
    && $cohortid > 0 && $courseid > 0 && $roleid > 0);

if ($showpreview) {
    $plan = bulk_enrol_engine::preview(
        $cohortid,
        $courseid,
        $roleid,
        $enginegroupid,
        $newgroupname
    );
    block_meetinghouse_admin_bulk_enrol_render_preview(
        $plan,
        $cohortid,
        $courseid,
        $roleid,
        $groupchoice,
        $existinggroup,
        $newgroupname
    );
} else {
    block_meetinghouse_admin_bulk_enrol_render_form($cohorts, $courses, $roles, $existinggroups, [
        'cohortid'        => $cohortid,
        'courseid'        => $courseid,
        'roleid'          => $roleid ?: $studentdefault,
        'groupchoice'     => $groupchoice,
        'existinggroupid' => $existinggroup,
        'newgroupname'    => $newgroupname,
    ]);
}

echo $OUTPUT->footer();


// Renderers.

/**
 * Print the bulk enrolment form.
 *
 * @param array $cohorts Cohort records with a members count
 * @param array $courses Course records
 * @param array $roles Role records
 * @param array $existinggroups Groups of the chosen course
 * @param array $current Values to preselect
 * @return void
 */
function block_meetinghouse_admin_bulk_enrol_render_form(
    array $cohorts,
    array $courses,
    array $roles,
    array $existinggroups,
    array $current
): void {
    global $OUTPUT, $PAGE;

    $url = new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php');

    echo '<form method="post" action="' . $url->out(false) . '" class="mt-3">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="preview">';
    echo '<div class="card"><div class="card-body">';

    // Cohort.
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">'
        . get_string('be_label_cohort', 'block_meetinghouse_admin') . '</label>';
    echo '<select name="cohortid" class="form-select" required>';
    echo '<option value="">'
        . get_string('be_choose_cohort', 'block_meetinghouse_admin') . '</option>';
    foreach ($cohorts as $c) {
        $sel = ((int) $current['cohortid'] === (int) $c->id) ? ' selected' : '';
        $label = format_string($c->name) . ' (' . (int) $c->members . ')';
        echo '<option value="' . (int) $c->id . '"' . $sel . '>'
            . $label . '</option>';
    }
    echo '</select>';
    echo '</div>';

    // Course.
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">'
        . get_string('be_label_course', 'block_meetinghouse_admin') . '</label>';
    // A change does a GET to the same page with courseid set - this
    // re-renders the form with the existing-groups dropdown populated
    // for the freshly-picked course. Carries cohortid, roleid, and
    // group-choice forward so the rest of the form survives.
    $PAGE->requires->js_call_amd('block_meetinghouse_admin/bulk_enrol_cohort', 'init');
    echo '<select name="courseid" id="be-courseid" class="form-select" required>';
    echo '<option value="">'
        . get_string('be_choose_course', 'block_meetinghouse_admin') . '</option>';
    foreach ($courses as $c) {
        $sel = ((int) $current['courseid'] === (int) $c->id) ? ' selected' : '';
        $label = s($c->shortname) . ' - ' . format_string($c->fullname);
        echo '<option value="' . (int) $c->id . '"' . $sel . '>'
            . $label . '</option>';
    }
    echo '</select>';
    echo '<small class="text-muted">'
        . get_string('be_course_hint', 'block_meetinghouse_admin') . '</small>';
    echo '</div>';

    // Role.
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">'
        . get_string('be_label_role', 'block_meetinghouse_admin') . '</label>';
    echo '<select name="roleid" class="form-select" required>';
    foreach ($roles as $r) {
        $sel = ((int) $current['roleid'] === (int) $r->id) ? ' selected' : '';
        $label = $r->name !== '' ? format_string($r->name) : s($r->shortname);
        echo '<option value="' . (int) $r->id . '"' . $sel . '>'
            . get_string('role_with_shortname', 'block_meetinghouse_admin', ['name' => $label, 'shortname' => s($r->shortname)])
            . '</option>';
    }
    echo '</select>';
    echo '</div>';

    // Group choice.
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">'
        . get_string('be_label_group', 'block_meetinghouse_admin') . '</label>';

    $choices = [
        'none'     => get_string('be_group_none', 'block_meetinghouse_admin'),
        'existing' => get_string('be_group_existing', 'block_meetinghouse_admin'),
        'new'      => get_string('be_group_new', 'block_meetinghouse_admin'),
    ];
    foreach ($choices as $val => $label) {
        $checked = ($current['groupchoice'] === $val) ? ' checked' : '';
        echo '<div class="form-check">';
        echo '<input class="form-check-input" type="radio" name="groupchoice" '
            . 'value="' . s($val) . '" id="gc_' . s($val) . '"' . $checked . '>';
        echo '<label class="form-check-label" for="gc_' . s($val) . '">'
            . s($label) . '</label>';
        echo '</div>';
    }

    // Existing group dropdown - only meaningful once a course is picked.
    if (!empty($existinggroups)) {
        echo '<div class="ms-4 mt-2">';
        echo '<label class="form-label small">'
            . get_string('be_label_existing_group', 'block_meetinghouse_admin') . '</label>';
        echo '<select name="existinggroupid" class="form-select form-select-sm" '
            . 'style="max-width:400px">';
        echo '<option value="0">'
            . get_string('be_choose_group', 'block_meetinghouse_admin') . '</option>';
        foreach ($existinggroups as $g) {
            $sel = ((int) $current['existinggroupid'] === (int) $g->id) ? ' selected' : '';
            echo '<option value="' . (int) $g->id . '"' . $sel . '>'
                . format_string($g->name) . '</option>';
        }
        echo '</select>';
        echo '</div>';
    } else if ((int) $current['courseid'] > 0) {
        echo '<div class="ms-4 mt-2 small text-muted">'
            . get_string('be_no_existing_groups', 'block_meetinghouse_admin')
            . '</div>';
    }

    // New-group name.
    echo '<div class="ms-4 mt-2">';
    echo '<label class="form-label small">'
        . get_string('be_label_new_group_name', 'block_meetinghouse_admin') . '</label>';
    echo '<input type="text" name="newgroupname" class="form-control form-control-sm" '
        . 'style="max-width:400px" maxlength="254" '
        . 'value="' . s($current['newgroupname']) . '">';
    echo '</div>';

    echo '</div>';

    echo '<div class="mt-3">';
    echo '<button type="submit" class="btn btn-primary">'
        . get_string('be_btn_preview', 'block_meetinghouse_admin') . '</button>';
    echo '</div>';

    echo '</div></div>'; // Closes card-body, then card.
    echo '</form>';
}

/**
 * Print the preview of a bulk enrolment plan with its confirm form.
 *
 * @param stdClass $plan Plan from bulk_enrol_engine::preview()
 * @param int $cohortid Cohort id
 * @param int $courseid Course id
 * @param int $roleid Role id
 * @param string $groupchoice Group choice from the form
 * @param int $existinggroup Chosen existing group id
 * @param string $newgroupname Name for a new group
 * @return void
 */
function block_meetinghouse_admin_bulk_enrol_render_preview(
    stdClass $plan,
    int $cohortid,
    int $courseid,
    int $roleid,
    string $groupchoice,
    int $existinggroup,
    string $newgroupname
): void {
    global $OUTPUT;

    if (!$plan->ok) {
        echo $OUTPUT->notification(
            implode(' | ', $plan->errors),
            'error'
        );
        // Render the back link.
        $back = new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php');
        echo html_writer::link(
            $back,
            get_string('be_btn_back', 'block_meetinghouse_admin'),
            ['class' => 'btn btn-secondary mt-2']
        );
        return;
    }

    foreach ($plan->warnings as $w) {
        echo $OUTPUT->notification($w, 'warning');
    }

    // Summary card.
    echo '<div class="card mb-3"><div class="card-body">';
    echo '<h4 class="card-title">'
        . get_string('be_preview_heading', 'block_meetinghouse_admin') . '</h4>';
    echo '<dl class="row mb-0">';
    echo '<dt class="col-sm-3">' . get_string('be_label_cohort', 'block_meetinghouse_admin') . '</dt>';
    echo '<dd class="col-sm-9">' . format_string($plan->cohort->name) . '</dd>';
    echo '<dt class="col-sm-3">' . get_string('be_label_course', 'block_meetinghouse_admin') . '</dt>';
    echo '<dd class="col-sm-9">' . s($plan->course->shortname) . ' - '
        . format_string($plan->course->fullname) . '</dd>';
    echo '<dt class="col-sm-3">' . get_string('be_label_role', 'block_meetinghouse_admin') . '</dt>';
    echo '<dd class="col-sm-9">'
        . s($plan->role->name !== '' ? $plan->role->name : $plan->role->shortname)
        . ' (' . s($plan->role->shortname) . ')</dd>';
    echo '<dt class="col-sm-3">' . get_string('be_label_group', 'block_meetinghouse_admin') . '</dt>';
    echo '<dd class="col-sm-9">';
    if ($plan->group_action === 'none') {
        echo get_string('be_group_none', 'block_meetinghouse_admin');
    } else if ($plan->group_action === 'create') {
        echo get_string(
            'be_will_create_group',
            'block_meetinghouse_admin',
            format_string($plan->group_target->name)
        );
    } else {
        echo get_string(
            'be_will_use_group',
            'block_meetinghouse_admin',
            format_string($plan->group_target->name)
        );
    }
    echo '</dd>';
    echo '</dl>';
    echo '</div></div>';

    // Counts.
    $rows = [
        get_string('be_count_total', 'block_meetinghouse_admin') => $plan->members,
        get_string('be_count_will_enrol', 'block_meetinghouse_admin') => $plan->will_enrol,
        get_string('be_count_already_enrolled', 'block_meetinghouse_admin') => $plan->already_enrolled,
    ];
    if ($plan->group_action !== 'none') {
        $rows[get_string(
            'be_count_will_add_group',
            'block_meetinghouse_admin'
        )] = $plan->will_add_to_group;
        $rows[get_string(
            'be_count_already_in_group',
            'block_meetinghouse_admin'
        )] = $plan->already_in_group;
    }

    echo '<table class="table table-sm" style="max-width:480px">';
    foreach ($rows as $label => $value) {
        echo '<tr><th class="small">' . s($label) . '</th>'
            . '<td class="text-end fw-bold">' . (int) $value . '</td></tr>';
    }
    echo '</table>';

    // User table - alphabetized firstname then lastname.
    echo '<details class="mb-3"><summary class="small text-muted">'
        . get_string(
            'be_show_users',
            'block_meetinghouse_admin',
            count($plan->users)
        )
        . '</summary>';
    echo '<table class="table table-sm table-striped mt-2">';
    echo '<thead><tr>';
    echo '<th>' . get_string('be_col_user', 'block_meetinghouse_admin') . '</th>';
    echo '<th>' . get_string('be_col_email', 'block_meetinghouse_admin') . '</th>';
    echo '<th>' . get_string('be_col_enrol_status', 'block_meetinghouse_admin') . '</th>';
    if ($plan->group_action !== 'none') {
        echo '<th>' . get_string('be_col_group_status', 'block_meetinghouse_admin') . '</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($plan->users as $u) {
        echo '<tr>';
        echo '<td>' . s($u->fullname);
        if ($u->suspended) {
            echo ' <span class="badge text-bg-warning">'
                . get_string('be_suspended_badge', 'block_meetinghouse_admin') . '</span>';
        }
        echo '</td>';
        echo '<td class="small text-muted">' . s($u->email) . '</td>';
        echo '<td class="small">';
        echo $u->already_enrolled
            ? '<span class="text-muted">' . get_string('be_already', 'block_meetinghouse_admin') . '</span>'
            : '<span class="text-success">' . get_string('be_will_enrol', 'block_meetinghouse_admin') . '</span>';
        echo '</td>';
        if ($plan->group_action !== 'none') {
            echo '<td class="small">';
            echo $u->already_in_group
                ? '<span class="text-muted">' . get_string('be_already', 'block_meetinghouse_admin') . '</span>'
                : '<span class="text-success">' . get_string('be_will_add', 'block_meetinghouse_admin') . '</span>';
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table>';
    echo '</details>';

    // Confirm form.
    $url = new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php');
    echo '<form method="post" action="' . $url->out(false) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="execute">';
    echo '<input type="hidden" name="cohortid" value="' . $cohortid . '">';
    echo '<input type="hidden" name="courseid" value="' . $courseid . '">';
    echo '<input type="hidden" name="roleid" value="' . $roleid . '">';
    echo '<input type="hidden" name="groupchoice" value="' . s($groupchoice) . '">';
    echo '<input type="hidden" name="existinggroupid" value="' . $existinggroup . '">';
    echo '<input type="hidden" name="newgroupname" value="' . s($newgroupname) . '">';

    echo '<div class="d-flex gap-2">';
    echo '<button type="submit" class="btn btn-primary btn-lg">'
        . get_string('be_btn_confirm', 'block_meetinghouse_admin') . '</button>';
    echo html_writer::link(
        new moodle_url('/blocks/meetinghouse_admin/bulk_enrol_cohort.php'),
        get_string('be_btn_back', 'block_meetinghouse_admin'),
        ['class' => 'btn btn-secondary btn-lg']
    );
    echo '</div>';
    echo '</form>';
}
