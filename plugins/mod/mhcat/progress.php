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
 * Progress across sittings for staff: one student over time, or a cohort.
 *
 * Progress across sittings, for staff: one student over time, or a cohort
 * (or the whole course) from entry to latest. Candidates never see it.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

$id       = required_param('id', PARAM_INT);
$userid   = optional_param('userid', 0, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);

$cm     = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat  = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:viewallresults', $context);

[$scopesql, $scopeparams] = \mod_mhcat\viewer_scope::sql($cm, $context, 'u.id');
$visible = function (int $uid) use ($DB, $scopesql, $scopeparams): bool {
    return $DB->record_exists_sql("SELECT 1 FROM {user} u WHERE u.id = :puid AND $scopesql", ['puid' => $uid] + $scopeparams);
};
$scopeclass = '\local_meetinghouse_transcript\school_scope';
if ($cohortid > 0 && class_exists($scopeclass) && !$scopeclass::can_see_cohort($cohortid)) {
    $cohortid = 0;
}

$verdicttext = function (?string $verdict): string {
    if ($verdict === null || $verdict === '') {
        return '';
    }
    $key = 'verdict_' . $verdict;
    return get_string_manager()->string_exists($key, 'mhcat') ? get_string($key, 'mhcat') : $verdict;
};
$verdictbadge = function (?string $verdict) use ($verdicttext): string {
    if ($verdict === null || $verdict === '') {
        return '-';
    }
    $cls = ['gain' => 'bg-success', 'drop' => 'bg-danger'][$verdict] ?? 'bg-light text-dark border';
    return html_writer::tag('span', s($verdicttext($verdict)), ['class' => 'badge ' . $cls]);
};
$signed = fn($v) => $v === null ? '-' : (($v > 0 ? '+' : '') . format_float((float) $v, 1));
$labeltext = fn($p) => in_array($p, ['entry', 'exit'], true) ? get_string('label_' . $p, 'mhcat') : '';
$gsecell = function (stdClass $r): string {
    [$gse, $range] = mhcat_staff_gse_text((array) $r);
    return s($gse) . html_writer::div(s($range), 'small text-muted');
};
$cmids = [];
$cmidof = function (int $catquizid) use (&$cmids, $course): int {
    if (!isset($cmids[$catquizid])) {
        $qcm = get_coursemodule_from_instance('mhcat', $catquizid, $course->id, false, IGNORE_MISSING);
        $cmids[$catquizid] = $qcm ? (int) $qcm->id : 0;
    }
    return $cmids[$catquizid];
};

$url = new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id]);
if ($userid) {
    $url->param('userid', $userid);
} else if ($cohortid) {
    $url->param('cohortid', $cohortid);
}
$PAGE->set_url($url);
$PAGE->set_title(get_string('progress', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo html_writer::link(
    new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id]),
    get_string('backtoreport', 'mhcat'),
    ['class' => 'btn btn-sm btn-outline-secondary mb-3']
);
echo $OUTPUT->heading(get_string('progress', 'mhcat'));

