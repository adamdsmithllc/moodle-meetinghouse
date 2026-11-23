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
 * A teacher requests the removal of a behavior entry they recorded.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown');

$action = optional_param('action', '', PARAM_ALPHA);
$cancelid = optional_param('cancelid', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/request_behavior.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('reqbeh_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('reqbeh_heading', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
$now = time();

// Cancel a pending request.
if ($cancelid && confirm_sesskey()) {
    $req = $DB->get_record(
        'local_meetinghouse_hub_requests',
        ['id' => $cancelid, 'userid' => $userid, 'status' => 'pending'],
        '*',
        MUST_EXIST
    );
    $req->status = 'cancelled';
    $req->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_requests', $req);
    redirect(
        $PAGE->url,
        get_string('requestcancelled', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Submit a new request.
if ($action === 'submit' && confirm_sesskey()) {
    $behaviorid = required_param('behaviorid', PARAM_INT);
    $reason = required_param('reason', PARAM_TEXT);

    if (trim($reason) === '') {
        redirect(
            $PAGE->url,
            get_string('reqbeh_reasonneeded', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Authorization: teachers can only request removal of entries they themselves
    // logged. This prevents one teacher from clearing another's behavior log.
    $beh = $DB->get_record_sql(
        "SELECT b.*, bt.name AS typename, u.firstname, u.lastname
           FROM {mhattendance_behaviors} b
           JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
           JOIN {user} u ON u.id = b.userid
          WHERE b.id = :id AND b.createdby = :uid",
        ['id' => $behaviorid, 'uid' => $userid]
    );
    if (!$beh) {
        redirect(
            $PAGE->url,
            get_string('reqbeh_notfound', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Don't allow duplicate pending requests on the same target.
    $existing = $DB->record_exists_sql(
        "SELECT 1 FROM {local_meetinghouse_hub_requests}
          WHERE requesttype = 'behavior_remove' AND targetid = :tid AND status = 'pending'",
        ['tid' => $behaviorid]
    );
    if ($existing) {
        redirect(
            $PAGE->url,
            get_string('reqbeh_duplicate', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // The student's id goes in beside the name: an approved removal deletes
    // the entry, and the privacy provider must still find this snapshot.
    $context = (object) [
        'student' => trim($beh->firstname . ' ' . $beh->lastname),
        'studentid' => (int) $beh->userid,
        'date' => userdate($beh->sessdate, '%Y-%m-%d'),
        'session' => $beh->sessionnumber,
        'typename' => $beh->typename,
        'notes' => $beh->notes,
    ];

    $req = new stdClass();
    $req->userid = $userid;
    $req->requesttype = 'behavior_remove';
    $req->targetid = $behaviorid;
    $req->targetcontext = json_encode($context);
    $req->requestedchange = null;
    $req->reason = $reason;
    $req->status = 'pending';
    $req->timecreated = $now;
    $req->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_requests', $req);

    redirect(
        $PAGE->url,
        get_string('reqbeh_submitted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Pull this teacher's recent behavior entries (last 30 days).
$dbman = $DB->get_manager();
$canshowform = $dbman->table_exists('mhattendance_behaviors');

$myentries = [];
if ($canshowform) {
    $cutoff = $now - (30 * DAYSECS);
    $myentries = $DB->get_records_sql(
        "SELECT b.id, b.sessdate, b.sessionnumber, b.notes, b.timecreated,
                bt.name AS typename, u.firstname, u.lastname
           FROM {mhattendance_behaviors} b
           JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
           JOIN {user} u ON u.id = b.userid
          WHERE b.createdby = :uid AND b.timecreated >= :cutoff
       ORDER BY b.timecreated DESC",
        ['uid' => $userid, 'cutoff' => $cutoff]
    );
}

// Existing requests by this teacher.
$myrequests = $DB->get_records(
    'local_meetinghouse_hub_requests',
    ['userid' => $userid, 'requesttype' => 'behavior_remove'],
    'timecreated DESC',
    '*',
    0,
    30
);

$statusbadge = function (string $status): string {
    $badges = [
        'pending' => ['bg-warning text-dark', get_string('pending', 'local_meetinghouse_hub')],
        'approved' => ['bg-success', get_string('approved', 'local_meetinghouse_hub')],
        'rejected' => ['bg-danger', get_string('rejected', 'local_meetinghouse_hub')],
        'cancelled' => ['bg-secondary', get_string('cancelled', 'local_meetinghouse_hub')],
    ];
    if (!isset($badges[$status])) {
        return s($status);
    }
    return html_writer::span($badges[$status][1], 'badge ' . $badges[$status][0]);
};

echo $OUTPUT->header();

echo html_writer::tag('p', get_string('reqbeh_intro', 'local_meetinghouse_hub'), ['class' => 'text-muted']);

if (empty($myentries)) {
    echo $OUTPUT->notification(
        get_string('reqbeh_noentries', 'local_meetinghouse_hub'),
        \core\output\notification::NOTIFY_INFO
    );
} else {
    echo html_writer::tag('h3', get_string('submitarequest', 'local_meetinghouse_hub'));
    echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="submit">';
    echo '<div class="row g-3">';

    echo '<div class="col-md-12"><label class="form-label" for="reqbeh-entry">'
        . get_string('reqbeh_entry', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="behaviorid" id="reqbeh-entry" class="form-select" required>';
    echo '<option value="">' . get_string('reqbeh_selectentry', 'local_meetinghouse_hub') . '</option>';
    foreach ($myentries as $e) {
        // Notes are plain text here: an option cannot hold markup.
        $notes = trim(html_to_text((string) $e->notes, 0, false));
        $label = get_string(
            $notes !== '' ? 'reqbeh_entryoptionnotes' : 'reqbeh_entryoption',
            'local_meetinghouse_hub',
            (object) [
                'date' => userdate($e->sessdate, '%Y-%m-%d'),
                'student' => trim($e->firstname . ' ' . $e->lastname),
                'type' => $e->typename,
                'notes' => core_text::strlen($notes) > 40 ? core_text::substr($notes, 0, 40) . '...' : $notes,
            ]
        );
        echo '<option value="' . (int) $e->id . '">' . s($label) . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-12"><label class="form-label" for="reqbeh-reason">'
        . get_string('reqbeh_reason', 'local_meetinghouse_hub') . '</label>';
    echo '<textarea name="reason" id="reqbeh-reason" class="form-control" rows="3" required '
        . 'placeholder="' . s(get_string('reqbeh_reasonhint', 'local_meetinghouse_hub')) . '"></textarea></div>';

    echo '<div class="col-12">';
    echo '<button type="submit" class="btn btn-primary">'
        . get_string('submitrequest', 'local_meetinghouse_hub') . '</button>';
    echo '</div>';
    echo '</div></form>';
}

// My requests list.
echo '<hr>' . html_writer::tag('h3', get_string('myrequests', 'local_meetinghouse_hub'));
if (empty($myrequests)) {
    echo html_writer::tag('p', get_string('reqbeh_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
} else {
    echo '<table class="table table-sm table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('submitted', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('student', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('type', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reviewernotes', 'local_meetinghouse_hub') . '</th>'
        . '<th></th></tr></thead><tbody>';
    foreach ($myrequests as $r) {
        $ctx = json_decode($r->targetcontext ?? '{}');
        echo '<tr>';
        echo '<td class="small">' . userdate($r->timecreated, '%Y-%m-%d') . '</td>';
        echo '<td>' . s($ctx->student ?? '-') . '</td>';
        echo '<td class="small">' . s($ctx->date ?? '-') . '</td>';
        echo '<td>' . s($ctx->typename ?? '-') . '</td>';
        echo '<td>' . $statusbadge((string) $r->status) . '</td>';
        echo '<td class="small">' . s($r->reviewnotes ?? '') . '</td>';
        echo '<td>';
        if ($r->status === 'pending') {
            $cancelurl = new moodle_url($PAGE->url, ['cancelid' => $r->id, 'sesskey' => sesskey()]);
            echo html_writer::link(
                $cancelurl,
                get_string('cancel', 'local_meetinghouse_hub'),
                ['class' => 'btn btn-sm btn-outline-secondary']
            );
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
