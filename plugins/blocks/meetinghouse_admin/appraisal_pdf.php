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
 * Faculty Performance Appraisal - PDF export for HR.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();
require_once($CFG->libdir . '/pdflib.php');

$periodid = required_param('periodid', PARAM_INT);
$teacherid = required_param('teacherid', PARAM_INT);

// Privacy: only a manager of appraisals or the teacher themselves.
if ($USER->id != $teacherid && !access::can(access::MANAGEAPPRAISALS)) {
    throw new moodle_exception('accessdenied', 'admin');
}

// A viewer held to a school reads only their school's periods and teachers,
// and on their own sheet only the periods their My appraisal tab lists.
// This runs before the reads below, so a period outside that set fails
// exactly as a missing one, whatever the reason.
if (school::is_scoped()) {
    $scopeperiod = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
    $allowed = ($USER->id == $teacherid)
        ? school::can_read_own_period($scopeperiod, (int) $USER->id)
        : school::can_read_period($scopeperiod) && school::can_see_person($teacherid);
    if (!$allowed) {
        throw new dml_missing_record_exception('block_meetinghouse_admin_appraisal_periods');
    }
}

$period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid], '*', MUST_EXIST);
$teacher = $DB->get_record('user', ['id' => $teacherid], '*', MUST_EXIST);

// Load scores.
$allscores = $DB->get_records('block_meetinghouse_admin_appraisal_scores', [
    'periodid' => $periodid,
    'teacherid' => $teacherid,
]);
$merged = \block_meetinghouse_admin\appraisal_kpis::merge($allscores);
$scoremap = $merged['scores'];
$commentmap = $merged['comments'];

// Load feedback, from every scorer.
$feedback = \block_meetinghouse_admin\appraisal_kpis::merge_feedback(
    $DB->get_records('block_meetinghouse_admin_appraisal_feedback', ['periodid' => $periodid, 'teacherid' => $teacherid])
);

// Load observations.
$observations = $DB->get_records('block_meetinghouse_admin_observations', [
    'periodid' => $periodid,
    'teacherid' => $teacherid,
], 'observation_date DESC');

$structure = \block_meetinghouse_admin\appraisal_kpis::get_structure();
$scoreoptions = \block_meetinghouse_admin\appraisal_kpis::get_score_options();
$maxscore = \block_meetinghouse_admin\appraisal_kpis::MAX_SCORE;
$calc = \block_meetinghouse_admin\appraisal_kpis::calculate($scoremap);
$datefmt = get_string('strftimedatemonthabbr', 'langconfig');

// Build PDF.
$pdf = new \pdf('P', 'mm', 'A4', true, 'UTF-8');
$pdf->setPrintHeader(false);
$pdf->setPrintFooter(true);
$pdf->SetFooterData([0, 0, 0], [0, 0, 0]);
$pdf->setFooterFont(['helvetica', '', 8]);
$pdf->SetAutoPageBreak(true, 20);
$pdf->SetMargins(15, 15, 15);
$pdf->AddPage();

// Title.
$pdf->SetFont('helvetica', 'B', 16);
$pdf->Cell(0, 10, get_string('appraisal_title', 'block_meetinghouse_admin'), 0, 1, 'C');
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 6, $period->name, 0, 1, 'C');
$pdf->Ln(4);

// Teacher info box.
$teacherprofile = $DB->get_record('block_meetinghouse_admin_teacher_profiles', ['userid' => $teacherid]);
$pdf->SetFillColor(240, 240, 240);
$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(40, 7, get_string('appraisal_pdf_teacher', 'block_meetinghouse_admin'), 0, 0, 'L', true);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 7, fullname($teacher) . ' (' . $teacher->email . ')', 0, 1, 'L', true);

if ($teacherprofile && !empty($teacherprofile->employee_id)) {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(40, 7, get_string('appraisal_pdf_employee_id', 'block_meetinghouse_admin'), 0, 0, 'L', true);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 7, $teacherprofile->employee_id, 0, 1, 'L', true);
}
if ($teacherprofile && !empty($teacherprofile->join_date)) {
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(40, 7, get_string('appraisal_pdf_join_date', 'block_meetinghouse_admin'), 0, 0, 'L', true);
    $pdf->SetFont('helvetica', '', 10);
    $pdf->Cell(0, 7, userdate($teacherprofile->join_date, $datefmt), 0, 1, 'L', true);
}