if ($userid) {
    $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);
    if (!$visible($userid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('progress', 'mhcat'));
    }
    echo $OUTPUT->heading(fullname($user), 3);
    $rows = array_values(\mod_mhcat\api::get_progress($userid, (int) $course->id));
    if (!$rows) {
        echo $OUTPUT->notification(get_string('progress_none', 'mhcat'), 'info');
        echo $OUTPUT->footer();
        exit;
    }
    if (array_filter($rows, fn($r) => empty($r->calibrated))) {
        echo $OUTPUT->notification(get_string('provisional', 'mhcat'), 'info', false);
    }

    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = [get_string('col_date', 'mhcat'), get_string('activity'), get_string('col_label', 'mhcat'),
        get_string('col_level', 'mhcat'), get_string('col_gse', 'mhcat'), get_string('col_answered', 'mhcat'),
        get_string('col_effort', 'mhcat'), get_string('change', 'mhcat'), get_string('verdict', 'mhcat')];
    foreach ($rows as $r) {
        $check = in_array((string) ($r->effortlevel ?? ''), ['medium', 'high'], true);
        $qcmid = $cmidof((int) $r->catquizid);
        $date = userdate((int) $r->timefinished, get_string('strftimedate', 'langconfig'));
        $table->data[] = [
            $qcmid ? html_writer::link(new moodle_url(
                '/mod/mhcat/attempt_detail.php',
                ['id' => $qcmid, 'attemptid' => $r->attemptid]
            ), $date) : $date,
            s(format_string($r->quizname)),
            s($labeltext($r->purpose ?? '')),
            mhcat_staff_level_html($r->cefr_sub, $r->cefr ?? $r->cefr_sub, $r->est_sub),
            $gsecell($r),
            (int) $r->answered,
            get_string($check ? 'effort_check' : 'effort_noconcerns', 'mhcat'),
            $signed($r->change ?? null),
            $verdictbadge($r->verdict ?? null),
        ];
    }
    echo html_writer::table($table);

    // GSE over time with 95% range bars, drawn on the server as inline SVG (no chart library).
    $w = 720;
    $h = 260;
    $pl = 45;
    $pr = 20;
    $pt = 15;
    $pb = 40;
    $n = count($rows);
    $sx = fn($i) => $n > 1 ? $pl + $i * ($w - $pl - $pr) / ($n - 1) : ($w + $pl - $pr) / 2;
    $sy = fn($g) => $pt + (1 - (max(10, min(90, (float) $g)) - 10) / 80) * ($h - $pt - $pb);
    $svg = '';
    for ($g = 10; $g <= 90; $g += 10) {
        $y = round($sy($g), 1);
        $svg .= '<line x1="' . $pl . '" y1="' . $y . '" x2="' . ($w - $pr) . '" y2="' . $y . '" class="mhcat-chart-grid"/>'
            . '<text x="' . ($pl - 6) . '" y="' . ($y + 4) . '" text-anchor="end" class="mhcat-chart-label">' . $g . '</text>';
    }
    $line = [];
    foreach ($rows as $i => $r) {
        $x = round($sx($i), 1);
        $svg .= '<line x1="' . $x . '" y1="' . round($sy($r->gse_upper), 1) . '" x2="' . $x . '" y2="'
            . round($sy($r->gse_lower), 1) . '" class="mhcat-chart-range"/>';
        $line[] = ($i ? 'L' : 'M') . $x . ',' . round($sy($r->raw_gse), 1);
        $svg .= '<text x="' . $x . '" y="' . ($h - 20) . '" text-anchor="middle" class="mhcat-chart-label">'
            . s(userdate((int) $r->timefinished, '%d %b %Y')) . '</text>';
        $svg .= '<text x="' . $x . '" y="' . ($h - 6) . '" text-anchor="middle" class="mhcat-chart-label">'
            . s(!empty($r->above) ? $r->cefr_sub . ' (' . $r->est_sub . ')' : $r->cefr_sub) . '</text>';
    }
    $svg .= '<path d="' . implode('', $line) . '" class="mhcat-chart-line"/>';
    foreach ($rows as $i => $r) {
        $svg .= '<circle cx="' . round($sx($i), 1) . '" cy="' . round($sy($r->raw_gse), 1) . '" r="4" class="mhcat-chart-point"/>';
    }
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body');
    echo '<svg class="mhcat-chart mhcat-chart-progress" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="'
        . s(get_string('progress_chart', 'mhcat')) . '" xmlns="http://www.w3.org/2000/svg">' . $svg . '</svg>';
    echo html_writer::div(get_string('progress_chartlegend', 'mhcat'), 'small text-muted mt-2');
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::tag('p', get_string('progress_verdicthelp', 'mhcat'), ['class' => 'small text-muted mt-3']);
    echo $OUTPUT->footer();
    exit;
}

