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
 * Client portfolio report.
 *
 * One row per client with aggregated cohort
 * metrics: active programs, students, avg attendance, at-risk count.
 * Expandable to see per-cohort rows. PM-only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

if (!is_siteadmin() && !has_capability('local/meetinghouse_transcript:manage', $syscontext)) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_view_client_portfolio', 'local_meetinghouse_transcript')
    );
}

$scope = optional_param('scope', 'active', PARAM_ALPHA); // Either active or all.
$branchfilter = optional_param('branchid', 0, PARAM_INT);

$PAGE->set_url('/local/meetinghouse_transcript/client_portfolio.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('client_portfolio', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('client_portfolio', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('client_portfolio', 'local_meetinghouse_transcript'));

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Confirm schema present.
$dbman = $DB->get_manager();
if (
    !$dbman->table_exists('local_meetinghouse_hub_clients')
    || !$dbman->table_exists('local_meetinghouse_hub_programs')
) {
    echo $OUTPUT->notification(
        get_string('cp_schema_missing', 'local_meetinghouse_transcript'),
        'warning'
    );
    echo $OUTPUT->footer();
    exit;
}

// Filters row.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
]);

// Branch filter.
if ($dbman->table_exists('local_meetinghouse_hub_branches')) {
    [$ownersql, $ownerparams] = school_scope::owner_in_sql('tenantid', 'cpo');
    $branches = $DB->get_records_select(
        'local_meetinghouse_hub_branches',
        $ownersql,
        $ownerparams,
        'name ASC',
        'id, name'
    );
    // Another school's branch id is treated as no filter, the way a
    // cohort filter outside the viewer's list already is.
    if ($branchfilter > 0 && !isset($branches[$branchfilter])) {
        $branchfilter = 0;
    }
    if (count($branches) > 1) {
        $opts = [0 => get_string('cp_all_branches', 'local_meetinghouse_transcript')];
        foreach ($branches as $b) {
            $opts[$b->id] = format_string($b->name);
        }
        echo html_writer::start_div();
        echo html_writer::tag(
            'label',
            get_string('cp_branch', 'local_meetinghouse_transcript'),
            ['for' => 'branchid', 'class' => 'form-label small mb-1']
        );
        echo html_writer::select(
            $opts,
            'branchid',
            $branchfilter,
            false,
            ['id' => 'branchid', 'class' => 'form-select form-select-sm']
        );
        echo html_writer::end_div();
    }
}

// Scope toggle.
$scopeopts = [
    'active' => get_string('cp_scope_active', 'local_meetinghouse_transcript'),
    'all' => get_string('cp_scope_all', 'local_meetinghouse_transcript'),
];
echo html_writer::start_div();
echo html_writer::tag(
    'label',
    get_string('cp_scope', 'local_meetinghouse_transcript'),
    ['for' => 'scope', 'class' => 'form-label small mb-1']
);
echo html_writer::select(
    $scopeopts,
    'scope',
    $scope,
    false,
    ['id' => 'scope', 'class' => 'form-select form-select-sm']
);
echo html_writer::end_div();

