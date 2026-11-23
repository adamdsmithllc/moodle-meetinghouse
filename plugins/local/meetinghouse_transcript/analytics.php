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
 * Institutional analytics page.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\institutional_analytics;
use local_meetinghouse_transcript\school_scope;
require_login();

$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $context);

$fromyear = optional_param('from', (int) date('Y') - 2, PARAM_INT);
$toyear = optional_param('to', (int) date('Y'), PARAM_INT);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/analytics.php', ['from' => $fromyear, 'to' => $toyear]));
$PAGE->set_title(get_string('institutional_analytics', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('institutional_analytics', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('report');

if (school_scope::is_scoped()) {
    if (school_scope::is_empty()) {
        echo $OUTPUT->header();
        echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
        echo $OUTPUT->footer();
        exit;
    }
    // The institutional_analytics class rolls up the whole site. A school member
    // gets the same page built from their school's cohorts: the cohort
    // table and KPIs through the engine's per-cohort methods, the two
    // yearly series counted here over their students only.
    $data = new stdClass();
    $data->from_year = $fromyear;
    $data->to_year = $toyear;
    $cohorts = school_scope::cohorts();
    $data->total_cohorts = count($cohorts);
    $data->cohort_comparison = institutional_analytics::compute_cohort_comparison($cohorts);
    $data->kpis = institutional_analytics::compute_kpis($data->cohort_comparison);
    [$usersql, $userparams] = school_scope::user_in_sql('a.userid', 'ay');
    [$memsql, $memparams] = school_scope::cohort_in_sql('cm.cohortid', 'am');
    [$isssql, $issparams] = school_scope::user_in_sql('i.studentid', 'ai');
    $data->yearly_enrollment = [];
    for ($y = $fromyear; $y <= $toyear; $y++) {
        $start = mktime(0, 0, 0, 1, 1, $y);
        $end = mktime(0, 0, 0, 1, 1, $y + 1);
        $studentcount = 0;
        if (class_exists('\mod_mhattendance\api')) {
            $studentcount = $DB->count_records_sql(
                "SELECT COUNT(DISTINCT a.userid) FROM {mhattendance_records} a
                  WHERE a.sessdate >= :start AND a.sessdate < :end AND {$usersql}",
                ['start' => $start, 'end' => $end] + $userparams
            );
        }
        $cohortcount = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT cm.userid) FROM {cohort_members} cm
              WHERE cm.timeadded >= :start AND cm.timeadded < :end AND {$memsql}",
            ['start' => $start, 'end' => $end] + $memparams
        );
        $data->yearly_enrollment[] = ['year' => $y, 'active_students' => max($studentcount, $cohortcount),
            'cohort_members' => $cohortcount];
    }
    $data->transcripts_issued = [];
    for ($y = $fromyear; $y <= $toyear; $y++) {
        for ($q = 1; $q <= 4; $q++) {
            $startmonth = (($q - 1) * 3) + 1;
            $start = mktime(0, 0, 0, $startmonth, 1, $y);
            $end = mktime(0, 0, 0, $startmonth + 3, 1, $y);
            $count = $DB->count_records_sql(
                "SELECT COUNT(*) FROM {local_meetinghouse_transcript_issues} i
                  WHERE i.timecreated >= :start AND i.timecreated < :end AND {$isssql}",
                ['start' => $start, 'end' => $end] + $issparams
            );
            $data->transcripts_issued[] = [
                'label' => get_string(
                    'quarter_label',
                    'local_meetinghouse_transcript',
                    (object) ['quarter' => $q, 'year' => $y]
                ),
                'count' => (int) $count,
                'year' => $y, 'quarter' => $q];
        }
    }
} else {
    $data = institutional_analytics::get_analytics($fromyear, $toyear);
}

echo $OUTPUT->header();

// Year selector.
echo html_writer::start_tag('form', [
    'method' => 'get', 'class' => 'd-flex gap-2 align-items-end mb-4',
]);
echo html_writer::start_div('');
echo html_writer::tag('label', get_string('from_year', 'local_meetinghouse_transcript'), ['class' => 'form-label small']);
echo html_writer::empty_tag('input', [
    'type' => 'number', 'name' => 'from', 'value' => $fromyear,
    'class' => 'form-control form-control-sm', 'style' => 'width:100px',
]);
echo html_writer::end_div();
echo html_writer::start_div('');
echo html_writer::tag('label', get_string('to_year', 'local_meetinghouse_transcript'), ['class' => 'form-label small']);
echo html_writer::empty_tag('input', [
    'type' => 'number', 'name' => 'to', 'value' => $toyear,
    'class' => 'form-control form-control-sm', 'style' => 'width:100px',
]);
echo html_writer::end_div();
echo html_writer::tag('button', get_string('update', 'local_meetinghouse_transcript'), [
    'type' => 'submit', 'class' => 'btn btn-sm btn-primary',
]);
echo html_writer::end_tag('form');

$kpis = $data->kpis;

// Core's chart API draws both charts, so nothing loads from outside the site.
$barchart = static function (array $labels, array $values, string $serieslabel, string $color): \core\chart_bar {
    $chart = new \core\chart_bar();
    $series = new \core\chart_series($serieslabel, $values);
    $series->set_color($color);
    $chart->add_series($series);
    $chart->set_labels($labels);
    $yaxis = $chart->get_yaxis(0, true);
    $yaxis->set_min(0);
    $yaxis->set_stepsize(1);
    return $chart;
};
$enrollmentrows = array_map(static fn($e) => (array) $e, array_values((array) $data->yearly_enrollment));
$transcriptrows = array_map(static fn($t) => (array) $t, array_values((array) $data->transcripts_issued));

// KPI cards.
echo html_writer::start_div('row g-3 mb-4');
$cards = [
    ['kpi_students_served', $kpis->total_students_served, 'primary'],
    ['kpi_cohorts', $kpis->total_cohorts, 'info'],
    ['kpi_avg_attendance', $kpis->overall_avg_attendance !== null ? $kpis->overall_avg_attendance . '%' : '-', 'success'],
    ['kpi_avg_grade', $kpis->overall_avg_grade !== null ? $kpis->overall_avg_grade . '%' : '-', 'info'],
];
foreach ($cards as [$langkey, $value, $variant]) {
    echo html_writer::start_div('col-md col-6');
    echo html_writer::start_div("card border-{$variant} h-100");
    echo html_writer::start_div('card-body p-3 text-center');
    echo html_writer::tag('div', $value, ['class' => "h2 mb-0 text-{$variant}"]);
    echo html_writer::tag('div', get_string($langkey, 'local_meetinghouse_transcript'), ['class' => 'text-muted small']);
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

// Charts row.
echo html_writer::start_div('row g-4 mb-4');

// Enrollment by year.
echo html_writer::start_div('col-md-6');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('enrollment_by_year', 'local_meetinghouse_transcript'), ['class' => 'card-title']);
echo $OUTPUT->render($barchart(
    array_map(static fn($e) => (string) $e['year'], $enrollmentrows),
    array_map(static fn($e) => (int) $e['active_students'], $enrollmentrows),
    get_string('analytics_series_active_students', 'local_meetinghouse_transcript'),
    '#0d6efd'
));
echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();

// Transcripts issued by quarter.
echo html_writer::start_div('col-md-6');
echo html_writer::start_div('card');
echo html_writer::start_div('card-body');
echo html_writer::tag('h6', get_string('transcripts_by_quarter', 'local_meetinghouse_transcript'), ['class' => 'card-title']);
echo $OUTPUT->render($barchart(
    array_map(static fn($t) => (string) $t['label'], $transcriptrows),
    array_map(static fn($t) => (int) $t['count'], $transcriptrows),
    get_string('analytics_series_transcripts_issued', 'local_meetinghouse_transcript'),
    '#198754'
));
echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();

echo html_writer::end_div();

// Cohort comparison table.
echo $OUTPUT->heading(get_string('cohort_comparison', 'local_meetinghouse_transcript'), 4);

if (empty($data->cohort_comparison)) {
    echo $OUTPUT->notification(get_string('no_cohort_data', 'local_meetinghouse_transcript'), 'info');
} else {
    echo '<table class="table table-striped table-hover"><thead><tr>'
        . '<th>' . get_string('cohort', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('students', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('avg_attendance_label', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('avg_grade_label', 'local_meetinghouse_transcript') . '</th>'
        . '<th class="text-center">' . get_string('avg_behavior_label', 'local_meetinghouse_transcript') . '</th>'
        . '<th></th>'
        . '</tr></thead><tbody>';

    foreach ($data->cohort_comparison as $row) {
        echo '<tr>'
            . '<td>' . s($row->cohort_name) . '</td>'
            . '<td class="text-center">' . $row->student_count . '</td>'
            . '<td class="text-center">' . ($row->avg_attendance ?? '-') . '%</td>'
            . '<td class="text-center">' . ($row->avg_grade ?? '-') . '%</td>'
            . '<td class="text-center">' . ($row->avg_behavior ?? '-') . '%</td>'
            . '<td><a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $row->cohort_id]
            ))->out(false)
            . '" class="btn btn-sm btn-outline-primary">' . get_string('dashboard', 'local_meetinghouse_transcript') . '</a></td>'
            . '</tr>';
    }
    echo '</tbody></table>';
}

// CEFR progression matrix removed - current CEFR readings are
// inaccurate. See local_meetinghouse_transcript v1.3.19.
echo $OUTPUT->footer();
