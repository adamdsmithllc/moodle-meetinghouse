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
 * Login IP audit.
 *
 * Flags IP addresses that more than one distinct account signed in from
 * over a chosen window. Intended as a first-pass screen for account
 * impersonation; confirm any hit on the Exam login forensics page, since
 * shared lab IPs are expected behind a single public gateway.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/login_audit.php');
$PAGE->set_title(get_string('link_login_audit', $component));
$PAGE->set_heading(get_string('link_login_audit', $component));
$PAGE->set_pagelayout('admin');

school::stop_if_no_school();

$dateparam = optional_param('date', '', PARAM_RAW);
$starttime = optional_param('starttime', '00:00', PARAM_RAW);
$endtime = optional_param('endtime', '23:59', PARAM_RAW);
$minusers = optional_param('minusers', 2, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$ip = optional_param('ip', '', PARAM_RAW);

// The whole audit is anchored to the site timezone, so timings read the
// same whoever is looking and wherever the server clock is set.
$auditzone = core_date::get_server_timezone();
$tz = new \DateTimeZone($auditzone);

$dayobj = \DateTime::createFromFormat('Y-m-d', $dateparam, $tz);
if ($dayobj === false) {
    $dayobj = new \DateTime('now', $tz);
}
$date = $dayobj->format('Y-m-d');
if (!preg_match('/^\d{1,2}:\d{2}$/', $starttime)) {
    $starttime = '00:00';
}
if (!preg_match('/^\d{1,2}:\d{2}$/', $endtime)) {
    $endtime = '23:59';
}

$fromobj = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . $starttime, $tz);
$toobj = \DateTime::createFromFormat('Y-m-d H:i', $date . ' ' . $endtime, $tz);
$from = $fromobj ? $fromobj->getTimestamp() : (new \DateTime('now', $tz))->getTimestamp();
$to = $toobj ? $toobj->getTimestamp() : ($from + DAYSECS);
if ($to <= $from) {
    $to = $from + HOURSECS;
    $bumped = new \DateTime('@' . $to);
    $bumped->setTimezone($tz);
    $endtime = $bumped->format('H:i');
}
$minusers = max(2, $minusers);

$loginevent = '\\core\\event\\user_loggedin';

// Every query below reads only the viewer's school's people, so a shared IP
// is counted and listed by that school's accounts alone and another school's
// logins never show, not even as a number.
[$logscope, $logscopeparams] = school::and_person('l.userid', 'las');
[$envscope, $envscopeparams] = school::and_person('le.userid', 'les');

