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
 * Calendar-style attendance browser for one class (attendance instance + group).
 *
 * A month grid marks every session day with its per-session state
 * (taken, draft, missed, scheduled, holiday). Selecting a day shows the
 * full roster for each of that day's sessions, with an edit jump when the
 * session is still within its edit window. Lets oversight roles and
 * teachers reach any past date, not just the recent-days strip on view.php.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);
$ym = optional_param('ym', 0, PARAM_INT);          // Focus month as YYYYMM.
$seldate = optional_param('date', 0, PARAM_INT);   // Selected day (midnight ts).

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:view', $context);

$canteach = has_capability('mod/mhattendance:takeattendance', $context);
$canviewall = has_capability('mod/mhattendance:viewall', $context);

// Only teachers/oversight see the whole class. Students have no business here.
if (!$canteach && !$canviewall) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('calendar_heading', 'mhattendance')
    );
}

// Resolve the group to show.
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);
$resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
$groupid = \mod_mhattendance\api::resolve_class(
    $instance->id,
    $USER->id,
    $resolverequest
);

$baseurl = new moodle_url('/mod/mhattendance/calendar.php', ['id' => $cm->id]);
$baseurl->param('groupid', $groupid);
if ($ym > 0) {
    $baseurl->param('ym', $ym);
}
if ($seldate > 0) {
    $baseurl->param('date', $seldate);
}

$PAGE->set_url($baseurl);
$PAGE->set_title(get_string('calendar_heading', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));

// Figure out the focus month. Priority: explicit ym, else month of the
// selected date, else the month of min(today, instance end) so an ended
// class opens on its last month rather than an empty current month.
$today = usergetmidnight(time());
if ($ym >= 190001 && $ym <= 999912) {
    $focusyear = (int) floor($ym / 100);
    $focusmonth = $ym % 100;
} else if ($seldate > 0) {
    $focusyear = (int) userdate($seldate, '%Y');
    $focusmonth = (int) userdate($seldate, '%m');
} else {
    $anchor = $today;
    $lastday = (int) $instance->enddate;
    if ($groupid > 0 && ($classrow = \mod_mhattendance\shared_register::row_now($instance->id, $groupid))) {
        $lastday = (int) $classrow->enddate;
    }
    if ($lastday > 0 && $lastday < $today) {
        $anchor = $lastday;
    }
    $focusyear = (int) userdate($anchor, '%Y');
    $focusmonth = (int) userdate($anchor, '%m');
}

$firstts = make_timestamp($focusyear, $focusmonth, 1, 0, 0, 0);
$daysinmonth = (int) date('t', $firstts);
$leadblanks = (int) date('w', $firstts); // 0 = Sunday.

// Sessions (time definitions) and holidays for the whole month in one pass.
$shared = \mod_mhattendance\shared_register::is_shared($instance->id);
$sessions = \mod_mhattendance\api::get_sessions($instance->id);
$monthstart = $firstts;
$monthend = make_timestamp($focusyear, $focusmonth, $daysinmonth, 0, 0, 0);
$holidays = mhattendance_get_holiday_set($monthstart, $monthend, (int) $instance->course, (int) $instance->groupid);
$activedays = array_map('intval', explode(',', $instance->days_of_week));
$inststart = (int) $instance->startdate > 0 ? usergetmidnight((int) $instance->startdate) : 0;
$instend = (int) $instance->enddate > 0 ? usergetmidnight((int) $instance->enddate) : 0;

// What a class has on a day. On a shared register the class chosen has its own dates, days and times.
$dayinfo = function (int $dayts) use (
    $instance,
    $groupid,
    $shared,
    $sessions,
    $holidays,
    $activedays,
    $inststart,
    $instend
): stdClass {
    if ($shared) {
        $day = \mod_mhattendance\shared_register::day_of_class($instance->id, $groupid, $dayts);
        return (object) ['inrange' => (bool) $day->row, 'active' => $day->active, 'holiday' => $day->holiday,
            'sessions' => $day->row ? \mod_mhattendance\shared_register::sessions($day->row) : []];
    }
    return (object) [
        'inrange' => ($inststart === 0 || $dayts >= $inststart) && ($instend === 0 || $dayts <= $instend),
        'active' => in_array((int) date('w', $dayts), $activedays, true),
        'holiday' => isset($holidays[$dayts]),
        'sessions' => $sessions,
    ];
};

// Classify one session on one day into a state + colour.
$sessionstate = function (int $dayts, int $sessionnumber) use ($instance, $groupid, $today) {
    $taken = \mod_mhattendance\api::is_session_taken_for_group(
        $instance->id,
        $dayts,
        $sessionnumber,
        $groupid
    );
    if ($taken) {
        return ['taken', 'text-bg-success'];
    }
    if (\mod_mhattendance\api::is_session_draft($instance->id, $dayts, $sessionnumber, $groupid)) {
        return ['draft', 'text-bg-warning'];
    }
    if ($dayts < $today) {
        return ['missed', 'text-bg-danger'];
    }
    return ['scheduled', 'text-bg-secondary'];
};

