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
 * Exam login forensics.
 *
 * Web front end for the impersonation forensics engine: reconstructs a
 * timestamped login and attempt timeline for one or two accounts over an
 * exam window, derives each account's home IP, and flags IP swaps, shared
 * IPs, and close logins. Offers a plain-text download for the case file.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\forensics_engine;
use block_meetinghouse_admin\local\school;

require_login();
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/exam_forensics.php');
$PAGE->set_title(get_string('link_exam_forensics', $component));
$PAGE->set_heading(get_string('link_exam_forensics', $component));
$PAGE->set_pagelayout('admin');

school::stop_if_no_school();

$acct1 = trim(optional_param('acct1', '', PARAM_RAW));
$acct2 = trim(optional_param('acct2', '', PARAM_RAW));
$dateparam = optional_param('date', '', PARAM_RAW);
$starttime = optional_param('starttime', '07:30', PARAM_RAW);
$endtime = optional_param('endtime', '09:00', PARAM_RAW);
$courseid = optional_param('courseid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

// The window is typed and shown in the site timezone, whoever is looking.
$auditzone = forensics_engine::zone();
$tz = new \DateTimeZone($auditzone);

$dayobj = \DateTime::createFromFormat('Y-m-d', $dateparam, $tz);
if ($dayobj === false) {
    $dayobj = new \DateTime('now', $tz);
}
$date = $dayobj->format('Y-m-d');
if (!preg_match('/^\d{1,2}:\d{2}$/', $starttime)) {
    $starttime = '07:30';
}
if (!preg_match('/^\d{1,2}:\d{2}$/', $endtime)) {
    $endtime = '09:00';
}
$fromobj = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . $starttime, $tz);
$toobj = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . $endtime, $tz);
$from = $fromobj ? $fromobj->getTimestamp() : (new \DateTime('now', $tz))->getTimestamp();
$to = $toobj ? $toobj->getTimestamp() : ($from + (2 * HOURSECS));
if ($to <= $from) {
    $to = $from + HOURSECS;
    $bumped = new \DateTime('@' . $to);
    $bumped->setTimezone($tz);
    $endtime = $bumped->format('H:i');
}

// Resolve accounts entered as numeric id, username, or email.

$errors = [];
$userids = [];
if ($acct1 !== '') {
    $id1 = forensics_engine::resolve_account($acct1);
    if ($id1 === null) {
        $errors[] = get_string('forensics_account1_notfound', $component, s($acct1));
    } else {
        $userids[] = $id1;
    }
}
if ($acct2 !== '') {
    $id2 = forensics_engine::resolve_account($acct2);
    if ($id2 === null) {
        $errors[] = get_string('forensics_account2_notfound', $component, s($acct2));
    } else if (in_array($id2, $userids, true)) {
        $errors[] = get_string('forensics_account2_same', $component);
    } else {
        $userids[] = $id2;
    }
}

$report = null;
if ($userids && !$errors) {
    $report = forensics_engine::build($userids, $from, $to, 30, $courseid);
}

