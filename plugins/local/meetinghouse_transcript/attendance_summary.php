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
 * Per-cohort attendance summary.
 *
 * One row per student with attendance %,
 * absences, lates, behavior score, and latest session status. Sortable
 * and CSV-exportable. Scoped to cohorts the viewer can see: admins/
 * viewall see all, coordinators see only their assigned cohorts.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();

$syscontext = context_system::instance();
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$sort = optional_param('sort', 'name', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);
$export = optional_param('export', '', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/attendance_summary.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('attendance_summary_heading', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('attendance_summary_heading', 'local_meetinghouse_transcript'));

// Visible cohorts, same logic as at_risk.php.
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
    echo $OUTPUT->heading(get_string('attendance_summary_heading', 'local_meetinghouse_transcript'));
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

// Default to first cohort if none picked.
if ($cohortid <= 0 || !isset($cohorts[$cohortid])) {
    $cohortid = (int) array_key_first($cohorts);
}
$cohort = $cohorts[$cohortid];

// Load attendance instance(s) serving this cohort.
$members = $DB->get_fieldset_sql(
    "SELECT userid FROM {cohort_members} WHERE cohortid = :cid",
    ['cid' => $cohortid]
);

$rows = [];
if (!empty($members)) {
    [$insql, $inparams] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED);
    $instances = $DB->get_records_sql(
        "SELECT DISTINCT ca.id AS instanceid, ca.name AS instancename, ca.course
           FROM {mhattendance} ca
           JOIN {enrol} e ON e.courseid = ca.course
           JOIN {user_enrolments} ue ON ue.enrolid = e.id
          WHERE ue.userid {$insql}
       ORDER BY ca.name",
        $inparams
    );

    // A program's shared register counts what its classes have on registers of their own, so those are not
    // added beside it. The latest mark is looked for on all of them.
    $counted = [];
    foreach ($instances as $inst) {
        if (\mod_mhattendance\shared_register::is_shared((int) $inst->instanceid)) {
            $others = array_diff(
                \mod_mhattendance\shared_register::registers_on_record((int) $inst->instanceid),
                [(int) $inst->instanceid]
            );
            $counted += array_fill_keys($others, true);
        }
    }
    $summed = array_diff_key($instances, $counted);

    // Build row per student, aggregating across instances.
    foreach ($members as $userid) {
        $user = $DB->get_record(
            'user',
            ['id' => $userid],
            'id, email, deleted, suspended, ' . implode(', ', \core_user\fields::get_name_fields())
        );
        if (!$user || $user->deleted) {
            continue;
        }

        // Native name via custom profile field.
        $native = $DB->get_field_sql(
            "SELECT d.data FROM {user_info_data} d
               JOIN {user_info_field} f ON f.id = d.fieldid
              WHERE d.userid = :uid AND f.shortname = 'native_name'",
            ['uid' => $userid]
        );

        // Aggregate across instances.
        $totalrecorded = 0;
        $present = 0;
        $absent = 0;
        $late = 0;
        $excused = 0;
        $latest = null;
        foreach ($summed as $inst) {
            $summary = \mod_mhattendance\api::get_attendance_summary(
                (int) $inst->instanceid,
                (int) $userid
            );
            $totalrecorded += $summary->total_recorded;
            $present += $summary->present;
            $absent += $summary->absent;
            $late += $summary->late;
            $excused += $summary->excused;
        }
        foreach ($instances as $inst) {
            $rec = \mod_mhattendance\api::get_latest_session(
                (int) $inst->instanceid,
                (int) $userid
            );
            if ($rec) {
                if (
                    !$latest || $rec->sessdate > $latest->sessdate
                    || ($rec->sessdate === $latest->sessdate
                        && $rec->sessionnumber > $latest->sessionnumber)
                ) {
                    $latest = $rec;
                }
            }
        }

        // Attendance pct: same formula as mod_mhattendance (present +
        // 0.5*late) / (recorded - excused).
        $denom = $totalrecorded - $excused;
        $pct = $denom > 0
            ? round((($present + ($late * 0.5)) / $denom) * 100, 1)
            : 100.0;

        // Behavior summary (aggregate across instances).
        $behdeduction = 0;
        $behincidents = 0;
        foreach ($summed as $inst) {
            $beh = \mod_mhattendance\api::get_behavior_summary(
                (int) $inst->instanceid,
                (int) $userid
            );
            $behdeduction += $beh->total_deduction;
            $behincidents += $beh->incident_count;
        }
        $behscore = max(0, 100 - $behdeduction);

        $row = new \stdClass();
        $row->userid = (int) $userid;
        $row->name = fullname($user);
        $row->native_name = (string) ($native ?? '');
        $row->total_recorded = $totalrecorded;
        $row->present = $present;
        $row->absent = $absent;
        $row->late = $late;
        $row->excused = $excused;
        $row->attendance_pct = $pct;
        $row->behavior_score = round($behscore, 1);
        $row->behavior_incidents = $behincidents;
        $row->latest = $latest;
        $rows[] = $row;
    }
}

