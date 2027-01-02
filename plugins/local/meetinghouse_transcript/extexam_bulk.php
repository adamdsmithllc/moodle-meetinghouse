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
 * Class grid: one exam for a whole class in one pass.
 *
 * URL: /local/meetinghouse_transcript/extexam_bulk.php?exam=ielts&variant=academic&cohortid=N&groupid=M
 *
 * Each row edits the student's latest result for this exam and version in
 * this cohort, or starts one; "New sitting" inserts a retake instead. The
 * grid enters scores only: files and marks go through the student's row.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\output\extexam_display as D;


require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manageextexams', $context);

$component = 'local_meetinghouse_transcript';
$str = fn(string $k, $a = null) => get_string($k, $component, $a);

$pick     = optional_param('pick', '', PARAM_RAW_TRIMMED);
$exam     = optional_param('exam', 'ielts', PARAM_ALPHANUMEXT);
$variant  = optional_param('variant', '', PARAM_ALPHANUMEXT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$groupid  = optional_param('groupid', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHA);

if ($pick !== '') {
    [$exam, $variant] = array_pad(explode(':', $pick, 2), 2, '');
    $exam = clean_param($exam, PARAM_ALPHANUMEXT);
    $variant = clean_param($variant, PARAM_ALPHANUMEXT);
}
if (!catalog::exam($exam)) {
    $exam = 'ielts';
}
if (catalog::has_variants($exam) && !catalog::variant($exam, $variant)) {
    $variant = (string) array_key_first(catalog::exam($exam)['variants']);
}
$def = catalog::variant($exam, $variant !== '' ? $variant : null) ?? [];
$isielts = $exam === 'ielts';

if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('extexam_unknownuser', $component);
}

$urlparams = array_filter(['exam' => $exam, 'variant' => $variant ?: null, 'cohortid' => $cohortid ?: null,
    'groupid' => $groupid ?: null]);
$pageurl = new moodle_url('/local/meetinghouse_transcript/extexam_bulk.php', $urlparams);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($str('extexam_grid'));
$PAGE->set_heading($str('extexam_grid'));
$PAGE->navbar->add($str('extexam_register'), new moodle_url('/local/meetinghouse_transcript/extexams.php'));
$PAGE->navbar->add($str('extexam_grid'));

if (school_scope::is_empty()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// The IELTS course names the classes that sit IELTS together; other exams use any class.
$ieltscourse = null;
if ($isielts) {
    $short = trim((string) get_config($component, 'ieltscourse'));
    $ieltscourse = $short !== '' ? $DB->get_record('course', ['shortname' => $short], 'id, shortname') : null;
}

/**
 * Groups holding members of the cohort, "course short name: group name".
 *
 * @param int $cohortid
 * @param stdClass|null $ieltscourse the configured IELTS course, when there is one
 * @param bool $isielts
 * @return array group id => label
 */
function local_meetinghouse_transcript_extexam_bulk_groups(int $cohortid, ?stdClass $ieltscourse, bool $isielts): array {
    global $DB;
    $params = ['c' => $cohortid];
    $coursesql = '';
    if ($isielts && $ieltscourse) {
        $coursesql = ' AND g.courseid = :cid';
        $params['cid'] = (int) $ieltscourse->id;
    }
    $groups = $DB->get_records_sql(
        "SELECT DISTINCT g.id, g.name, co.shortname
           FROM {groups} g
           JOIN {course} co ON co.id = g.courseid
           JOIN {groups_members} gm ON gm.groupid = g.id
           JOIN {cohort_members} cm ON cm.userid = gm.userid AND cm.cohortid = :c
          WHERE " . \local_meetinghouse_transcript\transcript_course::not_record_group_sql('g.id') . "{$coursesql}
       ORDER BY co.shortname, g.name",
        $params
    );
    $out = [];
    foreach ($groups as $g) {
        $out[(int) $g->id] = format_string($g->shortname) . ': ' . format_string($g->name);
    }
    return $out;
}

/**
 * Students of the cohort, and of the group when one is chosen, alphabetical.
 *
 * @param int $cohortid
 * @param int $groupid zero for the whole cohort
 * @return array user id => user row with native_name
 */
function local_meetinghouse_transcript_extexam_bulk_roster(int $cohortid, int $groupid): array {
    global $DB;
    $params = ['c' => $cohortid];
    $groupjoin = '';
    if ($groupid) {
        $groupjoin = 'JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :g';
        $params['g'] = $groupid;
    }
    return $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                u.alternatename, u.idnumber, uidar.data AS native_name
           FROM {user} u
           JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :c
           {$groupjoin}
      LEFT JOIN {user_info_field} f ON f.shortname = 'native_name'
      LEFT JOIN {user_info_data} uidar ON uidar.userid = u.id AND uidar.fieldid = f.id
          WHERE u.deleted = 0
       ORDER BY u.firstname, u.lastname",
        $params
    );
}

