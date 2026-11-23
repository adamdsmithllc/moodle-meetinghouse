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
 * Per-cohort grade distribution.
 *
 * Histogram of student average grades
 * across academic courses, plus a per-student list sortable by grade.
 * Scope auto-detects: admin/viewall sees all; others see only cohorts
 * they coordinate.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$sort = optional_param('sort', 'grade', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'desc', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/grade_distribution.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('gd_heading', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('gd_heading', 'local_meetinghouse_transcript'));

// Visible cohorts (same rule as attendance_summary.php).
$canseeall = is_siteadmin()
    || has_capability('local/meetinghouse_transcript:manage', $syscontext)
    || has_capability('local/meetinghouse_transcript:viewall', $syscontext);

// Viewall and manage holders see their school's cohorts. Anyone else needs
// the cohort reports capability as well as a coordinator mapping, so a
// mapping left behind after a role was taken away opens nothing.
if (!$canseeall) {
    \local_meetinghouse_transcript\report_access::require_can('local/meetinghouse_transcript:viewcohortreports');
}

if ($canseeall) {
    $cohorts = school_scope::cohorts('id, name');
} else {
    // A coordinator is still bounded by their school, so a mapping left
    // behind after they were removed from it shows nothing.
    $cohorts = school_scope::filter_cohorts($DB->get_records_sql(
        "SELECT DISTINCT c.id, c.name
           FROM {cohort} c
           JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
          WHERE cc.userid = :uid
       ORDER BY c.name ASC",
        ['uid' => $USER->id]
    ));
}

if (empty($cohorts)) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('gd_heading', 'local_meetinghouse_transcript'));
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
            : get_string(
                $canseeall ? 'no_cohorts_found' : 'at_risk_no_cohorts_assigned',
                'local_meetinghouse_transcript'
            ),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

if ($cohortid <= 0 || !isset($cohorts[$cohortid])) {
    $cohortid = (int) array_key_first($cohorts);
}
$cohort = $cohorts[$cohortid];

// Collect per-student average grade across their academic courses.
$students = \local_meetinghouse_transcript\data_collector::collect_cohort_data($cohortid);

$rows = [];
foreach ($students as $data) {
    if (empty($data['student'])) {
        continue;
    }
    $grades = [];
    foreach ($data['academic_courses'] ?? [] as $c) {
        if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
            $grades[] = (float) $c->grades->course_total->pct;
        }
    }
    $row = new \stdClass();
    $row->userid = (int) $data['student']->userid;
    $row->name = $data['student']->name_en ?? '';
    $row->native_name = $data['student']->native_name ?? '';
    $row->course_count = count($grades);
    $row->avg_grade = !empty($grades)
        ? round(array_sum($grades) / count($grades), 1)
        : null;
    $row->min_grade = !empty($grades) ? round(min($grades), 1) : null;
    $row->max_grade = !empty($grades) ? round(max($grades), 1) : null;
    $rows[] = $row;
}

// Sort.
$sortmap = [
    'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
    'grade' => fn($a, $b) => ($a->avg_grade ?? -1) <=> ($b->avg_grade ?? -1),
    'courses' => fn($a, $b) => $a->course_count <=> $b->course_count,
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// Distribution buckets (10-point bands).
$buckets = [];
for ($i = 0; $i <= 90; $i += 10) {
    $label = "{$i}-" . ($i + 9);
    $buckets[$label] = 0;
}
$buckets['100'] = 0;
foreach ($rows as $r) {
    if ($r->avg_grade === null) {
        continue;
    }
    if ($r->avg_grade >= 100) {
        $buckets['100']++;
    } else {
        $base = (int) floor($r->avg_grade / 10) * 10;
        $buckets["{$base}-" . ($base + 9)]++;
    }
}

// Summary stats.
$withgrades = array_filter($rows, fn($r) => $r->avg_grade !== null);
$gradevals = array_map(fn($r) => $r->avg_grade, $withgrades);
$avggrade = count($gradevals) ? round(array_sum($gradevals) / count($gradevals), 1) : null;
$mediangrade = null;
if (count($gradevals) > 0) {
    $sortedvals = $gradevals;
    sort($sortedvals);
    $mid = (int) floor(count($sortedvals) / 2);
    $mediangrade = count($sortedvals) % 2 === 0
        ? round(($sortedvals[$mid - 1] + $sortedvals[$mid]) / 2, 1)
        : $sortedvals[$mid];
}
$below60 = count(array_filter($gradevals, fn($v) => $v < 60));
$above90 = count(array_filter($gradevals, fn($v) => $v >= 90));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('gd_heading', 'local_meetinghouse_transcript')
    . ': ' . format_string($cohort->name));

