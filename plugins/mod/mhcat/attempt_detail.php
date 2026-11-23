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
 * One attempt in detail for staff: result, effort check and strand table.
 *
 * One attempt in detail, for staff: result, effort check, strand table,
 * every response, the label and the two staff actions.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');
require_once($CFG->libdir . '/csvlib.class.php');

use local_meetinghouse_core\cefr_mapper as core_mapper;

$id        = required_param('id', PARAM_INT);
$attemptid = required_param('attemptid', PARAM_INT);
$download  = optional_param('download', '', PARAM_ALPHA);
$action    = optional_param('action', '', PARAM_ALPHA);

$cm      = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course  = get_course($cm->course);
$mhcat   = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:viewallresults', $context);

$attempt = $DB->get_record('mhcat_attempts', ['id' => $attemptid, 'catquizid' => $mhcat->id], '*', MUST_EXIST);
$user    = $DB->get_record('user', ['id' => $attempt->userid], '*', MUST_EXIST);

[$viewersql, $viewerparams] = \mod_mhcat\viewer_scope::sql($cm, $context, 'u.id');
if (
    !$DB->record_exists_sql(
        "SELECT 1 FROM {user} u WHERE u.id = :detailuser AND $viewersql",
        ['detailuser' => (int) $user->id] + $viewerparams
    )
) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('attemptdetail', 'mhcat'));
}

$selfurl = new moodle_url('/mod/mhcat/attempt_detail.php', ['id' => $cm->id, 'attemptid' => $attemptid]);

if ($action === 'grant' && confirm_sesskey()) {
    require_capability('mod/mhcat:grantattempt', $context);
    $reason = trim(required_param('reason', PARAM_TEXT));
    $setaside = optional_param('setaside', 0, PARAM_BOOL) && $attempt->status === 'completed';
    if ($reason === '') {
        \core\notification::error(get_string('grant_needreason', 'mhcat'));
    } else {
        \mod_mhcat\api::grant_new_sitting(
            (int) $mhcat->id,
            (int) $user->id,
            core_text::substr($reason, 0, 255),
            $setaside ? (int) $attempt->id : 0
        );
        \core\notification::success(get_string($setaside ? 'grant_done_setaside' : 'grant_done', 'mhcat', fullname($user)));
    }
    redirect($selfurl);
}
if ($action === 'label' && confirm_sesskey()) {
    require_capability('mod/mhcat:grantattempt', $context);
    $label = optional_param('purpose', '', PARAM_ALPHA);
    \mod_mhcat\api::set_attempt_label((int) $attempt->id, in_array($label, ['entry', 'exit'], true) ? $label : '');
    \core\notification::success(get_string('labelsaved', 'mhcat'));
    redirect($selfurl);
}

$responses = array_values($DB->get_records_sql(
    "SELECT r.*, i.difficulty, i.discrimination, i.guessing, i.gse AS itemgse,
            q.name AS questionname, q.questiontext
       FROM {mhcat_responses} r
  LEFT JOIN {mhcat_items} i ON i.id = r.itemid
       JOIN {question} q ON q.id = r.questionid
      WHERE r.attemptid = :attemptid
   ORDER BY r.sequencenumber ASC",
    ['attemptid' => $attemptid]
));

// Each question's own answer order (by id) gives the option letter the bank author wrote.
$answerpos = [];
$answertext = [];
$keypos = [];
if ($responses) {
    [$insql, $inparams] = $DB->get_in_or_equal(array_unique(array_column($responses, 'questionid')));
    $rs = $DB->get_recordset_select(
        'question_answers',
        "question $insql",
        $inparams,
        'question, id',
        'id, question, answer, fraction'
    );
    $counter = [];
    foreach ($rs as $ans) {
        $q = (int) $ans->question;
        $counter[$q] = ($counter[$q] ?? 0) + 1;
        $answerpos[(int) $ans->id] = $counter[$q];
        $answertext[(int) $ans->id] = trim(html_to_text($ans->answer, 0, false));
        if ((float) $ans->fraction > 0.999) {
            $keypos[$q] = $counter[$q];
        }
    }
    $rs->close();
}

