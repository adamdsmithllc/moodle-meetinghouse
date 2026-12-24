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
 * Leave Review: managers approve or reject leave requests.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());
$scope = \local_meetinghouse_hub\school_scope::for_user();

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/leave_review.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('leavereview', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('leavereview', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

$leavetypes = [
    'annual' => get_string('reqrev_leave_annual', 'local_meetinghouse_hub'),
    'sick' => get_string('reqrev_leave_sick', 'local_meetinghouse_hub'),
    'personal' => get_string('reqrev_leave_personal', 'local_meetinghouse_hub'),
    'emergency' => get_string('reqrev_leave_emergency', 'local_meetinghouse_hub'),
    'other' => get_string('leavetype_other', 'local_meetinghouse_hub'),
];
$statuslabels = [
    'pending' => get_string('pending', 'local_meetinghouse_hub'),
    'approved' => get_string('approved', 'local_meetinghouse_hub'),
    'rejected' => get_string('rejected', 'local_meetinghouse_hub'),
    'cancelled' => get_string('cancelled', 'local_meetinghouse_hub'),
];

if (($action === 'approve' || $action === 'reject') && confirm_sesskey() && $id) {
    $leave = $DB->get_record('local_meetinghouse_hub_leave', ['id' => $id], '*', MUST_EXIST);
    if (!$scope->can_see_staff((int) $leave->userid)) {
        throw new dml_missing_record_exception('local_meetinghouse_hub_leave', '', ['id' => $id]);
    }
    // A decided leave is final here: a reused link could otherwise reject a
    // leave approved with cover on Teacher absences, leaving its cover behind.
    if ($leave->status !== 'pending') {
        redirect(
            $PAGE->url,
            get_string('reqrev_notpending', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    $leave->status = ($action === 'approve') ? 'approved' : 'rejected';
    $leave->reviewedby = $USER->id;
    $leave->reviewedon = $now;
    $leave->reviewnotes = optional_param('reviewnotes', '', PARAM_TEXT);
    $leave->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_leave', $leave);
    \local_meetinghouse_hub\notify::decision((int) $leave->userid, 'leave', $action === 'approve', (string) $leave->reviewnotes);

    // If approved, set teacher roster status to onleave if leave covers today.
    // A leave starting later is the daily task's to apply, and to undo after.
    // The end date is the midnight of the last day, which the leave covers whole.
    $today = \local_meetinghouse_core\schedule_day::today();
    if ($leave->status === 'approved' && $leave->startdate <= $today && $leave->enddate >= $today) {
        \local_meetinghouse_hub\leave_status::set_onleave((int) $leave->userid);
    }

    $msg = get_string($action === 'approve' ? 'leave_approved' : 'leave_rejected', 'local_meetinghouse_hub');
    redirect($PAGE->url, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

$filter = optional_param('filter', 'pending', PARAM_ALPHA);

[$staffsql, $params] = $scope->staff_sql('l.userid');
$where = "WHERE $staffsql";
if ($filter !== 'all') {
    $where .= ' AND l.status = :status';
    $params['status'] = $filter;
}

// The full set of name columns, so fullname() can follow the site's name display format.
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$sql = "SELECT l.*, $namefields, u.email, r.department
          FROM {local_meetinghouse_hub_leave} l
          JOIN {user} u ON u.id = l.userid
     LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = l.userid
          $where
      ORDER BY l.timecreated DESC";
$records = $DB->get_records_sql($sql, $params);

echo $OUTPUT->header();

echo html_writer::div(
    html_writer::link(
        new moodle_url('/local/meetinghouse_hub/absences.php'),
        get_string('absences', 'local_meetinghouse_hub'),
        ['class' => 'btn btn-outline-primary']
    ),
    'mb-3'
);

// Filter tabs.
$filters = [
    'pending' => get_string('pending', 'local_meetinghouse_hub'),
    'approved' => get_string('approved', 'local_meetinghouse_hub'),
    'rejected' => get_string('rejected', 'local_meetinghouse_hub'),
    'all' => get_string('all'),
];
echo '<ul class="nav nav-tabs mb-3">';
foreach ($filters as $fval => $flabel) {
    $active = ($filter === $fval) ? ' active' : '';
    $url = new moodle_url($PAGE->url, ['filter' => $fval]);
    echo '<li class="nav-item"><a class="nav-link' . $active . '" href="' . $url->out() . '">' . $flabel . '</a></li>';
}
echo '</ul>';

if (empty($records)) {
    echo $OUTPUT->notification(get_string('leave_nonefound', 'local_meetinghouse_hub'), 'info');
} else {
    $statusbadges = [
        'pending' => 'bg-warning text-dark',
        'approved' => 'bg-success',
        'rejected' => 'bg-danger',
        'cancelled' => 'bg-secondary',
    ];

    echo '<table class="table table-striped">';
    echo '<thead><tr>';
    foreach (
        [get_string('teacher', 'local_meetinghouse_hub'), get_string('deptshort', 'local_meetinghouse_hub'),
            get_string('type', 'local_meetinghouse_hub'), get_string('from', 'local_meetinghouse_hub'),
            get_string('to', 'local_meetinghouse_hub'), get_string('days', 'local_meetinghouse_hub'),
            get_string('reason', 'local_meetinghouse_hub'), get_string('status', 'local_meetinghouse_hub'),
            get_string('actions')] as $heading
    ) {
        echo '<th>' . $heading . '</th>';
    }
    echo '</tr></thead>';
    echo '<tbody>';
    foreach ($records as $l) {
        $days = max(1, round(($l->enddate - $l->startdate) / DAYSECS) + 1);

        // Highlight if overlaps with today.
        $rowclass = '';
        if ($l->status === 'approved' && $l->startdate <= $now && $l->enddate >= $now) {
            $rowclass = ' class="table-warning"';
        }

        echo '<tr' . $rowclass . '>';
        echo '<td>' . s(fullname($l)) . '</td>';
        echo '<td>' . s($l->department ?? '-') . '</td>';
        echo '<td>' . s($leavetypes[$l->leavetype] ?? $l->leavetype) . '</td>';
        echo '<td>' . \local_meetinghouse_core\schedule_day::format($l->startdate, '%Y-%m-%d') . '</td>';
        echo '<td>' . \local_meetinghouse_core\schedule_day::format($l->enddate, '%Y-%m-%d') . '</td>';
        echo '<td>' . $days . '</td>';
        echo '<td class="small">' . s($l->reason ?? '') . '</td>';
        echo '<td><span class="badge ' . ($statusbadges[$l->status] ?? 'bg-secondary') . '">'
            . s($statuslabels[$l->status] ?? $l->status) . '</span></td>';
        echo '<td class="text-nowrap">';
        if ($l->status === 'pending') {
            $approveurl = new moodle_url($PAGE->url, [
                'action' => 'approve', 'id' => $l->id, 'sesskey' => sesskey(), 'filter' => $filter,
            ]);
            $rejecturl = new moodle_url($PAGE->url, [
                'action' => 'reject', 'id' => $l->id, 'sesskey' => sesskey(), 'filter' => $filter,
            ]);
            echo '<a href="' . $approveurl->out() . '" class="btn btn-sm btn-success">'
                . get_string('approve', 'local_meetinghouse_hub') . '</a> ';
            echo '<a href="' . $rejecturl->out() . '" class="btn btn-sm btn-danger"'
                . \local_meetinghouse_core\confirm_modal::html(get_string('leave_rejectconfirm', 'local_meetinghouse_hub'))
                . '>' . get_string('reject', 'local_meetinghouse_hub') . '</a>';
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