if ($download === 'txt' && $report) {
    $fname = 'exam_forensics_' . $date . '.txt';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    echo forensics_engine::to_text($report);
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_exam_forensics', $component));

echo html_writer::tag('p', get_string('forensics_intro', $component, s($auditzone)), ['class' => 'text-muted']);

// Filter form.
echo html_writer::start_tag('form', ['method' => 'get',
    'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
echo html_writer::start_div('card p-3');
echo html_writer::start_div('row g-3');

$field = function (string $label, string $name, $value, string $type, string $col) {
    echo html_writer::start_div($col);
    echo html_writer::tag('label', $label, ['class' => 'form-label small', 'for' => 'forensics-' . $name]);
    echo html_writer::empty_tag('input', ['type' => $type, 'name' => $name, 'id' => 'forensics-' . $name,
        'value' => $value, 'class' => 'form-control']);
    echo html_writer::end_div();
};

$field(get_string('forensics_account1', $component), 'acct1', $acct1, 'text', 'col-md-3');
$field(get_string('forensics_account2', $component), 'acct2', $acct2, 'text', 'col-md-3');
$field(get_string('forensics_date', $component), 'date', $date, 'date', 'col-md-2');
$field(get_string('forensics_starttime', $component), 'starttime', $starttime, 'time', 'col-md-2');
$field(get_string('forensics_endtime', $component), 'endtime', $endtime, 'time', 'col-md-2');
$field(get_string('forensics_courseid', $component), 'courseid', $courseid ?: '', 'number', 'col-md-2');

echo html_writer::start_div('col-md-2 d-flex align-items-end');
echo html_writer::tag(
    'button',
    get_string('forensics_run', $component),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_div();

echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

foreach ($errors as $e) {
    echo $OUTPUT->notification($e, 'error');
}

if (!$report) {
    if (!$errors) {
        echo $OUTPUT->notification(get_string('forensics_enteraccount', $component), 'info');
    }
    echo $OUTPUT->footer();
    exit;
}

// Download button.
$txturl = new moodle_url('/blocks/meetinghouse_admin/exam_forensics.php', [
    'acct1' => $acct1, 'acct2' => $acct2, 'date' => $date,
    'starttime' => $starttime, 'endtime' => $endtime,
    'courseid' => $courseid, 'download' => 'txt',
]);
echo html_writer::start_div('d-flex gap-2 mb-3 align-items-center flex-wrap');
echo html_writer::link(
    $txturl,
    get_string('forensics_download', $component),
    ['class' => 'btn btn-sm', 'style' => 'background:#2c3e50;color:#fff']
);
echo html_writer::tag(
    'span',
    get_string('forensics_window', $component, (object) [
    'date' => $date, 'start' => s($starttime), 'end' => s($endtime), 'zone' => s($auditzone)]),
    ['class' => 'small text-muted']
);
echo html_writer::end_div();

// Accounts and home IPs.
echo $OUTPUT->heading(get_string('forensics_accounts', $component), 4);
$atable = new html_table();
$atable->head = [
    get_string('forensics_col_label', $component),
    get_string('forensics_col_account', $component),
    get_string('forensics_col_userid', $component),
    get_string('forensics_col_homeip', $component, $report->lookbackdays),
];
$atable->attributes['class'] = 'generaltable';
foreach ($report->userids as $uid) {
    $u = $report->users[$uid] ?? null;
    $name = $u ? trim($u->firstname . ' ' . $u->lastname) . ' (' . $u->username . ')'
        : get_string('forensics_unknown', $component);
    $atable->data[] = [
        $report->labels[$uid],
        s($name),
        $uid,
        s($report->homeips[$uid] ?? get_string('forensics_none_onrecord', $component)),
    ];
}
echo html_writer::table($atable);

// Flags.
echo $OUTPUT->heading(get_string('forensics_flags', $component), 4);
if (!$report->flags) {
    echo $OUTPUT->notification(get_string('forensics_noflags', $component), 'info');
} else {
    echo html_writer::start_tag('ul', ['class' => 'list-unstyled']);
    foreach ($report->flags as $f) {
        $style = $f->level === 'high'
            ? 'background:#c0392b;color:#fff' : 'background:#7f8c8d;color:#fff';
        $tag = get_string($f->level === 'high' ? 'forensics_badge_flag' : 'forensics_badge_note', $component);
        echo html_writer::tag(
            'li',
            html_writer::tag('span', $tag, ['class' => 'badge', 'style' => $style]) . ' '
            . s($f->text),
            ['class' => 'mb-1']
        );
    }
    echo html_writer::end_tag('ul');
}

$eventhead = [
    'time' => get_string('forensics_col_time', $component),
    'account' => get_string('forensics_col_account', $component),
    'ip' => get_string('forensics_col_ip', $component),
    'event' => get_string('forensics_col_event', $component),
];

// Merged timeline.
echo $OUTPUT->heading(get_string('forensics_timeline', $component), 4);
if (!$report->timeline) {
    echo $OUTPUT->notification(get_string('forensics_noevents', $component), 'info');
} else {
    $ttable = new html_table();
    $ttable->head = [$eventhead['time'], $eventhead['account'], $eventhead['ip'], $eventhead['event']];
    $ttable->attributes['class'] = 'generaltable';
    foreach ($report->timeline as $r) {
        $ttable->data[] = [
            forensics_engine::fmt_ts((int) $r->timecreated),
            $report->labels[(int) $r->userid],
            ($r->ip !== null && $r->ip !== '') ? s($r->ip) : '-',
            s($r->eventname),
        ];
    }
    echo html_writer::table($ttable);
}

// Attempt events.
echo $OUTPUT->heading(get_string('forensics_attemptevents', $component), 4);
if (!$report->attemptrows) {
    echo $OUTPUT->notification(get_string('forensics_noattempts', $component), 'info');
} else {
    $etable = new html_table();
    $etable->head = [$eventhead['account'], $eventhead['time'], $eventhead['ip'], $eventhead['event']];
    $etable->attributes['class'] = 'generaltable';
    foreach ($report->attemptrows as $r) {
        $etable->data[] = [
            $report->labels[(int) $r->userid],
            forensics_engine::fmt_ts((int) $r->timecreated),
            ($r->ip !== null && $r->ip !== '') ? s($r->ip) : '-',
            s($r->eventname),
        ];
    }
    echo html_writer::table($etable);
}

echo $OUTPUT->footer();