// Cohort or whole course.
$cohorts = $DB->get_records_sql(
    "SELECT DISTINCT c.id, c.name
       FROM {cohort} c
       JOIN {cohort_members} m ON m.cohortid = c.id
       JOIN {user} u ON u.id = m.userid
       JOIN {mhcat_attempts} a ON a.userid = u.id
       JOIN {mhcat} q ON q.id = a.catquizid AND q.course = :courseid
      WHERE $scopesql
   ORDER BY c.name",
    ['courseid' => $course->id] + $scopeparams
);
if (class_exists($scopeclass)) {
    $cohorts = $scopeclass::filter_cohorts($cohorts);
}
if ($cohorts) {
    $options = [0 => get_string('wholecourse', 'mhcat')];
    foreach ($cohorts as $c) {
        $options[$c->id] = format_string($c->name);
    }
    $select = new single_select(
        new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id]),
        'cohortid',
        $options,
        $cohortid,
        null
    );
    $select->label = get_string('filterbycohort', 'mhcat');
    echo html_writer::div($OUTPUT->render($select), 'mb-3');
}

$cohortdata = \mod_mhcat\api::get_cohort_progress($cohortid, (int) $course->id);
// The summary is recounted below over the rows this viewer may see.
$rows = array_values(array_filter($cohortdata['rows'] ?? [], fn($r) => $visible((int) $r->userid)));
if (!$rows) {
    echo $OUTPUT->notification(get_string('progress_none', 'mhcat'), 'info');
    echo $OUTPUT->footer();
    exit;
}

$counts = ['gain' => 0, 'within' => 0, 'drop' => 0];
$changes = [];
foreach ($rows as $r) {
    if (isset($r->verdict, $counts[$r->verdict])) {
        $counts[$r->verdict]++;
    }
    if (isset($r->change) && $r->change !== null) {
        $changes[] = (float) $r->change;
    }
}
$median = null;
if ($changes) {
    sort($changes);
    $m = count($changes);
    $median = $m % 2 ? $changes[intdiv($m, 2)] : ($changes[$m / 2 - 1] + $changes[$m / 2]) / 2;
}
echo html_writer::tag('p', get_string('progress_summary', 'mhcat', (object) [
    'gain' => $counts['gain'], 'within' => $counts['within'], 'drop' => $counts['drop'],
    'median' => $median === null ? '-' : $signed($median)]), ['class' => 'lead']);

$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = [get_string('col_name', 'mhcat'), get_string('progress_entry', 'mhcat'), get_string('progress_latest', 'mhcat'),
    get_string('progress_changegse', 'mhcat'), get_string('progress_changesub', 'mhcat'), get_string('verdict', 'mhcat'),
    get_string('progress_sittings', 'mhcat'), get_string('progress_days', 'mhcat')];
$users = $DB->get_records_list('user', 'id', array_unique(array_map(fn($r) => (int) $r->userid, $rows)));
foreach ($rows as $r) {
    $u = $users[(int) $r->userid] ?? null;
    $name = $u ? fullname($u) : (string) $r->userid;
    $entry = $r->entry ?? null;
    $latest = $r->latest ?? null;
    $cell = fn($a) => $a ? mhcat_cefr_badge($a->cefr_sub, $a->cefr ?? $a->cefr_sub) . ' ' . s(mhcat_staff_gse_text((array) $a)[0])
        . (!empty($a->above) ? html_writer::div(s(get_string('estimatelevel', 'mhcat', $a->est_sub)), 'small text-muted') : '')
        . html_writer::div(userdate((int) $a->timefinished, get_string('strftimedate', 'langconfig')), 'small text-muted') : '-';
    $table->data[] = [
        html_writer::link(new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id, 'userid' => $r->userid]), $name),
        $cell($entry),
        (int) ($r->sittings ?? 0) > 1 ? $cell($latest) : '-',
        $signed($r->change ?? null),
        $r->levelchange !== null ? (($r->levelchange > 0 ? '+' : '') . (int) $r->levelchange) : '-',
        $verdictbadge($r->verdict ?? null),
        (int) ($r->sittings ?? 0),
        isset($r->days) && $r->days !== null ? (int) $r->days : '-',
    ];
}
echo html_writer::table($table);
echo html_writer::tag('p', get_string('progress_verdicthelp', 'mhcat'), ['class' => 'small text-muted']);

echo $OUTPUT->footer();