// Cohort selector.
if (count($cohorts) > 1) {
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => $PAGE->url->out_omit_querystring(),
        'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
    ]);
    $opts = [];
    foreach ($cohorts as $c) {
        $opts[$c->id] = format_string($c->name);
    }
    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('cohort', 'local_meetinghouse_transcript'),
        ['for' => 'cohortid', 'class' => 'form-label small mb-1']
    );
    echo html_writer::select(
        $opts,
        'cohortid',
        $cohortid,
        false,
        ['id' => 'cohortid', 'class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();
    echo html_writer::tag(
        'button',
        get_string('apply', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
    );
    echo html_writer::end_tag('form');
}

// Summary cards.
echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('gd_avg', 'local_meetinghouse_transcript'),
     'value' => $avggrade !== null ? $avggrade . '%' : '-',
     'color' => ($avggrade !== null && $avggrade < 60) ? 'text-danger' : ''],
    ['label' => get_string('gd_median', 'local_meetinghouse_transcript'),
     'value' => $mediangrade !== null ? $mediangrade . '%' : '-',
     'color' => ''],
    ['label' => get_string('gd_below_60', 'local_meetinghouse_transcript'),
     'value' => $below60,
     'color' => $below60 > 0 ? 'text-warning' : 'text-success'],
    ['label' => get_string('gd_above_90', 'local_meetinghouse_transcript'),
     'value' => $above90,
     'color' => 'text-success'],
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

// Histogram, drawn by Moodle's own chart API. Render only if we have data.
if (!empty($gradevals)) {
    $barcolors = [];
    foreach (array_keys($buckets) as $label) {
        $low = (int) $label;
        $barcolors[] = $low < 60 ? '#dc3545' : ($low < 90 ? '#ffc107' : '#198754');
    }
    $series = new \core\chart_series(
        get_string('students', 'local_meetinghouse_transcript'),
        array_values($buckets)
    );
    $series->set_colors($barcolors);
    $chart = new \core\chart_bar();
    $chart->set_labels(array_keys($buckets));
    $chart->add_series($series);
    $chart->set_legend_options(['display' => false]);
    $yaxis = $chart->get_yaxis(0, true);
    $yaxis->set_min(0);
    $yaxis->set_stepsize(1);

    echo html_writer::start_div('card mb-3');
    echo html_writer::start_div('card-body');
    echo html_writer::tag(
        'h6',
        get_string('gd_histogram', 'local_meetinghouse_transcript'),
        ['class' => 'card-title']
    );
    echo $OUTPUT->render($chart);
    echo html_writer::end_div() . html_writer::end_div();
}

// Per-student table.
$sortlink = function (string $key, string $label)
 use ($PAGE, $OUTPUT, $sort, $dir, $cohortid): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url($PAGE->url, [
        'cohortid' => $cohortid,
        'sort' => $key, 'dir' => $newdir,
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

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('gd_no_students', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('name', get_string('student', 'local_meetinghouse_transcript')),
    $sortlink('grade', get_string('gd_avg_grade', 'local_meetinghouse_transcript')),
    get_string('gd_min', 'local_meetinghouse_transcript'),
    get_string('gd_max', 'local_meetinghouse_transcript'),
    $sortlink('courses', get_string('gd_courses', 'local_meetinghouse_transcript')),
    '',
];

foreach ($rows as $r) {
    $namecell = html_writer::tag(
        'span',
        s($r->name),
        ['class' => 'fw-semibold']
    );
    if ($r->native_name) {
        $namecell .= html_writer::tag(
            'div',
            s($r->native_name),
            ['class' => 'small text-muted', 'dir' => 'auto']
        );
    }

    $avgcell = $r->avg_grade === null
        ? html_writer::tag('span', '-', ['class' => 'text-muted'])
        : html_writer::tag(
            'span',
            $r->avg_grade . '%',
            ['class' => $r->avg_grade < 60 ? 'text-danger fw-bold'
            : ($r->avg_grade >= 90 ? 'text-success fw-semibold' : '')]
        );

    $mincell = $r->min_grade === null ? '-' : $r->min_grade . '%';
    $maxcell = $r->max_grade === null ? '-' : $r->max_grade . '%';

    $viewurl = new moodle_url(
        '/local/meetinghouse_transcript/view.php',
        ['users' => $r->userid]
    );

    $table->data[] = [
        $namecell,
        $avgcell,
        $mincell,
        $maxcell,
        $r->course_count,
        html_writer::link(
            $viewurl,
            get_string('view_transcript', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-sm btn-outline-primary']
        ),
    ];
}

echo html_writer::table($table);
echo $OUTPUT->footer();
