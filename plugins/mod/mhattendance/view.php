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
 * Main view of one attendance activity.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT); // Course module ID.
$sessionfilter = optional_param('sessionfilter', 0, PARAM_INT); // 0 = all sessions.

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:view', $context);

$PAGE->set_url('/mod/mhattendance/view.php', ['id' => $cm->id]);
if ($sessionfilter > 0) {
    $PAGE->url->param('sessionfilter', $sessionfilter);
}
$PAGE->set_title(format_string($instance->name));
$PAGE->set_heading(format_string($course->fullname));

// Trigger the course module viewed event.
$event = \mod_mhattendance\event\course_module_viewed::create([
    'objectid' => $instance->id,
    'context' => $context,
]);
$event->add_record_snapshot('course_modules', $cm);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('mhattendance', $instance);
$event->trigger();

// Mark as viewed for completion.
$completion = new \completion_info($course);
$completion->set_module_viewed($cm);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($instance->name));

$canteach = has_capability('mod/mhattendance:takeattendance', $context);
$canaudit = has_capability('mod/mhattendance:audit', $context);
$shared = \mod_mhattendance\shared_register::is_shared($instance->id);
$sessions = \mod_mhattendance\api::get_sessions($instance->id);

// Resolve the group selection for teachers. Students always see themselves.
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);
$groupid = 0;
if ($canteach) {
    // A value of -1 means "not explicitly requested", so the resolver picks a default.
    $resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
    $groupid = \mod_mhattendance\api::resolve_group_selection(
        $instance->id,
        $USER->id,
        $resolverequest
    );
    $PAGE->url->param('groupid', $groupid);
}

// On a shared register a class has its own times; the whole register has no session to take.
if ($shared) {
    $sessions = $groupid > 0 ? \mod_mhattendance\api::get_sessions($instance->id, $groupid) : [];
}

