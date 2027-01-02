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
 * Teacher grade entry: roster x exam grid for one scheme.
 *
 * URL: /local/meetinghouse_transcript/enter_grades.php?schemeid=N
 *
 * Behavior:
 *  - Teachers see only schemes covering groups they teach. Coordinators
 *    and managers see all schemes.
 *  - Each cell is editable when blank or within the 30-min same-teacher
 *    grace window. Locked cells render as read-only with an "Unlock"
 *    link visible only to those holding unlockexamgrades.
 *  - The page submits all changed cells in one POST so a teacher can
 *    enter a whole roster in one batch.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_integrity;
use local_meetinghouse_transcript\exam_parts;
use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

// Accept the cap in system context OR in any course the user is in -
// teachers hold the role at course context, not system, so checking
// only at system would lock them out.
if (
    !has_capability('local/meetinghouse_transcript:enterexamgrades', $syscontext)
        && !get_user_capability_course(
            'local/meetinghouse_transcript:enterexamgrades',
            null,
            true,
            '',
            'visible',
            0
        )
) {
    throw new \required_capability_exception(
        $syscontext,
        'local/meetinghouse_transcript:enterexamgrades',
        'nopermissions',
        ''
    );
}

$schemeid = required_param('schemeid', PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHAEXT);

$baseurl = new moodle_url(
    '/local/meetinghouse_transcript/enter_grades.php',
    ['schemeid' => $schemeid]
);

$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('standard');

$scheme = exam_scheme_engine::get_scheme($schemeid);
if (!$scheme) {
    throw new \moodle_exception('es_err_scheme_not_found', 'local_meetinghouse_transcript');
}

// Access check: teacher must teach a course where the scheme's
// group lives, OR hold viewall (managers, coordinators).
local_meetinghouse_transcript_eg_check_access($scheme);

global $DB;
$cohort = $DB->get_record('cohort', ['id' => $scheme->cohortid]);
$groupnames = exam_scheme_engine::get_scheme_group_names($schemeid);

$cohortlabel = $cohort ? format_string($cohort->name) : '#' . $scheme->cohortid;
$grouplabel  = !empty($groupnames)
    ? implode(', ', $groupnames)
    : get_string('es_no_groups_assigned', 'local_meetinghouse_transcript');

