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
 * Cohort report - all courses, groups, scores, and attendance.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$cohortid = required_param('cohortid', PARAM_INT);
$format   = optional_param('format', '', PARAM_ALPHA);   // Set to csv for export.
$expand   = optional_param('expand', 0, PARAM_BOOL);
$context  = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $context);
// Set before the report data is built: the analytics format names through the page's context.
$PAGE->set_context($context);

// Tenant scoping.
$tc = \local_meetinghouse_transcript\tenant_context::current();
$tc->require_cohort_access($cohortid);

// Generate report data.
$data = \local_meetinghouse_transcript\cohort_analytics::get_cohort_report_data($cohortid);

// CSV export.
if ($format === 'csv') {
    $csv = \local_meetinghouse_transcript\cohort_analytics::export_cohort_report_csv($data);
    $filename = clean_filename($data->cohort->name . '_report_' . date('Ymd')) . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF"; // BOM for Excel.
    echo $csv;
    exit;
}

// Page setup.
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/cohort_report.php', ['cohortid' => $cohortid]));
$PAGE->set_pagelayout('report');
$PAGE->set_title(format_string($data->cohort->name) . ' - ' . get_string('cohort_report', 'local_meetinghouse_transcript'));
$PAGE->set_heading(format_string($data->cohort->name));

echo $OUTPUT->header();

// Cohort selector bar.
$cohorts = $tc->get_visible_cohorts();
echo html_writer::start_div('d-flex align-items-center gap-3 mb-4 flex-wrap');
// Core's single_select reloads the page on change with its own script.
$cohortopts = [];
foreach ($cohorts as $c) {
    $cohortopts[$c->id] = format_string($c->name);
}
$cohortselect = new single_select(
    new moodle_url('/local/meetinghouse_transcript/cohort_report.php'),
    'cohortid',
    $cohortopts,
    $cohortid,
    null,
    'cohort-select'
);
$cohortselect->set_label(get_string('cohort', 'local_meetinghouse_transcript'), ['class' => 'fw-bold']);
echo $OUTPUT->render($cohortselect);

// Export buttons.
echo html_writer::start_div('ms-auto d-flex gap-2');
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/cohort_report.php', ['cohortid' => $cohortid, 'format' => 'csv']),
    $OUTPUT->pix_icon('i/export', '') . ' ' . get_string('export_csv', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $cohortid]),
    $OUTPUT->pix_icon('i/dashboard', '') . ' ' . get_string('dashboard', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm btn-outline-primary']
);
echo html_writer::end_div();
echo html_writer::end_div();

