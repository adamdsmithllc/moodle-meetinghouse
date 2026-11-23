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
 * Cohort overview: every attendance register and group a cohort uses.
 *
 * Cohort overview: for a single cohort, list every (attendance instance, group)
 * pair where the cohort has members, with a sortable table showing students,
 * average attendance, latest session, and quick actions.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();

$cohortid = required_param('cohortid', PARAM_INT);
$sort = optional_param('sort', 'group', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);

// The rows below are filtered only by the module view capability, which
// students hold too. The school check is the one every site-wide attendance
// page uses, so a cohort of another school behaves like one that does not exist.
require_capability('mod/mhattendance:viewall', \context_system::instance());
if (!\mod_mhattendance\school_guard::can_see_cohort($cohortid)) {
    throw new \moodle_exception('nopermissions', 'error', '', get_string('cohort', 'mhattendance'));
}

$cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);

$PAGE->set_url('/mod/mhattendance/cohort_overview.php', ['cohortid' => $cohortid]);
$PAGE->set_context(\context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title(format_string($cohort->name));
$PAGE->set_heading(format_string($cohort->name));

echo $OUTPUT->header();
echo $OUTPUT->heading(
    get_string('cohort_overview_heading', 'mhattendance', format_string($cohort->name))
);

$rows = \mod_mhattendance\api::get_cohort_groups_overview($cohortid, $USER->id);

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('cohort_no_groups', 'mhattendance'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

// Apply sort.
$sortmap = [
    'course' => fn($a, $b) => strnatcasecmp($a->coursename, $b->coursename),
    'group' => fn($a, $b) => strnatcasecmp($a->groupname, $b->groupname),
    'students' => fn($a, $b) => $a->studentcount <=> $b->studentcount,
    'avg' => fn($a, $b) => ($a->avgpct ?? -1) <=> ($b->avgpct ?? -1),
    'latest' => fn($a, $b) => ($a->latestdate ?? 0) <=> ($b->latestdate ?? 0),
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// Helper to build a sortable column header.
$sorturl = function (string $key, string $label) use ($PAGE, $sort, $dir): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url($PAGE->url, ['sort' => $key, 'dir' => $newdir]);
    $arrow = '';
    if ($sort === $key) {
        $arrow = ' ' . ($dir === 'asc' ? '&#9650;' : '&#9660;');
    }
    return html_writer::link(
        $url,
        s($label) . $arrow,
        ['class' => 'text-decoration-none']
    );
};

// Badge map for the latest-session column.
$badges = [
    'P' => 'text-bg-success',
    'A' => 'text-bg-danger',
    'L' => 'text-bg-warning',
    'E' => 'text-bg-info',
];

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sorturl('course', get_string('course')),
    $sorturl('group', get_string('group', 'mhattendance')),
    $sorturl('students', get_string('students', 'mhattendance')),
    $sorturl('avg', get_string('attendance_pct', 'mhattendance')),
    $sorturl('latest', get_string('latest', 'mhattendance')),
    '',
];

foreach ($rows as $r) {
    $groupcell = html_writer::tag('div', s($r->groupname), ['class' => 'fw-semibold']);
    $groupcell .= html_writer::tag(
        'div',
        s($r->instancename),
        ['class' => 'small text-muted']
    );

    // Avg % cell.
    if ($r->avgpct === null) {
        $avgcell = html_writer::tag('span', '-', ['class' => 'text-muted']);
    } else {
        $cls = $r->avgpct < \mod_mhattendance\api::attendance_warning() ? 'text-danger fw-bold' : '';
        $avgcell = html_writer::tag('span', $r->avgpct . '%', ['class' => $cls]);
    }

    // Latest cell.
    if ($r->lateststatus) {
        $statuslabel = \mod_mhattendance\api::status_label((string) $r->lateststatus);
        $badgeclass = $badges[$r->lateststatus] ?? 'text-bg-secondary';
        $latestcell = html_writer::tag(
            'span',
            $statuslabel,
            ['class' => 'badge ' . $badgeclass]
        );
        $latestcell .= ' ' . html_writer::tag(
            'small',
            userdate($r->latestdate, '%d %b') . ' ' . get_string('session_short', 'mhattendance', (int) $r->latestsession),
            ['class' => 'text-muted']
        );
    } else {
        $latestcell = html_writer::tag('span', '-', ['class' => 'text-muted']);
    }

    $viewurl = new moodle_url('/mod/mhattendance/view.php', [
        'id' => $r->cmid,
        'groupid' => $r->groupid,
    ]);
    $action = html_writer::link(
        $viewurl,
        get_string('view'),
        ['class' => 'btn btn-sm btn-outline-primary']
    );

    $table->data[] = [
        s($r->coursename),
        $groupcell,
        $r->studentcount,
        $avgcell,
        $latestcell,
        $action,
    ];
}

echo html_writer::table($table);

echo $OUTPUT->footer();
