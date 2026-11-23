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
 * Student dismissals page.
 *
 * URL: /local/meetinghouse_transcript/dismissals.php?cohortid=N
 *
 * Workflow:
 *  - Pick a cohort. Coordinators only see cohorts they are mapped to
 *    via local_meetinghouse_transcript_cohort_coords; managers see all.
 *  - 'Recommended for dismissal' lists active students hitting one of
 *    the auto rules, set in the plugin settings (by default 3 fails in a
 *    row, 5 fails total, absence over 10%).
 *    Behavior dismissals are manual; no automated trigger.
 *  - Click Dismiss to open a modal capturing reason + notes.
 *  - 'Currently dismissed' lists students with an active dismissal in
 *    this cohort; click Re-instate to reverse.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\client_report_data;
use local_meetinghouse_transcript\dismissal_engine;
use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:dismissstudent', $context);

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHAEXT);
$q        = trim(optional_param('q', '', PARAM_TEXT));

$baseurl = new moodle_url(
    '/local/meetinghouse_transcript/dismissals.php',
    $cohortid ? ['cohortid' => $cohortid] : []
);

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('dismiss_pagetitle', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('dismiss_pagetitle', 'local_meetinghouse_transcript'));

global $DB, $USER, $OUTPUT;

// A posted cohort id from another school must change nothing, so the
// scope check runs before any action, not only before the picker.
if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_manage_cohort', 'local_meetinghouse_transcript')
    );
}

