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
 * Cohort dashboard: attendance, grade and CEFR charts for one cohort.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$cohortid = required_param('cohortid', PARAM_INT);
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $context);

// Tenant scoping.
$tc = \local_meetinghouse_transcript\tenant_context::current();
$tc->require_cohort_access($cohortid);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $cohortid]));
$PAGE->set_pagelayout('report');

$data = \local_meetinghouse_transcript\cohort_analytics::get_dashboard_data($cohortid);

$PAGE->set_title(format_string($data->cohort->name) . '  -  ' . get_string('dashboard', 'local_meetinghouse_transcript'));
$PAGE->set_heading(format_string($data->cohort->name));

echo $OUTPUT->header();

// Cohort selector bar, scoped to tenant.
$cohorts = $tc->get_visible_cohorts();
// Core's single_select reloads the page on change with its own script.
$cohortopts = [];
foreach ($cohorts as $c) {
    $cohortopts[$c->id] = format_string($c->name);
}
$cohortselect = new single_select(
    new moodle_url('/local/meetinghouse_transcript/dashboard.php'),
    'cohortid',
    $cohortopts,
    $cohortid,
    null,
    'cohort-select'
);
$cohortselect->set_label(get_string('cohort', 'local_meetinghouse_transcript'), ['class' => 'fw-bold']);
echo html_writer::div($OUTPUT->render($cohortselect), 'mb-4');

$s = $data->summary;

// Summary cards.
echo html_writer::start_div('row g-3 mb-4');
$rangetext = static function ($min, $max): string {
    return $min === null ? '' : get_string(
        'dash_range',
        'local_meetinghouse_transcript',
        (object) ['min' => $min, 'max' => $max]
    );
};
$cards = [
    [get_string('students', 'local_meetinghouse_transcript'), $s->total, 'primary', ''],
    [get_string('avg_attendance_label', 'local_meetinghouse_transcript'),
        $s->avg_attendance !== null ? $s->avg_attendance . '%' : '-',
        $s->avg_attendance < 80 ? 'danger' : 'success',
        $rangetext($s->min_attendance, $s->max_attendance)],
    [get_string('avg_grade_label', 'local_meetinghouse_transcript'),
        $s->avg_grade !== null ? $s->avg_grade . '%' : '-', 'info',
        $rangetext($s->min_grade, $s->max_grade)],
    [get_string('avg_behavior_label', 'local_meetinghouse_transcript'),
        $s->avg_behavior !== null ? $s->avg_behavior . '%' : '-',
        $s->avg_behavior < 90 ? 'warning' : 'success', ''],
    [get_string('outcomes_at_risk', 'local_meetinghouse_transcript'),
        count($data->at_risk), count($data->at_risk) > 0 ? 'danger' : 'success', ''],
];

// Core's chart API draws the three charts, so nothing loads from outside the site.
$countaxis = static function (\core\chart_base $chart): void {
    $yaxis = $chart->get_yaxis(0, true);
    $yaxis->set_min(0);
    $yaxis->set_stepsize(1);
};
foreach ($cards as [$label, $value, $variant, $subtitle]) {
    echo html_writer::start_div('col-md col-6');
    echo html_writer::start_div("card border-{$variant} h-100");
    echo html_writer::start_div('card-body p-3 text-center');
    echo html_writer::tag('div', $value, ['class' => "h2 mb-0 text-{$variant}"]);
    echo html_writer::tag('div', $label, ['class' => 'text-muted small']);
    if ($subtitle) {
        echo html_writer::tag('div', $subtitle, ['class' => 'text-muted small mt-1', 'style' => 'font-size:0.75rem']);
    }
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

// Charts row.
echo html_writer::start_div('row g-4 mb-4');

// Attendance trend chart.
echo html_writer::start_div('col-md-8');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('attendance_trend', 'local_meetinghouse_transcript'), ['class' => 'card-title']);
$trendrows = array_map(static fn($t) => (array) $t, array_values((array) $data->attendance_trend));
if (!empty($trendrows)) {
    $trendchart = new \core\chart_line();
    $trendchart->set_smooth(true);
    $trendseries = new \core\chart_series(
        get_string('dash_chart_attendance_pct', 'local_meetinghouse_transcript'),
        array_map(static fn($t) => (float) $t['attendance_pct'], $trendrows)
    );
    $trendseries->set_color('#0d6efd');
    $trendchart->add_series($trendseries);
    $trendchart->set_labels(array_map(static fn($t) => (string) $t['date_formatted'], $trendrows));
    $trendaxis = $trendchart->get_yaxis(0, true);
    $trendaxis->set_min(0);
    $trendaxis->set_max(100);
    echo $OUTPUT->render($trendchart);
}
echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();

// Grade distribution chart.
echo html_writer::start_div('col-md-4');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('grade_distribution', 'local_meetinghouse_transcript'), ['class' => 'card-title']);
$gradedist = (array) $data->grade_distribution;
$gradechart = new \core\chart_bar();
$gradeseries = new \core\chart_series(
    get_string('students', 'local_meetinghouse_transcript'),
    array_map('intval', array_values($gradedist))
);
$gradeseries->set_color('#198754');
$gradechart->add_series($gradeseries);
$gradechart->set_labels(array_map('strval', array_keys($gradedist)));
$countaxis($gradechart);
echo $OUTPUT->render($gradechart);
echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();

