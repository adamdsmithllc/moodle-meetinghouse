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
 * English exams register: results of English exams taken elsewhere.
 *
 * One page, three views:
 *   no parameters   cohort picker and student search
 *   ?userid=N       one student's results, history and timeline
 *   ?cohortid=N     one cohort, tabs Results and Progress
 * Any view with &download=csv or &download=excel downloads its rows.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\extexam\progress;
use local_meetinghouse_transcript\extexam\timing;
use local_meetinghouse_transcript\output\extexam_display as D;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewextexams', $context);

$userid   = optional_param('userid', 0, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$tab      = optional_param('tab', 'results', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);
$q        = optional_param('q', '', PARAM_TEXT);
$fexam    = optional_param('exam', '', PARAM_ALPHANUMEXT);
$fstate   = optional_param('state', '', PARAM_ALPHA);
$fnone    = optional_param('noresults', 0, PARAM_BOOL);
$dismiss  = optional_param('dismissmigration', 0, PARAM_BOOL);

$component = 'local_meetinghouse_transcript';
// Strings about the second mark name its verifier through {$a}.
$str = fn(string $k, $a = null) => get_string(
    $k,
    $component,
    $a ?? \local_meetinghouse_transcript\extexam\verification::verifier_name()
);

$params = array_filter(['userid' => $userid, 'cohortid' => $cohortid,
    'tab' => $tab !== 'results' ? $tab : null, 'exam' => $fexam ?: null,
    'state' => $fstate ?: null, 'noresults' => $fnone ?: null]);
$pageurl = new moodle_url('/local/meetinghouse_transcript/extexams.php', $params);
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($str('extexam_register'));
$PAGE->set_heading($str('extexam_register'));

if (school_scope::is_empty()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Another school's student or cohort must look exactly like one that does not exist.
if (
    $userid && (!school_scope::can_see_user($userid)
        || !($student = $DB->get_record('user', ['id' => $userid, 'deleted' => 0])))
) {
    throw new moodle_exception('extexam_unknownuser', $component);
}
if (
    $cohortid && (!school_scope::can_see_cohort($cohortid)
        || !($cohort = $DB->get_record('cohort', ['id' => $cohortid])))
) {
    throw new moodle_exception('extexam_unknownuser', $component);
}

$canmanage = has_capability('local/meetinghouse_transcript:manageextexams', $context);
$canverifycenter = has_capability('local/meetinghouse_transcript:verifyextexamcenter', $context);
$canverifynet = is_siteadmin() || has_capability('local/meetinghouse_transcript:verifyextexamnet', $context);
// Report numbers identify a person at the exam owner, so view-only staff never get them.
$seesref = $canmanage || $canverifycenter || $canverifynet;

if ($dismiss && is_siteadmin() && confirm_sesskey()) {
    set_user_preference('local_meetinghouse_transcript_extexam_migdismissed', 1);
    redirect(new moodle_url('/local/meetinghouse_transcript/extexams.php'));
}

/**
 * One student's name and ID number, for headings and downloads.
 *
 * @param stdClass $u User record
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_student_name(stdClass $u): string {
    return fullname($u);
}

/**
 * The download row for one result, columns of 5.3.
 *
 * @param stdClass $row Result row
 * @param array $users Users keyed by id
 * @param array $cohorts Cohorts keyed by id
 * @param bool $seesref Whether the viewer sees the report reference
 * @return array
 */
function local_meetinghouse_transcript_extexam_page_download_row(
    stdClass $row,
    array $users,
    array $cohorts,
    bool $seesref
): array {
    $u = $users[$row->userid] ?? null;
    $w = D::when($row);
    $by = fn($id) => ($id === null || $id === '') ? '' : D::marker_name((int) $id);
    $on = fn($t) => empty($t) ? '' : userdate((int) $t, '%Y-%m-%d');
    $method = fn($m) => $m ? get_string('extexam_method_' . $m, 'local_meetinghouse_transcript') : '';
    $out = [
        $u ? fullname($u) : '',
        $u->idnumber ?? '',
        isset($cohorts[$row->cohortid]) ? format_string($cohorts[$row->cohortid]->name)
            : ($row->cohortid ? '' : get_string('extexam_nocohort', 'local_meetinghouse_transcript')),
        $row->examcode === 'other' ? (string) $row->examname : catalog::label($row->examcode, null),
        $row->examvariant ? catalog::label($row->examcode, $row->examvariant) : '',
        (string) ($row->edition ?? ''),
        get_string('extexam_status_' . ($row->status ?: 'taken'), 'local_meetinghouse_transcript'),
        D::date_iso($row),
        $row->delivery ? get_string('extexam_delivery_' . $row->delivery, 'local_meetinghouse_transcript') : '',
        D::num($row->overall),
        D::parts($row),
        D::cefr_text($row, true),
        $row->cefrbasis ?? 'none',
        (!empty($row->cefrlow) && !empty($row->cefrhigh)) ? $row->cefrlow . ' - ' . $row->cefrhigh : '',
        D::num($row->gse ?? null),
        D::when_text($row),
        $w['byhand'] ? (string) ($row->timingnote ?? '') : '',
        D::state_label($row),
        $by($row->centerverifiedby ?? null), $on($row->centerverifiedtime ?? null), $method($row->centerverifymethod ?? null),
        $by($row->netverifiedby ?? null), $on($row->netverifiedtime ?? null), $method($row->netverifymethod ?? null),
        D::filecount($row),
    ];
    if ($seesref) {
        $out[] = (string) ($row->reportref ?? '');
    }
    $out[] = $by($row->enteredby ?? null);
    $out[] = $on($row->timecreated ?? null);
    $out[] = (string) ($row->notes ?? '');
    return $out;
}

/**
 * Sends the rows of the current view as CSV or Excel and stops.
 *
 * @param string $format csv or excel
 * @param string $label Label for the file name
 * @param array $rows Result rows
 * @param bool $seesref Whether the viewer sees the report reference
 * @return void
 */
function local_meetinghouse_transcript_extexam_page_download(string $format, string $label, array $rows, bool $seesref): void {
    global $DB;
    $keys = ['student', 'idnumber', 'cohort', 'exam', 'variant', 'edition', 'status', 'testdate',
        'delivery', 'overall', 'parts', 'cefr', 'cefrbasis', 'estrange', 'gse', 'when', 'byhand',
        'verification', 'centerby', 'centeron', 'centermethod', 'netby', 'neton', 'netmethod', 'files'];
    if ($seesref) {
        $keys[] = 'reportref';
    }
    array_push($keys, 'enteredby', 'enteredon', 'notes');
    $columns = [];
    foreach ($keys as $k) {
        $columns[$k] = $k === 'student' ? get_string('extexam_student', 'local_meetinghouse_transcript')
            : ($k === 'idnumber' ? get_string('extexam_idnumber', 'local_meetinghouse_transcript')
            : get_string(
                'extexam_col_' . $k,
                'local_meetinghouse_transcript',
                \local_meetinghouse_transcript\extexam\verification::verifier_name()
            ));
    }
    $userids = array_unique(array_map(fn($r) => (int) $r->userid, $rows));
    $users = $userids ? $DB->get_records_list('user', 'id', $userids) : [];
    $cohortids = array_filter(array_unique(array_map(fn($r) => (int) $r->cohortid, $rows)));
    $cohorts = $cohortids ? $DB->get_records_list('cohort', 'id', $cohortids, '', 'id, name') : [];
    $data = array_map(fn($r) => local_meetinghouse_transcript_extexam_page_download_row($r, $users, $cohorts, $seesref), $rows);
    $filename = 'english-exams-' . clean_filename(core_text::strtolower(str_replace(' ', '-', $label)))
        . '-' . date('Ymd');
    \core\dataformat::download_data($filename, $format, $columns, new ArrayIterator($data));
    die();
}

// One student.
if ($userid) {
    $rows = register::rows_for_user($userid, 'staff');
    if ($download === 'csv' || $download === 'excel') {
        local_meetinghouse_transcript_extexam_page_download($download, fullname($student), $rows, $seesref);
    }
    $PAGE->navbar->add($str('extexam_register'), new moodle_url('/local/meetinghouse_transcript/extexams.php'));
    $PAGE->navbar->add(fullname($student));
    echo $OUTPUT->header();
    echo $OUTPUT->heading(s(fullname($student)));

    $studentcohorts = $DB->get_records_sql(
        "SELECT c.id, c.name FROM {cohort} c JOIN {cohort_members} cm ON cm.cohortid = c.id
          WHERE cm.userid = :u ORDER BY c.name",
        ['u' => $userid]
    );
    $studentcohorts = school_scope::filter_cohorts($studentcohorts);
    $lines = [];
    if (trim((string) $student->idnumber) !== '') {
        $lines[] = s($str('extexam_idnumber')) . ': ' . s($student->idnumber);
    }
    $lines[] = s($str('extexam_cohorts')) . ': ' . ($studentcohorts
        ? implode(', ', array_map(fn($c) => html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/extexams.php',
            ['cohortid' => $c->id]
        ), format_string($c->name)), $studentcohorts))
        : s($str('extexam_nocohort')));
    foreach ($studentcohorts as $c) {
        $lines[] = s(local_meetinghouse_transcript_extexam_page_window_line($userid, (int) $c->id, format_string($c->name)));
    }
    echo html_writer::div(implode('<br>', $lines), 'mb-3');

    if (!$rows) {
        echo $OUTPUT->notification($str('extexam_noresults'), 'info');
    } else {
        echo local_meetinghouse_transcript_extexam_page_results_table($rows, $canmanage);
    }

    $buttons = [];
    if ($canmanage) {
        $buttons[] = html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/extexam_edit.php',
            ['userid' => $userid]
        ), $str('extexam_add'), ['class' => 'btn btn-primary']);
        $firstcohort = $studentcohorts ? (int) array_key_first($studentcohorts) : 0;
        $buttons[] = html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/extexam_bulk.php',
            array_filter(['cohortid' => $firstcohort])
        ), $str('extexam_grid'), ['class' => 'btn btn-secondary']);
    }
    foreach (['csv', 'excel'] as $fmt) {
        $buttons[] = html_writer::link(
            new moodle_url($pageurl, ['download' => $fmt]),
            $str('extexam_download_' . $fmt),
            ['class' => 'btn btn-outline-secondary']
        );
    }
    echo html_writer::div(implode(' ', $buttons), 'd-flex flex-wrap gap-2 my-3');

    if (class_exists('\local_meetinghouse_transcript\extexam\progress')) {
        echo $OUTPUT->heading($str('extexam_timeline'), 3);
        echo local_meetinghouse_transcript_extexam_page_timeline(progress::timeline($userid));
    }
    if ($canmanage) {
        echo $OUTPUT->heading($str('extexam_history'), 3);
        echo local_meetinghouse_transcript_extexam_page_history($userid, $rows);
    }
    echo html_writer::div(s($str('extexam_estimate_help')), 'small text-muted mt-3');
    echo $OUTPUT->footer();
    exit;
}

