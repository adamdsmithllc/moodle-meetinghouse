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
 * Academic integrity incident report.
 *
 * Assembles a consistent, printable incident record: header metadata,
 * accounts involved, proctor observation, a forensic key-event extract
 * from the login/attempt log, and the finding. Offers a plain-text
 * download for the disciplinary file.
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
$PAGE->set_url('/blocks/meetinghouse_admin/incident_report.php');
$PAGE->set_title(get_string('link_incident_report', $component));
$PAGE->set_heading(get_string('link_incident_report', $component));
$PAGE->set_pagelayout('admin');

school::stop_if_no_school();

$title = trim(optional_param('title', '', PARAM_TEXT));
$location = trim(optional_param('location', '', PARAM_TEXT));
$proctor = trim(optional_param('proctor', '', PARAM_TEXT));
$observed = trim(optional_param('observed', '', PARAM_RAW));
$action = trim(optional_param('action', '', PARAM_RAW));
$acct1 = trim(optional_param('acct1', '', PARAM_RAW));
$acct2 = trim(optional_param('acct2', '', PARAM_RAW));
$dateparam = optional_param('date', '', PARAM_RAW);
$starttime = optional_param('starttime', '07:30', PARAM_RAW);
$endtime = optional_param('endtime', '09:00', PARAM_RAW);
$courseid = optional_param('courseid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$generate = optional_param('generate', 0, PARAM_INT);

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
}

$errors = [];
$userids = [];
foreach ([$acct1, $acct2] as $raw) {
    if ($raw === '') {
        continue;
    }
    $uid = forensics_engine::resolve_account($raw);
    if ($uid === null) {
        $errors[] = get_string('incident_accountnotfound', $component, s($raw));
    } else if (!in_array($uid, $userids, true)) {
        $userids[] = $uid;
    }
}

$report = null;
if ($generate && $userids && !$errors) {
    $report = forensics_engine::build($userids, $from, $to, 30, $courseid);
}

// A login or key attempt milestone worth putting in an incident exhibit.
$iskeyevent = function (string $eventname): bool {
    return strpos($eventname, 'user_loggedin') !== false
        || (bool) preg_match('/attempt_(started|submitted|graded)$/', $eventname);
};

$unknown = get_string('forensics_unknown', $component);
$noneonrecord = get_string('forensics_none_onrecord', $component);
$tobecompleted = get_string('incident_tobecompleted', $component);
$generated = get_string(
    'incident_timezone',
    $component,
    (object) ['time' => forensics_engine::fmt_ts(time()), 'zone' => $auditzone]
);
$window = get_string(
    'incident_window_value',
    $component,
    (object) ['start' => $starttime, 'end' => $endtime, 'zone' => $auditzone]
);