// Sort.
$sortmap = [
    'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
    'attendance' => fn($a, $b) => $a->attendance_pct <=> $b->attendance_pct,
    'present' => fn($a, $b) => $a->present <=> $b->present,
    'absent' => fn($a, $b) => $a->absent <=> $b->absent,
    'late' => fn($a, $b) => $a->late <=> $b->late,
    'behavior' => fn($a, $b) => $a->behavior_score <=> $b->behavior_score,
    'latest' => fn($a, $b) =>
        (($a->latest->sessdate ?? 0) <=> ($b->latest->sessdate ?? 0)),
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// CSV export.
if ($export === 'csv') {
    $filename = clean_filename(
        format_string($cohort->name) . '_attendance_'
        . userdate(time(), '%Y%m%d') . '.csv'
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF"); // UTF-8 BOM.
    fputcsv($out, [
        get_string('name'),
        get_string('field_native_name', 'local_meetinghouse_transcript'),
        get_string('attsum_csv_recorded', 'local_meetinghouse_transcript'),
        get_string('present', 'local_meetinghouse_transcript'),
        get_string('absent', 'local_meetinghouse_transcript'),
        get_string('late', 'local_meetinghouse_transcript'),
        get_string('excused', 'local_meetinghouse_transcript'),
        get_string('attsum_csv_attendance_pct', 'local_meetinghouse_transcript'),
        get_string('attsum_csv_behavior_pct', 'local_meetinghouse_transcript'),
        get_string('incidents', 'local_meetinghouse_transcript'),
    ], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            $r->name, $r->native_name,
            $r->total_recorded, $r->present, $r->absent,
            $r->late, $r->excused, $r->attendance_pct,
            $r->behavior_score, $r->behavior_incidents,
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('attendance_summary_heading', 'local_meetinghouse_transcript')
    . ': ' . format_string($cohort->name));

// Cohort selector + export form.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
]);
if (count($cohorts) > 1) {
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
}
echo html_writer::tag(
    'button',
    get_string('apply', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
);

// Export link preserves current cohort.
$exporturl = new moodle_url($PAGE->url, [
    'cohortid' => $cohortid, 'export' => 'csv',
    'sort' => $sort, 'dir' => $dir,
]);
echo html_writer::link(
    $exporturl,
    get_string('export_csv', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::end_tag('form');

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('attendance_summary_empty', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Summary stats.
$attpool = array_map(fn($r) => $r->attendance_pct, $rows);
$avgatt = count($attpool) ? round(array_sum($attpool) / count($attpool), 1) : 0;
$below80 = count(array_filter($attpool, fn($p) => $p < 80));
$totalabsent = array_sum(array_map(fn($r) => $r->absent, $rows));
$totallate = array_sum(array_map(fn($r) => $r->late, $rows));

echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('students', 'local_meetinghouse_transcript'),
     'value' => count($rows), 'color' => ''],
    ['label' => get_string('outcomes_avg_attendance', 'local_meetinghouse_transcript'),
     'value' => $avgatt . '%',
     'color' => $avgatt < 80 ? 'text-danger' : 'text-success'],
    ['label' => get_string('below_80', 'local_meetinghouse_transcript'),
     'value' => $below80,
     'color' => $below80 > 0 ? 'text-warning' : ''],
    ['label' => get_string('total_absences_lates', 'local_meetinghouse_transcript'),
     'value' => $totalabsent . ' / ' . $totallate,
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

// Sortable header helper.
$sortlink = function (string $key, string $label) use ($PAGE, $OUTPUT, $sort, $dir, $cohortid): string {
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

$badges = ['P' => 'text-bg-success', 'A' => 'text-bg-danger',
    'L' => 'text-bg-warning', 'E' => 'text-bg-info'];

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('name', get_string('student', 'local_meetinghouse_transcript')),
    $sortlink('attendance', get_string('attendance_pct_short', 'local_meetinghouse_transcript')),
    $sortlink('present', get_string('present_short', 'local_meetinghouse_transcript')),
    $sortlink('absent', get_string('absent_short', 'local_meetinghouse_transcript')),
    $sortlink('late', get_string('late_short', 'local_meetinghouse_transcript')),
    get_string('excused_short', 'local_meetinghouse_transcript'),
    $sortlink('behavior', get_string('behavior_short', 'local_meetinghouse_transcript')),
    $sortlink('latest', get_string('latest', 'local_meetinghouse_transcript')),
];

foreach ($rows as $r) {
    // Name cell.
    $namecell = html_writer::tag('span', s($r->name), ['class' => 'fw-semibold']);
    if ($r->native_name) {
        $namecell .= html_writer::tag(
            'div',
            s($r->native_name),
            ['class' => 'small text-muted', 'dir' => 'auto']
        );
    }

    // Attendance % with color.
    $attcls = $r->attendance_pct < 80 ? 'text-danger fw-bold' : '';
    $attcell = html_writer::tag(
        'span',
        $r->attendance_pct . '%',
        ['class' => $attcls]
    );

    // Behavior % with color.
    $behcls = $r->behavior_score < 90 ? 'text-warning' : '';
    $behcell = html_writer::tag(
        'span',
        $r->behavior_score . '%',
        ['class' => $behcls]
    );

    // Latest cell.
    if ($r->latest) {
        $statuslabel = get_string(
            'status_' . strtolower($r->latest->status),
            'mhattendance'
        );
        $bc = $badges[$r->latest->status] ?? 'text-bg-secondary';
        $latestcell = html_writer::tag(
            'span',
            $statuslabel,
            ['class' => 'badge ' . $bc]
        );
        $latestcell .= ' ' . html_writer::tag(
            'small',
            get_string('attsum_latest_session', 'local_meetinghouse_transcript', (object) [
                'date' => userdate($r->latest->sessdate, get_string('strftimedateshortmonthabbr', 'langconfig')),
                'number' => (int) $r->latest->sessionnumber,
            ]),
            ['class' => 'text-muted']
        );
    } else {
        $latestcell = html_writer::tag('span', '-', ['class' => 'text-muted']);
    }

    $table->data[] = [
        $namecell,
        $attcell,
        $r->present,
        $r->absent,
        $r->late,
        $r->excused,
        $behcell,
        $latestcell,
    ];
}

echo html_writer::table($table);

echo $OUTPUT->footer();
