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
 * Leave Requests: a teacher submits and cancels their own leave requests.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown', 'leave_action');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/leave.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('leaverequests', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('leaverequests', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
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

// Submit leave request.
if ($action === 'submit' && confirm_sesskey()) {
    $record = new stdClass();
    $record->userid = $userid;
    $record->leavetype = required_param('leavetype', PARAM_ALPHA);
    $startdate = required_param('startdate', PARAM_TEXT);
    $enddate = required_param('enddate', PARAM_TEXT);
    // A date field read with strtotime() is already the server timezone's midnight; said
    // outright, as every reader compares with it (\local_meetinghouse_core\schedule_day).
    $record->startdate = \local_meetinghouse_core\schedule_day::midnight((int) strtotime($startdate));
    $record->enddate = \local_meetinghouse_core\schedule_day::midnight((int) strtotime($enddate));
    $record->reason = optional_param('reason', '', PARAM_TEXT);
    $record->status = 'pending';
    $record->timecreated = $now;
    $record->timemodified = $now;

    if ($record->enddate < $record->startdate) {
        redirect(
            $PAGE->url,
            get_string('leave_endbeforestart', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $DB->insert_record('local_meetinghouse_hub_leave', $record);
    redirect(
        $PAGE->url,
        get_string('leave_submitted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Cancel pending request.
if ($action === 'cancel' && confirm_sesskey() && $id) {
    $leave = $DB->get_record('local_meetinghouse_hub_leave', ['id' => $id, 'userid' => $userid], '*', MUST_EXIST);
    if ($leave->status === 'pending') {
        $leave->status = 'cancelled';
        $leave->timemodified = $now;
        $DB->update_record('local_meetinghouse_hub_leave', $leave);
        redirect(
            $PAGE->url,
            get_string('leave_cancelled', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    redirect(
        $PAGE->url,
        get_string('leave_onlypending', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

// Load requests.
$requests = $DB->get_records('local_meetinghouse_hub_leave', ['userid' => $userid], 'startdate DESC');

// Check if currently on approved leave: leave dates are server midnights, and a
// leave covers its last day whole.
$today = \local_meetinghouse_core\schedule_day::today();
$currentleaves = $DB->get_records_sql(
    "SELECT * FROM {local_meetinghouse_hub_leave}
      WHERE userid = :userid AND status = 'approved'
        AND startdate <= :now AND enddate >= :now2
   ORDER BY startdate DESC",
    ['userid' => $userid, 'now' => $today, 'now2' => $today],
    0,
    1
);
$currentleave = $currentleaves ? reset($currentleaves) : null;

echo $OUTPUT->header();

// Current leave status.
if ($currentleave) {
    echo '<div class="alert alert-warning">';
    echo get_string('leave_current', 'local_meetinghouse_hub', (object) [
        'type' => s($leavetypes[$currentleave->leavetype] ?? $currentleave->leavetype),
        'from' => \local_meetinghouse_core\schedule_day::format($currentleave->startdate, '%Y-%m-%d'),
        'to' => \local_meetinghouse_core\schedule_day::format($currentleave->enddate, '%Y-%m-%d'),
    ]);
    echo '</div>';
}

// Submit form.
echo '<h3>' . get_string('leave_request', 'local_meetinghouse_hub') . '</h3>';
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="submit">';

echo '<div class="row g-3">';

echo '<div class="col-md-3">';
echo '<label class="form-label">' . get_string('leavetype', 'local_meetinghouse_hub') . '</label>';
echo '<select name="leavetype" class="form-select" required>';
foreach ($leavetypes as $val => $label) {
    echo '<option value="' . s($val) . '">' . s($label) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label">' . get_string('startdate', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="startdate" class="form-control" required>';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label">' . get_string('enddate', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="enddate" class="form-control" required>';
echo '</div>';

echo '<div class="col-md-3 d-flex align-items-end">';
echo '<button type="submit" class="btn btn-primary">' . get_string('leave_submit', 'local_meetinghouse_hub') . '</button>';
echo '</div>';

echo '<div class="col-md-12">';
echo '<label class="form-label">' . get_string('reason', 'local_meetinghouse_hub') . '</label>';
echo '<textarea name="reason" class="form-control" rows="2" placeholder="'
    . s(get_string('optional', 'local_meetinghouse_hub')) . '"></textarea>';
echo '</div>';

echo '</div></form>';

// Request history.
echo '<h3>' . get_string('leave_mine', 'local_meetinghouse_hub') . '</h3>';
if (empty($requests)) {
    echo '<p class="text-muted">' . get_string('leave_noneyet', 'local_meetinghouse_hub') . '</p>';
} else {
    $statusbadges = [
        'pending' => 'bg-warning text-dark',
        'approved' => 'bg-success',
        'rejected' => 'bg-danger',
        'cancelled' => 'bg-secondary',
    ];

    echo '<table class="table table-striped table-sm">';
    echo '<thead><tr>';
    foreach (
        [get_string('type', 'local_meetinghouse_hub'), get_string('from', 'local_meetinghouse_hub'),
            get_string('to', 'local_meetinghouse_hub'), get_string('days', 'local_meetinghouse_hub'),
            get_string('reason', 'local_meetinghouse_hub'), get_string('status', 'local_meetinghouse_hub'),
            get_string('actions')] as $heading
    ) {
        echo '<th>' . $heading . '</th>';
    }
    echo '</tr></thead>';
    echo '<tbody>';
    foreach ($requests as $req) {
        $days = max(1, round(($req->enddate - $req->startdate) / DAYSECS) + 1);
        echo '<tr>';
        echo '<td>' . s($leavetypes[$req->leavetype] ?? $req->leavetype) . '</td>';
        echo '<td>' . \local_meetinghouse_core\schedule_day::format($req->startdate, '%Y-%m-%d') . '</td>';
        echo '<td>' . \local_meetinghouse_core\schedule_day::format($req->enddate, '%Y-%m-%d') . '</td>';
        echo '<td>' . $days . '</td>';
        echo '<td class="small">' . s($req->reason ?? '') . '</td>';
        echo '<td><span class="badge ' . ($statusbadges[$req->status] ?? 'bg-secondary') . '">'
            . s($statuslabels[$req->status] ?? $req->status) . '</span>';
        if ($req->reviewnotes) {
            echo '<br><small class="text-muted">' . s($req->reviewnotes) . '</small>';
        }
        echo '</td>';
        echo '<td>';
        if ($req->status === 'pending') {
            $cancelurl = new moodle_url($PAGE->url, [
                'action' => 'cancel', 'id' => $req->id, 'sesskey' => sesskey(),
            ]);
            echo '<a href="' . $cancelurl->out() . '" class="btn btn-sm btn-outline-secondary"'
                . \local_meetinghouse_core\confirm_modal::html(get_string('leave_cancelconfirm', 'local_meetinghouse_hub'))
                . '>' . get_string('cancel') . '</a>';
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
