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
 * Results report for one CAT Quiz activity.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');
require_once($CFG->libdir . '/csvlib.class.php');

$id       = required_param('id', PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$action   = optional_param('action', '', PARAM_ALPHA);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$sortcol  = optional_param('sortcol', 'date', PARAM_ALPHANUMEXT);
$sortdir  = optional_param('sortdir', 'desc', PARAM_ALPHA);
$viewmode = optional_param('viewmode', 'individual', PARAM_ALPHA);
$hidecols = preg_replace('/[^a-z0-9,]/', '', optional_param('hidecols', '', PARAM_RAW));

$cm     = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat  = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:viewallresults', $context);

/**
 * Effort level for an attempt: stored at closing, or worked out now for
 * attempts closed before the level was stored.
 *
 * @param stdClass $mhcat
 * @param stdClass $a
 * @param array $responses
 * @return stdClass
 */
function mhcat_report_effort(stdClass $mhcat, stdClass $a, array $responses): stdClass {
    $result = (object) ['level' => (string) ($a->effortlevel ?? ''), 'flags' => [], 'confidence' => null];
    $stored = isset($a->integrityflags) && $a->integrityflags !== null && $a->integrityflags !== ''
        ? json_decode($a->integrityflags, true) : null;
    if ($result->level !== '' && is_array($stored) && isset($a->confidence) && $a->confidence !== null) {
        $result->confidence = (int) $a->confidence;
        foreach ($stored as $f) {
            $result->flags[] = '[' . ($f['severity'] ?? '') . '] ' . strip_tags((string) ($f['detail'] ?? ''));
        }
        return $result;
    }
    // Attempts closed before the result was stored are analyzed on display.
    $analysis = (new \mod_mhcat\integrity_analyzer($mhcat, $a, $responses))->analyze();
    if ($result->level === '') {
        $result->level = (string) $analysis->severity;
    }
    foreach ($analysis->flags as $f) {
        $result->flags[] = '[' . $f['severity'] . '] ' . strip_tags($f['detail']);
    }
    $result->confidence = (int) $analysis->confidence;
    return $result;
}

/**
 * Whether an effort level calls for a staff check.
 *
 * @param string $level
 * @return bool
 */
function mhcat_report_needs_check(string $level): bool {
    return $level === 'medium' || $level === 'high';
}

$candelete = has_capability('mod/mhcat:deleteattempts', $context);
$cangrant  = has_capability('mod/mhcat:grantattempt', $context);
$quotas    = [];
if (!empty($mhcat->strandquotas)) {
    try {
        $quotas = \mod_mhcat\item_bank::parse_quotas($mhcat->strandquotas);
    } catch (moodle_exception $e) {
        $quotas = [];
    }
}
$strandlabels = $quotas ? \mod_mhcat\item_bank::strand_labels((int) $mhcat->id) : [];
$showstrands  = !empty($mhcat->strandcheck) && $quotas;

[$scopesql, $scopeparams] = \mod_mhcat\viewer_scope::sql($cm, $context, 'a.userid');

$deleteattempt = function (stdClass $attempt) use ($context) {
    \mod_mhcat\api::delete_attempt((int) $attempt->id, $context);
};
$scopedattempts = function (array $conditions) use ($DB, $mhcat, $scopesql, $scopeparams) {
    $where = ['a.catquizid = :catquizid', $scopesql];
    $params = ['catquizid' => $mhcat->id] + $scopeparams;
    foreach ($conditions as $field => $value) {
        $where[] = "a.$field = :c_$field";
        $params["c_$field"] = $value;
    }
    return $DB->get_records_sql('SELECT a.* FROM {mhcat_attempts} a WHERE ' . implode(' AND ', $where), $params);
};
$reporturl = new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id]);

if ($action === 'delete' && confirm_sesskey()) {
    require_capability('mod/mhcat:deleteattempts', $context);
    $attempts = $scopedattempts(['id' => required_param('attemptid', PARAM_INT)]);
    foreach ($attempts as $attempt) {
        $deleteattempt($attempt);
        \core\notification::success(get_string('attemptdeleted', 'mhcat'));
    }
    redirect($reporturl);
}
if ($action === 'deleteuser' && confirm_sesskey()) {
    require_capability('mod/mhcat:deleteattempts', $context);
    $userid = required_param('userid', PARAM_INT);
    $attempts = $scopedattempts(['userid' => $userid]);
    foreach ($attempts as $attempt) {
        $deleteattempt($attempt);
    }
    \core\notification::success(get_string('attemptsdeleted', 'mhcat', count($attempts)));
    redirect($reporturl);
}
if ($action === 'deleteall' && confirm_sesskey()) {
    require_capability('mod/mhcat:deleteattempts', $context);
    $attempts = $scopedattempts([]);
    foreach ($attempts as $attempt) {
        $deleteattempt($attempt);
    }
    \core\notification::success(get_string('allattemptsdeleted', 'mhcat', count($attempts)));
    redirect($reporturl);
}