$groups = $cohortid ? local_meetinghouse_transcript_extexam_bulk_groups($cohortid, $ieltscourse, $isielts) : [];
if ($groupid && !isset($groups[$groupid])) {
    $groupid = 0;
}

/**
 * The latest result per student for this exam and version in this cohort.
 *
 * @param int $cohortid
 * @param string $exam exam code
 * @param string $variant exam version, empty for none
 * @return array user id => register row
 */
function local_meetinghouse_transcript_extexam_bulk_latest(int $cohortid, string $exam, string $variant): array {
    $latest = [];
    foreach (register::rows_for_cohort($cohortid, ['examcode' => $exam]) as $r) {
        if ((string) ($r->examvariant ?? '') !== $variant && !($r->examvariant === null && $exam === 'ielts')) {
            continue;
        }
        $key = (int) $r->userid;
        $rank = [(int) ($r->testdate ?? 0), (int) $r->id];
        if (!isset($latest[$key]) || $rank > [(int) ($latest[$key]->testdate ?? 0), (int) $latest[$key]->id]) {
            $latest[$key] = $r;
        }
    }
    return $latest;
}

$parts = array_keys($def['parts'] ?? []);
$cefrparts = catalog::exam($exam)['cefrparts'] ?? [];
$overallauto = (catalog::exam($exam)['overallrule'] ?? '') === 'ielts_mean'
    || (($def['overallrule'] ?? '') === 'ielts_mean');

