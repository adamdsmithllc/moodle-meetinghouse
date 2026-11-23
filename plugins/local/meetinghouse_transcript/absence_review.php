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
 * Absence Review: approve or reject the absences students report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:manageabsences', $syscontext);

$PAGE->set_url('/local/meetinghouse_transcript/absence_review.php');
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('absence_review', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('absence_review', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

$action    = optional_param('action', '', PARAM_ALPHA);
$statusfilter = optional_param('status', 'pending', PARAM_ALPHA);
$cohortid  = optional_param('cohortid', 0, PARAM_INT);

// A cohort id from another school behaves like one that does not exist.
if ($cohortid > 0 && !school_scope::can_see_cohort($cohortid)) {
    $cohortid = 0;
}

// Handle approve/deny actions.
if (in_array($action, ['approve', 'deny']) && confirm_sesskey()) {
    $absenceid = required_param('absenceid', PARAM_INT);
    $reviewnote = optional_param('reviewnote', '', PARAM_TEXT);

    $absence = $DB->get_record('local_meetinghouse_transcript_absences', ['id' => $absenceid], '*', MUST_EXIST);
    if (!school_scope::can_see_user((int) $absence->userid)) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_review_absence', 'local_meetinghouse_transcript')
        );
    }
    $absence->status      = ($action === 'approve') ? 'approved' : 'denied';
    $absence->reviewedby  = $USER->id;
    $absence->reviewnote  = $reviewnote;
    $absence->reviewedat  = time();
    $absence->timemodified = time();
    $DB->update_record('local_meetinghouse_transcript_absences', $absence);

    // On approve: flip the student's attendance record to Excused.
    if ($action === 'approve') {
        \mod_mhattendance\api::excuse_day((int) $absence->userid, (int) $absence->absencedate);
    }

    // Notify the student.
    \local_meetinghouse_transcript\absence_notifier::notify_student_on_review($absence, $USER);

    $statusstr = ($action === 'approve') ? 'absence_approved' : 'absence_denied';
    \core\notification::success(get_string($statusstr, 'local_meetinghouse_transcript'));
    redirect(new moodle_url(
        '/local/meetinghouse_transcript/absence_review.php',
        ['status' => $statusfilter, 'cohortid' => $cohortid]
    ));
}

// Bulk action.
if ($action === 'bulkapprove' && confirm_sesskey()) {
    $ids = optional_param_array('selected', [], PARAM_INT);
    if (!empty($ids)) {
        // The counter reports rows this request actually flipped: a
        // crafted id for another school's student and a row that was no
        // longer pending both leave it alone.
        $approved = 0;
        foreach ($ids as $aid) {
            $owner = (int) $DB->get_field('local_meetinghouse_transcript_absences', 'userid', ['id' => $aid]);
            if (!$owner || !school_scope::can_see_user($owner)) {
                continue;
            }
            $before = $DB->get_field('local_meetinghouse_transcript_absences', 'status', ['id' => $aid]);
            if ($before !== 'pending') {
                continue;
            }
            $DB->execute(
                "UPDATE {local_meetinghouse_transcript_absences}
                    SET status = 'approved', reviewedby = ?, reviewedat = ?, timemodified = ?
                  WHERE id = ? AND status = 'pending'",
                [$USER->id, time(), time(), $aid]
            );
            // Flip attendance + notify student.
            $ab = $DB->get_record('local_meetinghouse_transcript_absences', ['id' => $aid]);
            if ($ab && $ab->status === 'approved') {
                $approved++;
                \mod_mhattendance\api::excuse_day((int) $ab->userid, (int) $ab->absencedate);
                \local_meetinghouse_transcript\absence_notifier::notify_student_on_review($ab, $USER);
            }
        }
        \core\notification::success(get_string('bulk_approved', 'local_meetinghouse_transcript', $approved));
    }
    redirect(new moodle_url(
        '/local/meetinghouse_transcript/absence_review.php',
        ['status' => $statusfilter, 'cohortid' => $cohortid]
    ));
}

$statuslabels = [
    'pending'  => get_string('absence_pending', 'local_meetinghouse_transcript'),
    'approved' => get_string('absence_approved_label', 'local_meetinghouse_transcript'),
    'denied'   => get_string('absence_denied_label', 'local_meetinghouse_transcript'),
];

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('absence_review', 'local_meetinghouse_transcript'));

// Filters.
echo html_writer::start_div('d-flex flex-wrap gap-3 align-items-end mb-3');