// POST actions.
if ($action === 'dismiss' && confirm_sesskey() && $cohortid) {
    $userid = required_param('userid', PARAM_INT);
    $reason = required_param('reason', PARAM_ALPHANUMEXT);
    $notes  = optional_param('notes', '', PARAM_TEXT);
    try {
        dismissal_engine::dismiss($userid, $cohortid, $reason, $notes);
        redirect(
            $baseurl,
            get_string('dismiss_done_dismissed', 'local_meetinghouse_transcript'),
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
if ($action === 'reinstate' && confirm_sesskey() && $cohortid) {
    $userid = required_param('userid', PARAM_INT);
    $note   = optional_param('note', '', PARAM_TEXT);
    try {
        dismissal_engine::undismiss($userid, $cohortid, $note);
        redirect(
            $baseurl,
            get_string('dismiss_done_reinstated', 'local_meetinghouse_transcript'),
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

// Visible cohorts.
// Managers see all. Coordinators see cohorts they are mapped to via
// local_meetinghouse_transcript_cohort_coords.
$ismanager = has_capability('local/meetinghouse_transcript:viewall', $context);
if ($ismanager) {
    $cohorts = school_scope::cohorts('id, name');
} else {
    $cohorts = school_scope::filter_cohorts($DB->get_records_sql(
        "SELECT c.id, c.name
           FROM {cohort} c
           JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
          WHERE cc.userid = :uid
       ORDER BY c.name ASC",
        ['uid' => $USER->id]
    ));
}

echo $OUTPUT->header();
echo html_writer::tag(
    'p',
    get_string('dismiss_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-3']
);

if (empty($cohorts)) {
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
            : get_string('cr_no_clients', 'local_meetinghouse_transcript'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

// Cohort picker.
echo html_writer::start_div('mb-4');
echo html_writer::tag(
    'label',
    get_string('dismiss_pick_cohort', 'local_meetinghouse_transcript'),
    ['for' => 'cohortid', 'class' => 'form-label fw-bold']
);
$opts = ['' => get_string('choosedots')];
foreach ($cohorts as $c) {
    $opts[$c->id] = format_string($c->name);
}
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => (new moodle_url('/local/meetinghouse_transcript/dismissals.php'))->out(false),
    'class'  => 'd-flex gap-2 align-items-end',
]);
echo html_writer::select($opts, 'cohortid', $cohortid, false, [
    'id' => 'cohortid', 'class' => 'form-select',
]);
echo html_writer::tag(
    'button',
    get_string('view'),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_tag('form');
echo html_writer::end_div();

if (!$cohortid) {
    echo $OUTPUT->footer();
    exit;
}
if (!isset($cohorts[$cohortid])) {
    throw new moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_manage_cohort', 'local_meetinghouse_transcript')
    );
}

// Collect data.
// Re-use the existing collector: it already builds per-student fail
// stats, attbeh, and applies dismissed flags. Client 0 means no client:
// this page works by cohort, and a cohort need not belong to a program.
$data = client_report_data::collect(0, [$cohortid]);

// Build candidate list = active students hitting any rule. The limits are
// the three dismissal settings; the reason codes keep their original names.
$streaklimit = dismissal_engine::fail_streak_limit();
$totallimit = dismissal_engine::fail_total_limit();
$absencelimit = dismissal_engine::absence_limit();
$recommended = [];
foreach ($data->classes as $class) {
    foreach ($class->students as $st) {
        if (!empty($st->dismissed) || !empty($st->redeployed)) {
            continue;
        }
        $triggers = [];
        if (($st->fail_streak ?? 0) >= $streaklimit) {
            $triggers[] = ['code' => 'failed_3_in_row',
                'label' => get_string('dismiss_trigger_streak3', 'local_meetinghouse_transcript', $streaklimit)];
        }
        if (($st->fail_total ?? 0) >= $totallimit) {
            $triggers[] = ['code' => 'failed_5_total',
                'label' => get_string('dismiss_trigger_total5', 'local_meetinghouse_transcript', $totallimit)];
        }
        $att = $st->attbeh->attendance ?? null;
        if ($att !== null && (100 - (float)$att) > $absencelimit) {
            $triggers[] = ['code' => 'absence_over_10',
                'label' => get_string(
                    'dismiss_trigger_absence',
                    'local_meetinghouse_transcript',
                    round(100 - (float)$att, 1)
                )];
        }
        if ($triggers) {
            $recommended[] = (object)[
                'student' => $st,
                'class'   => $class,
                'triggers' => $triggers,
            ];
        }
    }
}

// Active dismissals.
$activerows = dismissal_engine::active_rows([$cohortid]);

// Hydrate user records for the active list (names, etc.).
$activeuserids = array_unique(array_map(fn($r) => (int)$r->userid, $activerows));
$userrecords = [];
if ($activeuserids) {
    [$uin, $uparams] = $DB->get_in_or_equal($activeuserids, SQL_PARAMS_NAMED, 'u');
    $userrecords = $DB->get_records_sql(
        "SELECT id, firstname, lastname, idnumber FROM {user} WHERE id $uin",
        $uparams
    );
}

// Render: Recommended.
echo html_writer::tag(
    'h3',
    get_string('dismiss_section_recommended', 'local_meetinghouse_transcript'),
    ['class' => 'mt-4 mb-1']
);
echo html_writer::tag(
    'p',
    get_string('dismiss_section_recommended_desc', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-2']
);

if (empty($recommended)) {
    echo $OUTPUT->notification(
        get_string('dismiss_none_recommended', 'local_meetinghouse_transcript'),
        'info'
    );
} else {
    // Sort by class then firstname.
    usort($recommended, function ($a, $b) {
        $c = strcasecmp($a->class->name, $b->class->name);
        if ($c !== 0) {
            return $c;
        }
        return strcasecmp(
            $a->student->firstname ?? '',
            $b->student->firstname ?? ''
        );
    });

    echo '<table class="table table-sm table-hover">';
    echo '<thead><tr>';
    echo '<th>' . get_string('dismiss_col_class', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('dismiss_col_student', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('dismiss_col_triggers', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-end">' . get_string('dismiss_col_action', 'local_meetinghouse_transcript') . '</th>';
    echo '</tr></thead><tbody>';

    $sesskey = sesskey();
    foreach ($recommended as $rec) {
        $st = $rec->student;
        $name = trim(($st->firstname ?? '') . ' ' . ($st->lastname ?? ''));
        $idn  = $st->national_id ? ' <span class="small text-muted">('
            . s($st->national_id) . ')</span>' : '';
        echo '<tr>';
        echo '<td>' . s($rec->class->name) . '</td>';
        echo '<td>' . s($name) . $idn . '</td>';
        echo '<td>';
        $badges = [];
        foreach ($rec->triggers as $t) {
            $cls = $t['code'] === 'failed_5_total' || $t['code'] === 'failed_3_in_row'
                ? 'text-bg-danger' : 'text-bg-warning';
            $badges[] = '<span class="badge ' . $cls . ' me-1">'
                . s($t['label']) . '</span>';
        }
        echo implode('', $badges);
        echo '</td>';
        echo '<td class="text-end">';
        // Suggest the strongest trigger as the pre-selected reason.
        $suggested = $rec->triggers[0]['code'];
        $modalid = 'dm-' . $st->id;
        echo '<button type="button" class="btn btn-sm btn-outline-danger" '
            . 'data-toggle="modal" data-target="#' . $modalid . '" '
            . 'data-bs-toggle="modal" data-bs-target="#' . $modalid . '">'
            . get_string('dismiss_btn_dismiss', 'local_meetinghouse_transcript')
            . '</button>';
        // Modal.
        echo local_meetinghouse_transcript_dismiss_modal_html(
            $modalid,
            $st,
            $name,
            $cohortid,
            $baseurl,
            $sesskey,
            $suggested
        );
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

// Render: Dismiss any student (free search).
echo html_writer::tag(
    'h3',
    get_string('dismiss_section_search', 'local_meetinghouse_transcript'),
    ['class' => 'mt-5 mb-1']
);
echo html_writer::tag(
    'p',
    get_string('dismiss_section_search_desc', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-2']
);

echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => (new moodle_url('/local/meetinghouse_transcript/dismissals.php'))->out(false),
    'class'  => 'd-flex gap-2 align-items-center mb-3',
]);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'cohortid', 'value' => $cohortid]);
echo html_writer::empty_tag('input', [
    'type' => 'text', 'name' => 'q', 'value' => $q,
    'class' => 'form-control', 'style' => 'max-width:22rem;',
    'placeholder' => get_string('dismiss_search_placeholder', 'local_meetinghouse_transcript')]);
echo html_writer::tag(
    'button',
    get_string('dismiss_search_btn', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_tag('form');

if ($q !== '' && core_text::strlen($q) >= 2) {
    $fullname = $DB->sql_concat('u.firstname', "' '", 'u.lastname');
    $likename = $DB->sql_like($fullname, ':qn', false);
    $likeid   = $DB->sql_like('u.idnumber', ':qi', false);
    $esc = '%' . $DB->sql_like_escape($q) . '%';
    $matches = $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.idnumber
           FROM {user} u
           JOIN {cohort_members} cm ON cm.userid = u.id
          WHERE cm.cohortid = :cohortid
            AND u.deleted = 0
            AND ($likename OR $likeid)
       ORDER BY u.firstname, u.lastname",
        ['cohortid' => $cohortid, 'qn' => $esc, 'qi' => $esc],
        0,
        50
    );

    // Drop anyone already actively dismissed in this cohort.
    foreach ($matches as $mid => $m) {
        if (in_array((int)$mid, $activeuserids, true)) {
            unset($matches[$mid]);
        }
    }

    if (empty($matches)) {
        echo $OUTPUT->notification(
            get_string('dismiss_search_none', 'local_meetinghouse_transcript'),
            'info'
        );
    } else {
        $sesskey = sesskey();
        echo '<table class="table table-sm table-hover">';
        echo '<thead><tr>';
        echo '<th>' . get_string('dismiss_col_student', 'local_meetinghouse_transcript') . '</th>';
        echo '<th>' . get_string('dismiss_col_id', 'local_meetinghouse_transcript') . '</th>';
        echo '<th class="text-end">' . get_string('dismiss_col_action', 'local_meetinghouse_transcript') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($matches as $m) {
            $name = trim($m->firstname . ' ' . $m->lastname);
            $modalid = 'dms-' . $m->id;
            echo '<tr>';
            echo '<td>' . s($name) . '</td>';
            echo '<td class="small text-muted">' . s($m->idnumber ?? '') . '</td>';
            echo '<td class="text-end">';
            echo '<button type="button" class="btn btn-sm btn-outline-danger" '
                . 'data-toggle="modal" data-target="#' . $modalid . '" '
            . 'data-bs-toggle="modal" data-bs-target="#' . $modalid . '">'
                . get_string('dismiss_btn_dismiss', 'local_meetinghouse_transcript')
                . '</button>';
            echo local_meetinghouse_transcript_dismiss_modal_html(
                $modalid,
                $m,
                $name,
                $cohortid,
                $baseurl,
                $sesskey,
                'behavior'
            );
            echo '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
} else if ($q !== '') {
    echo $OUTPUT->notification(
        get_string('dismiss_search_hint', 'local_meetinghouse_transcript'),
        'info'
    );
}

// Render: Active dismissals.
echo html_writer::tag(
    'h3',
    get_string('dismiss_section_active', 'local_meetinghouse_transcript'),
    ['class' => 'mt-5 mb-1']
);
echo html_writer::tag(
    'p',
    get_string('dismiss_section_active_desc', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-2']
);

if (empty($activerows)) {
    echo $OUTPUT->notification(
        get_string('dismiss_none_active', 'local_meetinghouse_transcript'),
        'info'
    );
} else {
    echo '<table class="table table-sm">';
    echo '<thead><tr>';
    echo '<th>' . get_string('dismiss_col_student', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('dismiss_col_reason', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('dismiss_col_notes', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('dismiss_col_when', 'local_meetinghouse_transcript') . '</th>';
    echo '<th class="text-end">' . get_string('dismiss_col_action', 'local_meetinghouse_transcript') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($activerows as $row) {
        $u = $userrecords[$row->userid] ?? null;
        $name = $u ? trim($u->firstname . ' ' . $u->lastname) : '#' . $row->userid;
        $reasonstr = dismissal_engine::reason_label((string) $row->reason);
        echo '<tr>';
        echo '<td>' . s($name) . '</td>';
        echo '<td>' . s($reasonstr) . '</td>';
        echo '<td class="small text-muted">' . s($row->notes ?? '') . '</td>';
        echo '<td class="small text-muted">'
            . userdate((int)$row->timedismissed, get_string('strftimedatetimeshort'))
            . '</td>';
        echo '<td class="text-end">';
        $url = new moodle_url($baseurl, [
            'action'  => 'reinstate',
            'userid'  => $row->userid,
            'sesskey' => sesskey(),
        ]);
        // Core's confirmation modal (core/utility, loaded on every page)
        // asks first, so the link carries no inline script.
        echo html_writer::link(
            $url,
            get_string('dismiss_btn_reinstate', 'local_meetinghouse_transcript'),
            [
                'class' => 'btn btn-sm btn-outline-secondary',
                'data-modal' => 'confirmation',
                'data-modal-title-str' => json_encode(['confirm', 'core']),
                'data-modal-content-str' => json_encode(
                    ['dismiss_reinstate_prompt', 'local_meetinghouse_transcript']
                ),
                'data-modal-yes-button-str' => json_encode(
                    ['dismiss_btn_reinstate', 'local_meetinghouse_transcript']
                ),
                'data-modal-destination' => $url->out(false),
            ]
        );
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();


// Helpers.

/**
 * The dismiss dialog for one student: reason picker and notes, posted back to this page.
 *
 * @param string $modalid DOM id the Dismiss button targets
 * @param \stdClass $st student row; only id is read
 * @param string $name student display name for the title
 * @param int $cohortid cohort the dismissal belongs to
 * @param moodle_url $baseurl form target
 * @param string $sesskey session key
 * @param string $suggested reason code selected by default
 * @return string HTML
 */
function local_meetinghouse_transcript_dismiss_modal_html(
    string $modalid,
    \stdClass $st,
    string $name,
    int $cohortid,
    moodle_url $baseurl,
    string $sesskey,
    string $suggested
): string {
    $title = get_string('dismiss_modal_title', 'local_meetinghouse_transcript', $name);

    $reasonopts = [];
    foreach (\local_meetinghouse_transcript\dismissal_engine::REASONS as $r) {
        $reasonopts[$r] = \local_meetinghouse_transcript\dismissal_engine::reason_label($r);
    }

    $html  = '<div class="modal fade" id="' . s($modalid) . '" tabindex="-1">';
    $html .= '<div class="modal-dialog"><div class="modal-content">';
    $html .= '<form method="post" action="' . s($baseurl->out(false)) . '">';
    $html .= '<div class="modal-header">';
    $html .= '<h5 class="modal-title">' . s($title) . '</h5>';
    $html .= '<button type="button" class="btn-close" data-dismiss="modal" data-bs-dismiss="modal" aria-label="'
        . s(get_string('closebuttontitle')) . '"></button>';
    $html .= '</div>';
    $html .= '<div class="modal-body text-start">';
    $html .= '<input type="hidden" name="sesskey" value="' . s($sesskey) . '">';
    $html .= '<input type="hidden" name="action" value="dismiss">';
    $html .= '<input type="hidden" name="cohortid" value="' . (int)$cohortid . '">';
    $html .= '<input type="hidden" name="userid" value="' . (int)$st->id . '">';
    $html .= '<div class="mb-3">';
    $html .= '<label class="form-label fw-bold">'
        . s(get_string('dismiss_modal_reason', 'local_meetinghouse_transcript')) . '</label>';
    $html .= '<select name="reason" class="form-select" required>';
    foreach ($reasonopts as $val => $lbl) {
        $sel = ($val === $suggested) ? ' selected' : '';
        $html .= '<option value="' . s($val) . '"' . $sel . '>' . s($lbl) . '</option>';
    }
    $html .= '</select></div>';
    $html .= '<div class="mb-3">';
    $html .= '<label class="form-label fw-bold">'
        . s(get_string('dismiss_modal_notes', 'local_meetinghouse_transcript')) . '</label>';
    $html .= '<textarea name="notes" class="form-control" rows="3"></textarea>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '<div class="modal-footer">';
    $html .= '<button type="button" class="btn btn-secondary" data-dismiss="modal" data-bs-dismiss="modal">'
        . s(get_string('dismiss_modal_cancel', 'local_meetinghouse_transcript')) . '</button>';
    $html .= '<button type="submit" class="btn btn-danger">'
        . s(get_string('dismiss_modal_confirm', 'local_meetinghouse_transcript')) . '</button>';
    $html .= '</div></form>';
    $html .= '</div></div></div>';
    return $html;
}
