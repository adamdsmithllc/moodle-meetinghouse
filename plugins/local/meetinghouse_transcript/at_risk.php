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
 * Cross-cohort at-risk students report. Reuses the early_warning engine.
 *
 * Scope auto-detects:
 *  - Admins / users with local/meetinghouse_transcript:manage or :viewall see all cohorts.
 *  - Other viewers see only the cohorts they are assigned to coordinate.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();

$syscontext = context_system::instance();
$cohortfilter = optional_param('cohortid', 0, PARAM_INT);
$severity = optional_param('severity', 'all', PARAM_ALPHA); // One of all, high or medium.

$PAGE->set_url('/local/meetinghouse_transcript/at_risk.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('at_risk_heading', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('at_risk_heading', 'local_meetinghouse_transcript'));

// Determine visible cohorts based on viewer permissions.
$canseeall = is_siteadmin()
    || has_capability('local/meetinghouse_transcript:manage', $syscontext)
    || has_capability('local/meetinghouse_transcript:viewall', $syscontext);

// Viewall and manage holders see their school's cohorts. Anyone else needs
// the cohort reports capability as well as a coordinator mapping, so a
// mapping left behind after a role was taken away opens nothing.
if (!$canseeall) {
    \local_meetinghouse_transcript\report_access::require_can('local/meetinghouse_transcript:viewcohortreports');
}

$cohorts = [];
if ($canseeall) {
    $cohorts = school_scope::cohorts('id, name');
} else {
    // Limit to cohorts this user coordinates.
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
    echo $OUTPUT->heading(get_string('at_risk_heading', 'local_meetinghouse_transcript'));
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

// Restrict to active (currently running) cohorts.
$runningids = array_flip(
    \local_meetinghouse_transcript\cohort_analytics::filter_running_cohorts(array_keys($cohorts))
);
$cohorts = array_filter($cohorts, fn($c) => isset($runningids[(int) $c->id]));

if (empty($cohorts)) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('at_risk_heading', 'local_meetinghouse_transcript'));
    echo $OUTPUT->notification(
        get_string('at_risk_no_active_cohorts', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Apply cohort filter.
$targetcohorts = ($cohortfilter > 0 && isset($cohorts[$cohortfilter]))
    ? [$cohortfilter => $cohorts[$cohortfilter]]
    : $cohorts;

// Aggregate warnings across target cohorts.
$rows = [];
$cohortnames = [];
foreach ($targetcohorts as $c) {
    $cohortnames[$c->id] = format_string($c->name);
    $groupmap = \local_meetinghouse_transcript\cohort_analytics::get_member_group_map((int) $c->id);
    $warnings = \local_meetinghouse_transcript\early_warning::get_cohort_warnings((int) $c->id);
    foreach ($warnings as $w) {
        if (empty($w->student)) {
            continue;
        }
        // Count severity types for this student.
        $highcount = 0;
        $medcount = 0;
        $typeset = [];
        foreach ($w->warnings as $ww) {
            if ($ww->severity === 'high') {
                $highcount++;
            } else if ($ww->severity === 'medium') {
                $medcount++;
            }
            $typeset[$ww->type] = true;
        }

        $row = new \stdClass();
        $row->userid = (int) $w->userid;
        $row->student = $w->student;
        $row->cohortid = (int) $c->id;
        $row->cohortname = $cohortnames[$c->id];
        $row->groupname = $groupmap[(int) $w->userid] ?? '';
        $row->warnings = $w->warnings;
        $row->warn_count = count($w->warnings);
        $row->high_count = $highcount;
        $row->med_count = $medcount;
        $row->types = array_keys($typeset);
        $row->severity_score = (int) ($w->severity ?? 0);
        $rows[] = $row;
    }
}

// Severity filter.
if ($severity === 'high') {
    $rows = array_values(array_filter($rows, fn($r) => $r->high_count > 0));
} else if ($severity === 'medium') {
    $rows = array_values(array_filter(
        $rows,
        fn($r) => $r->med_count > 0 || $r->high_count > 0
    ));
}

// Order: cohort, then class group, then student name.
// Grouped by class, alphabetical within each group; ungrouped last.
$nogrouplabel = get_string('at_risk_no_class', 'local_meetinghouse_transcript');
usort($rows, function ($a, $b) {
    if (($ac = strcasecmp($a->cohortname, $b->cohortname)) !== 0) {
        return $ac;
    }
    $ang = ($a->groupname === '') ? 1 : 0;
    $bng = ($b->groupname === '') ? 1 : 0;
    if ($ang !== $bng) {
        return $ang <=> $bng;
    }
    if (($gg = strcasecmp($a->groupname, $b->groupname)) !== 0) {
        return $gg;
    }
    if (($fn = strcasecmp($a->student->firstname ?? '', $b->student->firstname ?? '')) !== 0) {
        return $fn;
    }
    return strcasecmp($a->student->lastname ?? '', $b->student->lastname ?? '');
});

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('at_risk_heading', 'local_meetinghouse_transcript'));

// Summary.
$totalhigh = array_sum(array_map(fn($r) => $r->high_count, $rows));
$totalmed = array_sum(array_map(fn($r) => $r->med_count, $rows));
$studentcount = count($rows);

echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('students_flagged', 'local_meetinghouse_transcript'),
     'value' => $studentcount, 'color' => 'text-danger'],
    ['label' => get_string('high_severity', 'local_meetinghouse_transcript'),
     'value' => $totalhigh, 'color' => 'text-danger'],
    ['label' => get_string('medium_severity', 'local_meetinghouse_transcript'),
     'value' => $totalmed, 'color' => 'text-warning'],
    ['label' => get_string('at_risk_cohorts_covered', 'local_meetinghouse_transcript'),
     'value' => count($targetcohorts), 'color' => 'text-muted'],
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
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

// Filters.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
]);

