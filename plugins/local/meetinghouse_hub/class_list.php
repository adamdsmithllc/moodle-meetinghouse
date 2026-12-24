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
 * Class list - printable student roster for one or all classes in a cohort.
 *
 * Single class: ?classid=123
 * All classes in a cohort: ?cohortid=456
 * PDF: add &download=pdf
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();
if (
    !has_capability('local/meetinghouse_hub:viewclasses', $context)
    && !has_capability('local/meetinghouse_hub:manageschedule', $context)
) {
    throw new required_capability_exception($context, 'local/meetinghouse_hub:viewclasses', 'nopermissions', '');
}

$classid  = optional_param('classid', 0, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$version  = optional_param('version', 'client', PARAM_ALPHA); // Either client or class.
$isclientversion = ($version !== 'class');
// Each version prints the profile fields its own setting names: the client
// version is handed to the client, the class version is used in class.
$fieldcols = \local_meetinghouse_hub\class_list::columns($isclientversion ? 'client' : 'class');
$fieldnames = array_keys($fieldcols);
$layout = \local_meetinghouse_hub\class_list::layout(
    $isclientversion ? 'client' : 'class',
    get_string('cl_nameenglish', 'local_meetinghouse_hub')
);

// Schools are kept apart: the roster of a class or cohort outside the
// viewer's school is never loaded, whichever id the request carries. A
// client or teacher keeps a cohort they are a member of, their own record.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$allcohorts = $scope->cohorts() + $scope->own_cohorts();
uasort($allcohorts, fn($x, $y) => strcasecmp($x->name, $y->name));
$foreign = false;
if ($cohortid && !isset($allcohorts[$cohortid])) {
    $cohortid = 0;
    $foreign = true;
}
if ($classid && !$scope->can_see_class($classid)) {
    // A member of a cohort may still print their own cohort's classes, so a
    // class reached through such a cohort stays open to them.
    $owncohorts = array_diff_key($allcohorts, $scope->cohorts());
    $inown = false;
    if ($owncohorts) {
        [$oinsql, $oparams] = $DB->get_in_or_equal(array_keys($owncohorts), SQL_PARAMS_NAMED, 'own');
        $oparams['classid'] = $classid;
        $inown = $DB->record_exists_sql(
            "SELECT 1
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {groups_members} gm ON gm.groupid = cl.groupid
               JOIN {cohort_members} cm ON cm.userid = gm.userid
              WHERE cl.id = :classid AND cm.cohortid $oinsql",
            $oparams
        );
    }
    if (!$inown) {
        $classid = 0;
        $foreign = true;
    }
}

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/class_list.php'));
$PAGE->set_context($context);
$PAGE->set_title(get_string('classlist', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('classlist', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

// Determine which classes to load.
$rosters = [];
$cohortname = '';

if ($classid) {
    $r = \local_meetinghouse_hub\class_list::load_roster($classid, $fieldnames);
    if ($r) {
        $rosters[] = $r;
    }
} else if ($cohortid) {
    $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
    $cohortname = $cohort ? $cohort->name : '';

    // Find all active classes with students from this cohort.
    $classids = $DB->get_fieldset_sql(
        "SELECT DISTINCT cl.id
           FROM {local_meetinghouse_hub_classes} cl
           JOIN {groups_members} gm ON gm.groupid = cl.groupid
           JOIN {cohort_members} cm ON cm.userid = gm.userid
          WHERE cl.status = 'active' AND cm.cohortid = :cohortid
          ORDER BY cl.id",
        ['cohortid' => $cohortid]
    );
    foreach ($classids as $cid) {
        $r = \local_meetinghouse_hub\class_list::load_roster((int) $cid, $fieldnames);
        if ($r) {
            $rosters[] = $r;
        }
    }
    // Sort by shift then course then group.
    usort($rosters, function ($a, $b) {
        return ($a->shiftname <=> $b->shiftname) ?: ($a->courseshortname <=> $b->courseshortname)
            ?: ($a->groupname <=> $b->groupname);
    });
}

// PDF Export.
if ($download === 'pdf' && !empty($rosters)) {
    require_once($CFG->libdir . '/pdflib.php');

    if ($isclientversion) {
        $title = $cohortname ? get_string('cl_liststitle', 'local_meetinghouse_hub', $cohortname)
            : get_string('classlist', 'local_meetinghouse_hub');
    } else {
        $title = $cohortname ? get_string('cl_rostertitle', 'local_meetinghouse_hub', $cohortname)
            : get_string('classroster', 'local_meetinghouse_hub');
    }
    $pdf = new pdf('L', 'mm', 'A4', true, 'UTF-8');
    $pdf->SetCreator('Meetinghouse Suite');
    $pdf->SetAuthor(\local_meetinghouse_core\institution::display_name());
    $pdf->SetTitle($title);
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(true);
    $pdf->SetAutoPageBreak(true, 15);

    foreach ($rosters as $cl) {
        $pdf->AddPage('L');

        // Class header.
        $pdf->SetFont('freeserif', 'B', 14);
        $pdf->Cell(0, 8, get_string($isclientversion ? 'classlist' : 'classroster', 'local_meetinghouse_hub'), 0, 1, 'C');

        $pdf->SetFont('freeserif', '', 9);
        $info = [];
        $info[] = get_string(
            'cl_pdfcourse',
            'local_meetinghouse_hub',
            (object) ['shortname' => $cl->courseshortname, 'fullname' => $cl->coursefullname]
        );
        $info[] = get_string('cl_pdfgroup', 'local_meetinghouse_hub', $cl->groupname);
        $pdf->Cell(0, 5, implode('  |  ', $info), 0, 1, 'C');

        $info2 = [];
        if ($cl->branchshort !== null && $cl->branchshort !== '') {
            $info2[] = get_string('cl_pdfbranch', 'local_meetinghouse_hub', $cl->branchshort);
        }
        $shift = $cl->shiftname;
        if ($cl->starttime && $cl->endtime) {
            $shift .= ' (' . $cl->starttime . '-' . $cl->endtime . ')';
        }
        $info2[] = get_string('cl_pdfshift', 'local_meetinghouse_hub', $shift);
        $loc = array_filter([$cl->campusname ?? '', $cl->buildingname ?? '', $cl->roomname ?? '']);
        if (!empty($loc)) {
            $info2[] = get_string('cl_pdfroom', 'local_meetinghouse_hub', implode(', ', $loc));
        }
        $teachers = !empty($cl->teachers) ? implode(', ', $cl->teachers) : get_string('unassigned', 'local_meetinghouse_hub');
        $info2[] = get_string('cl_pdfteachers', 'local_meetinghouse_hub', $teachers);
        $pdf->Cell(0, 5, implode('  |  ', $info2), 0, 1, 'C');

        $dates = \local_meetinghouse_core\schedule_day::format($cl->startdate, '%Y-%m-%d');
        if ($cl->enddate) {
            $dates = get_string(
                'daterange',
                'local_meetinghouse_hub',
                (object) ['from' => $dates, 'to' => \local_meetinghouse_core\schedule_day::format($cl->enddate, '%Y-%m-%d')]
            );
        }
        $pdf->Cell(0, 5, get_string(
            'cl_pdfdates',
            'local_meetinghouse_hub',
            (object) ['dates' => $dates, 'students' => $cl->studentcount]
        ), 0, 1, 'C');
        $pdf->Ln(3);

        // Student table - columns depend on version.
        $pdf->SetFont('freeserif', 'B', 8);
        $pdf->SetFillColor(44, 62, 80);
        $pdf->SetTextColor(255);

        // A4 landscape leaves 265 mm beside the number column for the name,
        // the profile fields and the notes column.
        $nfields = count($fieldcols);
        $namew = $nfields <= 1 ? 80 : 55;
        $notesw = $nfields <= 1 ? 105 : 95;
        $fieldw = $nfields ? max(25, (265 - $namew - $notesw) / $nfields) : 0;
        // A width given in the setting wins, so a site keeps the layout it printed before.
        $used = 0;
        foreach ($layout as $i => $col) {
            $layout[$i]['w'] = $col['width']
                ?? ($col['key'] === \local_meetinghouse_hub\class_list::NAME_COLUMN ? $namew : $fieldw);
            $used += $layout[$i]['w'];
        }
        $notesw = max(20, 265 - $used);
        $pdf->Cell(12, 6, '#', 1, 0, 'C', true);
        foreach ($layout as $col) {
            $pdf->Cell($col['w'], 6, html_entity_decode($col['heading'], ENT_QUOTES, 'UTF-8'), 1, 0, 'C', true);
        }
        $pdf->Cell($notesw, 6, get_string('notes', 'local_meetinghouse_hub'), 1, 0, 'C', true);
        $pdf->Ln();
        $pdf->SetTextColor(0);
        $pdf->SetFont('freeserif', '', 8);

        $fill = false;
        foreach ($cl->students as $s) {
            $pdf->SetFillColor($fill ? 245 : 255, $fill ? 245 : 255, $fill ? 245 : 255);
            $fill = !$fill;

            $pdf->Cell(12, 5, $s->num, 1, 0, 'C', true);
            foreach ($layout as $col) {
                if ($col['key'] === \local_meetinghouse_hub\class_list::NAME_COLUMN) {
                    $pdf->Cell($col['w'], 5, $s->name, 1, 0, 'L', true);
                    continue;
                }
                $val = $s->fields[$col['key']] ?? null;
                // Right to left script (a name in Arabic, say) reads from the right edge.
                $rtl = $val !== null && preg_match('/[\x{0590}-\x{08FF}\x{FB1D}-\x{FDFF}\x{FE70}-\x{FEFF}]/u', $val);
                $pdf->Cell($col['w'], 5, $val ?? '-', 1, 0, $rtl ? 'R' : 'L', true);
            }
            $pdf->Cell($notesw, 5, '', 1, 1, 'L', true);
        }
    }

    $prefix = $isclientversion ? 'class_list' : 'class_roster';
    $fn = $cohortname
        ? $prefix . '_' . preg_replace('/[^a-zA-Z0-9]/', '_', $cohortname) . '_' . date('Ymd') . '.pdf'
        : $prefix . '_' . $classid . '_' . date('Ymd') . '.pdf';
    $pdf->Output($fn, 'D');
    exit;
}

// HTML Output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('classlist', 'local_meetinghouse_hub'));

// Back link.
if ($cohortid) {
    $back = new moodle_url('/local/meetinghouse_hub/class_assignments.php', ['cohortid' => $cohortid]);
    echo '<p><a href="' . $back->out() . '">&larr; ' . get_string('cl_back', 'local_meetinghouse_hub') . '</a></p>';
}

if ($foreign) {
    echo $OUTPUT->notification($scope->foreign_message(), 'error');
}
if (empty($rosters)) {
    // Show cohort selector if no parameters given.
    if (empty($allcohorts) && $scope->sees_nothing()) {
        echo $OUTPUT->notification($scope->empty_message(), 'info');
    } else if (!$classid && !$cohortid) {
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
        echo html_writer::start_div('card p-3');
        echo html_writer::start_div('row g-3 align-items-end');
        echo html_writer::start_div('col-md-4');
        echo html_writer::tag('label', get_string('cohort', 'local_meetinghouse_hub'), ['class' => 'form-label fw-bold']);
        $opts = [0 => get_string('selectcohort', 'local_meetinghouse_hub')];
        foreach ($allcohorts as $c) {
            $opts[$c->id] = format_string($c->name);
        }
        echo html_writer::select($opts, 'cohortid', 0, false, ['class' => 'form-select']);
        echo html_writer::end_div();
        echo html_writer::start_div('col-md-2');
        echo html_writer::tag(
            'button',
            get_string('load', 'local_meetinghouse_hub'),
            ['type' => 'submit', 'class' => 'btn btn-primary']
        );
        echo html_writer::end_div();
        echo html_writer::end_div();
        echo html_writer::end_div();
        echo html_writer::end_tag('form');
    } else {
        echo $OUTPUT->notification(get_string('cl_none', 'local_meetinghouse_hub'), 'info');
    }
    echo $OUTPUT->footer();
    exit;
}

// PDF export buttons.
$baseparams = $classid ? ['classid' => $classid] : ['cohortid' => $cohortid];
$clientpdf = new moodle_url(
    '/local/meetinghouse_hub/class_list.php',
    array_merge($baseparams, ['download' => 'pdf', 'version' => 'client'])
);
$classpdf = new moodle_url(
    '/local/meetinghouse_hub/class_list.php',
    array_merge($baseparams, ['download' => 'pdf', 'version' => 'class'])
);
$clientview = new moodle_url('/local/meetinghouse_hub/class_list.php', array_merge($baseparams, ['version' => 'client']));
$classview = new moodle_url('/local/meetinghouse_hub/class_list.php', array_merge($baseparams, ['version' => 'class']));

echo '<div class="d-flex gap-2 mb-3 flex-wrap align-items-center">';
echo '<strong class="small">' . get_string('cl_clientversion', 'local_meetinghouse_hub')
    . get_string('labelsep', 'langconfig') . '</strong>';
echo '<a href="' . $clientview->out() . '" class="btn btn-sm' . ($isclientversion ? '' : ' btn-outline-dark') . '" '
    . ($isclientversion ? 'style="background:#2c3e50;color:#fff"' : '') . '>' . get_string('view') . '</a>';
echo '<a href="' . $clientpdf->out() . '" class="btn btn-sm" style="background:#2471a3;color:#fff">'
    . get_string('pdf', 'local_meetinghouse_hub') . '</a>';
echo '<span class="mx-2">|</span>';
echo '<strong class="small">' . get_string('cl_classversion', 'local_meetinghouse_hub')
    . get_string('labelsep', 'langconfig') . '</strong>';
echo '<a href="' . $classview->out() . '" class="btn btn-sm' . (!$isclientversion ? '' : ' btn-outline-dark') . '" '
    . (!$isclientversion ? 'style="background:#2c3e50;color:#fff"' : '') . '>' . get_string('view') . '</a>';
echo '<a href="' . $classpdf->out() . '" class="btn btn-sm" style="background:#2471a3;color:#fff">'
    . get_string('pdf', 'local_meetinghouse_hub') . '</a>';
echo '</div>';

// Render each class.
foreach ($rosters as $cl) {
    $shift = format_string($cl->shiftname);
    if ($cl->starttime && $cl->endtime) {
        $shift .= ' (' . s($cl->starttime) . '-' . s($cl->endtime) . ')';
    }
    $loc = array_filter([$cl->campusname ?? '', $cl->buildingname ?? '', $cl->roomname ?? '']);
    $room = !empty($loc) ? implode(', ', $loc) : '-';
    $dates = \local_meetinghouse_core\schedule_day::format($cl->startdate, '%Y-%m-%d');
    if ($cl->enddate) {
        $dates = get_string(
            'daterange',
            'local_meetinghouse_hub',
            (object) ['from' => $dates, 'to' => \local_meetinghouse_core\schedule_day::format($cl->enddate, '%Y-%m-%d')]
        );
    }

    echo '<div class="card mb-4">';
    echo '<div class="card-header" style="background:#2c3e50;color:#fff">';
    echo '<div class="d-flex justify-content-between align-items-center">';
    echo '<div>';
    echo '<strong>' . format_string($cl->courseshortname) . '</strong> - ' . format_string($cl->groupname);
    if ($cl->branchshort !== null && $cl->branchshort !== '') {
        echo ' <span class="badge" style="background:rgba(255,255,255,0.2);color:#fff">'
            . s($cl->branchshort) . '</span>';
    }
    echo '</div>';
    echo '<span class="badge" style="background:rgba(255,255,255,0.2);color:#fff">'
        . get_string('studentscount', 'local_meetinghouse_hub', (int) $cl->studentcount) . '</span>';
    echo '</div>';
    echo '<div class="small" style="color:rgba(255,255,255,0.7)">';
    echo $shift . ' | ' . s($room) . ' | ' . $dates;
    if (!empty($cl->teachers)) {
        echo ' | ' . get_string('cl_pdfteachers', 'local_meetinghouse_hub', s(implode(', ', $cl->teachers)));
    } else {
        echo ' | <span style="color:#e74c3c">' . get_string('cl_noteacher', 'local_meetinghouse_hub') . '</span>';
    }
    echo '</div>';
    echo '</div>';

    echo '<div class="card-body p-0">';
    echo '<table class="table table-sm table-striped mb-0">';
    echo '<thead><tr>';
    echo '<th class="text-center" style="width:40px">#</th>';
    foreach ($layout as $col) {
        echo '<th>' . $col['heading'] . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($cl->students as $s) {
        echo '<tr>';
        echo '<td class="text-center">' . (int) $s->num . '</td>';
        foreach ($layout as $col) {
            if ($col['key'] === \local_meetinghouse_hub\class_list::NAME_COLUMN) {
                echo '<td>' . s($s->name) . '</td>';
            } else {
                echo '<td dir="auto">' . s($s->fields[$col['key']] ?? '-') . '</td>';
            }
        }
        echo '</tr>';
    }

    echo '</tbody></table></div></div>';
}

echo $OUTPUT->footer();
