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
 * Absence Report: absence reports across students and cohorts.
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

$cohortid  = optional_param('cohortid', 0, PARAM_INT);
$datefrom  = optional_param('datefrom', '', PARAM_RAW);
$dateto    = optional_param('dateto', '', PARAM_RAW);
$download  = optional_param('download', '', PARAM_ALPHA);
$reasonfilter = optional_param('reason', 'all', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/absence_report.php');
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('absence_report', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('absence_report', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

// A cohort id from another school behaves like one that does not exist.
if ($cohortid > 0 && !school_scope::can_see_cohort($cohortid)) {
    $cohortid = 0;
}

// Build query.
$where = "WHERE a.status IN ('approved', 'denied')";
$params = [];

[$scopesql, $scopeparams] = school_scope::user_in_sql('a.userid');
if ($scopesql) {
    $where .= " AND {$scopesql}";
    $params += $scopeparams;
}

if ($cohortid > 0) {
    $where .= ' AND EXISTS (SELECT 1 FROM {cohort_members} cm WHERE cm.userid = a.userid AND cm.cohortid = :cohortid)';
    $params['cohortid'] = $cohortid;
}
if (!empty($datefrom) && ($ts = strtotime($datefrom))) {
    $where .= ' AND a.absencedate >= :datefrom';
    $params['datefrom'] = $ts;
}
if (!empty($dateto) && ($ts = strtotime($dateto))) {
    $where .= ' AND a.absencedate <= :dateto';
    $params['dateto'] = $ts + 86399; // End of day.
}
if ($reasonfilter !== 'all') {
    $where .= ' AND a.reason = :reason';
    $params['reason'] = $reasonfilter;
}

// The full set of name columns, so fullname() can follow the site's name display format.
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$sql = "SELECT a.*, $namefields, u.email, u.idnumber
          FROM {local_meetinghouse_transcript_absences} a
          JOIN {user} u ON u.id = a.userid
         $where
         ORDER BY u.lastname, u.firstname, a.absencedate DESC";
$absences = $DB->get_records_sql($sql, $params);

$statuslabels = [
    'pending'  => get_string('absence_pending', 'local_meetinghouse_transcript'),
    'approved' => get_string('absence_approved_label', 'local_meetinghouse_transcript'),
    'denied'   => get_string('absence_denied_label', 'local_meetinghouse_transcript'),
];
$reasonlabels = [
    'medical'  => get_string('reason_medical', 'local_meetinghouse_transcript'),
    'personal' => get_string('reason_personal', 'local_meetinghouse_transcript'),
    'family'   => get_string('reason_family', 'local_meetinghouse_transcript'),
    'other'    => get_string('reason_other', 'local_meetinghouse_transcript'),
];

// CSV export.
if ($download === 'csv' && !school_scope::is_empty()) {
    $fn = 'absence_report_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $fn . '"');
    $fp = fopen('php://output', 'w');
    fputcsv($fp, [
        get_string('name'),
        get_string('email'),
        get_string('absence_csv_studentid', 'local_meetinghouse_transcript'),
        get_string('date'),
        get_string('absence_reason', 'local_meetinghouse_transcript'),
        get_string('absence_details', 'local_meetinghouse_transcript'),
        get_string('status'),
        get_string('reviewed_by', 'local_meetinghouse_transcript'),
        get_string('absence_csv_reviewdate', 'local_meetinghouse_transcript'),
        get_string('review_note', 'local_meetinghouse_transcript'),
        get_string('absence_csv_hasdoc', 'local_meetinghouse_transcript'),
    ], ',', '"', '\\');

    $fs = get_file_storage();
    foreach ($absences as $ab) {
        $files = $fs->get_area_files(
            $syscontext->id,
            'local_meetinghouse_transcript',
            'absence_documentation',
            $ab->id,
            'filename',
            false
        );
        $hasdoc = !empty($files) ? get_string('yes') : get_string('no');
        $reviewer = '';
        if ($ab->reviewedby) {
            $ru = $DB->get_record('user', ['id' => $ab->reviewedby]);
            $reviewer = $ru ? fullname($ru) : '';
        }
        fputcsv($fp, [
            $ab->firstname . ' ' . $ab->lastname, $ab->email, $ab->idnumber,
            date('Y-m-d', $ab->absencedate),
            $reasonlabels[$ab->reason] ?? $ab->reason, $ab->details,
            $statuslabels[$ab->status] ?? $ab->status,
            $reviewer,
            $ab->reviewedat ? date('Y-m-d H:i', $ab->reviewedat) : '',
            $ab->reviewnote, $hasdoc,
        ], ',', '"', '\\');
    }
    fclose($fp);
    exit;
}

// Page output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('absence_report', 'local_meetinghouse_transcript'));

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Filters.
echo '<form method="get" action="absence_report.php" class="d-flex flex-wrap gap-3 align-items-end mb-4">';

// Cohort, limited to the viewer's school.
$cohorts = school_scope::cohorts();
echo '<div>';
echo '<label class="form-label small">' . get_string('filterbycohort', 'local_meetinghouse_transcript') . '</label>';
echo '<select name="cohortid" class="form-select form-select-sm">';
echo '<option value="0">' . get_string('all') . '</option>';
foreach ($cohorts as $c) {
    $sel = ($cohortid == $c->id) ? 'selected' : '';
    echo '<option value="' . $c->id . '" ' . $sel . '>' . format_string($c->name) . '</option>';
}
echo '</select></div>';

// Date range.
echo '<div>';
echo '<label class="form-label small">' . get_string('absence_from', 'local_meetinghouse_transcript') . '</label>';
echo '<input type="date" name="datefrom" class="form-control form-control-sm" value="' . s($datefrom) . '">';
echo '</div>';
echo '<div>';
echo '<label class="form-label small">' . get_string('absence_to', 'local_meetinghouse_transcript') . '</label>';
echo '<input type="date" name="dateto" class="form-control form-control-sm" value="' . s($dateto) . '">';
echo '</div>';

// Reason.
echo '<div>';
echo '<label class="form-label small">' . get_string('absence_reason', 'local_meetinghouse_transcript') . '</label>';
echo '<select name="reason" class="form-select form-select-sm">';
$reasons = ['all' => get_string('all')] + $reasonlabels;
foreach ($reasons as $k => $v) {
    $sel = ($reasonfilter === $k) ? 'selected' : '';
    echo '<option value="' . $k . '" ' . $sel . '>' . $v . '</option>';
}
echo '</select></div>';

echo '<div><button type="submit" class="btn btn-sm btn-primary">' . get_string('filter') . '</button></div>';
echo '</form>';

// Summary stats.
$totalcount    = count($absences);
$approvedcount = count(array_filter($absences, fn($a) => $a->status === 'approved'));
$deniedcount   = count(array_filter($absences, fn($a) => $a->status === 'denied'));
$medicalcount  = count(array_filter($absences, fn($a) => $a->reason === 'medical'));

echo '<div class="d-flex gap-4 mb-4">';
echo '<div class="text-center"><div class="h3">' . $totalcount . '</div><div class="small text-muted">'
    . get_string('total') . '</div></div>';
echo '<div class="text-center"><div class="h3 text-success">' . $approvedcount . '</div><div class="small text-muted">'
    . get_string('absence_approved_label', 'local_meetinghouse_transcript') . '</div></div>';
echo '<div class="text-center"><div class="h3 text-danger">' . $deniedcount . '</div><div class="small text-muted">'
    . get_string('absence_denied_label', 'local_meetinghouse_transcript') . '</div></div>';
echo '<div class="text-center"><div class="h3 text-info">' . $medicalcount . '</div><div class="small text-muted">'
    . get_string('reason_medical', 'local_meetinghouse_transcript') . '</div></div>';
echo '</div>';

// Export button.
$exportparams = ['download' => 'csv', 'cohortid' => $cohortid, 'reason' => $reasonfilter];
if ($datefrom) {
    $exportparams['datefrom'] = $datefrom;
}
if ($dateto) {
    $exportparams['dateto'] = $dateto;
}
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/absence_report.php', $exportparams),
    get_string('export_csv', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-outline-secondary btn-sm mb-3']
);

// Results table.
if (empty($absences)) {
    echo $OUTPUT->notification(get_string('no_absences', 'local_meetinghouse_transcript'), 'info');
} else {
    $table = new html_table();
    $table->head = [
        get_string('name'),
        get_string('date'),
        get_string('absence_reason', 'local_meetinghouse_transcript'),
        get_string('absence_details', 'local_meetinghouse_transcript'),
        get_string('documentation', 'local_meetinghouse_transcript'),
        get_string('status'),
        get_string('review_note', 'local_meetinghouse_transcript'),
    ];
    $table->attributes['class'] = 'generaltable';

    $statuscolors = ['approved' => 'success', 'denied' => 'danger'];
    $fs = get_file_storage();

    foreach ($absences as $ab) {
        $statusbadge = html_writer::tag(
            'span',
            s($statuslabels[$ab->status] ?? $ab->status),
            ['class' => 'badge bg-' . ($statuscolors[$ab->status] ?? 'secondary')]
        );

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

        $reviewnote = '';
        if ($ab->reviewedby) {
            $ru = $DB->get_record('user', ['id' => $ab->reviewedby]);
            $reviewnote = '<span class="small text-muted">' . ($ru ? s(fullname($ru)) : '') . '</span>';
            if (!empty($ab->reviewnote)) {
                $reviewnote .= '<br>' . s($ab->reviewnote);
            }
        }

        $table->data[] = [
            s(fullname($ab)),
            userdate($ab->absencedate, get_string('strftimedate', 'langconfig')),
            s($reasonlabels[$ab->reason] ?? $ab->reason),
            s($ab->details),
            !empty($filelinks) ? implode('<br>', $filelinks) : ' - ',
            $statusbadge,
            $reviewnote,
        ];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->footer();