$seconds = function (stdClass $r): ?int {
    return (!empty($r->timeserved) && $r->timecreated >= $r->timeserved) ? (int) ($r->timecreated - $r->timeserved) : null;
};

// Long pause, as the effort check defines it: over max(180 s, 4 times the
// candidate's own median on that strand so far), with 300 s until three
// answers on the strand exist. Shown per response so staff can find it.
$pauses = [];
$bystrand = [];
foreach ($responses as $r) {
    $sec = $seconds($r);
    if ($sec === null) {
        continue;
    }
    $code = (string) ($r->strand ?? '');
    $prior = $bystrand[$code] ?? [];
    if (count($prior) >= 3) {
        sort($prior);
        $n = count($prior);
        $median = $n % 2 ? $prior[intdiv($n, 2)] : ($prior[$n / 2 - 1] + $prior[$n / 2]) / 2;
        $limit = max(180, 4 * $median);
    } else {
        $limit = 300;
    }
    if ($sec > $limit) {
        $pauses[(int) $r->id] = true;
    }
    $bystrand[$code][] = $sec;
}

$strandlabels = \mod_mhcat\item_bank::strand_labels((int) $mhcat->id);
$letters = ['', 'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
$letter = fn(?int $pos) => $pos ? ($letters[$pos] ?? (string) $pos) : '';

if ($download === 'csv') {
    $writer = new csv_export_writer();
    $writer->set_filename(clean_filename('mhcat_attempt_' . $attemptid));
    // The headers a, b and c are the IRT parameter symbols, the same in every language.
    $writer->add_data(['#', get_string('questionname', 'mhcat'), get_string('strand', 'mhcat'),
        get_string('col_gse', 'mhcat'), get_string('csv_chosen', 'mhcat'), get_string('csv_key', 'mhcat'),
        get_string('csv_correct', 'mhcat'), get_string('seconds', 'mhcat'), get_string('csv_pagems', 'mhcat'),
        get_string('mark_rapid', 'mhcat'), get_string('csv_scored', 'mhcat'), get_string('mark_pause', 'mhcat'),
        'a', 'b', 'c', get_string('csv_thetabefore', 'mhcat'), get_string('csv_sebefore', 'mhcat'),
        get_string('csv_thetaafter', 'mhcat'), get_string('csv_seafter', 'mhcat'), get_string('information', 'mhcat')]);
    $yes = get_string('yes');
    $no = get_string('no');
    foreach ($responses as $r) {
        $sec = $seconds($r);
        $writer->add_data([
            $r->sequencenumber, strip_tags($r->questionname), (string) ($r->strand ?? ''), $r->itemgse,
            $letter($answerpos[(int) ($r->answerid ?? 0)] ?? null), $letter($keypos[(int) $r->questionid] ?? null),
            $r->correct ? $yes : $no, $sec ?? '', (int) $r->responsetime,
            !empty($r->rapid) ? $yes : $no, (isset($r->scored) && !$r->scored) ? $no : $yes,
            isset($pauses[(int) $r->id]) ? $yes : $no,
            round((float) ($r->param_a ?? $r->discrimination), 4), round((float) ($r->param_b ?? $r->difficulty), 4),
            round((float) ($r->param_c ?? $r->guessing), 4),
            isset($r->theta_before) ? round((float) $r->theta_before, 4) : '',
            isset($r->se_before) ? round((float) $r->se_before, 4) : '',
            round((float) $r->theta_after, 4), round((float) $r->se_after, 4), round((float) $r->info_value, 4),
        ]);
    }
    $writer->download_file();
    exit;
}

$PAGE->set_url($selfurl);
$PAGE->set_title(get_string('attemptdetail', 'mhcat') . ': ' . fullname($user));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo html_writer::link(
    new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id]),
    get_string('backtoreport', 'mhcat'),
    ['class' => 'btn btn-sm btn-outline-secondary mb-3 me-2']
);
echo html_writer::link(
    new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id, 'userid' => $user->id]),
    get_string('progress', 'mhcat'),
    ['class' => 'btn btn-sm btn-outline-secondary mb-3']
);
echo $OUTPUT->heading(get_string('attemptdetail', 'mhcat') . ': ' . fullname($user), 3);

