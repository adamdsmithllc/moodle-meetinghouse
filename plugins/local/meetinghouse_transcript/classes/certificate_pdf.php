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
 * Certificate of Completion PDF generator.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/pdflib.php');

/**
 * Certificate of Completion PDF generator.
 *
 * Single-page landscape document with institutional branding,
 * student name, final grade, attendance %, behavior score,
 * and CEFR/GSE levels.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class certificate_pdf extends \pdf {
    use output\pdf_scripts;

    /** @var array Student data from the data collector. */
    private array $data;
    /** @var string Verification code printed on the certificate. */
    private string $verifycode;
    /** @var string Institution name from the issuing school's branding. */
    private string $institution;
    /** @var string Header color from the issuing school's branding. */
    private string $headercolor;
    /** @var string Accent color from the issuing school's branding. */
    private string $accentcolor;
    /** @var string|null Path to the logo file, or null for none. */
    private ?string $logopath;

    /**
     * Set up a landscape certificate for one student.
     *
     * @param array $data
     * @param string $verifycode
     * @param int|null $schoolid The school that issues it, as for transcript_pdf::branding_for()
     */
    public function __construct(array $data, string $verifycode, ?int $schoolid = null) {
        parent::__construct('L', 'mm', 'A4'); // Landscape.

        $this->data = $data;
        $this->verifycode = $verifycode;
        $branding = transcript_pdf::branding_for((int) ($data['student']->userid ?? 0), $schoolid);
        $this->institution = $branding->institution;
        $this->headercolor = $branding->headercolor;
        $this->accentcolor = $branding->accentcolor;
        $this->logopath = transcript_pdf::get_logo_path('certlogo');

        $this->SetCreator(get_string('pluginname', 'local_meetinghouse_transcript'));
        $this->SetAuthor($this->institution);
        $this->SetTitle(get_string('certificate', 'local_meetinghouse_transcript'));
        $this->setPrintHeader(false);
        $this->setPrintFooter(false);
        $this->SetMargins(15, 15, 15);
        $this->SetAutoPageBreak(false);
    }

    /**
     * Render the certificate.
     *
     * @return string PDF content.
     */
    public function render(): string {
        $this->AddPage();

        $student = $this->data['student'];
        $hub = $this->data['hub'] ?? null;
        $academic = $this->data['academic_courses'] ?? [];

        $pagew = 297; // A4 landscape width.
        $pageh = 210; // A4 landscape height.
        $centerx = $pagew / 2;

        $hrgb = transcript_pdf::hex_to_rgb($this->headercolor);
        $argb = transcript_pdf::hex_to_rgb($this->accentcolor);

        // Border frame.
        $this->SetDrawColor($hrgb[0], $hrgb[1], $hrgb[2]);
        $this->SetLineWidth(1.5);
        $this->Rect(8, 8, $pagew - 16, $pageh - 16);

        // Inner decorative line.
        $this->SetLineWidth(0.3);
        $this->Rect(12, 12, $pagew - 24, $pageh - 24);

        // Logo.
        if ($this->logopath && file_exists($this->logopath)) {
            // Not resized: TCPDF's resizing loses the transparency of a logo.
            $this->Image($this->logopath, $centerx - 12, 18, 24, 0, '', '', '', false, 300, '', false, false, 0);
        }

        // Institution name.
        $this->SetTextColor($hrgb[0], $hrgb[1], $hrgb[2]);
        $this->SetFont('helvetica', 'B', 18);
        $this->SetXY(0, 45);
        $this->Cell($pagew, 10, $this->institution, 0, 1, 'C');

        // The "Certificate of Completion" title.
        $this->SetFont('helvetica', '', 12);
        $this->SetTextColor($argb[0], $argb[1], $argb[2]);
        $this->SetXY(0, 58);
        $this->Cell($pagew, 8, get_string('certificate', 'local_meetinghouse_transcript'), 0, 1, 'C');

        // Decorative line.
        $this->SetDrawColor($argb[0], $argb[1], $argb[2]);
        $this->SetLineWidth(0.5);
        $this->Line($centerx - 60, 70, $centerx + 60, 70);

        // Student name.
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('helvetica', 'B', 22);
        $this->SetXY(0, 76);
        $this->Cell($pagew, 12, $student->name_en, 0, 1, 'C');

        // Native name (if present).
        if (!empty($student->native_name)) {
            $this->SetFont('helvetica', '', 16);
            $this->SetXY(0, 90);
            $this->Cell($pagew, 10, $student->native_name, 0, 1, 'C');
        }

        // Metrics row.
        $metricsy = 108;
        $metrics = [];

        // Final grade: the same choice as the transcript, the released scheme total when there is one,
        // or the two documents disagree.
        $coursegrades = [];
        foreach ($academic as $c) {
            if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
                $coursegrades[] = $c->grades->course_total->pct;
            }
        }
        $behdeduction = ($hub && isset($hub->behavior)) ? $hub->behavior->total_deduction : 0;
        $examscheme = $this->data['exam_scheme_total'] ?? null;

        $avg = null;
        if ($examscheme && $examscheme->total !== null) {
            $avg = round((float) $examscheme->total, 1);
        } else if (!empty($coursegrades)) {
            $avg = round(array_sum($coursegrades) / count($coursegrades), 1);
        }
        if ($avg !== null) {
            $final = max(0, round($avg - $behdeduction, 1));
            $metrics[] = [get_string('final_grade', 'local_meetinghouse_transcript'), $final . '%'];
        }

        // Attendance.
        if ($hub && isset($hub->attendance) && $hub->attendance->total_sessions > 0) {
            $metrics[] = [get_string('attendance_rate', 'local_meetinghouse_transcript'),
                format_float($hub->attendance->attendance_pct, 1, true, true) . '%'];
        }

        // Behavior.
        if ($hub && isset($hub->behavior)) {
            $metrics[] = [get_string('behavior_score', 'local_meetinghouse_transcript'),
                $hub->behavior->behavior_score . '%'];
        }

        // Placement / end level.
        $initial = data_collector::get_initial_placement($student->userid);
        $current = data_collector::get_current_placement($student->userid);

        if ($initial) {
            $metrics[] = [get_string('start_level', 'local_meetinghouse_transcript'),
                $initial->cefr_computed ?? $initial->cefrlevel ?? '-'];
        }
        if ($current) {
            $metrics[] = [get_string('end_level', 'local_meetinghouse_transcript'),
                $current->cefr_computed ?? $current->cefrlevel ?? '-'];
        }

        // Render metrics in evenly spaced columns.
        if (!empty($metrics)) {
            $numcols = count($metrics);
            $colwidth = ($pagew - 60) / $numcols;
            $startx = 30;

            foreach ($metrics as $i => $m) {
                $x = $startx + ($i * $colwidth);

                // Value (large).
                $this->SetFont('helvetica', 'B', 16);
                $this->SetTextColor($hrgb[0], $hrgb[1], $hrgb[2]);
                $this->SetXY($x, $metricsy);
                $this->Cell($colwidth, 10, $m[1], 0, 0, 'C');

                // Label (small).
                $this->SetFont('helvetica', '', 8);
                $this->SetTextColor(100, 100, 100);
                $this->SetXY($x, $metricsy + 10);
                $this->Cell($colwidth, 6, $m[0], 0, 0, 'C');
            }
        }

        // Courses line.
        if (!empty($academic)) {
            $coursenames = array_map(fn($c) => format_string($c->course->shortname ?: $c->course->fullname), $academic);
            $this->SetFont('helvetica', '', 9);
            $this->SetTextColor(80, 80, 80);
            $this->SetXY(0, $metricsy + 24);
            $this->Cell($pagew, 6, get_string('courses_enrolled', 'local_meetinghouse_transcript') . ': ' .
                implode('  |  ', $coursenames), 0, 1, 'C');
        }

        // Program dates.
        $dates = $this->data['program_dates'] ?? null;
        if ($dates && ($dates->start_date || $dates->end_date)) {
            $this->SetFont('helvetica', '', 9);
            $this->SetTextColor(80, 80, 80);
            $this->SetXY(0, $metricsy + 32);
            $datestr = '';
            if ($dates->start_date) {
                $datestr .= userdate($dates->start_date, get_string('strftimedate', 'langconfig'));
            }
            if ($dates->start_date && $dates->end_date) {
                $datestr .= '   -   ';
            }
            if ($dates->end_date) {
                $datestr .= userdate($dates->end_date, get_string('strftimedate', 'langconfig'));
            }
            $this->Cell($pagew, 6, $datestr, 0, 1, 'C');
        }

        $until = $current ? transcript_pdf::valid_until((int) $current->timecreated) : '';
        if ($until !== '') {
            $this->SetFont('helvetica', '', 9);
            $this->SetTextColor(80, 80, 80);
            $this->SetXY(0, $metricsy + 40);
            $line = get_string('level_valid_until', 'local_meetinghouse_transcript') . ' ' . $until;
            $this->Cell($pagew, 6, $line, 0, 1, 'C');
        }

        // Signature line.
        $sigy = 165;
        $this->SetDrawColor(0, 0, 0);
        $this->SetLineWidth(0.3);
        $this->Line($centerx - 40, $sigy, $centerx + 40, $sigy);
        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(100, 100, 100);
        $this->SetXY($centerx - 40, $sigy + 1);
        $this->Cell(80, 5, get_string('authorized_signature', 'local_meetinghouse_transcript'), 0, 0, 'C');

        // Issue date.
        $this->SetFont('helvetica', '', 7);
        $this->SetTextColor(150, 150, 150);
        $this->SetXY(20, $pageh - 22);
        $this->Cell(100, 4, get_string('issued_on', 'local_meetinghouse_transcript') . ': ' .
            userdate(time(), get_string('strftimedaydate', 'langconfig')), 0, 0, 'L');

        // Verification code.
        $this->SetXY($pagew - 120, $pageh - 22);
        $this->Cell(100, 4, get_string('verification_code', 'local_meetinghouse_transcript') . ': ' .
            $this->verifycode, 0, 0, 'R');
        if (transcript_pdf::anyone_can_verify()) {
            transcript_pdf::draw_qr($this, $this->verifycode, $pagew - 42, $pageh - 46, 22);
        }

        return $this->Output('', 'S');
    }
}