echo $OUTPUT->header();
echo $OUTPUT->heading(
    get_string('calendar_heading', 'mhattendance') . ': ' . format_string($instance->name)
);

// Group selector (reused). Returns the validated group id.
$groupid = mhattendance_render_group_selector($instance->id, $PAGE->url, $groupid);

// Month navigation.
$prevmonth = ($focusmonth === 1) ? 12 : $focusmonth - 1;
$prevyear = ($focusmonth === 1) ? $focusyear - 1 : $focusyear;
$nextmonth = ($focusmonth === 12) ? 1 : $focusmonth + 1;
$nextyear = ($focusmonth === 12) ? $focusyear + 1 : $focusyear;
$navurl = function (int $y, int $m) use ($cm, $groupid) {
    return new moodle_url('/mod/mhattendance/calendar.php', [
        'id' => $cm->id, 'groupid' => $groupid, 'ym' => $y * 100 + $m,
    ]);
};

echo html_writer::start_div('d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2');
echo html_writer::link(
    $navurl($prevyear, $prevmonth),
    '&#9664; ' . get_string('cal_prev', 'mhattendance'),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::tag(
    'h4',
    userdate($firstts, get_string('strftimemonthyear', 'langconfig')),
    ['class' => 'mb-0']
);
echo html_writer::link(
    $navurl($nextyear, $nextmonth),
    get_string('cal_next', 'mhattendance') . ' &#9654;',
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::end_div();

// Legend.
$legend = [
    ['text-bg-success', get_string('cal_taken', 'mhattendance')],
    ['text-bg-warning', get_string('cal_draft', 'mhattendance')],
    ['text-bg-danger', get_string('cal_missed', 'mhattendance')],
    ['text-bg-secondary', get_string('cal_scheduled', 'mhattendance')],
];
echo html_writer::start_div('d-flex flex-wrap gap-3 mb-2 small');
foreach ($legend as $l) {
    echo html_writer::tag(
        'span',
        html_writer::tag('span', '&nbsp;&nbsp;', ['class' => 'badge ' . $l[0]])
        . ' ' . $l[1]
    );
}
echo html_writer::end_div();

// Weekday header row.
$table = new html_table();
$table->attributes['class'] = 'table table-bordered text-center align-top mhattendance-calendar';
$table->head = [];
$dowbase = make_timestamp(2024, 1, 7, 0, 0, 0); // A Sunday.
for ($d = 0; $d < 7; $d++) {
    $table->head[] = userdate($dowbase + $d * DAYSECS, '%a');
}

$rows = [];
$cells = [];
for ($i = 0; $i < $leadblanks; $i++) {
    $cell = new html_table_cell('');
    $cell->attributes['class'] = 'bg-light';
    $cells[] = $cell;
}

for ($day = 1; $day <= $daysinmonth; $day++) {
    $dayts = make_timestamp($focusyear, $focusmonth, $day, 0, 0, 0);
    $info = $dayinfo($dayts);
    $inrange = $info->inrange;

    $inner = html_writer::tag('div', (string) $day, ['class' => 'fw-semibold small text-muted']);

    if ($inrange && $info->holiday) {
        $inner .= html_writer::tag(
            'div',
            get_string('cal_holiday', 'mhattendance'),
            ['class' => 'badge text-bg-light border text-muted mt-1']
        );
    } else if ($inrange && $info->active && !empty($info->sessions)) {
        $dots = '';
        foreach ($info->sessions as $sess) {
            [$state, $badgeclass] = $sessionstate($dayts, (int) $sess->sessionnumber);
            $dots .= html_writer::tag(
                'span',
                get_string('session_short', 'mhattendance', (int) $sess->sessionnumber),
                ['class' => 'badge ' . $badgeclass . ' me-1 mb-1',
                 'title' => get_string(
                     'session_range',
                     'mhattendance',
                     ['start' => $sess->starttime, 'end' => $sess->endtime]
                 )
                . ' | ' . get_string('cal_' . $state, 'mhattendance')]
            );
        }
        $dayurl = new moodle_url('/mod/mhattendance/calendar.php', [
            'id' => $cm->id, 'groupid' => $groupid,
            'ym' => $focusyear * 100 + $focusmonth, 'date' => $dayts,
        ]);
        $inner .= html_writer::link(
            $dayurl,
            html_writer::tag('div', $dots, ['class' => 'mt-1']),
            ['class' => 'text-decoration-none d-block']
        );
    }

    $cell = new html_table_cell($inner);
    $classes = [];
    if ($dayts === $today) {
        $classes[] = 'table-info';
    }
    if ($seldate > 0 && $dayts === $seldate) {
        $classes[] = 'border-primary border-2';
    }
    if (!$inrange) {
        $classes[] = 'bg-light text-muted';
    }
    if ($classes) {
        $cell->attributes['class'] = implode(' ', $classes);
    }
    $cells[] = $cell;

    if (count($cells) === 7) {
        $rows[] = new html_table_row($cells);
        $cells = [];
    }
}
if ($cells) {
    while (count($cells) < 7) {
        $c = new html_table_cell('');
        $c->attributes['class'] = 'bg-light';
        $cells[] = $c;
    }
    $rows[] = new html_table_row($cells);
}
$table->data = $rows;
echo html_writer::table($table);

// Selected-day detail with the roster per session.
if ($seldate > 0) {
    echo html_writer::tag(
        'h4',
        userdate($seldate, get_string('strftimedaydate', 'langconfig')),
        ['class' => 'mt-4 mb-3']
    );

    $students = \mod_mhattendance\api::get_students($instance->id, $groupid);
    $badges = [
        'P' => 'text-bg-success',
        'A' => 'text-bg-danger',
        'L' => 'text-bg-warning',
        'E' => 'text-bg-info',
    ];
    // Resolve "taken by" names once per teacher, not once per student row.
    $takenbycache = [];
    $resolvetaker = function (int $uid) use (&$takenbycache, $DB): string {
        if ($uid <= 0) {
            return '';
        }
        if (!array_key_exists($uid, $takenbycache)) {
            $u = \core_user::get_user($uid);
            $takenbycache[$uid] = $u ? fullname($u) : '';
        }
        return $takenbycache[$uid];
    };

    $sessions = $dayinfo($seldate)->sessions;
    if (empty($sessions)) {
        echo $OUTPUT->notification(
            get_string($shared ? 'class_notonday' : 'no_sessions_configured', 'mhattendance'),
            'info'
        );
    } else {
        foreach ($sessions as $sess) {
            $sn = (int) $sess->sessionnumber;
            $records = \mod_mhattendance\api::get_session_attendance(
                $instance->id,
                $seldate,
                $sn
            );

            [$state, $badgeclass] = $sessionstate($seldate, $sn);
            $editable = $canteach
                && \mod_mhattendance\api::is_session_editable($instance->id, $seldate, $sn, $groupid);

            echo html_writer::start_div('card mb-3');
            echo html_writer::start_div('card-header d-flex align-items-center justify-content-between');
            echo html_writer::tag(
                'span',
                get_string(
                    'take_session',
                    'mhattendance',
                    ['num' => $sn, 'start' => s($sess->starttime), 'end' => s($sess->endtime)]
                ) . ' '
                . html_writer::tag(
                    'span',
                    get_string('cal_' . $state, 'mhattendance'),
                    ['class' => 'badge ' . $badgeclass . ' ms-1']
                ),
                ['class' => 'fw-semibold']
            );
            if ($editable) {
                $editurl = new moodle_url('/mod/mhattendance/attendance.php', [
                    'id' => $cm->id, 'date' => $seldate, 'session' => $sn,
                    'groupid' => $groupid,
                ]);
                echo html_writer::link(
                    $editurl,
                    get_string('cal_edit_session', 'mhattendance'),
                    ['class' => 'btn btn-sm btn-outline-primary']
                );
            }
            echo html_writer::end_div();

            if (empty($students)) {
                echo html_writer::tag(
                    'div',
                    get_string('no_students', 'mhattendance'),
                    ['class' => 'card-body text-muted']
                );
                echo html_writer::end_div();
                continue;
            }

            $rt = new html_table();
            $rt->attributes['class'] = 'table table-sm mb-0';
            $rt->head = [
                get_string('student_name', 'mhattendance'),
                get_string('status', 'mhattendance'),
                get_string('remarks', 'mhattendance'),
                get_string('taken_by', 'mhattendance'),
            ];
            foreach ($students as $student) {
                $rec = $records[$student->id] ?? null;
                if ($rec) {
                    $bc = $badges[$rec->status] ?? 'text-bg-secondary';
                    $statuscell = html_writer::tag(
                        'span',
                        \mod_mhattendance\api::status_label((string) $rec->status),
                        ['class' => 'badge ' . $bc]
                    );
                    if (empty($rec->finalized)) {
                        $statuscell .= ' ' . html_writer::tag(
                            'small',
                            '(' . get_string('draft', 'mhattendance') . ')',
                            ['class' => 'text-muted']
                        );
                    }
                    $remarks = s($rec->remarks ?? '');
                    $takenby = $resolvetaker((int) ($rec->takenby ?? 0));
                } else {
                    $statuscell = html_writer::tag(
                        'span',
                        get_string('cal_notrecorded', 'mhattendance'),
                        ['class' => 'text-muted']
                    );
                    $remarks = '';
                    $takenby = '';
                }
                $rt->data[] = [fullname($student), $statuscell, $remarks, $takenby];
            }
            echo html_writer::tag('div', html_writer::table($rt), ['class' => 'card-body p-0']);
            echo html_writer::end_div();
        }
    }
} else {
    echo html_writer::tag(
        'p',
        get_string('cal_pickday', 'mhattendance'),
        ['class' => 'text-muted']
    );
}

// Back to the class overview.
echo html_writer::link(
    new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id, 'groupid' => $groupid]),
    get_string('back_to_activity', 'mhattendance'),
    ['class' => 'btn btn-secondary mt-2']
);

echo $OUTPUT->footer();