$mapper = new \mod_mhcat\cefr_mapper($mhcat);
$haslevel = in_array($attempt->status, ['completed', 'superseded'], true);
$closedat = !empty($attempt->timefinished) ? (int) $attempt->timefinished : (int) $attempt->timemodified;
$dur = ($attempt->timestarted && $closedat > $attempt->timestarted) ? gmdate('H:i:s', $closedat - $attempt->timestarted) : '-';
$total = !empty($attempt->quotas) ? array_sum(\mod_mhcat\item_bank::parse_quotas($attempt->quotas)) : (int) $mhcat->maxitems;

$tile = function (string $label, string $valuehtml, string $extra = ''): string {
    return html_writer::div(
        html_writer::div(s($label), 'small text-muted') . html_writer::div($valuehtml, 'h5 mb-0') .
        ($extra !== '' ? html_writer::div($extra, 'small text-muted') : ''),
        'col-6 col-md-2 text-center mb-3'
    );
};

echo html_writer::start_div('card mb-4');
echo html_writer::start_div('card-body');
echo html_writer::start_div('row');
$p = null;
if ($haslevel) {
    $p = $mapper->get_placement((float) $attempt->currenttheta, (float) $attempt->currentse);
    [$gsetext, $rangetext] = mhcat_staff_gse_text($p);
    $levelhtml = mhcat_staff_level_html($p['cefr_sub'], $p['cefr'], $p['est_sub']);
    if ($attempt->status === 'superseded') {
        $levelhtml = html_writer::tag('s', $levelhtml);
    }
    echo $tile(get_string('col_level', 'mhcat'), $levelhtml);
    echo $tile(get_string('col_gse', 'mhcat'), s($gsetext), get_string('range95', 'mhcat', $rangetext));
    echo $tile(get_string('col_ielts', 'mhcat'), s($p['est_ielts']));
} else {
    $statuskey = $attempt->status === 'abandoned' ? 'status_abandoned' : 'status_inprogress';
    echo html_writer::div(
        html_writer::tag('span', get_string($statuskey, 'mhcat'), ['class' => 'badge bg-warning text-dark']),
        'col-md-6 mb-3'
    );
}
echo $tile(get_string('col_answered', 'mhcat'), get_string(
    'answeredof',
    'mhcat',
    (object) ['n' => (int) $attempt->itemsadministered, 'total' => $total]
));
$acc = $attempt->itemsadministered > 0 ? round(($attempt->itemscorrect / $attempt->itemsadministered) * 100) . '%' : '-';
echo $tile(get_string('accuracy', 'mhcat'), $acc);
echo $tile(get_string('col_duration', 'mhcat'), $dur);
echo html_writer::end_div();

$meta = [];
$meta[] = get_string('col_status', 'mhcat') . ': ' . get_string('status_' . $attempt->status, 'mhcat');
if ($attempt->stopreason && get_string_manager()->string_exists('stopreason_' . $attempt->stopreason, 'mhcat')) {
    $meta[] = get_string('stopreason', 'mhcat') . ': ' . get_string('stopreason_' . $attempt->stopreason, 'mhcat');
}
$meta[] = get_string('col_date', 'mhcat') . ': ' . userdate($closedat);
echo html_writer::div(s(implode(' | ', $meta)), 'small text-muted');
if ($haslevel && empty($attempt->calibrated)) {
    echo html_writer::div(get_string('provisional', 'mhcat'), 'small text-muted mt-2');
}
echo html_writer::end_div();
echo html_writer::end_div();