if ($download === 'txt' && $report) {
    $line = fn(string $key, string $value): string => get_string(
        'incident_txt_line',
        'block_meetinghouse_admin',
        (object) ['label' => get_string($key, 'block_meetinghouse_admin'), 'value' => $value]
    );
    $section = fn(string $key): string => '-- ' . get_string($key, 'block_meetinghouse_admin') . ' --';

    $lines = [];
    $lines[] = '== ' . core_text::strtoupper(get_string('incident_txt_heading', $component)) . ' ==';
    $lines[] = $line('incident_generated', $generated);
    $lines[] = $line('incident_field_title', $title !== '' ? $title : get_string('incident_untitled', $component));
    $lines[] = $line('incident_location', $location !== '' ? $location : '-');
    $lines[] = $line('incident_field_examdate', $date);
    $lines[] = $line('incident_window', $window);
    if ($courseid) {
        $lines[] = $line('incident_courseid', (string) $courseid);
    }
    $lines[] = $line('incident_proctor', $proctor !== '' ? $proctor : '-');

    $lines[] = '';
    $lines[] = $section('incident_accounts');
    foreach ($report->userids as $uid) {
        $u = $report->users[$uid] ?? null;
        $lines[] = get_string('forensics_txt_account', $component, (object) [
            'label' => $report->labels[$uid], 'id' => $uid,
            'name' => $u ? trim($u->firstname . ' ' . $u->lastname) : $unknown,
            'username' => $u ? $u->username : '?']);
        $lines[] = '     ' . get_string('incident_txt_line', $component, (object) [
            'label' => get_string('forensics_col_homeip', $component, $report->lookbackdays),
            'value' => $report->homeips[$uid] ?? $noneonrecord]);
    }

    $lines[] = '';
    $lines[] = $section('incident_observation');
    $lines[] = $observed !== '' ? $observed : $tobecompleted;

    $lines[] = '';
    $lines[] = $section('incident_corroboration');
    $lines[] = get_string('incident_corroboration_note', $component);
    $keyevents = array_filter($report->timeline, fn($r) => $iskeyevent($r->eventname));
    if (!$keyevents) {
        $lines[] = get_string('incident_nomilestones', $component);
    } else {
        foreach ($keyevents as $r) {
            $lines[] = sprintf(
                '%-19s  %-3s  %-15s  %s',
                forensics_engine::fmt_ts((int) $r->timecreated),
                $report->labels[(int) $r->userid],
                ($r->ip !== null && $r->ip !== '') ? $r->ip : '-',
                $r->eventname
            );
        }
    }
    $lines[] = '';
    $lines[] = get_string(
        'incident_txt_line',
        $component,
        (object) ['label' => get_string('forensics_flags', $component), 'value' => '']
    );
    if (!$report->flags) {
        $lines[] = '  ' . get_string('forensics_none', $component);
    } else {
        foreach ($report->flags as $f) {
            $lines[] = '  ' . ($f->level === 'high' ? '[!] ' : '[.] ') . $f->text;
        }
    }

    $lines[] = '';
    $lines[] = $section('incident_finding');
    $lines[] = $action !== '' ? $action : $tobecompleted;

    $lines[] = '';
    $lines[] = get_string('incident_signoff', $component);

    $fname = 'incident_' . $date . '.txt';
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    echo implode("\n", $lines) . "\n";
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_incident_report', $component));

echo html_writer::tag('p', get_string('incident_intro', $component), ['class' => 'text-muted no-print']);

// Form.
echo html_writer::start_tag('form', ['method' => 'get',
    'action' => $PAGE->url->out(false), 'class' => 'mb-4 no-print']);
echo html_writer::start_div('card p-3');
echo html_writer::start_div('row g-3');

$field = function (
    string $label,
    string $name,
    $value,
    string $type = 'text',
    string $col = 'col-md-4'
) {
    echo html_writer::start_div($col);
    echo html_writer::tag('label', $label, ['class' => 'form-label small', 'for' => 'incident-' . $name]);
    echo html_writer::empty_tag('input', ['type' => $type, 'name' => $name, 'id' => 'incident-' . $name,
        'value' => $value, 'class' => 'form-control']);
    echo html_writer::end_div();
};

$field(get_string('incident_field_title', $component), 'title', $title, 'text', 'col-md-6');
$field(get_string('incident_field_location', $component), 'location', $location, 'text', 'col-md-3');
$field(get_string('incident_proctor', $component), 'proctor', $proctor, 'text', 'col-md-3');
$field(get_string('forensics_account1', $component), 'acct1', $acct1, 'text', 'col-md-4');
$field(get_string('forensics_account2', $component), 'acct2', $acct2, 'text', 'col-md-4');
$field(get_string('forensics_courseid', $component), 'courseid', $courseid ?: '', 'number', 'col-md-4');
$field(get_string('incident_field_examdate', $component), 'date', $date, 'date', 'col-md-4');
$field(get_string('forensics_starttime', $component), 'starttime', $starttime, 'time', 'col-md-4');
$field(get_string('forensics_endtime', $component), 'endtime', $endtime, 'time', 'col-md-4');

echo html_writer::start_div('col-12');
echo html_writer::tag(
    'label',
    get_string('incident_field_observation', $component),
    ['class' => 'form-label small', 'for' => 'incident-observed']
);
echo html_writer::tag(
    'textarea',
    s($observed),
    ['name' => 'observed', 'id' => 'incident-observed', 'class' => 'form-control', 'rows' => 3]
);
echo html_writer::end_div();

echo html_writer::start_div('col-12');
echo html_writer::tag(
    'label',
    get_string('incident_field_finding', $component),
    ['class' => 'form-label small', 'for' => 'incident-action']
);
echo html_writer::tag(
    'textarea',
    s($action),
    ['name' => 'action', 'id' => 'incident-action', 'class' => 'form-control', 'rows' => 3]
);
echo html_writer::end_div();

echo html_writer::start_div('col-12');
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'generate', 'value' => 1]);
echo html_writer::tag(
    'button',
    get_string('incident_generate', $component),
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
    if ($generate && !$errors) {
        echo $OUTPUT->notification(get_string('incident_enteraccount', $component), 'info');
    }
    echo $OUTPUT->footer();
    exit;
}

