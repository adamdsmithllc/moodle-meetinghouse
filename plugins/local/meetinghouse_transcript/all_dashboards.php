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
 * Unified dashboard index.
 *
 * One row per cohort; columns link to every
 * dashboard variant: PM dashboard, coord/client portal, full cohort
 * report, weekly digest. Gives admins/PMs one-stop access to every
 * view of every cohort.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

if (
    !is_siteadmin()
    && !has_capability('local/meetinghouse_transcript:manage', $syscontext)
    && !has_capability('local/meetinghouse_transcript:viewall', $syscontext)
) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_view_all_dashboards', 'local_meetinghouse_transcript')
    );
}

$scope = optional_param('scope', 'running', PARAM_ALPHA);
$sort = optional_param('sort', 'name', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/all_dashboards.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('all_dashboards', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('all_dashboards', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('all_dashboards', 'local_meetinghouse_transcript'));
echo html_writer::tag(
    'p',
    get_string('ad_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted small']
);

// Scope toggle.
$runningurl = new moodle_url($PAGE->url, ['scope' => 'running', 'sort' => $sort, 'dir' => $dir]);
$allurl = new moodle_url($PAGE->url, ['scope' => 'all', 'sort' => $sort, 'dir' => $dir]);
echo html_writer::start_div('btn-group mb-3');
echo html_writer::link(
    $runningurl,
    get_string('scope_running', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'running' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::link(
    $allurl,
    get_string('scope_all', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'all' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::end_div();

// Load cohorts: a site admin sees every one, a school member their own.
$cohorts = school_scope::cohorts('id, name');
if (empty($cohorts)) {
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
        : get_string('no_cohorts_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Per-cohort quick metadata (student count, running status).
$now = time();
$running = \mod_mhattendance\api::get_active_cohorts();
$rows = [];
foreach ($cohorts as $c) {
    $row = new \stdClass();
    $row->id = (int) $c->id;
    $row->name = format_string($c->name);
    $row->student_count = (int) $DB->count_records(
        'cohort_members',
        ['cohortid' => $c->id]
    );

    // Date range from mhattendance instances serving any member.
    $dates = $DB->get_record_sql(
        "SELECT MIN(ca.startdate) AS mindate, MAX(ca.enddate) AS maxdate
           FROM {mhattendance} ca
           JOIN {enrol} e ON e.courseid = ca.course
           JOIN {user_enrolments} ue ON ue.enrolid = e.id
           JOIN {cohort_members} cm ON cm.userid = ue.userid
          WHERE cm.cohortid = :cid",
        ['cid' => $c->id]
    );
    $row->start_date = $dates && $dates->mindate ? (int) $dates->mindate : null;
    $row->end_date = $dates && $dates->maxdate ? (int) $dates->maxdate : null;
    // A class can run on after the last of those dates, when its register has none.
    $row->is_running = isset($running[$c->id]) || ($row->start_date && $row->end_date
        && $row->start_date <= $now && $row->end_date >= $now);

    if ($scope === 'running' && !$row->is_running) {
        continue;
    }
    if ($row->student_count === 0 && $scope === 'running') {
        continue;
    }
    $rows[] = $row;
}

if (empty($rows)) {
    echo $OUTPUT->notification(
        $scope === 'running'
            ? get_string('outcomes_no_running', 'local_meetinghouse_transcript')
            : get_string('no_cohorts_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Sort.
$sortmap = [
    'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
    'students' => fn($a, $b) => $a->student_count <=> $b->student_count,
    'start' => fn($a, $b) => ($a->start_date ?? 0) <=> ($b->start_date ?? 0),
    'end' => fn($a, $b) => ($a->end_date ?? 0) <=> ($b->end_date ?? 0),
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

$sortlink = function (string $key, string $label) use ($PAGE, $OUTPUT, $sort, $dir, $scope): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url(
        $PAGE->url,
        ['sort' => $key, 'dir' => $newdir, 'scope' => $scope]
    );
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

// Table header.
$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm align-middle';
$table->head = [
    $sortlink('name', get_string('cohort', 'local_meetinghouse_transcript')),
    $sortlink('students', get_string('students', 'local_meetinghouse_transcript')),
    $sortlink('start', get_string('outcomes_start', 'local_meetinghouse_transcript')),
    $sortlink('end', get_string('outcomes_end', 'local_meetinghouse_transcript')),
    get_string('ad_pm_dashboard', 'local_meetinghouse_transcript'),
    get_string('ad_cohort_report', 'local_meetinghouse_transcript'),
    get_string('ad_schedule', 'local_meetinghouse_transcript'),
    get_string('ad_warnings', 'local_meetinghouse_transcript'),
];

$btn = fn($url, $label) => html_writer::link(
    $url,
    $label,
    ['class' => 'btn btn-sm btn-outline-primary me-1 mb-1', 'target' => '_blank']
);

foreach ($rows as $r) {
    $namecell = html_writer::tag(
        'span',
        $r->name,
        ['class' => 'fw-semibold']
    );
    if ($r->is_running) {
        $namecell .= ' ' . html_writer::tag(
            'span',
            get_string('outcomes_running', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-success']
        );
    }

    $table->data[] = [
        $namecell,
        $r->student_count,
        $r->start_date
            ? userdate($r->start_date, get_string('strftimedatefullshort', 'langconfig'))
            : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $r->end_date
            ? userdate($r->end_date, get_string('strftimedatefullshort', 'langconfig'))
            : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $btn(
            new moodle_url(
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $r->id]
            ),
            get_string('ad_open', 'local_meetinghouse_transcript')
        ),
        $btn(
            new moodle_url(
                '/local/meetinghouse_transcript/cohort_report.php',
                ['cohortid' => $r->id]
            ),
            get_string('ad_open', 'local_meetinghouse_transcript')
        ),
        $btn(
            new moodle_url(
                '/local/meetinghouse_transcript/program_schedule.php',
                ['cohortid' => $r->id]
            ),
            get_string('ad_open', 'local_meetinghouse_transcript')
        ),
        $btn(
            new moodle_url(
                '/local/meetinghouse_transcript/warnings.php',
                ['cohortid' => $r->id]
            ),
            get_string('ad_open', 'local_meetinghouse_transcript')
        ),
    ];
}

echo html_writer::table($table);

echo html_writer::tag(
    'p',
    get_string('ad_note', 'local_meetinghouse_transcript'),
    ['class' => 'small text-muted']
);

echo $OUTPUT->footer();
