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
 * Teachers use this to request someone cover their classes on a future date.
 *
 * The request goes to the Requests Management hub; approval there writes a
 * row to local_meetinghouse_hub_coverage that assigns the covering teacher.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown', 'reqcov_permission');
$scope = \local_meetinghouse_hub\school_scope::for_user();

$action = optional_param('action', '', PARAM_ALPHA);
$cancelid = optional_param('cancelid', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/request_coverage.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('reqcov_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('reqcov_heading', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
$now = time();

// Cancel a pending request.
if ($cancelid && confirm_sesskey()) {
    $req = $DB->get_record(
        'local_meetinghouse_hub_requests',
        ['id' => $cancelid, 'userid' => $userid, 'status' => 'pending',
        'requesttype' => 'class_coverage'],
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
    $daystr = required_param('coveragedate', PARAM_TEXT);
    $suggested = optional_param('suggested', 0, PARAM_INT);
    $reason = required_param('reason', PARAM_TEXT);

    $ts = strtotime($daystr);
    if (!$ts) {
        redirect(
            $PAGE->url,
            get_string('reqcov_invaliddate', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    // The server's midnight, the day the schedule is read on and the cover row keeps.
    $day = \local_meetinghouse_core\schedule_day::midnight($ts);
    if ($day < \local_meetinghouse_core\schedule_day::today()) {
        redirect(
            $PAGE->url,
            get_string('reqcov_pastdate', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if (trim($reason) === '') {
        redirect(
            $PAGE->url,
            get_string('reqcov_reasonneeded', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($suggested > 0 && !$scope->can_see_staff($suggested)) {
        redirect(
            $PAGE->url,
            $scope->foreign_message(),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Find what the requester is scheduled to teach on that day so the
    // snapshot is meaningful later even if schedule changes.
    $dow = (int) date('w', $day);
    $classes = $DB->get_records_sql(
        "SELECT sc.id, ts.starttime, ts.endtime,
                c.shortname AS courseshortname, g.name AS groupname
           FROM {local_meetinghouse_hub_schedule} sc
      LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
      LEFT JOIN {course} c ON c.id = sc.courseid
      LEFT JOIN {groups} g ON g.id = sc.groupid
          WHERE sc.userid = :uid
            AND sc.dayofweek = :dow
            AND sc.effectivefrom <= :day
            AND (sc.effectiveto IS NULL OR sc.effectiveto >= :day2)
       ORDER BY ts.starttime ASC",
        ['uid' => $userid, 'dow' => $dow, 'day' => $day, 'day2' => $day]
    );

    $classlist = [];
    foreach ($classes as $c) {
        $classlist[] = ($c->starttime ?? '?') . '-' . ($c->endtime ?? '?')
            . ' ' . ($c->courseshortname ?? '?') . ' / ' . ($c->groupname ?? '?');
    }

    $suggestedname = '';
    if ($suggested > 0) {
        $suser = $DB->get_record('user', ['id' => $suggested], 'id, firstname, lastname');
        if ($suser) {
            $suggestedname = trim($suser->firstname . ' ' . $suser->lastname);
        }
    }

    $context = (object) [
        'date' => \local_meetinghouse_core\schedule_day::format($day, '%Y-%m-%d', false),
        'datets' => $day,
        'classes' => $classlist,
        'suggested' => $suggestedname,
        'suggestedid' => $suggested > 0 ? $suggested : null,
    ];

    $req = new stdClass();
    $req->userid = $userid;
    $req->requesttype = 'class_coverage';
    // A coverage request has no single target record, so the date stands in as the target id.
    $req->targetid = $day;
    $req->targetcontext = json_encode($context);
    $req->requestedchange = $suggested > 0 ? (string) $suggested : null;
    $req->reason = $reason;
    $req->status = 'pending';
    $req->timecreated = $now;
    $req->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_requests', $req);

    redirect(
        $PAGE->url,
        get_string('reqcov_submitted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Other teachers of the school's faculty (candidates for suggested coverage).
[$staffsql, $staffparams] = $scope->staff_sql('u.id');
$others = $DB->get_records_sql(
    "SELECT u.id, u.firstname, u.lastname
       FROM {user} u
       JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
      WHERE u.id <> :uid AND r.status IN ('active', 'onleave') AND $staffsql
   ORDER BY u.firstname ASC, u.lastname ASC",
    ['uid' => $userid] + $staffparams
);

// Teacher's own requests.
$myrequests = $DB->get_records(
    'local_meetinghouse_hub_requests',
    ['userid' => $userid, 'requesttype' => 'class_coverage'],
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

echo html_writer::tag('p', get_string('reqcov_intro', 'local_meetinghouse_hub'), ['class' => 'text-muted']);

echo html_writer::tag('h3', get_string('submitarequest', 'local_meetinghouse_hub'));
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="submit">';
echo '<div class="row g-3">';

echo '<div class="col-md-4"><label class="form-label" for="reqcov-date">'
    . get_string('reqcov_date', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="coveragedate" id="reqcov-date" class="form-control" required '
    . 'min="' . \local_meetinghouse_core\schedule_day::format($now, '%Y-%m-%d', false) . '"></div>';

echo '<div class="col-md-4"><label class="form-label" for="reqcov-suggested">'
    . get_string('reqcov_suggested', 'local_meetinghouse_hub') . '</label>';
echo '<select name="suggested" id="reqcov-suggested" class="form-select">';
echo '<option value="0">' . get_string('reqcov_nopreference', 'local_meetinghouse_hub') . '</option>';
foreach ($others as $o) {
    echo '<option value="' . (int) $o->id . '">'
        . s(trim($o->firstname . ' ' . $o->lastname)) . '</option>';
}
echo '</select></div>';

echo '<div class="col-12"><label class="form-label" for="reqcov-reason">'
    . get_string('reason', 'local_meetinghouse_hub') . '</label>';
echo '<textarea name="reason" id="reqcov-reason" class="form-control" rows="3" required '
    . 'placeholder="' . s(get_string('reqcov_reasonhint', 'local_meetinghouse_hub')) . '"></textarea></div>';

echo '<div class="col-12">';
echo '<button type="submit" class="btn btn-primary">'
    . get_string('submitrequest', 'local_meetinghouse_hub') . '</button>';
echo '</div>';
echo '</div></form>';

// My requests.
echo '<hr>' . html_writer::tag('h3', get_string('myrequests', 'local_meetinghouse_hub'));
if (empty($myrequests)) {
    echo html_writer::tag('p', get_string('reqcov_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
} else {
    echo '<table class="table table-sm table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('submitted', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqcov_suggestedshort', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reviewernotes', 'local_meetinghouse_hub') . '</th>'
        . '<th></th></tr></thead><tbody>';
    foreach ($myrequests as $r) {
        $ctx = json_decode($r->targetcontext ?? '{}');
        echo '<tr>';
        echo '<td class="small">' . userdate($r->timecreated, '%Y-%m-%d') . '</td>';
        echo '<td>' . s($ctx->date ?? '-') . '</td>';
        echo '<td>' . s($ctx->suggested ?? '-') . '</td>';
        echo '<td>' . $statusbadge((string) $r->status) . '</td>';
        echo '<td class="small">' . s($r->reviewnotes ?? '') . '</td>';
        echo '<td>';
        if ($r->status === 'pending') {
            $cancelurl = new moodle_url(
                $PAGE->url,
                ['cancelid' => $r->id, 'sesskey' => sesskey()]
            );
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