// Action buttons for teachers.
if ($canteach) {
    $laidout = '\\local_meetinghouse_transcript\\transcript_course_builder';
    $classrow = $shared && $groupid > 0 ? \mod_mhattendance\shared_register::row_now($instance->id, $groupid) : null;
    if ($classrow && $instance->cohortid && class_exists($laidout)) {
        $offlist = $laidout::strangers((int) $instance->cohortid, [(int) $classrow->classgroupid]);
        if ($offlist) {
            echo $OUTPUT->notification(
                get_string('class_offlist', 'mhattendance', s(implode(', ', $offlist))),
                \core\output\notification::NOTIFY_WARNING
            );
        }
    }
    if ($shared && !$sessions) {
        if ($groupid >= 0) {
            echo $OUTPUT->notification(
                get_string($groupid ? 'class_notonregister' : 'choose_class', 'mhattendance'),
                \core\output\notification::NOTIFY_INFO
            );
        }
    } else if (empty($sessions)) {
        echo $OUTPUT->notification(
            get_string('no_sessions_configured', 'mhattendance'),
            \core\output\notification::NOTIFY_WARNING
        );
    } else {
        $today = usergetmidnight(time());
        $activedays = array_map('intval', explode(',', $instance->days_of_week));
        $instancestart = usergetmidnight($instance->startdate);
        $instanceend = (int) $instance->enddate;

        // Render one day's session buttons. Shared between today and the
        // recent-days list below.
        $renderday = function (int $sessdate) use (
            $sessions,
            $instance,
            $cm,
            $groupid,
            $shared,
            $today
) {
            $sessions = $shared ? \mod_mhattendance\api::get_sessions($instance->id, $groupid, $sessdate) : $sessions;
            $holiday = $shared
                ? \mod_mhattendance\shared_register::day_of_class($instance->id, $groupid, $sessdate)->holiday
                : isset(mhattendance_get_holiday_set(
                    $sessdate,
                    $sessdate,
                    (int) $instance->course,
                    (int) $instance->groupid
                )[$sessdate]);
            if ($holiday || !$sessions) {
                echo html_writer::div(
                    get_string($holiday ? 'holiday_nosessions' : 'class_notonday', 'mhattendance'),
                    'text-muted mb-3'
                );
                return;
            }
            echo html_writer::start_div('d-flex flex-wrap gap-2 mb-3');
            foreach ($sessions as $sess) {
                // Each class reads its own marks on a shared register.
                $taken = \mod_mhattendance\api::is_session_taken_for_group(
                    $instance->id,
                    $sessdate,
                    $sess->sessionnumber,
                    $groupid
                );
                $editable = \mod_mhattendance\api::is_session_editable(
                    $instance->id,
                    $sessdate,
                    $sess->sessionnumber,
                    $groupid
                );
                $locked = $taken && !$editable;
                $reedit = $taken && $editable;
                $draft = !$taken && \mod_mhattendance\api::is_session_draft(
                    $instance->id,
                    $sessdate,
                    $sess->sessionnumber,
                    $groupid
                );
                $label = get_string('take_session', 'mhattendance', [
                    'num' => (int) $sess->sessionnumber,
                    'start' => s($sess->starttime),
                    'end' => s($sess->endtime),
                ]);
                $url = new moodle_url('/mod/mhattendance/attendance.php', [
                    'id' => $cm->id,
                    'date' => $sessdate,
                    'session' => $sess->sessionnumber,
                    'groupid' => $groupid,
                ]);

                if ($locked) {
                    $btnclass = 'btn btn-success btn-sm disabled';
                    $btnlabel = $label . ' &#10003;';
                } else if ($reedit) {
                    // Finalized but still editable - green outline signals
                    // done but clickable, distinguishing it from the locked
                    // solid green.
                    $btnclass = 'btn btn-outline-success btn-sm';
                    $btnlabel = $label . ' &#10003; ' . get_string('editable_short', 'mhattendance');
                } else if ($draft) {
                    $btnclass = 'btn btn-warning btn-sm';
                    $btnlabel = $label . ' (' . get_string('draft', 'mhattendance') . ')';
                } else if ($sessdate < $today) {
                    // Past day, never taken - distinct from today's "ready
                    // to take" because it represents a missed session.
                    $btnclass = 'btn btn-outline-danger btn-sm';
                    $btnlabel = $label . ' (' . get_string('missed_short', 'mhattendance') . ')';
                } else {
                    $btnclass = 'btn btn-primary btn-sm';
                    $btnlabel = $label;
                }
                echo html_writer::link($url, $btnlabel, ['class' => $btnclass]);
            }
            echo html_writer::end_div();
        };

        // Today.
        echo html_writer::tag(
            'h6',
            get_string('today_sessions', 'mhattendance'),
            ['class' => 'mt-2 mb-2']
        );
        $renderday($today);

        // Recent days within (or just beyond) the edit window, so teachers
        // can reach past sessions they still need to edit or finish. We show
        // ceil(window/24)+1 past days; a final-but-locked button there still
        // serves as a confirmation that attendance was taken.
        $windowsecs = \mod_mhattendance\api::get_edit_window_seconds();
        $pastdays = max(1, (int) ceil($windowsecs / DAYSECS) + 1);
        $recentrendered = 0;
        $recentbuffer = '';
        ob_start();
        for ($i = 1; $i <= $pastdays; $i++) {
            $d = $today - ($i * DAYSECS);
            if ($shared) {
                $classday = \mod_mhattendance\shared_register::day_of_class($instance->id, $groupid, $d);
                if (!$classday->row || !$classday->active) {
                    continue;
                }
            } else if ($d < $instancestart || ($instanceend > 0 && $d > $instanceend)) {
                // An end date of 0 is a register with no end, not one that ended in 1970.
                continue;
            }
            $dow = (int) date('w', $d);
            if (!$shared && !in_array($dow, $activedays)) {
                continue;
            }
            echo html_writer::tag(
                'h6',
                userdate($d, get_string('strftimedaydate', 'langconfig')),
                ['class' => 'mt-2 mb-2 text-muted']
            );
            $renderday($d);
            $recentrendered++;
        }
        $recentbuffer = ob_get_clean();
        if ($recentrendered > 0) {
            echo html_writer::tag(
                'h5',
                get_string('recent_sessions', 'mhattendance'),
                ['class' => 'mt-4 mb-2']
            );
            echo $recentbuffer;
        }

        // Behavior link, always available.
        echo html_writer::start_div('mb-4');
        echo html_writer::link(
            new moodle_url(
                '/mod/mhattendance/behavior.php',
                ['id' => $cm->id, 'groupid' => $groupid]
            ),
            get_string('log_behavior', 'mhattendance'),
            ['class' => 'btn btn-outline-warning btn-sm']
        );
        echo html_writer::end_div();
    }
}

