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

namespace local_meetinghouse_transcript\output;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/pdflib.php');

use local_meetinghouse_transcript\tenant_manager;
use local_meetinghouse_transcript\transcript_pdf;

/**
 * Client report as a PDF: the dashboard, then one class a page.
 *
 * The same figures as the workbook, from the same data: whole numbers, the workbook's color bands, its lists and its
 * averages. Logo, colors and footer are the school's, as on its transcripts.
 *
 * A class is written in the largest type in which it fits on one page. One that is too long for the smallest goes on
 * to further pages in a usual size, each with the class and the column headings on top.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class client_report_pdf extends \pdf {
    use pdf_scripts;

    /** @var float[] Type sizes tried for a class, in points. */
    private const SIZES = [9, 8.5, 8, 7.5, 7, 6.5];

    /** @var float Type size of the dashboard, and of a class that takes more than one page. */
    private const SIZE = 8;

    /** @var float Left and right margin in mm. */
    private const MARGIN = 10;

    /** @var float Where a page begins under the school's band, in mm. */
    private const TOP = 21;

    /** @var float The foot of a page that stays free, in mm. */
    private const BOTTOM = 13;

    /** @var string Text color of headings on white, notes, and of students who are no longer active. */
    private const SLATE = '4A5468';

    /** @var string Fill of tiles and of the totals. */
    private const TINT = 'E9ECF3';

    /** @var \stdClass The dataset of client_report_data::collect(). */
    private \stdClass $data;

    /** @var bool Whether this is the report at the end of the program. */
    private bool $final;

    /** @var bool Whether English exams taken elsewhere are listed. */
    private bool $extexams;

    /** @var \stdClass Branding of the school. */
    private \stdClass $brand;

    /** @var string|null Path of the school's logo. */
    private ?string $logopath;

    /**
     * Set up the document for one report.
     *
     * @param \stdClass $data
     * @param string $type formative or summative
     * @param bool $extexams
     */
    public function __construct(\stdClass $data, string $type = 'formative', bool $extexams = false) {
        parent::__construct('L', 'mm', 'A4');
        $this->data = $data;
        $this->final = $type === 'summative';
        $this->extexams = $extexams;
        $this->brand = self::branding((array) $data->cohorts);
        $this->logopath = transcript_pdf::get_logo_path();

        $this->SetCreator(get_string('pluginname', 'local_meetinghouse_transcript'));
        $this->SetAuthor($this->brand->institution);
        $this->SetTitle(self::str('cr_client_report'));
        $this->SetMargins(self::MARGIN, self::TOP, self::MARGIN);
        $this->SetAutoPageBreak(false);
        $this->SetCellPaddings(0.8, 0.5, 0.8, 0.5);
        $this->setCellHeightRatio(1.15);
    }

    /**
     * The school's branding when the report is about one school, the site's own otherwise.
     *
     * @param array $cohorts
     * @return \stdClass
     */
    private static function branding(array $cohorts): \stdClass {
        $schools = [];
        foreach ($cohorts as $cohort) {
            $school = tenant_manager::get_cohort_tenant((int) $cohort->id);
            $schools[(int) ($school->id ?? 0)] = $school;
        }
        $same = (bool) get_config('local_meetinghouse_transcript', 'samebranding');
        return transcript_pdf::branding_of(count($schools) === 1 && !$same ? reset($schools) : null);
    }

    /**
     * Write the whole report.
     *
     * @return string PDF content
     */
    public function render(): string {
        $this->write_dashboard();
        foreach ($this->data->classes as $class) {
            $this->write_class($class);
        }
        if ($this->extexams) {
            $this->write_extexams();
        }
        return $this->Output('', 'S');
    }

    /**
     * Send the report as a download and stop.
     */
    public function generate_and_stream(): void {
        $content = $this->render();
        $filename = clean_filename(
            ($this->final ? 'final_program_report_' : 'client_report_')
            . ($this->data->client->shortname ?: $this->data->client->id)
            . '_' . date('Ymd_His', $this->data->generated) . '.pdf'
        );
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: max-age=0, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        echo $content;
        exit;
    }

    /**
     * The school's band on top of each page.
     */
    public function Header(): void { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod -- TCPDF's name.
        $width = $this->getPageWidth();
        $this->SetFillColor(...transcript_pdf::hex_to_rgb($this->brand->headercolor));
        $this->Rect(0, 0, $width, 16, 'F');
        $left = self::MARGIN;
        if ($this->logopath && file_exists($this->logopath)) {
            // Not resized: TCPDF's resizing loses the transparency of a logo.
            $this->Image($this->logopath, $left, 2, 30, 12, '', '', '', false, 300, '', false, false, 0, 'LM');
            $left += 34;
        }
        $this->SetTextColor(255, 255, 255);
        $half = ($width - self::MARGIN - $left) / 2;
        $this->SetFont('helvetica', 'B', 13);
        $this->SetXY($left, 3);
        $this->Cell($half, 10, $this->brand->institution, 0, 0, 'L', false, '', 1);
        $this->SetFont('helvetica', '', 9);
        $title = self::str('cr_client_report') . ': ' . $this->plain($this->data->client->name);
        $this->Cell($half, 10, $title, 0, 0, 'R', false, '', 1);
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * The foot of each page: when the report was made, the school's footer, and the page number.
     */
    public function Footer(): void { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod -- TCPDF's name.
        $y = $this->getPageHeight() - 10;
        $right = $this->getPageWidth() - self::MARGIN;
        $this->SetLineStyle(['width' => 0.2, 'color' => transcript_pdf::hex_to_rgb($this->brand->accentcolor)]);
        $this->Line(self::MARGIN, $y, $right, $y);
        $this->SetFont('helvetica', '', 7);
        $this->SetTextColor(100, 100, 100);
        $third = ($right - self::MARGIN) / 3;
        $this->SetXY(self::MARGIN, $y + 1);
        // The page number on the left: it stands as a longer code until the end, and would not reach a right edge.
        $page = self::str('page') . ' ' . $this->getAliasNumPage() . '/' . $this->getAliasNbPages();
        $this->Cell($third, 5, $page, 0, 0, 'L');
        $this->Cell($third, 5, $this->brand->footertext, 0, 0, 'C', false, '', 1);
        $made = self::str('generated_on') . ' ' . userdate($this->data->generated, get_string('strftimedate', 'langconfig'));
        $this->Cell($third, 5, $made, 0, 0, 'R', false, '', 1);
        $this->SetTextColor(0, 0, 0);
    }

    // The dashboard.

    /**
     * Totals, a line for each class, and the lists that somebody should look at.
     */
    private function write_dashboard(): void {
        $this->AddPage();
        $stem = trim($this->plain(client_report_xlsx::program_stem((array) $this->data->cohorts)));
        $students = 0;
        foreach ($this->data->classes as $class) {
            foreach ($class->students as $student) {
                $students += !$this->final || !self::is_inactive($student) ? 1 : 0;
            }
        }
        $subtitle = self::str($this->final ? 'crx_subtitle_summative' : 'crx_subtitle_formative', (object) [
            'classes' => count($this->data->classes), 'students' => $students,
        ]);
        if ($stem !== '') {
            $subtitle = self::str('crx_subtitle_program', (object) ['program' => $stem, 'rest' => $subtitle]);
        }
        $title = self::str($this->final ? 'crx_title_summative' : 'crx_title_formative', $this->plain($this->data->client->name));
        $this->heading($title, 15);
        $this->note($subtitle, 9);
        $this->Ln(2);
        $this->final ? $this->write_final_figures() : $this->write_figures();

        if (!$this->final) {
            $fails = [
                [self::str('crx_col_fails_total'), 24, fn($st) => (int) ($st->fail_total ?? 0)],
                [self::str('crx_col_fails_in_row'), 24, fn($st) => (int) ($st->fail_streak ?? 0)],
            ];
            $this->section(self::str('crx_at_risk_title'), self::str('crx_at_risk_desc'));
            $this->write_list(fn($st) => client_report_xlsx::is_at_risk($st), $fails);

            $this->section(self::str('crx_attendance_title'), self::str('crx_attendance_desc'));
            foreach (client_report_xlsx::absence_bands() as $band) {
                $this->keep_together(18);
                $this->SetFont('helvetica', 'B', self::SIZE);
                $this->Cell(0, 5, $band['label'], 0, 1, 'L');
                $this->write_list(fn($st) => client_report_xlsx::in_absence_band($st, $band), [
                    [self::str('crx_col_attendance'), 24, fn($st) => self::whole($st->attbeh->attendance)],
                    [self::str('crx_col_absence'), 24, fn($st) => format_float(100 - $st->attbeh->attendance, 1, true, true)],
                ]);
            }

            $this->section(self::str('crx_to_dismiss_title'), self::str('crx_to_dismiss_desc', (object) [
                'streak' => \local_meetinghouse_transcript\dismissal_engine::fail_streak_limit(),
                'total' => \local_meetinghouse_transcript\dismissal_engine::fail_total_limit(),
            ]));
            $this->write_list(fn($st) => client_report_xlsx::is_to_dismiss($st), $fails);
        }
        $this->write_moves();
        $this->write_office_notes();
    }

    /**
     * Tiles and statistics by class while the program runs.
     */
    private function write_figures(): void {
        $sum = ['active' => 0, 'redeployed' => 0, 'dismissed' => 0];
        $attendance = $behavior = 0.0;
        $high = $low = [];
        $rows = [];
        foreach ($this->data->classes as $class) {
            $a = client_report_xlsx::class_aggregate($class);
            $rows[] = [client_report_xlsx::short_class_label($class), $a['active'] + $a['redeployed'] + $a['dismissed'],
                $a['active'], $a['redeployed'], $a['dismissed'], self::whole($a['avg_att']), self::whole($a['avg_beh']),
                self::whole($a['highest']), self::whole($a['lowest'])];
            foreach ($sum as $key => $value) {
                $sum[$key] = $value + $a[$key];
            }
            $attendance += $a['avg_att'] * $a['active'];
            $behavior += $a['avg_beh'] * $a['active'];
            $high[] = $a['highest'];
            $low[] = $a['lowest'];
        }
        $all = array_sum($sum);
        $low = array_filter($low, fn($v) => $v !== null);
        $rows[] = self::total_row([self::str('crx_all_classes'), $all, $sum['active'], $sum['redeployed'], $sum['dismissed'],
            self::whole($sum['active'] ? $attendance / $sum['active'] : 0),
            self::whole($sum['active'] ? $behavior / $sum['active'] : 0),
            self::whole($high ? max($high) : null), self::whole($low ? min($low) : null)]);

        $this->tiles([
            [self::str('crx_starting_students'), $all], [self::str('crx_active_students'), $sum['active']],
            [self::str('crx_dismissed'), $sum['dismissed']], [self::str('crx_former_students'), $sum['redeployed']],
        ]);
        $this->section(self::str('crx_stats_by_class'));
        $this->table([
            self::column(self::str('crx_col_class'), 50, 'L'), self::column(self::str('students'), 20),
            self::column(self::str('crx_col_active'), 20), self::column(self::str('crx_col_former'), 20),
            self::column(self::str('crx_dismissed'), 22), self::column(self::str('avg_attendance_label'), 26),
            self::column(self::str('crx_col_avg_behavior'), 26), self::column(self::str('crx_col_highest_exam_avg'), 30),
            self::column(self::str('crx_col_lowest_exam_avg'), 30),
        ], $rows, self::SIZE);
    }

    /**
     * Tiles and statistics by class at the end of the program.
     */
    private function write_final_figures(): void {
        $sum = ['total' => 0, 'redeployed' => 0, 'dismissed' => 0, 'passed' => 0, 'failed' => 0, 'active' => 0];
        $attendance = $behavior = $finals = 0.0;
        $grades = $high = $low = $rows = [];
        $percent = fn(float $share): string => format_float(round($share * 100), 0) . '%';
        foreach ($this->data->classes as $class) {
            $a = client_report_xlsx::class_aggregate_summative($class);
            $rows[] = [client_report_xlsx::short_class_label($class), $a['total'], $a['redeployed'], $a['dismissed'],
                $a['passed'], $a['failed'], $percent($a['active'] ? $a['passed'] / $a['active'] : 0),
                self::whole($a['avg_att']), self::whole($a['avg_beh']), self::whole($a['avg_final']),
                self::whole($a['highest']), self::whole($a['lowest'])];
            foreach ($sum as $key => $value) {
                $sum[$key] = $value + $a[$key];
            }
            $attendance += $a['avg_att'] * $a['active'];
            $behavior += $a['avg_beh'] * $a['active'];
            $finals += $a['avg_final'] * $a['active'];
            $high[] = $a['highest'];
            $low[] = $a['lowest'];
            foreach ($class->students as $student) {
                if (!self::is_inactive($student) && $student->final_grade !== null) {
                    $grades[] = (float) $student->final_grade;
                }
            }
        }
        $active = $sum['active'];
        $judged = $sum['passed'] + $sum['failed'];
        $low = array_filter($low, fn($v) => $v !== null);
        $rows[] = self::total_row([self::str('crx_all_classes'), $sum['total'], $sum['redeployed'], $sum['dismissed'],
            $sum['passed'], $sum['failed'], $percent($judged ? $sum['passed'] / $judged : 0),
            self::whole($active ? $attendance / $active : 0), self::whole($active ? $behavior / $active : 0),
            self::whole($active ? $finals / $active : 0),
            self::whole($high ? max($high) : null), self::whole($low ? min($low) : null)]);

        $this->tiles([
            [self::str('crx_active_students'), $active], [self::str('crx_passed'), $sum['passed']],
            [self::str('crx_failed'), $sum['failed']],
            [self::str('crx_pass_rate'), $percent($active ? $sum['passed'] / $active : 0)],
            [self::str('crx_avg_final_grade'), self::whole($grades ? array_sum($grades) / count($grades) : 0)],
        ]);
        $this->section(self::str('crx_stats_by_class'));
        $this->table([
            self::column(self::str('crx_col_class'), 46, 'L'), self::column(self::str('students'), 18),
            self::column(self::str('crx_col_former'), 18), self::column(self::str('crx_dismissed'), 20),
            self::column(self::str('crx_passed'), 18), self::column(self::str('crx_failed'), 18),
            self::column(self::str('crx_pass_rate'), 18), self::column(self::str('avg_attendance_label'), 25),
            self::column(self::str('crx_col_avg_behavior'), 24), self::column(self::str('crx_col_avg_final'), 20),
            self::column(self::str('crx_col_highest'), 18), self::column(self::str('crx_col_lowest'), 18),
        ], $rows, self::SIZE);
    }

    /**
     * The active students of every class that a rule picks.
     *
     * @param callable $filter
     * @param array $figures Heading, width and value function of each column after the names
     */
    private function write_list(callable $filter, array $figures): void {
        $columns = [self::column(self::str('crx_col_class'), 42, 'L'), self::column(self::str('id_number'), 32, 'L'),
            self::column(self::str('name_english'), 62, 'L'), self::column(self::str('name_native'), 62, 'L')];
        foreach ($figures as [$label, $width]) {
            $columns[] = self::column($label, $width);
        }
        $rows = [];
        foreach ($this->data->classes as $class) {
            foreach ($class->students as $student) {
                if (self::is_inactive($student) || !$filter($student)) {
                    continue;
                }
                $row = [client_report_xlsx::short_class_label($class), (string) $student->national_id,
                    self::name($student), (string) $student->native_name];
                foreach ($figures as $figure) {
                    $row[] = $figure[2]($student);
                }
                $rows[] = $row;
            }
        }
        if (!$rows) {
            $this->note(self::str('crx_none'), self::SIZE);
            return;
        }
        $this->table($columns, $rows, self::SIZE);
        $this->Ln(2);
    }

    /**
     * Students who changed classes.
     */
    private function write_moves(): void {
        $this->section(self::str('crx_moved_title'));
        $deleted = self::str('crx_deleted');
        $rows = [];
        foreach ($this->data->moves ?? [] as $move) {
            $rows[] = [
                userdate((int) $move->timepromoted, '%Y-%m-%d', 99, false),
                (string) $move->national_id,
                self::name($move) ?: self::str('crx_deleted_user'),
                $this->plain(($move->sourcecourse ?? $deleted) . ' / ' . ($move->sourcegroup ?? $deleted)),
                $this->plain(($move->destcourse ?? $deleted) . ' / ' . ($move->destgroup ?? $deleted)),
            ];
        }
        if (!$rows) {
            $this->note(self::str('crx_none'), self::SIZE);
            return;
        }
        $this->table([
            self::column(self::str('date'), 24), self::column(self::str('id_number'), 32, 'L'),
            self::column(self::str('name_english'), 62, 'L'), self::column(self::str('crx_col_from'), 72, 'L'),
            self::column(self::str('crx_col_to'), 72, 'L'),
        ], $rows, self::SIZE);
    }

    /**
     * What the office wrote, when the data has it and something was written.
     */
    private function write_office_notes(): void {
        $rows = [];
        foreach ((array) ($this->data->attendancenotes ?? []) as $cohortid => $note) {
            if (trim((string) $note) !== '') {
                $program = $this->plain($this->data->cohorts[$cohortid]->name ?? '');
                $rows[] = [self::str('crx_col_attendance') . ': ' . $program, trim($note)];
            }
        }
        foreach ($this->data->classes as $class) {
            if (trim((string) ($class->officenote ?? '')) !== '') {
                $rows[] = [client_report_xlsx::short_class_label($class), trim($class->officenote)];
            }
        }
        if (!$rows) {
            return;
        }
        $this->section(self::str('crx_notes_title'));
        $columns = [self::column(self::str('crx_col_class'), 60, 'L'), self::column(self::str('crx_col_notes'), 217, 'L')];
        $columns[0]->names = true;
        $this->table($columns, $rows, self::SIZE);
    }

    // The classes.

    /**
     * One class on a page of its own.
     *
     * @param \stdClass $class
     */
    private function write_class(\stdClass $class): void {
        $this->AddPage();
        $this->class_heading($class);

        $students = self::in_order($class->students);
        $exams = 1;
        $flagged = false;
        foreach ($students as $student) {
            $exams = max($exams, count($student->examtotal->exams ?? []));
            foreach ($student->examtotal->exams ?? [] as $exam) {
                $flagged = $flagged || !empty($exam->flagged);
            }
        }
        $raters = (array) ($class->raters ?? []);

        $columns = [self::column('#', 7), self::column(self::str('id_number'), 24, 'L'),
            self::column(self::str('name_english'), 30, 'L', true), self::column(self::str('name_native'), 30, 'L', true),
            self::column(self::str('crx_col_attendance'), 18), self::column(self::str('crx_col_behavior'), 16)];
        for ($i = 1; $i <= $exams; $i++) {
            $columns[] = self::column(self::str('quizmap_examlabel', $i), 14);
        }
        $columns[] = self::column(self::str('crx_col_fails'), 12);
        if ($this->final) {
            $columns[] = self::column(self::str('final_grade'), 16);
            $columns[] = self::column(self::str('crx_col_passfail'), 19);
        }
        foreach ($raters as $name) {
            $columns[] = self::column($name, 20, 'L', true);
            $columns[] = self::column(self::str('crp_rating_note', $name), 30, 'L', true);
        }
        $columns[2]->names = true;

        $rows = [];
        foreach ($students as $i => $student) {
            $rows[] = $this->student_row($student, $i + 1, $exams, array_keys($raters));
        }
        $rows[] = $this->average_row($students, $exams, count($raters));

        $room = $this->getPageHeight() - self::BOTTOM - $this->GetY() - ($flagged ? 5 : 0);
        $choice = null;
        foreach (self::SIZES as $size) {
            $fitted = $this->fill_width($columns, $size, $rows);
            if ($this->table_height($fitted, $rows, $size) > $room) {
                continue;
            }
            // Smaller type comes before columns so narrow that the words of their headings break.
            $whole = $fitted[0]->whole;
            $choice = $whole || !$choice ? [$fitted, $size] : $choice;
            if ($whole) {
                break;
            }
        }
        [$fitted, $size] = $choice ?? [$this->fill_width($columns, self::SIZE, $rows), self::SIZE];
        $this->table($fitted, $rows, $size, fn() => $this->class_heading($class, true));
        if ($flagged) {
            $this->keep_together(5);
            $this->note('* ' . self::str('crx_flagged'), 7.5);
        }
    }

    /**
     * The name of a class and its course on top of a page.
     *
     * @param \stdClass $class
     * @param bool $again On a further page of the same class
     */
    private function class_heading(\stdClass $class, bool $again = false): void {
        $name = $this->plain(client_report_xlsx::short_class_label($class));
        $this->heading($again ? self::str('crp_continued', $name) : $name, 13);
        if (!$again && !empty($class->fullname)) {
            $this->note($this->plain($class->fullname), 9);
        }
        $this->Ln(1);
    }

    /**
     * One student's row: the workbook's columns, then each teacher's rating and note.
     *
     * @param \stdClass $student
     * @param int $number
     * @param int $exams How many exam columns there are
     * @param int[] $raters Teacher ids
     * @return array
     */
    private function student_row(\stdClass $student, int $number, int $exams, array $raters): array {
        $inactive = self::is_inactive($student);
        $name = self::name($student);
        if ($inactive) {
            $name .= '  ' . self::str(!empty($student->dismissed) ? 'crx_marker_dismissed' : 'sched_formersuffix');
        }
        $row = [$number, (string) $student->national_id, $name, (string) $student->native_name,
            self::score($student->attbeh->attendance ?? null), self::score($student->attbeh->behavior ?? null)];
        $fails = 0;
        for ($i = 0; $i < $exams; $i++) {
            $exam = $student->examtotal->exams[$i] ?? null;
            $flagged = !empty($exam->flagged);
            $percent = $flagged ? 0.0 : ($exam->percent ?? null);
            $cell = self::score($percent);
            if ($flagged) {
                // The client reads that it counts as 0, and neither what was earned nor why.
                $cell['starred'] = true;
            }
            $row[] = $cell;
            $fails += $percent !== null && round($percent) < 60 ? 1 : 0;
        }
        $row[] = ['text' => $fails] + self::band_of_fails($fails);
        if ($this->final) {
            $row[] = self::score($student->final_grade);
            $row[] = self::result($student);
        }
        foreach ($raters as $teacherid) {
            $rating = $student->ratings[$teacherid] ?? null;
            $row[] = ['text' => (string) ($rating->label ?? ''), 'fill' => $rating->color ?? null, 'color' => $rating->ink ?? null];
            $row[] = trim((string) ($rating->note ?? ''));
        }
        if ($inactive) {
            foreach ($row as $i => $cell) {
                $cell = is_array($cell) ? $cell : ['text' => $cell];
                $row[$i] = ['color' => $cell['color'] ?? self::SLATE, 'style' => 'I'] + $cell;
            }
        }
        return $row;
    }

    /**
     * The averages of the active students, worked out as the workbook's formulas do: from the whole numbers above.
     *
     * @param \stdClass[] $students
     * @param int $exams
     * @param int $raters
     * @return array
     */
    private function average_row(array $students, int $exams, int $raters): array {
        $students = array_filter($students, fn($st) => !self::is_inactive($st));
        $average = function (callable $value) use ($students): string {
            $values = array_filter(array_map($value, $students), fn($v) => $v !== null);
            $values = array_map('round', $values);
            return $values ? self::whole(array_sum($values) / count($values)) : '';
        };
        $row = ['', ['text' => self::str('crx_class_average'), 'span' => 3], '', '',
            $average(fn($st) => $st->attbeh->attendance ?? null), $average(fn($st) => $st->attbeh->behavior ?? null)];
        $percent = fn($exam) => !empty($exam->flagged) ? 0.0 : ($exam->percent ?? null);
        $fails = 0;
        for ($i = 0; $i < $exams; $i++) {
            $row[] = $average(fn($st) => $percent($st->examtotal->exams[$i] ?? null));
            foreach ($students as $student) {
                $value = $percent($student->examtotal->exams[$i] ?? null);
                $fails += $value !== null && round($value) < 60 ? 1 : 0;
            }
        }
        $row[] = $students ? $fails : '';
        if ($this->final) {
            $row[] = $average(fn($st) => $st->final_grade);
            $passed = count(array_filter($students, fn($st) => $st->passed === true));
            $judged = count(array_filter($students, fn($st) => $st->passed !== null));
            $row[] = $students ? $passed . ' / ' . $judged : '';
        }
        return self::total_row(array_merge($row, array_fill(0, $raters * 2, '')));
    }

    /**
     * English exams taken elsewhere, as on the workbook's sheet of that name.
     */
    private function write_extexams(): void {
        $users = (array) ($this->data->users ?? []);
        $byuser = $users ? \local_meetinghouse_transcript\extexam\register::rows_for_transcript(array_keys($users)) : [];
        $rows = [];
        foreach ($users as $userid => $user) {
            foreach ($byuser[$userid] ?? [] as $exam) {
                $rows[] = [
                    self::name($user),
                    (string) ($user->national_id ?? $user->idnumber ?? ''),
                    $this->plain($this->data->cohorts[$exam->cohortid]->name ?? ''),
                    extexam_display::exam_label($exam),
                    extexam_display::date_iso($exam),
                    extexam_display::score($exam),
                    extexam_display::parts($exam),
                    extexam_display::cefr_text($exam, false),
                    extexam_display::when_text($exam),
                    self::str(
                        extexam_display::state($exam) === 'both' ? 'extexam_client_verif_both' : 'extexam_client_verif_net',
                        \local_meetinghouse_transcript\extexam\verification::verifier_name()
                    ),
                ];
            }
        }
        $this->AddPage();
        $this->heading(self::str('extexam_client_sheet'), 13);
        if (!$rows) {
            $this->note(self::str('crx_none'), self::SIZE);
            return;
        }
        $this->table([
            self::column(self::str('extexam_student'), 46, 'L'), self::column(self::str('extexam_idnumber'), 24, 'L'),
            self::column(self::str('extexam_col_cohort'), 36, 'L'), self::column(self::str('extexam_col_exam'), 34, 'L'),
            self::column(self::str('extexam_col_date'), 20), self::column(self::str('extexam_col_score'), 16),
            self::column(self::str('extexam_col_parts'), 40, 'L'), self::column(self::str('extexam_col_cefr'), 16),
            self::column(self::str('extexam_col_when'), 20), self::column(self::str('extexam_col_verification'), 25, 'L'),
        ], $rows, self::SIZE);
    }

    // Values.

    /**
     * One of this plugin's strings.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'local_meetinghouse_transcript', $a);
    }

    /**
     * A name of a class, a course or a program as plain text.
     *
     * @param string $name
     * @return string
     */
    private function plain(string $name): string {
        return format_string($name, true, ['escape' => false, 'context' => \context_system::instance()]);
    }

    /**
     * A person's name as the workbook has it.
     *
     * @param \stdClass $person
     * @return string
     */
    private static function name(\stdClass $person): string {
        return trim(($person->firstname ?? '') . ' ' . ($person->lastname ?? ''));
    }

    /**
     * A whole number, empty for none.
     *
     * @param float|null $value
     * @return string
     */
    private static function whole(?float $value): string {
        return $value === null ? '' : (string) (int) round($value);
    }

    /**
     * Whether a student was dismissed or has left the class.
     *
     * @param \stdClass $student
     * @return bool
     */
    private static function is_inactive(\stdClass $student): bool {
        return !empty($student->dismissed) || !empty($student->redeployed);
    }

    /**
     * Active students first, then those who left, then the dismissed, each in the order of their names.
     *
     * @param \stdClass[] $students
     * @return \stdClass[]
     */
    private static function in_order(array $students): array {
        $students = array_values($students);
        $rank = fn($st) => !empty($st->dismissed) ? 2 : (!empty($st->redeployed) ? 1 : 0);
        usort($students, fn($a, $b) => $rank($a) <=> $rank($b)
            ?: strcasecmp($a->firstname ?? '', $b->firstname ?? '')
            ?: strcasecmp($a->lastname ?? '', $b->lastname ?? ''));
        return $students;
    }

    /**
     * A percentage in the color of its band.
     *
     * @param float|null $percent
     * @return array
     */
    private static function score(?float $percent): array {
        if ($percent === null) {
            return ['text' => ''];
        }
        $value = round($percent);
        foreach (
            [
                [96, client_report_xlsx::COLOR_GREEN_DARK, client_report_xlsx::COLOR_WHITE],
                [80, client_report_xlsx::COLOR_GREEN, client_report_xlsx::COLOR_INK],
                [70, client_report_xlsx::COLOR_YELLOW, client_report_xlsx::COLOR_INK],
                [60, client_report_xlsx::COLOR_ORANGE, client_report_xlsx::COLOR_INK],
                [0, client_report_xlsx::COLOR_RED, client_report_xlsx::COLOR_BLACK],
            ] as [$from, $fill, $color]
        ) {
            if ($value >= $from) {
                return ['text' => self::whole($percent), 'fill' => $fill, 'color' => $color];
            }
        }
        return ['text' => self::whole($percent)];
    }

    /**
     * The color of a number of failed exams.
     *
     * @param int $fails
     * @return array
     */
    private static function band_of_fails(int $fails): array {
        $fills = [1 => client_report_xlsx::COLOR_ORANGE_LITE, 2 => client_report_xlsx::COLOR_ORANGE];
        return $fails < 1 ? [] : [
            'fill' => $fills[$fails] ?? client_report_xlsx::COLOR_RED,
            'color' => $fails > 2 ? client_report_xlsx::COLOR_BLACK : client_report_xlsx::COLOR_INK,
        ];
    }

    /**
     * Passed, failed, dismissed or former.
     *
     * @param \stdClass $student
     * @return array
     */
    private static function result(\stdClass $student): array {
        if (self::is_inactive($student)) {
            return ['text' => self::str(!empty($student->dismissed) ? 'crx_dismissed' : 'crx_status_former')];
        }
        if ($student->passed === null) {
            return ['text' => ''];
        }
        return $student->passed
            ? ['text' => self::str('crx_passed'), 'color' => client_report_xlsx::COLOR_GREEN_DARK, 'style' => 'B']
            : ['text' => self::str('crx_failed'), 'color' => client_report_xlsx::COLOR_FAIL_TEXT, 'style' => 'B'];
    }

    // Drawing.

    /**
     * A column of a table.
     *
     * @param string $label
     * @param float $width In mm
     * @param string $align
     * @param bool $flexible Whether it takes a share of the room that is left
     * @return \stdClass
     */
    private static function column(string $label, float $width, string $align = 'C', bool $flexible = false): \stdClass {
        return (object) ['label' => $label, 'width' => $width, 'align' => $align, 'flexible' => $flexible, 'names' => false];
    }

    /**
     * A row in the look of a total.
     *
     * @param array $row
     * @return array
     */
    private static function total_row(array $row): array {
        return array_map(
            fn($cell) => (is_array($cell) ? $cell : ['text' => $cell]) + ['fill' => self::TINT, 'style' => 'B'],
            $row
        );
    }

    /**
     * Columns that fill the page in one size of type. Columns of figures are as wide as their headings need; the
     * flexible ones, with names and notes, share the rest. When there is too little of it, as with very many exams or
     * teachers, all columns become narrower together.
     *
     * @param \stdClass[] $columns
     * @param float $size
     * @param array $rows The rows the flexible columns are shared out for
     * @return \stdClass[] With whole: false when they had to become narrower than the words of their headings
     */
    private function fill_width(array $columns, float $size, array $rows = []): array {
        $page = $this->getPageWidth() - 2 * self::MARGIN;
        $flexible = [];
        foreach ($columns as $i => $column) {
            $column = clone $column;
            $column->width *= $column->flexible ? 1 : $size / self::SIZES[0];
            foreach (preg_split('/\s+/u', $column->label) as $word) {
                $column->width = max($column->width, $this->GetStringWidth($word, 'helvetica', 'B', $size) + 2);
            }
            $columns[$i] = $column;
            if ($column->flexible) {
                $flexible[$i] = $column->width;
            }
        }
        $spare = $page - array_sum(array_column($columns, 'width'));
        foreach ($columns as $column) {
            $column->whole = $spare >= 0;
            $column->width *= !$flexible || $spare < 0 ? $page / ($page - $spare) : 1;
        }
        if (!$flexible || $spare < 0) {
            return $columns;
        }
        foreach ($this->share_width($flexible, $spare, $size, $rows) as $i => $width) {
            $columns[$i]->width = $width;
        }
        return $columns;
    }

    /**
     * Share spare width among columns of text so that the rows together take the fewest lines.
     *
     * @param float[] $widths The least width of each column, by its number
     * @param float $spare In mm
     * @param float $size
     * @param array $rows
     * @return float[]
     */
    private function share_width(array $widths, float $spare, float $size, array $rows): array {
        $least = $widths;
        $texts = [];
        foreach ($rows as $row) {
            $texts[] = array_map(function ($i) use ($row, $size) {
                $text = (string) (is_array($row[$i]) ? $row[$i]['text'] : $row[$i]);
                return array_map(fn($line) => $this->GetStringWidth($line, 'helvetica', '', $size), explode("\n", $text));
            }, array_combine(array_keys($widths), array_keys($widths)));
        }
        // The height of a row is that of its longest cell. The small part keeps the other cells short as well. A line
        // never fills its cell, since it breaks between words.
        $lines = function (array $widths) use ($texts): float {
            $sum = 0;
            foreach ($texts as $row) {
                $most = 1;
                foreach ($row as $i => $parts) {
                    $count = 0;
                    foreach ($parts as $part) {
                        $count += $part <= $widths[$i] - 1.7 ? 1 : ceil($part * 1.25 / ($widths[$i] - 1.7));
                    }
                    $most = max($most, $count);
                    $sum += $count / 100;
                }
                $sum += $most;
            }
            return $sum;
        };
        foreach ($widths as $i => $width) {
            $widths[$i] = $width + $spare / count($widths);
        }
        $best = $lines($widths);
        // From large moves to small ones, as long as one of them helps.
        foreach ([24, 12, 6, 3, 1.5] as $step) {
            do {
                $better = false;
                foreach (array_keys($widths) as $from) {
                    foreach (array_keys($widths) as $to) {
                        if ($from === $to || $widths[$from] - $step < $least[$from]) {
                            continue;
                        }
                        $try = $widths;
                        $try[$from] -= $step;
                        $try[$to] += $step;
                        $sum = $lines($try);
                        if ($sum < $best - 0.001) {
                            [$widths, $best, $better] = [$try, $sum, true];
                        }
                    }
                }
            } while ($better);
        }
        return $widths;
    }

    /**
     * A heading in the school's color.
     *
     * @param string $text
     * @param float $size
     */
    private function heading(string $text, float $size): void {
        $this->SetFont('helvetica', 'B', $size);
        $this->SetTextColor(...transcript_pdf::hex_to_rgb($this->brand->headercolor));
        $this->Cell(0, $size * 0.5, $text, 0, 1, 'L', false, '', 1);
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * A line in small gray type.
     *
     * @param string $text
     * @param float $size
     */
    private function note(string $text, float $size): void {
        $this->SetFont('helvetica', '', $size);
        $this->SetTextColor(...transcript_pdf::hex_to_rgb(self::SLATE));
        $this->Cell(0, $size * 0.5, $text, 0, 1, 'L', false, '', 1);
        $this->SetTextColor(0, 0, 0);
    }

    /**
     * The heading of a part of the dashboard, never alone at the foot of a page.
     *
     * @param string $title
     * @param string $description
     */
    private function section(string $title, string $description = ''): void {
        $this->keep_together(32);
        $this->Ln(4);
        $this->heading($title, 11);
        if ($description !== '') {
            $this->note($description, self::SIZE);
        }
        $this->Ln(1);
    }

    /**
     * Go to a new page when less than this is left.
     *
     * @param float $height In mm
     */
    private function keep_together(float $height): void {
        if ($this->GetY() + $height > $this->getPageHeight() - self::BOTTOM) {
            $this->AddPage();
        }
    }

    /**
     * The large figures on top of the dashboard.
     *
     * @param array $tiles Label and value of each
     */
    private function tiles(array $tiles): void {
        $top = $this->GetY();
        foreach ($tiles as $i => [$label, $value]) {
            $x = self::MARGIN + $i * 56;
            $this->SetFillColor(...transcript_pdf::hex_to_rgb(self::TINT));
            $this->Rect($x, $top, 52, 17, 'F');
            $this->SetXY($x, $top + 1.5);
            $this->SetFont('helvetica', '', 8);
            $this->SetTextColor(...transcript_pdf::hex_to_rgb(self::SLATE));
            $this->Cell(52, 4, $label, 0, 0, 'C', false, '', 1);
            $this->SetXY($x, $top + 6);
            $this->SetFont('helvetica', 'B', 18);
            $this->SetTextColor(...transcript_pdf::hex_to_rgb($this->brand->headercolor));
            $this->Cell(52, 9, (string) $value, 0, 0, 'C');
        }
        $this->SetTextColor(0, 0, 0);
        $this->SetXY(self::MARGIN, $top + 17);
    }

    /**
     * The height a row needs: that of its longest cell.
     *
     * @param \stdClass[] $columns
     * @param array $row
     * @param float $size
     * @param string $style
     * @return float In mm
     */
    private function row_height(array $columns, array $row, float $size, string $style = ''): float {
        $lines = 1;
        foreach ($columns as $i => $column) {
            $cell = is_array($row[$i]) ? $row[$i] : ['text' => $row[$i]];
            $text = (string) $cell['text'];
            if ($text === '' || isset($cell['span'])) {
                continue;
            }
            $this->SetFont('helvetica', $cell['style'] ?? $style, $size);
            $font = $this->begin_script($text);
            $lines = max($lines, $this->getNumLines($text, $column->width));
            $this->end_script($font);
        }
        return $lines * $size / $this->k * $this->getCellHeightRatio() + 1;
    }

    /**
     * The height of a whole table.
     *
     * @param \stdClass[] $columns
     * @param array $rows
     * @param float $size
     * @return float In mm
     */
    private function table_height(array $columns, array $rows, float $size): float {
        $height = $this->row_height($columns, array_column($columns, 'label'), $size, 'B');
        foreach ($rows as $row) {
            $height += $this->row_height($columns, $row, $size);
        }
        return $height;
    }

    /**
     * Draw a table. On a new page its headings come again. A row goes to the next page whole, unless it is taller
     * than a page: then it is drawn in parts.
     *
     * @param \stdClass[] $columns
     * @param array $rows A cell is a text, or an array with text and any of fill, color, style, starred, span
     * @param float $size
     * @param callable|null $ontop What goes on top of a further page of a class, whose columns have their widths already
     */
    private function table(array $columns, array $rows, float $size, ?callable $ontop = null): void {
        if (!$ontop) {
            $columns = $this->fill_width($columns, $size);
        }
        $head = array_map(fn($column) => [
            'text' => $column->label, 'fill' => ltrim($this->brand->headercolor, '#'), 'color' => 'FFFFFF',
            'style' => 'B', 'align' => 'C',
        ], $columns);
        $bottom = $this->getPageHeight() - self::BOTTOM;
        $this->draw_row($columns, $head, $size);
        // A class begins on a page of its own, so there is no more room for its first row on the next one.
        $fresh = $ontop !== null;
        foreach ($rows as $row) {
            while (($height = $this->row_height($columns, $row, $size)) > $bottom - $this->GetY()) {
                if ($fresh || ($height > $bottom - self::TOP && $bottom - $this->GetY() > 30)) {
                    [$part, $row] = $this->split_row($columns, $row, $size, $bottom - $this->GetY());
                    $this->draw_row($columns, $part, $size);
                }
                $this->AddPage();
                if ($ontop) {
                    $ontop();
                }
                $this->draw_row($columns, $head, $size);
                $fresh = true;
            }
            $this->draw_row($columns, $row, $size);
            $fresh = false;
        }
    }

    /**
     * Cut a row in two, the first part as tall as the room there is. Its short cells are all in that part, and the
     * rest says again whom or what it is about.
     *
     * @param \stdClass[] $columns
     * @param array $row
     * @param float $size
     * @param float $room In mm
     * @return array[] The part and the rest, both rows
     */
    private function split_row(array $columns, array $row, float $size, float $room): array {
        $lines = max(1, (int) floor(($room - 1) / ($size / $this->k * $this->getCellHeightRatio())));
        $rest = [];
        foreach ($row as $i => $cell) {
            $cell = is_array($cell) ? $cell : ['text' => $cell];
            $over = '';
            if (!isset($cell['span']) && !isset($cell['struck'])) {
                $this->SetFont('helvetica', $cell['style'] ?? '', $size);
                [$cell['text'], $over] = $this->split_text((string) $cell['text'], $columns[$i]->width, $lines);
            }
            $row[$i] = $cell;
            $rest[$i] = $over === '' ? ['text' => $columns[$i]->names ? $cell['text'] : ''] : ['text' => $over] + $cell;
        }
        return [$row, $rest];
    }

    /**
     * Cut a text in two after the last word that still fits in so many lines, in the font that is set.
     *
     * @param string $text
     * @param float $width In mm
     * @param int $lines
     * @return string[] What fits, and the rest
     */
    private function split_text(string $text, float $width, int $lines): array {
        $fits = function (string $part) use ($width, $lines): bool {
            $font = $this->begin_script($part);
            $count = $this->getNumLines($part, $width);
            $this->end_script($font);
            return $count <= $lines;
        };
        if ($fits($text)) {
            return [$text, ''];
        }
        // Between words first; a text without a space in the first lines is cut between two letters.
        foreach (['/(?<=\s)(?=\S)/u', '/(?<=.)(?=.)/su'] as $between) {
            $parts = preg_split($between, $text);
            [$least, $most] = [0, count($parts) - 1];
            while ($least < $most) {
                $try = intdiv($least + $most + 1, 2);
                if ($fits(rtrim(implode('', array_slice($parts, 0, $try))))) {
                    $least = $try;
                } else {
                    $most = $try - 1;
                }
            }
            if ($least) {
                break;
            }
        }
        $least = max(1, $least);
        return [rtrim(implode('', array_slice($parts, 0, $least))), implode('', array_slice($parts, $least))];
    }

    /**
     * Draw one row.
     *
     * @param \stdClass[] $columns
     * @param array $row
     * @param float $size
     */
    private function draw_row(array $columns, array $row, float $size): void {
        $height = $this->row_height($columns, $row, $size);
        $top = $this->GetY();
        $x = self::MARGIN;
        $covered = 0;
        $this->SetLineStyle(['width' => 0.1, 'color' => [190, 190, 190]]);
        foreach ($columns as $i => $column) {
            $cell = is_array($row[$i]) ? $row[$i] : ['text' => $row[$i]];
            if ($covered > 0) {
                $covered--;
                continue;
            }
            $covered = ($cell['span'] ?? 1) - 1;
            $width = array_sum(array_column(array_slice($columns, $i, $covered + 1), 'width'));
            $fill = $cell['fill'] ?? null;
            $this->SetFillColor(...transcript_pdf::hex_to_rgb($fill ?: 'FFFFFF'));
            $this->SetTextColor(...transcript_pdf::hex_to_rgb($cell['color'] ?? client_report_xlsx::COLOR_INK));
            $this->Rect($x, $top, $width, $height, 'DF');
            $style = $cell['style'] ?? '';
            $text = $cell['text'] . (empty($cell['starred']) ? '' : '*');
            $align = $cell['align'] ?? $column->align;
            // A name or a note in Arabic or Hebrew begins on the right.
            $align = $align === 'L' && preg_match('/^\P{L}*[\p{Arabic}\p{Hebrew}]/u', $text) ? 'R' : $align;
            if ($text !== '') {
                $this->SetFont('helvetica', $style, $size);
                $this->MultiCell(
                    $width,
                    $height,
                    $text,
                    0,
                    $align,
                    false,
                    0,
                    $x,
                    $top,
                    true,
                    0,
                    false,
                    true,
                    $height,
                    'M'
                );
            }
            $x += $width;
        }
        $this->SetTextColor(0, 0, 0);
        $this->SetXY(self::MARGIN, $top + $height);
    }
}