$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(40, 7, get_string('appraisal_pdf_period', 'block_meetinghouse_admin'), 0, 0, 'L', true);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 7, get_string('appraisal_date_range', 'block_meetinghouse_admin', [
    'from' => userdate($period->period_start, $datefmt), 'to' => userdate($period->period_end, $datefmt),
]), 0, 1, 'L', true);

$pdf->SetFont('helvetica', 'B', 10);
$pdf->Cell(40, 7, get_string('appraisal_pdf_generated', 'block_meetinghouse_admin'), 0, 0, 'L', true);
$pdf->SetFont('helvetica', '', 10);
$pdf->Cell(0, 7, userdate(time(), $datefmt), 0, 1, 'L', true);

// Overall score.
$pct = $calc['pct'];
$pdf->Ln(4);
$pdf->SetFont('helvetica', 'B', 14);
if ($pct >= 80) {
    $pdf->SetTextColor(34, 139, 34);
} else if ($pct >= 60) {
    $pdf->SetTextColor(200, 150, 0);
} else {
    $pdf->SetTextColor(200, 0, 0);
}
$pdf->Cell(0, 10, get_string(
    'appraisal_pdf_overall',
    'block_meetinghouse_admin',
    ['final' => $calc['final'], 'max' => $maxscore, 'pct' => $calc['pct']]
), 0, 1, 'C');
$pdf->SetTextColor(0, 0, 0);
$pdf->Ln(2);

// KPI detail tables.
foreach ($structure as $objid => $obj) {
    $objscore = $calc['objectives'][$objid] ?? 0;

    // Check if we need a new page (at least 30mm needed).
    if ($pdf->GetY() > 240) {
        $pdf->AddPage();
    }

    // Objective header.
    $pdf->SetFillColor(0, 51, 102);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 10);
    $pdf->Cell(0, 8, get_string('appraisal_pdf_objective_header', 'block_meetinghouse_admin', [
        'label' => $obj['label'], 'weight' => $obj['weight'], 'score' => $objscore, 'max' => $maxscore,
    ]), 1, 1, 'L', true);
    $pdf->SetTextColor(0, 0, 0);

    // Table header.
    $pdf->SetFillColor(220, 220, 220);
    $pdf->SetFont('helvetica', 'B', 8);
    $pdf->Cell(65, 6, get_string('appraisal_pdf_col_kpi', 'block_meetinghouse_admin'), 1, 0, 'L', true);
    $pdf->Cell(15, 6, get_string('appraisal_pdf_col_weight_short', 'block_meetinghouse_admin'), 1, 0, 'C', true);
    $pdf->Cell(15, 6, get_string('appraisal_pdf_col_score', 'block_meetinghouse_admin'), 1, 0, 'C', true);
    $pdf->Cell(0, 6, get_string('appraisal_pdf_col_comment', 'block_meetinghouse_admin'), 1, 1, 'L', true);

    // KPI rows.
    $pdf->SetFont('helvetica', '', 8);
    foreach ($obj['kpis'] as $kpiid => $kpi) {
        $key = $objid . '_' . $kpiid;
        $s = $scoremap[$key] ?? 0;
        $display = \block_meetinghouse_admin\appraisal_kpis::to_display($s);
        $c = $commentmap[$key] ?? '';

        $pdf->Cell(65, 6, $kpi['label'], 1, 0, 'L');
        $pdf->Cell(15, 6, $kpi['weight'], 1, 0, 'C');
        $pdf->Cell(15, 6, $s ? number_format($display, 1) : '-', 1, 0, 'C');
        $ctext = mb_strlen($c) > 55 ? mb_substr($c, 0, 52) . '...' : $c;
        $pdf->Cell(0, 6, $ctext, 1, 1, 'L');
    }

    $pdf->Ln(3);
}

// Objective summary table.
if ($pdf->GetY() > 230) {
    $pdf->AddPage();
}
$pdf->SetFont('helvetica', 'B', 11);
$pdf->Cell(0, 8, get_string('appraisal_pdf_summary_heading', 'block_meetinghouse_admin'), 0, 1, 'L');