if ($haslevel) {
    echo $OUTPUT->heading(get_string('effortcheck', 'mhcat'), 4);
    $level = (string) ($attempt->effortlevel ?? '');
    $flags = null;
    $confidence = $attempt->confidence ?? null;
    if (!empty($attempt->integrityflags)) {
        $flags = json_decode($attempt->integrityflags, true);
    }
    if ($level === '' || !is_array($flags) || $confidence === null) {
        // Attempts closed before the result was stored are analyzed on display.
        $analysis = (new \mod_mhcat\integrity_analyzer($mhcat, $attempt, $responses))->analyze();
        $level = $level !== '' ? $level : (string) $analysis->severity;
        $flags = $analysis->flags;
        $confidence = $analysis->confidence;
    }
    $check = in_array($level, ['medium', 'high'], true);
    echo html_writer::tag('p', html_writer::tag(
        'span',
        get_string($check ? 'effort_check' : 'effort_noconcerns', 'mhcat'),
        ['class' => 'badge ' . ($level === 'high' ? 'bg-danger' : ($check ? 'bg-warning text-dark' : 'bg-success'))]
    )
        . ' ' . html_writer::tag(
            'span',
            get_string('confidence_value', 'mhcat', (int) $confidence),
            ['class' => 'small text-muted']
        ));
    if ($flags) {
        $items = [];
        foreach ($flags as $f) {
            $sev = (string) ($f['severity'] ?? '');
            $items[] = html_writer::tag('span', s($sev), ['class' => 'badge bg-light text-dark border me-2'])
                . s(strip_tags((string) ($f['detail'] ?? '')));
        }
        echo html_writer::alist($items, ['class' => 'list-unstyled small']);
    }
}

if ($haslevel && !empty($mhcat->strandcheck)) {
    $rows = \mod_mhcat\api::get_attempt_strands((int) $attempt->id);
    if ($rows) {
        echo $OUTPUT->heading(get_string('strandcheck_heading', 'mhcat'), 4);
        $table = new html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('strand', 'mhcat'), get_string('col_answered', 'mhcat'), get_string('strand_right', 'mhcat'),
            get_string('strand_expected', 'mhcat'), get_string('strand_gse', 'mhcat'), get_string('col_strandcheck', 'mhcat')];
        foreach ($rows as $s) {
            $gsecell = '-';
            if ($s->theta !== null && $s->se !== null && (int) $s->answered > 0) {
                $sg = 50 + 10 * (float) $s->theta;
                $half = 19.6 * (float) $s->se;
                $gsecell = (int) round($sg) . html_writer::div(get_string('rangeto', 'mhcat', (object) [
                    'lower' => (int) round(max(10, $sg - $half)),
                    'upper' => (int) round(min(90, $sg + $half))]), 'small text-muted');
            }
            $flag = (string) $s->checkflag;
            $cls = $flag === 'lower'
                ? 'bg-warning text-dark'
                : ($flag === 'higher' ? 'bg-info text-dark' : 'bg-light text-dark border');
            $table->data[] = [
                s($s->label ?? ($strandlabels[$s->strand] ?? $s->strand)),
                (int) $s->answered, (int) $s->correct, format_float((float) $s->expected, 1),
                $gsecell,
                html_writer::tag('span', get_string('strandcheck_' . $flag, 'mhcat'), ['class' => 'badge ' . $cls]),
            ];
        }
        echo html_writer::table($table);
        echo html_writer::tag('p', get_string('strandcheck_note', 'mhcat'), ['class' => 'small text-muted']);
    }
}

echo html_writer::link(
    new moodle_url($selfurl, ['download' => 'csv']),
    get_string('downloadcsv', 'mhcat'),
    ['class' => 'btn btn-outline-secondary btn-sm mb-3']
);

