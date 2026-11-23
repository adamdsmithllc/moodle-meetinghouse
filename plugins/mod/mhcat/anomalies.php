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
 * Attempts the effort check flagged, highest level first.
 *
 * The integrity
 * analyzer is the only source of flags; this page only lists what it found.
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
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

$cm     = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat  = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:viewallresults', $context);

// The same viewer rule as the results report, from the one place that holds it.
[$scopesql, $scopeparams] = \mod_mhcat\viewer_scope::sql($cm, $context, 'a.userid');
$scopeclass = '\local_meetinghouse_transcript\school_scope';
if ($cohortid > 0 && class_exists($scopeclass) && !$scopeclass::can_see_cohort($cohortid)) {
    $cohortid = 0;
}
$cohortjoin = '';
$cohortparams = [];
if ($cohortid > 0) {
    $cohortjoin = 'JOIN {cohort_members} cfilter ON cfilter.userid = a.userid AND cfilter.cohortid = :cohortid';
    $cohortparams['cohortid'] = $cohortid;
}

$namefields = implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
$attempts = $DB->get_records_sql(
    "SELECT a.*, $namefields
       FROM {mhcat_attempts} a
       JOIN {user} u ON u.id = a.userid
       $cohortjoin
      WHERE a.catquizid = :catquizid AND a.status IN ('completed', 'superseded') AND $scopesql
   ORDER BY a.timemodified DESC",
    ['catquizid' => $mhcat->id] + $cohortparams + $scopeparams
);

// Older attempts carry no stored result and are analyzed here, so only their responses are loaded.
$needanalysis = array_keys(array_filter(
    $attempts,
    fn($a) => (string) ($a->effortlevel ?? '') === '' || empty($a->integrityflags)
));
$responses = [];
if ($needanalysis) {
    [$insql, $inparams] = $DB->get_in_or_equal($needanalysis, SQL_PARAMS_NAMED);
    $rs = $DB->get_recordset_sql(
        "SELECT r.*, i.difficulty
           FROM {mhcat_responses} r
      LEFT JOIN {mhcat_items} i ON i.id = r.itemid
          WHERE r.attemptid $insql
       ORDER BY r.attemptid, r.sequencenumber",
        $inparams
    );
    foreach ($rs as $r) {
        $responses[$r->attemptid][] = $r;
    }
    $rs->close();
}

$rank = ['high' => 3, 'medium' => 2, 'low' => 1, 'none' => 0, '' => 0];
$rows = [];
foreach ($attempts as $a) {
    $level = (string) ($a->effortlevel ?? '');
    $flags = !empty($a->integrityflags) ? json_decode($a->integrityflags, true) : null;
    $confidence = $a->confidence ?? null;
    if ($level === '' || !is_array($flags) || $confidence === null) {
        $analysis = (new \mod_mhcat\integrity_analyzer($mhcat, $a, $responses[$a->id] ?? []))->analyze();
        $level = $level !== '' ? $level : (string) $analysis->severity;
        $flags = $analysis->flags;
        $confidence = $analysis->confidence;
    }
    if (!$flags) {
        continue;
    }
    $closed = !empty($a->timefinished) ? (int) $a->timefinished : (int) $a->timemodified;
    $rows[] = (object) [
        'attempt' => $a,
        'level' => $level,
        'flags' => $flags,
        'confidence' => (int) $confidence,
        'closed' => $closed,
        'duration' => ($a->timestarted && $closed > $a->timestarted) ? $closed - (int) $a->timestarted : 0,
    ];
}
usort($rows, fn($x, $y) => [$rank[$y->level] ?? 0, $y->closed] <=> [$rank[$x->level] ?? 0, $x->closed]);