$pdf->SetFillColor(220, 220, 220);
$pdf->SetFont('helvetica', 'B', 9);
$pdf->Cell(80, 7, get_string('appraisal_pdf_col_objective', 'block_meetinghouse_admin'), 1, 0, 'L', true);
$pdf->Cell(25, 7, get_string('appraisal_pdf_col_weight', 'block_meetinghouse_admin'), 1, 0, 'C', true);
$pdf->Cell(25, 7, get_string('appraisal_pdf_col_score', 'block_meetinghouse_admin'), 1, 0, 'C', true);
$pdf->Cell(0, 7, get_string('appraisal_pdf_col_weighted', 'block_meetinghouse_admin'), 1, 1, 'C', true);

$pdf->SetFont('helvetica', '', 9);
foreach ($structure as $objid => $obj) {
    $objscore = $calc['objectives'][$objid] ?? 0;
    $weighted = round(($obj['weight'] / 100.0) * $objscore, 2);
    $pdf->Cell(80, 7, $obj['label'], 1, 0, 'L');
    $pdf->Cell(25, 7, $obj['weight'] . '%', 1, 0, 'C');
    $pdf->Cell(25, 7, $objscore . '/' . $maxscore, 1, 0, 'C');
    $pdf->Cell(0, 7, $weighted, 1, 1, 'C');
}
// Total row.
$pdf->SetFont('helvetica', 'B', 9);
$pdf->SetFillColor(240, 240, 240);
$pdf->Cell(80, 7, core_text::strtoupper(get_string('total')), 1, 0, 'R', true);
$pdf->Cell(25, 7, '100%', 1, 0, 'C', true);
$pdf->Cell(25, 7, $calc['final'] . '/' . $maxscore, 1, 0, 'C', true);
$pdf->Cell(0, 7, $calc['pct'] . '%', 1, 1, 'C', true);
$pdf->Ln(4);

// Additional Feedback.
if (!empty($feedback->additional_feedback)) {
    if ($pdf->GetY() > 230) {
        $pdf->AddPage();
    }
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 8, get_string('appraisal_additional_feedback', 'block_meetinghouse_admin'), 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->MultiCell(0, 5, $feedback->additional_feedback, 1, 'L');
    $pdf->Ln(3);
}

// Training Recommendations.
if (!empty($feedback->training_recommendations)) {
    if ($pdf->GetY() > 230) {
        $pdf->AddPage();
    }
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 8, get_string('appraisal_training_recommendations', 'block_meetinghouse_admin'), 0, 1, 'L');
    $pdf->SetFont('helvetica', '', 9);
    $pdf->MultiCell(0, 5, $feedback->training_recommendations, 1, 'L');
    $pdf->Ln(3);
}

