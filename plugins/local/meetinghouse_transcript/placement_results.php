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
 * Per-cohort placement test results.
 *
 * CEFR level and sub-level
 * distributions, plus per-student detail showing their initial placement
 * (CEFR level and sub-level, GSE score, IELTS equivalent, completed date).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_core\cefr_mapper;

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$sort = optional_param('sort', 'name', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/placement_results.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('pr_heading', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('pr_heading', 'local_meetinghouse_transcript'));

// Same scope logic as the other coord reports.
$canseeall = is_siteadmin()
    || has_capability('local/meetinghouse_transcript:manage', $syscontext)
    || has_capability('local/meetinghouse_transcript:viewall', $syscontext);

// Viewall and manage holders see their school's cohorts. Anyone else needs
// the cohort reports capability as well as a coordinator mapping, so a
// mapping left behind after a role was taken away opens nothing.
if (!$canseeall) {
    \local_meetinghouse_transcript\report_access::require_can('local/meetinghouse_transcript:viewcohortreports');
}

if ($canseeall) {
    $cohorts = school_scope::cohorts('id, name');
} else {
    // A coordinator is still bounded by their school, so a mapping left
    // behind after they were removed from it shows nothing.
    $cohorts = school_scope::filter_cohorts($DB->get_records_sql(
        "SELECT DISTINCT c.id, c.name
           FROM {cohort} c
           JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
          WHERE cc.userid = :uid
       ORDER BY c.name ASC",
        ['uid' => $USER->id]
    ));
}

if (empty($cohorts)) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('pr_heading', 'local_meetinghouse_transcript'));
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
            : get_string(
                $canseeall ? 'no_cohorts_found' : 'at_risk_no_cohorts_assigned',
                'local_meetinghouse_transcript'
            ),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

if ($cohortid <= 0 || !isset($cohorts[$cohortid])) {
    $cohortid = (int) array_key_first($cohorts);
}
$cohort = $cohorts[$cohortid];

// Pull each member's initial placement.
$members = $DB->get_fieldset_select(
    'cohort_members',
    'userid',
    'cohortid = ?',
    [$cohortid]
);

$rows = [];
foreach ($members as $uid) {
    $user = $DB->get_record(
        'user',
        ['id' => $uid, 'deleted' => 0],
        'id, ' . implode(', ', \core_user\fields::get_name_fields())
    );
    if (!$user) {
        continue;
    }

    $native = $DB->get_field_sql(
        "SELECT d.data FROM {user_info_data} d
           JOIN {user_info_field} f ON f.id = d.fieldid
          WHERE d.userid = :uid AND f.shortname = 'native_name'",
        ['uid' => $uid]
    );

    $init = \local_meetinghouse_transcript\data_collector::get_initial_placement((int) $uid);

    $row = new \stdClass();
    $row->userid = (int) $uid;
    $row->name = fullname($user);
    $row->native_name = (string) ($native ?? '');
    $row->has_result = (bool) $init;
    $row->cefr = $init->cefr_computed ?? null;
    $row->cefr_sub = $init->cefr_sub ?? null;
    $row->gse = isset($init->gse_computed) ? (float) $init->gse_computed : null;
    $row->ielts = $init->ielts ?? null;
    $row->theta = isset($init->currenttheta) ? round((float) $init->currenttheta, 2) : null;
    $row->attempt_date = isset($init->timecreated) ? (int) $init->timecreated : null;
    $rows[] = $row;
}

// Sort. Levels sort in scale order (Pre-A1 first), ties broken by GSE;
// students with no result sort after every level.
$bylevel = fn($a, $b) => [cefr_mapper::rank($a->cefr_sub ?? $a->cefr), $a->gse ?? -1]
    <=> [cefr_mapper::rank($b->cefr_sub ?? $b->cefr), $b->gse ?? -1];