echo html_writer::tag(
    'button',
    get_string('apply', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::end_tag('form');

// Load clients.
$clientparams = [];
$clientconds = [];
if ($branchfilter > 0) {
    $clientconds[] = 'c.branchid = :bid';
    $clientparams['bid'] = $branchfilter;
}
// Both must hold for a scoped viewer: the client's branch is their
// school's or shared (here), and it has a program on one of their cohorts
// (the program filter below).
[$clientsql, $clientsqlparams] = school_scope::client_in_sql('c.id', 'cpc');
if ($clientsql !== '') {
    $clientconds[] = $clientsql;
    $clientparams += $clientsqlparams;
}
$clientwhere = $clientconds ? 'WHERE ' . implode(' AND ', $clientconds) : '';
$clients = $DB->get_records_sql(
    "SELECT c.* FROM {local_meetinghouse_hub_clients} c {$clientwhere} ORDER BY c.name ASC",
    $clientparams
);

if (empty($clients)) {
    echo $OUTPUT->notification(
        get_string('cp_no_clients', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Branch name lookup.
$branchmap = [];
if (isset($branches)) {
    foreach ($branches as $b) {
        $branchmap[$b->id] = format_string($b->name);
    }
}

// Per-client rollup.
$clientrows = [];
$now = time();

foreach ($clients as $client) {
    $row = new \stdClass();
    $row->client = $client;
    $row->branch = $branchmap[$client->branchid] ?? '';
    $row->programs = [];

    // Load programs for this client, filtered by scope. A client reaches
    // a school only through its programs' cohorts, so a scoped viewer
    // sees the programs on their school's cohorts and nothing else; a
    // client with none of those drops out with the empty-program filter
    // below.
    $progwhere = 'clientid = :cid';
    $progparams = ['cid' => $client->id];
    if ($scope === 'active') {
        $progwhere .= " AND status = 'active'";
    }
    [$schoolsql, $schoolparams] = school_scope::cohort_in_sql('cohortid', 'cps');
    if ($schoolsql !== '') {
        $progwhere .= " AND {$schoolsql}";
        $progparams += $schoolparams;
    }
    $programs = $DB->get_records_select(
        'local_meetinghouse_hub_programs',
        $progwhere,
        $progparams,
        'startdate DESC, name ASC'
    );

    $row->program_count = count($programs);
    $row->running_count = 0;
    $row->student_total = 0;
    $row->att_values = [];
    $row->at_risk_total = 0;

    foreach ($programs as $prog) {
        if (empty($prog->cohortid)) {
            continue;
        }
        $rollup = \local_meetinghouse_transcript\cohort_analytics::compute_cohort_rollup(
            (int) $prog->cohortid
        );
        $rollup->program = $prog;
        $row->programs[] = $rollup;
        $row->student_total += $rollup->student_count;
        $row->at_risk_total += $rollup->at_risk_count;
        if ($rollup->is_running) {
            $row->running_count++;
        }
        if ($rollup->avg_attendance !== null) {
            $row->att_values[] = $rollup->avg_attendance;
        }
    }

    $row->avg_attendance = !empty($row->att_values)
        ? round(array_sum($row->att_values) / count($row->att_values), 1)
        : null;

    $clientrows[] = $row;
}

// Filter out clients with no programs (after scope filter).
$clientrows = array_filter($clientrows, fn($r) => $r->program_count > 0);
$clientrows = array_values($clientrows);

// Summary cards.
$totalclients = count($clientrows);
$totalrunning = array_sum(array_map(fn($r) => $r->running_count, $clientrows));
$totalstudents = array_sum(array_map(fn($r) => $r->student_total, $clientrows));
$totalatrisk = array_sum(array_map(fn($r) => $r->at_risk_total, $clientrows));

echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('cp_clients', 'local_meetinghouse_transcript'),
     'value' => $totalclients, 'color' => ''],
    ['label' => get_string('cp_running_programs', 'local_meetinghouse_transcript'),
     'value' => $totalrunning, 'color' => ''],
    ['label' => get_string('outcomes_total_students', 'local_meetinghouse_transcript'),
     'value' => $totalstudents, 'color' => ''],
    ['label' => get_string('outcomes_total_at_risk', 'local_meetinghouse_transcript'),
     'value' => $totalatrisk,
     'color' => $totalatrisk > 0 ? 'text-danger' : 'text-success'],
];
foreach ($cards as $card) {
    echo html_writer::start_div('col-6 col-md-3');
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body py-2 px-3');
    echo html_writer::tag('div', $card['label'], ['class' => 'small text-muted']);
    echo html_writer::tag(
        'div',
        $card['value'],
        ['class' => 'h4 mb-0 ' . $card['color']]
    );
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

if (empty($clientrows)) {
    echo $OUTPUT->notification(
        get_string('cp_no_clients_in_scope', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Client cards.
foreach ($clientrows as $row) {
    $client = $row->client;

    echo html_writer::start_div('card mb-3');
    echo html_writer::start_div('card-header d-flex justify-content-between align-items-center');

    // Left: client name + branch badge.
    echo html_writer::start_div();
    echo html_writer::tag(
        'span',
        s($client->name),
        ['class' => 'fw-bold']
    );
    if ($client->shortname) {
        echo ' ' . html_writer::tag(
            'small',
            '(' . s($client->shortname) . ')',
            ['class' => 'text-muted']
        );
    }
    if ($row->branch) {
        echo ' ' . html_writer::tag(
            'span',
            $row->branch,
            ['class' => 'badge text-bg-info ms-2']
        );
    }
    if ($client->contactname) {
        echo html_writer::tag(
            'div',
            s($client->contactname)
                . ($client->contactemail
                    ? ' &middot; ' . s($client->contactemail) : ''),
            ['class' => 'small text-muted']
        );
    }
    echo html_writer::end_div();

    // Right: aggregates.
    $attcell = $row->avg_attendance !== null
        ? ($row->avg_attendance . '% ' . get_string('cp_avg_att', 'local_meetinghouse_transcript'))
        : '';
    echo html_writer::tag(
        'div',
        $row->running_count . ' ' . get_string('cp_running', 'local_meetinghouse_transcript')
        . ' &middot; ' . $row->student_total . ' ' . get_string('students', 'local_meetinghouse_transcript')
        . ($attcell ? ' &middot; ' . $attcell : '')
        . ($row->at_risk_total > 0
            ? ' &middot; ' . html_writer::tag(
                'span',
                $row->at_risk_total . ' '
                . get_string('cp_at_risk', 'local_meetinghouse_transcript'),
                ['class' => 'text-danger fw-semibold']
            )
            : ''),
        ['class' => 'small']
    );

    echo html_writer::end_div(); // Closes card-header.

    // Per-program table.
    echo html_writer::start_div('card-body p-0');
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm mb-0';
    $table->head = [
        get_string('cp_program', 'local_meetinghouse_transcript'),
        get_string('cp_status', 'local_meetinghouse_transcript'),
        get_string('outcomes_start', 'local_meetinghouse_transcript'),
        get_string('outcomes_end', 'local_meetinghouse_transcript'),
        get_string('students', 'local_meetinghouse_transcript'),
        get_string('outcomes_attendance', 'local_meetinghouse_transcript'),
        get_string('outcomes_at_risk', 'local_meetinghouse_transcript'),
        '',
    ];

    foreach ($row->programs as $p) {
        $prog = $p->program;
        $statusbadge = match ($prog->status) {
            'active' => $p->is_running
                ? html_writer::tag(
                    'span',
                    get_string('outcomes_running', 'local_meetinghouse_transcript'),
                    ['class' => 'badge text-bg-success']
                )
                : html_writer::tag('span',
                    get_string('cp_status_active', 'local_meetinghouse_transcript'),
                    ['class' => 'badge text-bg-primary']),
            'completed' => html_writer::tag(
                'span',
                get_string('cp_status_completed', 'local_meetinghouse_transcript'),
                ['class' => 'badge text-bg-secondary']
            ),
            default => html_writer::tag(
                'span',
                s($prog->status),
                ['class' => 'badge text-bg-light']
            ),
        };

        $attclass = ($p->avg_attendance !== null && $p->avg_attendance < 80)
            ? 'text-danger fw-bold' : '';
        $attcell = $p->avg_attendance !== null
            ? html_writer::tag(
                'span',
                $p->avg_attendance . '%',
                ['class' => $attclass]
            )
            : html_writer::tag('span', '-', ['class' => 'text-muted']);

        $atriskcell = $p->at_risk_count > 0
            ? html_writer::tag(
                'span',
                $p->at_risk_count,
                ['class' => 'badge text-bg-warning']
            )
            : html_writer::tag('span', '0', ['class' => 'text-muted']);

        $progname = s($prog->name);
        if (!empty($p->cohortname)) {
            $progname .= html_writer::tag(
                'div',
                s($p->cohortname),
                ['class' => 'small text-muted']
            );
        }

        $dashurl = new moodle_url(
            '/local/meetinghouse_transcript/dashboard.php',
            ['cohortid' => $p->cohortid]
        );

        $table->data[] = [
            $progname,
            $statusbadge,
            $prog->startdate
                ? userdate($prog->startdate, get_string('strftimedatefullshort', 'langconfig'))
                : ($p->start_date
                    ? userdate($p->start_date, get_string('strftimedatefullshort', 'langconfig'))
                    : html_writer::tag('span', '-', ['class' => 'text-muted'])),
            $prog->enddate
                ? userdate($prog->enddate, get_string('strftimedatefullshort', 'langconfig'))
                : ($p->end_date
                    ? userdate($p->end_date, get_string('strftimedatefullshort', 'langconfig'))
                    : html_writer::tag('span', '-', ['class' => 'text-muted'])),
            $p->student_count,
            $attcell,
            $atriskcell,
            html_writer::link(
                $dashurl,
                get_string('dashboard', 'local_meetinghouse_transcript'),
                ['class' => 'btn btn-sm btn-outline-primary']
            ),
        ];
    }

    echo html_writer::table($table);
    echo html_writer::end_div(); // Closes card-body.
    echo html_writer::end_div(); // Closes card.
}

echo $OUTPUT->footer();
