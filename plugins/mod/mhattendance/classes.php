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
 * Site-wide class attendance directory.
 *
 * Lists every class (running or
 * ended) that has started, with a jump into each class's recorded
 * attendance. For lead teachers and other oversight roles who need to
 * review past attendance across all classes, not only their own.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();

$syscontext = context_system::instance();
if (
    !has_capability('mod/mhattendance:viewall', $syscontext)
        && !has_capability('mod/mhattendance:audit', $syscontext)
) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('all_classes_heading', 'mhattendance')
    );
}

$cohortfilter = optional_param('cohort', 0, PARAM_INT);
$statusfilter = optional_param('status', 'current', PARAM_ALPHA);
if (!in_array($statusfilter, ['current', 'all'], true)) {
    $statusfilter = 'current';
}
$sort = optional_param('sort', 'cohort', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);

$PAGE->set_url('/mod/mhattendance/classes.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('all_classes_heading', 'mhattendance'));
$PAGE->set_heading(get_string('all_classes_heading', 'mhattendance'));

$rows = \mod_mhattendance\api::get_all_classes_overview($USER->id, $statusfilter);

// Schools are kept apart: a non-admin only sees classes of their own
// school's cohorts, and a viewer in no school sees nothing.
if (!\mod_mhattendance\school_guard::sees_all()) {
    $rows = array_values(array_filter(
        $rows,
        fn($r) => \mod_mhattendance\school_guard::can_see_cohort((int) $r->cohortid)
    ));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('all_classes_heading', 'mhattendance'));

if (\mod_mhattendance\school_guard::sees_nothing()) {
    echo $OUTPUT->notification(
        \mod_mhattendance\school_guard::empty_message(),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('all_classes_empty', 'mhattendance'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

// Cohort filter options built from the full row set.
$cohorts = [];
foreach ($rows as $r) {
    if ($r->cohortid && !isset($cohorts[$r->cohortid])) {
        $cohorts[$r->cohortid] = $r->cohortname;
    }
}
asort($cohorts);

// Filters. Each drop-down reloads the page and keeps the other's choice.
require_once(__DIR__ . '/lib.php');
echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-center mb-3');

if (!empty($cohorts)) {
    $cohortopts = [0 => get_string('allcohorts', 'mhattendance')] + $cohorts;
    echo mhattendance_auto_select(
        new moodle_url($PAGE->url, ['status' => $statusfilter]),
        'cohort',
        $cohortopts,
        $cohortfilter,
        get_string('viewcohort', 'mhattendance')
    );
}

$statusopts = [
    'current' => get_string('status_current', 'mhattendance'),
    'all' => get_string('status_all', 'mhattendance'),
];
echo mhattendance_auto_select(
    new moodle_url($PAGE->url, ['cohort' => $cohortfilter]),
    'status',
    $statusopts,
    $statusfilter,
    get_string('status', 'mhattendance')
);

echo html_writer::end_div();

// Apply cohort filter after the options are built.
if ($cohortfilter > 0) {
    $rows = array_values(array_filter(
        $rows,
        fn($r) => $r->cohortid === $cohortfilter
    ));
}

// Sort. Default ordering is cohort, then course, then class.
$sortmap = [
    'cohort' => fn($a, $b) => strnatcasecmp($a->cohortname, $b->cohortname),
    'course' => fn($a, $b) => strnatcasecmp($a->coursename, $b->coursename),
    'class' => fn($a, $b) => strnatcasecmp($a->groupname, $b->groupname),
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

$sortlink = function (
    string $key,
    string $label
) use (
    $PAGE,
    $sort,
    $dir,
    $cohortfilter,
    $statusfilter
): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url($PAGE->url, [
        'sort' => $key, 'dir' => $newdir,
        'cohort' => $cohortfilter, 'status' => $statusfilter,
    ]);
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

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('cohort', get_string('cohort', 'mhattendance')),
    $sortlink('course', get_string('course')),
    $sortlink('class', get_string('class', 'mhattendance')),
    $sortlink('students', get_string('students', 'mhattendance')),
    $sortlink('avg', get_string('attendance_pct', 'mhattendance')),
    $sortlink('latest', get_string('latest', 'mhattendance')),
    get_string('status', 'mhattendance'),
    '',
];

foreach ($rows as $r) {
    $cohortcell = $r->cohortname !== ''
        ? s($r->cohortname)
        : html_writer::tag(
            'span',
            get_string('nocohort', 'mhattendance'),
            ['class' => 'text-muted']
        );

    $classcell = html_writer::tag(
        'div',
        s($r->groupname),
        ['class' => 'fw-semibold']
    );
    $classcell .= html_writer::tag(
        'div',
        s($r->instancename),
        ['class' => 'small text-muted']
    );

    if ($r->avgpct === null) {
        $avgcell = html_writer::tag('span', '&mdash;', ['class' => 'text-muted']);
    } else {
        $cls = $r->avgpct < \mod_mhattendance\api::attendance_warning() ? 'text-danger fw-bold' : '';
        $avgcell = html_writer::tag('span', $r->avgpct . '%', ['class' => $cls]);
    }

    if ($r->latestdate) {
        $latestcell = userdate(
            $r->latestdate,
            get_string('strftimedatefullshort', 'langconfig')
        )
            . ' ' . html_writer::tag(
                'small',
                get_string('session_short', 'mhattendance', (int) $r->latestsession),
                ['class' => 'text-muted']
            );
    } else {
        $latestcell = html_writer::tag('span', '&mdash;', ['class' => 'text-muted']);
    }

    if ($r->ended) {
        $statuscell = html_writer::tag(
            'span',
            get_string('status_ended', 'mhattendance'),
            ['class' => 'badge text-bg-secondary']
        );
    } else {
        $statuscell = html_writer::tag(
            'span',
            get_string('status_running', 'mhattendance'),
            ['class' => 'badge text-bg-success']
        );
    }

    $viewparams = ['id' => $r->cmid];
    if ($r->groupid > 0) {
        $viewparams['groupid'] = $r->groupid;
    }
    $viewurl = new moodle_url('/mod/mhattendance/view.php', $viewparams);
    $action = html_writer::link(
        $viewurl,
        get_string('view'),
        ['class' => 'btn btn-sm btn-outline-primary']
    );
    $calurl = new moodle_url('/mod/mhattendance/calendar.php', $viewparams);
    $action .= ' ' . html_writer::link(
        $calurl,
        get_string('open_calendar', 'mhattendance'),
        ['class' => 'btn btn-sm btn-outline-secondary']
    );

    $table->data[] = [
        $cohortcell,
        s($r->coursename),
        $classcell,
        $r->studentcount,
        $avgcell,
        $latestcell,
        $statuscell,
        $action,
    ];
}

echo html_writer::table($table);
echo html_writer::tag(
    'p',
    get_string('all_classes_count', 'mhattendance', count($rows)),
    ['class' => 'small text-muted']
);

echo $OUTPUT->footer();