$allcolumns = [
    'name'       => get_string('col_name', 'mhcat'),
    'cohort'     => get_string('col_cohort', 'mhcat'),
    'status'     => get_string('col_status', 'mhcat'),
    'level'      => get_string('col_level', 'mhcat'),
    'gse'        => get_string('col_gse', 'mhcat'),
    'answered'   => get_string('col_answered', 'mhcat'),
    'effort'     => get_string('col_effort', 'mhcat'),
    'strands'    => get_string('col_strandcheck', 'mhcat'),
    'confidence' => get_string('confidence_score', 'mhcat'),
    'ielts'      => get_string('col_ielts', 'mhcat'),
    'toefl'      => get_string('col_toefl', 'mhcat'),
    'toefl120'   => get_string('col_toefl120', 'mhcat'),
    'accuracy'   => get_string('accuracy', 'mhcat'),
    'label'      => get_string('col_label', 'mhcat'),
    'duration'   => get_string('col_duration', 'mhcat'),
    'date'       => get_string('col_date', 'mhcat'),
];
if (!$showstrands) {
    unset($allcolumns['strands']);
}
// Earlier English exams from the transcript's register, beside the effort
// check. mod_mhcat depends only on core, hence the guard; the header uses
// the transcript's string so this plugin gets no new string.
$extexamon = class_exists('\\local_meetinghouse_transcript\\extexam\\placement_check')
    && has_capability('local/meetinghouse_transcript:viewextexams', context_system::instance());
if ($extexamon) {
    $pos = array_search('effort', array_keys($allcolumns), true) + 1;
    $allcolumns = array_slice($allcolumns, 0, $pos, true)
        + ['earlier' => get_string('extexam_col_earlier', 'local_meetinghouse_transcript')]
        + array_slice($allcolumns, $pos, null, true);
}
$defaulthidden = ['toefl', 'toefl120', 'confidence', 'accuracy'];
// The column picker is a plain form that posts the columns to show; every link on the page carries
// the choice as the list of columns to hide.
if (optional_param('colsform', 0, PARAM_BOOL)) {
    $shown = optional_param_array('showcol', [], PARAM_ALPHANUM);
    $hidecols = implode(',', array_diff(array_keys($allcolumns), $shown)) ?: 'none';
}
$hiddenset = array_flip($hidecols !== '' ? explode(',', $hidecols) : $defaulthidden);

// Cohort filter: only cohorts the viewer's school may see.
$cohortjoin = '';
$cohortparams = [];
$scopeclass = '\local_meetinghouse_transcript\school_scope';
if ($cohortid > 0 && class_exists($scopeclass) && !$scopeclass::can_see_cohort($cohortid)) {
    $cohortid = 0;
}
if ($cohortid > 0) {
    $cohortjoin = 'JOIN {cohort_members} cfilter ON cfilter.userid = a.userid AND cfilter.cohortid = :cohortid';
    $cohortparams['cohortid'] = $cohortid;
}

$sortdir = in_array($sortdir, ['asc', 'desc'], true) ? $sortdir : 'desc';
$closedexpr = 'CASE WHEN a.timefinished > 0 THEN a.timefinished ELSE a.timemodified END';
$effortexpr = "CASE a.effortlevel WHEN 'high' THEN 3 WHEN 'medium' THEN 2 WHEN 'low' THEN 1 ELSE 0 END";
$sortmap = [
    'name'     => "u.lastname $sortdir, u.firstname $sortdir",
    'status'   => "a.status $sortdir",
    'level'    => "a.currenttheta $sortdir",
    'gse'      => "a.currenttheta $sortdir",
    'ielts'    => "a.currenttheta $sortdir",
    'answered' => "a.itemsadministered $sortdir",
    'effort'   => "$effortexpr $sortdir",
    'accuracy' => "a.itemscorrect $sortdir",
    'label'    => "a.purpose $sortdir",
    // Time actually spent: close time minus start, not the last-modified date.
    'duration' => "($closedexpr - a.timestarted) $sortdir",
    'date'     => "$closedexpr $sortdir",
];
$orderby = ($sortmap[$sortcol] ?? $sortmap['date']) . ', a.id ' . $sortdir;