// Drill-down: every login from one IP in the window, account and time.
if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
    $logins = $DB->get_records_sql(
        "SELECT id, userid, timecreated
           FROM {logstore_standard_log} l
          WHERE eventname = :ev
            AND timecreated >= :from
            AND timecreated <= :to
            AND userid > 1
            AND ip = :ip{$logscope}
       ORDER BY timecreated ASC",
        ['ev' => $loginevent, 'from' => $from, 'to' => $to, 'ip' => $ip] + $logscopeparams
    );

    $dnames = [];
    if ($logins) {
        $uids = [];
        foreach ($logins as $l) {
            $uids[(int) $l->userid] = true;
        }
        $urecs = $DB->get_records_list(
            'user',
            'id',
            array_keys($uids),
            '',
            'id, firstname, lastname, username'
        );
        foreach ($urecs as $u) {
            $dnames[$u->id] = trim($u->firstname . ' ' . $u->lastname)
                . ' (' . $u->username . ')';
        }
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('loginaudit_loginsfrom', $component, s($ip)));

    $backurl = new moodle_url('/blocks/meetinghouse_admin/login_audit.php', [
        'date' => $date, 'starttime' => $starttime,
        'endtime' => $endtime, 'minusers' => $minusers,
    ]);
    echo html_writer::tag('p', html_writer::link($backurl, get_string('loginaudit_back', $component)));
    echo html_writer::tag('p', get_string('loginaudit_ipsummary', $component, (object) [
        'date' => $date, 'start' => s($starttime), 'end' => s($endtime), 'zone' => s($auditzone),
        'logins' => count($logins), 'accounts' => count($dnames)]), ['class' => 'text-muted']);

    if (!$logins) {
        echo $OUTPUT->notification(get_string('loginaudit_nologins', $component), 'info');
        echo $OUTPUT->footer();
        exit;
    }

    $dtable = new html_table();
    $dtable->head = [
        get_string('forensics_col_time', $component),
        get_string('forensics_col_account', $component),
        get_string('forensics_col_userid', $component),
    ];
    $dtable->attributes['class'] = 'generaltable';
    foreach ($logins as $l) {
        $dtable->data[] = [
            userdate((int) $l->timecreated, '%Y-%m-%d %H:%M:%S', $auditzone),
            s($dnames[(int) $l->userid] ?? get_string('loginaudit_userid', $component, (int) $l->userid)),
            (int) $l->userid,
        ];
    }
    echo html_writer::table($dtable);

    // Captured connection detail: only for logins since capture was enabled.
    $env = $DB->get_records_sql(
        "SELECT id, userid, rawremote, xff, useragent, seat, device, timecreated
           FROM {block_meetinghouse_admin_login_env} le
          WHERE remoteaddr = :ip
            AND timecreated >= :from
            AND timecreated <= :to{$envscope}
       ORDER BY timecreated ASC",
        ['ip' => $ip, 'from' => $from, 'to' => $to] + $envscopeparams
    );

    echo $OUTPUT->heading(get_string('loginaudit_capture', $component), 4);
    echo html_writer::tag('p', get_string('loginaudit_capture_intro', $component), ['class' => 'text-muted']);

    if (!$env) {
        echo $OUTPUT->notification(get_string('loginaudit_nocapture', $component), 'info');
    } else {
        $envnames = [];
        $euids = [];
        foreach ($env as $e) {
            $euids[(int) $e->userid] = true;
        }
        $erecs = $DB->get_records_list(
            'user',
            'id',
            array_keys($euids),
            '',
            'id, firstname, lastname, username'
        );
        foreach ($erecs as $u) {
            $envnames[$u->id] = trim($u->firstname . ' ' . $u->lastname)
                . ' (' . $u->username . ')';
        }

        $etable = new html_table();
        // REMOTE_ADDR and X-Forwarded-For are the server variable and the
        // header by their own names, which no language renames.
        $etable->head = [
            get_string('forensics_col_time', $component),
            get_string('forensics_col_account', $component),
            'REMOTE_ADDR',
            'X-Forwarded-For',
            get_string('loginaudit_col_seat', $component),
            get_string('loginaudit_col_device', $component),
            get_string('loginaudit_col_useragent', $component),
        ];
        $etable->attributes['class'] = 'generaltable';
        foreach ($env as $e) {
            $etable->data[] = [
                userdate((int) $e->timecreated, '%Y-%m-%d %H:%M:%S', $auditzone),
                s($envnames[(int) $e->userid] ?? get_string('loginaudit_userid', $component, (int) $e->userid)),
                s($e->rawremote ?? '-'),
                s($e->xff ?? '-'),
                s($e->seat ?? '-'),
                s($e->device ?? '-'),
                s($e->useragent ?? '-'),
            ];
        }
        echo html_writer::table($etable);
    }

    echo $OUTPUT->footer();
    exit;
}

// IPs used by more than one distinct account in the window.
$ips = $DB->get_records_sql(
    "SELECT ip,
            COUNT(DISTINCT userid) AS usercount,
            COUNT(*) AS logins,
            MIN(timecreated) AS firstseen,
            MAX(timecreated) AS lastseen
       FROM {logstore_standard_log} l
      WHERE eventname = :ev
        AND timecreated >= :from
        AND timecreated <= :to
        AND userid > 1
        AND ip IS NOT NULL AND ip <> ''{$logscope}
   GROUP BY ip
     HAVING COUNT(DISTINCT userid) >= :minusers
   ORDER BY usercount DESC, ip ASC",
    ['ev' => $loginevent, 'from' => $from, 'to' => $to, 'minusers' => $minusers] + $logscopeparams
);

