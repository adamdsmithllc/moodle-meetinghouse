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
 * Per-session attendance detail view.
 *
 * Shows every recorded session chronologically for one student, with status,
 * time, remarks, and the teacher who took attendance. Complements the summary
 * percentage in view.php.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$id = required_param('id', PARAM_INT);              // Course module ID.
$userid = optional_param('userid', 0, PARAM_INT);   // Student to view (0 = self).
$from = optional_param('from', 0, PARAM_INT);       // Filter: from date.
$to = optional_param('to', 0, PARAM_INT);           // Filter: to date.
$export = optional_param('export', '', PARAM_ALPHA); // Either csv or empty.

$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$instance = $DB->get_record('mhattendance', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhattendance:view', $context);

$canteach = has_capability('mod/mhattendance:takeattendance', $context);
$canviewall = has_capability('mod/mhattendance:viewall', $context);

// Resolve which student we're viewing.
if (!$userid) {
    $userid = $USER->id;
}

// Permission gate: students can only view themselves.
if ($userid != $USER->id && !$canteach && !$canviewall) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('sessions_detail', 'mhattendance')
    );
}

// Group selector state (for the teacher student-picker).
$requestedgroupid = optional_param('groupid', -1, PARAM_INT);
$groupid = 0;
if ($canteach) {
    $resolverequest = ($requestedgroupid === -1) ? 0 : $requestedgroupid;
    $groupid = \mod_mhattendance\api::resolve_group_selection(
        $instance->id,
        $USER->id,
        $resolverequest
    );
}

// Somebody else's sessions open only for a student of this register, in a class the viewer may
// open: any other id showed that user's name, and their marks if they had any here. Former
// students stay reachable, because their marks stay on the register.
if ($userid != $USER->id) {
    $visible = isset(\mod_mhattendance\api::get_students($instance->id, $groupid, true)[$userid]);
    if (!$visible && $canteach && $groupid > 0) {
        // A link that names no group resolves to the viewer's first class; the student may sit in another of theirs.
        foreach (array_keys(\mod_mhattendance\api::get_available_groups($instance->id, $USER->id)) as $gid) {
            if (
                (int) $gid !== $groupid
                    && isset(\mod_mhattendance\api::get_students($instance->id, (int) $gid, true)[$userid])
            ) {
                $visible = true;
                $groupid = (int) $gid;
                break;
            }
        }
    }
    if (
        !$visible && $DB->record_exists(
            'mhattendance_records',
            ['instanceid' => $instance->id, 'userid' => $userid]
        )
    ) {
        // Marks outlive the roster: a dismissed, suspended or unenrolled student is on no list, yet the
        // sessions behind that outcome must stay open to whoever oversees the register. A class teacher
        // keeps them only for a student still in one of their own classes.
        if (\mod_mhattendance\api::can_see_all_groups($instance->id, $USER->id)) {
            $visible = true;
        } else if ($canteach) {
            foreach (array_keys(\mod_mhattendance\api::get_available_groups($instance->id, $USER->id)) as $gid) {
                // Read from the table: groups_is_member() answers by what the viewer may see, and says no
                // for a class group whose members show only to themselves.
                if ($DB->record_exists('groups_members', ['groupid' => (int) $gid, 'userid' => $userid])) {
                    $visible = true;
                    $groupid = (int) $gid;
                    break;
                }
            }
        }
    }
    if (!$visible) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('sessions_detail', 'mhattendance')
        );
    }
}

$targetuser = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

