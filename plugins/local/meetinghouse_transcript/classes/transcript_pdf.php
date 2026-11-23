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
 * Branded transcript PDF generator.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/pdflib.php');

/**
 * Branded transcript PDF generator.
 *
 * Extends Moodle's pdf class (TCPDF wrapper) with custom header/footer
 * and structured content rendering for academic transcripts.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class transcript_pdf extends \pdf {
    /** @var string Institution name from settings. */
    private string $institution = '';

    /** @var string Header color hex. */
    private string $headercolor = '#003366';

    /** @var string Accent color hex. */
    private string $accentcolor = '#0066CC';

    /** @var string|null Path to logo file. */
    private ?string $logopath = null;

    /** @var string Footer text. */
    private string $footertext = '';

    /** @var string Verification code for current transcript. */
    private string $verifycode = '';

    /** @var array Transcript data from data_collector. */
    private array $data = [];

    /** @var array Active field keys. */
    private array $fields = [];

    /**
     * Initialize the transcript PDF with branding from admin settings.
     *
     * @param array $data Transcript data from data_collector.
     * @param array $fields Active field keys.
     * @param string $verifycode Verification code.
     */
    public function __construct(array $data, array $fields, string $verifycode) {
        parent::__construct('P', 'mm', 'A4');

        $this->data = $data;
        $this->fields = $fields;
        $this->verifycode = $verifycode;

        $this->apply_branding((int) ($data['student']->userid ?? 0));

        // Load logo.
        $this->logopath = self::get_logo_path();

        // PDF settings.
        $this->SetCreator(get_string('pluginname', 'local_meetinghouse_transcript'));
        $this->SetAuthor($this->institution);
        $this->SetTitle(get_string('transcript', 'local_meetinghouse_transcript'));
        $this->SetMargins(15, 45, 15);
        $this->SetAutoPageBreak(true, 25);
        $this->setHeaderMargin(5);
        $this->setFooterMargin(10);
    }

    /**
     * Custom header with institutional branding.
     */
    public function Header(): void { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod -- TCPDF's name.
        $rgb = self::hex_to_rgb($this->headercolor);

        // Header bar background.
        $this->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
        $this->Rect(0, 0, 210, 38, 'F');

        // Logo.
        if ($this->logopath && file_exists($this->logopath)) {
            $this->Image($this->logopath, 15, 5, 28, 0, '', '', '', true, 300, '', false, false, 0);
        }

        // Institution name.
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 16);
        $this->SetXY(50, 8);
        $this->Cell(145, 10, $this->institution, 0, 1, 'L');

        // The "Academic Transcript" subtitle.
        $this->SetFont('helvetica', '', 11);
        $this->SetXY(50, 19);
        $this->Cell(145, 8, get_string('academic_transcript', 'local_meetinghouse_transcript'), 0, 1, 'L');

        // Reset text color.
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * Custom footer with verification code and page numbers.
     */
    public function Footer(): void { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod -- TCPDF's name.
        $this->SetY(-20);

        // Thin accent line.
        $rgb = self::hex_to_rgb($this->accentcolor);
        $this->SetDrawColor($rgb[0], $rgb[1], $rgb[2]);
        $this->Line(15, $this->GetY(), 195, $this->GetY());

        $this->SetFont('helvetica', '', 7);
        $this->SetTextColor(100, 100, 100);

        // Verification code on left.
        $this->SetY(-18);
        $verifytext = get_string('verification_code', 'local_meetinghouse_transcript') . ': ' . $this->verifycode;
        $this->Cell(90, 8, $verifytext, 0, 0, 'L');

        // Footer text center.
        if ($this->footertext) {
            $this->Cell(0, 8, $this->footertext, 0, 0, 'C');
        }

        // Page number on right, counted within the student, since a class
        // set can carry several students in one file.
        $this->Cell(0, 8, get_string('page', 'local_meetinghouse_transcript') . ' ' .
            $this->getPageNumGroupAlias() . '/' . $this->getPageGroupAlias(), 0, 0, 'R');
    }

    /**
     * Render the complete transcript.
     *
     * Order: Student info -> Program info -> Placement -> Attendance &
     * Behavior (from hub course) -> Academic courses (each with grade
     * tables) -> Overall summary -> End-of-program levels -> Issue info.
     *
     * @return string PDF content as string.
     */
    public function render(): string {
        $this->add_student($this->data, $this->verifycode);
        return $this->Output('', 'S');
    }

    /**
     * Add a student's transcript to this document from a fresh page, with
     * its own page count and verification code, so a class set can print
     * as one file.
     *
     * @param array $data Transcript data from data_collector.
     * @param string $verifycode Verification code for this student.
     */
    public function add_student(array $data, string $verifycode): void {
        // A page's footer is drawn when the page closes, so the previous
        // student's last page must close before its code is replaced.
        $this->endPage();
        $this->data = $data;
        $this->verifycode = $verifycode;
        $this->apply_branding((int) ($data['student']->userid ?? 0));

        $this->startPageGroup();
        $this->AddPage();

        $this->render_student_info();
        $this->render_program_info();
        $this->render_placement_info();
        $this->render_external_exams();

        // Attendance and behavior from the hub (transcript) course.
        $this->render_hub_section();

        // Academic courses  -  each with their grade tables.
        foreach ($this->data['academic_courses'] ?? [] as $course) {
            $this->render_academic_course($course);
        }

        $this->render_overall_summary();
        $this->render_end_levels();
        $this->render_issue_info();
    }

    /**
     * The finished document, after one or more add_student() calls.
     *
     * @return string PDF content as string.
     */
    public function content(): string {
        return $this->Output('', 'S');
    }

    // Section renderers.

    /**
     * Render student identity block.
     */
    private function render_student_info(): void {
        $student = $this->data['student'] ?? null;
        if (!$student) {
            return;
        }

        $this->section_heading(get_string('student_information', 'local_meetinghouse_transcript'));

        $info = [];
        if ($this->has_field('name_en')) {
            $info[] = [get_string('name_english', 'local_meetinghouse_transcript'), $student->name_en];
        }
        if ($this->has_field('native_name') && !empty($student->native_name)) {
            $info[] = [get_string('name_native', 'local_meetinghouse_transcript'), $student->native_name];
        }
        if ($this->has_field('id_type') && !empty($student->id_type)) {
            $info[] = [get_string('id_type', 'local_meetinghouse_transcript'), $student->id_type];
        }
        if ($this->has_field('id_number') && !empty($student->id_number)) {
            $info[] = [get_string('id_number', 'local_meetinghouse_transcript'), $student->id_number];
        }

        $this->render_info_table($info);
    }

    /**
     * Render program and enrollment info.
     */
    private function render_program_info(): void {
        if (!$this->has_field('program_dates') && !$this->has_field('group_name')) {
            return;
        }

        $this->section_heading(get_string('program_information', 'local_meetinghouse_transcript'));

        $info = [];
        if ($this->has_field('group_name') && !empty($this->data['cohorts'])) {
            $names = array_map(fn($c) => $c->name, $this->data['cohorts']);
            $info[] = [get_string('cohort', 'local_meetinghouse_transcript'), implode(', ', $names)];
        }

        $dates = $this->data['program_dates'] ?? null;
        if ($this->has_field('program_dates') && $dates) {
            if ($dates->start_date) {
                $info[] = [get_string('program_start', 'local_meetinghouse_transcript'),
                    userdate($dates->start_date, get_string('strftimedate', 'langconfig'))];
            }
            if ($dates->end_date) {
                $info[] = [get_string('program_end', 'local_meetinghouse_transcript'),
                    userdate($dates->end_date, get_string('strftimedate', 'langconfig'))];
            }
        }

        if ($this->has_field('class_names') && !empty($this->data['courses'])) {
            $names = array_map(fn($c) => format_string($c->course->fullname), $this->data['courses']);
            $info[] = [get_string('courses_enrolled', 'local_meetinghouse_transcript'), implode(', ', $names)];
        }

        $this->render_info_table($info);
    }

    /**
     * Render placement test results.
     */
    private function render_placement_info(): void {
        if (!$this->has_field('placement')) {
            return;
        }

        $placements = $this->data['placement'] ?? [];
        if (empty($placements)) {
            return;
        }

        $this->section_heading(get_string('placement_results', 'local_meetinghouse_transcript'));

        foreach ($placements as $p) {
            $info = [];
            $info[] = [get_string('test_name', 'local_meetinghouse_transcript'), $p->quizname ?? '-'];
            $info[] = [get_string('date', 'local_meetinghouse_transcript'),
                userdate($p->timecreated, get_string('strftimedate', 'langconfig'))];

            if ($this->has_field('placement_cefr')) {
                $cefr = $p->cefr_computed ?? $p->cefrlevel ?? '-';
                $info[] = [get_string('cefr_level', 'local_meetinghouse_transcript'), $cefr];
            }
            if ($this->has_field('placement_gse')) {
                $gse = $p->gse_computed ?? $p->gselevel ?? '-';
                $info[] = [get_string('gse_score', 'local_meetinghouse_transcript'), $gse];
            }
            foreach (
                ['placement_ielts' => 'ielts', 'placement_toefl' => 'toefl',
                      'placement_toefl_legacy' => 'toefl_legacy'] as $field => $prop
            ) {
                if ($this->has_field($field) && !empty($p->$prop)) {
                    $info[] = [get_string($field, 'local_meetinghouse_transcript'), $p->$prop];
                }
            }
            if ($this->has_field('placement_theta')) {
                $info[] = [get_string('theta', 'local_meetinghouse_transcript'), round($p->currenttheta, 2)];
                $info[] = [get_string('standard_error', 'local_meetinghouse_transcript'), round($p->currentse, 2)];
            }

            $this->render_info_table($info);
            $this->Ln(2);
        }
    }

    /**
     * English exams taken elsewhere, grouped Before, During and After the
     * program. The rows were limited to NELT-verified results when collected.
     */
    private function render_external_exams(): void {
        // Off by default, so an empty field list does not switch it on.
        if (!in_array('extexams', $this->fields, true)) {
            return;
        }
        $rows = $this->data['external_exams'] ?? [];
        if (empty($rows)) {
            return;
        }
        $component = 'local_meetinghouse_transcript';
        $withparts = in_array('extexams_parts', $this->fields, true);
        $groups = ['before' => [], 'during' => [], 'after' => [], 'other' => []];
        foreach ($rows as $row) {
            $code = \local_meetinghouse_transcript\output\extexam_display::when($row)['code'];
            $groups[isset($groups[$code]) ? $code : 'other'][] = $row;
        }
        $this->section_heading(get_string('extexam_transcript_heading', $component));
        $headers = [get_string('extexam_col_exam', $component), get_string('extexam_col_date', $component),
            get_string('extexam_col_score', $component), get_string('extexam_col_cefr', $component)];
        if ($withparts) {
            $headers[] = get_string('extexam_col_parts', $component);
        }
        foreach ($groups as $code => $list) {
            if (!$list) {
                continue;
            }
            $this->subsection_heading(get_string($code === 'other' ? 'extexam_when_other' : 'extexam_when_' . $code, $component));
            $table = [];
            foreach ($list as $row) {
                $line = [
                    \local_meetinghouse_transcript\output\extexam_display::exam_label($row),
                    \local_meetinghouse_transcript\output\extexam_display::date($row),
                    \local_meetinghouse_transcript\output\extexam_display::score($row),
                    \local_meetinghouse_transcript\output\extexam_display::cefr_text($row, false),
                ];
                if ($withparts) {
                    $line[] = \local_meetinghouse_transcript\output\extexam_display::parts($row);
                }
                $table[] = $line;
            }
            $this->render_data_table($headers, $table);
        }
        $this->SetFont('helvetica', 'I', 8);
        $this->Cell(0, 5, get_string(
            'extexam_transcript_verified',
            $component,
            \local_meetinghouse_transcript\extexam\verification::verifier_fullname()
        ), 0, 1, 'L');
        $this->Ln(2);
    }

    /**
     * Render the hub course section (attendance + behavior, program-wide).
     */
    private function render_hub_section(): void {
        $hub = $this->data['hub'] ?? null;
        if (!$hub) {
            return;
        }

        // Attendance summary.
        if ($this->has_field('attendance') && isset($hub->attendance) && $hub->attendance->total_sessions > 0) {
            $this->check_page_break(40);
            $this->section_heading(get_string('attendance_summary', 'local_meetinghouse_transcript'));

            $att = $hub->attendance;
            $info = [
                [get_string('total_sessions', 'local_meetinghouse_transcript'), $att->total_sessions],
                [get_string('present', 'local_meetinghouse_transcript'), $att->present],
                [get_string('absent', 'local_meetinghouse_transcript'), $att->absent],
                [get_string('late', 'local_meetinghouse_transcript'), $att->late],
            ];
            if ($att->excused > 0) {
                $info[] = [get_string('excused', 'local_meetinghouse_transcript'), $att->excused];
            }
            $info[] = [get_string('attendance_rate', 'local_meetinghouse_transcript'), $att->attendance_pct . '%'];

            $this->render_info_table($info, 50);
        }

        // Behavior summary.
        if ($this->has_field('behavior') && isset($hub->behavior) && $hub->behavior->incident_count > 0) {
            $this->check_page_break(25);
            $this->section_heading(get_string('behavior_summary', 'local_meetinghouse_transcript'));

            $beh = $hub->behavior;
            $info = [
                [get_string('incidents', 'local_meetinghouse_transcript'), $beh->incident_count],
                [get_string('deduction', 'local_meetinghouse_transcript'), $beh->total_deduction . '%'],
                [get_string('behavior_score', 'local_meetinghouse_transcript'), $beh->behavior_score . '%'],
            ];

            $this->render_info_table($info, 50);

            // Detail table if requested.
            if ($this->has_field('behavior_detail') && !empty($beh->incidents)) {
                $headers = [
                    get_string('date', 'local_meetinghouse_transcript'),
                    get_string('infraction_type', 'local_meetinghouse_transcript'),
                    get_string('deduction', 'local_meetinghouse_transcript'),
                ];
                $rows = [];
                foreach ($beh->incidents as $inc) {
                    $rows[] = [
                        userdate($inc->sessdate, get_string('strftimedate', 'langconfig')),
                        $inc->typename ?? '-',
                        '-' . $inc->deduction . '%',
                    ];
                }
                $this->render_data_table($headers, $rows);
            }
        }

        // If behavior score is 100 and no incidents, show clean record.
        if ($this->has_field('behavior') && isset($hub->behavior) && $hub->behavior->incident_count === 0) {
            $this->check_page_break(15);
            $this->section_heading(get_string('behavior_summary', 'local_meetinghouse_transcript'));
            $this->render_info_table([
                [get_string('behavior_score', 'local_meetinghouse_transcript'), '100%'],
            ], 50);
        }
    }

    /**
     * Render a single academic (textbook) course section with grade tables.
     *
     * @param object $course
     */
    private function render_academic_course(object $course): void {
        if (!isset($course->grades)) {
            return;
        }

        $this->check_page_break(50);
        $coursename = format_string($course->course->fullname ?? get_string('course'));
        $this->section_heading($coursename);

        // Grade items table.
        if ($this->has_field('exams') && !empty($course->grades->items)) {
            $headers = [
                get_string('exam_name', 'local_meetinghouse_transcript'),
                get_string('score', 'local_meetinghouse_transcript'),
                get_string('max_score', 'local_meetinghouse_transcript'),
                get_string('percentage', 'local_meetinghouse_transcript'),
            ];

            $rows = [];
            foreach ($course->grades->items as $item) {
                // Skip the auto-pushed mhattendance grade item if present.
                if ($item->itemmodule === 'mhattendance') {
                    continue;
                }
                $rows[] = [
                    $item->itemname ?? get_string('pdf_unnamed_grade_item', 'local_meetinghouse_transcript', $item->itemmodule),
                    $item->finalgrade !== null ? format_float($item->finalgrade, 1) : '-',
                    format_float($item->grademax, 0),
                    $item->pct !== null ? $item->pct . '%' : '-',
                ];
            }

            if (!empty($rows)) {
                $this->render_data_table($headers, $rows);
            }
        }

        // Course total from gradebook.
        if ($this->has_field('final_grade') && $course->grades->course_total) {
            $pct = $course->grades->course_total->pct;
            if ($pct !== null) {
                $this->Ln(2);
                $rgb = self::hex_to_rgb($this->accentcolor);
                $this->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
                $this->SetTextColor(255, 255, 255);
                $this->SetFont('helvetica', 'B', 10);
                $this->Cell(90, 7, get_string('course_grade', 'local_meetinghouse_transcript'), 0, 0, 'R', true);
                $this->Cell(90, 7, format_float($pct, 1) . '%', 0, 1, 'L', true);
                $this->SetTextColor(0, 0, 0);
                $this->Ln(3);
            }
        }
    }

    /**
     * Render overall program summary with final grade calculation.
     *
     * Final program grade priority:
     *   1. Exam scheme weighted total (if user is in a released scheme).
     *   2. Average of academic course grades (legacy fallback).
     * Behavior deduction is then subtracted from whichever was chosen.
     */
    private function render_overall_summary(): void {
        $academic = $this->data['academic_courses'] ?? [];
        $hub = $this->data['hub'] ?? null;
        $examscheme = $this->data['exam_scheme_total'] ?? null;

        if (empty($academic) && !$hub && !$examscheme) {
            return;
        }

        $this->check_page_break(40);
        $this->section_heading(get_string('overall_summary', 'local_meetinghouse_transcript'));

        $info = [];

        // Attendance (from hub).
        if ($this->has_field('attendance') && $hub && isset($hub->attendance)) {
            $info[] = [get_string('overall_attendance', 'local_meetinghouse_transcript'),
                $hub->attendance->attendance_pct . '%'];
        }

        // Number of academic courses.
        if (!empty($academic)) {
            $info[] = [get_string('courses_completed', 'local_meetinghouse_transcript'), count($academic)];
        }

        // Decide which academic average to use. Prefer the exam scheme
        // weighted total if one exists and has at least one entered
        // grade. Falls through to the course-grade average otherwise.
        $usescheme = ($examscheme && $examscheme->total !== null);
        $avg = null;

        if ($usescheme) {
            $avg = round((float) $examscheme->total, 1);
            $info[] = [get_string('exam_scheme_average', 'local_meetinghouse_transcript'),
                $avg . '%'];
        } else {
            $coursegrades = [];
            foreach ($academic as $c) {
                if (isset($c->grades->course_total) && $c->grades->course_total->pct !== null) {
                    $coursegrades[] = $c->grades->course_total->pct;
                }
            }
            if (!empty($coursegrades)) {
                $avg = round(array_sum($coursegrades) / count($coursegrades), 1);
                $info[] = [get_string('average_course_grade', 'local_meetinghouse_transcript'),
                    $avg . '%'];
            }
        }

        if ($avg !== null) {
            // Apply behavior deduction for final program grade.
            $behdeduction = ($hub && isset($hub->behavior)) ? $hub->behavior->total_deduction : 0;
            $final = max(0, round($avg - $behdeduction, 1));

            if ($this->has_field('final_grade')) {
                // Prominent final grade bar.
                $this->render_info_table($info, 55);
                $this->Ln(2);

                $rgb = self::hex_to_rgb($this->headercolor);
                $this->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
                $this->SetTextColor(255, 255, 255);
                $this->SetFont('helvetica', 'B', 12);
                $this->Cell(90, 10, get_string('final_program_grade', 'local_meetinghouse_transcript'), 0, 0, 'R', true);
                $this->Cell(90, 10, $final . '%', 0, 1, 'L', true);
                $this->SetTextColor(0, 0, 0);

                if ($behdeduction > 0) {
                    $this->SetFont('helvetica', 'I', 8);
                    $this->SetTextColor(120, 120, 120);
                    $this->Cell(
                        0,
                        5,
                        get_string('grade_note', 'local_meetinghouse_transcript', [
                            'gradebook' => $avg,
                            'deduction' => $behdeduction,
                        ]),
                        0,
                        1,
                        'R'
                    );
                    $this->SetTextColor(0, 0, 0);
                }
                $this->Ln(3);
                return; // Info already rendered above.
            }
        }

        if (!empty($info)) {
            $this->render_info_table($info, 55);
        }
    }

    /**
     * Render end-of-program CEFR/GSE levels.
     */
    private function render_end_levels(): void {
        if (!$this->has_field('end_level_cefr') && !$this->has_field('end_level_gse')) {
            return;
        }

        $student = $this->data['student'];
        $current = data_collector::get_current_placement($student->userid);
        if (!$current) {
            return;
        }

        $this->check_page_break(25);
        $this->section_heading(get_string('end_of_program', 'local_meetinghouse_transcript'));

        $info = [];
        if ($this->has_field('end_level_cefr')) {
            $info[] = [get_string('cefr_level', 'local_meetinghouse_transcript'),
                $current->cefr_computed ?? $current->cefrlevel ?? '-'];
        }
        if ($this->has_field('end_level_gse')) {
            $info[] = [get_string('gse_score', 'local_meetinghouse_transcript'),
                $current->gse_computed ?? $current->gselevel ?? '-'];
        }

        $this->render_info_table($info, 55);
    }

    /**
     * Render issue info (date, verification).
     */
    private function render_issue_info(): void {
        if (!$this->has_field('issue_date') && !$this->has_field('verify_code')) {
            return;
        }

        $this->Ln(10);
        $this->SetFont('helvetica', 'I', 8);
        $this->SetTextColor(120, 120, 120);

        if ($this->has_field('issue_date')) {
            $this->Cell(
                0,
                5,
                get_string('issued_on', 'local_meetinghouse_transcript') . ': ' .
                userdate(time(), get_string('strftimedate', 'langconfig')),
                0,
                1,
                'L'
            );
        }

        if ($this->has_field('verify_code')) {
            $this->Cell(
                0,
                5,
                get_string('verification_code', 'local_meetinghouse_transcript') . ': ' . $this->verifycode,
                0,
                1,
                'L'
            );

            $verifyurl = get_config('local_meetinghouse_transcript', 'verifyurl');
            if (!$verifyurl) {
                $verifyurl = (new \moodle_url('/local/meetinghouse_transcript/verify.php'))->out(false);
            }
            $this->Cell(
                0,
                5,
                get_string('verify_at', 'local_meetinghouse_transcript') . ': ' . $verifyurl,
                0,
                1,
                'L'
            );
        }

        $this->SetTextColor(0, 0, 0);
    }

    // Rendering primitives.

    /**
     * Render a section heading.
     *
     * @param string $text
     */
    private function section_heading(string $text): void {
        $this->Ln(4);
        $rgb = self::hex_to_rgb($this->headercolor);
        $this->SetDrawColor($rgb[0], $rgb[1], $rgb[2]);
        $this->SetFont('helvetica', 'B', 12);
        $this->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $this->Cell(0, 8, $text, 'B', 1, 'L');
        $this->SetTextColor(0, 0, 0);
        $this->Ln(2);
    }

    /**
     * Render a subsection heading.
     *
     * @param string $text
     */
    private function subsection_heading(string $text): void {
        $this->SetFont('helvetica', 'B', 9);
        $this->SetTextColor(80, 80, 80);
        $this->Cell(0, 6, $text, 0, 1, 'L');
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * Render a two-column info table (label: value pairs).
     *
     * @param array $rows
     * @param int $labelwidth
     */
    private function render_info_table(array $rows, int $labelwidth = 45): void {
        $this->SetFont('helvetica', '', 9);
        foreach ($rows as [$label, $value]) {
            $this->check_page_break(8);
            $this->SetFont('helvetica', 'B', 9);
            $this->Cell($labelwidth, 6, $label . ':', 0, 0, 'R');
            $this->SetFont('helvetica', '', 9);
            $this->Cell(0, 6, '  ' . $value, 0, 1, 'L');
        }
        $this->Ln(2);
    }

    /**
     * Render a full data table with headers and rows.
     *
     * @param array $headers
     * @param array $rows
     */
    private function render_data_table(array $headers, array $rows): void {
        $widths = $this->calculate_column_widths(count($headers));

        // Header row.
        $rgb = self::hex_to_rgb($this->headercolor);
        $this->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 8);

        for ($i = 0; $i < count($headers); $i++) {
            $align = ($i === 0) ? 'L' : 'C';
            $this->Cell($widths[$i], 7, $headers[$i], 1, 0, $align, true);
        }
        $this->Ln();

        // Data rows (alternating background).
        $this->SetTextColor(0, 0, 0);
        $this->SetFont('helvetica', '', 8);
        $fill = false;

        foreach ($rows as $row) {
            $this->check_page_break(7);

            if ($fill) {
                $this->SetFillColor(245, 245, 250);
            } else {
                $this->SetFillColor(255, 255, 255);
            }

            for ($i = 0; $i < count($row); $i++) {
                $align = ($i === 0) ? 'L' : 'C';
                $this->Cell($widths[$i], 6, $row[$i], 'B', 0, $align, true);
            }
            $this->Ln();
            $fill = !$fill;
        }
        $this->Ln(3);
    }

    /**
     * Calculate even column widths based on count.
     *
     * @param int $count
     * @return array
     */
    private function calculate_column_widths(int $count): array {
        $total = 180; // A4 width minus margins.
        $first = $total * 0.35; // First column wider for names.
        $rest = ($total - $first) / max(1, $count - 1);
        $widths = [$first];
        for ($i = 1; $i < $count; $i++) {
            $widths[] = $rest;
        }
        return $widths;
    }

    /**
     * Check if we need a page break before rendering content.
     *
     * @param int $heightmm
     */
    private function check_page_break(int $heightmm): void {
        if ($this->GetY() + $heightmm > $this->getPageHeight() - $this->getBreakMargin()) {
            $this->AddPage();
        }
    }

    /**
     * Check if a field is active.
     *
     * @param string $key
     * @return bool
     */
    private function has_field(string $key): bool {
        return empty($this->fields) || in_array($key, $this->fields);
    }

    /**
     * Header, footer and colours for one student's pages.
     *
     * @param int $userid
     */
    private function apply_branding(int $userid): void {
        $branding = self::branding_for($userid);
        $this->institution = $branding->institution;
        $this->headercolor = $branding->headercolor;
        $this->accentcolor = $branding->accentcolor;
        $this->footertext = $branding->footertext;
    }

    // Static helpers.

    /**
     * The branding a student's documents carry: their school's name, colours and footer
     * when they belong to one, the site settings otherwise.
     *
     * @param int $userid
     * @return \stdClass institution, headercolor, accentcolor, footertext
     */
    public static function branding_for(int $userid): \stdClass {
        $school = $userid > 0 ? tenant_manager::get_user_school($userid) : null;
        $setting = fn(string $name) => (string) (get_config('local_meetinghouse_transcript', $name) ?: '');

        $branding = new \stdClass();
        $branding->institution = ($school->name ?? '') ?: ($setting('institution')
            ?: get_string('institution_name', 'local_meetinghouse_transcript'));
        $branding->headercolor = ($school->headercolor ?? '') ?: ($setting('headercolor') ?: '#003366');
        $branding->accentcolor = ($school->accentcolor ?? '') ?: ($setting('accentcolor') ?: '#0066CC');
        $branding->footertext = ($school->footertext ?? '') ?: $setting('footertext');
        return $branding;
    }

    /**
     * Get the stored logo file path.
     */
    public static function get_logo_path(): ?string {
        $fs = get_file_storage();
        $context = \context_system::instance();
        $files = $fs->get_area_files($context->id, 'local_meetinghouse_transcript', 'logo', 0, 'filename', false);

        if (empty($files)) {
            return null;
        }

        $file = reset($files);
        $tmppath = make_temp_directory('local_meetinghouse_transcript') . '/' . $file->get_filename();

        if (!file_exists($tmppath)) {
            $file->copy_content_to($tmppath);
        }

        return $tmppath;
    }

    /**
     * Convert hex color to RGB array.
     *
     * @param string $hex
     * @return array
     */
    public static function hex_to_rgb(string $hex): array {
        $hex = ltrim($hex, '#');
        return [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * Generate a unique verification code.
     */
    public static function generate_verify_code(): string {
        return strtoupper(bin2hex(random_bytes(6)));
    }
}
