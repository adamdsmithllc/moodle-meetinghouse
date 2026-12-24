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
 * Admin-initiated coverage assignment.
 *
 * Unlike request_coverage.php (which
 * is teacher-submitted and routes through the approval queue), this page
 * lets a manager assign one teacher to cover for another on a specific
 * date with no request existing first.
 *
 * Use cases:
 *  - Teacher called in sick and never got around to a request
 *  - Planned coverage arranged offline that needs to be reflected in the system
 *  - Correcting a missed/declined request after the fact
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());
$scope = \local_meetinghouse_hub\school_scope::for_user();

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/assign_coverage.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('assigncoverage', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('assigncoverage', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$action = optional_param('action', '', PARAM_ALPHA);
$deleteid = optional_param('deleteid', 0, PARAM_INT);

// Revoke an existing coverage assignment.
if ($action === 'revoke' && $deleteid && confirm_sesskey()) {
    $cov = $DB->get_record('local_meetinghouse_hub_coverage', ['id' => $deleteid]);
    if ($cov && !$scope->can_see_staff((int) $cov->requesterid)) {
        throw new dml_missing_record_exception('local_meetinghouse_hub_coverage', '', ['id' => $deleteid]);
    }
    if ($cov) {
        // Refused for a day the teacher also teaches another school's classes.
        if (\local_meetinghouse_hub\coverage::remove($scope, (int) $cov->id)) {
            \core\notification::success(get_string('coverage_revoked', 'local_meetinghouse_hub'));
        } else {
            \core\notification::error(get_string('coverage_elsewhere', 'local_meetinghouse_hub'));
        }
    }
    redirect(new moodle_url('/local/meetinghouse_hub/assign_coverage.php'));
}

// Create a new coverage assignment.
if ($action === 'create' && confirm_sesskey()) {
    $requesterid = required_param('requesterid', PARAM_INT);
    $coveredby   = required_param('coveredby', PARAM_INT);
    $daystr      = required_param('coveragedate', PARAM_TEXT);

    $errors = [];

    if ($requesterid === $coveredby) {
        $errors[] = get_string('coverage_sameteacher', 'local_meetinghouse_hub');
    }

    $requesterok = $DB->record_exists(
        'user',
        ['id' => $requesterid, 'deleted' => 0, 'suspended' => 0]
    );
    $coveredbyok = $DB->record_exists(
        'user',
        ['id' => $coveredby, 'deleted' => 0, 'suspended' => 0]
    );
    if (!$requesterok || !$coveredbyok) {
        $errors[] = get_string('coverage_usergone', 'local_meetinghouse_hub');
    }
    // The grant writes a role into the covered teacher's courses, so both
    // people must belong to the viewer's school.
    if (!$scope->can_see_staff($requesterid) || !$scope->can_see_staff($coveredby)) {
        $errors[] = $scope->foreign_message();
    }

    $ts = strtotime($daystr);
    if (!$ts) {
        $errors[] = get_string('coverage_baddate', 'local_meetinghouse_hub');
    }
    // The server's midnight, the day the schedule is read on (coverage::put()).
    $date = $ts ? \local_meetinghouse_core\schedule_day::midnight($ts) : 0;
    $today = \local_meetinghouse_core\schedule_day::today();
    $backdatedays = \local_meetinghouse_hub\coverage::BACKDATE_DAYS;
    if ($date && $date < $today - DAYSECS * $backdatedays) {
        $errors[] = get_string('coverage_toofarback', 'local_meetinghouse_hub', $backdatedays);
    }
    // One cover row opens every class the teacher has that day; when some of
    // them belong to another school, the cover is a site administrator's to set.
    if ($date && empty($errors) && \local_meetinghouse_hub\coverage::classes_elsewhere($requesterid, $date, $scope) > 0) {
        $errors[] = get_string('coverage_elsewhere', 'local_meetinghouse_hub');
    }

    if (empty($errors)) {
        // One row per teacher and date: a second assignment for the date
        // changes who covers, or refreshes the same teacher's access.
        $put = \local_meetinghouse_hub\coverage::put($scope, $requesterid, $coveredby, $date);
        if ($put['result'] === 'refused') {
            \core\notification::error(get_string('coverage_elsewhere', 'local_meetinghouse_hub'));
            redirect(new moodle_url('/local/meetinghouse_hub/assign_coverage.php'));
        } else if ($put['result'] === 'changed') {
            \core\notification::success(get_string('coverage_reassigned', 'local_meetinghouse_hub'));
        } else if ($put['result'] === 'same') {
            \core\notification::info(get_string('coverage_refreshed', 'local_meetinghouse_hub'));
        } else {
            \core\notification::success(get_string('coverage_assigned', 'local_meetinghouse_hub'));
        }
        \local_meetinghouse_hub\notify::coverage($requesterid, $coveredby, $date);
        redirect(new moodle_url('/local/meetinghouse_hub/assign_coverage.php'));
    } else {
        foreach ($errors as $e) {
            \core\notification::error($e);
        }
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('assigncoverage', 'local_meetinghouse_hub'));

echo html_writer::div(
    html_writer::link(
        new moodle_url('/local/meetinghouse_hub/absences.php'),
        get_string('absences', 'local_meetinghouse_hub'),
        ['class' => 'btn btn-outline-primary']
    ),
    'mb-3'
);

echo html_writer::tag('p', get_string('coverage_intro', 'local_meetinghouse_hub'), ['class' => 'text-muted']);

// Teacher candidate list: the school's staff with teacher / editingteacher or the hub's teaching role.
[$staffsql, $staffparams] = $scope->staff_sql('u.id');
$teachers = $DB->get_records_sql(
    "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
       FROM {user} u
       JOIN {role_assignments} ra ON ra.userid = u.id
       JOIN {role} r ON r.id = ra.roleid
      WHERE (r.shortname IN ('teacher', 'editingteacher') OR r.id = :teachingroleid)
        AND u.deleted = 0 AND u.suspended = 0
        AND $staffsql
   ORDER BY u.firstname ASC, u.lastname ASC",
    ['teachingroleid' => (int) \local_meetinghouse_hub\teaching_role::resolve()] + $staffparams
);

if (empty($teachers)) {
    echo $OUTPUT->notification(get_string('coverage_noteachers', 'local_meetinghouse_hub'), 'info');
    echo $OUTPUT->footer();
    exit;
}

$teacheroptions = [0 => get_string('selectprompt', 'local_meetinghouse_hub')];
foreach ($teachers as $t) {
    $label = trim($t->firstname . ' ' . $t->lastname);
    if ($t->email) {
        $label .= ' (' . $t->email . ')';
    }
    $teacheroptions[(int) $t->id] = s($label);
}

// Assignment form.
echo html_writer::tag('h4', get_string('coverage_new', 'local_meetinghouse_hub'), ['class' => 'mt-3 mb-2']);

$formurl = new moodle_url('/local/meetinghouse_hub/assign_coverage.php');
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $formurl->out(false),
    'class' => 'row g-2 align-items-end mb-4 p-3 rounded bg-light border',
]);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'action', 'value' => 'create']);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

