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
 * Take attendance for one session of a class.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$date = optional_param('date', 0, PARAM_INT);
$sessionnumber = optional_param('session', 0, PARAM_INT);
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:takeattendance', $context);

// Default date to today if not supplied (e.g. when landing here from the
// activity's secondary nav link rather than from a specific session button).
if (empty($date)) {
    $date = usergetmidnight(time());
}
$sessdate = usergetmidnight($date);

// Resolve the teacher's group selection.
$resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
$groupid = \mod_mhattendance\api::resolve_class(
    $instance->id,
    $USER->id,
    $resolverequest
);

// On a register several classes share, each class has its own days and times, and no other class's count.
$shared = \mod_mhattendance\shared_register::is_shared($instance->id);
$sessions = \mod_mhattendance\api::get_sessions($instance->id, $groupid, $sessdate);

// Default session to the first configured session. If none are configured
// yet, bounce back to the activity view  -  which will show the
// no_sessions_configured notice to explain why there is nothing to do here.
if (empty($sessionnumber) && (!$shared || $sessions)) {
    if (empty($sessions)) {
        redirect(new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id]));
    }
    $first = reset($sessions);
    $sessionnumber = (int) $first->sessionnumber;
}
$notheld = $shared && !in_array($sessionnumber, array_column($sessions, 'sessionnumber'));
$isholiday = $shared
    ? \mod_mhattendance\shared_register::day_of_class($instance->id, $groupid, $sessdate)->holiday
    : isset(mhattendance_get_holiday_set($sessdate, $sessdate, (int) $course->id, (int) $instance->groupid)[$sessdate]);

$PAGE->set_url('/mod/mhattendance/attendance.php', [
    'id' => $cm->id, 'date' => $sessdate, 'session' => $sessionnumber, 'groupid' => $groupid,
]);
$PAGE->set_title(get_string('take_attendance', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));

// Determine state:
// editable   - draft or no records yet, full editing allowed
// re-edit    - finalized but still within the edit window
// locked     - finalized and the window has elapsed, read-only
// The state is this class's own: on a register two classes share, the other class's marks neither
// take this session nor lock it.
$alreadytaken = \mod_mhattendance\api::is_session_taken_for_group(
    $instance->id,
    $sessdate,
    $sessionnumber,
    $groupid
);
$hasdraft = \mod_mhattendance\api::is_session_draft($instance->id, $sessdate, $sessionnumber, $groupid);
$editable = \mod_mhattendance\api::is_session_editable($instance->id, $sessdate, $sessionnumber, $groupid);
$reedit = $alreadytaken && $editable;
$locked = $alreadytaken && !$editable;

// Whether the current user is allowed to mark students as Excused.
$canexcuse = has_capability('mod/mhattendance:markexcused', $context);

// Only this class can be marked from this page: a posted user id outside its roster is dropped, so a
// crafted post cannot write a mark, an Excused one included, for a student of another class or school.
$roster = \mod_mhattendance\api::get_students($instance->id, $groupid);

// Students whose absence on this day a coordinator or admin has approved. The approval carries its
// approver's right, so these students may be marked Excused by a teacher who holds no excuse right.
$approvedabsenceuserids = [];
if ($DB->get_manager()->table_exists('local_meetinghouse_transcript_absences')) {
    $rows = $DB->get_fieldset_sql(
        "SELECT DISTINCT userid FROM {local_meetinghouse_transcript_absences}
          WHERE status = 'approved' AND absencedate = :d",
        ['d' => $sessdate]
    );
    $approvedabsenceuserids = array_fill_keys(array_map('intval', $rows), true);
}