$cohortnames = function (int $userid) use ($DB): string {
    static $cache = [];
    if (!isset($cache[$userid])) {
        $rows = $DB->get_records_sql(
            'SELECT c.id, c.name FROM {cohort} c
               JOIN {cohort_members} m ON m.cohortid = c.id
              WHERE m.userid = ? ORDER BY c.name',
            [$userid]
        );
        $scope = '\local_meetinghouse_transcript\school_scope';
        if (class_exists($scope)) {
            $rows = $scope::filter_cohorts($rows);
        }
        $cache[$userid] = $rows ? implode(', ', array_column($rows, 'name')) : '-';
    }
    return $cache[$userid];
};
$duration = function (stdClass $a): int {
    $end = !empty($a->timefinished) ? (int) $a->timefinished : (int) $a->timemodified;
    return ($a->timestarted && $end > $a->timestarted) ? $end - (int) $a->timestarted : 0;
};
$closedtime = fn(stdClass $a): int => !empty($a->timefinished) ? (int) $a->timefinished : (int) $a->timemodified;
$labeltext = function (?string $purpose): string {
    return in_array($purpose, ['entry', 'exit'], true) ? get_string('label_' . $purpose, 'mhcat') : '';
};

// Earlier exams for one sitting: the priors and their flags against the
// reported label. A sitting labeled entry, or a user's first completed one
// when none is labeled, also takes undated "before" results.
$earlier = function (stdClass $a, array $attempts, string $label) use ($closedtime): array {
    $check = '\\local_meetinghouse_transcript\\extexam\\placement_check';
    $entry = ($a->purpose ?? '') === 'entry';
    if (!$entry && ($a->purpose ?? '') === '') {
        $first = null;
        foreach ($attempts as $other) {
            if (
                (int) $other->userid === (int) $a->userid && in_array($other->status, ['completed', 'superseded'], true)
                    && ($first === null || $closedtime($other) < $closedtime($first))
            ) {
                $first = $other;
            }
        }
        $entry = $first !== null && (int) $first->id === (int) $a->id;
    }
    $priors = $check::priors((int) $a->userid, $closedtime($a), $entry);
    $flags = $label !== '' ? $check::flags($priors, $label) : [];
    return [$priors, $flags];
};

$namefields = implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
$fetch = function (string $statuswhere) use (
    $DB,
    $mhcat,
    $namefields,
    $cohortjoin,
    $cohortparams,
    $scopesql,
    $scopeparams,
    $orderby
) {
    $sql = "SELECT a.*, u.email, $namefields
              FROM {mhcat_attempts} a
              JOIN {user} u ON u.id = a.userid $cohortjoin
             WHERE a.catquizid = :catquizid AND $scopesql $statuswhere
          ORDER BY $orderby";
    return $DB->get_records_sql($sql, ['catquizid' => $mhcat->id] + $cohortparams + $scopeparams);
};
$loadresponses = function (array $attemptids) use ($DB): array {
    $out = [];
    if (!$attemptids) {
        return $out;
    }
    [$insql, $inparams] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED);
    $rs = $DB->get_recordset_sql(
        "SELECT r.*, i.difficulty
           FROM {mhcat_responses} r
      LEFT JOIN {mhcat_items} i ON i.id = r.itemid
          WHERE r.attemptid $insql
       ORDER BY r.attemptid, r.sequencenumber",
        $inparams
    );
    foreach ($rs as $r) {
        $out[$r->attemptid][] = $r;
    }
    $rs->close();
    return $out;
};
$strands = function (int $attemptid): array {
    $out = [];
    foreach (\mod_mhcat\api::get_attempt_strands($attemptid) as $row) {
        $out[strtoupper((string) $row->strand)] = $row;
    }
    return $out;
};
$mapper = new \mod_mhcat\cefr_mapper($mhcat);
$statusname = function (string $status): string {
    $sm = get_string_manager();
    return $sm->string_exists('status_' . $status, 'mhcat') ? get_string('status_' . $status, 'mhcat') : $status;
};

