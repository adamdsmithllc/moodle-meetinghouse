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
 * Coordinator: review pending schemes and release/un-release them.
 *
 * Lists schemes by state (draft / released / all). Per-scheme action
 * buttons defer to the engine, which validates weights before allowing
 * a release.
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
require_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext);

$action       = optional_param('action', '', PARAM_ALPHA);
$confirm      = optional_param('confirm', 0, PARAM_BOOL);
$statusfilter = optional_param('state', 'draft', PARAM_ALPHA);

$baseurl = new moodle_url(
    '/local/meetinghouse_transcript/release_grades.php',
    ['state' => $statusfilter]
);

$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('es_rg_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('es_rg_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

if ($action !== '' && confirm_sesskey()) {
    $sid = required_param('id', PARAM_INT);
    // A scheme belongs to the school of its cohort; another school's
    // scheme id is refused before release or unrelease touches it.
    $target = exam_scheme_engine::get_scheme($sid);
    if (!$target || !school_scope::can_see_cohort((int) $target->cohortid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_scheme', 'local_meetinghouse_transcript'));
    }
    // Releasing and unreleasing are asked once on a confirm page before they run.
    if (!$confirm && in_array($action, ['release', 'unrelease'], true)) {
        if ($action === 'release') {
            $blanks = exam_scheme_engine::count_blank_cells($sid);
            $question = get_string('es_confirm_release', 'local_meetinghouse_transcript')
                . ($blanks ? ' ' . get_string('es_confirm_release_blanks', 'local_meetinghouse_transcript', $blanks) : '');
        } else {
            $question = get_string('es_confirm_unrelease', 'local_meetinghouse_transcript');
        }
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            $question,
            new moodle_url($baseurl, ['action' => $action, 'id' => $sid, 'confirm' => 1, 'sesskey' => sesskey()]),
            $baseurl
        );
        echo $OUTPUT->footer();
        exit;
    }
    try {
        if ($action === 'release') {
            exam_scheme_engine::release_scheme($sid);
            $blanks = exam_scheme_engine::count_blank_cells($sid);
            redirect(
                $baseurl,
                $blanks
                    ? get_string('es_msg_released_blanks', 'local_meetinghouse_transcript', $blanks)
                    : get_string('es_msg_released', 'local_meetinghouse_transcript'),
                null,
                $blanks ? \core\output\notification::NOTIFY_WARNING
                : \core\output\notification::NOTIFY_SUCCESS
            );
        } else if ($action === 'unrelease') {
            $reason = optional_param('reason', '', PARAM_TEXT);
            exam_scheme_engine::unrelease_scheme($sid, $reason);
            redirect(
                $baseurl,
                get_string('es_msg_unreleased', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
    } catch (moodle_exception $e) {
        redirect(
            $baseurl,
            s($e->getMessage()),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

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
    $url = new moodle_url('/local/meetinghouse_transcript/release_grades.php', ['state' => $key]);
    echo '<li class="nav-item"><a class="nav-link' . $active . '" href="'
        . $url->out(false) . '">' . s($label) . '</a></li>';
}
echo '</ul>';

// The engine lists every scheme on the site; keep the viewer's school.
$schemes = array_values(array_filter(
    exam_scheme_engine::list_schemes(
        in_array($statusfilter, ['draft', 'released'], true) ? $statusfilter : ''
    ),
    fn($s) => school_scope::can_see_cohort((int) $s->cohortid)
));

if (empty($schemes)) {
    echo '<p class="text-muted">'
        . get_string('es_rg_none', 'local_meetinghouse_transcript') . '</p>';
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
    // View grades (read-only-ish enter page).
    $entryurl = new moodle_url(
        '/local/meetinghouse_transcript/enter_grades.php',
        ['schemeid' => $s->id]
    );
    echo html_writer::link(
        $entryurl,
        get_string('es_rg_view_entries', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-secondary me-1']
    );

    if ($s->state === 'draft') {
        echo local_meetinghouse_transcript_render_release_button(
            (int) $s->id,
            'release',
            get_string('es_action_release', 'local_meetinghouse_transcript'),
            'btn-success btn-sm'
        );
    } else {
        echo local_meetinghouse_transcript_render_release_button(
            (int) $s->id,
            'unrelease',
            get_string('es_action_unrelease', 'local_meetinghouse_transcript'),
            'btn-warning btn-sm'
        );
    }
    echo '</td>';
    echo '</tr>';
}
echo '</tbody></table>';

echo $OUTPUT->footer();


/**
 * A one-button form that asks to release or unrelease a scheme; the page
 * shows its confirm step before anything changes.
 *
 * @param int $sid scheme id
 * @param string $action release or unrelease
 * @param string $label button text
 * @param string $btnclass button classes
 * @return string
 */
function local_meetinghouse_transcript_render_release_button(
    int $sid,
    string $action,
    string $label,
    string $btnclass
): string {
    $url = new moodle_url('/local/meetinghouse_transcript/release_grades.php');
    $html = '<form method="post" action="' . $url->out(false) . '" '
        . 'style="display:inline">';
    $html .= '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    $html .= '<input type="hidden" name="action" value="' . s($action) . '">';
    $html .= '<input type="hidden" name="id" value="' . $sid . '">';
    $html .= '<button type="submit" class="btn ' . s($btnclass) . '">'
        . s($label) . '</button>';
    $html .= '</form>';
    return $html;
}