echo html_writer::start_div('col-md-4');
echo html_writer::tag(
    'label',
    get_string('coverage_teachercovered', 'local_meetinghouse_hub'),
    ['for' => 'requesterid', 'class' => 'form-label small fw-semibold']
);
echo html_writer::select(
    $teacheroptions,
    'requesterid',
    0,
    false,
    ['id' => 'requesterid', 'class' => 'form-select form-select-sm',
    'required' => 'required']
);
echo html_writer::end_div();

echo html_writer::start_div('col-md-4');
echo html_writer::tag(
    'label',
    get_string('coverage_coveringteacher', 'local_meetinghouse_hub'),
    ['for' => 'coveredby', 'class' => 'form-label small fw-semibold']
);
echo html_writer::select(
    $teacheroptions,
    'coveredby',
    0,
    false,
    ['id' => 'coveredby', 'class' => 'form-select form-select-sm',
    'required' => 'required']
);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag(
    'label',
    get_string('coverage_date', 'local_meetinghouse_hub'),
    ['for' => 'coveragedate', 'class' => 'form-label small fw-semibold']
);
echo html_writer::empty_tag('input', [
    'type' => 'date',
    'name' => 'coveragedate',
    'id' => 'coveragedate',
    'class' => 'form-control form-control-sm',
    'required' => 'required',
    'value' => \local_meetinghouse_core\schedule_day::format(time(), '%Y-%m-%d', false),
]);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag('button', get_string('coverage_assignbutton', 'local_meetinghouse_hub'), [
    'type' => 'submit',
    'class' => 'btn btn-primary btn-sm w-100',
]);
echo html_writer::end_div();

