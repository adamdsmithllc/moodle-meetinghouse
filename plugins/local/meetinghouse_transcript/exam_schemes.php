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
 * Exam scheme manager. Admin-only structural editor.
 *
 * Two modes:
 *   - List view (no schemeid)        : directory of all schemes.
 *   - Detail view (?id=N)            : edit exams + weights for one scheme,
 *                                      release/un-release, delete.
 *
 * Actions are POSTed to the same URL with action=*, then the page
 * redirects back to itself so a refresh doesn't re-submit.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\exam_scheme_engine;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:manageexamschemes', $syscontext);

$schemeid = optional_param('id', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHAEXT);

$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_schemes.php');
$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examschemes', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examschemes', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// POST actions.
if ($action !== '' && confirm_sesskey()) {
    try {
        switch ($action) {
            case 'create_scheme':
                $cohortid = required_param('cohortid', PARAM_INT);
                $groupids = optional_param_array('groupids', [], PARAM_INT);
                local_meetinghouse_transcript_exam_schemes_require_cohort($cohortid);
                local_meetinghouse_transcript_exam_schemes_require_groups($cohortid, $groupids, 0);
                $newid = exam_scheme_engine::create_scheme($cohortid, $groupids);
                redirect(
                    new moodle_url($baseurl, ['id' => $newid]),
                    get_string('es_msg_scheme_created', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'update_groups':
                $sid = required_param('id', PARAM_INT);
                $groupids = optional_param_array('groupids', [], PARAM_INT);
                local_meetinghouse_transcript_exam_schemes_require_groups(
                    local_meetinghouse_transcript_exam_schemes_require_scheme($sid),
                    $groupids,
                    $sid
                );
                $hidden = exam_scheme_engine::set_scheme_groups($sid, $groupids);
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    $hidden
                        ? get_string('es_msg_groups_updated_hidden', 'local_meetinghouse_transcript', $hidden)
                        : get_string('es_msg_groups_updated', 'local_meetinghouse_transcript'),
                    null,
                    $hidden ? \core\output\notification::NOTIFY_WARNING
                    : \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'delete_scheme':
                $sid = required_param('id', PARAM_INT);
                local_meetinghouse_transcript_exam_schemes_require_scheme($sid);
                exam_scheme_engine::delete_scheme($sid);
                redirect(
                    $baseurl,
                    get_string('es_msg_scheme_deleted', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'add_exam':
                $sid    = required_param('id', PARAM_INT);
                $name   = required_param('name', PARAM_TEXT);
                $level  = optional_param('level', '', PARAM_ALPHANUMEXT);
                $weight = required_param('weight', PARAM_FLOAT);
                $maxscore = required_param('maxscore', PARAM_FLOAT);
                local_meetinghouse_transcript_exam_schemes_require_scheme($sid);
                exam_scheme_engine::add_exam(
                    $sid,
                    $name,
                    ($level !== '' ? $level : null),
                    $weight,
                    $maxscore
                );
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    get_string('es_msg_exam_added', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'update_exam':
                $sid     = required_param('id', PARAM_INT);
                $examid  = required_param('examid', PARAM_INT);
                $name    = required_param('name', PARAM_TEXT);
                $level   = optional_param('level', '', PARAM_ALPHANUMEXT);
                $weight  = required_param('weight', PARAM_FLOAT);
                $maxscore = required_param('maxscore', PARAM_FLOAT);
                local_meetinghouse_transcript_exam_schemes_require_exam($examid, $sid);
                $rescaled = exam_scheme_engine::update_exam(
                    $examid,
                    $name,
                    ($level !== '' ? $level : null),
                    $weight,
                    $maxscore
                );
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    $rescaled
                        ? get_string('es_msg_exam_rescaled', 'local_meetinghouse_transcript', $rescaled)
                        : get_string('es_msg_exam_updated', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'delete_exam':
                $sid    = required_param('id', PARAM_INT);
                $examid = required_param('examid', PARAM_INT);
                local_meetinghouse_transcript_exam_schemes_require_exam($examid, $sid);
                exam_scheme_engine::delete_exam($examid);
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    get_string('es_msg_exam_deleted', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'release':
                $sid = required_param('id', PARAM_INT);
                local_meetinghouse_transcript_exam_schemes_require_scheme($sid);
                exam_scheme_engine::release_scheme($sid);
                $blanks = exam_scheme_engine::count_blank_cells($sid);
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    $blanks
                        ? get_string('es_msg_released_blanks', 'local_meetinghouse_transcript', $blanks)
                        : get_string('es_msg_released', 'local_meetinghouse_transcript'),
                    null,
                    $blanks ? \core\output\notification::NOTIFY_WARNING
                    : \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'unrelease':
                $sid    = required_param('id', PARAM_INT);
                $reason = optional_param('reason', '', PARAM_TEXT);
                local_meetinghouse_transcript_exam_schemes_require_scheme($sid);
                exam_scheme_engine::unrelease_scheme($sid, $reason);
                redirect(
                    new moodle_url($baseurl, ['id' => $sid]),
                    get_string('es_msg_unreleased', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
                break;
        }
    } catch (moodle_exception $e) {
        // Fall through to render with the error.
        $erroronpage = s($e->getMessage());
    }
}

// Render.
echo $OUTPUT->header();

if (!empty($erroronpage)) {
    echo $OUTPUT->notification($erroronpage, 'error');
}

if ($schemeid > 0) {
    local_meetinghouse_transcript_exam_schemes_render_detail($schemeid, $baseurl);
} else {
    local_meetinghouse_transcript_exam_schemes_render_directory($baseurl);
}

echo $OUTPUT->footer();


// Renderers.

/**
 * The question asked before a scheme is released, with the count of blank
 * grade cells when there are any.
 *
 * @param int $schemeid
 * @return string
 */
function local_meetinghouse_transcript_release_confirm(int $schemeid): string {
    $confirm = get_string('es_confirm_release', 'local_meetinghouse_transcript');
    $blanks = exam_scheme_engine::count_blank_cells($schemeid);
    return $blanks ? $confirm . ' ' . get_string('es_confirm_release_blanks', 'local_meetinghouse_transcript', $blanks)
        : $confirm;
}

/**
 * Top-level directory: list all schemes plus a "create new" form.
 *
 * @param moodle_url $baseurl
 */
function local_meetinghouse_transcript_exam_schemes_render_directory(moodle_url $baseurl): void {
    global $DB, $OUTPUT;

    echo $OUTPUT->heading(get_string('examschemes', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag(
        'p',
        get_string('es_directory_blurb', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );

    $own = local_meetinghouse_transcript_exam_schemes_cohortids();
    if (!$own && !is_siteadmin()) {
        echo $OUTPUT->notification(exam_schedule_engine::no_cohorts_message(), 'info');
        return;
    }

    // Existing schemes table.
    $schemes = array_filter(
        exam_scheme_engine::list_schemes(),
        static fn($s) => in_array((int)$s->cohortid, $own, true)
    );

    echo '<table class="table table-sm" style="max-width:1100px"><thead><tr>';
    echo '<th>' . get_string('cohort', 'cohort') . '</th>';
    echo '<th>' . get_string('group') . '</th>';
    echo '<th>' . get_string('es_col_exams', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('es_col_weight_total', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('status') . '</th>';
    echo '<th>' . get_string('es_col_actions', 'local_meetinghouse_transcript') . '</th>';
    echo '</tr></thead><tbody>';

    if (empty($schemes)) {
        echo '<tr><td colspan="6" class="text-muted text-center p-4">'
            . get_string('es_no_schemes_yet', 'local_meetinghouse_transcript') . '</td></tr>';
    } else {
        foreach ($schemes as $s) {
            $sumw = exam_scheme_engine::sum_weights((int) $s->id);
            $weightclass = (abs($sumw - 100.0) < exam_scheme_engine::WEIGHT_TOLERANCE)
                ? 'text-success' : 'text-warning fw-bold';

            $statebadge = $s->state === 'released'
                ? '<span class="badge text-bg-success">'
                    . get_string('es_state_released', 'local_meetinghouse_transcript') . '</span>'
                : '<span class="badge text-bg-secondary">'
                    . get_string('es_state_draft', 'local_meetinghouse_transcript') . '</span>';

            $editurl = new moodle_url($baseurl, ['id' => $s->id]);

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
            echo '<td>' . $statebadge . '</td>';
            echo '<td>';
            echo html_writer::link(
                $editurl,
                get_string('edit'),
                ['class' => 'btn btn-sm btn-outline-primary']
            );
            echo '</td>';
            echo '</tr>';
        }
    }
    echo '</tbody></table>';

    // Create new.
    echo $OUTPUT->heading(get_string('es_create_scheme', 'local_meetinghouse_transcript'), 4);

    $cohorts = array_filter(
        $DB->get_records('cohort', ['visible' => 1], 'name ASC'),
        static fn($c) => in_array((int)$c->id, $own, true)
    );

    // Two-step create flow.
    // Step 1 (GET): pick cohort. Submitting reloads the page with
    // ?cohortid=N and renders Step 2 inline.
    // Step 2 (POST): tick group checkboxes, click Create.
    // Plain HTML, no inline JS - so it works on any browser/proxy.
    $previewcohort = optional_param('cohortid', 0, PARAM_INT);

    if ($previewcohort === 0) {
        // Step 1.
        echo '<form method="get" action="' . $baseurl->out(false)
            . '" class="card p-3" style="max-width:700px">';
        echo '<div class="mb-3">';
        echo '<label class="form-label fw-bold">'
            . get_string('cohort', 'cohort') . '</label>';
        echo '<select name="cohortid" class="form-select" required>';
        echo '<option value="">'
            . get_string('es_choose_cohort', 'local_meetinghouse_transcript') . '</option>';
        foreach ($cohorts as $c) {
            echo '<option value="' . (int) $c->id . '">'
                . s(format_string($c->name)) . '</option>';
        }
        echo '</select>';
        echo '</div>';
        echo '<button type="submit" class="btn btn-primary">'
            . get_string('continue') . '</button>';
        echo '</form>';
        return;
    }

    // Step 2 - populate group checkboxes for the chosen cohort.
    if (!in_array($previewcohort, $own, true)) {
        echo $OUTPUT->notification(get_string('es_err_notyours', 'local_meetinghouse_transcript'), 'error');
        return;
    }
    $cohortrec = $DB->get_record('cohort', ['id' => $previewcohort]);
    $groups = local_meetinghouse_transcript_groups_for_cohort($previewcohort);

    echo '<form method="post" action="' . $baseurl->out(false)
        . '" class="card p-3" style="max-width:700px">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="create_scheme">';
    echo '<input type="hidden" name="cohortid" value="' . $previewcohort . '">';

    // Header strip showing chosen cohort + change link.
    echo '<div class="d-flex justify-content-between align-items-center mb-3">';
    echo '<div><span class="text-muted small">'
        . get_string('cohort', 'cohort') . ': </span>'
        . '<strong>' . s(format_string($cohortrec ? $cohortrec->name
            : '#' . $previewcohort)) . '</strong></div>';
    echo html_writer::link(
        $baseurl,
        get_string('es_change_cohort', 'local_meetinghouse_transcript'),
        ['class' => 'small text-decoration-none']
    );
    echo '</div>';

    // Group picker.
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">'
        . get_string('es_label_groups', 'local_meetinghouse_transcript') . '</label>';

    if (empty($groups)) {
        echo '<div class="alert alert-warning small mb-0">'
            . get_string('es_no_eligible_groups', 'local_meetinghouse_transcript')
            . '</div>';
    } else {
        $bycourse = [];
        foreach ($groups as $g) {
            $bycourse[$g->course_shortname][] = $g;
        }
        ksort($bycourse);
        echo '<div class="border rounded p-2" '
            . 'style="max-height:300px;overflow-y:auto">';
        foreach ($bycourse as $coursename => $glist) {
            echo '<div class="small text-uppercase text-muted fw-bold mt-2 mb-1">'
                . s(format_string($coursename)) . '</div>';
            foreach ($glist as $g) {
                echo '<div class="form-check">';
                echo '<input class="form-check-input" type="checkbox" '
                    . 'name="groupids[]" '
                    . 'value="' . (int) $g->id . '" '
                    . 'id="es-g-' . (int) $g->id . '">';
                echo '<label class="form-check-label" for="es-g-'
                    . (int) $g->id . '">'
                    . s(format_string($g->name)) . '</label>';
                echo '</div>';
            }
        }
        echo '</div>';
        echo '<small class="text-muted">'
            . get_string('es_choose_groups', 'local_meetinghouse_transcript') . '</small>';
    }
    echo '</div>';

    echo '<button type="submit" class="btn btn-primary"'
        . (empty($groups) ? ' disabled' : '') . '>'
        . get_string('es_create_scheme', 'local_meetinghouse_transcript') . '</button>';
    echo '</form>';
}

/**
 * Detail view: edit one scheme.
 *
 * @param int $schemeid
 * @param moodle_url $baseurl
 */
function local_meetinghouse_transcript_exam_schemes_render_detail(int $schemeid, moodle_url $baseurl): void {
    global $DB, $OUTPUT;

    $scheme = exam_scheme_engine::get_scheme($schemeid);
    if (
        $scheme && !is_siteadmin()
            && !in_array((int)$scheme->cohortid, local_meetinghouse_transcript_exam_schemes_cohortids(), true)
    ) {
        $scheme = null;
    }
    if (!$scheme) {
        echo $OUTPUT->notification(
            get_string('es_err_scheme_not_found', 'local_meetinghouse_transcript'),
            'error'
        );
        echo html_writer::link(
            $baseurl,
            get_string('es_back_to_list', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-secondary']
        );
        return;
    }

    $cohort = $DB->get_record('cohort', ['id' => $scheme->cohortid]);
    $groupnames = exam_scheme_engine::get_scheme_group_names($schemeid);

    $cohortlabel = $cohort ? format_string($cohort->name)
        : get_string('es_cohort_deleted', 'local_meetinghouse_transcript', (int) $scheme->cohortid);
    $grouplabel = !empty($groupnames)
        ? implode(', ', $groupnames)
        : get_string('es_no_groups_assigned', 'local_meetinghouse_transcript');

    $isreleased = $scheme->state === 'released';
    $statebadge = $isreleased
        ? '<span class="badge text-bg-success">'
            . get_string('es_state_released', 'local_meetinghouse_transcript') . '</span>'
        : '<span class="badge text-bg-secondary">'
            . get_string('es_state_draft', 'local_meetinghouse_transcript') . '</span>';

    // Header.
    echo html_writer::link(
        $baseurl,
        '&laquo; ' . get_string('es_back_to_list', 'local_meetinghouse_transcript'),
        ['class' => 'small text-muted']
    );
    echo '<h3 class="mt-2">' . s($cohortlabel) . ' &middot; '
        . s($grouplabel) . ' ' . $statebadge . '</h3>';

    // Quick actions.
    echo '<div class="mb-3 d-flex gap-2 flex-wrap">';

    // Enter grades shortcut.
    echo html_writer::link(
        new moodle_url(
            '/local/meetinghouse_transcript/enter_grades.php',
            ['schemeid' => $schemeid]
        ),
        get_string('es_action_enter_grades', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-primary btn-sm']
    );

    // Release / un-release.
    if (!$isreleased) {
        echo local_meetinghouse_transcript_exam_schemes_render_post_button(
            $baseurl,
            'release',
            $schemeid,
            get_string('es_action_release', 'local_meetinghouse_transcript'),
            'btn-success btn-sm',
            local_meetinghouse_transcript_release_confirm($schemeid)
        );
    } else {
        echo local_meetinghouse_transcript_exam_schemes_render_post_button(
            $baseurl,
            'unrelease',
            $schemeid,
            get_string('es_action_unrelease', 'local_meetinghouse_transcript'),
            'btn-warning btn-sm',
            get_string('es_confirm_unrelease', 'local_meetinghouse_transcript')
        );
    }

    // Delete (only if draft).
    if (!$isreleased) {
        echo local_meetinghouse_transcript_exam_schemes_render_post_button(
            $baseurl,
            'delete_scheme',
            $schemeid,
            get_string('delete'),
            'btn-outline-danger btn-sm',
            get_string('es_confirm_delete_scheme', 'local_meetinghouse_transcript')
        );
    }

    echo '</div>';

    // Released-state notice.
    if ($isreleased) {
        echo $OUTPUT->notification(
            get_string('es_released_locked_notice', 'local_meetinghouse_transcript'),
            'info'
        );
    }

    // Groups section.
    echo $OUTPUT->heading(get_string('es_groups_label', 'local_meetinghouse_transcript'), 4);
    if ($isreleased) {
        echo '<p class="small text-muted">'
            . s($grouplabel) . '</p>';
    } else {
        local_meetinghouse_transcript_exam_schemes_render_groups_editor($schemeid, (int) $scheme->cohortid, $baseurl);
    }

    // Exams table.
    $exams = exam_scheme_engine::get_exams($schemeid);
    $sumw  = exam_scheme_engine::sum_weights($schemeid);
    $valid = abs($sumw - 100.0) < exam_scheme_engine::WEIGHT_TOLERANCE;

    echo $OUTPUT->heading(get_string('es_section_exams', 'local_meetinghouse_transcript'), 4);

    // Weight total banner.
    echo '<div class="alert ' . ($valid ? 'alert-success' : 'alert-warning')
        . ' d-flex justify-content-between align-items-center"'
        . ' style="max-width:1100px">';
    echo '<span><strong>'
        . get_string('es_total_weight', 'local_meetinghouse_transcript')
        . ':</strong> ' . round($sumw, 3) . '%</span>';
    echo '<span>';
    if ($valid) {
        echo '<i class="fa fa-check-circle"></i> '
            . get_string('es_weights_ok', 'local_meetinghouse_transcript');
    } else {
        echo '<i class="fa fa-exclamation-triangle"></i> '
            . get_string(
                'es_weights_must_total_100',
                'local_meetinghouse_transcript',
                round(100 - $sumw, 3)
            );
    }
    echo '</span>';
    echo '</div>';

    // Exams.
    echo '<table class="table table-sm" style="max-width:1100px"><thead><tr>';
    echo '<th>' . get_string('es_col_name', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('es_col_level', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('es_col_weight', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('es_col_maxscore', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('es_col_actions', 'local_meetinghouse_transcript') . '</th>';
    echo '</tr></thead><tbody>';

    if (empty($exams)) {
        echo '<tr><td colspan="5" class="text-muted text-center p-3">'
            . get_string('es_no_exams_yet', 'local_meetinghouse_transcript') . '</td></tr>';
    } else {
        foreach ($exams as $e) {
            local_meetinghouse_transcript_exam_schemes_render_exam_row($e, $schemeid, $isreleased, $baseurl);
        }
    }
    echo '</tbody></table>';

    // Add-exam form (hidden when released).
    if (!$isreleased) {
        echo $OUTPUT->heading(get_string('es_add_exam', 'local_meetinghouse_transcript'), 5);
        local_meetinghouse_transcript_exam_schemes_render_add_exam_form($schemeid, $baseurl, 100 - $sumw);
    }
}

/**
 * One row in the exams table - renders read mode by default; edit mode
 * if ?edit=examid is in the URL.
 *
 * @param stdClass $e exam row
 * @param int $schemeid
 * @param bool $locked true once the scheme is released
 * @param moodle_url $baseurl
 */
function local_meetinghouse_transcript_exam_schemes_render_exam_row(
    stdClass $e,
    int $schemeid,
    bool $locked,
    moodle_url $baseurl
): void {
    $editid = optional_param('edit', 0, PARAM_INT);
    $iseditmode = ((int) $e->id === $editid) && !$locked;

    if ($iseditmode) {
        $url = new moodle_url($baseurl, ['id' => $schemeid]);
        echo '<tr><td colspan="5">';
        echo '<form method="post" action="' . $url->out(false)
            . '" class="d-flex gap-2 align-items-end flex-wrap">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="update_exam">';
        echo '<input type="hidden" name="id" value="' . $schemeid . '">';
        echo '<input type="hidden" name="examid" value="' . (int) $e->id . '">';

        echo '<div><label class="form-label small">'
            . get_string('es_col_name', 'local_meetinghouse_transcript') . '</label>'
            . '<input type="text" name="name" class="form-control form-control-sm" '
            . 'value="' . s($e->name) . '" required maxlength="255" '
            . 'style="min-width:280px"></div>';

        echo '<div><label class="form-label small">'
            . get_string('es_col_level', 'local_meetinghouse_transcript') . '</label>'
            . local_meetinghouse_transcript_exam_schemes_render_level_select((string) ($e->level ?? '')) . '</div>';

        echo '<div><label class="form-label small">'
            . get_string('es_col_weight', 'local_meetinghouse_transcript') . '</label>'
            . '<input type="number" name="weight" class="form-control form-control-sm" '
            . 'value="' . round((float) $e->weight, 3) . '" '
            . 'step="0.001" min="0" max="100" required '
            . 'style="width:90px"></div>';

        echo '<div><label class="form-label small">'
            . get_string('es_col_maxscore', 'local_meetinghouse_transcript') . '</label>'
            . '<input type="number" name="maxscore" class="form-control form-control-sm" '
            . 'value="' . round((float) $e->maxscore, 2) . '" '
            . 'step="0.01" min="0.01" required '
            . 'style="width:90px"></div>';

        echo '<div class="d-flex gap-1">';
        echo '<button type="submit" class="btn btn-sm btn-primary">'
            . get_string('save') . '</button>';
        echo html_writer::link(
            new moodle_url($baseurl, ['id' => $schemeid]),
            get_string('cancel'),
            ['class' => 'btn btn-sm btn-secondary']
        );
        echo '</div>';

        echo '</form>';
        echo '</td></tr>';
        return;
    }

    // Read mode.
    echo '<tr>';
    echo '<td>' . s($e->name) . '</td>';
    echo '<td>' . ($e->level ? '<span class="badge text-bg-light">'
        . s($e->level) . '</span>' : '<span class="text-muted">-</span>') . '</td>';
    echo '<td>' . round((float) $e->weight, 3) . '%</td>';
    echo '<td>' . round((float) $e->maxscore, 2) . '</td>';
    echo '<td>';
    if (!$locked) {
        echo html_writer::link(
            new moodle_url($baseurl, ['id' => $schemeid, 'edit' => $e->id]),
            get_string('edit'),
            ['class' => 'btn btn-sm btn-outline-primary me-1']
        );
        echo local_meetinghouse_transcript_exam_schemes_render_post_button(
            $baseurl,
            'delete_exam',
            $schemeid,
            get_string('delete'),
            'btn-sm btn-outline-danger',
            get_string('es_confirm_delete_exam', 'local_meetinghouse_transcript'),
            ['examid' => (int) $e->id]
        );
    } else {
        echo '<span class="text-muted small">'
            . get_string('es_locked', 'local_meetinghouse_transcript') . '</span>';
    }
    echo '</td>';
    echo '</tr>';
}

/**
 * Add-exam form below the exams table. Pre-fills weight with the
 * remaining-to-100 figure as a UX hint.
 *
 * @param int $schemeid
 * @param moodle_url $baseurl
 * @param float $remainingweight
 */
function local_meetinghouse_transcript_exam_schemes_render_add_exam_form(
    int $schemeid,
    moodle_url $baseurl,
    float $remainingweight
): void {
    $url = new moodle_url($baseurl, ['id' => $schemeid]);
    $defaultweight = max(0, round($remainingweight, 3));

    echo '<form method="post" action="' . $url->out(false)
        . '" class="card p-3" style="max-width:1100px">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="add_exam">';
    echo '<input type="hidden" name="id" value="' . $schemeid . '">';

    echo '<div class="d-flex gap-2 align-items-end flex-wrap">';

    echo '<div style="flex:1;min-width:280px"><label class="form-label small">'
        . get_string('es_col_name', 'local_meetinghouse_transcript') . '</label>'
        . '<input type="text" name="name" class="form-control form-control-sm" '
        . 'placeholder="' . s(get_string(
            'es_exam_name_hint',
            'local_meetinghouse_transcript'
        )) . '" required maxlength="255"></div>';

    echo '<div><label class="form-label small">'
        . get_string('es_col_level', 'local_meetinghouse_transcript') . '</label>'
        . local_meetinghouse_transcript_exam_schemes_render_level_select('') . '</div>';

    echo '<div><label class="form-label small">'
        . get_string('es_col_weight', 'local_meetinghouse_transcript') . '</label>'
        . '<input type="number" name="weight" class="form-control form-control-sm" '
        . 'value="' . $defaultweight . '" step="0.001" min="0" max="100" required '
        . 'style="width:90px"></div>';

    echo '<div><label class="form-label small">'
        . get_string('es_col_maxscore', 'local_meetinghouse_transcript') . '</label>'
        . '<input type="number" name="maxscore" class="form-control form-control-sm" '
        . 'value="100" step="0.01" min="0.01" required '
        . 'style="width:90px"></div>';

    echo '<div><button type="submit" class="btn btn-sm btn-primary">'
        . get_string('es_add_exam', 'local_meetinghouse_transcript') . '</button></div>';

    echo '</div>';
    echo '</form>';
}

/**
 * Level dropdown - the CEFR levels plus IELTS, with an empty default. An
 * exam saved with a label outside that list keeps it as an extra option so
 * editing the exam does not drop it.
 *
 * @param string $current the exam's saved level, empty for none
 * @return string HTML
 */
function local_meetinghouse_transcript_exam_schemes_render_level_select(string $current): string {
    $html = '<select name="level" class="form-select form-select-sm" '
        . 'style="width:100px">';
    $html .= '<option value="">-</option>';
    $levels = exam_scheme_engine::LEVELS;
    if ($current !== '' && !in_array($current, $levels, true)) {
        $levels[] = $current;
    }
    foreach ($levels as $lvl) {
        $sel = ($current === $lvl) ? ' selected' : '';
        $html .= '<option value="' . s($lvl) . '"' . $sel . '>'
            . s($lvl) . '</option>';
    }
    $html .= '</select>';
    return $html;
}

/**
 * Render a tiny single-button form for destructive POST actions. Core's
 * confirmation modal (core/utility, loaded on every page) asks before the
 * button submits, so the form carries no inline script.
 *
 * @param moodle_url $baseurl
 * @param string $action posted action name
 * @param int $schemeid
 * @param string $label button text
 * @param string $btnclass Bootstrap button classes
 * @param string $confirmmsg question shown before submitting
 * @param array $extraparams further hidden fields, name => value
 * @return string HTML
 */
function local_meetinghouse_transcript_exam_schemes_render_post_button(
    moodle_url $baseurl,
    string $action,
    int $schemeid,
    string $label,
    string $btnclass,
    string $confirmmsg,
    array $extraparams = []
): string {
    $url = new moodle_url($baseurl, ['id' => $schemeid]);
    $html = '<form method="post" action="' . $url->out(false)
        . '" style="display:inline">';
    $html .= '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    $html .= '<input type="hidden" name="action" value="' . s($action) . '">';
    $html .= '<input type="hidden" name="id" value="' . $schemeid . '">';
    foreach ($extraparams as $k => $v) {
        $html .= '<input type="hidden" name="' . s($k) . '" value="' . s((string) $v) . '">';
    }
    // The modal prints its content as HTML, so the question is escaped
    // once for the modal and once more by html_writer for the attribute.
    $html .= html_writer::tag('button', s($label), [
        'type' => 'submit',
        'class' => 'btn ' . $btnclass,
        'data-modal' => 'confirmation',
        'data-modal-title-str' => json_encode(['confirm', 'core']),
        'data-modal-content' => s($confirmmsg),
        'data-modal-yes-button-str' => json_encode(['yes', 'core']),
    ]);
    $html .= '</form>';
    return $html;
}

/**
 * Render the multi-checkbox groups editor for a draft scheme.
 *
 * Lists every eligible group (groups whose membership intersects the
 * scheme's cohort), pre-checks the ones currently linked to the
 * scheme, and POSTs back via action=update_groups.
 *
 * @param int $schemeid
 * @param int $cohortid
 * @param moodle_url $baseurl
 */
function local_meetinghouse_transcript_exam_schemes_render_groups_editor(
    int $schemeid,
    int $cohortid,
    moodle_url $baseurl
): void {
    $groups = local_meetinghouse_transcript_groups_for_cohort($cohortid);
    if (empty($groups)) {
        echo '<div class="alert alert-warning small" style="max-width:1100px">'
            . get_string('es_no_eligible_groups', 'local_meetinghouse_transcript')
            . '</div>';
        return;
    }

    $current = exam_scheme_engine::get_scheme_groups($schemeid);
    $currentset = array_flip($current);

    $url = new moodle_url($baseurl, ['id' => $schemeid]);
    echo '<form method="post" action="' . $url->out(false)
        . '" class="card p-3" style="max-width:1100px">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="update_groups">';
    echo '<input type="hidden" name="id" value="' . $schemeid . '">';

    // Group by course shortname.
    $bycourse = [];
    foreach ($groups as $g) {
        $bycourse[$g->course_shortname][] = $g;
    }
    ksort($bycourse);

    echo '<div class="border rounded p-2" '
        . 'style="max-height:300px;overflow-y:auto">';
    foreach ($bycourse as $coursename => $glist) {
        echo '<div class="small text-uppercase text-muted fw-bold mt-2 mb-1">'
            . s(format_string($coursename)) . '</div>';
        foreach ($glist as $g) {
            $checked = isset($currentset[(int) $g->id]) ? ' checked' : '';
            echo '<div class="form-check">';
            echo '<input class="form-check-input" type="checkbox" '
                . 'name="groupids[]" '
                . 'value="' . (int) $g->id . '" '
                . 'id="es-eg-' . (int) $g->id . '"' . $checked . '>';
            echo '<label class="form-check-label" for="es-eg-'
                . (int) $g->id . '">'
                . s(format_string($g->name)) . '</label>';
            echo '</div>';
        }
    }
    echo '</div>';

    echo '<div class="mt-2">';
    echo '<button type="submit" class="btn btn-sm btn-primary">'
        . get_string('save') . '</button>';
    echo '<small class="text-muted ms-2">'
        . get_string('es_choose_groups', 'local_meetinghouse_transcript')
        . '</small>';
    echo '</div>';
    echo '</form>';
}

/**
 * Find every Moodle group that contains at least one member of the
 * given cohort. Used to populate the create-scheme group picker.
 *
 * @param int $cohortid
 * @return array id => group row with course_shortname
 */
function local_meetinghouse_transcript_groups_for_cohort(int $cohortid): array {
    global $DB;
    $groups = $DB->get_records_sql(
        "SELECT DISTINCT g.id, g.name, g.courseid, c.shortname AS course_shortname
           FROM {groups} g
           JOIN {course} c ON c.id = g.courseid
           JOIN {groups_members} gm ON gm.groupid = g.id
           JOIN {cohort_members} cm ON cm.userid = gm.userid
          WHERE cm.cohortid = ? AND " . \local_meetinghouse_transcript\transcript_course::not_record_group_sql('g.id') . "
       ORDER BY c.shortname ASC, g.name ASC",
        [$cohortid]
    );
    if (!$groups || is_siteadmin()) {
        return $groups;
    }
    // One student in two schools would otherwise bring the other school's
    // class into this list: a class already on another school's scheme is
    // that school's.
    [$gin, $params] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'g');
    $where = "sg.groupid $gin";
    $own = local_meetinghouse_transcript_exam_schemes_cohortids();
    if ($own) {
        [$cin, $cparams] = $DB->get_in_or_equal($own, SQL_PARAMS_NAMED, 'c', false);
        $where .= " AND s.cohortid $cin";
        $params += $cparams;
    }
    $foreign = $DB->get_fieldset_sql(
        "SELECT DISTINCT sg.groupid
           FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
           JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
          WHERE $where",
        $params
    );
    return array_diff_key($groups, array_flip(array_map('intval', $foreign)));
}

/**
 * Cohorts this user may build schemes for: every cohort for a site admin,
 * otherwise the cohorts of their own school, as on the other exam pages.
 *
 * @return int[]
 */
function local_meetinghouse_transcript_exam_schemes_cohortids(): array {
    static $ids = null;
    if ($ids === null) {
        $ids = array_map('intval', array_keys(exam_schedule_engine::visible_cohorts()));
    }
    return $ids;
}

/**
 * Refuse a cohort outside the user's school.
 *
 * @param int $cohortid
 */
function local_meetinghouse_transcript_exam_schemes_require_cohort(int $cohortid): void {
    // A site admin sees every school, including a scheme left behind by a
    // deleted cohort, which only an admin can clear away.
    if (is_siteadmin()) {
        return;
    }
    if (!in_array($cohortid, local_meetinghouse_transcript_exam_schemes_cohortids(), true)) {
        throw new moodle_exception('es_err_notyours', 'local_meetinghouse_transcript');
    }
}

/**
 * Refuse a scheme outside the user's school.
 *
 * @param int $schemeid
 * @return int The scheme's cohort
 */
function local_meetinghouse_transcript_exam_schemes_require_scheme(int $schemeid): int {
    global $DB;
    $cohortid = $DB->get_field('local_meetinghouse_transcript_exam_schemes', 'cohortid', ['id' => $schemeid]);
    if ($cohortid === false) {
        throw new moodle_exception('es_err_scheme_not_found', 'local_meetinghouse_transcript');
    }
    local_meetinghouse_transcript_exam_schemes_require_cohort((int)$cohortid);
    return (int)$cohortid;
}

/**
 * Refuse an exam that is not in the scheme posted with it, or a scheme
 * outside the user's school: the ids come from the browser.
 *
 * @param int $examid
 * @param int $schemeid
 */
function local_meetinghouse_transcript_exam_schemes_require_exam(int $examid, int $schemeid): void {
    global $DB;
    $examscheme = $DB->get_field('local_meetinghouse_transcript_exams', 'schemeid', ['id' => $examid]);
    if ($examscheme === false) {
        throw new moodle_exception('es_err_exam_not_found', 'local_meetinghouse_transcript');
    }
    if ((int)$examscheme !== $schemeid) {
        throw new moodle_exception('es_err_notyours', 'local_meetinghouse_transcript');
    }
    local_meetinghouse_transcript_exam_schemes_require_scheme($schemeid);
}

/**
 * Refuse a group the page would not offer for the scheme's cohort, unless
 * the scheme already has it: an id typed into the request could otherwise
 * attach another school's class.
 *
 * @param int   $cohortid
 * @param int[] $groupids
 * @param int   $schemeid Zero for a new scheme
 */
function local_meetinghouse_transcript_exam_schemes_require_groups(int $cohortid, array $groupids, int $schemeid): void {
    global $DB;
    $allowed = array_map('intval', array_keys(local_meetinghouse_transcript_groups_for_cohort($cohortid)));
    if ($schemeid) {
        $allowed = array_merge($allowed, array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_scheme_groups',
            'groupid',
            'schemeid = ?',
            [$schemeid]
        )));
    }
    foreach ($groupids as $groupid) {
        if (!in_array((int)$groupid, $allowed, true)) {
            throw new moodle_exception('es_err_notyours', 'local_meetinghouse_transcript');
        }
    }
}
