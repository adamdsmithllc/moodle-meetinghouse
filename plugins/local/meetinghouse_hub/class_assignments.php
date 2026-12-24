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
 * Class assignment sheet - one-page overview of all classes for a cohort.
 *
 * Shows: course, group, shift, room, teacher(s), student count.
 * Accessible to admin, coordinators, and clients.
 * Landscape PDF export.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();
// Allow admin, coordinators, clients.
if (
    !has_capability('local/meetinghouse_hub:viewclasses', $context)
    && !has_capability('local/meetinghouse_hub:manageschedule', $context)
) {
    throw new required_capability_exception($context, 'local/meetinghouse_hub:viewclasses', 'nopermissions', '');
}

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$foreign = false;

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/class_assignments.php'));
$PAGE->set_context($context);
$PAGE->set_title(get_string('classassignments', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('classassignments', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

// Determine visible cohorts.
// Schools are kept apart: staff see their school's cohorts and nothing
// outside it, whatever hub capability they hold. A client or teacher who is
// a member of a cohort keeps that cohort, since that is their own record.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$allcohorts = $scope->cohorts() + $scope->own_cohorts();
uasort($allcohorts, fn($x, $y) => strcasecmp($x->name, $y->name));

// The cohort id comes from the browser; one outside the viewer's set shows
// nothing, as if it did not exist.
if ($cohortid && !isset($allcohorts[$cohortid])) {
    $cohortid = 0;
    $foreign = true;
}

// Fetch class data for selected cohort.
$classes = [];
$cohortname = '';
if ($cohortid) {
    $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
    $cohortname = $cohort ? $cohort->name : '';

    // A retired student keeps their group membership, so their grades for the
    // level keep resolving, and only their role changes. Counting raw group
    // members therefore counts staff and people who have already left. The
    // transcript plugin owns what "retired" means; without it nobody is.
    $formerexclude = '';
    $formerparams = [];
    if (method_exists('\\local_meetinghouse_transcript\\promotion_engine', 'former_role_exclusion_sql')) {
        [$formerexclude, $formerparams] =
            \local_meetinghouse_transcript\promotion_engine::former_role_exclusion_sql('gm.userid', 'cl.courseid');
    }

    // Get courses that cohort members are enrolled in, then find classes.
    $classes = $DB->get_records_sql(
        "SELECT cl.id, cl.courseid, cl.groupid, cl.shiftid, cl.startdate, cl.enddate,
                cl.ismock,
                co.shortname AS courseshortname, co.fullname AS coursefullname,
                g.name AS groupname,
                sh.name AS shiftname, sh.starttime, sh.endtime,
                camp.name AS campusname, bld.name AS buildingname, rm.name AS roomname,
                br.shortname AS branchshort,
                (SELECT COUNT(DISTINCT gm.userid)
                  FROM {groups_members} gm
                  JOIN {user} gu ON gu.id = gm.userid AND gu.deleted = 0
                  JOIN {role_assignments} ra ON ra.userid = gm.userid
                  JOIN {context} ctx ON ctx.id = ra.contextid
                                    AND ctx.contextlevel = :ctxcourse
                                    AND ctx.instanceid = cl.courseid
                  JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
                 WHERE gm.groupid = cl.groupid $formerexclude) AS studentcount
           FROM {local_meetinghouse_hub_classes} cl
           JOIN {course} co ON co.id = cl.courseid
           JOIN {groups} g ON g.id = cl.groupid
           JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
      LEFT JOIN {local_meetinghouse_hub_campuses} camp ON camp.id = cl.campusid
      LEFT JOIN {local_meetinghouse_hub_buildings} bld ON bld.id = cl.buildingid
      LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = cl.roomid
      LEFT JOIN {local_meetinghouse_hub_branches} br ON br.id = cl.branchid
          WHERE cl.status = 'active'
            AND EXISTS (
                SELECT 1 FROM {groups_members} gm2
                  JOIN {cohort_members} cm2 ON cm2.userid = gm2.userid
                 WHERE gm2.groupid = cl.groupid AND cm2.cohortid = :cohortid
            )
          ORDER BY sh.sortorder ASC, co.shortname ASC, g.name ASC",
        ['cohortid' => $cohortid, 'ctxcourse' => CONTEXT_COURSE] + $formerparams
    );

    // Fetch teachers for each class. fullname() wants every name field the
    // site may be configured to show.
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    foreach ($classes as $cl) {
        $teachers = $DB->get_records_sql(
            "SELECT DISTINCT u.id, $namefields
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {user} u ON u.id = sc.userid
              WHERE sc.classid = :classid
                AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now)
              ORDER BY u.firstname ASC, u.lastname ASC",
            ['classid' => $cl->id, 'now' => \local_meetinghouse_core\schedule_day::today()]
        );
        $cl->teachers = [];
        foreach ($teachers as $t) {
            $cl->teachers[] = fullname($t);
        }
    }
}

// PDF Export.
if ($download === 'pdf' && !empty($classes) && $cohortid) {
    require_once($CFG->libdir . '/pdflib.php');

    $pdf = new pdf('L', 'mm', 'A4', true, 'UTF-8');
    $pdf->SetCreator('Meetinghouse Suite');
    $pdf->SetAuthor(\local_meetinghouse_core\institution::display_name());
    $pdf->SetTitle(get_string('ca_pdftitle', 'local_meetinghouse_hub', $cohortname));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(true);
    $pdf->SetAutoPageBreak(true, 15);

    $pdf->AddPage('L');
    $pagew = 277;

    // Title.
    $pdf->SetFont('freeserif', 'B', 16);
    $pdf->Cell(0, 10, get_string('classassignments', 'local_meetinghouse_hub'), 0, 1, 'C');
    $pdf->SetFont('freeserif', '', 10);
    $pdf->Cell(0, 6, get_string(
        'ca_pdfsubtitle',
        'local_meetinghouse_hub',
        (object) ['cohort' => $cohortname, 'date' => userdate(time())]
    ), 0, 1, 'C');
    $pdf->Ln(4);

    // Table header.
    $pdf->SetFont('freeserif', 'B', 8);
    $pdf->SetFillColor(44, 62, 80);
    $pdf->SetTextColor(255);
    $cols = [16, 50, 30, 35, 25, 55, 40, 26];
    $heads = [
        get_string('branch', 'local_meetinghouse_hub'), get_string('course'), get_string('group'),
        get_string('shift', 'local_meetinghouse_hub'), get_string('room', 'local_meetinghouse_hub'),
        get_string('teacherlist', 'local_meetinghouse_hub'), get_string('dates', 'local_meetinghouse_hub'),
        get_string('students'),
    ];
    for ($i = 0; $i < count($heads); $i++) {
        $pdf->Cell($cols[$i], 7, $heads[$i], 1, 0, 'C', true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(0);
    $pdf->SetFont('freeserif', '', 7);

    $fill = false;
    foreach ($classes as $cl) {
        $pdf->SetFillColor($fill ? 245 : 255, $fill ? 245 : 255, $fill ? 245 : 255);
        $fill = !$fill;

        $branch = ($cl->branchshort !== null && $cl->branchshort !== '') ? $cl->branchshort : '-';
        $shift = $cl->shiftname;
        if ($cl->starttime && $cl->endtime) {
            $shift .= ' (' . $cl->starttime . '-' . $cl->endtime . ')';
        }
        $loc = array_filter([$cl->campusname ?? '', $cl->buildingname ?? '', $cl->roomname ?? '']);
        $room = !empty($loc) ? implode(', ', $loc) : '-';
        $teachers = !empty($cl->teachers) ? implode(', ', $cl->teachers) : get_string('unassigned', 'local_meetinghouse_hub');
        $dates = \local_meetinghouse_core\schedule_day::format($cl->startdate, '%Y-%m-%d');
        if ($cl->enddate) {
            $dates = get_string(
                'daterange',
                'local_meetinghouse_hub',
                (object) ['from' => $dates, 'to' => \local_meetinghouse_core\schedule_day::format($cl->enddate, '%Y-%m-%d')]
            );
        }

        $courselabel = !empty($cl->ismock)
            ? get_string('mockprefix', 'local_meetinghouse_hub', $cl->courseshortname) : $cl->courseshortname;
        $pdf->Cell($cols[0], 5, $branch, 1, 0, 'C', true);
        $pdf->Cell($cols[1], 5, $courselabel, 1, 0, 'L', true);
        $pdf->Cell($cols[2], 5, $cl->groupname, 1, 0, 'L', true);
        $pdf->Cell($cols[3], 5, $shift, 1, 0, 'L', true);
        $pdf->Cell($cols[4], 5, $room, 1, 0, 'L', true);
        $pdf->Cell($cols[5], 5, $teachers, 1, 0, 'L', true);
        $pdf->Cell($cols[6], 5, $dates, 1, 0, 'C', true);
        $pdf->Cell($cols[7], 5, $cl->studentcount, 1, 1, 'C', true);
    }

    // Summary footer.
    $pdf->Ln(4);
    $pdf->SetFont('freeserif', 'B', 9);
    $totalstudents = array_sum(array_column((array) $classes, 'studentcount'));
    $pdf->Cell(0, 5, get_string(
        'ca_pdftotal',
        'local_meetinghouse_hub',
        (object) ['classes' => count($classes), 'students' => $totalstudents]
    ), 0, 1, 'L');

    $filename = 'class_assignments_' . preg_replace('/[^a-zA-Z0-9]/', '_', $cohortname) . '_' . date('Ymd') . '.pdf';
    $pdf->Output($filename, 'D');
    exit;
}

// HTML Output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('classassignments', 'local_meetinghouse_hub'));

if (!empty($foreign)) {
    echo $OUTPUT->notification($scope->foreign_message(), 'error');
}
if (empty($allcohorts) && $scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

// Cohort selector.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
echo html_writer::start_div('card p-3');
echo html_writer::start_div('row g-3 align-items-end');

echo html_writer::start_div('col-md-4');
echo html_writer::tag('label', get_string('cohort', 'local_meetinghouse_hub'), ['class' => 'form-label fw-bold']);
$opts = [0 => get_string('selectcohort', 'local_meetinghouse_hub')];
foreach ($allcohorts as $c) {
    $opts[$c->id] = format_string($c->name);
}
echo html_writer::select($opts, 'cohortid', $cohortid, false, ['class' => 'form-select']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-2');
echo html_writer::tag('button', get_string('load', 'local_meetinghouse_hub'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_div();

if ($cohortid && !empty($classes)) {
    $pdfurl = new moodle_url('/local/meetinghouse_hub/class_assignments.php', [
        'cohortid' => $cohortid, 'download' => 'pdf',
    ]);
    echo html_writer::start_div('col-md-3');
    echo '<a href="' . $pdfurl->out() . '" class="btn me-2" style="background:#2c3e50;color:#fff">'
        . get_string('ca_exportpdf', 'local_meetinghouse_hub') . '</a>';
    $listurl = new moodle_url('/local/meetinghouse_hub/class_list.php', [
        'cohortid' => $cohortid, 'download' => 'pdf', 'version' => 'client',
    ]);
    $rosterurl = new moodle_url('/local/meetinghouse_hub/class_list.php', [
        'cohortid' => $cohortid, 'download' => 'pdf', 'version' => 'class',
    ]);
    echo '<a href="' . $listurl->out() . '" class="btn" style="background:#2471a3;color:#fff">'
        . get_string('ca_printclient', 'local_meetinghouse_hub') . '</a>';
    echo '<a href="' . $rosterurl->out() . '" class="btn" style="background:#27ae60;color:#fff">'
        . get_string('ca_printroster', 'local_meetinghouse_hub') . '</a>';
    echo html_writer::end_div();
}

echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

if ($cohortid && !empty($classes)) {
    // Summary.
    $totalstudents = array_sum(array_column((array) $classes, 'studentcount'));
    $totalteachers = 0;
    foreach ($classes as $cl) {
        $totalteachers += count($cl->teachers);
    }

    echo '<div class="d-flex gap-3 mb-3">';
    foreach (
        [
        [get_string('classes', 'local_meetinghouse_hub'), count($classes), 'background:#2c3e50;color:#fff'],
        [get_string('students'), $totalstudents, 'background:#2471a3;color:#fff'],
        [get_string('ca_teachersassigned', 'local_meetinghouse_hub'), $totalteachers, 'background:#27ae60;color:#fff'],
        ] as [$label, $val, $style]
    ) {
        echo '<div class="text-center"><span class="badge fs-6" style="' . $style . '">' . (int) $val . '</span>'
            . '<div class="small">' . $label . '</div></div>';
    }
    echo '</div>';

    // Table.
    echo '<div class="table-responsive">';
    echo '<table class="table table-sm table-striped align-middle" id="assignments-table">';
    echo '<thead class="table-dark"><tr>';
    foreach (
        [get_string('branch', 'local_meetinghouse_hub'), get_string('course'), get_string('group'),
            get_string('shift', 'local_meetinghouse_hub'), get_string('room', 'local_meetinghouse_hub'),
            get_string('teacherlist', 'local_meetinghouse_hub'), get_string('dates', 'local_meetinghouse_hub')] as $heading
    ) {
        echo '<th>' . $heading . '</th>';
    }
    echo '<th class="text-center">' . get_string('students') . '</th>';
    echo '<th class="text-center">' . get_string('ca_list', 'local_meetinghouse_hub') . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($classes as $cl) {
        $shift = format_string($cl->shiftname);
        if ($cl->starttime && $cl->endtime) {
            $shift .= ' <small class="text-muted">(' . s($cl->starttime) . '-' . s($cl->endtime) . ')</small>';
        }
        $loc = array_filter([$cl->campusname ?? '', $cl->buildingname ?? '', $cl->roomname ?? '']);
        $room = !empty($loc) ? s(implode(', ', $loc)) : '<span class="text-muted">-</span>';
        $dates = \local_meetinghouse_core\schedule_day::format($cl->startdate, '%Y-%m-%d');
        if ($cl->enddate) {
            $dates = get_string(
                'daterange',
                'local_meetinghouse_hub',
                (object) ['from' => $dates, 'to' => \local_meetinghouse_core\schedule_day::format($cl->enddate, '%Y-%m-%d')]
            );
        }

        echo '<tr>';
        echo '<td>' . ($cl->branchshort !== null && $cl->branchshort !== ''
            ? '<span class="badge" style="background:#2c3e50;color:#fff">' . s($cl->branchshort) . '</span>'
            : '<span class="text-muted">-</span>') . '</td>';
        echo '<td><a href="' . (new moodle_url('/course/view.php', ['id' => $cl->courseid]))->out(false) . '">'
            . format_string($cl->courseshortname) . '</a>'
            . (!empty($cl->ismock) ? ' <span class="badge" style="background:#000;color:#fff">'
                . get_string('mock', 'local_meetinghouse_hub') . '</span>' : '')
            . '<br><small class="text-muted">'
            . format_string($cl->coursefullname) . '</small></td>';
        echo '<td>' . format_string($cl->groupname) . '</td>';
        echo '<td>' . $shift . '</td>';
        echo '<td><small>' . $room . '</small></td>';

        if (!empty($cl->teachers)) {
            echo '<td>';
            foreach ($cl->teachers as $tname) {
                echo '<span class="badge" style="background:#27ae60;color:#fff;margin:1px">' . s($tname) . '</span>';
            }
            echo '</td>';
        } else {
            echo '<td><span class="badge" style="background:#c0392b;color:#fff">'
                . get_string('unassigned', 'local_meetinghouse_hub') . '</span></td>';
        }

        echo '<td class="small">' . $dates . '</td>';
        echo '<td class="text-center"><strong>' . (int) $cl->studentcount . '</strong></td>';
        $listurl = new moodle_url('/local/meetinghouse_hub/class_list.php', ['classid' => $cl->id, 'version' => 'client']);
        $rosterurl = new moodle_url('/local/meetinghouse_hub/class_list.php', ['classid' => $cl->id, 'version' => 'class']);
        echo '<td class="text-center text-nowrap">';
        echo '<a href="' . $listurl->out() . '" class="btn btn-sm me-1" style="background:#2471a3;color:#fff;font-size:0.75em">'
            . get_string('ca_client', 'local_meetinghouse_hub') . '</a>';
        echo '<a href="' . $rosterurl->out() . '" class="btn btn-sm" style="background:#27ae60;color:#fff;font-size:0.75em">'
            . get_string('ca_roster', 'local_meetinghouse_hub') . '</a>';
        echo '</td>';
        echo '</tr>';
    }

    echo '</tbody></table></div>';
} else if ($cohortid) {
    echo $OUTPUT->notification(get_string('ca_noclasses', 'local_meetinghouse_hub'), 'info');
}

echo $OUTPUT->footer();