if ($download === 'csv') {
    $attempts = $fetch("AND a.status <> 'inprogress'");
    $responses = $loadresponses(array_keys($attempts));
    $filename = clean_filename('mhcat_results_' . $mhcat->id . ($cohortid ? '_c' . $cohortid : ''));
    $writer = new csv_export_writer();
    $writer->set_filename($filename);
    $head = [];
    foreach (
        ['col_name', 'csv_email', 'col_cohort', 'col_status', 'csv_cefr', 'csv_cefrsub', 'csv_estsub', 'col_gse',
            'csv_gserange', 'col_ielts', 'csv_toefl', 'csv_toefl120', 'csv_theta', 'csv_se', 'col_answered',
            'csv_total', 'csv_correct', 'csv_stopreason', 'csv_effortlevel', 'csv_effortflags', 'csv_rapidanswers',
            'csv_calibrated', 'col_label', 'col_duration', 'col_date'] as $key
    ) {
        $head[] = get_string($key, 'mhcat');
    }
    if ($extexamon) {
        $head[] = get_string('extexam_col_earlier', 'local_meetinghouse_transcript');
    }
    foreach (array_keys($quotas) as $code) {
        $head[] = get_string('csv_strandanswered', 'mhcat', $code);
        $head[] = get_string('csv_strandright', 'mhcat', $code);
        $head[] = get_string('csv_strandexpected', 'mhcat', $code);
        if ($showstrands) {
            $head[] = get_string('csv_strandcheck', 'mhcat', $code);
        }
    }
    $writer->add_data($head);
    foreach ($attempts as $a) {
        $haslevel = in_array($a->status, ['completed', 'superseded'], true);
        $p = $haslevel ? $mapper->get_placement((float) $a->currenttheta, (float) $a->currentse) : null;
        [$gsetext, $rangetext] = $p ? mhcat_staff_gse_text($p) : ['', ''];
        $effort = $haslevel ? mhcat_report_effort($mhcat, $a, $responses[$a->id] ?? []) : null;
        $total = !empty($a->quotas) ? array_sum(\mod_mhcat\item_bank::parse_quotas($a->quotas)) : (int) $mhcat->maxitems;
        $dur = $duration($a);
        $row = [fullname($a), $a->email, $cohortnames((int) $a->userid), $statusname($a->status),
            $p['cefr'] ?? '', $p['cefr_sub'] ?? '', $p['est_sub'] ?? '', $gsetext, $rangetext,
            $p['est_ielts'] ?? '', $p['est_toefl'] ?? '', $p['est_toefl_legacy'] ?? '',
            $haslevel ? round((float) $a->currenttheta, 4) : '', $haslevel ? round((float) $a->currentse, 4) : '',
            (int) $a->itemsadministered, $total, (int) $a->itemscorrect, (string) $a->stopreason,
            $effort ? $effort->level : '', $effort ? implode('; ', $effort->flags) : '',
            (int) ($a->rapidcount ?? 0), !empty($a->calibrated) ? get_string('yes') : get_string('no'),
            $labeltext($a->purpose ?? ''),
            $dur ? gmdate('H:i:s', $dur) : '', userdate($closedtime($a), '%Y-%m-%d %H:%M', 99, false)];
        if ($extexamon) {
            [$priors, $eflags] = $haslevel ? $earlier($a, $attempts, (string) ($p['cefr_sub'] ?? '')) : [[], []];
            $row[] = $haslevel ? \local_meetinghouse_transcript\extexam\placement_check::text($priors, $eflags) : '';
        }
        $srows = $quotas ? $strands((int) $a->id) : [];
        foreach (array_keys($quotas) as $code) {
            $s = $srows[$code] ?? null;
            $row[] = $s ? (int) $s->answered : '';
            $row[] = $s ? (int) $s->correct : '';
            $row[] = $s ? round((float) $s->expected, 2) : '';
            if ($showstrands) {
                $row[] = $s ? get_string('strandcheck_' . $s->checkflag, 'mhcat') : '';
            }
        }
        $writer->add_data($row);
    }
    $writer->download_file();
    exit;
}