$statsopts = $statuslabels + ['all' => get_string('all')];
$ss = new single_select(
    new moodle_url('/local/meetinghouse_transcript/absence_review.php', ['cohortid' => $cohortid]),
    'status',
    $statsopts,
    $statusfilter,
    null
);
$ss->label = get_string('status');
echo html_writer::div($OUTPUT->render($ss));

// Cohort filter, limited to the viewer's school.
$cohorts = school_scope::cohorts();
if (!empty($cohorts)) {
    $co = [0 => get_string('all')];
    // The single_select() widget prints option labels as they are, so clean them here.
    foreach ($cohorts as $c) {
        $co[$c->id] = format_string($c->name);
    }
    $cs = new single_select(
        new moodle_url('/local/meetinghouse_transcript/absence_review.php', ['status' => $statusfilter]),
        'cohortid',
        $co,
        $cohortid,
        null
    );
    $cs->label = get_string('filterbycohort', 'local_meetinghouse_transcript');
    echo html_writer::div($OUTPUT->render($cs));
}

echo html_writer::end_div();

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Count pending for badge, within the viewer's school.
[$scopesql, $scopeparams] = school_scope::user_in_sql('a.userid', 'pc');
$pendingcount = $DB->count_records_sql(
    "SELECT COUNT(1) FROM {local_meetinghouse_transcript_absences} a WHERE a.status = 'pending'"
    . ($scopesql ? " AND {$scopesql}" : ''),
    $scopeparams
);
if ($pendingcount > 0 && $statusfilter !== 'pending') {
    echo '<div class="alert alert-warning">'
        . get_string('pending_absences', 'local_meetinghouse_transcript', $pendingcount) . '</div>';
}

// Query absences.
$where = 'WHERE 1=1';
$params = [];

[$scopesql, $scopeparams] = school_scope::user_in_sql('a.userid');
if ($scopesql) {
    $where .= " AND {$scopesql}";
    $params += $scopeparams;
}

if ($statusfilter !== 'all') {
    $where .= ' AND a.status = :status';
    $params['status'] = $statusfilter;
}

$cohortjoin = '';
if ($cohortid > 0) {
    $cohortjoin = 'JOIN {cohort_members} cm ON cm.userid = a.userid AND cm.cohortid = :cohortid';
    $params['cohortid'] = $cohortid;
}

// The full set of name columns, so fullname() can follow the site's name display format.
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$absences = $DB->get_records_sql(
    "SELECT a.*, $namefields, u.email
       FROM {local_meetinghouse_transcript_absences} a
       JOIN {user} u ON u.id = a.userid
       $cohortjoin
       $where
      ORDER BY a.absencedate DESC, u.lastname ASC",
    $params
);

