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
 * A teacher requests an adjustment to a recorded attendance status.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/group/lib.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown', 'reqatt_permission');

$action = optional_param('action', '', PARAM_ALPHA);
$cancelid = optional_param('cancelid', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/request_attendance.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('reqatt_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('reqatt_heading', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = (int) $USER->id;
$now = time();
$statuslabel = [
    'P' => get_string('attstatus_present', 'local_meetinghouse_hub'),
    'A' => get_string('attstatus_absent', 'local_meetinghouse_hub'),
    'L' => get_string('attstatus_late', 'local_meetinghouse_hub'),
    'E' => get_string('attstatus_excused', 'local_meetinghouse_hub'),
];

$dbman = $DB->get_manager();
$canshowform = $dbman->table_exists('mhattendance');

// The groups whose attendance this user may ask to have corrected are the
// classes the hub has them teaching today, the classes they are covering
// today, and their own groups in courses where they may take attendance (a
// teacher added to a group by hand, on top of or instead of a hub schedule).
// Group membership alone proves nothing, because students are members too,
// so a membership counts only with the right to take attendance or with the
// tag coverage puts on the place it gives a covering teacher in the group.
$teachgroupids = array_fill_keys(\local_meetinghouse_hub\roster::get_group_ids($userid), true);
if ($canshowform) {
    $memberships = $DB->get_records_sql(
        "SELECT g.id, g.courseid, gm.component
           FROM {groups_members} gm
           JOIN {groups} g ON g.id = gm.groupid
          WHERE gm.userid = :uid",
        ['uid' => $userid]
    );
    $cantake = [];
    foreach ($memberships as $g) {
        if (isset($teachgroupids[(int) $g->id])) {
            continue;
        }
        if ($g->component === \local_meetinghouse_hub\coverage::COMPONENT) {
            $teachgroupids[(int) $g->id] = true;
            continue;
        }
        if (!isset($cantake[$g->courseid])) {
            $coursecontext = context_course::instance($g->courseid, IGNORE_MISSING);
            $cantake[$g->courseid] = $coursecontext
                && has_capability('mod/mhattendance:takeattendance', $coursecontext);
        }
        if ($cantake[$g->courseid]) {
            $teachgroupids[(int) $g->id] = true;
        }
    }
}
// A class on its program's shared register is marked in that course, under the group that stands for it there.
if (class_exists('\\local_meetinghouse_transcript\\transcript_course')) {
    foreach (array_keys($teachgroupids) as $gid) {
        if ($programgroup = \local_meetinghouse_transcript\transcript_course::group_for_class((int) $gid)) {
            $teachgroupids[$programgroup] = true;
        }
    }
}
$teachgroupids = array_keys($teachgroupids);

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
    $attendanceid = required_param('attendanceid', PARAM_INT);
    $newstatus = required_param('newstatus', PARAM_ALPHA);
    $reason = required_param('reason', PARAM_TEXT);

    if (!in_array($newstatus, ['P', 'A', 'L', 'E'])) {
        redirect(
            $PAGE->url,
            get_string('reqatt_invalidstatus', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if (trim($reason) === '') {
        redirect(
            $PAGE->url,
            get_string('reqatt_reasonneeded', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $att = null;
    if ($canshowform) {
        $att = $DB->get_record_sql(
            "SELECT a.*, ca.course AS courseid, ca.groupid AS instancegroupid,
                    u.firstname, u.lastname
               FROM {mhattendance_records} a
               JOIN {mhattendance} ca ON ca.id = a.instanceid
               JOIN {user} u ON u.id = a.userid
              WHERE a.id = :id",
            ['id' => $attendanceid]
        );
    }
    if (!$att) {
        redirect(
            $PAGE->url,
            get_string('reqatt_notfound', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // The posted id comes from the browser, so the same rule as the list
    // below is applied again: never the user's own record, and only a
    // student of a class they teach in the record's course.
    if ((int) $att->userid === $userid) {
        redirect(
            $PAGE->url,
            get_string('reqatt_ownrecord', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if (empty($teachgroupids)) {
        redirect(
            $PAGE->url,
            get_string('reqatt_noclasses', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    [$ginsql, $gparams] = $DB->get_in_or_equal($teachgroupids, SQL_PARAMS_NAMED, 'g');
    $studentingroup = $DB->record_exists_sql(
        "SELECT 1
           FROM {groups_members} gm
           JOIN {groups} g ON g.id = gm.groupid
          WHERE gm.userid = :uid AND g.courseid = :courseid AND gm.groupid {$ginsql}",
        array_merge(['uid' => $att->userid, 'courseid' => $att->courseid], $gparams)
    );
    if (!$studentingroup) {
        redirect(
            $PAGE->url,
            get_string('reqatt_notyourstudent', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    if ($newstatus === $att->status) {
        redirect(
            $PAGE->url,
            get_string('reqatt_samestatus', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }

    // Snapshot the target so reviewers see the full context even if the
    // record changes later. The student's id goes in beside the name so the
    // privacy provider can still find the snapshot once the record is gone.
    $context = (object) [
        'student' => trim($att->firstname . ' ' . $att->lastname),
        'studentid' => (int) $att->userid,
        'date' => userdate($att->sessdate, '%Y-%m-%d'),
        'session' => $att->sessionnumber,
        'currentstatus' => $att->status,
        'currentstatuslabel' => $statuslabel[$att->status] ?? $att->status,
        'newstatuslabel' => $statuslabel[$newstatus],
    ];

    $req = new stdClass();
    $req->userid = $userid;
    $req->requesttype = 'attendance_adjust';
    $req->targetid = $attendanceid;
    $req->targetcontext = json_encode($context);
    $req->requestedchange = $newstatus;
    $req->reason = $reason;
    $req->status = 'pending';
    $req->timecreated = $now;
    $req->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_requests', $req);

    redirect(
        $PAGE->url,
        get_string('reqatt_submitted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Records from the last 14 days for students of the classes this user
// teaches, in the course each class belongs to, and never the user's own.
$recentrecords = [];
if ($canshowform && !empty($teachgroupids)) {
    [$ginsql, $gparams] = $DB->get_in_or_equal($teachgroupids, SQL_PARAMS_NAMED, 'g');
    $cutoff = $now - (14 * DAYSECS);
    // One student can sit in two of the teacher's groups, so the record id
    // alone would repeat as the first column.
    $uniqueid = $DB->sql_concat('a.id', "'-'", 'gm.groupid');
    $recentrecords = $DB->get_records_sql(
        "SELECT {$uniqueid} AS rowkey, a.id, a.sessdate, a.sessionnumber, a.status,
                a.userid AS studentid, u.firstname, u.lastname,
                g.name AS groupname, c.shortname AS courseshortname
           FROM {mhattendance_records} a
           JOIN {mhattendance} ca ON ca.id = a.instanceid
           JOIN {course} c ON c.id = ca.course
           JOIN {user} u ON u.id = a.userid
           JOIN {groups_members} gm ON gm.userid = a.userid AND gm.groupid {$ginsql}
           JOIN {groups} g ON g.id = gm.groupid AND g.courseid = ca.course
          WHERE a.sessdate >= :cutoff AND a.userid <> :self
       ORDER BY a.sessdate DESC, c.shortname ASC, u.firstname ASC, u.lastname ASC, a.sessionnumber ASC",
        array_merge($gparams, ['cutoff' => $cutoff, 'self' => $userid])
    );
}

// Existing requests by this teacher.
$myrequests = $DB->get_records(
    'local_meetinghouse_hub_requests',
    ['userid' => $userid, 'requesttype' => 'attendance_adjust'],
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

echo html_writer::tag('p', get_string('reqatt_intro', 'local_meetinghouse_hub'), ['class' => 'text-muted']);

if (empty($recentrecords)) {
    echo $OUTPUT->notification(
        get_string('reqatt_norecords', 'local_meetinghouse_hub'),
        \core\output\notification::NOTIFY_INFO
    );
} else {
    echo html_writer::tag('h3', get_string('submitarequest', 'local_meetinghouse_hub'));
    echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="submit">';
    echo '<div class="row g-3">';

    // Record selector - grouped by date for readability.
    echo '<div class="col-md-8"><label class="form-label" for="reqatt-record">'
        . get_string('reqatt_record', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="attendanceid" id="reqatt-record" class="form-select" required>';
    echo '<option value="">' . get_string('reqatt_selectrecord', 'local_meetinghouse_hub') . '</option>';
    $bydate = [];
    $listed = [];
    foreach ($recentrecords as $r) {
        // A student in two of the teacher's groups comes back once per group.
        if (isset($listed[$r->id])) {
            continue;
        }
        $listed[$r->id] = true;
        $bydate[userdate($r->sessdate, '%Y-%m-%d (%a)')][] = $r;
    }
    foreach ($bydate as $datelabel => $rows) {
        echo '<optgroup label="' . s($datelabel) . '">';
        foreach ($rows as $r) {
            $label = get_string('reqatt_recordoption', 'local_meetinghouse_hub', (object) [
                'session' => (int) $r->sessionnumber,
                'student' => trim($r->firstname . ' ' . $r->lastname),
                'group' => $r->groupname,
                'course' => $r->courseshortname,
                'status' => $statuslabel[$r->status] ?? $r->status,
            ]);
            echo '<option value="' . (int) $r->id . '">' . s($label) . '</option>';
        }
        echo '</optgroup>';
    }
    echo '</select></div>';

    echo '<div class="col-md-4"><label class="form-label" for="reqatt-newstatus">'
        . get_string('reqatt_newstatus', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="newstatus" id="reqatt-newstatus" class="form-select" required>';
    echo '<option value="">' . get_string('selectprompt', 'local_meetinghouse_hub') . '</option>';
    foreach ($statuslabel as $code => $lbl) {
        // Excused is for the office to grant, not for a teacher to request.
        if ($code === 'E') {
            continue;
        }
        echo '<option value="' . $code . '">' . s($lbl) . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-12"><label class="form-label" for="reqatt-reason">'
        . get_string('reqatt_reason', 'local_meetinghouse_hub') . '</label>';
    echo '<textarea name="reason" id="reqatt-reason" class="form-control" rows="3" required '
        . 'placeholder="' . s(get_string('reqatt_reasonhint', 'local_meetinghouse_hub')) . '"></textarea></div>';

    echo '<div class="col-12">';
    echo '<button type="submit" class="btn btn-primary">'
        . get_string('submitrequest', 'local_meetinghouse_hub') . '</button>';
    echo '</div>';
    echo '</div></form>';
}

// My requests list.
echo '<hr>' . html_writer::tag('h3', get_string('myrequests', 'local_meetinghouse_hub'));
if (empty($myrequests)) {
    echo html_writer::tag('p', get_string('reqatt_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
} else {
    echo '<table class="table table-sm table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('submitted', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('student', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('session', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('from', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('to', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reviewernotes', 'local_meetinghouse_hub') . '</th>'
        . '<th></th></tr></thead><tbody>';
    foreach ($myrequests as $r) {
        $ctx = json_decode($r->targetcontext ?? '{}');
        echo '<tr>';
        echo '<td class="small">' . userdate($r->timecreated, '%Y-%m-%d') . '</td>';
        echo '<td>' . s($ctx->student ?? '-') . '</td>';
        echo '<td class="small">' . s($ctx->date ?? '-') . '</td>';
        echo '<td>' . (int) ($ctx->session ?? 0) . '</td>';
        echo '<td>' . s($ctx->currentstatuslabel ?? '-') . '</td>';
        echo '<td>' . s($ctx->newstatuslabel ?? '-') . '</td>';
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