echo html_writer::end_tag('form');

// Active + upcoming coverage list.
echo html_writer::tag(
    'h4',
    get_string('coverage_upcoming', 'local_meetinghouse_hub'),
    ['class' => 'mt-4 mb-2']
);

$today = \local_meetinghouse_core\schedule_day::today();
[$covsql, $covparams] = $scope->staff_sql('c.requesterid', 'scov');
$coverages = $DB->get_records_sql(
    "SELECT c.id, c.requesterid, c.coveredby, c.coveragedate, c.requestid,
            r.firstname AS r_firstname, r.lastname AS r_lastname,
            cb.firstname AS c_firstname, cb.lastname AS c_lastname
       FROM {local_meetinghouse_hub_coverage} c
       JOIN {user} r ON r.id = c.requesterid
       JOIN {user} cb ON cb.id = c.coveredby
      WHERE c.coveragedate >= :today AND $covsql
   ORDER BY c.coveragedate ASC, r.firstname ASC",
    ['today' => $today] + $covparams
);

if (empty($coverages)) {
    echo html_writer::tag('p', get_string('coverage_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-striped align-middle';
    $table->head = [
        get_string('date'),
        get_string('coverage_teachercoveredcol', 'local_meetinghouse_hub'),
        get_string('coverage_coveringteacher', 'local_meetinghouse_hub'),
        get_string('coverage_origin', 'local_meetinghouse_hub'),
        '',
    ];
    foreach ($coverages as $c) {
        $datecell = \local_meetinghouse_core\schedule_day::format(
            (int) $c->coveragedate,
            get_string('strftimedatefullshort', 'langconfig')
        );
        $originstr = get_string($c->requestid ? 'coverage_fromrequest' : 'coverage_manual', 'local_meetinghouse_hub');
        $originbadge = $c->requestid
            ? '<span class="badge bg-secondary">' . s($originstr) . '</span>'
            : '<span class="badge bg-primary">' . s($originstr) . '</span>';

        $revokeurl = new moodle_url('/local/meetinghouse_hub/assign_coverage.php', [
            'action' => 'revoke',
            'deleteid' => (int) $c->id,
            'sesskey' => sesskey(),
        ]);
        $revokebtn = html_writer::link(
            $revokeurl->out(false),
            get_string('coverage_revoke', 'local_meetinghouse_hub'),
            ['class' => 'btn btn-sm btn-outline-danger']
                + \local_meetinghouse_core\confirm_modal::attributes(
                    get_string('coverage_revokeconfirm', 'local_meetinghouse_hub')
                )
        );

        $table->data[] = [
            $datecell,
            s(trim($c->r_firstname . ' ' . $c->r_lastname)),
            s(trim($c->c_firstname . ' ' . $c->c_lastname)),
            $originbadge,
            $revokebtn,
        ];
    }
    echo html_writer::table($table);
}

echo html_writer::tag(
    'p',
    get_string('coverage_footnote', 'local_meetinghouse_hub'),
    ['class' => 'small text-muted mt-3']
);

echo $OUTPUT->footer();
