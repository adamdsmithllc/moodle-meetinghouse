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
 * Student "My exam grades" page.
 *
 * Shows every released scheme that covers a cohort/group the logged-in
 * user belongs to, with their scores and the running weighted total.
 * Draft schemes are NOT shown - that's the whole point of the
 * draft/released split.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_integrity;
use local_meetinghouse_transcript\exam_scheme_engine;

require_login();
$syscontext = context_system::instance();

$baseurl = new moodle_url('/local/meetinghouse_transcript/my_grades.php');
$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('es_my_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('es_my_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

global $DB, $USER;

echo $OUTPUT->header();
echo '<p>' . html_writer::link(
    \local_meetinghouse_transcript\rating_scales::reading_url(),
    get_string('rscales_howmarked', 'local_meetinghouse_transcript')
) . '</p>';

// Find every released scheme the user is a member of. The user must
// be in the cohort AND in at least one of the scheme's linked groups
// (the new multi-group model). Schemes with no groups linked don't
// match anyone and won't be shown to anyone.
$schemes = $DB->get_records_sql(
    "SELECT DISTINCT s.id, s.cohortid, s.state, s.releasedat,
            c.name AS cohort_name
       FROM {local_meetinghouse_transcript_exam_schemes} s
       JOIN {cohort} c ON c.id = s.cohortid
       JOIN {cohort_members} cm ON cm.cohortid = s.cohortid AND cm.userid = :uid1
       JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
       JOIN {groups_members} gm ON gm.groupid = sg.groupid AND gm.userid = :uid2
      WHERE s.state = 'released'
   ORDER BY c.name ASC, s.id ASC",
    ['uid1' => $USER->id, 'uid2' => $USER->id]
);

if (empty($schemes)) {
    echo '<p class="text-muted">'
        . get_string('es_my_none', 'local_meetinghouse_transcript') . '</p>';
    echo $OUTPUT->footer();
    exit;
}

foreach ($schemes as $s) {
    local_meetinghouse_transcript_render_scheme_card($s);
}

echo $OUTPUT->footer();


// Render.

/**
 * Prints one exam scheme card with the current user's grades.
 *
 * @param stdClass $s Exam scheme record with cohort name
 * @return void
 */
function local_meetinghouse_transcript_render_scheme_card(stdClass $s): void {
    global $DB, $USER, $OUTPUT;

    $exams = exam_scheme_engine::get_exams((int) $s->id);
    if (empty($exams)) {
        return;
    }

    // Pull only this user's grades.
    $usergrades = $DB->get_records(
        'local_meetinghouse_transcript_exam_grades',
        ['userid' => $USER->id],
        '',
        'examid, score, locked, timegraded, flagged, flagnote'
    );
    $byexam = [];
    foreach ($usergrades as $g) {
        $byexam[(int) $g->examid] = $g;
    }

    // Show every group that covers this user in this scheme (could
    // be more than one, e.g. P+Q schemes for someone in both).
    $allnames = exam_scheme_engine::get_scheme_group_names((int) $s->id);
    $heading = format_string($s->cohort_name);
    if (!empty($allnames)) {
        $heading .= ' &middot; ' . implode(', ', $allnames);
    }

    echo '<div class="card mb-3" style="max-width:900px"><div class="card-body">';
    echo '<h4 class="card-title">' . $heading . '</h4>';
    if ($s->releasedat) {
        echo '<p class="small text-muted mb-3">'
            . get_string(
                'es_my_released_on',
                'local_meetinghouse_transcript',
                userdate((int) $s->releasedat, get_string('strftimedaydate'))
            )
            . '</p>';
    }

    echo '<table class="table table-sm">';
    echo '<thead><tr>';
    echo '<th>' . get_string('es_col_name', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-center">'
        . get_string('es_col_level', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-center">'
        . get_string('es_col_weight', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-center">'
        . get_string('es_my_col_score', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-center">'
        . get_string('es_my_col_pct', 'local_meetinghouse_transcript') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($exams as $e) {
        $g = $byexam[(int) $e->id] ?? null;
        echo '<tr>';
        echo '<td>' . s($e->name) . '</td>';
        echo '<td class="text-center">'
            . ($e->level ? '<span class="badge text-bg-light">'
                . s($e->level) . '</span>' : '-') . '</td>';
        echo '<td class="text-center text-muted">'
            . round((float) $e->weight, 1) . '%</td>';
        if ($g) {
            $pct = ((float) $e->maxscore > 0)
                ? round((exam_scheme_engine::counted($g) / (float) $e->maxscore) * 100, 1)
                : null;
            echo '<td class="text-center">' . exam_integrity::score_html($g)
                . ' <span class="small text-muted">/ '
                . round((float) $e->maxscore, 2) . '</span>';
            // The student reads why, in the words the staff recorded.
            if ((int) $g->flagged === 1) {
                echo '<div class="small mt-1">' . get_string('es_int_student', 'local_meetinghouse_transcript') . '</div>'
                    . '<div class="small text-prewrap">' . s((string) $g->flagnote) . '</div>';
            }
            echo '</td>';
            echo '<td class="text-center">'
                . ($pct !== null ? $pct . '%' : '-') . '</td>';
        } else {
            echo '<td class="text-center text-muted">-</td>';
            echo '<td class="text-center text-muted">-</td>';
        }
        echo '</tr>';
    }

    // Running total row.
    $total = exam_scheme_engine::compute_total((int) $s->id, (int) $USER->id);
    echo '<tr class="table-active fw-bold"><td colspan="4" class="text-end">'
        . get_string('es_my_running_total', 'local_meetinghouse_transcript') . '</td>';
    echo '<td class="text-center">'
        . ($total !== null ? round($total, 2) . '%'
            : '<span class="text-muted">-</span>')
        . '</td></tr>';

    echo '</tbody></table>';
    echo '</div></div>';
}