// Handle form submission - accept as long as the session isn't locked.
// On a shared register a mark is taken in a class, so the class the page showed must come back with it.
$otherclass = $shared && $requestedgroupid !== $groupid;
if (data_submitted() && confirm_sesskey() && !$locked && !$notheld && !$otherclass) {
    // Two submit buttons: 'savedraft' keeps records editable, 'submit' finalizes. A session submitted in the
    // meantime, by another teacher or at the end of the day, stays submitted.
    $submitted = optional_param('submitaction', 'savedraft', PARAM_ALPHA);
    $finalize = ($submitted === 'submit') || $alreadytaken;

    $statuses = [];
    $remarks = [];

    foreach (optional_param_array('status', [], PARAM_ALPHA) as $uid => $status) {
        $uid = (int) $uid;
        if (!isset($roster[$uid])) {
            continue;
        }
        // The column holds one letter and every figure counts only these four.
        if (!in_array($status, \mod_mhattendance\api::STATUSES, true)) {
            continue;
        }
        // Defense in depth: drop any 'E' submission from a teacher who
        // doesn't have the markexcused cap, unless the day's absence was approved.
        if ($status === 'E' && !$canexcuse && !isset($approvedabsenceuserids[$uid])) {
            continue;
        }
        $statuses[$uid] = $status;
    }
    foreach (optional_param_array('remarks', [], PARAM_TEXT) as $uid => $text) {
        if (isset($roster[(int) $uid])) {
            $remarks[(int) $uid] = $text;
        }
    }

    if (!empty($statuses)) {
        $count = \mod_mhattendance\api::take_bulk_attendance(
            $instance->id,
            $sessionnumber,
            $sessdate,
            $statuses,
            $remarks,
            $USER->id,
            $finalize,
            $groupid
        );

        if ($finalize) {
            // Any pre-existing drafts not touched in this submission (e.g. if
            // the POST was partial) still get promoted to final.
            \mod_mhattendance\api::finalize_session($instance->id, $sessdate, $sessionnumber, $groupid);
            $msg = get_string('attendance_submitted', 'mhattendance', $count);
            $back = new moodle_url(
                '/mod/mhattendance/view.php',
                ['id' => $cm->id, 'groupid' => $groupid]
            );
            redirect($back, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
        } else {
            $msg = get_string('attendance_draft_saved', 'mhattendance', $count);
            // Stay on the page so they can keep editing.
            redirect($PAGE->url, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
}

echo $OUTPUT->header();

// Session info.
$session = null;
foreach ($sessions as $s) {
    if ($s->sessionnumber == $sessionnumber) {
        $session = $s;
        break;
    }
}

echo $OUTPUT->heading(get_string('take_attendance', 'mhattendance'));
echo html_writer::tag('p', $notheld ? userdate($sessdate, get_string('strftimedate', 'langconfig'))
    : get_string('session_info', 'mhattendance', [
        'date' => userdate($sessdate, get_string('strftimedate', 'langconfig')),
        'num' => $sessionnumber,
        'start' => s($session->starttime ?? '?'),
        'end' => s($session->endtime ?? '?'),
    ]), ['class' => 'text-muted mb-3']);

// Group selector  -  lets the teacher switch groups without losing the session context.
$groupid = mhattendance_render_group_selector($instance->id, $PAGE->url, $groupid);

if ($notheld) {
    if ($groupid > 0) {
        echo $OUTPUT->notification(get_string('class_notonday', 'mhattendance'), \core\output\notification::NOTIFY_INFO);
    }
    echo html_writer::link(
        new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id, 'groupid' => max(0, $groupid)]),
        get_string('back_to_activity', 'mhattendance'),
        ['class' => 'btn btn-secondary mt-2']
    );
    echo $OUTPUT->footer();
    exit;
}
if ($isholiday) {
    echo $OUTPUT->notification(get_string('take_onholiday', 'mhattendance'), \core\output\notification::NOTIFY_WARNING);
}

// A student who moved here later keeps the mark of the class they were in that day.
$elsewhere = function (?stdClass $record) use ($shared, $groupid): string {
    if (!$shared || !$record || !(int) $record->groupid || (int) $record->groupid === $groupid) {
        return '';
    }
    $name = (string) groups_get_group_name((int) $record->groupid);
    return html_writer::tag(
        'span',
        get_string('marked_otherclass', 'mhattendance', format_string($name)),
        ['class' => 'badge text-bg-light border ms-1']
    );
};

if ($locked) {
    echo $OUTPUT->notification(get_string('attendance_already_taken', 'mhattendance'), 'warning');

    // Show existing records as read-only.
    $existing = \mod_mhattendance\api::get_session_attendance($instance->id, $sessdate, $sessionnumber);
    $students = \mod_mhattendance\api::get_students($instance->id, $groupid);

    $table = new html_table();
    $table->head = [
        get_string('student_name', 'mhattendance'),
        get_string('status', 'mhattendance'),
        get_string('remarks', 'mhattendance'),
    ];
    $table->attributes['class'] = 'table table-striped';

    foreach ($students as $student) {
        $record = $existing[$student->id] ?? null;
        $status = $record ? $record->status : '';
        $statuslabel = $record
            ? \mod_mhattendance\api::status_label($status)
            : get_string('cal_notrecorded', 'mhattendance');

        $badges = [
            'P' => 'text-bg-success',
            'A' => 'text-bg-danger',
            'L' => 'text-bg-warning',
            'E' => 'text-bg-info',
        ];
        $badge = html_writer::tag(
            'span',
            $statuslabel,
            ['class' => 'badge ' . ($badges[$status] ?? 'text-bg-secondary')]
        );

        $table->data[] = [
            fullname($student) . $elsewhere($record),
            $badge,
            s($record->remarks ?? ''),
        ];
    }
    echo html_writer::table($table);
} else {
    // Editable form. Pre-fill from draft OR from finalized records if we're
    // inside the edit window.
    $students = \mod_mhattendance\api::get_students($instance->id, $groupid);

    $existingrecords = [];
    if ($hasdraft || $reedit || $shared) {
        $existingrecords = \mod_mhattendance\api::get_session_attendance(
            $instance->id,
            $sessdate,
            $sessionnumber
        );
    }

    // Approved absences pre-fill Excused below, with a badge on the row so the teacher knows why.
    $approvedinclass = array_intersect_key($approvedabsenceuserids, $students);
    $showexcused = $canexcuse || !empty($approvedinclass);

    if ($reedit) {
        $deadline = \mod_mhattendance\api::get_session_finalized_time(
            $instance->id,
            $sessdate,
            $sessionnumber,
            $groupid
        )
            + \mod_mhattendance\api::get_edit_window_seconds();
        $a = (object) [
            'deadline' => userdate(
                $deadline,
                get_string('strftimedatetimeshort', 'langconfig')
            ),
        ];
        echo $OUTPUT->notification(
            get_string('reedit_window_notice', 'mhattendance', $a),
            \core\output\notification::NOTIFY_INFO
        );
    } else if ($hasdraft) {
        echo $OUTPUT->notification(
            get_string('draft_in_progress', 'mhattendance'),
            \core\output\notification::NOTIFY_INFO
        );
    }

    if (empty($students)) {
        echo $OUTPUT->notification(get_string('no_students', 'mhattendance'), 'info');
    } else {
        echo html_writer::start_tag('form', [
            'method' => 'post',
            'action' => $PAGE->url->out(false),
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey(),
        ]);

        // Quick-mark buttons.
        echo html_writer::start_div('mb-3 d-flex gap-2');
        echo html_writer::tag('button', get_string('mark_all_present', 'mhattendance'), [
            'type' => 'button', 'class' => 'btn btn-sm btn-outline-success',
            'data-mh-check' => '1', 'data-mh-check-target' => 'input[value=P]',
        ]);
        echo html_writer::tag('button', get_string('mark_all_absent', 'mhattendance'), [
            'type' => 'button', 'class' => 'btn btn-sm btn-outline-danger',
            'data-mh-check' => '1', 'data-mh-check-target' => 'input[value=A]',
        ]);
        echo html_writer::end_div();
        $PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');

        $table = new html_table();
        $table->head = [
            '#',
            get_string('student_name', 'mhattendance'),
            get_string('present_short', 'mhattendance'),
            get_string('absent_short', 'mhattendance'),
            get_string('late_short', 'mhattendance'),
        ];
        if ($showexcused) {
            $table->head[] = get_string('excused_short', 'mhattendance');
        }
        $table->head[] = get_string('remarks', 'mhattendance');
        $table->attributes['class'] = 'table table-striped';

        $i = 1;
        foreach ($students as $student) {
            $name = "status[{$student->id}]";
            $hasapprovedabsence = isset($approvedabsenceuserids[(int) $student->id]);

            // Determine current value for this student (if any).
            // Precedence: (1) existing record wins (draft or finalized-in-window),
            // (2) an approved absence defaults to E, whoever is taking the register,
            // (3) otherwise default Present.
            $existingrow = $existingrecords[$student->id] ?? null;
            if ($existingrow) {
                $currentstatus = $existingrow->status;
                $currentremarks = $existingrow->remarks ?? '';
            } else if ($hasapprovedabsence) {
                $currentstatus = 'E';
                $currentremarks = '';
            } else {
                $currentstatus = 'P';
                $currentremarks = '';
            }

            $mkradio = function (string $value) use ($name, $currentstatus): string {
                $attrs = [
                    'type' => 'radio', 'name' => $name, 'value' => $value,
                    'class' => 'form-check-input',
                ];
                if ($currentstatus === $value) {
                    $attrs['checked'] = 'checked';
                }
                return html_writer::empty_tag('input', $attrs);
            };

            // Student name cell with an approved-absence badge when
            // applicable.
            $namecell = fullname($student);
            if ($hasapprovedabsence) {
                $namecell .= ' ' . html_writer::tag(
                    'span',
                    get_string('approved_absence_badge', 'mhattendance'),
                    ['class' => 'badge bg-info text-dark ms-1',
                    'title' => get_string(
                        'approved_absence_tooltip',
                        'mhattendance'
                    )]
                );
            }

            if ($fixed = $elsewhere($existingrow)) {
                $table->data[] = array_merge(
                    [$i++, $namecell . $fixed],
                    array_map(
                        static fn($value) => $value === $currentstatus ? \mod_mhattendance\api::status_label($value) : '',
                        $showexcused ? ['P', 'A', 'L', 'E'] : ['P', 'A', 'L']
                    ),
                    [s($currentremarks)]
                );
                continue;
            }

            $row = [
                $i++,
                $namecell,
                $mkradio('P'),
                $mkradio('A'),
                $mkradio('L'),
            ];
            if ($showexcused) {
                $row[] = ($canexcuse || $hasapprovedabsence) ? $mkradio('E') : '';
            }
            $row[] = html_writer::empty_tag('input', [
                'type' => 'text', 'name' => "remarks[{$student->id}]",
                'value' => $currentremarks,
                'class' => 'form-control form-control-sm', 'size' => 20,
            ]);
            $table->data[] = $row;
        }

        echo html_writer::table($table);

        // Two submit buttons: save draft (keeps editing possible) vs submit
        // (finalizes and locks the session). When re-editing an already
        // finalized session, there's no "draft" concept - just an Update
        // button that overwrites the finalized record.
        echo html_writer::start_div('d-flex gap-2 align-items-center');
        if ($reedit) {
            echo html_writer::tag('button', get_string('update_attendance', 'mhattendance'), [
                'type' => 'submit', 'name' => 'submitaction', 'value' => 'submit',
                'class' => 'btn btn-primary',
            ]);
            echo html_writer::tag(
                'small',
                get_string('reedit_hint', 'mhattendance'),
                ['class' => 'text-muted']
            );
        } else {
            echo html_writer::tag('button', get_string('save_draft', 'mhattendance'), [
                'type' => 'submit', 'name' => 'submitaction', 'value' => 'savedraft',
                'class' => 'btn btn-outline-primary',
            ]);
            echo html_writer::tag('button', get_string('submit_final', 'mhattendance'), [
                'type' => 'submit', 'name' => 'submitaction', 'value' => 'submit',
                'class' => 'btn btn-primary',
            ] + \local_meetinghouse_core\confirm_modal::attributes(get_string('submit_final_confirm', 'mhattendance')));
            echo html_writer::tag(
                'small',
                get_string('save_draft_hint', 'mhattendance'),
                ['class' => 'text-muted']
            );
        }
        echo html_writer::end_div();
        echo html_writer::end_tag('form');
    }
}

echo $OUTPUT->footer();