// One cohort.
if ($cohortid) {
    $filters = array_filter(['examcode' => $fexam ?: null, 'state' => $fstate ?: null]);
    $rows = register::rows_for_cohort($cohortid, $filters);
    if ($download === 'csv' || $download === 'excel') {
        local_meetinghouse_transcript_extexam_page_download($download, $cohort->name, $rows, $seesref);
    }
    $PAGE->navbar->add($str('extexam_register'), new moodle_url('/local/meetinghouse_transcript/extexams.php'));
    $PAGE->navbar->add(format_string($cohort->name));
    echo $OUTPUT->header();
    echo $OUTPUT->heading(format_string($cohort->name));

    $tabs = [];
    foreach (['results', 'progress'] as $t) {
        $tabs[] = new tabobject($t, new moodle_url(
            '/local/meetinghouse_transcript/extexams.php',
            ['cohortid' => $cohortid, 'tab' => $t]
        ), $str('extexam_tab_' . $t));
    }
    echo $OUTPUT->tabtree($tabs, $tab === 'progress' ? 'progress' : 'results');

    if ($tab === 'progress') {
        echo local_meetinghouse_transcript_extexam_page_cohort_progress(
            class_exists('\\local_meetinghouse_transcript\\extexam\\progress') ? progress::cohort($cohortid) : [],
            $cohortid
        );
        echo $OUTPUT->footer();
        exit;
    }

    // Filters.
    $examopts = ['' => $str('extexam_filter_any')];
    foreach (catalog::exams() as $code => $def) {
        $examopts[$code] = catalog::label($code, null);
    }
    $stateopts = ['' => $str('extexam_filter_any'), 'none' => $str('extexam_filter_none'),
        'centermissing' => $str('extexam_filter_centermissing'),
        'netmissing' => $str('extexam_filter_netmissing'), 'both' => $str('extexam_filter_both')];
    echo html_writer::start_tag('form', ['method' => 'get', 'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cohortid', 'value' => $cohortid]);
    echo html_writer::div(html_writer::label($str('extexam_filter_exam'), 'id_fexam', true, ['class' => 'form-label small'])
        . html_writer::select($examopts, 'exam', $fexam, false, ['id' => 'id_fexam', 'class' => 'form-select form-select-sm']));
    echo html_writer::div(html_writer::label($str('extexam_filter_state'), 'id_fstate', true, ['class' => 'form-label small'])
        . html_writer::select($stateopts, 'state', $fstate, false, ['id' => 'id_fstate', 'class' => 'form-select form-select-sm']));
    echo html_writer::div(
        html_writer::checkbox('noresults', 1, (bool) $fnone, ' ' . $str('extexam_filter_noresults')),
        'form-check pb-1'
    );
    echo html_writer::tag('button', $str('extexam_filter_apply'), ['type' => 'submit', 'class' => 'btn btn-sm btn-secondary']);
    echo html_writer::end_tag('form');

    $members = $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                u.alternatename, u.idnumber
           FROM {user} u JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :c
          WHERE u.deleted = 0
       ORDER BY u.firstname, u.lastname",
        ['c' => $cohortid]
    );
    $byuser = [];
    foreach ($rows as $r) {
        $byuser[(int) $r->userid][D::when($r)['code']][] = $r;
    }
    // Unfiltered rows give the summary, so it does not shrink as filters narrow the table.
    $all = $filters ? register::rows_for_cohort($cohortid, []) : $rows;
    $sum = ['students' => count($members), 'withbefore' => 0, 'withlater' => 0, 'verified' => 0, 'both' => 0];
    $seen = [];
    foreach ($all as $r) {
        $code = D::when($r)['code'];
        $uid = (int) $r->userid;
        if ($code === 'before' && empty($seen[$uid]['b'])) {
            $seen[$uid]['b'] = true;
            $sum['withbefore']++;
        }
        if (($code === 'during' || $code === 'after') && empty($seen[$uid]['l'])) {
            $seen[$uid]['l'] = true;
            $sum['withlater']++;
        }
        $state = D::state($r);
        if ($state !== 'none') {
            $sum['verified']++;
        }
        if ($state === 'both') {
            $sum['both']++;
        }
    }
    echo html_writer::tag('p', s($str('extexam_summary', (object) $sum)), ['class' => 'text-muted']);

    if (count($members) > 10) {
        echo html_writer::empty_tag('input', ['type' => 'search', 'class' => 'form-control form-control-sm mb-2',
            'placeholder' => $str('extexam_namefilter'), 'data-mh-filter' => '.extexam-cohort tbody tr',
            'style' => 'max-width:20rem']);
    }
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-bordered extexam-cohort';
    $table->head = [$str('extexam_student'), $str('extexam_idnumber'), $str('extexam_when_before'),
        $str('extexam_when_during'), $str('extexam_when_after'), $str('extexam_when_unknown')];
    foreach ($members as $m) {
        $has = isset($byuser[$m->id]);
        if ($fnone && $has) {
            continue;
        }
        if (!$fnone && $filters && !$has) {
            continue;
        }
        $cells = [html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/extexams.php', ['userid' => $m->id]),
            s(fullname($m))
        ), s($m->idnumber)];
        foreach (['before', 'during', 'after', 'unknown'] as $code) {
            $chips = array_map(
                fn($r) => html_writer::span(s(D::chip($r)), 'badge bg-light text-dark border text-wrap'),
                $byuser[$m->id][$code] ?? []
            );
            $cells[] = implode(' ', $chips);
        }
        $table->data[] = $cells;
    }
    echo $table->data ? html_writer::table($table) : $OUTPUT->notification($str('extexam_nostudents'), 'info');

    $buttons = [];
    if ($canmanage) {
        $buttons[] = html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/extexam_bulk.php',
            ['cohortid' => $cohortid]
        ), $str('extexam_grid'), ['class' => 'btn btn-secondary']);
    }
    foreach (['csv', 'excel'] as $fmt) {
        $buttons[] = html_writer::link(
            new moodle_url($pageurl, ['download' => $fmt]),
            $str('extexam_download_' . $fmt),
            ['class' => 'btn btn-outline-secondary']
        );
    }
    echo html_writer::div(implode(' ', $buttons), 'd-flex flex-wrap gap-2 my-3');
    $PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
    echo $OUTPUT->footer();
    exit;
}

