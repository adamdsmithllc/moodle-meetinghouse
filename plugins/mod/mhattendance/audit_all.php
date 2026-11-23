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
 * Unified overdue-attendance audit across ALL currently-running attendance activities site-wide.
 *
 * Blank page = everyone's caught up. If entries pile
 * up day after day, use this to nudge the right teachers.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();

$PAGE->set_url('/mod/mhattendance/audit_all.php');
$PAGE->set_context(\context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('audit_all_overdue', 'mhattendance'));
$PAGE->set_heading(get_string('audit_all_overdue', 'mhattendance'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('audit_all_overdue', 'mhattendance'));

$rows = \mod_mhattendance\api::get_all_overdue($USER->id);

// Schools are kept apart: a non-admin only sees overdue sessions of classes
// in their own school's cohorts (a class with no cohort belongs to no
// school), and a viewer in no school sees nothing.
if (\mod_mhattendance\school_guard::sees_nothing()) {
    echo $OUTPUT->notification(
        \mod_mhattendance\school_guard::empty_message(),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}
if (!\mod_mhattendance\school_guard::sees_all()) {
    $rows = array_values(array_filter(
        $rows,
        fn($r) => \mod_mhattendance\school_guard::can_see_cohort((int) ($r->cohortid ?? 0))
    ));
}

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('audit_all_clear', 'mhattendance'),
        \core\output\notification::NOTIFY_SUCCESS
    );
    echo $OUTPUT->footer();
    exit;
}

// Summary line.
$pastcount = 0;
$todaycount = 0;
$oldestdays = 0;
foreach ($rows as $r) {
    if ($r->status === 'past') {
        $pastcount++;
        if ($r->daysold > $oldestdays) {
            $oldestdays = $r->daysold;
        }
    } else {
        $todaycount++;
    }
}

if ($pastcount > 0 && $todaycount > 0) {
    echo html_writer::tag(
        'p',
        get_string('audit_summary_mixed', 'mhattendance', [
            'past' => $pastcount,
            'today' => $todaycount,
            'oldest' => $oldestdays,
        ]),
        ['class' => 'lead']
    );
} else if ($pastcount > 0) {
    echo html_writer::tag(
        'p',
        get_string('audit_all_summary', 'mhattendance', [
            'count' => $pastcount,
            'oldest' => $oldestdays,
        ]),
        ['class' => 'lead']
    );
} else {
    echo html_writer::tag(
        'p',
        get_string('audit_summary_today_only', 'mhattendance', $todaycount),
        ['class' => 'lead']
    );
}

// Optional cohort filter.
$cohortfilter = optional_param('cohort', 0, PARAM_INT);
$cohorts = [];
foreach ($rows as $r) {
    if ($r->cohortid && !isset($cohorts[$r->cohortid])) {
        $cohorts[$r->cohortid] = $r->cohortname;
    }
}
asort($cohorts);

if (count($cohorts) >= 2) {
    $options = [0 => get_string('allcohorts', 'mhattendance')] + $cohorts;
    require_once(__DIR__ . '/lib.php');
    echo html_writer::div(
        mhattendance_auto_select(
            $PAGE->url,
            'cohort',
            $options,
            $cohortfilter,
            get_string('viewcohort', 'mhattendance')
        ),
        'mb-3'
    );

    if ($cohortfilter > 0) {
        $rows = array_values(array_filter(
            $rows,
            fn($r) => $r->cohortid === $cohortfilter
        ));
    }
}

// Build the table: Day, Date, Class, Session, Teacher.
$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    get_string('day', 'mhattendance'),
    get_string('date'),
    get_string('class', 'mhattendance'),
    get_string('session', 'mhattendance'),
    get_string('teacher', 'mhattendance'),
    '',
];

foreach ($rows as $r) {
    // Class cell: course name, activity name, group + cohort subtext.
    $classcell = html_writer::tag('div', s($r->coursename), ['class' => 'fw-semibold']);
    $classcell .= html_writer::tag(
        'div',
        s($r->instancename),
        ['class' => 'small text-muted']
    );
    $detail = [];
    if (!empty($r->groupname)) {
        $detail[] = s($r->groupname);
    }
    if (!empty($r->cohortname)) {
        $detail[] = s($r->cohortname);
    }
    if ($detail) {
        $classcell .= html_writer::tag(
            'div',
            implode(' &middot; ', $detail),
            ['class' => 'small text-muted fst-italic']
        );
    }

    $sesscell = get_string('session_short', 'mhattendance', (int) $r->sessionnumber) . ' ('
        . get_string('session_range', 'mhattendance', ['start' => s($r->starttime), 'end' => s($r->endtime)]) . ')';

    $teachers = !empty($r->teachers) ? implode(', ', array_map('s', $r->teachers))
        : html_writer::tag(
            'span',
            get_string('no_teacher_assigned', 'mhattendance'),
            ['class' => 'badge text-bg-secondary']
        );

    $takeurlparams = [
        'id' => $r->cmid,
        'date' => $r->sessdate,
        'session' => $r->sessionnumber,
    ];
    if ($r->groupid > 0) {
        $takeurlparams['groupid'] = $r->groupid;
    }
    $takeurl = new moodle_url('/mod/mhattendance/attendance.php', $takeurlparams);
    $action = html_writer::link(
        $takeurl,
        get_string('take_now', 'mhattendance'),
        ['class' => 'btn btn-sm btn-outline-primary']
    );

    // Status-aware date cell and row color.
    $datecell = userdate($r->sessdate, get_string('strftimedatefullshort', 'langconfig'));
    $rowclass = '';
    if ($r->status === 'past') {
        if ($r->daysold >= 2) {
            $datecell .= ' ' . html_writer::tag(
                'span',
                get_string('days_old', 'mhattendance', $r->daysold),
                ['class' => 'badge text-bg-danger']
            );
        }
        $rowclass = $r->daysold >= 3 ? 'table-danger' : 'table-warning';
    } else if ($r->status === 'today_overdue') {
        $datecell .= ' ' . html_writer::tag(
            'span',
            get_string('today_overdue', 'mhattendance'),
            ['class' => 'badge text-bg-warning']
        );
        $rowclass = 'table-warning';
    } else {
        // Pending today.
        $datecell .= ' ' . html_writer::tag(
            'span',
            get_string('today_pending', 'mhattendance'),
            ['class' => 'badge text-bg-primary']
        );
    }

    $rowobj = new html_table_row([
        userdate($r->sessdate, '%a'),
        $datecell,
        $classcell,
        $sesscell,
        $teachers,
        $action,
    ]);
    if ($rowclass) {
        $rowobj->attributes['class'] = $rowclass;
    }
    $table->data[] = $rowobj;
}

echo html_writer::table($table);

echo $OUTPUT->footer();