echo html_writer::end_div();

// CEFR distribution chart (initial placement only).
echo html_writer::start_div('row g-4 mb-4');
echo html_writer::start_div('col-md-6');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('initial_cefr_distribution', 'local_meetinghouse_transcript'), ['class' => 'card-title']);
$cefrdist = (array) $data->cefr_distribution;
$cefrlevels = array_values((array) ($cefrdist['levels'] ?? []));
$cefrinitial = (array) ($cefrdist['initial'] ?? []);
$cefrchart = new \core\chart_bar();
$cefrseries = new \core\chart_series(
    get_string('students', 'local_meetinghouse_transcript'),
    array_map(static fn($level) => (int) ($cefrinitial[$level] ?? 0), $cefrlevels)
);
$cefrseries->set_color('#6c757d');
$cefrchart->add_series($cefrseries);
$cefrchart->set_labels(array_map('strval', $cefrlevels));
$countaxis($cefrchart);
echo $OUTPUT->render($cefrchart);
echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();

// At-risk students.
echo html_writer::start_div('col-md-6');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('at_risk_students', 'local_meetinghouse_transcript'), ['class' => 'card-title']);

// Link to full warnings page.
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/warnings.php', ['cohortid' => $cohortid]),
    get_string('early_warnings', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm btn-outline-warning float-end']
);

if (empty($data->at_risk)) {
    echo html_writer::tag('p', get_string('no_at_risk', 'local_meetinghouse_transcript'), ['class' => 'text-success']);
} else {
    echo '<table class="table table-sm table-striped mb-0"><thead><tr>'
        . '<th>' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('att_short', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('grade_short', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('behavior_short', 'local_meetinghouse_transcript') . '</th>'
        . '<th>' . get_string('at_risk_flags', 'local_meetinghouse_transcript') . '</th></tr></thead><tbody>';
    foreach (array_slice($data->at_risk, 0, 10) as $risk) {
        $flags = array_map(fn($r) => get_string('risk_' . $r, 'local_meetinghouse_transcript'), $risk['reasons']);
        $riskprofileurl = (new moodle_url('/user/profile.php', ['id' => $risk['student']->userid]))->out(false);
        echo '<tr><td><a href="' . $riskprofileurl . '" class="text-decoration-none">' . s($risk['student']->name_en) . '</a></td>'
            . '<td class="text-center">' . ($risk['attendance'] ?? '-') . '%</td>'
            . '<td class="text-center">' . ($risk['avg_grade'] ?? '-') . '%</td>'
            . '<td class="text-center">' . ($risk['behavior'] ?? '-') . '%</td>'
            . '<td><small class="text-danger">' . implode(', ', $flags) . '</small></td></tr>';
    }
    echo '</tbody></table>';
}

echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
echo html_writer::end_div();

// Student roster table.
echo $OUTPUT->heading(get_string('student_roster', 'local_meetinghouse_transcript'), 4);

echo '<table class="table table-striped table-hover"><thead><tr>'
    . '<th>' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
    . '<th class="text-center">' . get_string('attendance_pct_short', 'local_meetinghouse_transcript') . '</th>'
    . '<th class="text-center">' . get_string('dash_grade_pct', 'local_meetinghouse_transcript') . '</th>'
    . '<th class="text-center">' . get_string('outcomes_behavior', 'local_meetinghouse_transcript') . '</th>'
    . '<th class="text-center">' . get_string('incidents', 'local_meetinghouse_transcript') . '</th>'
    . '<th class="text-center">' . get_string('initial_cefr', 'local_meetinghouse_transcript') . '</th>'
    . '<th></th>'
    . '</tr></thead><tbody>';

foreach ($data->student_table as $row) {
    $attclass = ($row['attendance_pct'] !== null && $row['attendance_pct'] < 80) ? ' text-danger fw-bold' : '';
    $gradeclass = ($row['avg_grade'] !== null && $row['avg_grade'] < 60) ? ' text-danger fw-bold' : '';

    $profileurl = (new moodle_url('/user/profile.php', ['id' => $row['userid']]))->out(false);
    echo '<tr>'
        . '<td><a href="' . $profileurl . '" class="text-decoration-none">' . s($row['name']) . '</a>'
        . (!empty($row['native_name']) ? '<br><small class="text-muted" dir="auto">' . s($row['native_name']) . '</small>' : '')
        . '</td>'
        . '<td class="text-center' . $attclass . '">' . ($row['attendance_pct'] ?? '-') . '</td>'
        . '<td class="text-center' . $gradeclass . '">' . ($row['avg_grade'] ?? '-') . '</td>'
        . '<td class="text-center">' . ($row['behavior_score'] ?? '-') . '</td>'
        . '<td class="text-center">' . $row['behavior_incidents'] . '</td>'
        . '<td class="text-center">' . s($row['initial_cefr']) . '</td>'
        . '<td><a href="' . (new moodle_url('/local/meetinghouse_transcript/view.php', ['users' => $row['userid']]))->out(false)
        . '" class="btn btn-sm btn-outline-primary">'
        . get_string('dash_transcript_button', 'local_meetinghouse_transcript') . '</a></td>'
        . '</tr>';
}
echo '</tbody></table>';

echo $OUTPUT->footer();