// CSV export.
if ($export === 'csv') {
    $filename = clean_filename(
        format_string($instance->name) . '_' .
        fullname($targetuser) . '_' .
        userdate(time(), '%Y%m%d') . '.csv'
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    // UTF-8 BOM so Excel opens it correctly.
    fputs($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        get_string('date'),
        get_string('day', 'mhattendance'),
        get_string('session', 'mhattendance'),
        get_string('time', 'mhattendance'),
        get_string('status', 'mhattendance'),
        get_string('remarks', 'mhattendance'),
        get_string('taken_by', 'mhattendance'),
    ], ',', '"', '\\');

    $rows = mhattendance_get_session_rows(
        $instance->id,
        $userid,
        $from,
        $to
    );
    foreach ($rows as $r) {
        fputcsv($out, [
            userdate($r->sessdate, '%Y-%m-%d'),
            userdate($r->sessdate, '%A'),
            $r->sessionnumber,
            get_string('session_range', 'mhattendance', ['start' => $r->starttime ?? '', 'end' => $r->endtime ?? '']),
            \mod_mhattendance\api::status_label((string) $r->status),
            (string) ($r->remarks ?? ''),
            (string) ($r->takenbyname ?? ''),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$pageurl = new moodle_url('/mod/mhattendance/sessions.php', [
    'id' => $cm->id,
    'userid' => $userid,
]);
if ($canteach) {
    // Keeps the export and reload links in the class the student was opened from.
    $pageurl->param('groupid', $groupid);
}
if ($from) {
    $pageurl->param('from', $from);
}
if ($to) {
    $pageurl->param('to', $to);
}

$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('sessions_detail', 'mhattendance'));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(
    get_string('sessions_detail', 'mhattendance') . ': ' . format_string($instance->name)
);

// Student picker, for teachers only.
if ($canteach) {
    $students = \mod_mhattendance\api::get_students($instance->id, $groupid);

    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => new moodle_url('/mod/mhattendance/sessions.php'),
        'class' => 'd-flex flex-wrap gap-2 align-items-end mb-3',
    ]);
    echo html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'id', 'value' => $cm->id,
    ]);
    echo html_writer::empty_tag('input', [
        'type' => 'hidden', 'name' => 'groupid', 'value' => $groupid,
    ]);

    // Student select.
    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('student', 'mhattendance'),
        ['for' => 'userid', 'class' => 'form-label small mb-1']
    );
    $studentoptions = [];
    foreach ($students as $s) {
        $studentoptions[$s->id] = fullname($s);
    }
    if ($userid != $USER->id && !isset($studentoptions[$userid])) {
        // A student who has left is on no roster; without their own entry the date filter would
        // reload the page on the first student of the list.
        $studentoptions[$userid] = fullname($targetuser);
    }
    // Alphabetize by full name.
    asort($studentoptions);
    echo html_writer::select(
        $studentoptions,
        'userid',
        $userid,
        null,
        ['class' => 'form-select form-select-sm', 'id' => 'userid']
    );
    echo html_writer::end_div();

    // Date range.
    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('from_date', 'mhattendance'),
        ['for' => 'from', 'class' => 'form-label small mb-1']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'date', 'name' => 'from', 'id' => 'from',
        'value' => $from ? userdate($from, '%Y-%m-%d') : '',
        'class' => 'form-control form-control-sm',
    ]);
    echo html_writer::end_div();

    echo html_writer::start_div();
    echo html_writer::tag(
        'label',
        get_string('to_date', 'mhattendance'),
        ['for' => 'to', 'class' => 'form-label small mb-1']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'date', 'name' => 'to', 'id' => 'to',
        'value' => $to ? userdate($to, '%Y-%m-%d') : '',
        'class' => 'form-control form-control-sm',
    ]);
    echo html_writer::end_div();

    echo html_writer::tag('button', get_string('apply', 'mhattendance'), [
        'type' => 'submit', 'class' => 'btn btn-sm btn-primary',
    ]);
    echo html_writer::end_tag('form');
}

// Header naming whose attendance is being viewed.
echo html_writer::tag('h5', fullname($targetuser), ['class' => 'mb-3']);

// Summary cards.
$summary = \mod_mhattendance\api::get_attendance_summary($instance->id, $userid);

