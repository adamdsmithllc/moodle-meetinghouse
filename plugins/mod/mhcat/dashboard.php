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
 * Results dashboard of one CAT Quiz activity for staff.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:viewallresults', $context);

// Attempts this viewer may count, as on the results report: when every center sits in one placement
// course, each coordinator is kept to their own center's group, and the dashboard totals must not
// reveal the other centers' numbers.
[$scopesql, $scopeparams] = \mod_mhcat\viewer_scope::sql($cm, $context, 'a.userid');
$scopebase = ['dq' => $mhcat->id, 'ds' => 'completed'] + $scopeparams;

$PAGE->set_url('/mod/mhcat/dashboard.php', ['id' => $cm->id]);
$PAGE->set_title(get_string('dashboard', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('dashboard', 'mhcat'));

// Summary cards.
$totalattempts = $DB->count_records_sql(
    "SELECT COUNT(1) FROM {mhcat_attempts} a WHERE a.catquizid = :dq AND a.status = :ds AND $scopesql",
    $scopebase
);
$totalitems = $DB->count_records('mhcat_items', ['catquizid' => $mhcat->id, 'status' => 1]);

$avgtheta = $DB->get_field_sql(
    "SELECT AVG(a.currenttheta) FROM {mhcat_attempts} a WHERE a.catquizid = :dq AND a.status = :ds AND $scopesql",
    $scopebase
);
$avgitems = $DB->get_field_sql(
    "SELECT AVG(a.itemsadministered) FROM {mhcat_attempts} a WHERE a.catquizid = :dq AND a.status = :ds AND $scopesql",
    $scopebase
);

echo html_writer::start_div('row mb-4');
$cards = [
    [get_string('dash_completed', 'mhcat'), $totalattempts, 'bg-primary'],
    [get_string('dash_activeitems', 'mhcat'), $totalitems, 'bg-success'],
    [get_string('dash_avgtheta', 'mhcat'), is_numeric($avgtheta) ? round((float) $avgtheta, 2) : ' - ', 'bg-info'],
    [get_string('dash_avgitems', 'mhcat'), is_numeric($avgitems) ? round((float) $avgitems, 1) : ' - ', 'bg-warning'],
];
foreach ($cards as [$label, $value, $bg]) {
    echo html_writer::start_div('col-md-3 mb-3');
    echo html_writer::start_div('card text-white ' . $bg);
    echo html_writer::start_div('card-body text-center');
    echo html_writer::tag('h3', $value, ['class' => 'card-title']);
    echo html_writer::tag('p', $label, ['class' => 'card-text']);
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

// CEFR distribution, read from the stored GSE so attempts finished under an
// earlier table count under today's levels. Past the reporting ceiling the
// stored GSE is capped, so staff get the estimate's own level (ruling N1).
$ceiling = \local_meetinghouse_core\cefr_mapper::normalize_ceiling($mhcat->reportceiling ?? null);
$cefrdist = [];
$abovecount = 0;
$rs = $DB->get_recordset_sql(
    "SELECT a.id, a.gselevel, a.currenttheta
       FROM {mhcat_attempts} a
      WHERE a.catquizid = :dq AND a.status = :ds AND a.gselevel IS NOT NULL AND $scopesql",
    $scopebase
);
foreach ($rs as $a) {
    $gse = (float) $a->gselevel;
    if (\local_meetinghouse_core\cefr_mapper::is_above(\local_meetinghouse_core\cefr_mapper::gse_to_band($gse, $ceiling))) {
        $gse = max(10.0, min(90.0, 50.0 + 10.0 * (float) $a->currenttheta));
        $abovecount++;
    }
    $band = \local_meetinghouse_core\cefr_mapper::gse_to_band($gse);
    $cefrdist[$band] = ($cefrdist[$band] ?? 0) + 1;
}
$rs->close();
uksort($cefrdist, fn($a, $b) =>
    \local_meetinghouse_core\cefr_mapper::rank($a) <=> \local_meetinghouse_core\cefr_mapper::rank($b));

if (!empty($cefrdist)) {
    echo $OUTPUT->heading(get_string('cefrdistribution', 'mhcat'), 3);
    $table = new html_table();
    $table->head = [get_string('dash_cefrlevel', 'mhcat'), get_string('dash_count', 'mhcat'),
        get_string('dash_percentage', 'mhcat')];
    $table->attributes['class'] = 'generaltable';

    foreach ($cefrdist as $level => $cnt) {
        $pct = $totalattempts > 0 ? round(($cnt / $totalattempts) * 100, 1) : 0;
        $cssclass = mhcat_cefr_css_class($level);
        $bar = html_writer::div('', 'progress-bar ' . $cssclass, [
            'style' => 'width:' . $pct . '%',
            'role' => 'progressbar',
        ]);

        $table->data[] = [
            html_writer::tag('span', s($level), ['class' => 'badge ' . $cssclass]),
            $cnt,
            html_writer::div($bar, 'progress mhcat-dash-bar') . ' ' . $pct . '%',
        ];
    }
    echo html_writer::table($table);
    if ($abovecount) {
        echo html_writer::tag('p', get_string('dashboard_abovenote', 'mhcat', (object) ['n' => $abovecount,
            'label' => \local_meetinghouse_core\cefr_mapper::ABOVE_PREFIX . $ceiling]), ['class' => 'small text-muted']);
    }
}

echo $OUTPUT->footer();