// Action bar.
$params = ['title' => $title, 'location' => $location, 'proctor' => $proctor,
    'observed' => $observed, 'action' => $action, 'acct1' => $acct1,
    'acct2' => $acct2, 'courseid' => $courseid, 'date' => $date,
    'starttime' => $starttime, 'endtime' => $endtime, 'generate' => 1];
$txturl = new moodle_url(
    '/blocks/meetinghouse_admin/incident_report.php',
    array_merge($params, ['download' => 'txt'])
);
echo html_writer::start_div('d-flex gap-2 mb-3 align-items-center flex-wrap no-print');
echo html_writer::link(
    $txturl,
    get_string('incident_download', $component),
    ['class' => 'btn btn-sm', 'style' => 'background:#2c3e50;color:#fff']
);
echo html_writer::tag(
    'button',
    get_string('incident_print', $component),
    ['type' => 'button', 'class' => 'btn btn-sm btn-secondary', 'data-mh-print' => '1']
);
echo html_writer::end_div();
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');

// Printable report body.
echo html_writer::start_div('card p-4');

echo html_writer::tag('h3', $title !== '' ? s($title) : get_string('incident_default_title', $component));
echo '<table class="table table-sm w-auto"><tbody>';
$meta = [
    'incident_generated' => s($generated),
    'incident_location' => $location !== '' ? s($location) : '-',
    'incident_field_examdate' => $date,
    'incident_window' => s($window),
    'incident_proctor' => $proctor !== '' ? s($proctor) : '-',
];
if ($courseid) {
    $meta['incident_courseid'] = $courseid;
}
foreach ($meta as $k => $v) {
    echo html_writer::tag('tr', html_writer::tag('th', get_string($k, $component), ['class' => 'pe-3'])
        . html_writer::tag('td', $v));
}
echo '</tbody></table>';

echo html_writer::tag('h4', get_string('incident_accounts', $component));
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
    $name = $u ? trim($u->firstname . ' ' . $u->lastname) . ' (' . $u->username . ')' : $unknown;
    $atable->data[] = [$report->labels[$uid], s($name), $uid,
        s($report->homeips[$uid] ?? $noneonrecord)];
}
echo html_writer::table($atable);

echo html_writer::tag('h4', get_string('incident_observation', $component));
echo html_writer::tag(
    'div',
    $observed !== '' ? nl2br(s($observed))
    : html_writer::tag('span', $tobecompleted, ['class' => 'text-muted']),
    ['class' => 'border rounded p-2 mb-3']
);

echo html_writer::tag('h4', get_string('incident_corroboration', $component));
echo html_writer::tag('p', get_string('incident_corroboration_note', $component), ['class' => 'text-muted']);
$keyevents = array_filter($report->timeline, fn($r) => $iskeyevent($r->eventname));
if (!$keyevents) {
    echo $OUTPUT->notification(get_string('incident_nomilestones', $component), 'info');
} else {
    $ktable = new html_table();
    $ktable->head = [
        get_string('forensics_col_time', $component),
        get_string('forensics_col_account', $component),
        get_string('forensics_col_ip', $component),
        get_string('forensics_col_event', $component),
    ];
    $ktable->attributes['class'] = 'generaltable';
    foreach ($keyevents as $r) {
        $ktable->data[] = [
            forensics_engine::fmt_ts((int) $r->timecreated),
            $report->labels[(int) $r->userid],
            ($r->ip !== null && $r->ip !== '') ? s($r->ip) : '-',
            s($r->eventname),
        ];
    }
    echo html_writer::table($ktable);
}

if ($report->flags) {
    echo html_writer::start_tag('ul');
    foreach ($report->flags as $f) {
        echo html_writer::tag('li', s($f->text));
    }
    echo html_writer::end_tag('ul');
}

echo html_writer::tag('h4', get_string('incident_finding', $component));
echo html_writer::tag(
    'div',
    $action !== '' ? nl2br(s($action))
    : html_writer::tag('span', $tobecompleted, ['class' => 'text-muted']),
    ['class' => 'border rounded p-2 mb-3']
);

echo html_writer::tag('p', s(get_string('incident_signoff', $component)), ['class' => 'mt-4']);

echo html_writer::end_div();

echo '<style>@media print { .no-print { display:none !important; } }</style>';

echo $OUTPUT->footer();