// Save.
if ($action === 'save' && $cohortid) {
    require_sesskey();
    // Rows arrive as row[userid][field]; optional_param_array() takes one level only.
    $submitted = data_submitted();
    $posted = ($submitted && isset($submitted->row) && is_array($submitted->row)) ? $submitted->row : [];
    $roster = local_meetinghouse_transcript_extexam_bulk_roster($cohortid, $groupid);
    $latest = local_meetinghouse_transcript_extexam_bulk_latest($cohortid, $exam, $variant);
    $saved = 0;
    $errors = [];
    foreach ($posted as $uid => $raw) {
        $uid = clean_param($uid, PARAM_INT);
        $raw = (array) $raw;
        if (!isset($roster[$uid])) {
            $errors[] = s("#{$uid}: " . $str('extexam_grid_notinclass'));
            continue;
        }
        $clean = fn($k, $type = PARAM_TEXT) => trim(clean_param((string) ($raw[$k] ?? ''), $type));
        $status = in_array($raw['status'] ?? '', ['taken', 'not_taken', 'awaiting'], true) ? $raw['status'] : 'taken';
        $scores = [];
        foreach ($parts as $p) {
            $v = $clean('part_' . $p, PARAM_RAW_TRIMMED);
            if ($v !== '') {
                $scores[$p] = is_numeric($v) ? $v + 0 : $v;
            }
        }
        $date = $clean('testdate', PARAM_RAW_TRIMMED);
        $overall = $clean('overall', PARAM_RAW_TRIMMED);
        $ref = $clean('reportref');
        $notes = $clean('notes');
        $delivery = in_array($raw['delivery'] ?? '', ['paper', 'computer', 'online'], true) ? $raw['delivery'] : null;
        $centermode = $raw['centermode'] ?? '';
        $center = $centermode === 'home' ? 'home' : ($centermode === 'other' && $clean('centernumber') !== ''
            ? $clean('centernumber') : null);
        $newsitting = !empty($raw['newsitting']);
        $existing = $newsitting ? null : ($latest[$uid] ?? null);

        $hasdata = $status !== 'taken' || $scores || $date !== '' || $overall !== '' || $ref !== '' || $notes !== ''
            || $delivery || $center;
        if (!$hasdata && !$existing) {
            continue;
        }
        $record = $existing ? clone $existing : (object) ['userid' => $uid, 'cohortid' => $cohortid,
            'examcode' => $exam, 'examvariant' => $variant !== '' ? $variant : null];
        if (!$existing) {
            $record->id = null;
        }
        $record->status = $status;
        $record->reason = $status === 'not_taken' ? ($clean('reason') ?: null) : null;
        $record->testdate = null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            $record->testdate = register::date_to_store(
                make_timestamp((int) $m[1], (int) $m[2], (int) $m[3]),
                core_date::get_user_timezone()
            );
        }
        $record->delivery = $delivery;
        if ($isielts) {
            $record->center = $center;
        }
        $record->scores = array_merge(
            array_intersect_key(D::scores($existing ?? new stdClass()), ['grade' => 1, 'result' => 1]),
            $status === 'taken' ? $scores : []
        );
        $record->overall = $status === 'taken' && $overall !== '' ? $overall : null;
        if ($overallauto && $status === 'taken') {
            $record->overall = null;
            $computed = catalog::overall(['examcode' => $exam, 'examvariant' => $record->examvariant,
                'scores' => $record->scores, 'overall' => null]);
            if ($computed !== null) {
                $record->overall = $computed;
            }
        }
        $record->reportref = $ref !== '' ? $ref : null;
        $record->notes = $notes !== '' ? $notes : null;
        unset($record->state, $record->when, $record->whenauto, $record->whenreason, $record->filecount);
        try {
            $check = catalog::validate((array) $record);
            if (!empty($check['errors'])) {
                throw new moodle_exception('error', 'moodle', '', null, implode(' ', $check['errors']));
            }
            register::save($record, 'grid', $groupid ?: null);
            $saved++;
        } catch (moodle_exception $e) {
            $msg = $e->errorcode === 'error' && $e->debuginfo ? $e->debuginfo : $e->getMessage();
            $errors[] = s(fullname($roster[$uid]) . ': ' . $msg);
        }
    }
    if ($errors) {
        redirect(
            $pageurl,
            $str('extexam_grid_partial', (object) ['saved' => $saved, 'errors' => implode('; ', $errors)]),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    redirect($pageurl, $str('extexam_grid_saved', $saved), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo html_writer::tag('p', $str('extexam_grid_intro'), ['class' => 'text-muted']);

// Pickers.
$examgroups = [];
foreach (catalog::exams() as $code => $edef) {
    if ($code === 'other') {
        continue;
    }
    $options = [];
    if (catalog::has_variants($code)) {
        foreach (array_keys($edef['variants']) as $v) {
            $options[$code . ':' . $v] = catalog::label($code, $v);
        }
    } else {
        $options[$code . ':'] = catalog::label($code, null);
    }
    $examgroups[] = [catalog::label($code, null) => $options];
}
if ($isielts && $ieltscourse) {
    // The staff cohort never sits IELTS as a class, so it stays out of the
    // IELTS picker. Its name is the core setting, matched the same way on
    // every database.
    $exclusionsql = ' AND ' . $DB->sql_like('c.name', ':exclstaff', false, true, true);
    $exclusionparams = ['exclstaff' => '%'
        . $DB->sql_like_escape(\local_meetinghouse_core\staff_cohort::name()) . '%'];
    [$scopesql, $scopeparams] = school_scope::cohort_in_sql('c.id', 'xb');
    $cohorts = $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.name
           FROM {cohort} c
           JOIN {cohort_members} cm ON cm.cohortid = c.id
           JOIN {user_enrolments} ue ON ue.userid = cm.userid
           JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid = :cid
          WHERE 1 = 1{$exclusionsql}" . ($scopesql ? " AND {$scopesql}" : '') . "
       ORDER BY c.name ASC",
        array_merge(['cid' => (int) $ieltscourse->id], $exclusionparams, $scopeparams)
    );
} else {
    $cohorts = school_scope::cohorts('id, name');
}
if ($isielts && !$ieltscourse) {
    echo $OUTPUT->notification($str('extexam_grid_noieltscourse'), 'warning');
}

echo html_writer::start_tag('form', ['method' => 'get',
    'action' => (new moodle_url('/local/meetinghouse_transcript/extexam_bulk.php'))->out(false),
    'class' => 'd-flex flex-wrap gap-2 align-items-end mb-4']);
echo html_writer::div(html_writer::label($str('extexam_pickexam'), 'id_pick', true, ['class' => 'form-label fw-bold'])
    . html_writer::select(
        $examgroups,
        'pick',
        $exam . ':' . $variant,
        false,
        ['id' => 'id_pick', 'class' => 'form-select']
    ));
$copts = ['' => get_string('choosedots')];
foreach ($cohorts as $c) {
    $copts[$c->id] = format_string($c->name);
}
echo html_writer::div(html_writer::label($str('extexam_pickcohort'), 'id_cohortid', true, ['class' => 'form-label fw-bold'])
    . html_writer::select(
        $copts,
        'cohortid',
        $cohortid,
        false,
        ['id' => 'id_cohortid', 'class' => 'form-select']
    ));
if ($cohortid) {
    echo html_writer::div(html_writer::label($str('extexam_pickgroup'), 'id_groupid', true, ['class' => 'form-label fw-bold'])
        . html_writer::select(
            [0 => $str('extexam_wholecohort')] + $groups,
            'groupid',
            $groupid,
            false,
            ['id' => 'id_groupid', 'class' => 'form-select']
        ));
}
// A plain submit button applies the pickers, so they need no script.
echo html_writer::tag('button', $str('extexam_next'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

if (!$cohortid) {
    echo $OUTPUT->footer();
    exit;
}

$students = local_meetinghouse_transcript_extexam_bulk_roster($cohortid, $groupid);
if (!$students) {
    echo $OUTPUT->notification($str('extexam_nostudents'), 'info');
    echo $OUTPUT->footer();
    exit;
}
$latest = local_meetinghouse_transcript_extexam_bulk_latest($cohortid, $exam, $variant);

// Grid.
$formurl = new moodle_url($pageurl, ['action' => 'save']);
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $formurl->out(false), 'class' => 'extexam-grid-form']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
if (count($students) > 10) {
    echo html_writer::empty_tag('input', ['type' => 'search', 'class' => 'form-control form-control-sm mb-2',
        'placeholder' => $str('extexam_namefilter'), 'id' => 'extexam-grid-filter',
        'data-mh-filter' => '.extexam-grid tbody tr', 'style' => 'max-width:20rem']);
}
$head = [$str('extexam_student'), $str('extexam_col_status'), $str('extexam_col_date'), $str('extexam_col_delivery')];
if ($isielts) {
    $head[] = $str('extexam_col_center');
}
foreach ($parts as $p) {
    $head[] = get_string_manager()->string_exists('extexam_partshort_' . $p, $component)
        ? html_writer::span($str('extexam_partshort_' . $p), '', ['title' => $str('extexam_part_' . $p)]) : s($p);
}
array_push(
    $head,
    $str('extexam_col_overall'),
    $str('extexam_col_reportref'),
    $str('extexam_col_notes'),
    $str('extexam_col_verification'),
    $str('extexam_col_newsitting')
);

echo '<div class="table-responsive"><table class="table table-sm table-bordered align-middle extexam-grid">'
    . '<thead class="table-light"><tr>';
foreach ($head as $h) {
    echo '<th class="small">' . $h . '</th>';
}
echo '</tr></thead><tbody>';

$input = fn(string $name, string $value, int $size = 5, string $extra = '') =>
    '<input type="text" class="form-control form-control-sm" name="' . s($name) . '" value="' . s($value)
    . '" size="' . $size . '" ' . $extra . '>';
foreach ($students as $u) {
    $r = $latest[$u->id] ?? null;
    $scores = $r ? D::scores($r) : [];
    $n = 'row[' . (int) $u->id . ']';
    $status = $r->status ?? 'taken';
    echo '<tr>';
    echo '<td class="small">' . s(fullname($u))
        . ($u->idnumber !== '' ? '<br><span class="text-muted">' . s($u->idnumber) . '</span>' : '')
        . (!empty($u->native_name) ? '<br><span class="text-muted" dir="auto">' . s($u->native_name) . '</span>' : '')
        . '</td>';
    echo '<td>' . html_writer::select(
        ['taken' => $str('extexam_status_taken'), 'awaiting' => $str('extexam_status_awaiting'),
        'not_taken' => $str('extexam_status_not_taken')],
        $n . '[status]',
        $status,
        false,
        ['class' => 'form-select form-select-sm', 'data-role' => 'status']
    )
        . $input($n . '[reason]', (string) ($r->reason ?? ''), 12, 'data-when="not_taken" placeholder="'
            . s($str('extexam_field_reason')) . '"') . '</td>';
    echo '<td><input type="date" class="form-control form-control-sm" name="' . $n . '[testdate]" value="'
        . s($r ? D::date_iso($r) : '') . '" data-role="date"></td>';
    echo '<td>' . html_writer::select(
        ['paper' => $str('extexam_delivery_paper'), 'computer' => $str('extexam_delivery_computer'),
        'online' => $str('extexam_delivery_online')],
        $n . '[delivery]',
        (string) ($r->delivery ?? ''),
        ['' => '-'],
        ['class' => 'form-select form-select-sm', 'data-role' => 'delivery']
    ) . '</td>';
    if ($isielts) {
        $cmode = ($r->center ?? '') === 'home' ? 'home' : (!empty($r->center) ? 'other' : '');
        echo '<td>' . html_writer::select(
            ['home' => $str('extexam_center_home'), 'other' => $str('extexam_center_other')],
            $n . '[centermode]',
            $cmode,
            ['' => '-'],
            ['class' => 'form-select form-select-sm']
        )
            . $input(
                $n . '[centernumber]',
                $cmode === 'other' ? (string) $r->center : '',
                8,
                'placeholder="' . s($str('extexam_center_number')) . '"'
            ) . '</td>';
    }
    foreach ($parts as $p) {
        $value = isset($scores[$p]) ? (is_numeric($scores[$p]) ? D::num($scores[$p]) : (string) $scores[$p]) : '';
        if (in_array($p, $cefrparts, true)) {
            $levels = ['A1', 'A2', 'B1', 'B2', 'C1', 'C2'];
            echo '<td>' . html_writer::select(
                array_combine($levels, $levels),
                $n . '[part_' . $p . ']',
                $value,
                ['' => '-'],
                ['class' => 'form-select form-select-sm']
            ) . '</td>';
        } else {
            echo '<td>' . $input($n . '[part_' . $p . ']', $value, 4, 'data-part="1"') . '</td>';
        }
    }
    if ($overallauto) {
        echo '<td class="text-center fw-bold" data-role="overall">' . s($r ? D::num($r->overall) : '') . '</td>';
    } else {
        echo '<td>' . $input($n . '[overall]', $r ? D::num($r->overall) : '', 5) . '</td>';
    }
    echo '<td>' . $input($n . '[reportref]', (string) ($r->reportref ?? ''), 10) . '</td>';
    echo '<td>' . $input($n . '[notes]', (string) ($r->notes ?? ''), 12) . '</td>';
    echo '<td class="small">' . ($r ? html_writer::link(new moodle_url(
        '/local/meetinghouse_transcript/extexams.php',
        ['userid' => $u->id]
    ), s(D::state_label($r))) : '') . '</td>';
    echo '<td class="text-center"><input type="checkbox" name="' . $n . '[newsitting]" value="1"'
        . ($r ? '' : ' disabled') . '></td>';
    echo '</tr>';
}
echo '</tbody></table></div>';
echo html_writer::div(
    html_writer::tag('button', $str('extexam_grid_save'), ['type' => 'submit', 'class' => 'btn btn-primary']) . ' '
    . html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/extexams.php', ['cohortid' => $cohortid]),
        get_string('cancel'),
        ['class' => 'btn btn-secondary']
    ),
    'mt-3'
);
echo html_writer::end_tag('form');

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
$PAGE->requires->js_call_amd('local_meetinghouse_transcript/extexam_grid', 'init', [$overallauto]);
echo $OUTPUT->footer();