// Start: cohort picker and student search.
echo $OUTPUT->header();

if (is_siteadmin() && !get_user_preferences('local_meetinghouse_transcript_extexam_migdismissed', 0)) {
    $mig = get_config('local_meetinghouse_transcript', 'extexam_migration');
    $mig = $mig ? json_decode($mig) : null;
    if ($mig) {
        $a = (object) [
            'date' => userdate((int) ($mig->time ?? 0), get_string('strftimedate', 'langconfig')),
            'ielts' => (int) ($mig->ielts_copied ?? 0),
            'alcpt' => (int) ($mig->profile_alcpt ?? 0),
            'step' => (int) ($mig->profile_step ?? 0),
            'text' => (int) ($mig->profile_text ?? 0),
            'nocohort' => (int) ($mig->profile_nocohort ?? 0),
        ];
        $dismissurl = new moodle_url(
            '/local/meetinghouse_transcript/extexams.php',
            ['dismissmigration' => 1, 'sesskey' => sesskey()]
        );
        echo $OUTPUT->notification(s($str('extexam_migration', $a)) . ' '
            . html_writer::link($dismissurl, $str('extexam_migration_dismiss')), 'info', false);
    }
}

$cohorts = school_scope::cohorts('id, name');
echo html_writer::start_tag('form', ['method' => 'get', 'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3']);
$copts = ['' => get_string('choosedots')];
foreach ($cohorts as $c) {
    $copts[$c->id] = format_string($c->name);
}
echo html_writer::div(html_writer::label($str('extexam_pickcohort'), 'id_cohortid', true, ['class' => 'form-label fw-bold'])
    . html_writer::select($copts, 'cohortid', 0, false, ['id' => 'id_cohortid', 'class' => 'form-select']));