echo html_writer::start_div('row g-3 mb-4');
$absbandclass = mhattendance_absent_band_class($summary->absent_pct);
$cards = [
    ['label' => get_string('attendance_pct', 'mhattendance'),
     'value' => $summary->attendance_pct . '%',
     'class' => $summary->attendance_pct < \mod_mhattendance\api::attendance_warning() ? 'text-danger' : 'text-success',
     'cardclass' => ''],
    ['label' => get_string('absent_pct', 'mhattendance'),
     'value' => $summary->absent_pct . '%',
     'class' => $summary->absent_pct >= \mod_mhattendance\api::absence_limit() ? 'fw-bold' : 'text-muted',
     'cardclass' => $absbandclass],
    ['label' => get_string('status_p', 'mhattendance'),
     'value' => $summary->present, 'class' => 'text-success', 'cardclass' => ''],
    ['label' => get_string('status_a', 'mhattendance'),
     'value' => $summary->absent, 'class' => 'text-danger', 'cardclass' => ''],
    ['label' => get_string('status_l', 'mhattendance'),
     'value' => $summary->late, 'class' => 'text-warning', 'cardclass' => ''],
    ['label' => get_string('status_e', 'mhattendance'),
     'value' => $summary->excused, 'class' => 'text-info', 'cardclass' => ''],
];
foreach ($cards as $c) {
    echo html_writer::start_div('col-6 col-md');
    echo html_writer::start_div('card');
    $bodyclass = 'card-body py-2 px-3';
    if (!empty($c['cardclass'])) {
        $bodyclass .= ' ' . $c['cardclass'];
    }
    echo html_writer::start_div($bodyclass);
    echo html_writer::tag(
        'div',
        $c['label'],
        ['class' => 'small text-muted']
    );
    echo html_writer::tag(
        'div',
        $c['value'],
        ['class' => 'h4 mb-0 ' . $c['class']]
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

// Export and print buttons.
$exporturl = new moodle_url($pageurl, ['export' => 'csv']);
echo html_writer::start_div('mb-3 d-flex gap-2');
echo html_writer::link(
    $exporturl,
    get_string('export_csv', 'mhattendance'),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::tag('button', get_string('print', 'mhattendance'), [
    'type' => 'button',
    'class' => 'btn btn-sm btn-outline-secondary',
    'data-mh-print' => '1',
]);
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo html_writer::end_div();

// Main table with one row per recorded session, newest first.
$rows = mhattendance_get_session_rows($instance->id, $userid, $from, $to);
$rows = array_reverse($rows);

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('no_session_records', 'mhattendance'),
        'info'
    );
} else {
    $table = new html_table();
    $table->attributes['class'] = 'table table-striped table-sm';
    $table->head = [
        get_string('date'),
        get_string('day', 'mhattendance'),
        get_string('session', 'mhattendance'),
        get_string('time', 'mhattendance'),
        get_string('status', 'mhattendance'),
        get_string('remarks', 'mhattendance'),
        get_string('taken_by', 'mhattendance'),
    ];

    $badges = [
        'P' => 'text-bg-success',
        'A' => 'text-bg-danger',
        'L' => 'text-bg-warning',
        'E' => 'text-bg-info',
    ];

    foreach ($rows as $r) {
        $statuslabel = \mod_mhattendance\api::status_label((string) $r->status);
        $badgeclass = $badges[$r->status] ?? 'text-bg-secondary';
        $badge = html_writer::tag(
            'span',
            $statuslabel,
            ['class' => 'badge ' . $badgeclass]
        );

        $time = '';
        if (!empty($r->starttime) && !empty($r->endtime)) {
            $time = get_string('session_range', 'mhattendance', ['start' => s($r->starttime), 'end' => s($r->endtime)]);
        }

        $rowobj = new html_table_row([
            userdate($r->sessdate, get_string('strftimedatefullshort', 'langconfig')),
            userdate($r->sessdate, '%a'),
            $r->sessionnumber,
            $time,
            $badge,
            s($r->remarks ?? ''),
            s($r->takenbyname ?? ''),
        ]);
        if (empty($r->finalized)) {
            // Visually mark draft rows with a muted style.
            $rowobj->attributes['class'] = 'text-muted fst-italic';
        }
        $table->data[] = $rowobj;
    }

    echo html_writer::table($table);

    echo html_writer::tag(
        'p',
        get_string('records_count', 'mhattendance', count($rows)),
        ['class' => 'small text-muted']
    );
}

echo $OUTPUT->footer();
