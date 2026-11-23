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
 * Program outcomes: one row per cohort of the headline metrics.
 *
 * Program outcomes: one-row-per-cohort table of the headline metrics
 * (students, dates, attendance, grades, behavior, at-risk count) for
 * cross-cohort comparison.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $syscontext);

$scope = optional_param('scope', 'running', PARAM_ALPHA); // Either running or all.
$sort = optional_param('sort', 'start', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'desc', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/program_outcomes.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('program_outcomes', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('program_outcomes', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('program_outcomes', 'local_meetinghouse_transcript'));

// Scope toggle.
$runningurl = new moodle_url($PAGE->url, ['scope' => 'running']);
$allurl = new moodle_url($PAGE->url, ['scope' => 'all']);
echo html_writer::start_div('btn-group mb-3');
echo html_writer::link(
    $runningurl,
    get_string('scope_running', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'running' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::link(
    $allurl,
    get_string('scope_all', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'all' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::end_div();

// Load cohorts: a site admin sees every one, a school member their own.
$allcohorts = school_scope::cohorts('id, name');
if (empty($allcohorts)) {
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
        : get_string('no_cohorts_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Compute rollups. Slow path - this is an admin-only report that iterates
// student_data per cohort. For the "running" scope we filter out empty
// cohorts up front to skip the heavy work.
$rows = [];
foreach ($allcohorts as $c) {
    $rollup = \local_meetinghouse_transcript\cohort_analytics::compute_cohort_rollup((int) $c->id);
    if ($rollup->student_count === 0) {
        continue;
    }
    if ($scope === 'running' && !$rollup->is_running) {
        continue;
    }
    $rows[] = $rollup;
}

if (empty($rows)) {
    echo $OUTPUT->notification(
        $scope === 'running'
            ? get_string('outcomes_no_running', 'local_meetinghouse_transcript')
            : get_string('report_nothing_yet', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Sort.
$sortmap = [
    'cohort' => fn($a, $b) => strnatcasecmp($a->cohortname, $b->cohortname),
    'students' => fn($a, $b) => $a->student_count <=> $b->student_count,
    'start' => fn($a, $b) => ($a->start_date ?? 0) <=> ($b->start_date ?? 0),
    'end' => fn($a, $b) => ($a->end_date ?? 0) <=> ($b->end_date ?? 0),
    'attendance' => fn($a, $b) => ($a->avg_attendance ?? -1) <=> ($b->avg_attendance ?? -1),
    'grade' => fn($a, $b) => ($a->avg_grade ?? -1) <=> ($b->avg_grade ?? -1),
    'behavior' => fn($a, $b) => ($a->avg_behavior ?? -1) <=> ($b->avg_behavior ?? -1),
    'risk' => fn($a, $b) => $a->at_risk_count <=> $b->at_risk_count,
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// Sortable column header helper.
$sortlink = function (string $key, string $label) use ($PAGE, $OUTPUT, $sort, $dir, $scope): string {
    $newdir = ($sort === $key && $dir === 'desc') ? 'asc' : 'desc';
    $url = new moodle_url($PAGE->url, [
        'sort' => $key, 'dir' => $newdir, 'scope' => $scope,
    ]);
    $arrow = '';
    if ($sort === $key) {
        $arrow = ' ' . ($dir === 'asc'
            ? $OUTPUT->pix_icon('t/sort_asc', get_string('asc'))
            : $OUTPUT->pix_icon('t/sort_desc', get_string('desc')));
    }
    return html_writer::link(
        $url,
        s($label) . $arrow,
        ['class' => 'text-decoration-none']
    );
};

// Summary cards.
$totalstudents = array_sum(array_map(fn($r) => $r->student_count, $rows));
$totalatrisk = array_sum(array_map(fn($r) => $r->at_risk_count, $rows));
$attpool = array_filter(
    array_map(fn($r) => $r->avg_attendance, $rows),
    fn($v) => $v !== null
);
$avgatt = $attpool ? round(array_sum($attpool) / count($attpool), 1) : null;

echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('outcomes_cohorts', 'local_meetinghouse_transcript'),
     'value' => count($rows), 'color' => ''],
    ['label' => get_string('outcomes_total_students', 'local_meetinghouse_transcript'),
     'value' => $totalstudents, 'color' => ''],
    ['label' => get_string('outcomes_avg_attendance', 'local_meetinghouse_transcript'),
     'value' => $avgatt !== null ? $avgatt . '%' : '-',
     'color' => ($avgatt !== null && $avgatt < 80) ? 'text-danger' : 'text-success'],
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
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

// Main table.
$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('cohort', get_string('cohort', 'local_meetinghouse_transcript')),
    $sortlink('students', get_string('students', 'local_meetinghouse_transcript')),
    $sortlink('start', get_string('outcomes_start', 'local_meetinghouse_transcript')),
    $sortlink('end', get_string('outcomes_end', 'local_meetinghouse_transcript')),
    $sortlink('attendance', get_string('outcomes_attendance', 'local_meetinghouse_transcript')),
    $sortlink('grade', get_string('outcomes_grade', 'local_meetinghouse_transcript')),
    $sortlink('behavior', get_string('outcomes_behavior', 'local_meetinghouse_transcript')),
    $sortlink('risk', get_string('outcomes_at_risk', 'local_meetinghouse_transcript')),
    '',
];

$fmt = function ($val, $suffix = '%') {
    if ($val === null) {
        return html_writer::tag('span', '-', ['class' => 'text-muted']);
    }
    return $val . $suffix;
};
$fmtcolored = function ($val, $threshold = 80, $suffix = '%') {
    if ($val === null) {
        return html_writer::tag('span', '-', ['class' => 'text-muted']);
    }
    $cls = $val < $threshold ? 'text-danger fw-bold' : '';
    return html_writer::tag('span', $val . $suffix, ['class' => $cls]);
};

foreach ($rows as $r) {
    $dashurl = new moodle_url(
        '/local/meetinghouse_transcript/dashboard.php',
        ['cohortid' => $r->cohortid]
    );

    $cohortcell = html_writer::tag(
        'span',
        format_string($r->cohortname),
        ['class' => 'fw-semibold']
    );
    if ($r->is_running) {
        $cohortcell .= ' ' . html_writer::tag(
            'span',
            get_string('outcomes_running', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-success']
        );
    }

    $atriskcell = $r->at_risk_count > 0
        ? html_writer::tag(
            'span',
            $r->at_risk_count,
            ['class' => 'badge text-bg-warning']
        )
        : html_writer::tag('span', '0', ['class' => 'text-muted']);

    $table->data[] = [
        $cohortcell,
        $r->student_count,
        $r->start_date ? userdate($r->start_date, get_string('strftimedatefullshort', 'langconfig'))
            : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $r->end_date ? userdate($r->end_date, get_string('strftimedatefullshort', 'langconfig'))
            : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $fmtcolored($r->avg_attendance, 80),
        $fmtcolored($r->avg_grade, 60),
        $fmt($r->avg_behavior),
        $atriskcell,
        html_writer::link(
            $dashurl,
            get_string('dashboard', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-sm btn-outline-primary']
        ),
    ];
}

echo html_writer::table($table);

echo $OUTPUT->footer();