if (!$responses) {
    echo $OUTPUT->notification(get_string('noresponses', 'mhcat'), 'info');
} else {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = ['#', get_string('question'), get_string('strand', 'mhcat'), get_string('col_gse', 'mhcat'),
        get_string('chosen', 'mhcat'), get_string('result', 'mhcat'), get_string('seconds', 'mhcat'), get_string('marks', 'mhcat'),
        'b', get_string('estimate_after', 'mhcat'), get_string('information', 'mhcat')];
    foreach ($responses as $r) {
        $qtext = strip_tags($r->questionname ?: $r->questiontext);
        if (core_text::strlen($qtext) > 60) {
            $qtext = core_text::substr($qtext, 0, 57) . '...';
        }
        $pos = $answerpos[(int) ($r->answerid ?? 0)] ?? null;
        $chosen = $pos ? $letter($pos) . ': ' . shorten_text($answertext[(int) $r->answerid] ?? '', 40) : '-';
        $marks = [];
        if (!empty($r->rapid)) {
            $marks[] = html_writer::tag('span', get_string('mark_rapid', 'mhcat'), ['class' => 'badge bg-warning text-dark',
                'title' => (isset($r->scored) && !$r->scored) ? get_string('mark_notscored', 'mhcat') : '']);
        }
        if (isset($pauses[(int) $r->id])) {
            $marks[] = html_writer::tag('span', get_string('mark_pause', 'mhcat'), ['class' => 'badge bg-info text-dark']);
        }
        $sec = $seconds($r);
        $theta = (float) $r->theta_after;
        $table->data[] = [
            (int) $r->sequencenumber,
            s($qtext),
            s($strandlabels[$r->strand ?? ''] ?? (string) ($r->strand ?? '')),
            $r->itemgse !== null ? format_float((float) $r->itemgse, 0) : '-',
            s($chosen),
            html_writer::tag(
                'span',
                get_string($r->correct ? 'right' : 'wrong', 'mhcat'),
                ['class' => 'badge ' . ($r->correct ? 'bg-success' : 'bg-danger')]
            ),
            $sec !== null ? $sec : '-',
            implode(' ', $marks),
            format_float((float) ($r->param_b ?? $r->difficulty), 2),
            (int) round(50 + 10 * $theta)
                . html_writer::div(get_string('se_value', 'mhcat', format_float((float) $r->se_after, 2)), 'small text-muted'),
            format_float((float) $r->info_value, 3),
        ];
    }
    echo html_writer::table($table);

    // GSE trajectory with the 95% band and the CEFR band lines, drawn on the server
    // as inline SVG so the page needs no chart library and follows the theme colors.
    $w = 760;
    $h = 300;
    $pl = 50;
    $pr = 70;
    $pt = 15;
    $pb = 35;
    $pts = [];
    $pts[] = ['x' => 0, 'g' => 50 + 10 * (float) $mhcat->startingtheta, 'se' => null, 'c' => null];
    foreach ($responses as $r) {
        $pts[] = ['x' => (int) $r->sequencenumber, 'g' => 50 + 10 * (float) $r->theta_after,
            'se' => (float) $r->se_after, 'c' => (int) $r->correct];
    }
    $maxx = max(1, end($pts)['x']);
    $sx = fn($x) => $pl + ($x / $maxx) * ($w - $pl - $pr);
    $sy = fn($g) => $pt + (1 - (max(10, min(90, $g)) - 10) / 80) * ($h - $pt - $pb);
    $svg = '';
    $bands = [];
    foreach (core_mapper::get_table() as $entry) {
        $band = core_mapper::band_of($entry['label']);
        if ($band !== null && !isset($bands[$band])) {
            $bands[$band] = (int) $entry['gse_min'];
        }
    }
    foreach ($bands as $band => $min) {
        $y = round($sy($min), 1);
        $svg .= '<line x1="' . $pl . '" y1="' . $y . '" x2="' . ($w - $pr) . '" y2="' . $y . '" class="mhcat-chart-grid"/>';
        $svg .= '<text x="' . ($w - $pr + 6) . '" y="' . ($y - 3) . '" class="mhcat-chart-label">'
            . s($band) . ' (' . $min . ')</text>';
    }
    $upper = [];
    $lower = [];
    foreach ($pts as $pnt) {
        if ($pnt['se'] === null) {
            continue;
        }
        $upper[] = round($sx($pnt['x']), 1) . ',' . round($sy($pnt['g'] + 19.6 * $pnt['se']), 1);
        $lower[] = round($sx($pnt['x']), 1) . ',' . round($sy($pnt['g'] - 19.6 * $pnt['se']), 1);
    }
    if ($upper) {
        $svg .= '<polygon class="mhcat-chart-band" points="' . implode(' ', array_merge($upper, array_reverse($lower))) . '"/>';
    }
    $path = [];
    foreach ($pts as $i => $pnt) {
        $path[] = ($i ? 'L' : 'M') . round($sx($pnt['x']), 1) . ',' . round($sy($pnt['g']), 1);
    }
    $svg .= '<path class="mhcat-chart-line" d="' . implode('', $path) . '"/>';
    foreach ($pts as $pnt) {
        if ($pnt['c'] === null) {
            continue;
        }
        $svg .= '<circle cx="' . round($sx($pnt['x']), 1) . '" cy="' . round($sy($pnt['g']), 1) . '" r="3.5" class="'
            . ($pnt['c'] ? 'mhcat-chart-right' : 'mhcat-chart-wrong') . '"/>';
    }
    $svg .= '<text x="' . (($w - $pr + $pl) / 2) . '" y="' . ($h - 5) . '" text-anchor="middle" class="mhcat-chart-label">'
        . s(get_string('chart_question', 'mhcat')) . '</text>';

    echo html_writer::start_div('card mt-3');
    echo html_writer::start_div('card-body');
    echo $OUTPUT->heading(get_string('theta_trajectory', 'mhcat'), 5);
    echo '<svg class="mhcat-chart mhcat-chart-attempt" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="'
        . s(get_string('theta_trajectory', 'mhcat')) . '" xmlns="http://www.w3.org/2000/svg">' . $svg . '</svg>';
    echo html_writer::div(get_string('chart_legend', 'mhcat'), 'small text-muted mt-2');
    echo html_writer::end_div();
    echo html_writer::end_div();
}