// Summary cards.
$s = $data->summary;
echo html_writer::start_div('row g-3 mb-4');
$cards = [
    [get_string('total_students', 'local_meetinghouse_transcript'), $s->total, 'primary'],
    [get_string('courses_count', 'local_meetinghouse_transcript'), count($data->courses), 'info'],
    [get_string('avg_attendance_label', 'local_meetinghouse_transcript'),
        $s->avg_attendance !== null ? $s->avg_attendance . '%' : '-',
        ($s->avg_attendance !== null && $s->avg_attendance < 80) ? 'danger' : 'success'],
    [get_string('avg_grade_label', 'local_meetinghouse_transcript'),
        $s->avg_grade !== null ? $s->avg_grade . '%' : '-', 'info'],
];
foreach ($cards as [$label, $value, $variant]) {
    echo html_writer::start_div('col-md-3 col-6');
    echo html_writer::start_div("card border-{$variant} h-100");
    echo html_writer::start_div('card-body p-3 text-center');
    echo html_writer::tag('div', $value, ['class' => "h2 mb-0 text-{$variant}"]);
    echo html_writer::tag('div', $label, ['class' => 'text-muted small']);
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

// Courses and groups.
if (empty($data->courses)) {
    echo $OUTPUT->notification(get_string('no_courses_found', 'local_meetinghouse_transcript'), 'info');
} else {
    // Expand/collapse all control. Each group is a details element, which
    // the browser opens and closes itself; these two links reload the page
    // with every group open or closed, so the page carries no script.
    echo html_writer::start_div('mb-3 d-flex gap-2');
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/cohort_report.php', ['cohortid' => $cohortid, 'expand' => 1]),
        get_string('expand_all', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-secondary']
    );
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/cohort_report.php', ['cohortid' => $cohortid]),
        get_string('collapse_all', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-secondary']
    );
    echo html_writer::end_div();

    foreach ($data->courses as $ci => $course) {
        // Course type badge.
        $typebadge = [
            'hub' => 'bg-success',
            'academic' => 'bg-primary',
            'placement' => 'bg-warning text-dark',
        ];
        $badgeclass = $typebadge[$course['type']] ?? 'bg-secondary';

        echo html_writer::start_div('card mb-4');

        // Course header.
        echo html_writer::start_div('card-header d-flex align-items-center gap-2 py-2');
        echo html_writer::tag('span', s($course['type_label']), [
            'class' => "badge {$badgeclass}",
            'style' => 'font-size:0.7rem',
        ]);
        echo html_writer::tag('strong', format_string($course['fullname']));
        if ($course['shortname'] && $course['shortname'] !== $course['fullname']) {
            echo html_writer::tag(
                'span',
                '(' . format_string($course['shortname']) . ')',
                ['class' => 'text-muted small']
            );
        }
        echo html_writer::tag(
            'span',
            $course['enrolled_count'] . ' ' . get_string('enrolled', 'local_meetinghouse_transcript'),
            ['class' => 'ms-auto text-muted small']
        );
        echo html_writer::end_div();

        echo html_writer::start_div('card-body p-0');

        foreach ($course['groups'] as $gi => $group) {
            // Group header: the summary of a details element, so a click
            // opens and closes the student table with no script.
            $groupid = "cr-group-{$ci}-{$gi}";

            echo html_writer::start_tag('details', $expand ? ['open' => 'open'] : []);
            echo html_writer::start_tag('summary', ['class' => 'cr-group-header px-3 py-2',
                'style' => 'cursor:pointer;background:rgba(0,0,0,0.02);border-bottom:1px solid rgba(0,0,0,0.08)']);
            echo html_writer::start_span(
                'd-inline-flex align-items-center',
                ['style' => 'width:calc(100% - 1.5rem)']
            );

            echo html_writer::tag('strong', format_string($group['name']), ['class' => 'small']);
            echo html_writer::tag(
                'span',
                get_string('cr_group_student_count', 'local_meetinghouse_transcript', (int) $group['member_count']),
                ['class' => 'badge text-bg-secondary ms-2']
            );

            // Group-level KPIs.
            echo html_writer::start_span('ms-auto d-flex gap-3', ['style' => 'font-size:0.75rem']);
            if ($group['avg_attendance'] !== null) {
                $attclass = $group['avg_attendance'] < 80 ? 'text-danger fw-bold' : 'text-muted';
                echo html_writer::tag(
                    'span',
                    get_string('att_short', 'local_meetinghouse_transcript') . ': ' . $group['avg_attendance'] . '%',
                    ['class' => $attclass]
                );
            }
            if ($group['avg_grade'] !== null) {
                $gradeclass = $group['avg_grade'] < 60 ? 'text-danger fw-bold' : 'text-muted';
                echo html_writer::tag(
                    'span',
                    get_string('grade_short', 'local_meetinghouse_transcript') . ': ' . $group['avg_grade'] . '%',
                    ['class' => $gradeclass]
                );
            }
            echo html_writer::end_span();

            echo html_writer::end_span();
            echo html_writer::end_tag('summary'); // Closes the group header.

            // Group student table - collapsed by default.
            echo '<div id="' . $groupid . '" class="cr-collapse">';
            echo '<table class="table table-sm table-striped mb-0">';
            echo '<thead><tr>'
                . '<th class="ps-3">' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('att_short', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('grade_short', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('behavior_short', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('incidents_short', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('initial_cefr', 'local_meetinghouse_transcript') . '</th>'
                . '<th></th>'
                . '</tr></thead><tbody>';

            foreach ($group['students'] as $student) {
                $attclass = ($student['attendance_pct'] !== null && $student['attendance_pct'] < 80)
                    ? ' text-danger fw-bold' : '';
                $gradeclass = ($student['avg_grade'] !== null && $student['avg_grade'] < 60)
                    ? ' text-danger fw-bold' : '';

                echo '<tr>'
                    . '<td class="ps-3">' . s($student['name'])
                    . (!empty($student['native_name'])
                        ? '<br><small class="text-muted" dir="auto">' . s($student['native_name']) . '</small>'
                        : '')
                    . '</td>'
                    . '<td class="text-center' . $attclass . '">'
                    . ($student['attendance_pct'] !== null ? $student['attendance_pct'] . '%' : '-') . '</td>'
                    . '<td class="text-center' . $gradeclass . '">'
                    . ($student['avg_grade'] !== null ? $student['avg_grade'] . '%' : '-') . '</td>'
                    . '<td class="text-center">'
                    . ($student['behavior_score'] !== null ? $student['behavior_score'] . '%' : '-') . '</td>'
                    . '<td class="text-center">' . $student['behavior_incidents'] . '</td>'
                    . '<td class="text-center">' . s($student['initial_cefr']) . '</td>'
                    . '<td><a href="'
                    . (new moodle_url('/local/meetinghouse_transcript/view.php', ['users' => $student['userid']]))->out(false)
                    . '" class="btn btn-sm btn-outline-primary py-0 px-1" style="font-size:0.7rem">'
                    . get_string('transcript', 'local_meetinghouse_transcript') . '</a></td>'
                    . '</tr>';
            }

            echo '</tbody></table>';
            echo '</div>'; // Closes collapse.
            echo html_writer::end_tag('details');
        }

        echo html_writer::end_div(); // Closes card-body.
        echo html_writer::end_div(); // Closes card.
    }
}

echo $OUTPUT->footer();