if ($download === 'csv') {
    $writer = new csv_export_writer();
    $writer->set_filename(clean_filename('mhcat_anomalies_' . $mhcat->id));
    $writer->add_data([get_string('col_name', 'mhcat'), get_string('csv_severity', 'mhcat'),
        get_string('csv_type', 'mhcat'), get_string('csv_detail', 'mhcat'), get_string('csv_items', 'mhcat'),
        get_string('accuracy', 'mhcat'), get_string('col_duration', 'mhcat'), get_string('col_date', 'mhcat'),
        get_string('csv_effortlevel', 'mhcat'), get_string('csv_effortflags', 'mhcat'),
        get_string('csv_rapidanswers', 'mhcat'), get_string('confidence_score', 'mhcat'),
        get_string('col_status', 'mhcat')]);
    foreach ($rows as $row) {
        $a = $row->attempt;
        $acc = $a->itemsadministered > 0 ? round(($a->itemscorrect / $a->itemsadministered) * 100, 1) . '%' : '';
        foreach ($row->flags as $f) {
            $writer->add_data([fullname($a), $f['severity'] ?? '', $f['type'] ?? '', strip_tags((string) ($f['detail'] ?? '')),
                (int) $a->itemsadministered, $acc, $row->duration ? gmdate('H:i:s', $row->duration) : '',
                userdate($row->closed, '%Y-%m-%d %H:%M', 99, false), $row->level, (string) ($a->effortflags ?? ''),
                (int) ($a->rapidcount ?? 0), $row->confidence . '%', $a->status]);
        }
    }
    $writer->download_file();
    exit;
}

$PAGE->set_url('/mod/mhcat/anomalies.php', ['id' => $cm->id, 'cohortid' => $cohortid]);
$PAGE->set_title(get_string('anomaly_analysis', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo html_writer::link(
    new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id, 'cohortid' => $cohortid]),
    get_string('backtoreport', 'mhcat'),
    ['class' => 'btn btn-sm btn-outline-secondary mb-3']
);
echo $OUTPUT->heading(get_string('anomaly_analysis', 'mhcat'));
echo html_writer::tag('p', get_string('anomaly_intro', 'mhcat'), ['class' => 'text-muted']);

if (!$rows) {
    echo $OUTPUT->notification(get_string('no_anomalies', 'mhcat'), 'success');
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::link(
    new moodle_url('/mod/mhcat/anomalies.php', ['id' => $cm->id, 'cohortid' => $cohortid, 'download' => 'csv']),
    get_string('downloadcsv', 'mhcat'),
    ['class' => 'btn btn-outline-secondary btn-sm mb-3']
);

$cangrant = has_capability('mod/mhcat:grantattempt', $context);
$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = [get_string('col_name', 'mhcat'), get_string('col_effort', 'mhcat'), get_string('evidence', 'mhcat'),
    get_string('col_answered', 'mhcat'), get_string('col_duration', 'mhcat'), get_string('col_date', 'mhcat'),
    get_string('actions')];
foreach ($rows as $row) {
    $a = $row->attempt;
    $detail = new moodle_url('/mod/mhcat/attempt_detail.php', ['id' => $cm->id, 'attemptid' => $a->id]);
    $check = in_array($row->level, ['medium', 'high'], true);
    $badge = html_writer::tag(
        'span',
        get_string($check ? 'effort_check' : 'effort_noconcerns', 'mhcat'),
        ['class' => 'badge ' . ($row->level === 'high'
            ? 'bg-danger'
            : ($check ? 'bg-warning text-dark' : 'bg-light text-dark border'))]
    );
    $evidence = [];
    foreach ($row->flags as $f) {
        $evidence[] = html_writer::tag(
            'span',
            s((string) ($f['severity'] ?? '')),
            ['class' => 'badge bg-light text-dark border me-1']
        )
            . s(strip_tags((string) ($f['detail'] ?? '')));
    }
    $actions = html_writer::link(
        $detail,
        get_string('viewattempt', 'mhcat'),
        ['class' => 'btn btn-sm btn-outline-primary me-1 mb-1']
    );
    if ($cangrant) {
        $actions .= html_writer::link(
            new moodle_url($detail, [], 'mhcat-grant'),
            get_string('allownewsitting', 'mhcat'),
            ['class' => 'btn btn-sm btn-outline-secondary mb-1']
        );
    }
    $name = fullname($a);
    if ($a->status === 'superseded') {
        $name .= ' ' . html_writer::tag('span', get_string('status_superseded', 'mhcat'), ['class' => 'badge bg-secondary']);
    }
    $table->data[] = [
        $name,
        $badge . html_writer::div(get_string('confidence_value', 'mhcat', $row->confidence), 'small text-muted'),
        html_writer::alist($evidence, ['class' => 'list-unstyled small mb-0']),
        (int) $a->itemsadministered,
        $row->duration ? gmdate('H:i:s', $row->duration) : '-',
        userdate($row->closed, get_string('strftimedatetimeshort', 'langconfig')),
        $actions,
    ];
}
echo html_writer::table($table);

echo $OUTPUT->footer();