// Attendance calendar: browse any date/session, not just recent days.
if ($canteach || $canaudit) {
    echo html_writer::link(
        new moodle_url(
            '/mod/mhattendance/calendar.php',
            ['id' => $cm->id, 'groupid' => $groupid]
        ),
        get_string('open_calendar', 'mhattendance'),
        ['class' => 'btn btn-outline-primary btn-sm mb-3']
    );
    echo ' ';
}

// Audit link for managers.
if ($canaudit) {
    echo html_writer::link(
        new moodle_url('/mod/mhattendance/audit.php', ['id' => $cm->id]),
        get_string('audit_overdue', 'mhattendance'),
        ['class' => 'btn btn-outline-secondary btn-sm mb-3']
    );
    echo ' ';
}

// Summary for the current user, so students see their own.
if (!$canteach) {
    // Student view  -  show their own attendance.
    $summary = \mod_mhattendance\api::get_attendance_summary($instance->id, $USER->id);
    $behavior = \mod_mhattendance\api::get_behavior_summary($instance->id, $USER->id);

    echo html_writer::start_div('row g-3 mb-4');

    // Attendance card.
    echo html_writer::start_div('col-md-4');
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body');
    echo html_writer::tag('h6', get_string('your_attendance', 'mhattendance'), ['class' => 'card-title text-muted']);
    echo html_writer::tag('div', $summary->attendance_pct . '%', ['class' => 'h2 mb-1']);
    $absclass = $summary->absent_pct >= \mod_mhattendance\api::absence_limit() ? 'text-danger' : 'text-muted';
    echo html_writer::tag(
        'div',
        get_string('absent_pct_label', 'mhattendance') . ': ' . $summary->absent_pct . '%',
        ['class' => 'small mb-1 ' . $absclass]
    );
    echo html_writer::tag(
        'small',
        get_string('att_breakdown', 'mhattendance', [
            'present' => $summary->present,
            'absent' => $summary->absent,
            'late' => $summary->late,
            'total' => $summary->total_sessions,
        ]),
        ['class' => 'text-muted']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();

    // Behavior card.
    echo html_writer::start_div('col-md-4');
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body');
    echo html_writer::tag('h6', get_string('your_behavior', 'mhattendance'), ['class' => 'card-title text-muted']);
    echo html_writer::tag('div', $behavior->behavior_score . '%', ['class' => 'h2 mb-1']);
    echo html_writer::tag(
        'small',
        get_string('beh_breakdown', 'mhattendance', [
            'incidents' => $behavior->incident_count,
            'deduction' => $behavior->total_deduction,
        ]),
        ['class' => 'text-muted']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();

    echo html_writer::end_div();

    // Link to per-session detail view.
    echo html_writer::link(
        new moodle_url('/mod/mhattendance/sessions.php', ['id' => $cm->id]),
        get_string('view_session_details', 'mhattendance'),
        ['class' => 'btn btn-outline-primary btn-sm mb-3']
    );
}

// Class roster summary for teachers.
if ($canteach) {
    echo $OUTPUT->heading(get_string('class_summary', 'mhattendance'), 4);

    // Render the group selector (returns the validated groupid to use).
    $groupid = mhattendance_render_group_selector(
        $instance->id,
        $PAGE->url,
        $groupid
    );
    if ($shared && count(\mod_mhattendance\shared_register::registers_on_record($instance->id)) > 1) {
        echo html_writer::tag('p', get_string('figures_program', 'mhattendance'), ['class' => 'small text-muted']);
    }

    // Render the session filter dropdown.
    $sessoptions = [0 => get_string('all_sessions', 'mhattendance')];
    foreach ($sessions as $s) {
        $sessoptions[(int) $s->sessionnumber] = get_string('take_session', 'mhattendance', [
            'num' => (int) $s->sessionnumber,
            'start' => s($s->starttime),
            'end' => s($s->endtime),
        ]);
    }
    echo html_writer::div(
        mhattendance_auto_select(
            new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id, 'groupid' => $groupid]),
            'sessionfilter',
            $sessoptions,
            $sessionfilter,
            get_string('view_session', 'mhattendance')
        ),
        'mb-3'
    );

    $students = \mod_mhattendance\api::get_students($instance->id, $groupid);

    if (empty($students)) {
        echo $OUTPUT->notification(get_string('no_students', 'mhattendance'), 'info');
    } else {
        $table = new html_table();
        $table->head = [
            get_string('student_name', 'mhattendance'),
            get_string('latest', 'mhattendance'),
            get_string('attendance_pct', 'mhattendance'),
            get_string('absent_pct', 'mhattendance'),
            get_string('absences', 'mhattendance'),
            get_string('behavior_score', 'mhattendance'),
            get_string('behavior_incidents', 'mhattendance'),
        ];
        $table->attributes['class'] = 'table table-striped';

        $latestmap = \mod_mhattendance\api::get_latest_for_users(
            $instance->id,
            array_keys($students),
            $sessionfilter
        );

        $badges = [
            'P' => 'text-bg-success',
            'A' => 'text-bg-danger',
            'L' => 'text-bg-warning',
            'E' => 'text-bg-info',
        ];

        $absencelimit = \mod_mhattendance\api::absence_limit();
        $attendancewarning = \mod_mhattendance\api::attendance_warning();
        $behaviorwarning = \mod_mhattendance\api::behavior_warning();

        foreach ($students as $student) {
            $att = \mod_mhattendance\api::get_attendance_summary(
                $instance->id,
                $student->id,
                $sessionfilter
            );
            $beh = \mod_mhattendance\api::get_behavior_summary($instance->id, $student->id);

            $attclass = $att->attendance_pct < $attendancewarning ? 'text-danger fw-bold' : '';
            // Bold (no colour) on the absent% cell when at or above the
            // absence limit - the row band already conveys the colour.
            $abspctclass = $att->absent_pct >= $absencelimit ? 'fw-bold' : '';
            $behclass = $beh->behavior_score < $behaviorwarning ? 'text-warning fw-bold' : '';
            $bandclass = mhattendance_absent_band_class($att->absent_pct);

            $namelink = html_writer::link(
                new moodle_url('/mod/mhattendance/sessions.php', [
                    'id' => $cm->id,
                    'userid' => $student->id,
                    'groupid' => $groupid,
                ]),
                fullname($student)
            );

            // Latest session cell: status badge with date+session tooltip.
            $latest = $latestmap[$student->id] ?? null;
            if ($latest) {
                $statuslabel = \mod_mhattendance\api::status_label((string) $latest->status);
                $badgeclass = $badges[$latest->status] ?? 'text-bg-secondary';
                $tooltip = get_string('latest_tooltip', 'mhattendance', [
                    'date' => userdate($latest->sessdate, get_string('strftimedatefullshort', 'langconfig')),
                    'num' => (int) $latest->sessionnumber,
                ]);
                $latestcell = html_writer::tag('span', $statuslabel, [
                    'class' => 'badge ' . $badgeclass,
                    'title' => $tooltip,
                ]) . ' ' . html_writer::tag(
                    'small',
                    userdate($latest->sessdate, '%d %b'),
                    ['class' => 'text-muted']
                );
            } else {
                $latestcell = html_writer::tag(
                    'span',
                    '-',
                    ['class' => 'text-muted']
                );
            }

            $row = new html_table_row([
                $namelink,
                $latestcell,
                html_writer::tag('span', $att->attendance_pct . '%', ['class' => $attclass]),
                html_writer::tag('span', $att->absent_pct . '%', ['class' => $abspctclass]),
                $att->absent,
                html_writer::tag('span', $beh->behavior_score . '%', ['class' => $behclass]),
                $beh->incident_count,
            ]);
            if ($bandclass !== '') {
                $row->attributes['class'] = $bandclass;
            }
            $table->data[] = $row;
        }

        echo html_writer::table($table);
    }
}

echo $OUTPUT->footer();