if ($download === 'groupcsv') {
    $attempts = $fetch("AND a.status = 'completed'");
    $groups = [];
    foreach ($attempts as $a) {
        $cn = $cohortnames((int) $a->userid);
        $groups[$cn] = $groups[$cn] ?? ['n' => 0, 't' => [], 'i' => [], 'c' => []];
        $groups[$cn]['n']++;
        $groups[$cn]['t'][] = (float) $a->currenttheta;
        $groups[$cn]['i'][] = (int) $a->itemsadministered;
        $groups[$cn]['c'][] = (int) $a->itemscorrect;
    }
    $writer = new csv_export_writer();
    $writer->set_filename(clean_filename('mhcat_group_' . $mhcat->id));
    $writer->add_data([get_string('col_cohort', 'mhcat'), get_string('csv_count', 'mhcat'),
        get_string('csv_meantheta', 'mhcat'), get_string('csv_subatmean', 'mhcat'),
        get_string('csv_estsubatmean', 'mhcat'), get_string('csv_gseatmean', 'mhcat'),
        get_string('col_meananswered', 'mhcat'), get_string('accuracy', 'mhcat')]);
    foreach ($groups as $gn => $g) {
        $mean = array_sum($g['t']) / $g['n'];
        $p = $mapper->get_placement($mean, 0.3);
        $ti = array_sum($g['i']);
        $tc = array_sum($g['c']);
        $writer->add_data([$gn, $g['n'], round($mean, 4), $p['cefr_sub'], $p['est_sub'], mhcat_staff_gse_text($p)[0],
            round($ti / $g['n'], 1), $ti > 0 ? round(($tc / $ti) * 100, 1) . '%' : '']);
    }
    $writer->download_file();
    exit;
}

$PAGE->set_url('/mod/mhcat/report.php', ['id' => $cm->id]);
$PAGE->set_title(get_string('report', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('report', 'mhcat'));

$baseparams = ['id' => $cm->id, 'sortcol' => $sortcol, 'sortdir' => $sortdir];
$baseurl = new moodle_url('/mod/mhcat/report.php', $baseparams);

$cohortsql = "SELECT DISTINCT c.id, c.name
                FROM {cohort} c
                JOIN {cohort_members} m ON m.cohortid = c.id
                JOIN {mhcat_attempts} a ON a.userid = m.userid
               WHERE a.catquizid = :catquizid AND $scopesql
            ORDER BY c.name";
$cohorts = $DB->get_records_sql($cohortsql, ['catquizid' => $mhcat->id] + $scopeparams);
if (class_exists($scopeclass)) {
    $cohorts = $scopeclass::filter_cohorts($cohorts);
}

echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-end mb-3');
if ($cohorts) {
    $options = [0 => get_string('allcohorts', 'mhcat')];
    foreach ($cohorts as $c) {
        $options[$c->id] = format_string($c->name);
    }
    $select = new single_select(new moodle_url($baseurl, ['viewmode' => $viewmode]), 'cohortid', $options, $cohortid, null);
    $select->label = get_string('filterbycohort', 'mhcat');
    echo html_writer::div($OUTPUT->render($select));
}
$viewoptions = ['individual' => get_string('view_individual', 'mhcat'), 'group' => get_string('view_group', 'mhcat')];
$select = new single_select(new moodle_url($baseurl, ['cohortid' => $cohortid]), 'viewmode', $viewoptions, $viewmode, null);
$select->label = get_string('viewmode', 'mhcat');
echo html_writer::div($OUTPUT->render($select));
echo html_writer::end_div();

$coltoggle = html_writer::start_div('dropdown d-inline-block mb-2 me-2');
$coltoggle .= html_writer::tag('button', get_string('columns', 'mhcat'), ['class' => 'btn btn-sm btn-outline-info dropdown-toggle',
    'type' => 'button', 'data-bs-toggle' => 'dropdown', 'data-toggle' => 'dropdown']);
$coltoggle .= html_writer::start_tag('form', ['method' => 'get', 'action' => $reporturl->out_omit_querystring(),
    'class' => 'dropdown-menu p-3 mhcat-col-menu']);
foreach (
    ['id' => $cm->id, 'cohortid' => $cohortid, 'viewmode' => $viewmode, 'sortcol' => $sortcol,
        'sortdir' => $sortdir, 'colsform' => 1] as $name => $value
) {
    $coltoggle .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
}
foreach ($allcolumns as $k => $lbl) {
    $attrs = ['class' => 'form-check-input mhcat-col-toggle', 'type' => 'checkbox', 'name' => 'showcol[]',
        'value' => $k, 'id' => 'col_' . $k];
    if (!isset($hiddenset[$k])) {
        $attrs['checked'] = 'checked';
    }
    $coltoggle .= html_writer::div(html_writer::empty_tag('input', $attrs)
        . html_writer::label($lbl, 'col_' . $k, false, ['class' => 'form-check-label small']), 'form-check');
}
$coltoggle .= html_writer::empty_tag('hr', ['class' => 'my-2']);
$coltoggle .= html_writer::tag(
    'button',
    get_string('apply', 'mhcat'),
    ['type' => 'submit', 'class' => 'btn btn-sm btn-primary', 'id' => 'mhcat-apply-cols']
);
$coltoggle .= html_writer::end_tag('form') . html_writer::end_div();

$csvparams = ['id' => $cm->id, 'download' => 'csv'];
if ($cohortid) {
    $csvparams['cohortid'] = $cohortid;
}
$buttons = $coltoggle;
$buttons .= html_writer::link(
    new moodle_url('/mod/mhcat/report.php', $csvparams),
    get_string('downloadcsv', 'mhcat'),
    ['class' => 'btn btn-outline-secondary btn-sm me-2']
);
$buttons .= html_writer::link(
    new moodle_url('/mod/mhcat/report.php', ['download' => 'groupcsv'] + $csvparams),
    get_string('downloadgroupcsv', 'mhcat'),
    ['class' => 'btn btn-outline-secondary btn-sm me-2']
);
$buttons .= html_writer::link(
    new moodle_url('/mod/mhcat/anomalies.php', ['id' => $cm->id, 'cohortid' => $cohortid]),
    get_string('anomaly_analysis', 'mhcat'),
    ['class' => 'btn btn-outline-warning btn-sm me-2']
);
$buttons .= html_writer::link(
    new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id, 'cohortid' => $cohortid]),
    get_string('progress', 'mhcat'),
    ['class' => 'btn btn-outline-secondary btn-sm me-2']
);
if ($candelete) {
    $buttons .= html_writer::link(
        new moodle_url($reporturl, ['action' => 'deleteall', 'sesskey' => sesskey()]),
        get_string('deleteall', 'mhcat'),
        ['class' => 'btn btn-outline-danger btn-sm']
        + \local_meetinghouse_core\confirm_modal::attributes(get_string('deleteall_confirm', 'mhcat'))
    );
}
echo html_writer::div($buttons, 'mb-3');