if (empty($absences)) {
    echo $OUTPUT->notification(get_string('no_absences', 'local_meetinghouse_transcript'), 'info');
} else {
    // Bulk approve form wrapper (only for pending).
    if ($statusfilter === 'pending') {
        echo '<form method="post" action="absence_review.php">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="bulkapprove">';
        echo '<input type="hidden" name="status" value="' . $statusfilter . '">';
        echo '<input type="hidden" name="cohortid" value="' . $cohortid . '">';
        echo '<button type="submit" class="btn btn-sm btn-success mb-2">'
            . get_string('approve_selected', 'local_meetinghouse_transcript') . '</button>';
    }

    $table = new html_table();
    $headers = [];
    if ($statusfilter === 'pending') {
        // Core's toggle-all widget ships its own script, so the page needs none.
        $headers[] = $OUTPUT->render(new \core\output\checkbox_toggleall('absences', true, [
            'id' => 'selectall',
            'name' => 'selectall',
            'label' => get_string('selectall'),
            'labelclasses' => 'sr-only visually-hidden',
        ]));
    }
    $headers = array_merge($headers, [
        get_string('name'),
        get_string('date'),
        get_string('absence_reason', 'local_meetinghouse_transcript'),
        get_string('absence_details', 'local_meetinghouse_transcript'),
        get_string('documentation', 'local_meetinghouse_transcript'),
        get_string('status'),
        get_string('actions'),
    ]);
    $table->head = $headers;
    $table->attributes['class'] = 'generaltable';

    $statuscolors = ['pending' => 'warning', 'approved' => 'success', 'denied' => 'danger'];
    $fs = get_file_storage();
    // Each deny form is printed after the table and its note field and button
    // point at it by id. A form inside the bulk form is not valid HTML: the
    // browser folds the first row's deny fields into the bulk form, and
    // Approve selected then denies that row.
    $denyforms = '';

    foreach ($absences as $ab) {
        $statusbadge = html_writer::tag(
            'span',
            s($statuslabels[$ab->status] ?? $ab->status),
            ['class' => 'badge bg-' . ($statuscolors[$ab->status] ?? 'secondary')]
        );

        // Files.
        $files = $fs->get_area_files(
            $syscontext->id,
            'local_meetinghouse_transcript',
            'absence_documentation',
            $ab->id,
            'filename',
            false
        );
        $filelinks = [];
        foreach ($files as $f) {
            $url = moodle_url::make_pluginfile_url(
                $f->get_contextid(),
                $f->get_component(),
                $f->get_filearea(),
                $f->get_itemid(),
                $f->get_filepath(),
                $f->get_filename()
            );
            $filelinks[] = html_writer::link(
                $url,
                s($f->get_filename()),
                ['class' => 'small', 'target' => '_blank']
            );
        }
        $filehtml = !empty($filelinks) ? implode('<br>', $filelinks) : ' - ';

        // Actions.
        $actions = '';
        if ($ab->status === 'pending') {
            $actions .= '<div class="d-flex gap-1 flex-wrap">';
            $actions .= html_writer::link(
                new moodle_url(
                    '/local/meetinghouse_transcript/absence_review.php',
                    ['action' => 'approve', 'absenceid' => $ab->id, 'sesskey' => sesskey(),
                    'status' => $statusfilter,
                    'cohortid' => $cohortid]
                ),
                get_string('approve', 'local_meetinghouse_transcript'),
                ['class' => 'btn btn-sm btn-success']
            );
            // Deny with note: a details element opens the note form with no script.
            $actions .= '<details class="absence-deny-form">';
            $actions .= '<summary class="btn btn-sm btn-danger">'
                . get_string('deny', 'local_meetinghouse_transcript') . '</summary>';
            $denyformid = 'absence-deny-form-' . (int) $ab->id;
            $denyforms .= '<form method="post" action="absence_review.php" id="' . $denyformid . '">'
                . '<input type="hidden" name="sesskey" value="' . sesskey() . '">'
                . '<input type="hidden" name="action" value="deny">'
                . '<input type="hidden" name="absenceid" value="' . (int) $ab->id . '">'
                . '<input type="hidden" name="status" value="' . $statusfilter . '">'
                . '<input type="hidden" name="cohortid" value="' . $cohortid . '">'
                . '</form>';
            $actions .= '<div class="mt-2">';
            $actions .= '<textarea form="' . $denyformid . '" name="reviewnote" '
                . 'class="form-control form-control-sm mb-1" rows="2" '
                . 'placeholder="' . s(get_string('deny_reason', 'local_meetinghouse_transcript')) . '"></textarea>';
            $actions .= '<button form="' . $denyformid . '" type="submit" class="btn btn-sm btn-danger">'
                . get_string('confirm_deny', 'local_meetinghouse_transcript') . '</button>';
            $actions .= '</div></details>';
            $actions .= '</div>';
        } else if ($ab->reviewedby) {
            $reviewer = $DB->get_record('user', ['id' => $ab->reviewedby]);
            $actions = '<div class="small text-muted">'
                . get_string('reviewed_by', 'local_meetinghouse_transcript') . ': '
                . ($reviewer ? s(fullname($reviewer)) : '')
                . '<br>' . userdate($ab->reviewedat) . '</div>';
            if (!empty($ab->reviewnote)) {
                $actions .= '<div class="small fst-italic">' . s($ab->reviewnote) . '</div>';
            }
        }

        $row = [];
        if ($statusfilter === 'pending') {
            $row[] = $OUTPUT->render(new \core\output\checkbox_toggleall('absences', false, [
                'id' => 'absence-select-' . $ab->id,
                'name' => 'selected[]',
                'value' => $ab->id,
                'classes' => 'absence-select',
                'label' => get_string('select'),
                'labelclasses' => 'sr-only visually-hidden',
            ]));
        }
        $row[] = s(fullname($ab));
        $row[] = userdate($ab->absencedate, get_string('strftimedate', 'langconfig'));
        $row[] = get_string('reason_' . $ab->reason, 'local_meetinghouse_transcript');
        $row[] = s($ab->details);
        $row[] = $filehtml;
        $row[] = $statusbadge;
        $row[] = $actions;

        $table->data[] = $row;
    }
    echo html_writer::table($table);

    if ($statusfilter === 'pending') {
        echo '</form>';
    }
    echo $denyforms;
}


echo $OUTPUT->footer();