$sortmap = [
    'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
    'cefr' => $bylevel,
    'cefrsub' => $bylevel,
    'gse' => fn($a, $b) => ($a->gse ?? -1) <=> ($b->gse ?? -1),
    'ielts' => $bylevel,
    'date' => fn($a, $b) => ($a->attempt_date ?? 0) <=> ($b->attempt_date ?? 0),
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// Distributions.
$cefrdist = [];
$subdist = [];
$missing = 0;
foreach ($rows as $r) {
    if (!$r->has_result) {
        $missing++;
        continue;
    }
    if ($r->cefr) {
        $cefrdist[$r->cefr] = ($cefrdist[$r->cefr] ?? 0) + 1;
    }
    if ($r->cefr_sub) {
        $subdist[$r->cefr_sub] = ($subdist[$r->cefr_sub] ?? 0) + 1;
    }
}

// Both distributions in scale order.
$byrank = fn($a, $b) => cefr_mapper::rank($a) <=> cefr_mapper::rank($b);
$cefrsorted = $cefrdist;
uksort($cefrsorted, $byrank);
uksort($subdist, $byrank);
$chartcolors = [];
foreach (array_merge(array_keys($cefrsorted), array_keys($subdist)) as $lvl) {
    $chartcolors[$lvl] = cefr_mapper::band_colors($lvl)['bg'];
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pr_heading', 'local_meetinghouse_transcript')
    . ': ' . format_string($cohort->name));

// Cohort selector.
if (count($cohorts) > 1) {
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => $PAGE->url->out_omit_querystring(),
        'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
    ]);
    $opts = [];
    foreach ($cohorts as $c) {
        $opts[$c->id] = format_string($c->name);
    }
    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('cohort', 'local_meetinghouse_transcript'),
        ['for' => 'cohortid', 'class' => 'form-label small mb-1']
    );
    echo html_writer::select(
        $opts,
        'cohortid',
        $cohortid,
        false,
        ['id' => 'cohortid', 'class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();
    echo html_writer::tag(
        'button',
        get_string('apply', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
    );
    echo html_writer::end_tag('form');
}

// Summary cards.
echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('students', 'local_meetinghouse_transcript'),
     'value' => count($rows), 'color' => ''],
    ['label' => get_string('pr_tested', 'local_meetinghouse_transcript'),
     'value' => count($rows) - $missing, 'color' => ''],
    ['label' => get_string('pr_missing', 'local_meetinghouse_transcript'),
     'value' => $missing,
     'color' => $missing > 0 ? 'text-warning' : 'text-success'],
    ['label' => get_string('pr_levels', 'local_meetinghouse_transcript'),
     'value' => count($cefrsorted),
     'color' => ''],
];
foreach ($cards as $card) {
    echo html_writer::start_div('col-6 col-md-3');
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body py-2 px-3');
    echo html_writer::tag('div', $card['label'], ['class' => 'small text-muted']);
    echo html_writer::tag(
        'div',
        $card['value'],
        ['class' => 'h4 mb-0 ' . $card['color']]
    );
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

// Distribution charts - two side-by-side, drawn by Moodle's own chart API.
if (!empty($cefrsorted) || !empty($subdist)) {
    // One light-to-dark ramp from Pre-A1 to C2 (local_meetinghouse_core\cefr_mapper).
    $levelchart = function (array $dist) use ($chartcolors): \core\chart_bar {
        $series = new \core\chart_series(
            get_string('students', 'local_meetinghouse_transcript'),
            array_values($dist)
        );
        $series->set_colors(array_map(fn($lvl) => $chartcolors[$lvl] ?? '#6c757d', array_keys($dist)));
        $chart = new \core\chart_bar();
        $chart->set_labels(array_map('strval', array_keys($dist)));
        $chart->add_series($series);
        $chart->set_legend_options(['display' => false]);
        $yaxis = $chart->get_yaxis(0, true);
        $yaxis->set_min(0);
        $yaxis->set_stepsize(1);
        return $chart;
    };

    echo html_writer::start_div('row g-3 mb-3');

    if (!empty($cefrsorted)) {
        echo html_writer::start_div('col-md-6');
        echo html_writer::start_div('card');
        echo html_writer::start_div('card-body');
        echo html_writer::tag(
            'h6',
            get_string('pr_cefr_distribution', 'local_meetinghouse_transcript'),
            ['class' => 'card-title']
        );
        echo $OUTPUT->render($levelchart($cefrsorted));
        echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
    }

    if (!empty($subdist)) {
        echo html_writer::start_div('col-md-6');
        echo html_writer::start_div('card');
        echo html_writer::start_div('card-body');
        echo html_writer::tag(
            'h6',
            get_string('pr_cefr_sub_distribution', 'local_meetinghouse_transcript'),
            ['class' => 'card-title']
        );
        echo $OUTPUT->render($levelchart($subdist));
        echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
    }

    echo html_writer::end_div();
}

// Per-student detail table.
$sortlink = function (string $key, string $label)
 use ($PAGE, $OUTPUT, $sort, $dir, $cohortid): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url($PAGE->url, [
        'cohortid' => $cohortid,
        'sort' => $key, 'dir' => $newdir,
    ]);
    $arrow = '';
    if ($sort === $key) {
        $arrow = ' ' . ($dir === 'asc'
            ? $OUTPUT->pix_icon('t/sort_asc', get_string('asc'))
            : $OUTPUT->pix_icon('t/sort_desc', get_string('desc')));
    }
    return html_writer::link(
        $url,
        s($label) . $arrow,
        ['class' => 'text-decoration-none']
    );
};

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('pr_no_students', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('name', get_string('student', 'local_meetinghouse_transcript')),
    $sortlink('cefr', get_string('pr_cefr', 'local_meetinghouse_transcript')),
    $sortlink('cefrsub', get_string('pr_cefr_sub', 'local_meetinghouse_transcript')),
    $sortlink('gse', get_string('pr_gse', 'local_meetinghouse_transcript')),
    $sortlink('ielts', get_string('pr_ielts', 'local_meetinghouse_transcript')),
    get_string('pr_theta', 'local_meetinghouse_transcript'),
    $sortlink('date', get_string('pr_date', 'local_meetinghouse_transcript')),
];

foreach ($rows as $r) {
    $namecell = html_writer::tag(
        'span',
        s($r->name),
        ['class' => 'fw-semibold']
    );
    if ($r->native_name) {
        $namecell .= html_writer::tag(
            'div',
            s($r->native_name),
            ['class' => 'small text-muted', 'dir' => 'auto']
        );
    }

    if (!$r->has_result) {
        $table->data[] = [
            $namecell,
            html_writer::tag(
                'span',
                get_string('pr_not_tested', 'local_meetinghouse_transcript'),
                ['class' => 'badge text-bg-warning']
            ),
            '-', '-', '-', '-', '-',
        ];
        continue;
    }

    $table->data[] = [
        $namecell,
        $r->cefr ? html_writer::tag(
            'span',
            s($r->cefr),
            ['class' => 'badge', 'style' => cefr_mapper::band_style($r->cefr)]
        ) : '-',
        $r->cefr_sub ? html_writer::tag(
            'span',
            s($r->cefr_sub),
            ['class' => 'badge', 'style' => cefr_mapper::band_style($r->cefr_sub)]
        ) : '-',
        $r->gse !== null ? (string) $r->gse : '-',
        $r->ielts ? s($r->ielts) : '-',
        $r->theta !== null ? (string) $r->theta : '-',
        $r->attempt_date
            ? userdate($r->attempt_date, get_string('strftimedatefullshort', 'langconfig'))
            : '-',
    ];
}

echo html_writer::table($table);
echo $OUTPUT->footer();