// A plain submit button opens the cohort, so the picker needs no script.
echo html_writer::tag('button', $str('extexam_next'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

echo html_writer::start_tag('form', ['method' => 'get', 'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3']);
echo html_writer::div(html_writer::label($str('extexam_searchstudent'), 'id_q', true, ['class' => 'form-label fw-bold'])
    . html_writer::empty_tag('input', ['type' => 'search', 'name' => 'q', 'id' => 'id_q', 'value' => $q,
        'class' => 'form-control']));
echo html_writer::tag('button', $str('extexam_search'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
echo html_writer::end_tag('form');

if (trim($q) !== '') {
    $like = '%' . $DB->sql_like_escape(trim($q)) . '%';
    [$scopesql, $scopeparams] = school_scope::user_in_sql('u.id', 'xq');
    $where = [$DB->sql_like($DB->sql_concat('u.firstname', "' '", 'u.lastname'), ':q1', false)
        . ' OR ' . $DB->sql_like('u.idnumber', ':q2', false)];
    $sql = "SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                   u.alternatename, u.idnumber
              FROM {user} u
             WHERE u.deleted = 0 AND (" . $where[0] . ")"
        . ($scopesql ? " AND {$scopesql}" : '')
        . " ORDER BY u.firstname, u.lastname";
    $found = $DB->get_records_sql($sql, array_merge(['q1' => $like, 'q2' => $like], $scopeparams), 0, 100);
    if (!$found) {
        echo $OUTPUT->notification($str('extexam_nostudents'), 'info');
    } else {
        $items = [];
        foreach ($found as $u) {
            $items[] = html_writer::link(new moodle_url(
                '/local/meetinghouse_transcript/extexams.php',
                ['userid' => $u->id]
            ), s(fullname($u))) . ($u->idnumber !== '' ? ' (' . s($u->idnumber) . ')' : '');
        }
        echo html_writer::alist($items);
    }
}
echo $OUTPUT->footer();

// Rendering helpers.

/**
 * "Program dates used" for one cohort of the student (3.5).
 *
 * @param int $userid Student user id
 * @param int $cohortid Cohort id
 * @param string $cohortname Cohort name
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_window_line(int $userid, int $cohortid, string $cohortname): string {
    $c = 'local_meetinghouse_transcript';
    if (!class_exists('\local_meetinghouse_transcript\extexam\timing')) {
        return '';
    }
    $w = timing::window($userid, $cohortid);
    if (empty($w) || empty($w['start'])) {
        return get_string('extexam_window_none', $c, $cohortname);
    }
    $fmt = fn($day) => is_numeric($day)
        ? userdate((int) $day, get_string('strftimedate', 'langconfig'), core_date::get_server_timezone())
        : userdate(strtotime($day . ' 12:00 UTC'), get_string('strftimedate', 'langconfig'), 'UTC');
    $basis = get_string('extexam_windowbasis_' . ($w['basis'] ?? 'program'), $c);
    $a = (object) ['start' => $fmt($w['start']), 'end' => empty($w['end']) ? '' : $fmt($w['end']), 'basis' => $basis];
    return $cohortname . ': ' . get_string(empty($w['end']) ? 'extexam_window_open' : 'extexam_window', $c, $a);
}

/**
 * The results table of one student (5.3).
 *
 * @param array $rows Result rows
 * @param bool $canmanage Whether the viewer may manage results
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_results_table(array $rows, bool $canmanage): string {
    $c = 'local_meetinghouse_transcript';
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-bordered align-middle';
    $table->head = array_map(
        fn($k) => get_string('extexam_col_' . $k, $c),
        ['date', 'exam', 'score', 'parts', 'cefr', 'when', 'verification', 'report', 'actions']
    );
    foreach ($rows as $row) {
        $actions = [];
        $editurl = new moodle_url('/local/meetinghouse_transcript/extexam_edit.php', ['id' => $row->id]);
        if ($canmanage) {
            $actions[] = html_writer::link($editurl, get_string('edit'));
            $actions[] = html_writer::link(new moodle_url($editurl, ['delete' => 1]), get_string('delete'));
        }
        $hasfile = D::filecount($row) > 0;
        $state = D::state($row);
        foreach (['center', 'net'] as $kind) {
            $placed = !empty($row->{$kind . 'verifiedby'});
            $allowed = local_meetinghouse_transcript\extexam\verification::can_mark($row, $kind);
            if (!$placed && $hasfile && $allowed === null) {
                $actions[] = html_writer::link(
                    new moodle_url($editurl, ['verify' => $kind]),
                    get_string(
                        'extexam_verify_' . $kind,
                        $c,
                        \local_meetinghouse_transcript\extexam\verification::verifier_name()
                    ),
                    ['class' => 'btn btn-sm btn-outline-success']
                );
            } else if ($placed && local_meetinghouse_transcript\extexam\verification::can_unmark($row, $kind) === null) {
                $actions[] = html_writer::link(
                    new moodle_url($editurl, ['verify' => $kind, 'unmark' => 1]),
                    get_string(
                        'extexam_unverify_' . $kind,
                        $c,
                        \local_meetinghouse_transcript\extexam\verification::verifier_name()
                    ),
                    ['class' => 'small']
                );
            }
        }
        $table->data[] = [
            s(D::date($row)),
            s(D::exam_label($row)),
            s(D::score($row)),
            s(D::parts($row)),
            D::cefr_html($row, true),
            D::when_html($row, true),
            D::state_html($row, true),
            D::files_html($row, D::can_open_files($row)),
            implode('<br>', $actions),
        ];
    }
    return html_writer::table($table);
}

/**
 * The student's log, newest first, limited to results the viewer may see.
 *
 * @param int $userid Student user id
 * @param array $rows Result rows the viewer may see
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_history(int $userid, array $rows): string {
    global $DB;
    $c = 'local_meetinghouse_transcript';
    $logs = register::history($userid);
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm';
    $table->head = [get_string('extexam_col_time', $c), get_string('extexam_col_action', $c),
        get_string('extexam_col_actor', $c), get_string('extexam_col_exam', $c), ''];
    foreach ($logs as $log) {
        $detail = json_decode((string) $log->detail, true) ?: [];
        $label = get_string_manager()->string_exists('extexam_log_' . $log->action, $c)
            ? get_string(
                'extexam_log_' . $log->action,
                $c,
                \local_meetinghouse_transcript\extexam\verification::verifier_name()
            ) : $log->action;
        $table->data[] = [
            userdate((int) $log->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
            s($label),
            s(D::marker_name((int) $log->actorid)),
            '#' . (int) $log->examid,
            html_writer::tag('small', s(local_meetinghouse_transcript_extexam_page_log_detail($detail))),
        ];
    }
    return $table->data ? html_writer::table($table) : html_writer::tag(
        'p',
        get_string('extexam_log_none', $c),
        ['class' => 'text-muted']
    );
}

/**
 * The detail of a log entry in one line: "overall: 6.0 to 6.5; reason: ...".
 *
 * @param array $detail Log entry detail
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_log_detail(array $detail): string {
    $bits = [];
    foreach ($detail as $field => $value) {
        if ($field === 'row' || $field === 'snapshot') {
            continue;
        }
        if (is_array($value) && array_key_exists('old', $value) && array_key_exists('new', $value)) {
            $old = is_scalar($value['old']) || $value['old'] === null ? (string) $value['old'] : json_encode($value['old']);
            $new = is_scalar($value['new']) || $value['new'] === null ? (string) $value['new'] : json_encode($value['new']);
            $bits[] = "{$field}: {$old} > {$new}";
        } else if (is_scalar($value)) {
            $bits[] = "{$field}: {$value}";
        }
    }
    return core_text::substr(implode('; ', $bits), 0, 400);
}

/**
 * A Y-m-d day as "14 September 2026", the same for every reader.
 *
 * @param string|null $day Day as Y-m-d
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_day(?string $day): string {
    if (empty($day)) {
        return get_string('extexam_date_none', 'local_meetinghouse_transcript');
    }
    $t = strtotime($day . ' 12:00 UTC');
    // Read in UTC so the day is the same for every reader; the month name
    // follows the reader's language.
    return $t === false ? s($day) : userdate($t, get_string('strftimedate', 'langconfig'), 'UTC');
}

/**
 * A CEFR badge in the suite's colors.
 *
 * @param string $level CEFR level
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_badge(string $level): string {
    if ($level === '') {
        return '';
    }
    // The "Above B2" level has its own colors; "Below B1" and "C1 or above" take their level's.
    $key = strpos($level, 'Above ') === 0 ? $level : explode(' ', preg_replace('/^Below /', '', $level))[0];
    $style = class_exists('\local_meetinghouse_core\cefr_mapper')
        ? \local_meetinghouse_core\cefr_mapper::band_style($key) : '';
    return html_writer::span(s($level), 'badge', ['style' => $style]);
}

/**
 * The timeline of 6.2: exams, placement sittings and the program window, in date order.
 *
 * @param array $items Timeline items
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_timeline(array $items): string {
    $c = 'local_meetinghouse_transcript';
    if (!$items) {
        return html_writer::tag('p', get_string('extexam_noresults', $c), ['class' => 'text-muted']);
    }
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm';
    $table->head = [get_string('extexam_col_date', $c), get_string('extexam_col_exam', $c),
        get_string('extexam_col_score', $c), get_string('extexam_col_cefr', $c), get_string('extexam_col_when', $c), ''];
    foreach ($items as $it) {
        $it = (array) $it;
        $kind = $it['kind'] ?? '';
        $level = (string) ($it['level'] ?? '');
        $flags = array_map(fn($f) => html_writer::div(
            s(is_array($f) ? ($f['detail'] ?? '') : (string) $f),
            'small text-warning'
        ), (array) ($it['flags'] ?? []));
        if (in_array($kind, ['start', 'end', 'running'], true)) {
            $key = ['start' => 'extexam_tl_started', 'end' => 'extexam_tl_ended', 'running' => 'extexam_tl_running'][$kind];
            $table->data[] = [$kind === 'running' ? '' : local_meetinghouse_transcript_extexam_page_day($it['date'] ?? null),
                html_writer::tag('em', s(get_string($key, $c) . ': ' . ($it['label'] ?? ''))), '', '', '', ''];
            continue;
        }
        if ($kind === 'sitting') {
            $purpose = $it['when'] ?? null;
            $what = get_string($purpose === 'entry' ? 'extexam_tl_entry' : ($purpose === 'exit' ? 'extexam_tl_exit'
                : 'extexam_tl_sitting'), $c);
            $cefr = local_meetinghouse_transcript_extexam_page_badge($level);
            if (!empty($it['estimate']) && $it['estimate'] !== $level) {
                $cefr .= html_writer::div(s(get_string('estimatelevel', 'mhcat', $it['estimate'])), 'small text-muted');
            }
            $score = ($it['score'] ?? '') !== '' && $it['score'] !== null
                ? get_string('extexam_col_gse', $c) . ' ' . $it['score'] . (!empty($it['range']) ? ' (' . $it['range'] . ')' : '')
                : '';
            $table->data[] = [local_meetinghouse_transcript_extexam_page_day($it['date'] ?? null),
                s($what . ': ' . ($it['label'] ?? '')), s($score),
                $cefr, '', implode('', $flags)];
            continue;
        }
        $cefr = local_meetinghouse_transcript_extexam_page_badge($level);
        if (($it['basis'] ?? '') === 'estimate') {
            $line = !empty($it['low']) && !empty($it['high'])
                ? get_string('extexam_estimate_range', $c, (object) ['cefr' => $level, 'low' => $it['low'], 'high' => $it['high']])
                : get_string('extexam_estimate', $c, $level);
            $cefr .= html_writer::div(s($line), 'small text-muted');
        }
        $when = !empty($it['when']) ? get_string('extexam_when_' . $it['when'], $c) : '';
        if (!empty($it['byhand'])) {
            $when .= ' (' . get_string('extexam_when_byhand', $c) . ')';
        }
        $table->data[] = [local_meetinghouse_transcript_extexam_page_day($it['date'] ?? null),
            s($it['label'] ?? ''), s((string) ($it['score'] ?? '')),
            $cefr, s($when), implode('', $flags)];
    }
    return html_writer::table($table);
}

/**
 * The Progress tab of one cohort (6.2).
 *
 * @param array $data Cohort progress with rows and summary
 * @param int $cohortid Cohort id
 * @return string
 */
function local_meetinghouse_transcript_extexam_page_cohort_progress(array $data, int $cohortid): string {
    global $DB;
    $c = 'local_meetinghouse_transcript';
    $rows = $data['rows'] ?? [];
    $sum = $data['summary'] ?? null;
    $out = '';
    if ($sum) {
        $out .= html_writer::tag('p', s(get_string('extexam_prog_summary', $c, (object) [
            'both' => (int) ($sum['withboth'] ?? 0),
            'situp' => (int) ($sum['sitting']['up'] ?? 0), 'sitsame' => (int) ($sum['sitting']['same'] ?? 0),
            'sitdown' => (int) ($sum['sitting']['down'] ?? 0),
            'examup' => (int) ($sum['exam']['up'] ?? 0), 'examsame' => (int) ($sum['exam']['same'] ?? 0),
            'examdown' => (int) ($sum['exam']['down'] ?? 0),
        ])), ['class' => 'text-muted']);
    }
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-bordered';
    $table->head = [get_string('extexam_student', $c), get_string('extexam_prog_earlier', $c),
        get_string('extexam_prog_entry', $c), get_string('extexam_prog_exit', $c), get_string('extexam_prog_later', $c),
        get_string('extexam_prog_sitchange', $c), get_string('extexam_prog_examchange', $c)];
    $exam = fn($r) => $r ? s(D::exam_label($r) . ' ' . D::num($r->overall, D::definition($r)['step'] ?? null)) . ' '
        . D::cefr_html($r, true)
        . html_writer::div(s(D::date($r)), 'small text-muted') : '';
    $sitting = function ($st): string {
        if (!$st) {
            return '';
        }
        $st = (array) $st;
        // Past the ceiling staff see the estimate itself as well (ruling N1).
        $est = (string) ($st['estimate'] ?? '');
        $estline = $est !== '' && $est !== (string) ($st['label'] ?? '')
            ? html_writer::div(s(get_string('estimatelevel', 'mhcat', $est)), 'small text-muted') : '';
        return local_meetinghouse_transcript_extexam_page_badge((string) ($st['label'] ?? ''))
            . (($st['gse'] ?? null) !== null ? ' ' . s($st['gse']) : '')
            . $estline
            . html_writer::div(s(userdate((int) $st['time'], get_string('strftimedate', 'langconfig'))), 'small text-muted');
    };
    $change = fn($v) => $v === null ? '' : (($v > 0 ? '+' : '') . (int) $v);
    foreach ($rows as $uid => $r) {
        $r = (object) $r;
        $table->data[] = [
            html_writer::link(
                new moodle_url('/local/meetinghouse_transcript/extexams.php', ['userid' => $uid]),
                s(fullname($r->user))
            ),
            $exam($r->earlier), $sitting($r->entry), $sitting($r->exit), $exam($r->later),
            $change($r->sittingchange), $change($r->examchange),
        ];
    }
    $out .= $table->data ? html_writer::table($table)
        : html_writer::tag('p', get_string('extexam_nostudents', $c), ['class' => 'text-muted']);
    // Judging a sitting change against measurement error stays on the placement test's progress page.
    $cms = $DB->get_records_sql(
        "SELECT DISTINCT cm.id, c.fullname, a.name
           FROM {course_modules} cm
           JOIN {modules} m ON m.id = cm.module AND m.name = 'mhcat'
           JOIN {mhcat} a ON a.id = cm.instance
           JOIN {course} c ON c.id = cm.course
           JOIN {enrol} e ON e.courseid = c.id
           JOIN {user_enrolments} ue ON ue.enrolid = e.id
           JOIN {cohort_members} chm ON chm.userid = ue.userid AND chm.cohortid = :c
          WHERE cm.deletioninprogress = 0
       ORDER BY c.fullname, a.name",
        ['c' => $cohortid]
    );
    $links = [];
    foreach ($cms as $cm) {
        $links[] = html_writer::link(
            new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id, 'cohortid' => $cohortid]),
            get_string('extexam_prog_netcat', $c, format_string($cm->fullname) . ': ' . format_string($cm->name))
        );
    }
    if ($links) {
        $out .= html_writer::alist($links);
    }
    return $out;
}