// Bulk-resolve the accounts behind each flagged IP without an N+1 loop.
$rows = [];
if ($ips) {
    $iplist = array_keys($ips);
    [$insql, $inparams] = $DB->get_in_or_equal($iplist, SQL_PARAMS_NAMED, 'ip');
    $inparams['ev'] = $loginevent;
    $inparams['from'] = $from;
    $inparams['to'] = $to;
    $rs = $DB->get_recordset_sql(
        "SELECT ip, userid, COUNT(*) AS logins
           FROM {logstore_standard_log} l
          WHERE eventname = :ev
            AND timecreated >= :from
            AND timecreated <= :to
            AND userid > 1
            AND ip {$insql}{$logscope}
       GROUP BY ip, userid",
        $inparams + $logscopeparams
    );

    $usersbyip = [];
    $alluserids = [];
    foreach ($rs as $p) {
        $usersbyip[$p->ip][] = ['uid' => (int) $p->userid, 'logins' => (int) $p->logins];
        $alluserids[(int) $p->userid] = true;
    }
    $rs->close();

    $names = [];
    if ($alluserids) {
        $urecs = $DB->get_records_list(
            'user',
            'id',
            array_keys($alluserids),
            '',
            'id, firstname, lastname, username'
        );
        foreach ($urecs as $u) {
            $names[$u->id] = trim($u->firstname . ' ' . $u->lastname)
                . ' (' . $u->username . ')';
        }
    }

    // Distinct device cookies seen per flagged IP in the window. Only
    // populated for logins since device capture was enabled.
    $devicesbyip = [];
    [$dinsql, $dinparams] = $DB->get_in_or_equal($iplist, SQL_PARAMS_NAMED, 'dip');
    $dinparams['from'] = $from;
    $dinparams['to'] = $to;
    $drs = $DB->get_recordset_sql(
        "SELECT remoteaddr, COUNT(DISTINCT device) AS devices
           FROM {block_meetinghouse_admin_login_env} le
          WHERE remoteaddr {$dinsql}
            AND timecreated >= :from
            AND timecreated <= :to
            AND device IS NOT NULL AND device <> ''{$envscope}
       GROUP BY remoteaddr",
        $dinparams + $envscopeparams
    );
    foreach ($drs as $d) {
        $devicesbyip[$d->remoteaddr] = (int) $d->devices;
    }
    $drs->close();

    foreach ($ips as $ip => $agg) {
        $entries = $usersbyip[$ip] ?? [];
        usort($entries, fn($x, $y) => $y['logins'] <=> $x['logins']);
        $who = [];
        foreach ($entries as $e) {
            $who[] = get_string('loginaudit_who', $component, (object) [
                'name' => $names[$e['uid']] ?? get_string('loginaudit_userid', $component, $e['uid']),
                'logins' => $e['logins']]);
        }
        $rows[] = (object) [
            'ip' => $ip,
            'usercount' => (int) $agg->usercount,
            'logins' => (int) $agg->logins,
            'firstseen' => (int) $agg->firstseen,
            'lastseen' => (int) $agg->lastseen,
            'devices' => $devicesbyip[$ip] ?? null,
            'who' => $who,
        ];
    }
}