// Cohort filter (only when viewer has 2+ cohorts in scope).
if (count($cohorts) >= 2) {
    $cohortopts = [0 => get_string('allcohorts_filter', 'local_meetinghouse_transcript')];
    foreach ($cohorts as $c) {
        $cohortopts[$c->id] = format_string($c->name);
    }
    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('cohort', 'local_meetinghouse_transcript'),
        ['for' => 'cohortid', 'class' => 'form-label small mb-1']
    );
    echo html_writer::select(
        $cohortopts,
        'cohortid',
        $cohortfilter,
        false,
        ['id' => 'cohortid', 'class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();
}

// Severity filter.
$sevopts = [
    'all' => get_string('severity_all', 'local_meetinghouse_transcript'),
    'medium' => get_string('severity_medium_plus', 'local_meetinghouse_transcript'),
    'high' => get_string('severity_high_only', 'local_meetinghouse_transcript'),
];
echo html_writer::start_div();
echo html_writer::tag(
    'label',
    get_string('severity', 'local_meetinghouse_transcript'),
    ['for' => 'severity', 'class' => 'form-label small mb-1']
);
echo html_writer::select(
    $sevopts,
    'severity',
    $severity,
    false,
    ['id' => 'severity', 'class' => 'form-select form-select-sm']
);
echo html_writer::end_div();

echo html_writer::tag(
    'button',
    get_string('apply', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::end_tag('form');

// Empty state.
if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('at_risk_none', 'local_meetinghouse_transcript'),
        'success'
    );
    echo $OUTPUT->footer();
    exit;
}

// Legend.
echo html_writer::tag(
    'p',
    get_string('at_risk_severity_help', 'local_meetinghouse_transcript'),
    ['class' => 'small text-muted mb-2']
);

// Table.
$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    get_string('student', 'local_meetinghouse_transcript'),
    get_string('at_risk_flags', 'local_meetinghouse_transcript'),
    get_string('severity', 'local_meetinghouse_transcript'),
    '',
];

$currentsection = null;
foreach ($rows as $r) {
    $s = $r->student;

    // Section header row when the cohort or class group changes.
    $grp = $r->groupname !== '' ? $r->groupname : $nogrouplabel;
    $section = $r->cohortname . "\0" . $grp;
    if ($section !== $currentsection) {
        $currentsection = $section;
        $sechead = new html_table_cell(
            html_writer::tag('span', s($r->cohortname), ['class' => 'fw-bold me-2']) .
            html_writer::tag(
                'span',
                s($grp),
                ['class' => 'badge text-bg-light border fw-normal']
            )
        );
        $sechead->colspan = 4;
        $sechead->attributes['class'] = 'table-active';
        $table->data[] = new html_table_row([$sechead]);
    }

    // Student cell.
    $studentcell = html_writer::tag(
        'div',
        s($s->name_en ?? ''),
        ['class' => 'fw-semibold']
    );
    if (!empty($s->native_name)) {
        $studentcell .= html_writer::tag(
            'div',
            s($s->native_name),
            ['class' => 'small text-muted', 'dir' => 'auto']
        );
    }

    // Flags cell: one line per flag, each showing the tag and the
    // figure behind it side by side. The tag is coloured by its own
    // severity (red = high, amber = medium) so a flag is never asserted
    // without the data that triggered it, and no expanding is required.
    $flagbadgeclass = [
        'high' => 'text-bg-danger',
        'medium' => 'text-bg-warning',
        'low' => 'text-bg-secondary',
    ];
    $flagcell = '';
    foreach ($r->warnings as $ww) {
        $cls = $flagbadgeclass[$ww->severity] ?? 'text-bg-secondary';
        $badge = html_writer::tag(
            'span',
            get_string('warning_type_' . $ww->type, 'local_meetinghouse_transcript'),
            ['class' => 'badge ' . $cls . ' me-2 flex-shrink-0']
        );
        $reason = html_writer::tag(
            'span',
            s($ww->message),
            ['class' => 'small text-muted']
        );
        $flagcell .= html_writer::tag(
            'div',
            $badge . $reason,
            ['class' => 'd-flex align-items-baseline mb-1']
        );
    }

    // Severity cell: one plain band - the most serious flag the student
    // has. Low, Medium, or High. Nothing to add up, no repeated counts.
    if ($r->high_count > 0) {
        $band = get_string('severity_band_high', 'local_meetinghouse_transcript');
        $bandclass = 'text-bg-danger';
    } else if ($r->med_count > 0) {
        $band = get_string('severity_band_medium', 'local_meetinghouse_transcript');
        $bandclass = 'text-bg-warning';
    } else {
        $band = get_string('severity_band_low', 'local_meetinghouse_transcript');
        $bandclass = 'text-bg-secondary';
    }
    $sevcell = html_writer::tag(
        'span',
        $band,
        ['class' => 'badge ' . $bandclass]
    );

    // Action: transcript view.
    $viewurl = new moodle_url(
        '/local/meetinghouse_transcript/view.php',
        ['users' => $r->userid]
    );
    $action = html_writer::link(
        $viewurl,
        get_string('view_transcript', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-sm btn-outline-primary']
    );

    $table->data[] = [
        $studentcell,
        $flagcell ?: '-',
        $sevcell,
        $action,
    ];
}

echo html_writer::table($table);

echo html_writer::tag(
    'p',
    get_string('at_risk_row_count', 'local_meetinghouse_transcript', count($rows)),
    ['class' => 'small text-muted']
);

echo $OUTPUT->footer();