$attempts = $fetch('');
$completedany = array_filter($attempts, fn($a) => in_array($a->status, ['completed', 'superseded'], true));
if ($completedany && array_filter($completedany, fn($a) => empty($a->calibrated))) {
    echo $OUTPUT->notification(get_string('provisional', 'mhcat'), 'info', false);
}
if ($completedany) {
    echo html_writer::tag('p', get_string('report_guidance', 'mhcat'), ['class' => 'small text-muted']);
}

$pageparams = ['id' => $cm->id, 'cohortid' => $cohortid, 'viewmode' => $viewmode];
if ($hidecols !== '') {
    $pageparams['hidecols'] = $hidecols;
}

if (!$attempts) {
    echo $OUTPUT->notification(get_string('noresults', 'mhcat'), 'info');
} else if ($viewmode === 'group') {
    $groups = [];
    foreach ($attempts as $a) {
        if ($a->status !== 'completed') {
            continue;
        }
        $cn = $cohortnames((int) $a->userid);
        $groups[$cn] = $groups[$cn] ?? ['n' => 0, 't' => [], 'i' => [], 'c' => [], 'd' => []];
        $groups[$cn]['n']++;
        $groups[$cn]['t'][] = (float) $a->currenttheta;
        $groups[$cn]['i'][] = (int) $a->itemsadministered;
        $groups[$cn]['c'][] = (int) $a->itemscorrect;
        $groups[$cn]['d'][] = $duration($a);
    }
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = [get_string('col_cohort', 'mhcat'), get_string('col_students', 'mhcat'),
        get_string('col_levelatmean', 'mhcat'), get_string('col_gse', 'mhcat'), get_string('col_meananswered', 'mhcat'),
        get_string('accuracy', 'mhcat'), get_string('col_meanduration', 'mhcat')];
    foreach ($groups as $gn => $g) {
        $mean = array_sum($g['t']) / $g['n'];
        $p = $mapper->get_placement($mean, 0.3);
        $ti = array_sum($g['i']);
        $tc = array_sum($g['c']);
        $ad = array_sum($g['d']) / $g['n'];
        $table->data[] = [s($gn), $g['n'], mhcat_staff_level_html($p['cefr_sub'], $p['cefr'], $p['est_sub']),
            mhcat_staff_gse_text($p)[0], round($ti / $g['n'], 1),
            $ti > 0 ? round(($tc / $ti) * 100, 1) . '%' : '-', $ad > 0 ? gmdate('H:i:s', (int) $ad) : '-'];
    }
    echo html_writer::table($table);
} else {
    $responses = $loadresponses(array_keys($completedany));
    $setaside = [];
    $supersededids = array_keys(array_filter($attempts, fn($a) => $a->status === 'superseded'));
    if ($supersededids) {
        [$insql, $inparams] = $DB->get_in_or_equal($supersededids, SQL_PARAMS_NAMED);
        foreach ($DB->get_records_select('mhcat_grants', "setaside $insql", $inparams, 'timecreated ASC') as $g) {
            $setaside[(int) $g->setaside] = $g;
        }
    }

    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->attributes['id'] = 'mhcat-report-table';
    $headers = [];
    $colkeys = [];
    foreach ($allcolumns as $k => $lbl) {
        if (isset($hiddenset[$k])) {
            continue;
        }
        $colkeys[] = $k;
        if (
            $k === 'cohort' || $k === 'strands' || $k === 'confidence' || $k === 'toefl' || $k === 'toefl120'
                || $k === 'earlier'
        ) {
            $headers[] = $lbl;
            continue;
        }
        $nextdir = ($sortcol === $k && $sortdir === 'asc') ? 'desc' : 'asc';
        $url = new moodle_url('/mod/mhcat/report.php', $pageparams + ['sortcol' => $k, 'sortdir' => $nextdir]);
        $arrow = ($sortcol === $k) ? ($sortdir === 'asc' ? ' &#9650;' : ' &#9660;') : '';
        $headers[] = html_writer::link($url, s($lbl) . $arrow, ['class' => 'text-decoration-none text-nowrap']);
    }
    if ($candelete || $cangrant) {
        $headers[] = get_string('actions');
    }
    $table->head = $headers;

    foreach ($attempts as $a) {
        $detailurl = new moodle_url('/mod/mhcat/attempt_detail.php', ['id' => $cm->id, 'attemptid' => $a->id]);
        $total = !empty($a->quotas) ? array_sum(\mod_mhcat\item_bank::parse_quotas($a->quotas)) : (int) $mhcat->maxitems;
        $answered = get_string('answeredof', 'mhcat', (object) ['n' => (int) $a->itemsadministered, 'total' => $total]);
        $cells = array_fill_keys(array_keys($allcolumns), '-');
        $cells['name'] = html_writer::link($detailurl, fullname($a), ['title' => get_string('viewattempt', 'mhcat')]);
        $cells['cohort'] = s($cohortnames((int) $a->userid));
        $cells['answered'] = $answered;
        $cells['label'] = s($labeltext($a->purpose ?? ''));
        $dur = $duration($a);
        $cells['duration'] = $dur ? gmdate('H:i:s', $dur) : '-';
        $cells['date'] = userdate($closedtime($a), get_string('strftimedatetimeshort', 'langconfig'));
        $cells['accuracy'] = $a->itemsadministered > 0
            ? round(($a->itemscorrect / $a->itemsadministered) * 100) . '%' : '-';

        if ($a->status === 'completed' || $a->status === 'superseded') {
            $p = $mapper->get_placement((float) $a->currenttheta, (float) $a->currentse);
            [$gsetext, $rangetext] = mhcat_staff_gse_text($p);
            $cells['level'] = mhcat_staff_level_html($p['cefr_sub'], $p['cefr'], $p['est_sub']);
            $cells['gse'] = s($gsetext) . html_writer::tag('div', s($rangetext), ['class' => 'small text-muted']);
            $cells['ielts'] = s($p['est_ielts']);
            $cells['toefl'] = s($p['est_toefl']);
            $cells['toefl120'] = s($p['est_toefl_legacy']);

            $effort = mhcat_report_effort($mhcat, $a, $responses[$a->id] ?? []);
            $check = mhcat_report_needs_check($effort->level);
            $cells['effort'] = html_writer::tag(
                'span',
                get_string($check ? 'effort_check' : 'effort_noconcerns', 'mhcat'),
                ['class' => 'badge ' . ($effort->level === 'high'
                    ? 'bg-danger'
                    : ($check ? 'bg-warning text-dark' : 'bg-light text-dark border')),
                'title' => $effort->flags ? implode(
                    "\n",
                    $effort->flags
                ) : get_string(
                    'effort_noconcerns',
                    'mhcat'
                )]
            );
            if ($effort->confidence !== null) {
                $cells['confidence'] = $effort->confidence . '%';
            }
            if ($extexamon) {
                [$priors, $eflags] = $earlier($a, $attempts, (string) ($p['cefr_sub'] ?? ''));
                $cells['earlier'] = \local_meetinghouse_transcript\extexam\placement_check::cell($priors, $eflags);
            }
            if ($showstrands) {
                $parts = [];
                foreach ($strands((int) $a->id) as $code => $s) {
                    if ($s->checkflag === 'lower' || $s->checkflag === 'higher') {
                        $parts[] = s($strandlabels[$code] ?? $code) . ': ' . get_string('strandcheck_' . $s->checkflag, 'mhcat');
                    }
                }
                $cells['strands'] = $parts ? implode('<br>', $parts) : get_string('strandcheck_allinline', 'mhcat');
            }
            if ($a->status === 'completed') {
                $cells['status'] = html_writer::tag(
                    'span',
                    get_string('status_completed', 'mhcat'),
                    ['class' => 'badge bg-success']
                );
            } else {
                $cells['level'] = html_writer::tag('s', $cells['level']);
                $cells['gse'] = html_writer::tag('s', $cells['gse']);
                $g = $setaside[(int) $a->id] ?? null;
                $who = $g ? get_string('setasideby', 'mhcat', (object) [
                    'name' => fullname(core_user::get_user($g->grantedby) ?: (object) ['firstname' => '', 'lastname' => '']),
                    'date' => userdate($g->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                    'reason' => s((string) $g->reason),
                ]) : '';
                $cells['status'] = html_writer::tag(
                    'span',
                    get_string('status_superseded', 'mhcat'),
                    ['class' => 'badge bg-secondary', 'title' => $who]
                )
                    . ($who !== '' ? html_writer::div($who, 'small text-muted') : '');
            }
        } else if ($a->status === 'abandoned') {
            $cells['status'] = html_writer::tag(
                'span',
                get_string('status_abandoned', 'mhcat'),
                ['class' => 'badge bg-light text-dark border']
            );
        } else {
            $cells['status'] = html_writer::tag(
                'span',
                get_string('status_inprogress_n', 'mhcat', (int) $a->itemsadministered),
                ['class' => 'badge bg-warning text-dark']
            );
        }

        $row = [];
        foreach ($colkeys as $k) {
            $row[] = $cells[$k];
        }
        if ($candelete || $cangrant) {
            $links = [];
            if ($cangrant && $a->status !== 'inprogress') {
                $links[] = html_writer::link(
                    new moodle_url($detailurl, [], 'mhcat-grant'),
                    get_string('allownewsitting', 'mhcat'),
                    ['class' => 'btn btn-sm btn-outline-primary me-1 mb-1']
                );
            }
            if ($candelete) {
                $links[] = html_writer::link(
                    new moodle_url(
                        $reporturl,
                        ['action' => 'delete', 'attemptid' => $a->id, 'sesskey' => sesskey()]
                    ),
                    get_string('delete'),
                    ['class' => 'btn btn-sm btn-outline-danger me-1 mb-1']
                    + \local_meetinghouse_core\confirm_modal::attributes(get_string('deleteattempt_confirm', 'mhcat'))
                );
                $links[] = html_writer::link(
                    new moodle_url(
                        $reporturl,
                        ['action' => 'deleteuser', 'userid' => $a->userid, 'sesskey' => sesskey()]
                    ),
                    get_string('deletealluserattempts', 'mhcat'),
                    ['class' => 'btn btn-sm btn-outline-secondary mb-1']
                    + \local_meetinghouse_core\confirm_modal::attributes(
                        get_string('deletealluserattempts_confirm', 'mhcat', fullname($a))
                    )
                );
            }
            $row[] = implode('', $links);
        }
        $table->data[] = $row;
    }
    echo html_writer::table($table);
}

echo $OUTPUT->footer();