$PAGE->set_title(get_string('es_eg_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading($cohortlabel . ' / ' . $grouplabel);

$caps = (object) [
    'unlock'  => has_capability('local/meetinghouse_transcript:unlockexamgrades', $syscontext),
    'release' => has_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext),
    'manage'  => has_capability('local/meetinghouse_transcript:manageexamschemes', $syscontext),
    'flag'    => exam_integrity::can_flag(),
];

// POST: bulk save grades, or unlock single cell.
if ($action === 'save_grades' && confirm_sesskey()) {
    // The form posts grade[<examid>_<userid>] = score: one flat level,
    // because optional_param_array() takes no nested arrays. The value
    // stays text here so an empty cell is told apart from a zero and a
    // non-numeric entry is reported per student; save_batch validates it.
    $rawgrades = [];
    foreach (optional_param_array('grade', [], PARAM_RAW_TRIMMED) as $key => $value) {
        if (!preg_match('/^(\d+)_(\d+)$/', (string) $key, $m)) {
            continue;
        }
        $rawgrades[(int) $m[1]][(int) $m[2]] = $value;
    }
    [$saved, $skipped, $errors] = local_meetinghouse_transcript_eg_save_batch(
        $schemeid,
        $rawgrades
    );

    $msg = get_string('es_eg_save_summary', 'local_meetinghouse_transcript', (object) [
        'saved' => $saved, 'skipped' => $skipped, 'errors' => count($errors),
    ]);
    if (!empty($errors)) {
        $msg .= ' ' . implode(' ', $errors);
    }

    redirect(
        $baseurl,
        $msg,
        null,
        empty($errors) ? \core\output\notification::NOTIFY_SUCCESS
        : \core\output\notification::NOTIFY_WARNING
    );
}

if ($action === 'unlock_cell' && confirm_sesskey()) {
    require_capability('local/meetinghouse_transcript:unlockexamgrades', $syscontext);
    $examid = required_param('examid', PARAM_INT);
    $userid = required_param('userid', PARAM_INT);
    $reason = optional_param('reason', '', PARAM_TEXT);
    try {
        exam_scheme_engine::unlock_cell($examid, $userid, $reason);
        redirect(
            $baseurl,
            get_string('es_eg_cell_unlocked', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } catch (moodle_exception $e) {
        redirect(
            $baseurl,
            s($e->getMessage()),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

// Render.
echo $OUTPUT->header();

$exams = exam_scheme_engine::get_exams($schemeid);

if (empty($exams)) {
    echo $OUTPUT->notification(
        get_string('es_eg_no_exams', 'local_meetinghouse_transcript'),
        'info'
    );
    echo local_meetinghouse_transcript_eg_back_links($schemeid, $caps);
    echo $OUTPUT->footer();
    exit;
}

// State / weight banner.
$sumw  = exam_scheme_engine::sum_weights($schemeid);
$valid = abs($sumw - 100.0) < exam_scheme_engine::WEIGHT_TOLERANCE;
$isreleased = $scheme->state === 'released';

echo '<div class="d-flex justify-content-between align-items-start flex-wrap mb-2">';
echo '<div>';
echo '<h3 class="mb-1">' . get_string('es_eg_title', 'local_meetinghouse_transcript') . '</h3>';
echo '<p class="text-muted mb-0">' . s($cohortlabel) . ' &middot; '
    . s($grouplabel) . '</p>';
echo '</div>';
echo '<div class="text-end">';
$statebadge = $isreleased
    ? '<span class="badge text-bg-success">'
        . get_string('es_state_released', 'local_meetinghouse_transcript') . '</span>'
    : '<span class="badge text-bg-secondary">'
        . get_string('es_state_draft', 'local_meetinghouse_transcript') . '</span>';
echo $statebadge;
echo '<div class="small text-muted mt-1">'
    . get_string('es_total_weight', 'local_meetinghouse_transcript')
    . ': ' . round($sumw, 2) . '%</div>';
echo '</div>';
echo '</div>';

// The scale to mark speaking and writing by, at the level of the exams where they share one.
// In a new window, because scores typed here are not saved yet.
$levels = array_unique(array_column($exams, 'level'));
$level = count($levels) === 1 ? (string) reset($levels) : '';
echo '<p>' . html_writer::link(
    \local_meetinghouse_transcript\rating_scales::reading_url((int) $scheme->cohortid, $level),
    get_string('rscales', 'local_meetinghouse_transcript')
        . html_writer::span(' (' . get_string('opensinnewwindow') . ')', 'visually-hidden'),
    ['target' => '_blank', 'rel' => 'noopener']
) . '</p>';

if (!$valid) {
    echo $OUTPUT->notification(
        get_string(
            'es_weights_must_total_100',
            'local_meetinghouse_transcript',
            round(100 - $sumw, 3)
        ),
        'warning'
    );
}
if ($isreleased) {
    echo $OUTPUT->notification(
        get_string('es_eg_released_notice', 'local_meetinghouse_transcript'),
        'info'
    );
}

// Load grades + per-visible-group rosters.
$gradematrix = exam_scheme_engine::get_grades_matrix($schemeid);

global $USER;
$visiblegroups = exam_scheme_engine::get_visible_groups_for_user(
    $scheme,
    (int) $USER->id
);
if (empty($visiblegroups)) {
    echo $OUTPUT->notification(
        get_string('es_eg_no_visible_groups', 'local_meetinghouse_transcript'),
        'info'
    );
    echo local_meetinghouse_transcript_eg_back_links($schemeid, $caps);
    echo $OUTPUT->footer();
    exit;
}

$populationbygroup = exam_scheme_engine::get_population_by_visible_group(
    $scheme,
    (int) $USER->id
);

// Hydrate user records once across all visible groups.
$alluserids = [];
foreach ($populationbygroup as $gids) {
    $alluserids = array_merge($alluserids, $gids);
}
$alluserids = array_values(array_unique(array_map('intval', $alluserids)));

if (empty($alluserids)) {
    echo $OUTPUT->notification(
        get_string('es_eg_no_students', 'local_meetinghouse_transcript'),
        'info'
    );
    echo local_meetinghouse_transcript_eg_back_links($schemeid, $caps);
    echo $OUTPUT->footer();
    exit;
}

[$insql, $inparams] = $DB->get_in_or_equal($alluserids, SQL_PARAMS_NAMED, 'u');
// Every name field, so fullname() below draws no debug notice.
$egnamefields = \core_user\fields::for_name()->get_sql('')->selects;
$userrecords = $DB->get_records_sql(
    "SELECT id, idnumber, email, suspended $egnamefields
       FROM {user}
      WHERE id $insql AND deleted = 0",
    $inparams
);

// Render the form.
$now = time();
$grace = exam_scheme_engine::GRACE_SECONDS;

echo '<form method="post" action="' . $baseurl->out(false) . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="save_grades">';

echo '<div class="table-responsive">';
echo '<table class="table table-sm table-hover" style="min-width:900px">';
echo '<thead><tr>';
echo '<th class="sticky-col bg-white" style="position:sticky;left:0">'
    . get_string('es_eg_col_student', 'local_meetinghouse_transcript') . '</th>';
foreach ($exams as $e) {
    $hint = $e->level
        ? '<div class="small text-muted">' . s($e->level) . ' &middot; '
            . round((float) $e->weight, 1) . '%</div>'
        : '<div class="small text-muted">'
            . round((float) $e->weight, 1) . '%</div>';
    echo '<th class="text-center">'
        . s($e->name) . $hint
        . '<div class="small text-muted">/ '
        . round((float) $e->maxscore, 2) . '</div>'
        . '</th>';
}
echo '<th class="text-center">'
    . get_string('es_eg_col_running_total', 'local_meetinghouse_transcript') . '</th>';
echo '</tr></thead>';

// An exam with parts is marked part by part in the Exam gradebook of the class.
$partsurls = exam_parts::entry_urls(array_map('intval', array_keys($populationbygroup)), array_column($exams, 'id'));
// One <tbody> per visible group, with a section header row above it.
$colspan = 2 + count($exams); // Student column, exam columns and the running total.
foreach ($populationbygroup as $gid => $userids) {
    $gname = $visiblegroups[$gid] ?? '#' . $gid;

    echo '<tbody>';
    echo '<tr class="table-light">';
    echo '<th colspan="' . $colspan . '" class="py-2" '
        . 'style="background:#eef3f7;font-weight:600">'
        . s($gname);
    echo ' <span class="text-muted small fw-normal">('
        . count($userids) . ')</span>';
    $links = [];
    foreach ($exams as $e) {
        if (isset($partsurls[$gid][$e->id])) {
            $links[] = html_writer::link($partsurls[$gid][$e->id], s($e->name));
        }
    }
    if ($links) {
        echo '<div class="small fw-normal">' . get_string('es_eg_byparts', 'local_meetinghouse_transcript') . ' '
            . implode(', ', $links) . '</div>';
    }
    echo '</th>';
    echo '</tr>';

    if (empty($userids)) {
        echo '<tr><td colspan="' . $colspan
            . '" class="text-muted text-center small p-2">'
            . get_string('es_eg_section_empty', 'local_meetinghouse_transcript')
            . '</td></tr>';
        echo '</tbody>';
        continue;
    }

    // Collect user objects for this group, sort by firstname/lastname.
    $sectionusers = [];
    foreach ($userids as $uid) {
        if (isset($userrecords[$uid])) {
            $sectionusers[] = $userrecords[$uid];
        }
    }
    usort($sectionusers, static function ($a, $b) {
        $cmp = strcasecmp($a->firstname, $b->firstname);
        return $cmp !== 0 ? $cmp : strcasecmp($a->lastname, $b->lastname);
    });

    foreach ($sectionusers as $u) {
        echo '<tr>';
        echo '<td class="sticky-col bg-white" style="position:sticky;left:0">'
            . s(fullname($u));
        if ($u->idnumber !== '') {
            echo ' <span class="small text-muted">(' . s($u->idnumber) . ')</span>';
        }
        if ($u->suspended) {
            echo ' <span class="badge text-bg-warning">'
                . get_string('suspended') . '</span>';
        }
        echo '</td>';

        foreach ($exams as $e) {
            $row = $gradematrix[(int) $u->id][(int) $e->id] ?? null;
            echo '<td class="text-center">';
            echo local_meetinghouse_transcript_eg_grade_cell(
                $e,
                $u,
                $row,
                $caps,
                $now,
                $grace,
                (int) $USER->id,
                $baseurl
            );
            echo '</td>';
        }

        // Running total.
        $total = exam_scheme_engine::compute_total($schemeid, (int) $u->id);
        echo '<td class="text-center fw-bold">';
        echo $total !== null ? round($total, 2) . '%'
            : '<span class="text-muted">-</span>';
        echo '</td>';

        echo '</tr>';
    }
    echo '</tbody>';
}
echo '</table>';
echo '</div>';

echo '<div class="d-flex gap-2 mt-3">';
echo '<button type="submit" class="btn btn-primary">'
    . get_string('es_eg_btn_save', 'local_meetinghouse_transcript') . '</button>';
echo local_meetinghouse_transcript_eg_back_links($schemeid, $caps);
echo '</div>';
echo '</form>';

echo $OUTPUT->footer();


// Helpers.

/**
 * Render a single grade cell. A score under an integrity flag is evidence
 * and shows as text, struck through. A score worked out from the exam's parts
 * shows as text too, so that the form never posts an old one back over a newer
 * one; it becomes a field when somebody with the unlock right opens it. Otherwise four states:
 *  1. No grade yet, scheme draft:  empty input, editable, no icon.
 *  2. Locked, same teacher within grace:  editable input, muted
 *     unlock icon as a "you can still edit this" indicator.
 *  3. Locked, outside grace or different teacher, viewer has the
 *     unlock cap:  read-only input, clickable lock icon.
 *  4. Locked, outside grace or different teacher, viewer lacks the
 *     unlock cap:  read-only input, non-clickable muted lock icon.
 *
 * @param stdClass $exam exam row
 * @param stdClass $user student row
 * @param stdClass|null $row saved grade row, null when none yet
 * @param stdClass $caps viewer capability flags
 * @param int $now current time
 * @param int $grace grace window in seconds
 * @param int $currentuserid viewer id
 * @param moodle_url $baseurl page URL
 * @return string HTML
 */
function local_meetinghouse_transcript_eg_grade_cell(
    stdClass $exam,
    stdClass $user,
    ?stdClass $row,
    stdClass $caps,
    int $now,
    int $grace,
    int $currentuserid,
    moodle_url $baseurl
): string {
    global $OUTPUT;

    $flaglink = '';
    if ($row && $caps->flag) {
        $tip = (int) $row->flagged === 1 ? 'es_int_celllift' : 'es_int_cellflag';
        $flaglink = ' ' . html_writer::link(
            exam_integrity::url((int) $exam->id, (int) $user->id),
            $OUTPUT->pix_icon('i/flagged', get_string($tip, 'local_meetinghouse_transcript')),
            ['class' => (int) $row->flagged === 1 ? 'link-danger' : 'link-secondary']
        );
    }
    if ($row && (int) $row->flagged === 1) {
        return exam_integrity::score_html($row) . $flaglink;
    }

    // Flat name: the save handler reads grade[<examid>_<userid>].
    $name = "grade[{$exam->id}_{$user->id}]";
    $current = $row ? round((float) $row->score, 2) : '';

    $readonly = false;
    $unlocklink = '';

    if ($row && (int) $row->locked === 1) {
        $samegrader  = ((int) $row->gradedby === $currentuserid);
        $withingrace = ($row->lockedat
            && ($now - (int) $row->lockedat) < $grace);

        if ($samegrader && $withingrace) {
            // State 2: still editable inline, but signal that the cell
            // is locked and how long the grace window has left.
            $remaining = $grace - ($now - (int) $row->lockedat);
            $mins = max(1, (int) ceil($remaining / 60));
            $tip = get_string('es_eg_grace_tooltip', 'local_meetinghouse_transcript', $mins);
            $unlocklink = ' <i class="fa fa-unlock text-muted small" '
                . 'title="' . s($tip) . '"></i>';
        } else {
            $readonly = true;
            if ($caps->unlock) {
                // IMPORTANT: must be a link, not a nested <form>. The
                // grade entry page is itself a form; nesting forms is
                // invalid HTML and browsers hoist the inner inputs
                // (including <input name="action" value="unlock_cell">)
                // up into the outer form. The outer Save button then
                // posts action=unlock_cell instead of save_grades and
                // every typed grade is silently dropped. Use a GET
                // link with sesskey (confirm_sesskey() accepts both
                // GET and POST). Core's confirmation modal (core/utility,
                // loaded on every page) asks first and then follows
                // data-modal-destination, so there is no inline script.
                $url = new moodle_url($baseurl, [
                    'action'  => 'unlock_cell',
                    'examid'  => $exam->id,
                    'userid'  => $user->id,
                    'sesskey' => sesskey(),
                ]);
                $unlocklink = ' ' . html_writer::link($url, '<i class="fa fa-lock"></i>', [
                    'class' => 'btn btn-sm btn-link p-0 align-baseline',
                    'title' => get_string('es_eg_unlock_tooltip', 'local_meetinghouse_transcript'),
                    'data-modal' => 'confirmation',
                    'data-modal-title-str' => json_encode(['confirm', 'core']),
                    'data-modal-content-str' => json_encode(
                        ['es_eg_confirm_unlock', 'local_meetinghouse_transcript']
                    ),
                    'data-modal-yes-button-str' => json_encode(['yes', 'core']),
                    'data-modal-destination' => $url->out(false),
                ]);
            } else {
                $unlocklink = ' <i class="fa fa-lock text-muted small" '
                    . 'title="' . s(get_string(
                        'es_eg_locked_tooltip',
                        'local_meetinghouse_transcript'
                    )) . '"></i>';
            }
        }
    }

    $origin = '';
    if ($row && $row->source !== exam_scheme_engine::SOURCE_TYPED) {
        $origin = '<div class="small text-muted">'
            . get_string('es_eg_source_' . $row->source, 'local_meetinghouse_transcript') . '</div>';
    }
    if ($readonly && $row->source === exam_scheme_engine::SOURCE_PARTS) {
        return s((string) $current) . $unlocklink . $flaglink . $origin;
    }

    $html = '<input type="number" name="' . s($name) . '" '
        . 'value="' . s((string) $current) . '" '
        . 'step="0.01" min="0" max="' . round((float) $exam->maxscore, 2) . '" '
        . 'class="form-control form-control-sm text-center" '
        . 'style="width:75px;display:inline-block"';
    if ($readonly) {
        $html .= ' readonly tabindex="-1" '
            . 'style="width:75px;display:inline-block;background:#f8f9fa"';
    }
    $html .= '>';
    $html .= $unlocklink . $flaglink . $origin;
    return $html;
}

/**
 * Bulk save grades from the form. Returns [savedcount, skippedcount,
 * errorlist]. A row is "skipped" when the value matches what was
 * already saved (no change), or when the input is empty (no value
 * entered yet).
 *
 * @param int $schemeid scheme id
 * @param array $raw [examid => [userid => posted text]]
 * @return array [saved, skipped, errors]
 */
function local_meetinghouse_transcript_eg_save_batch(int $schemeid, array $raw): array {
    global $DB, $USER;

    $saved = 0;
    $skipped = 0;
    $errors = [];

    // Restrict writes to the user's visible group set. A teacher of
    // one class should not be able to save grades for another class's
    // students, even by crafting the POST payload by hand. Build the
    // allow-set once.
    $scheme = exam_scheme_engine::get_scheme($schemeid);
    $visiblepop = $scheme
        ? exam_scheme_engine::get_population_by_visible_group(
            $scheme,
            (int) $USER->id
        )
        : [];
    $allowedusers = [];
    foreach ($visiblepop as $uids) {
        foreach ($uids as $uid) {
            $allowedusers[(int) $uid] = true;
        }
    }

    foreach ($raw as $examid => $perstudent) {
        $examid = (int) $examid;
        if (!is_array($perstudent)) {
            continue;
        }
        foreach ($perstudent as $userid => $value) {
            $userid = (int) $userid;

            // Out-of-scope userid: silently ignore. Don't even count
            // as "skipped" because the user shouldn't have submitted
            // it; we just refuse to act.
            if (!isset($allowedusers[$userid])) {
                continue;
            }

            $strvalue = trim((string) $value);
            if ($strvalue === '') {
                $skipped++;
                continue;
            }
            if (!is_numeric($strvalue)) {
                $errors[] = get_string(
                    'es_eg_err_nonnumeric',
                    'local_meetinghouse_transcript',
                    $userid
                );
                continue;
            }
            $score = (float) $strvalue;

            // No-op short-circuit.
            $existing = $DB->get_record(
                'local_meetinghouse_transcript_exam_grades',
                ['examid' => $examid, 'userid' => $userid]
            );
            if ($existing && (float) $existing->score === $score) {
                $skipped++;
                continue;
            }
            try {
                exam_scheme_engine::set_grade($examid, $userid, $score);
                $saved++;
            } catch (moodle_exception $e) {
                // Capture the user identity in the error for the page.
                $u = $DB->get_record(
                    'user',
                    ['id' => $userid],
                    'firstname, lastname'
                );
                $name = $u ? trim($u->firstname . ' ' . $u->lastname)
                    : '#' . $userid;
                $errors[] = s($name . ': ' . $e->getMessage());
            }
        }
    }
    return [$saved, $skipped, $errors];
}

/**
 * Access guard: the scheme's cohort must be in the user's school, and the
 * user must hold viewall OR teach in a course where the scheme's group lives.
 *
 * Within the school, coordinators and managers pass. Teachers pass only if
 * the scheme's group belongs to a course they teach.
 *
 * @param stdClass $scheme scheme row
 */
function local_meetinghouse_transcript_eg_check_access(stdClass $scheme): void {
    global $DB, $USER;

    if (!school_scope::can_see_cohort((int) $scheme->cohortid)) {
        throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
    }

    $syscontext = context_system::instance();
    if (has_capability('local/meetinghouse_transcript:viewall', $syscontext)) {
        return; // Coordinators, managers, admins.
    }

    // Named for grade entry on a sitting of this scheme: that is what the
    // exam schedule's grade-entry person is for.
    if (
        $DB->record_exists_sql(
            "SELECT 1
               FROM {local_meetinghouse_transcript_exam_sittings} st
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              WHERE e.schemeid = :sid AND st.gradeentryid = :uid AND st.status <> 'orphaned'",
            ['sid' => (int) $scheme->id, 'uid' => (int) $USER->id]
        )
    ) {
        return;
    }

    // Teachers: require that AT LEAST ONE of the scheme's groups
    // lives in a course they teach. A scheme with no groups
    // assigned (a draft that hasn't been populated yet) is not
    // accessible to plain teachers.
    $groupids = exam_scheme_engine::get_scheme_groups((int) $scheme->id);
    if (empty($groupids)) {
        throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
    }

    // Resolve the courseids hosting these groups.
    [$ginsql, $ginparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
    $courseids = $DB->get_fieldset_sql(
        "SELECT DISTINCT courseid FROM {groups} WHERE id $ginsql",
        $ginparams
    );
    if (empty($courseids)) {
        throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
    }

    $teacherroles = get_archetype_roles('editingteacher')
                  + get_archetype_roles('teacher');
    $roleids = array_map(static fn($r) => (int) $r->id, $teacherroles);
    if (empty($roleids)) {
        throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
    }

    // For every course that hosts one of the scheme's groups, see if
    // the user holds a teacher role in its course context. Any match
    // grants access.
    [$rinsql, $rinparams] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'r');
    foreach ($courseids as $cid) {
        $coursectx = \context_course::instance((int) $cid, IGNORE_MISSING);
        if (!$coursectx) {
            continue;
        }
        $teaches = $DB->record_exists_sql(
            "SELECT 1 FROM {role_assignments}
              WHERE userid = :uid
                AND contextid = :cid
                AND roleid $rinsql",
            array_merge(['uid' => $USER->id, 'cid' => $coursectx->id], $rinparams)
        );
        if ($teaches) {
            return; // First match suffices.
        }
    }
    throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
}

/**
 * Bottom-of-page navigation. Admins get a back-to-scheme-editor link.
 *
 * @param int $schemeid scheme id
 * @param stdClass $caps viewer capability flags
 * @return string HTML
 */
function local_meetinghouse_transcript_eg_back_links(int $schemeid, stdClass $caps): string {
    $html = '';
    if ($caps->flag) {
        $html .= html_writer::link(
            exam_integrity::url(),
            get_string('es_int_all', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-outline-secondary']
        );
    }
    if ($caps->manage) {
        $url = new moodle_url(
            '/local/meetinghouse_transcript/exam_schemes.php',
            ['id' => $schemeid]
        );
        $html .= ' ' . html_writer::link(
            $url,
            get_string('es_eg_back_to_scheme', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-secondary']
        );
    }
    return $html;
}