if ($download === 'csv') {
    require_once($CFG->libdir . '/csvlib.class.php');
    $export = new \csv_export_writer();
    $export->set_filename('login_ip_audit');
    $export->add_data([
        get_string('forensics_col_ip', $component),
        get_string('loginaudit_col_accountcount', $component),
        get_string('loginaudit_col_devicecount', $component),
        get_string('loginaudit_col_logins', $component),
        get_string('loginaudit_col_firstseen', $component),
        get_string('loginaudit_col_lastseen', $component),
        get_string('forensics_accounts', $component),
    ]);
    foreach ($rows as $r) {
        $export->add_data([
            $r->ip,
            $r->usercount,
            $r->devices === null ? get_string('loginaudit_na', $component) : $r->devices,
            $r->logins,
            userdate($r->firstseen, '%Y-%m-%d %H:%M', $auditzone),
            userdate($r->lastseen, '%Y-%m-%d %H:%M', $auditzone),
            implode('; ', $r->who),
        ]);
    }
    $export->download_file();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_login_audit', $component));

echo html_writer::tag('p', get_string('loginaudit_intro', $component, s($auditzone)), ['class' => 'text-muted']);

// Filter form.
echo html_writer::start_tag('form', ['method' => 'get',
    'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
echo html_writer::start_div('card p-3');
echo html_writer::start_div('row g-3');

echo html_writer::start_div('col-md-3');
echo html_writer::tag(
    'label',
    get_string('forensics_date', $component),
    ['class' => 'form-label small', 'for' => 'loginaudit-date']
);
echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'date', 'id' => 'loginaudit-date',
    'value' => $date, 'class' => 'form-control']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag(
    'label',
    get_string('forensics_starttime', $component),
    ['class' => 'form-label small', 'for' => 'loginaudit-starttime']
);
echo html_writer::empty_tag('input', ['type' => 'time', 'name' => 'starttime', 'id' => 'loginaudit-starttime',
    'value' => $starttime, 'class' => 'form-control']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag(
    'label',
    get_string('forensics_endtime', $component),
    ['class' => 'form-label small', 'for' => 'loginaudit-endtime']
);
echo html_writer::empty_tag('input', ['type' => 'time', 'name' => 'endtime', 'id' => 'loginaudit-endtime',
    'value' => $endtime, 'class' => 'form-control']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-3');
echo html_writer::tag(
    'label',
    get_string('loginaudit_minaccounts', $component),
    ['class' => 'form-label small', 'for' => 'loginaudit-minusers']
);
echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'minusers', 'id' => 'loginaudit-minusers',
    'value' => $minusers, 'min' => 2, 'class' => 'form-control']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2 d-flex align-items-end');
echo html_writer::tag(
    'button',
    get_string('loginaudit_apply', $component),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_div();

echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

// Summary badges.
$totalaccounts = 0;
foreach ($rows as $r) {
    $totalaccounts += $r->usercount;
}
echo html_writer::start_div('d-flex gap-3 mb-3 flex-wrap');
foreach (
    [
    [get_string('loginaudit_flaggedips', $component), count($rows), count($rows) > 0
        ? 'background:#c0392b;color:#fff' : 'background:#2c3e50;color:#fff'],
    [get_string('incident_window', $component), $starttime . '-' . $endtime, 'background:#2c3e50;color:#fff'],
    [get_string('loginaudit_minaccounts_short', $component), $minusers, 'background:#2471a3;color:#fff'],
    ] as [$label, $val, $style]
) {
    echo html_writer::div(
        html_writer::tag('span', s($val), ['class' => 'badge fs-6', 'style' => $style])
        . html_writer::div($label, 'small text-muted'),
        'text-center'
    );
}
echo html_writer::end_div();

if (empty($rows)) {
    echo $OUTPUT->notification(get_string('loginaudit_noflagged', $component, $minusers - 1), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Action bar: CSV + client-side filter.
$csvurl = new moodle_url('/blocks/meetinghouse_admin/login_audit.php', [
    'date' => $date, 'starttime' => $starttime, 'endtime' => $endtime,
    'minusers' => $minusers, 'download' => 'csv',
]);
echo html_writer::start_div('d-flex gap-2 mb-3 align-items-center flex-wrap');
echo html_writer::link(
    $csvurl,
    get_string('loginaudit_exportcsv', $component),
    ['class' => 'btn btn-sm', 'style' => 'background:#2c3e50;color:#fff']
);
echo html_writer::empty_tag('input', ['type' => 'text', 'id' => 'ip-filter',
    'class' => 'form-control form-control-sm', 'style' => 'max-width:280px',
    'placeholder' => get_string('loginaudit_filter', $component),
    'aria-label' => get_string('loginaudit_filter', $component)]);
// The row filter module fills the count.
echo html_writer::tag('span', '', ['id' => 'ip-filter-count', 'class' => 'small', 'style' => 'color:#2c3e50']);
echo html_writer::end_div();

$table = new html_table();
$table->id = 'login-audit-table';
$table->head = [
    get_string('forensics_col_ip', $component),
    get_string('loginaudit_col_accountcount', $component),
    get_string('loginaudit_col_devicecount', $component),
    get_string('loginaudit_col_logins', $component),
    get_string('loginaudit_col_firstseen', $component),
    get_string('loginaudit_col_lastseen', $component),
    get_string('forensics_accounts', $component),
];
$table->attributes['class'] = 'generaltable';
foreach ($rows as $r) {
    $badge = $r->usercount >= 3
        ? '<span class="badge" style="background:#c0392b;color:#fff">' . $r->usercount . '</span>'
        : '<span class="badge" style="background:#e67e22;color:#fff">' . $r->usercount . '</span>';
    $ipurl = new moodle_url('/blocks/meetinghouse_admin/login_audit.php', [
        'ip' => $r->ip, 'date' => $date, 'starttime' => $starttime,
        'endtime' => $endtime, 'minusers' => $minusers,
    ]);
    if ($r->devices === null) {
        $devcell = html_writer::tag('span', get_string('loginaudit_na', $component), ['class' => 'text-muted']);
    } else if ($r->devices < $r->usercount) {
        $devcell = '<span class="badge" style="background:#c0392b;color:#fff">'
            . $r->devices . '</span> ' . html_writer::tag(
                'span',
                get_string('loginaudit_fewerdevices', $component),
                ['class' => 'small text-muted']
            );
    } else {
        $devcell = '<span class="badge" style="background:#27ae60;color:#fff">'
            . $r->devices . '</span>';
    }
    $table->data[] = [
        '<a href="' . $ipurl->out() . '">' . s($r->ip) . '</a>',
        $badge,
        $devcell,
        $r->logins,
        userdate($r->firstseen, '%Y-%m-%d %H:%M', $auditzone),
        userdate($r->lastseen, '%Y-%m-%d %H:%M', $auditzone),
        s(implode(', ', $r->who)),
    ];
}
echo html_writer::table($table);

// Client-side row filter, mirroring the integrity report.
$PAGE->requires->js_call_amd(
    'block_meetinghouse_admin/row_filter',
    'init',
    ['ip-filter', '#login-audit-table tbody tr', 'ip-filter-count']
);

echo $OUTPUT->footer();
