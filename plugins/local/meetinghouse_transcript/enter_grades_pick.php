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
 * Admin: pick a scheme to enter grades for.
 *
 * Teachers don't need this page - they reach enter_grades.php directly
 * via a per-scheme link surfaced on their teacher dashboard. This page
 * exists for coordinators, managers, and the program director who want
 * to enter or correct grades for an arbitrary scheme without having to
 * navigate through the teacher view.
 *
 * Lists every scheme alphabetically by cohort name. Filterable by
 * state (draft / released / all). Each row links to
 * enter_grades.php?schemeid=N where the existing grid handles the
 * entry, locking, and per-cell unlock flow.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

// Admin-tier gate. Either capability is enough; teachers without these
// reach enter_grades.php directly via their dashboard.
if (
    !has_capability('local/meetinghouse_transcript:viewall', $syscontext)
        && !has_capability('local/meetinghouse_transcript:manageexamschemes', $syscontext)
) {
    throw new \required_capability_exception(
        $syscontext,
        'local/meetinghouse_transcript:viewall',
        'nopermissions',
        ''
    );
}

$statusfilter = optional_param('state', 'draft', PARAM_ALPHA);
if (!in_array($statusfilter, ['draft', 'released', 'all'], true)) {
    $statusfilter = 'draft';
}

$baseurl = new moodle_url(
    '/local/meetinghouse_transcript/enter_grades_pick.php',
    ['state' => $statusfilter]
);

$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('es_egp_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('es_egp_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

echo $OUTPUT->header();

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// State filter tabs.
$tabs = [
    'draft'    => get_string('es_state_draft', 'local_meetinghouse_transcript'),
    'released' => get_string('es_state_released', 'local_meetinghouse_transcript'),
    'all'      => get_string('all'),
];
echo '<ul class="nav nav-pills mb-3">';
foreach ($tabs as $key => $label) {
    $active = ($statusfilter === $key) ? ' active' : '';
    $url = new moodle_url(
        '/local/meetinghouse_transcript/enter_grades_pick.php',
        ['state' => $key]
    );
    echo '<li class="nav-item"><a class="nav-link' . $active . '" href="'
        . $url->out(false) . '">' . s($label) . '</a></li>';
}
echo '</ul>';

// The engine lists every scheme on the site; a scheme belongs to the
// school of its cohort.
$schemes = array_values(array_filter(
    exam_scheme_engine::list_schemes($statusfilter === 'all' ? '' : $statusfilter),
    fn($s) => school_scope::can_see_cohort((int) $s->cohortid)
));

if (empty($schemes)) {
    echo '<p class="text-muted">'
        . get_string('es_egp_none', 'local_meetinghouse_transcript') . '</p>';
    echo $OUTPUT->footer();
    exit;
}

global $DB;

echo '<table class="table" style="max-width:1200px"><thead><tr>';
echo '<th>' . get_string('cohort', 'cohort') . '</th>';
echo '<th>' . get_string('group') . '</th>';
echo '<th>' . get_string('es_col_exams', 'local_meetinghouse_transcript') . '</th>';
echo '<th>' . get_string('es_col_weight_total', 'local_meetinghouse_transcript') . '</th>';
echo '<th>' . get_string('es_rg_col_grades_entered', 'local_meetinghouse_transcript') . '</th>';
echo '<th>' . get_string('status') . '</th>';
echo '<th>' . get_string('es_col_actions', 'local_meetinghouse_transcript') . '</th>';
echo '</tr></thead><tbody>';

foreach ($schemes as $s) {
    $sumw = exam_scheme_engine::sum_weights((int) $s->id);
    $weightclass = (abs($sumw - 100.0) < exam_scheme_engine::WEIGHT_TOLERANCE)
        ? 'text-success' : 'text-warning fw-bold';

    $statebadge = $s->state === 'released'
        ? '<span class="badge text-bg-success">'
            . get_string('es_state_released', 'local_meetinghouse_transcript') . '</span>'
        : '<span class="badge text-bg-secondary">'
            . get_string('es_state_draft', 'local_meetinghouse_transcript') . '</span>';

    $pop = exam_scheme_engine::get_population($s);
    $popsize = count($pop);
    $entered = $DB->count_records_sql(
        "SELECT COUNT(DISTINCT eg.userid)
           FROM {local_meetinghouse_transcript_exam_grades} eg
           JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
          WHERE e.schemeid = ?",
        [$s->id]
    );

    // A scheme with no exams cannot accept grade entry; show a
    // disabled button so the admin understands why instead of
    // clicking through to an empty grid.
    $hasexams = ((int) $s->exam_count) > 0;

    echo '<tr>';
    echo '<td>' . s(format_string($s->cohort_name)) . '</td>';
    echo '<td>' . ($s->group_label !== ''
        ? s($s->group_label)
        : '<span class="text-muted">' . get_string(
            'es_no_groups_assigned',
            'local_meetinghouse_transcript'
        ) . '</span>') . '</td>';
    echo '<td>' . (int) $s->exam_count . '</td>';
    echo '<td class="' . $weightclass . '">' . round($sumw, 2) . '%</td>';
    echo '<td>' . (int) $entered . ' / ' . (int) $popsize . '</td>';
    echo '<td>' . $statebadge . '</td>';
    echo '<td>';
    if ($hasexams) {
        $entryurl = new moodle_url(
            '/local/meetinghouse_transcript/enter_grades.php',
            ['schemeid' => $s->id]
        );
        echo html_writer::link(
            $entryurl,
            get_string('es_action_enter_grades', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-sm btn-primary']
        );
    } else {
        echo '<button type="button" class="btn btn-sm btn-secondary" '
            . 'disabled title="'
            . s(get_string('es_egp_no_exams_tip', 'local_meetinghouse_transcript'))
            . '">'
            . s(get_string('es_action_enter_grades', 'local_meetinghouse_transcript'))
            . '</button>';
    }
    echo '</td>';
    echo '</tr>';
}
echo '</tbody></table>';

echo $OUTPUT->footer();