// Observations.
if (!empty($observations)) {
    if ($pdf->GetY() > 200) {
        $pdf->AddPage();
    }
    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 8, get_string('appraisal_pdf_observations', 'block_meetinghouse_admin', count($observations)), 0, 1, 'L');

    foreach ($observations as $obs) {
        if ($pdf->GetY() > 220) {
            $pdf->AddPage();
        }
        $observer = $DB->get_record('user', ['id' => $obs->observerid]);

        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->SetFillColor(240, 240, 240);
        $header = userdate($obs->observation_date, $datefmt);
        if (!empty($obs->observation_time)) {
            $header .= ' ' . $obs->observation_time;
        }
        if (!empty($obs->group_name)) {
            $header .= ' | ' . get_string('obs_group_label', 'block_meetinghouse_admin', $obs->group_name);
        }
        if (!empty($obs->book)) {
            $header .= ' | ' . $obs->book;
            if (!empty($obs->unit)) {
                $header .= ' ' . $obs->unit;
            }
        }
        $header .= ' | ' . get_string('obs_rating_outof', 'block_meetinghouse_admin', $obs->overall_rating ?: '-');
        $pdf->Cell(0, 7, $header, 1, 1, 'L', true);

        $pdf->SetFont('helvetica', '', 8);
        $pdf->Cell(30, 5, get_string('obs_observer_label', 'block_meetinghouse_admin'), 0, 0);
        $pdf->Cell(0, 5, $observer ? fullname($observer) : get_string('obs_observer_unknown', 'block_meetinghouse_admin'), 0, 1);

        // Render structured checklist if available.
        $obsdata = !empty($obs->observation_data) ? json_decode($obs->observation_data, true) : [];
        if (!empty($obsdata)) {
            $clstruct = \block_meetinghouse_admin\observation_checklist::get_structure();
            $notesecs = \block_meetinghouse_admin\observation_checklist::get_note_sections();

            foreach ($clstruct as $secid => $sec) {
                $hasentries = false;
                foreach ($sec['items'] as $itemid => $item) {
                    $key = $secid . '_' . $itemid;
                    $d = $obsdata[$key] ?? [];
                    if (!empty($d['answer']) || !empty($d['comment'])) {
                        $hasentries = true;
                        break;
                    }
                }
                if (!$hasentries) {
                    continue;
                }

                if ($pdf->GetY() > 250) {
                    $pdf->AddPage();
                }
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell(0, 5, $sec['label'], 0, 1);
                $pdf->SetFont('helvetica', '', 7);

                foreach ($sec['items'] as $itemid => $item) {
                    $key = $secid . '_' . $itemid;
                    $d = $obsdata[$key] ?? [];
                    if (empty($d['answer']) && empty($d['comment'])) {
                        continue;
                    }

                    $line = '  ' . $item['label'];
                    if (!empty($d['answer'])) {
                        $line .= ' [' . core_text::strtoupper(
                            \block_meetinghouse_admin\observation_checklist::answer_label($d['answer'])
                        ) . ']';
                    }
                    if (!empty($d['comment'])) {
                        $line .= ' -- ' . $d['comment'];
                    }
                    $pdf->MultiCell(0, 4, $line, 0, 'L');
                }
            }

            // Note sections.
            foreach ($notesecs as $nkey => $nlabel) {
                $nval = $obsdata[$nkey] ?? '';
                if (empty($nval)) {
                    continue;
                }
                if ($pdf->GetY() > 250) {
                    $pdf->AddPage();
                }
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell(0, 5, get_string('obs_label_colon', 'block_meetinghouse_admin', $nlabel), 0, 1);
                $pdf->SetFont('helvetica', '', 7);
                $pdf->MultiCell(0, 4, $nval, 0, 'L');
            }
        } else {
            // Legacy: render old freeform fields.
            if (!empty($obs->strengths)) {
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell(0, 5, get_string('obs_notes_label', 'block_meetinghouse_admin'), 0, 1);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->MultiCell(0, 4, $obs->strengths, 0, 'L');
            }
            if (!empty($obs->notes)) {
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell(
                    0,
                    5,
                    get_string(
                        'obs_label_colon',
                        'block_meetinghouse_admin',
                        get_string('obs_note_overall_notes', 'block_meetinghouse_admin')
                    ),
                    0,
                    1
                );
                $pdf->SetFont('helvetica', '', 8);
                $pdf->MultiCell(0, 4, $obs->notes, 0, 'L');
            }
        }
        $pdf->Ln(3);
    }
}

// Signature lines.
if ($pdf->GetY() > 220) {
    $pdf->AddPage();
}
$pdf->Ln(10);
$pdf->SetFont('helvetica', '', 9);
$pdf->Cell(80, 6, '________________________________', 0, 0, 'C');
$pdf->Cell(10, 6, '', 0, 0);
$pdf->Cell(80, 6, '________________________________', 0, 1, 'C');
$pdf->Cell(80, 6, get_string('appraisal_pdf_sig_director', 'block_meetinghouse_admin'), 0, 0, 'C');
$pdf->Cell(10, 6, '', 0, 0);
$pdf->Cell(80, 6, get_string('appraisal_pdf_sig_teacher', 'block_meetinghouse_admin'), 0, 1, 'C');
$pdf->Ln(5);
$pdf->Cell(80, 6, get_string('appraisal_pdf_sig_date', 'block_meetinghouse_admin'), 0, 0, 'C');
$pdf->Cell(10, 6, '', 0, 0);
$pdf->Cell(80, 6, get_string('appraisal_pdf_sig_date', 'block_meetinghouse_admin'), 0, 1, 'C');

// Output.
$filename = 'Appraisal_' . clean_filename(fullname($teacher)) . '_'
    . userdate($period->period_start, '%Y%m') . '.pdf';
$pdf->Output($filename, 'D');