if (has_capability('mod/mhcat:grantattempt', $context)) {
    echo html_writer::start_div('card mt-4', ['id' => 'mhcat-label']);
    echo html_writer::start_div('card-body');
    echo $OUTPUT->heading(get_string('col_label', 'mhcat'), 5);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $selfurl->out(false),
        'class' => 'd-flex gap-2 align-items-end']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'label']);
    echo html_writer::select(
        ['' => get_string('label_none', 'mhcat'), 'entry' => get_string('label_entry', 'mhcat'),
        'exit' => get_string('label_exit', 'mhcat')],
        'purpose',
        (string) ($attempt->purpose ?? ''),
        false,
        ['class' => 'form-select w-auto', 'aria-label' => get_string('col_label', 'mhcat')]
    );
    echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-secondary',
        'value' => get_string('savechanges')]);
    echo html_writer::end_tag('form');
    echo html_writer::end_div();
    echo html_writer::end_div();

    echo html_writer::start_div('card mt-4', ['id' => 'mhcat-grant']);
    echo html_writer::start_div('card-body');
    echo $OUTPUT->heading(get_string('allownewsitting', 'mhcat'), 5);
    echo html_writer::tag('p', get_string('grant_desc', 'mhcat'), ['class' => 'small text-muted']);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $selfurl->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'grant']);
    echo html_writer::label(get_string('grant_reason', 'mhcat'), 'mhcat-grant-reason', false, ['class' => 'form-label']);
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'reason', 'id' => 'mhcat-grant-reason',
        'class' => 'form-control mb-2', 'maxlength' => 255, 'required' => 'required']);
    if ($attempt->status === 'completed') {
        echo html_writer::div(
            html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'setaside', 'value' => 1,
                'id' => 'mhcat-grant-setaside', 'class' => 'form-check-input']) .
            html_writer::label(
                get_string('grant_setaside', 'mhcat'),
                'mhcat-grant-setaside',
                false,
                ['class' => 'form-check-label']
            ),
            'form-check mb-2'
        );
    }
    echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
        'value' => get_string('allownewsitting', 'mhcat')]);
    echo html_writer::end_tag('form');

    $grants = $DB->get_records('mhcat_grants', ['catquizid' => $mhcat->id, 'userid' => $user->id], 'timecreated DESC');
    if ($grants) {
        $items = [];
        foreach ($grants as $g) {
            $by = core_user::get_user($g->grantedby);
            $items[] = get_string('grant_line', 'mhcat', (object) [
                'date' => userdate($g->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                'name' => $by ? fullname($by) : '-',
                'reason' => s((string) $g->reason),
                'state' => get_string($g->attemptid ? 'grant_used' : 'grant_open', 'mhcat'),
            ]) . ($g->setaside ? ' ' . get_string('grant_withsetaside', 'mhcat', (int) $g->setaside) : '');
        }
        echo html_writer::alist($items, ['class' => 'small mt-3 mb-0']);
    }
    echo html_writer::end_div();
    echo html_writer::end_div();
}

echo $OUTPUT->footer();
