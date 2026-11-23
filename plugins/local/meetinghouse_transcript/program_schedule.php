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
 * Program schedule of one cohort.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;
require_login();

$cohortid = required_param('cohortid', PARAM_INT);

// A student keeps the schedule of a cohort they belong to; anyone else
// is bounded by their school, so another school's id reads as missing.
if (
    !$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $USER->id])
        && !school_scope::can_see_cohort($cohortid)
) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/program_schedule.php', ['cohortid' => $cohortid]));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');

$cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);
$schedule = $DB->get_record('local_meetinghouse_transcript_schedules', ['cohortid' => $cohortid]);

$pagetitle = get_string('psched_title', 'local_meetinghouse_transcript', format_string($cohort->name));
$PAGE->set_title($pagetitle);
$PAGE->set_heading($pagetitle);

if (!$schedule) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('psched_none_for_cohort', 'local_meetinghouse_transcript'), 'info');
    if (has_capability('local/meetinghouse_transcript:manage', context_system::instance())) {
        echo html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/program_schedule_upload.php'),
            get_string('psched_upload_button', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-primary']
        );
    }
    echo $OUTPUT->footer();
    die();
}

$data = json_decode($schedule->scheduledata, true);
$tracks = $data['tracks'] ?? [];
$weeks = $data['weeks'] ?? [];

// Determine current week based on today's date.
$today = time();
$currentweekidx = -1;
foreach ($weeks as $idx => $week) {
    // The 'sunday' key holds the date of the teaching week's first day (the key
    // predates the teaching week setting); the week runs seven days from it.
    if (empty($week['sunday'])) {
        continue;
    }
    $sundayts = strtotime($week['sunday']);
    $weekendts = $sundayts + 6 * 86400;
    if ($today >= $sundayts && $today <= $weekendts) {
        $currentweekidx = $idx;
        break;
    }
}

// Determine which track to show for students.
$showallracks = has_capability('local/meetinghouse_transcript:viewall', context_system::instance(), null, false)
    || has_capability('local/meetinghouse_transcript:manage', context_system::instance(), null, false)
    || has_capability('local/meetinghouse_transcript:generate', context_system::instance(), null, false);

// Tracks are whatever the uploaded schedule names them; nothing ties a
// track to a student's level, so every viewer sees every track.
$studenttrack = null;
if (!$showallracks) {
    $showallracks = true;
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();

// Print button.
echo '<div class="d-flex justify-content-between align-items-center mb-3 d-print-none">';
echo '<div>';
if (has_capability('local/meetinghouse_transcript:manage', context_system::instance())) {
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/program_schedule_upload.php'),
        get_string('psched_manage', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-secondary']
    );
}
echo '</div>';
echo '<button type="button" data-mh-print="1" class="btn btn-sm btn-outline-primary">'
    . get_string('psched_print', 'local_meetinghouse_transcript') . '</button>';
echo '</div>';

// Legend.
echo '<div class="mb-2 small">';
echo '<span class="badge bg-warning text-dark">'
    . get_string('psched_legend_current', 'local_meetinghouse_transcript') . '</span> ';
echo '<span class="badge bg-info text-dark">' . get_string('psched_legend_exam', 'local_meetinghouse_transcript') . '</span> ';
echo '<span class="badge bg-secondary">' . get_string('psched_legend_break', 'local_meetinghouse_transcript') . '</span>';
echo '</div>';

// Schedule table.
echo '<div class="table-responsive">';
echo '<table class="table table-bordered table-sm" style="font-size:0.75rem">';

// Header row 1: track names spanning 5 columns each.
echo '<thead>';
echo '<tr class="table-dark">';
echo '<th style="min-width:60px">' . get_string('psched_col_notes', 'local_meetinghouse_transcript') . '</th>';
$shortdays = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
echo '<th style="min-width:75px">'
    . get_string($shortdays[\local_meetinghouse_core\teaching_week::first_day()], 'calendar') . '</th>';
echo '<th style="min-width:75px">'
    . get_string($shortdays[\local_meetinghouse_core\teaching_week::last_day()], 'calendar') . '</th>';
echo '<th style="min-width:30px">' . get_string('psched_col_wk', 'local_meetinghouse_transcript') . '</th>';
foreach ($tracks as $tname) {
    echo '<th colspan="5" class="text-center">' . s($tname) . '</th>';
}
echo '</tr>';

// Header row 2: sub-columns per track.
echo '<tr class="table-light">';
echo '<th></th><th></th><th></th><th></th>';
$trackcols = '<th>' . get_string('psched_col_content', 'local_meetinghouse_transcript') . '</th>'
    . '<th>' . get_string('psched_col_lv', 'local_meetinghouse_transcript') . '</th>'
    . '<th>' . get_string('psched_col_ex', 'local_meetinghouse_transcript') . '</th>'
    . '<th>' . get_string('psched_col_type', 'local_meetinghouse_transcript') . '</th><th>%</th>';
foreach ($tracks as $tname) {
    echo $trackcols;
}
echo '</tr>';
echo '</thead>';

echo '<tbody>';
foreach ($weeks as $idx => $week) {
    $iscurrent = ($idx === $currentweekidx);
    $isbreak = (empty($week['week']) && $week['week'] !== '0' && !empty($week['notes']));
    $hasexam = false;

    // Check if any track has an exam this week.
    foreach ($week['tracks'] as $t) {
        if (
            !empty($t['exam']) || stripos($t['content'] ?? '', 'IELTS') !== false
            || stripos($t['content'] ?? '', 'Review') !== false
        ) {
            $hasexam = true;
            break;
        }
    }

    $rowclass = '';
    if ($iscurrent) {
        $rowclass = ' class="table-warning"';
    } else if ($isbreak) {
        $rowclass = ' class="table-secondary"';
    } else if ($hasexam) {
        $rowclass = ' style="background-color:#d1ecf1"';
    }

    echo '<tr' . $rowclass . '>';
    echo '<td class="fw-bold">' . s($week['notes']) . '</td>';
    echo '<td>' . s($week['sunday']) . '</td>';
    echo '<td>' . s($week['thursday']) . '</td>';
    echo '<td class="text-center fw-bold">' . s($week['week']) . '</td>';

    foreach ($week['tracks'] as $tidx => $t) {
        $book = s($t['book']);
        $level = s($t['level']);
        $exam = s($t['exam']);
        $content = s($t['content']);
        $pct = s($t['percent']);

        // Highlight exam cells.
        $cellstyle = '';
        if (!empty($exam) || !empty($pct)) {
            $cellstyle = ' style="background-color:#fff3cd"';
        }

        echo '<td>' . $book . '</td>';
        echo '<td class="text-center">' . $level . '</td>';
        echo '<td class="text-center"' . $cellstyle . '>' . $exam . '</td>';
        echo '<td' . $cellstyle . '>' . $content . '</td>';
        echo '<td class="text-center"' . $cellstyle . '>' . $pct . '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div>';

// Print styles.
echo '<style>
@media print {
    .d-print-none, #page-header, #page-footer, .navbar, .drawer, .block, nav, .secondary-navigation {
        display: none !important;
    }
    .table { font-size: 8pt !important; }
    @page { size: landscape; margin: 1cm; }
}
</style>';

echo $OUTPUT->footer();
