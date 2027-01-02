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
    use output\pdf_scripts;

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

    /** @var int|null The school that issues the current transcript, as for branding_for(). */
    private ?int $schoolid = null;

    /** @var array Transcript data from data_collector. */
    private array $data = [];

    /** @var bool The layout that puts a usual transcript on one page. */
    private bool $compact = false;

    /** @var array Active field keys. */
    private array $fields = [];

    /**
     * Initialize the transcript PDF with branding from admin settings.
     *
     * @param array $data Transcript data from data_collector.
     * @param array $fields Active field keys.
     * @param string $verifycode Verification code.
     * @param int|null $schoolid The school that issues it, as for branding_for()
     */
    public function __construct(array $data, array $fields, string $verifycode, ?int $schoolid = null) {
        parent::__construct('P', 'mm', 'A4');

        $this->data = $data;
        $this->fields = $fields;
        $this->verifycode = $verifycode;
        $this->schoolid = $schoolid;

        $this->apply_branding((int) ($data['student']->userid ?? 0));

        // Load logo.
        $this->logopath = self::get_logo_path();

        // PDF settings.
        $this->SetCreator(get_string('pluginname', 'local_meetinghouse_transcript'));
        $this->SetAuthor($this->institution);
        $this->SetTitle(get_string('transcript', 'local_meetinghouse_transcript'));
        $this->compact = (bool) get_config('local_meetinghouse_transcript', 'onepage');
        $this->SetMargins(15, $this->compact ? 30 : 45, 15);
        $this->SetAutoPageBreak(true, $this->compact ? 21 : 25);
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
        $this->Rect(0, 0, 210, $this->compact ? 26 : 38, 'F');

        // Logo.
        if ($this->logopath && file_exists($this->logopath)) {
            // Not resized: TCPDF's resizing loses the transparency of a logo.
            if ($this->compact) {
                $this->Image($this->logopath, 15, 3, 30, 20, '', '', '', false, 300, '', false, false, 0, 'LM');
            } else {
                $this->Image($this->logopath, 15, 5, 28, 0, '', '', '', false, 300, '', false, false, 0);
            }
        }

        // Institution name.
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 16);
        $this->SetXY(50, $this->compact ? 4 : 8);
        $this->Cell(145, 10, $this->institution, 0, 1, 'L');

        // The "Academic Transcript" subtitle.
        $this->SetFont('helvetica', '', 11);
        $this->SetXY(50, $this->compact ? 13 : 19);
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
        $this->add_student($this->data, $this->verifycode, $this->schoolid);
        return $this->Output('', 'S');
    }

    /**
     * Add a student's transcript to this document from a fresh page, with
     * its own page count and verification code, so a class set can print
     * as one file.
     *
     * @param array $data Transcript data from data_collector.
     * @param string $verifycode Verification code for this student.
     * @param int|null $schoolid The school that issues it, as for branding_for()
     */
    public function add_student(array $data, string $verifycode, ?int $schoolid = null): void {
        // A page's footer is drawn when the page closes, so the previous
        // student's last page must close before its code is replaced.
        $this->endPage();
        $this->data = $data;
        $this->verifycode = $verifycode;
        $this->schoolid = $schoolid;
        $this->apply_branding((int) ($data['student']->userid ?? 0));

        $this->startPageGroup();
        $this->AddPage();

        $this->render_student_info();
        $this->render_program_info();
        $this->render_placement_info();
        $this->render_external_exams();

        // Attendance and behavior from the hub (transcript) course.
        if (!$this->compact) {
            $this->render_hub_section();
        }

        // Academic courses  -  each with their grade tables.
        foreach ($this->data['academic_courses'] ?? [] as $course) {
            $this->render_academic_course($course);
        }

        if ($this->compact) {
            $this->render_results();
        } else {
            $this->render_overall_summary();
            $this->render_end_levels();
        }
        $this->render_integrity();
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

        $this->render_strip($info);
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

        if ($this->compact) {
            $this->render_strip($info);
            $info = [];
        }

        if ($this->has_field('class_names') && !empty($this->data['courses'])) {
            $names = array_map(fn($c) => format_string($c->course->fullname), $this->data['courses']);
            $info[] = [get_string('courses_enrolled', 'local_meetinghouse_transcript'), implode(', ', $names)];
        }

        if ($info) {
            $this->render_info_table($info);
        }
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

        $table = [];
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
                    $info[] = [get_string($field, 'local_meetinghouse_transcript'), self::score_or_na((string) $p->$prop)];
                }
            }
            if ($this->has_field('placement_theta')) {
                $info[] = [get_string('theta', 'local_meetinghouse_transcript'), round($p->currenttheta, 2)];
                $info[] = [get_string('standard_error', 'local_meetinghouse_transcript'), round($p->currentse, 2)];
            }

            if ($this->compact) {
                $table[] = array_column($info, 1, 0);
                continue;
            }
            $this->render_info_table($info);
            $this->Ln(2);
        }
        if ($table) {
            // One line for each test. A test without some score leaves its place empty.
            $headers = array_keys(array_merge(...$table));
            $lines = array_map(fn($line) => array_map(fn($h) => (string) ($line[$h] ?? '-'), $headers), $table);
            $this->render_data_table($headers, $lines, true);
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
     * Exams of the printed total that count as zero for an academic integrity breach, each with the score
     * earned, the finding and its date. Nothing is printed when there are none, or when no grade is.
     */
    private function render_integrity(): void {
        $component = 'local_meetinghouse_transcript';
        $flags = $this->has_field('final_grade') ? ($this->data['exam_scheme_total']->integrity ?? []) : [];
        if (!$flags) {
            return;
        }
        $this->check_page_break(28);
        $this->section_heading(get_string('es_int_title', $component));
        foreach ($flags as $flag) {
            $this->check_page_break(14);
            $this->SetFont('helvetica', 'B', 9);
            $this->Cell(0, 5, format_string(trim($flag->level . ' ' . $flag->examname), true, ['escape' => false])
                . ': ' . get_string('es_int_countszero', $component), 0, 1, 'L');
            $this->SetFont('helvetica', '', 8);
            $this->Cell(0, 4, get_string('es_int_pdfline', $component, (object) [
                'score' => format_float((float) $flag->score, 2, true, true),
                'max' => format_float((float) $flag->maxscore, 2, true, true),
                'date' => userdate((int) $flag->timeflagged, get_string('strftimedate', 'langconfig')),
            ]), 0, 1, 'L');
            $this->SetFont('helvetica', 'I', 8);
            $this->MultiCell(0, 4, (string) $flag->flagnote, 0, 'L', false, 1);
            $this->Ln(1.5);
        }
    }

    /**
     * How the program ended, in one line: one figure each for attendance, grade, and level.
     */
    private function render_results(): void {
        $component = 'local_meetinghouse_transcript';
        $info = [];

        $attendance = $this->data['hub']->attendance ?? null;
        if ($this->has_field('attendance') && $attendance && $attendance->total_sessions > 0) {
            $info[] = [get_string('final_attendance', $component), format_float($attendance->attendance_pct, 1, true, true) . '%'];
        }
        $grade = $this->has_field('final_grade') ? $this->final_grade() : null;
        if ($grade !== null) {
            $info[] = [get_string('final_grade', $component), format_float($grade, 1, true, true) . '%'];
        }
        $info = array_merge($info, $this->end_levels());

        if ($info) {
            $this->check_page_break(34);
            $this->section_heading(get_string('final_results', $component));
            $this->render_strip($info, 14);
            // The final grade is then lower than the course grade above it. Say why, and no more than that.
            if ($grade !== null && ($this->data['hub']->behavior->total_deduction ?? 0) > 0) {
                $this->SetFont('helvetica', 'I', 8);
                $this->SetTextColor(95, 100, 115);
                $this->Cell(0, 4, get_string('final_grade_conduct', $component), 0, 1, 'L');
                $this->SetTextColor(0, 0, 0);
            }
        }
    }

    /**
     * The final program grade: the released exam scheme's total, or the average of the courses, less
     * the deduction for behavior. The same choice as the overall summary and the certificate.
     *
     * @return float|null Null when there is no grade
     */
    private function final_grade(): ?float {
        $scheme = $this->data['exam_scheme_total'] ?? null;
        $grade = $scheme->total ?? null;
        if ($grade === null) {
            $totals = [];
            foreach ($this->data['academic_courses'] ?? [] as $course) {
                if (isset($course->grades->course_total->pct)) {
                    $totals[] = $course->grades->course_total->pct;
                }
            }
            $grade = $totals ? array_sum($totals) / count($totals) : null;
        }
        if ($grade === null) {
            return null;
        }
        return max(0, round(round((float) $grade, 1) - ($this->data['hub']->behavior->total_deduction ?? 0), 1));
    }

    /**
     * The level at the end, and the date until which it counts.
     *
     * @return array Label and value pairs, empty without a placement result
     */
    private function end_levels(): array {
        $component = 'local_meetinghouse_transcript';
        $current = data_collector::get_current_placement((int) ($this->data['student']->userid ?? 0));
        $info = [];
        if ($current && $this->has_field('end_level_cefr')) {
            $info[] = [get_string($this->compact ? 'final_level' : 'cefr_level', $component),
                $current->cefr_computed ?? $current->cefrlevel ?? '-'];
        }
        if ($current && $this->has_field('end_level_gse')) {
            $info[] = [get_string('gse_score', $component), $current->gse_computed ?? $current->gselevel ?? '-'];
        }
        $until = $info ? self::valid_until((int) $current->timecreated) : '';
        if ($until !== '') {
            $info[] = [get_string($this->compact ? 'level_valid_until' : 'valid_until', $component), $until];
        }
        return $info;
    }

    /**
     * Render end-of-program CEFR/GSE levels.
     */
    private function render_end_levels(): void {
        $info = $this->end_levels();
        if (!$info) {
            return;
        }
        $this->check_page_break(25);
        $this->section_heading(get_string('end_of_program', 'local_meetinghouse_transcript'));
        $this->render_info_table($info, 55);
    }

    /**
     * Render issue info (date, verification).
     */
    private function render_issue_info(): void {
        if (!$this->has_field('issue_date') && !$this->has_field('verify_code')) {
            return;
        }

        $qr = $this->has_field('verify_code') && self::anyone_can_verify();
        $this->Ln($this->compact ? 3 : 10);
        if ($qr && $this->GetY() + 30 > $this->getPageHeight() - $this->getBreakMargin()) {
            $this->AddPage();
        }
        $this->SetFont('helvetica', 'I', 8);
        $this->SetTextColor(120, 120, 120);
        if ($qr) {
            $left = $this->getMargins()['left'];
            $top = $this->GetY();
            self::draw_qr($this, $this->verifycode, $left, $top, 26);
            $this->SetLeftMargin($left + 31);
            $this->SetXY($left + 31, $top + 2);
        }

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

            $this->Cell(
                0,
                5,
                get_string('verify_at', 'local_meetinghouse_transcript') . ': ' . self::verify_url()->out(false),
                0,
                1,
                'L'
            );
            if ($qr) {
                $this->Cell(0, 5, get_string('verify_scan', 'local_meetinghouse_transcript'), 0, 1, 'L');
                $this->SetLeftMargin($left);
            }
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
        $this->Ln($this->compact ? 2 : 4);
        $rgb = self::hex_to_rgb($this->headercolor);
        $this->SetDrawColor($rgb[0], $rgb[1], $rgb[2]);
        $this->SetFont('helvetica', 'B', 12);
        $this->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $this->Cell(0, $this->compact ? 6 : 8, $text, 'B', 1, 'L');
        $this->SetTextColor(0, 0, 0);
        $this->Ln($this->compact ? 1.5 : 2);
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
        if ($this->compact) {
            $this->render_info_pairs($rows);
            return;
        }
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
     * The same label and value pairs, two to a line where both fit.
     *
     * @param array $rows
     */
    private function render_info_pairs(array $rows): void {
        $half = 90;
        $label = 38;
        $column = 0;
        foreach ($rows as [$name, $value]) {
            $this->SetFont('helvetica', '', 9);
            $wide = $this->GetStringWidth((string) $value) > $half - $label - 4;
            if ($column === 1 && $wide) {
                $this->Ln(5);
                $column = 0;
            }
            if ($column === 0) {
                $this->check_page_break(6);
            }
            $this->SetFont('helvetica', 'B', 9);
            $this->Cell($label, 5, $name . ':', 0, 0, 'L', false, '', 1);
            $this->SetFont('helvetica', '', 9);
            if ($wide) {
                $this->MultiCell(0, 5, (string) $value, 0, 'L', false, 1);
                continue;
            }
            $this->Cell($half - $label, 5, (string) $value, 0, $column, 'L');
            $column = 1 - $column;
        }
        if ($column === 1) {
            $this->Ln(5);
        }
        $this->Ln(1);
    }

    /**
     * Facts in one line of cells with dividers between them; a plain list outside the one-page layout.
     *
     * @param array $rows Label and value pairs
     * @param int $size Font size of the values
     */
    private function render_strip(array $rows, int $size = 10): void {
        if (!$this->compact || !$rows) {
            $this->render_info_table($rows);
            return;
        }
        $rows = array_values($rows);
        $widths = [];
        foreach ($rows as [$label, $value]) {
            $widths[] = max(
                $this->GetStringWidth((string) $value, 'helvetica', 'B', $size),
                $this->GetStringWidth($label, 'helvetica', '', 7.5)
            ) + 5;
        }
        $spare = 180 - array_sum($widths);
        if ($spare < 0) {
            // Too much for one line, such as the names of several cohorts.
            $this->render_info_pairs($rows);
            return;
        }
        // Equal cells where everything fits in them; otherwise each has what it needs and a share of the rest.
        $equal = 180 / count($rows);
        $widths = array_map(fn($width) => max($widths) <= $equal ? $equal : $width + $spare / count($rows), $widths);
        $height = $size > 10 ? 17 : 12;
        $this->check_page_break($height + 2);
        $left = $this->GetX();
        $top = $this->GetY();
        $rgb = self::hex_to_rgb($this->headercolor);
        $this->SetDrawColor(190, 196, 212);
        $x = $left;
        foreach ($rows as $i => [$label, $value]) {
            $width = $widths[$i];
            $this->Rect($x, $top, $width, $height);
            $this->SetXY($x, $top + 1);
            $this->SetFont('helvetica', '', 7.5);
            $this->SetTextColor(95, 100, 115);
            $this->Cell($width, 4, $label, 0, 0, 'C', false, '', 1);
            $this->SetXY($x, $top + 5);
            $this->SetFont('helvetica', 'B', $size);
            $this->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
            $this->Cell($width, $height - 6, (string) $value, 0, 0, 'C', false, '', 1);
            $x += $width;
        }
        $this->SetTextColor(0, 0, 0);
        $this->SetXY($left, $top + $height);
        $this->Ln(2);
    }

    /**
     * Render a full data table with headers and rows.
     *
     * @param array $headers
     * @param array $rows
     * @param bool $even Give every column the same width
     */
    private function render_data_table(array $headers, array $rows, bool $even = false): void {
        $widths = $even ? array_fill(0, count($headers), 180 / count($headers)) : $this->calculate_column_widths(count($headers));
        // In the one-page layout, text that is too long for its cell is set narrower.
        $stretch = $this->compact ? 1 : 0;
        $lineheight = $this->compact ? 5 : 6;

        // Header row.
        $rgb = self::hex_to_rgb($this->headercolor);
        $this->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('helvetica', 'B', 8);

        for ($i = 0; $i < count($headers); $i++) {
            $align = ($i === 0 && !$even) ? 'L' : 'C';
            $this->Cell($widths[$i], $lineheight + 1, $headers[$i], 1, 0, $align, true, '', $stretch);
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
                $align = ($i === 0 && !$even) ? 'L' : 'C';
                $this->Cell($widths[$i], $lineheight, $row[$i], 'B', 0, $align, true, '', $stretch);
            }
            $this->Ln();
            $fill = !$fill;
        }
        $this->Ln($this->compact ? 1 : 3);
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
        $branding = self::branding_for($userid, $this->schoolid);
        $this->institution = $branding->institution;
        $this->headercolor = $branding->headercolor;
        $this->accentcolor = $branding->accentcolor;
        $this->footertext = $branding->footertext;
    }

    // Static helpers.

    /**
     * The branding a student's documents carry: the name, colours and footer of the school that
     * issues them, the site settings when there is none. With the setting samebranding every
     * document has the site's own, and none says which client a student came from.
     *
     * @param int $userid
     * @param int|null $schoolid The school the document is on record under, 0 for none. Null for a page that is no
     *     issued document: the school the student joined last
     * @return \stdClass institution, headercolor, accentcolor, footertext
     */
    public static function branding_for(int $userid, ?int $schoolid = null): \stdClass {
        if (get_config('local_meetinghouse_transcript', 'samebranding')) {
            return self::branding_of(null);
        }
        if ($schoolid !== null) {
            return self::branding_of($schoolid ? tenant_manager::get_tenant($schoolid) : null);
        }
        return self::branding_of($userid > 0 ? tenant_manager::get_user_school($userid) : null);
    }

    /**
     * The branding of one school: what it has set, and the site settings for the rest.
     *
     * @param \stdClass|null $school Null for the site's own
     * @return \stdClass institution, headercolor, accentcolor, footertext
     */
    public static function branding_of(?\stdClass $school): \stdClass {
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
     * A logo from the settings, as a file on the disk.
     *
     * @param string $area logo, or certlogo for the certificate, which is white paper
     * @return string|null Null when none is set
     */
    public static function get_logo_path(string $area = 'logo'): ?string {
        $fs = get_file_storage();
        $context = \context_system::instance();
        $files = $fs->get_area_files($context->id, 'local_meetinghouse_transcript', $area, 0, 'filename', false);

        if (empty($files)) {
            return $area === 'logo' ? null : self::get_logo_path();
        }

        // Named by its content, so a new logo with the old file name is not taken for the old one.
        $file = reset($files);
        $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $tmppath = make_temp_directory('local_meetinghouse_transcript') . '/' . $file->get_contenthash() . '.' . $extension;

        if (!file_exists($tmppath)) {
            $file->copy_content_to($tmppath);
        }

        return self::smaller_logo($tmppath);
    }

    /**
     * A copy of a large logo at the size that print needs, with its transparency. TCPDF embeds the whole
     * picture, and it reads a transparent one point by point.
     *
     * @param string $path
     * @return string The path of the copy, or the same path when none is needed or possible
     */
    private static function smaller_logo(string $path): string {
        $most = 600;
        $small = $path . '-' . $most . '.png';
        if (file_exists($small)) {
            return $small;
        }
        $size = @getimagesize($path);
        if (!$size || max($size[0], $size[1]) <= $most || !function_exists('imagecreatetruecolor')) {
            return $path;
        }
        $from = @imagecreatefromstring(file_get_contents($path));
        if (!$from) {
            return $path;
        }
        $scale = $most / max($size[0], $size[1]);
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $to = imagecreatetruecolor($width, $height);
        imagealphablending($to, false);
        imagesavealpha($to, true);
        imagecopyresampled($to, $from, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        // Written beside its place and then moved there, so that nobody reads half a picture.
        $draft = $small . '.' . random_string(8);
        if (imagepng($to, $draft) && @rename($draft, $small)) {
            return $small;
        }
        @unlink($draft);
        return $path;
    }

    /**
     * The date until which the result of a level test counts. It may have passed: a document that is
     * made again years later says so.
     *
     * @param int $tested When the test was taken
     * @return string Empty when the site sets no limit
     */
    public static function valid_until(int $tested): string {
        $years = (int) get_config('local_meetinghouse_transcript', 'validyears');
        if ($years < 1 || !$tested) {
            return '';
        }
        return userdate(strtotime("+{$years} years", $tested), get_string('strftimedate', 'langconfig'));
    }

    /**
     * A score in another test's terms. A level that the other test does not measure is not a poor
     * result, so a document says that the comparison does not apply.
     *
     * @param string $score
     * @return string
     */
    public static function score_or_na(string $score): string {
        foreach (['ielts_below_range', 'toefl_below_range', 'toefl_below_range_scaled'] as $below) {
            if ($score === get_string($below, 'local_meetinghouse_core')) {
                return get_string('score_na', 'local_meetinghouse_transcript');
            }
        }
        return $score;
    }

    /**
     * What a document says about itself, kept with its code: names and schools change, and a true
     * document must not look false afterwards.
     *
     * @param int $userid
     * @param string $format
     * @param array $fields Active field keys, empty for all of them
     * @param int|null $schoolid The school that issues it, as for branding_for()
     * @return array docname (empty when the document has no name on it) and docissuer
     */
    public static function issue_details(int $userid, string $format, array $fields, ?int $schoolid = null): array {
        global $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $user = \core_user::get_user($userid);
        $name = '';
        if ($user && ($format === 'certificate' || !$fields || in_array('name_en', $fields, true))) {
            $name = fullname($user);
        } else if ($user && in_array('native_name', $fields, true)) {
            $name = (string) (profile_user_record($userid, false)->native_name ?? '');
        }
        return [
            'docname' => \core_text::substr($name, 0, 255),
            'docissuer' => \core_text::substr(self::branding_for($userid, $schoolid)->institution, 0, 255),
        ];
    }

    /**
     * The page where a document is checked.
     *
     * @param string $code Verification code, empty for the page itself
     * @return \moodle_url
     */
    public static function verify_url(string $code = ''): \moodle_url {
        $url = trim((string) get_config('local_meetinghouse_transcript', 'verifyurl'));
        // The setting takes an address without https, which a phone would read from the QR code as plain text.
        if ($url !== '' && $url[0] !== '/' && !preg_match('~^https?://~i', $url)) {
            $url = 'https://' . $url;
        }
        return new \moodle_url(
            $url !== '' ? $url : '/local/meetinghouse_transcript/verify.php',
            $code !== '' ? ['code' => $code] : []
        );
    }

    /**
     * Whether somebody outside the school can check a document. A QR code that ends at a login page helps nobody.
     *
     * @return bool
     */
    public static function anyone_can_verify(): bool {
        // An address of the school's own is taken to be open; this plugin's page only is when the setting says so.
        return get_config('local_meetinghouse_transcript', 'publicverify')
            || !str_contains(self::verify_url()->get_path(), '/local/meetinghouse_transcript/verify.php');
    }

    /**
     * Draw the QR code that opens the check of one document.
     *
     * @param \pdf $pdf
     * @param string $code Verification code
     * @param float $x
     * @param float $y
     * @param float $size Width and height in mm
     */
    public static function draw_qr(\pdf $pdf, string $code, float $x, float $y, float $size): void {
        $style = ['border' => 0, 'padding' => 0, 'fgcolor' => [0, 0, 0], 'bgcolor' => false];
        $pdf->write2DBarcode(self::verify_url($code)->out(false), 'QRCODE,M', $x, $y, $size, $size, $style, 'N');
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
