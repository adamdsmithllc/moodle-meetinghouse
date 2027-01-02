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
 * Client report Excel renderer.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\output;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/excellib.class.php'); // Bootstraps PhpSpreadsheet autoload.

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Client report Excel renderer. One sheet: Dashboard. Then one sheet per class.
 *
 * Titles, table headers and panels use the NELT brand tokens. Scores carry
 * semantic grade band fills:
 *   Exam, attendance and behavior percentages
 *     96-100  dark green, white text: outstanding; on exams, a candidate
 *             to move up a level
 *     80-95   green: strong
 *     70-79   yellow: satisfactory
 *     60-69   orange: passing but at risk
 *     0-59    red: below the 60 pass mark
 *   Fails (exams under 60)  1 light orange / 2 orange / 3 or more red
 * Each band rule sets its own text color, one that reads at 4.5:1 or
 * better on its fill. Dismissed and re-deployed rows are set in italic
 * Slate, 7.6:1 on white, and their banded cells take the band's text color.
 */
class client_report_xlsx {
    // NELT brand tokens.
    /** Atlantic Navy: titles, header fills. */
    const COLOR_NAVY        = '061C71';
    /** Sail Blue: section headings. */
    const COLOR_SAIL        = '2A3F8F';
    /** Heritage Bronze: accent. */
    const COLOR_BRONZE      = 'A36C63';
    /** Brass: accent. */
    const COLOR_BRASS       = 'C89B71';
    /** Sea Mist: metric tiles. */
    const COLOR_SEA_MIST    = 'DDE3F0';
    /** Parchment: total and average rows. */
    const COLOR_PARCHMENT   = 'F5EFE2';
    /** Bone: text on navy header fills. */
    const COLOR_BONE        = 'FAF7F1';
    /** Slate: subtitles, labels, notes. */
    const COLOR_SLATE       = '4A5468';
    /** Ink: body text. */
    const COLOR_INK         = '1A1F2E';

    // Grade band fills and their text colors.
    /** Fill of the 80 to 95 band. */
    const COLOR_GREEN       = 'B6D7A8';
    /** Fill of the 96 to 100 band. */
    const COLOR_GREEN_DARK  = '1B5E20';
    /** Fill of the 70 to 79 band. */
    const COLOR_YELLOW      = 'FFFF00';
    /** Fill of the 60 to 69 band and of two fails. */
    const COLOR_ORANGE      = 'FF9900';
    /** Fill of one fail. */
    const COLOR_ORANGE_LITE = 'FCE8B2';
    /** Fill of the 0 to 59 band and of three or more fails. */
    const COLOR_RED         = 'FF0000';
    /** Light red fill. */
    const COLOR_RED_LITE    = 'F4C7C3';
    /** Gray-red fill. */
    const COLOR_GREY_RED    = 'E06666';
    /** Mid gray fill. */
    const COLOR_GREY_MED    = 'BDBDBD';
    // Ink reads at only 4.1:1 on the red band; black reaches 5.3:1.
    /** Text on the red band. */
    const COLOR_BLACK       = '000000';
    /** Text on the 96 to 100 band and on header fills. */
    const COLOR_WHITE       = 'FFFFFF';
    // Failed text on white, 7.3:1.
    /** Text of a failed score on white. */
    const COLOR_FAIL_TEXT   = 'B00020';

    /** @var \stdClass */
    protected $data;
    /** @var Spreadsheet */
    protected $book;
    /** @var string  'formative' | 'summative' */
    protected $type;
    /** @var bool Whether to add the "English exams" sheet. */
    protected $extexams;

    /**
     * One of this plugin's strings, for sheet text.
     *
     * @param string $key
     * @param string|object|array|int|null $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'local_meetinghouse_transcript', $a);
    }

    /**
     * The four columns every student list opens with: class, ID number and the two names.
     *
     * @return string[]
     */
    private static function student_headers(): array {
        return [self::str('crx_col_class'), self::str('id_number'), self::str('name_english'),
            self::str('name_native')];
    }

    /**
     * Set up the workbook for one report.
     *
     * @param \stdClass $data
     * @param string $type
     * @param bool $extexams
     */
    public function __construct(\stdClass $data, string $type = 'formative', bool $extexams = false) {
        $this->data = $data;
        $this->extexams = $extexams;
        $this->type = in_array($type, ['formative', 'summative'], true)
            ? $type : 'formative';
        $this->book = new Spreadsheet();
        $this->book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11)
            ->getColor()->setRGB(self::COLOR_INK);
    }

    /**
     * Build every sheet and send the workbook to the browser.
     */
    public function generate_and_stream(): void {
        $this->build_dashboard_sheet();
        foreach ($this->data->classes as $course) {
            $this->build_class_sheet($course);
        }
        if ($this->extexams && class_exists('\\local_meetinghouse_transcript\\extexam\\register')) {
            $this->build_extexam_sheet();
        }
        $this->book->setActiveSheetIndex(0);

        $filename = clean_filename(
            ($this->type === 'summative' ? 'final_program_report_' : 'client_report_')
            . ($this->data->client->shortname ?: $this->data->client->id)
            . '_' . date('Ymd_His', $this->data->generated) . '.xlsx'
        );

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0, no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');

        $writer = new Xlsx($this->book);
        $writer->save('php://output');
        exit;
    }

    // Dashboard.

    /**
     * Build the dashboard sheet for the report type.
     */
    protected function build_dashboard_sheet(): void {
        if ($this->type === 'summative') {
            $this->build_summative_dashboard();
        } else {
            $this->build_formative_dashboard();
        }
    }

    /**
     * Build the formative dashboard sheet.
     */
    protected function build_formative_dashboard(): void {
        $ws = $this->book->getActiveSheet();
        $ws->setTitle($this->sanitize_sheet_title(self::str('crx_sheet_dashboard')));

        $client = $this->data->client;
        $stats  = $this->data->stats;
        $classes = $this->data->classes;

        // Program identifier from cohort names if all share a stem.
        $progname = $this->program_stem((array) $this->data->cohorts);

        // Title.
        $ws->setCellValue('B2', self::str('crx_title_formative', $client->name));
        $ws->mergeCells('B2:L2');
        $ws->getStyle('B2')->getFont()->setBold(true)->setSize(18)
            ->getColor()->setRGB(self::COLOR_NAVY);

        // Subtitle: scope summary.
        $totalrows = 0;
        foreach ($classes as $course) {
            $totalrows += count($course->students);
        }
        $subtitle = self::str(
            'crx_subtitle_formative',
            (object) ['classes' => count($classes), 'students' => $totalrows]
        );
        if ($progname) {
            $subtitle = self::str('crx_subtitle_program', (object) ['program' => $progname, 'rest' => $subtitle]);
        }
        $ws->setCellValue('B3', $subtitle);
        $ws->mergeCells('B3:L3');
        $ws->getStyle('B3')->getFont()->setItalic(true)->setSize(11)
            ->getColor()->setRGB(self::COLOR_SLATE);

        // Top metrics row: Starting | Active | Dismissed | Former.
        $totalstarting   = 0;
        $totalactive     = 0;
        $totaldismissed  = 0;
        $totalredeployed = 0;
        foreach ($classes as $course) {
            foreach ($course->students as $st) {
                $totalstarting++;
                if (!empty($st->dismissed)) {
                    $totaldismissed++;
                } else if (!empty($st->redeployed)) {
                    $totalredeployed++;
                } else {
                    $totalactive++;
                }
            }
        }

        $labels = [self::str('crx_starting_students'), self::str('crx_active_students'),
            self::str('crx_dismissed'), self::str('crx_former_students')];
        $values = [$totalstarting, $totalactive, $totaldismissed, $totalredeployed];

        $col = 'B';
        foreach ($labels as $i => $label) {
            $ws->setCellValue($col . '5', $label);
            $ws->getStyle($col . '5')->getFont()->setBold(true)->setSize(10)
                ->getColor()->setRGB(self::COLOR_SLATE);
            $ws->getStyle($col . '5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $ws->setCellValue($col . '6', $values[$i]);
            $cell = $ws->getStyle($col . '6');
            $cell->getFont()->setBold(true)->setSize(20)->getColor()->setRGB(self::COLOR_NAVY);
            $cell->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $cell->getFill()->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::COLOR_SEA_MIST);
            $col = chr(ord($col) + 2); // Columns B, D, F and H.
        }
        $ws->getRowDimension(6)->setRowHeight(34);

        // Statistics by Class table.
        $row = 9;
        $ws->setCellValue('B' . $row, self::str('crx_stats_by_class'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row += 1;

        $headers = [self::str('crx_col_class'), self::str('students'), self::str('crx_col_active'),
            self::str('crx_col_former'), self::str('crx_dismissed'),
            self::str('avg_attendance_label'), self::str('crx_col_avg_behavior'),
            self::str('crx_col_highest_exam_avg'), self::str('crx_col_lowest_exam_avg')];
        $startcol = 'B';
        foreach ($headers as $i => $h) {
            $c = chr(ord($startcol) + $i);
            $ws->setCellValue($c . $row, $h);
            $ws->getStyle($c . $row)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID,
                           'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER,
                                'wrapText' => true],
            ]);
        }
        $ws->getRowDimension($row)->setRowHeight(28);
        $row += 1;

        $sumstart = $sumactive = $sumred = $sumdis = 0;
        $sumatt = $sumbeh = 0.0;
        $sumattn = $sumbehn = 0;
        $highest = -INF;
        $lowest = INF;
        $rowsstart = $row;
        foreach ($classes as $course) {
            $rowstats = $this->class_aggregate($course);
            $total = $rowstats['active'] + $rowstats['redeployed'] + $rowstats['dismissed'];
            $vals = [
                $this->short_class_label($course),
                $total,
                $rowstats['active'],
                $rowstats['redeployed'],
                $rowstats['dismissed'],
                $rowstats['avg_att'],
                $rowstats['avg_beh'],
                $rowstats['highest'],
                $rowstats['lowest'],
            ];
            foreach ($vals as $i => $v) {
                $c = chr(ord($startcol) + $i);
                $ws->setCellValue($c . $row, $v);
                $st = $ws->getStyle($c . $row);
                if ($i >= 5) {
                    $st->getNumberFormat()->setFormatCode('0');
                }
                if ($i === 0) {
                    $st->getFont()->setBold(true);
                } else {
                    $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
            }
            $sumstart  += $total;
            $sumactive += $rowstats['active'];
            $sumred    += $rowstats['redeployed'];
            $sumdis    += $rowstats['dismissed'];
            if ($rowstats['active'] > 0) {
                $sumatt   += $rowstats['avg_att'] * $rowstats['active'];
                $sumattn += $rowstats['active'];
                $sumbeh   += $rowstats['avg_beh'] * $rowstats['active'];
                $sumbehn += $rowstats['active'];
            }
            if ($rowstats['highest'] !== null) {
                $highest = max($highest, $rowstats['highest']);
            }
            if ($rowstats['lowest'] !== null) {
                $lowest = min($lowest, $rowstats['lowest']);
            }
            $row++;
        }

        $totals = [
            self::str('crx_all_classes'), $sumstart, $sumactive, $sumred, $sumdis,
            $sumattn > 0 ? $sumatt / $sumattn : 0,
            $sumbehn > 0 ? $sumbeh / $sumbehn : 0,
            $highest === -INF ? null : $highest,
            $lowest === INF ? null : $lowest,
        ];
        foreach ($totals as $i => $v) {
            $c = chr(ord($startcol) + $i);
            $ws->setCellValue($c . $row, $v);
            $st = $ws->getStyle($c . $row);
            $st->getFont()->setBold(true);
            $st->getFill()->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::COLOR_PARCHMENT);
            if ($i >= 5) {
                $st->getNumberFormat()->setFormatCode('0');
            }
            if ($i > 0) {
                $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }

        $tablerange = 'B' . ($rowsstart - 1) . ':J' . $row;
        $ws->getStyle($tablerange)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');

        // Additional dashboard sections.
        $row += 3;
        $row = $this->render_at_risk_section($ws, $row);
        $row += 2;
        $row = $this->render_attendance_concerns_section($ws, $row);
        $row += 2;
        $row = $this->render_to_dismiss_section($ws, $row);
        $row += 2;
        $row = $this->render_moved_section($ws, $row);
        $row += 2;
        $row = $this->render_class_notes_section($ws, $row);

        // Column widths.
        // Column widths. Tuned so the Statistics by Class table fits
        // and the section tables below (At Risk, Attendance, Dismiss)
        // have room for class names + full student names + native names.
        // Section tables reuse the B..G layout:
        // B=Class  C=National ID  D=Name (EN)  E=Name (native)
        // Column F holds metric1, G metric2 and H metric3, where present.
        $widths = ['A' => 2, 'B' => 14, 'C' => 16, 'D' => 28, 'E' => 26,
                   'F' => 13, 'G' => 13, 'H' => 14, 'I' => 14, 'J' => 14];
        foreach ($widths as $c => $w) {
            $ws->getColumnDimension($c)->setWidth($w);
        }
        $ws->getRowDimension(2)->setRowHeight(28);
        $ws->setShowGridlines(false);
        $ws->freezePane('A5');
    }

    /**
     * Summative dashboard. Pivot from "Active / Dismissed / Re-deployed"
     * tracking to end-of-program pass/fail metrics.
     *
     *  Tiles:  Active | Passed | Failed | Pass Rate | Avg Final
     *  Statistics by Class adds Passed / Failed / Pass Rate / Avg Final
     *  Drops the formative sections (At Risk, Attendance Concerns,
     *  To Dismiss) - they're in-program triage concerns.
     *  Keeps Students Moved and Class Notes for retrospective notes.
     */
    protected function build_summative_dashboard(): void {
        $ws = $this->book->getActiveSheet();
        $ws->setTitle($this->sanitize_sheet_title(self::str('crx_sheet_dashboard')));

        $client = $this->data->client;
        $classes = $this->data->classes;
        $progname = $this->program_stem((array) $this->data->cohorts);

        // Title.
        $ws->setCellValue('B2', self::str('crx_title_summative', $client->name));
        $ws->mergeCells('B2:L2');
        $ws->getStyle('B2')->getFont()->setBold(true)->setSize(18)
            ->getColor()->setRGB(self::COLOR_NAVY);

        // Aggregate active students + pass/fail across the whole report.
        $totalactive = $totalpassed = $totalfailed = 0;
        $finalsum = 0.0;
        $finaln = 0;
        foreach ($classes as $course) {
            foreach ($course->students as $st) {
                if (!empty($st->dismissed) || !empty($st->redeployed)) {
                    continue;
                }
                $totalactive++;
                if ($st->passed === true) {
                    $totalpassed++;
                }
                if ($st->passed === false) {
                    $totalfailed++;
                }
                if ($st->final_grade !== null) {
                    $finalsum += (float)$st->final_grade;
                    $finaln++;
                }
            }
        }
        $passrate = $totalactive > 0 ? ($totalpassed / $totalactive) : 0;
        $avgfinal = $finaln > 0 ? ($finalsum / $finaln) : 0;

        $subtitle = self::str(
            'crx_subtitle_summative',
            (object) ['classes' => count($classes), 'students' => $totalactive]
        );
        if ($progname) {
            $subtitle = self::str('crx_subtitle_program', (object) ['program' => $progname, 'rest' => $subtitle]);
        }
        $ws->setCellValue('B3', $subtitle);
        $ws->mergeCells('B3:L3');
        $ws->getStyle('B3')->getFont()->setItalic(true)->setSize(11)
            ->getColor()->setRGB(self::COLOR_SLATE);

        // Top tiles.
        $labels = [self::str('crx_active_students'), self::str('crx_passed'), self::str('crx_failed'),
            self::str('crx_pass_rate'), self::str('crx_avg_final_grade')];
        $values = [$totalactive, $totalpassed, $totalfailed, $passrate, $avgfinal];
        $col = 'B';
        foreach ($labels as $i => $label) {
            $ws->setCellValue($col . '5', $label);
            $ws->getStyle($col . '5')->getFont()->setBold(true)->setSize(10)
                ->getColor()->setRGB(self::COLOR_SLATE);
            $ws->getStyle($col . '5')->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $ws->setCellValue($col . '6', $values[$i]);
            $cell = $ws->getStyle($col . '6');
            $cell->getFont()->setBold(true)->setSize(20)
                ->getColor()->setRGB(self::COLOR_NAVY);
            $cell->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $cell->getFill()->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::COLOR_SEA_MIST);
            // By position, not by label: the labels are translated. 3 is the pass rate, 4 the average.
            if ($i === 3) {
                $cell->getNumberFormat()->setFormatCode('0%');
            } else if ($i === 4) {
                $cell->getNumberFormat()->setFormatCode('0');
            }
            $col = chr(ord($col) + 2); // Columns B, D, F, H and J.
        }
        $ws->getRowDimension(6)->setRowHeight(34);

        // Statistics by Class.
        $row = 9;
        $ws->setCellValue('B' . $row, self::str('crx_stats_by_class'));
        $ws->mergeCells('B' . $row . ':L' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;

        $headers = [self::str('crx_col_class'), self::str('students'), self::str('crx_col_former'),
            self::str('crx_dismissed'),
            self::str('crx_passed'), self::str('crx_failed'), self::str('crx_pass_rate'),
            self::str('avg_attendance_label'), self::str('crx_col_avg_behavior'), self::str('crx_col_avg_final'),
            self::str('crx_col_highest'), self::str('crx_col_lowest')];
        $startcol = 'B';
        foreach ($headers as $i => $h) {
            $c = chr(ord($startcol) + $i);
            $ws->setCellValue($c . $row, $h);
            $ws->getStyle($c . $row)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID,
                           'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER,
                                'wrapText' => true],
            ]);
        }
        $ws->getRowDimension($row)->setRowHeight(28);
        $row++;

        $sumstu = $sumred = $sumdis = $sumpass = $sumfail = 0;
        $sumatt = $sumbeh = $sumfin = 0.0;
        $satn = $sbnn = $sfnn = 0;
        $hi = -INF;
        $lo = INF;
        $rowsstart = $row;
        foreach ($classes as $course) {
            $a = $this->class_aggregate_summative($course);
            $vals = [
                $this->short_class_label($course),
                $a['total'], $a['redeployed'], $a['dismissed'],
                $a['passed'], $a['failed'],
                $a['active'] > 0 ? $a['passed'] / $a['active'] : 0,
                $a['avg_att'], $a['avg_beh'], $a['avg_final'],
                $a['highest'], $a['lowest'],
            ];
            foreach ($vals as $i => $v) {
                $c = chr(ord($startcol) + $i);
                $ws->setCellValue($c . $row, $v);
                $st = $ws->getStyle($c . $row);
                if ($i === 6) {
                    $st->getNumberFormat()->setFormatCode('0%');
                } else if ($i >= 7) {
                    $st->getNumberFormat()->setFormatCode('0');
                }
                if ($i === 0) {
                    $st->getFont()->setBold(true);
                } else {
                    $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
            }
            $sumstu  += $a['total'];
            $sumred  += $a['redeployed'];
            $sumdis  += $a['dismissed'];
            $sumpass += $a['passed'];
            $sumfail += $a['failed'];
            if ($a['active'] > 0) {
                $sumatt += $a['avg_att'] * $a['active'];
                $satn += $a['active'];
                $sumbeh += $a['avg_beh'] * $a['active'];
                $sbnn += $a['active'];
                $sumfin += $a['avg_final'] * $a['active'];
                $sfnn += $a['active'];
            }
            if ($a['highest'] !== null) {
                $hi = max($hi, $a['highest']);
            }
            if ($a['lowest'] !== null) {
                $lo = min($lo, $a['lowest']);
            }
            $row++;
        }

        $totalactivesum = $sumpass + $sumfail;
        $totals = [
            self::str('crx_all_classes'), $sumstu, $sumred, $sumdis, $sumpass, $sumfail,
            $totalactivesum > 0 ? $sumpass / $totalactivesum : 0,
            $satn > 0 ? $sumatt / $satn : 0,
            $sbnn > 0 ? $sumbeh / $sbnn : 0,
            $sfnn > 0 ? $sumfin / $sfnn : 0,
            $hi === -INF ? null : $hi,
            $lo === INF ? null : $lo,
        ];
        foreach ($totals as $i => $v) {
            $c = chr(ord($startcol) + $i);
            $ws->setCellValue($c . $row, $v);
            $st = $ws->getStyle($c . $row);
            $st->getFont()->setBold(true);
            $st->getFill()->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setRGB(self::COLOR_PARCHMENT);
            if ($i === 6) {
                $st->getNumberFormat()->setFormatCode('0%');
            } else if ($i >= 7) {
                $st->getNumberFormat()->setFormatCode('0');
            }
            if ($i > 0) {
                $st->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
        }

        $tablerange = 'B' . ($rowsstart - 1) . ':M' . $row;
        $ws->getStyle($tablerange)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');

        // Retrospective sections.
        $row += 3;
        $row = $this->render_moved_section($ws, $row);
        $row += 2;
        $row = $this->render_class_notes_section($ws, $row);

        // Column widths.
        $widths = ['A' => 2, 'B' => 14, 'C' => 11, 'D' => 12, 'E' => 11,
                   'F' => 10, 'G' => 10, 'H' => 11,
                   'I' => 13, 'J' => 13, 'K' => 11, 'L' => 10, 'M' => 10];
        foreach ($widths as $c => $w) {
            $ws->getColumnDimension($c)->setWidth($w);
        }
        $ws->getRowDimension(2)->setRowHeight(28);
        $ws->setShowGridlines(false);
        $ws->freezePane('A5');
    }

    /**
     * Class-level aggregate for the summative dashboard. Mirrors
     * class_aggregate() but adds pass/fail counts and an Avg Final
     * based on actual computed final_grade per student.
     *
     * @param \stdClass $course
     * @return array
     */
    public static function class_aggregate_summative(\stdClass $course): array {
        $total = $active = $red = $dis = $passed = $failed = 0;
        $attsum = $behsum = $finsum = 0.0;
        $attn = $behn = $finn = 0;
        $hi = -INF;
        $lo = INF;
        foreach ($course->students as $st) {
            $total++;
            if (!empty($st->dismissed)) {
                $dis++;
                continue;
            }
            if (!empty($st->redeployed)) {
                $red++;
                continue;
            }
            $active++;
            if ($st->passed === true) {
                $passed++;
            }
            if ($st->passed === false) {
                $failed++;
            }
            if ($st->attbeh && $st->attbeh->attendance !== null) {
                $attsum += (float)$st->attbeh->attendance;
                $attn++;
            }
            if ($st->attbeh && $st->attbeh->behavior !== null) {
                $behsum += (float)$st->attbeh->behavior;
                $behn++;
            }
            if ($st->final_grade !== null) {
                $finsum += (float)$st->final_grade;
                $finn++;
                $hi = max($hi, (float)$st->final_grade);
                $lo = min($lo, (float)$st->final_grade);
            }
        }
        return [
            'total'      => $total,
            'active'     => $active,
            'redeployed' => $red,
            'dismissed'  => $dis,
            'passed'     => $passed,
            'failed'     => $failed,
            'avg_att'    => $attn > 0 ? $attsum / $attn : 0,
            'avg_beh'    => $behn > 0 ? $behsum / $behn : 0,
            'avg_final'  => $finn > 0 ? $finsum / $finn : 0,
            'highest'    => $hi === -INF ? null : $hi,
            'lowest'     => $lo === INF ? null : $lo,
        ];
    }

    // Who is on which list of the dashboard, for this workbook and for the PDF.

    /**
     * Two exams failed in a row or four in total, and not yet on the list to dismiss.
     *
     * @param \stdClass $st
     * @return bool
     */
    public static function is_at_risk(\stdClass $st): bool {
        return ((int) ($st->fail_streak ?? 0) >= 2 || (int) ($st->fail_total ?? 0) >= 4) && !self::is_to_dismiss($st);
    }

    /**
     * As many failed exams as the dismissal settings allow, in a row or in total.
     *
     * @param \stdClass $st
     * @return bool
     */
    public static function is_to_dismiss(\stdClass $st): bool {
        return \local_meetinghouse_transcript\dismissal_engine::meets_fail_rule(
            (int) ($st->fail_streak ?? 0),
            (int) ($st->fail_total ?? 0)
        );
    }

    /**
     * The absence groups, worst first.
     *
     * @return array[] label, min and max of each; min is outside the group, max inside
     */
    public static function absence_bands(): array {
        return [
            ['label' => self::str('crx_absence_over', 7), 'min' => 7.0, 'max' => 100.0],
            ['label' => self::str('crx_absence_between', (object) ['min' => 5, 'max' => 7]), 'min' => 5.0, 'max' => 7.0],
            ['label' => self::str('crx_absence_between', (object) ['min' => 2, 'max' => 5]), 'min' => 2.0, 'max' => 5.0],
        ];
    }

    /**
     * Whether a student's absence falls in one of absence_bands().
     *
     * @param \stdClass $st
     * @param array $band
     * @return bool
     */
    public static function in_absence_band(\stdClass $st, array $band): bool {
        $attendance = $st->attbeh->attendance ?? null;
        $absence = 100.0 - (float) $attendance;
        return $attendance !== null && $absence > $band['min'] && $absence <= $band['max'];
    }

    // Dashboard sections.

    /**
     * Section: Students At Risk.
     * Rule: failed 2 exams in a row OR 4+ exams total. Excludes
     * already-dismissed and re-deployed students.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @return int
     */
    protected function render_at_risk_section($ws, int $row): int {
        $ws->setCellValue('B' . $row, self::str('crx_at_risk_title'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;
        $ws->setCellValue('B' . $row, self::str('crx_at_risk_desc'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setItalic(true)
            ->getColor()->setRGB(self::COLOR_SLATE);
        $row += 2;

        return $this->render_student_table(
            $ws,
            $row,
            array_merge(
                self::student_headers(),
                [self::str('crx_col_fails_total'), self::str('crx_col_fails_in_row')]
            ),
            fn($st) => self::is_at_risk($st),
            function ($st, $course) {
                return [
                    $this->short_class_label($course),
                    $st->national_id ?: '',
                    trim(($st->firstname ?? '') . ' ' . ($st->lastname ?? '')),
                    $st->native_name ?: '',
                    (int)($st->fail_total ?? 0),
                    (int)($st->fail_streak ?? 0),
                ];
            }
        );
    }

    /**
     * Section: Attendance Concerns.
     * Three sub-groups by absence threshold: >2%, >5%, >7%.
     * (absence = 100 - attendance percent)
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @return int
     */
    protected function render_attendance_concerns_section($ws, int $row): int {
        $ws->setCellValue('B' . $row, self::str('crx_attendance_title'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;
        $ws->setCellValue('B' . $row, self::str('crx_attendance_desc'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setItalic(true)
            ->getColor()->setRGB(self::COLOR_SLATE);
        $row += 2;

        foreach (self::absence_bands() as $t) {
            $ws->setCellValue('B' . $row, $t['label']);
            $ws->mergeCells('B' . $row . ':J' . $row);
            $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(11);
            $row++;
            $row = $this->render_student_table(
                $ws,
                $row,
                array_merge(
                    self::student_headers(),
                    [self::str('crx_col_attendance'), self::str('crx_col_absence')]
                ),
                fn($st) => self::in_absence_band($st, $t),
                function ($st, $course) {
                    $att = (float)($st->attbeh->attendance ?? 100);
                    return [
                        $this->short_class_label($course),
                        $st->national_id ?: '',
                        trim(($st->firstname ?? '') . ' ' . ($st->lastname ?? '')),
                        $st->native_name ?: '',
                        round($att),
                        round(100 - $att, 1),
                    ];
                }
            );
            $row += 1;
        }
        return $row - 1;
    }

    /**
     * Section: Students to Dismiss.
     * Rule: the dismissal settings' fails in a row OR fails in total
     * (3 and 5 by default). Excludes anyone already marked dismissed.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @return int
     */
    protected function render_to_dismiss_section($ws, int $row): int {
        $ws->setCellValue('B' . $row, self::str('crx_to_dismiss_title'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;
        $ws->setCellValue('B' . $row, self::str('crx_to_dismiss_desc', (object) [
            'streak' => \local_meetinghouse_transcript\dismissal_engine::fail_streak_limit(),
            'total' => \local_meetinghouse_transcript\dismissal_engine::fail_total_limit(),
        ]));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setItalic(true)
            ->getColor()->setRGB(self::COLOR_SLATE);
        $row += 2;

        return $this->render_student_table(
            $ws,
            $row,
            array_merge(
                self::student_headers(),
                [self::str('crx_col_fails_total'), self::str('crx_col_fails_in_row')]
            ),
            fn($st) => self::is_to_dismiss($st),
            function ($st, $course) {
                return [
                    $this->short_class_label($course),
                    $st->national_id ?: '',
                    trim(($st->firstname ?? '') . ' ' . ($st->lastname ?? '')),
                    $st->native_name ?: '',
                    (int)($st->fail_total ?? 0),
                    (int)($st->fail_streak ?? 0),
                ];
            }
        );
    }

    /**
     * Section: Students Moved.
     * Populated from local_meetinghouse_transcript_promotions (the History tab on
     * /local/meetinghouse_transcript/groups.php?tab=history). Two blank rows are
     * retained at the bottom for manual additions (e.g. moves recorded
     * outside the platform).
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @return int
     */
    protected function render_moved_section($ws, int $row): int {
        $ws->setCellValue('B' . $row, self::str('crx_moved_title'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;
        $ws->setCellValue('B' . $row, self::str('crx_moved_desc'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setItalic(true)
            ->getColor()->setRGB(self::COLOR_SLATE);
        $row += 2;

        $headers = [self::str('date'), self::str('id_number'), self::str('name_english'),
            self::str('crx_col_from'), self::str('crx_col_to'), self::str('crx_col_reason')];
        foreach ($headers as $i => $h) {
            $c = chr(ord('B') + $i);
            $ws->setCellValue($c . $row, $h);
            $ws->getStyle($c . $row)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID,
                           'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }

        $moves = $this->data->moves ?? [];

        $deleted = self::str('crx_deleted');
        foreach ($moves as $m) {
            $row++;
            $date = userdate((int)$m->timepromoted, '%Y-%m-%d');
            $name = trim(($m->firstname ?? '') . ' ' . ($m->lastname ?? ''))
                ?: self::str('crx_deleted_user');
            $from = trim(($m->sourcecourse ?? $deleted)
                . ' / ' . ($m->sourcegroup ?? $deleted));
            $to   = trim(($m->destcourse ?? $deleted)
                . ' / ' . ($m->destgroup ?? $deleted));

            $ws->setCellValue('B' . $row, $date);
            $ws->setCellValue('C' . $row, (string)($m->national_id ?? ''));
            $ws->setCellValue('D' . $row, $name);
            $ws->setCellValue('E' . $row, $from);
            $ws->setCellValue('F' . $row, $to);
            // No reason is stored with a move, so the Reason cell stays empty
            // for whoever knows it to fill in. A fixed reason misstated the record.

            $ws->getStyle('B' . $row . ':G' . $row)->getBorders()
                ->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('CCCCCC');
            $ws->getStyle('B' . $row)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $ws->getStyle('C' . $row)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Always leave a couple of blank rows at the bottom for manual
        // additions (off-platform moves, retrospective notes).
        for ($i = 0; $i < 2; $i++) {
            $row++;
            $ws->getStyle('B' . $row . ':G' . $row)->getBorders()
                ->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('CCCCCC');
        }
        return $row;
    }

    /**
     * Section: Class Notes.
     * The office's note on attendance for each program that has one, then one
     * row per class with the office's note, blank for one by hand.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @return int
     */
    protected function render_class_notes_section($ws, int $row): int {
        $ws->setCellValue('B' . $row, self::str('crx_notes_title'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setBold(true)->setSize(13)
            ->getColor()->setRGB(self::COLOR_SAIL);
        $row++;
        $ws->setCellValue('B' . $row, self::str('crx_notes_desc'));
        $ws->mergeCells('B' . $row . ':J' . $row);
        $ws->getStyle('B' . $row)->getFont()->setItalic(true)
            ->getColor()->setRGB(self::COLOR_SLATE);
        $row += 2;

        $ws->setCellValue('B' . $row, self::str('crx_col_class'));
        $ws->mergeCells('C' . $row . ':J' . $row);
        $ws->setCellValue('C' . $row, self::str('crx_col_notes'));
        // Apply header styling to the full B:J band so the navy header
        // bar covers the entire row, not just the anchor cells.
        $ws->getStyle('B' . $row . ':J' . $row)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
            'fill' => ['fillType' => Fill::FILL_SOLID,
                       'startColor' => ['rgb' => self::COLOR_NAVY]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT,
                            'indent' => 1],
        ]);
        $lines = [];
        foreach ($this->data->attendancenotes as $cohortid => $note) {
            $program = $this->data->cohorts[$cohortid]->name ?? '';
            $lines[] = [self::str('crx_notes_attendance', format_string($program, true, ['escape' => false])), $note];
        }
        foreach ($this->data->classes as $course) {
            $lines[] = [$this->short_class_label($course), $course->officenote];
        }
        foreach ($lines as [$label, $note]) {
            $row++;
            $ws->setCellValueExplicit('B' . $row, $label, DataType::TYPE_STRING);
            $ws->setCellValueExplicit('C' . $row, $note, DataType::TYPE_STRING);
            $ws->getStyle('B' . $row)->getFont()->setBold(true);
            $ws->mergeCells('C' . $row . ':J' . $row);
            // Borders must cover the full unmerged range, not just the
            // anchor cells, or the right side of the merged Notes cell
            // shows no right-edge border.
            $ws->getStyle('B' . $row . ':J' . $row)->getBorders()
                ->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)
                ->getColor()->setRGB('CCCCCC');
            $ws->getStyle('B' . $row . ':C' . $row)->getAlignment()
                ->setWrapText(true)
                ->setVertical(Alignment::VERTICAL_TOP);
            // Excel never fits a merged row to its text: about 90 characters go on a line of the
            // narrower dashboard, and about 10 of whole words in the label's column.
            $fit = self::text_lines($note, 90);
            $ws->getRowDimension($row)->setRowHeight(max(40, 15 * max($fit, self::text_lines($label, 10))));
        }
        return $row;
    }

    /**
     * How many lines a text takes in a wrapped cell.
     *
     * @param string $text
     * @param int $width Characters that go on a line
     * @return int
     */
    private static function text_lines(string $text, int $width): int {
        return array_sum(array_map(
            static fn($line) => max(1, (int) ceil(\core_text::strlen($line) / $width)),
            explode("\n", $text)
        ));
    }

    /**
     * Helper: render a table that lists students filtered by a
     * predicate. $headers is the column header list; $filter is
     * fn(student) => bool; $rowmaker is fn(student, course) => array
     * of cell values matching $headers length.
     *
     * Returns the row index of the last rendered row.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $startrow
     * @param array $headers
     * @param callable $filter
     * @param callable $rowmaker
     * @return int
     */
    protected function render_student_table(
        $ws,
        int $startrow,
        array $headers,
        callable $filter,
        callable $rowmaker
    ): int {
        $row = $startrow;
        foreach ($headers as $i => $h) {
            $c = chr(ord('B') + $i);
            $ws->setCellValue($c . $row, $h);
            $ws->getStyle($c . $row)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID,
                           'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
            ]);
        }
        $row++;
        $first = $row;
        $any = false;
        foreach ($this->data->classes as $course) {
            foreach ($course->students as $st) {
                if (!empty($st->dismissed) || !empty($st->redeployed)) {
                    continue;
                }
                if (!$filter($st)) {
                    continue;
                }
                $any = true;
                $vals = $rowmaker($st, $course);
                foreach ($vals as $i => $v) {
                    $c = chr(ord('B') + $i);
                    $ws->setCellValue($c . $row, $v);
                    $ws->getStyle($c . $row)->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
                $row++;
            }
        }
        $lastcol = chr(ord('B') + count($headers) - 1);
        if (!$any) {
            $ws->setCellValue('B' . $row, self::str('crx_none'));
            $ws->mergeCells('B' . $row . ':' . $lastcol . $row);
            $ws->getStyle('B' . $row)->getFont()->setItalic(true)
                ->getColor()->setRGB(self::COLOR_SLATE);
            $ws->getStyle('B' . $row)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_LEFT);
            return $row;
        }
        $ws->getStyle('B' . ($first - 1) . ':' . $lastcol . ($row - 1))
            ->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');
        return $row - 1;
    }

    // Class sheet.

    /**
     * English exams taken elsewhere by the report's students, NELT-verified
     * results only (ruling X5); the register applies the viewer's school scope.
     */
    protected function build_extexam_sheet(): void {
        $component = 'local_meetinghouse_transcript';
        $users = (array) ($this->data->users ?? []);
        $byuser = $users ? \local_meetinghouse_transcript\extexam\register::rows_for_transcript(array_keys($users)) : [];
        $display = '\\local_meetinghouse_transcript\\output\\extexam_display';

        $ws = $this->book->createSheet();
        $ws->setTitle($this->sanitize_sheet_title(get_string('extexam_client_sheet', $component)));
        $headers = [get_string('extexam_student', $component), get_string('extexam_idnumber', $component),
            get_string('extexam_col_cohort', $component), get_string('extexam_col_exam', $component),
            get_string('extexam_col_date', $component), get_string('extexam_col_score', $component),
            get_string('extexam_col_parts', $component), get_string('extexam_col_cefr', $component),
            get_string('extexam_col_when', $component), get_string('extexam_col_verification', $component)];
        foreach ($headers as $i => $h) {
            $ws->setCellValue($this->column_letter($i + 1) . '1', $h);
        }
        $last = $this->column_letter(count($headers));
        $ws->getStyle('A1:' . $last . '1')->getFont()->setBold(true)->getColor()->setRGB(self::COLOR_WHITE);
        $ws->getStyle('A1:' . $last . '1')->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB(self::COLOR_NAVY);

        $cohorts = (array) ($this->data->cohorts ?? []);
        $r = 2;
        foreach ($users as $uid => $u) {
            foreach ($byuser[$uid] ?? [] as $row) {
                $cohort = $cohorts[$row->cohortid] ?? null;
                $values = [
                    trim(($u->firstname ?? '') . ' ' . ($u->lastname ?? '')),
                    (string) ($u->national_id ?? $u->idnumber ?? ''),
                    $cohort ? format_string($cohort->name ?? '') : '',
                    $display::exam_label($row),
                    $display::date_iso($row),
                    $display::score($row),
                    $display::parts($row),
                    $display::cefr_text($row, false),
                    $display::when_text($row),
                    get_string(
                        $display::state($row) === 'both' ? 'extexam_client_verif_both' : 'extexam_client_verif_net',
                        $component,
                        \local_meetinghouse_transcript\extexam\verification::verifier_name()
                    ),
                ];
                foreach ($values as $i => $v) {
                    $ws->setCellValueExplicit(
                        $this->column_letter($i + 1) . $r,
                        (string) $v,
                        \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
                    );
                }
                $r++;
            }
        }
        foreach (range(1, count($headers)) as $i) {
            $ws->getColumnDimension($this->column_letter($i))->setAutoSize(true);
        }
    }

    /**
     * Build the sheet of one class.
     *
     * @param \stdClass $course
     */
    protected function build_class_sheet(\stdClass $course): void {
        $ws = $this->book->createSheet();
        // Sheet title and class label come from the group name
        // (e.g. "L1-O"), NOT the host course shortname.
        $title = $this->sanitize_sheet_title($course->name ?? $course->shortname);
        $ws->setTitle($title);

        // Determine number of exam columns (max across students in this class).
        $maxexams = 0;
        foreach ($course->students as $st) {
            $n = $st->examtotal && isset($st->examtotal->exams) ? count($st->examtotal->exams) : 0;
            if ($n > $maxexams) {
                $maxexams = $n;
            }
        }
        if ($maxexams < 1) {
            $maxexams = 1;
        }

        $issummative = ($this->type === 'summative');
        $extracols = $issummative ? 2 : 0; // Final Grade and Pass/Fail.

        // Title row.
        $ws->setCellValue('A1', $course->name ?? $course->shortname);
        // Columns: ID + EN + native + Att + Beh + N exams + Fails (+ Final + P/F).
        $endcol = $this->column_letter(5 + $maxexams + 1 + $extracols);
        $ws->mergeCells('A1:' . $endcol . '1');
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(15)
            ->getColor()->setRGB(self::COLOR_NAVY);
        $ws->getRowDimension(1)->setRowHeight(26);

        if (!empty($course->fullname)) {
            $ws->setCellValue('A2', $course->fullname);
            $ws->mergeCells('A2:' . $endcol . '2');
            $ws->getStyle('A2')->getFont()->setItalic(true)->getColor()->setRGB(self::COLOR_SLATE);
        }

        // Header row.
        $hdrrow = 4;
        $headers = [self::str('id_number'), self::str('name_english'), self::str('name_native'),
            self::str('crx_col_attendance'), self::str('crx_col_behavior')];
        for ($i = 1; $i <= $maxexams; $i++) {
            $headers[] = self::str('quizmap_examlabel', $i);
        }
        $headers[] = self::str('crx_col_fails');
        if ($issummative) {
            $headers[] = self::str('final_grade');
            $headers[] = self::str('crx_col_passfail');
        }

        foreach ($headers as $i => $h) {
            $c = $this->column_letter($i + 1);
            $ws->setCellValue($c . $hdrrow, $h);
            $ws->getStyle($c . $hdrrow)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID,
                           'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER,
                                'vertical'   => Alignment::VERTICAL_CENTER,
                                'wrapText'   => true],
            ]);
        }
        $ws->getRowDimension($hdrrow)->setRowHeight(28);

        // Sort: active first by firstname/lastname; re-deployed and
        // then dismissed at the bottom.
        $active = [];
        $deployed = [];
        $dismissed = [];
        foreach ($course->students as $st) {
            if (!empty($st->dismissed)) {
                $dismissed[] = $st;
            } else if (!empty($st->redeployed)) {
                $deployed[]  = $st;
            } else {
                $active[]    = $st;
            }
        }
        usort($active, [$this, 'cmp_student']);
        usort($deployed, [$this, 'cmp_student']);
        usort($dismissed, [$this, 'cmp_student']);

        // Student rows.
        $datarowstart = $hdrrow + 1;
        $row = $datarowstart;

        // Column index map:
        // 1 ID, 2 EN, 3 native name, 4 Att, 5 Beh, 6..6+M-1 exams,
        // then Fails. Summative adds Final Grade and Pass/Fail after.
        $examcolstart = 6;
        $examcolend   = $examcolstart + $maxexams - 1;
        $failscol     = $examcolend + 1;
        $finalcol     = $issummative ? $failscol + 1 : null;
        $pfcol        = $issummative ? $failscol + 2 : null;
        $lastcol      = $issummative ? $pfcol : $failscol;

        foreach (array_merge($active, $deployed, $dismissed) as $st) {
            $this->render_student_row(
                $ws,
                $row,
                $st,
                $maxexams,
                $examcolstart,
                $failscol,
                $finalcol,
                $pfcol
            );
            $row++;
        }

        // Class Average row (active only).
        $avgrow = $row + 1;
        $ws->setCellValue('A' . $avgrow, self::str('crx_class_average'));
        $ws->mergeCells('A' . $avgrow . ':C' . $avgrow);
        $ws->getStyle('A' . $avgrow)->getFont()->setBold(true)->setItalic(true);

        $activerows = [];
        $r2 = $datarowstart;
        foreach ($active as $st) {
            $activerows[] = $r2++;
        }
        if (!empty($activerows)) {
            $first = min($activerows);
            $last  = max($activerows);
            foreach (['D', 'E'] as $c) {
                $ws->setCellValue(
                    $c . $avgrow,
                    '=IFERROR(ROUND(AVERAGE(' . $c . $first . ':' . $c . $last . '),0),"")'
                );
                $ws->getStyle($c . $avgrow)->getNumberFormat()->setFormatCode('0');
            }
            for ($i = 0; $i < $maxexams; $i++) {
                $c = $this->column_letter($examcolstart + $i);
                $ws->setCellValue(
                    $c . $avgrow,
                    '=IFERROR(ROUND(AVERAGE(' . $c . $first . ':' . $c . $last . '),0),"")'
                );
                $ws->getStyle($c . $avgrow)->getNumberFormat()->setFormatCode('0');
            }
            $fc = $this->column_letter($failscol);
            $ws->setCellValue(
                $fc . $avgrow,
                '=IFERROR(SUM(' . $fc . $first . ':' . $fc . $last . '),"")'
            );
            $ws->getStyle($fc . $avgrow)->getNumberFormat()->setFormatCode('0');

            if ($issummative) {
                $fnc = $this->column_letter($finalcol);
                $ws->setCellValue(
                    $fnc . $avgrow,
                    '=IFERROR(ROUND(AVERAGE(' . $fnc . $first . ':' . $fnc . $last . '),0),"")'
                );
                $ws->getStyle($fnc . $avgrow)->getNumberFormat()->setFormatCode('0');

                $pfc = $this->column_letter($pfcol);
                // Counts the same word render_student_row() writes; a quote in it is doubled for Excel.
                $passed = str_replace('"', '""', self::str('crx_passed'));
                $ws->setCellValue(
                    $pfc . $avgrow,
                    '=COUNTIF(' . $pfc . $first . ':' . $pfc . $last . ',"' . $passed . '")'
                    . ' & " / " & COUNTA(' . $pfc . $first . ':' . $pfc . $last . ')'
                );
            }
        }
        $lastcolletter = $this->column_letter($lastcol);
        $ws->getStyle('A' . $avgrow . ':' . $lastcolletter . $avgrow)
            ->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB(self::COLOR_PARCHMENT);
        $ws->getStyle('A' . $avgrow . ':' . $lastcolletter . $avgrow)
            ->getFont()->setBold(true);
        $ws->getStyle('D' . $avgrow . ':' . $lastcolletter . $avgrow)
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Conditional formatting.
        $datalastrow = $row - 1;
        if ($datalastrow >= $datarowstart) {
            $examrange = $this->column_letter($examcolstart) . $datarowstart
                       . ':' . $this->column_letter($examcolend) . $datalastrow;
            $this->apply_score_cf($ws, $examrange);

            $attrange = 'D' . $datarowstart . ':D' . $datalastrow;
            $this->apply_score_cf($ws, $attrange);

            $behrange = 'E' . $datarowstart . ':E' . $datalastrow;
            $this->apply_score_cf($ws, $behrange);

            $failsrange = $this->column_letter($failscol) . $datarowstart
                        . ':' . $this->column_letter($failscol) . $datalastrow;
            $this->apply_fails_cf($ws, $failsrange);

            if ($issummative) {
                $finalrange = $this->column_letter($finalcol) . $datarowstart
                            . ':' . $this->column_letter($finalcol) . $datalastrow;
                $this->apply_score_cf($ws, $finalrange);
            }
        }

        // Borders.
        $ws->getStyle('A' . $hdrrow . ':' . $lastcolletter . $avgrow)
            ->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setRGB('CCCCCC');

        // Column widths.
        $ws->getColumnDimension('A')->setWidth(14);
        $ws->getColumnDimension('B')->setWidth(24);
        $ws->getColumnDimension('C')->setWidth(22);
        $ws->getColumnDimension('D')->setWidth(11); // Attendance.
        $ws->getColumnDimension('E')->setWidth(11); // Behavior.
        for ($i = 0; $i < $maxexams; $i++) {
            $ws->getColumnDimension($this->column_letter($examcolstart + $i))->setWidth(9);
        }
        $ws->getColumnDimension($this->column_letter($failscol))->setWidth(8);
        if ($issummative) {
            $ws->getColumnDimension($this->column_letter($finalcol))->setWidth(11);
            $ws->getColumnDimension($this->column_letter($pfcol))->setWidth(12);
        }

        $this->render_ratings(
            $ws,
            $course,
            array_merge($active, $deployed, $dismissed),
            $hdrrow,
            $lastcol + 1
        );

        $ws->freezePane('B' . ($hdrrow + 1));
        $ws->setShowGridlines(false);
    }

    /**
     * The teachers' ratings beside the figures of a class: two columns for each
     * teacher who rated, the words on their color and the note.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param \stdClass $course
     * @param \stdClass[] $students In the order of their rows
     * @param int $hdrrow The header row; the students follow it
     * @param int $col The first free column
     */
    protected function render_ratings($ws, \stdClass $course, array $students, int $hdrrow, int $col): void {
        foreach ($course->raters as $teacherid => $name) {
            $rating = $this->column_letter($col++);
            $notes = $this->column_letter($col++);
            $ws->setCellValueExplicit($rating . $hdrrow, $name, DataType::TYPE_STRING);
            $ws->setCellValueExplicit($notes . $hdrrow, self::str('crx_rating_note', $name), DataType::TYPE_STRING);
            $ws->getStyle($rating . $hdrrow . ':' . $notes . $hdrrow)->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => self::COLOR_BONE]],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_NAVY]],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true],
            ]);
            $row = $hdrrow;
            foreach ($students as $st) {
                $row++;
                $entry = $st->ratings[$teacherid] ?? null;
                if (!$entry) {
                    continue;
                }
                // Typed as text: a note that begins with an equals sign must never run as a formula.
                $ws->setCellValueExplicit($rating . $row, $entry->label, DataType::TYPE_STRING);
                $ws->setCellValueExplicit($notes . $row, $entry->note, DataType::TYPE_STRING);
                if ($entry->color !== null) {
                    $style = $ws->getStyle($rating . $row);
                    $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($entry->color);
                    $style->getFont()->getColor()->setRGB($entry->ink);
                }
            }
            $cells = $ws->getStyle($rating . ($hdrrow + 1) . ':' . $notes . $row);
            $cells->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
            $ws->getStyle($rating . $hdrrow . ':' . $notes . $row)->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CCCCCC');
            $ws->getColumnDimension($rating)->setWidth(24);
            $ws->getColumnDimension($notes)->setWidth(44);
        }
    }

    /**
     * Write one student's row on a class sheet.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param int $row
     * @param \stdClass $st
     * @param int $maxexams
     * @param int $examcolstart
     * @param int $failscol
     * @param int|null $finalcol
     * @param int|null $pfcol
     */
    protected function render_student_row(
        $ws,
        int $row,
        \stdClass $st,
        int $maxexams,
        int $examcolstart,
        int $failscol,
        ?int $finalcol = null,
        ?int $pfcol = null
    ): void {
        $ws->setCellValue('A' . $row, $st->national_id ?: '');
        $ws->setCellValue('B' . $row, trim(($st->firstname ?? '') . ' ' . ($st->lastname ?? '')));
        $ws->setCellValue('C' . $row, $st->native_name ?: '');

        $att = $st->attbeh->attendance ?? null;
        $beh = $st->attbeh->behavior ?? null;
        if ($att !== null) {
            $ws->setCellValue('D' . $row, round((float)$att));
        }
        if ($beh !== null) {
            $ws->setCellValue('E' . $row, round((float)$beh));
        }

        $exams = ($st->examtotal && isset($st->examtotal->exams)) ? $st->examtotal->exams : [];
        for ($i = 0; $i < $maxexams; $i++) {
            $c = $this->column_letter($examcolstart + $i);
            if (isset($exams[$i]) && $exams[$i]->percent !== null) {
                $ws->setCellValue($c . $row, round($exams[$i]->percent));
                if (!empty($exams[$i]->flagged)) {
                    $ws->getComment($c . $row)->getText()->createTextRun(self::str('crx_flagged'));
                }
            }
        }

        // Fails = COUNTIF of exam cells <60.
        $firstexam = $this->column_letter($examcolstart);
        $lastexam  = $this->column_letter($examcolstart + $maxexams - 1);
        $fc = $this->column_letter($failscol);
        $ws->setCellValue(
            $fc . $row,
            '=COUNTIF(' . $firstexam . $row . ':' . $lastexam . $row . ',"<60")'
        );

        // Summative-only: Final Grade + Pass/Fail.
        if ($finalcol !== null && $st->final_grade !== null) {
            $fnc = $this->column_letter($finalcol);
            $ws->setCellValue($fnc . $row, round((float)$st->final_grade));
            $ws->getStyle($fnc . $row)->getNumberFormat()->setFormatCode('0');
            $ws->getStyle($fnc . $row)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
        if ($pfcol !== null) {
            $pfc = $this->column_letter($pfcol);
            if (!empty($st->dismissed)) {
                $ws->setCellValue($pfc . $row, self::str('crx_dismissed'));
            } else if (!empty($st->redeployed)) {
                $ws->setCellValue($pfc . $row, self::str('crx_status_former'));
            } else if ($st->passed === true) {
                $ws->setCellValue($pfc . $row, self::str('crx_passed'));
                $ws->getStyle($pfc . $row)->getFont()->setBold(true)
                    ->getColor()->setRGB(self::COLOR_GREEN_DARK);
            } else if ($st->passed === false) {
                $ws->setCellValue($pfc . $row, self::str('crx_failed'));
                $ws->getStyle($pfc . $row)->getFont()->setBold(true)
                    ->getColor()->setRGB(self::COLOR_FAIL_TEXT);
            }
            $ws->getStyle($pfc . $row)->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Numeric centering & format.
        foreach (['D', 'E'] as $c) {
            $ws->getStyle($c . $row)->getNumberFormat()->setFormatCode('0');
            $ws->getStyle($c . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
        for ($i = 0; $i < $maxexams; $i++) {
            $c = $this->column_letter($examcolstart + $i);
            $ws->getStyle($c . $row)->getNumberFormat()->setFormatCode('0');
            $ws->getStyle($c . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }
        $ws->getStyle($fc . $row)->getNumberFormat()->setFormatCode('0');
        $ws->getStyle($fc . $row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Re-deployed / Dismissed: Slate + italicize the whole row.
        $marker = '';
        if (!empty($st->dismissed)) {
            $marker = '  ' . self::str('crx_marker_dismissed');
        } else if (!empty($st->redeployed)) {
            $marker = '  ' . self::str('sched_formersuffix');
        }
        if ($marker !== '') {
            $endcolidx = $pfcol ?? $failscol;
            $ws->getStyle('A' . $row . ':' . $this->column_letter($endcolidx) . $row)
                ->getFont()->setItalic(true)->getColor()->setRGB(self::COLOR_SLATE);
            $cur = (string)$ws->getCell('B' . $row)->getValue();
            $ws->setCellValue('B' . $row, $cur . $marker);
        }
    }

    // Conditional formatting helpers.

    /**
     * Add the grade band colors to a range of scores.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param string $range
     */
    protected function apply_score_cf($ws, string $range): void {
        $rules = [];
        // 96-100 dark green + white font flags potential level-up
        // candidates so they stand apart from the 80-95 "good" band.
        $rules[] = $this->cf_between(96, 100, self::COLOR_GREEN_DARK, self::COLOR_WHITE, true);
        $rules[] = $this->cf_between(80, 95, self::COLOR_GREEN, self::COLOR_INK);
        $rules[] = $this->cf_between(70, 79, self::COLOR_YELLOW, self::COLOR_INK);
        $rules[] = $this->cf_between(60, 69, self::COLOR_ORANGE, self::COLOR_INK);
        $rules[] = $this->cf_between(0, 59, self::COLOR_RED, self::COLOR_BLACK);

        $existing = $ws->getStyle($range)->getConditionalStyles();
        $existing = array_merge($existing, $rules);
        $ws->getStyle($range)->setConditionalStyles($existing);
    }

    /**
     * Add the fail count colors to a range.
     *
     * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $ws
     * @param string $range
     */
    protected function apply_fails_cf($ws, string $range): void {
        $rules = [];
        $rules[] = $this->cf_equal(1, self::COLOR_ORANGE_LITE, self::COLOR_INK);
        $rules[] = $this->cf_equal(2, self::COLOR_ORANGE, self::COLOR_INK);
        $rules[] = $this->cf_gte(3, self::COLOR_RED, self::COLOR_BLACK);

        $existing = $ws->getStyle($range)->getConditionalStyles();
        $existing = array_merge($existing, $rules);
        $ws->getStyle($range)->setConditionalStyles($existing);
    }

    /**
     * A rule that colors values between two bounds.
     *
     * @param int $lo
     * @param int $hi
     * @param string $fillrgb
     * @param string $fontrgb
     * @param bool $bold
     * @return Conditional
     */
    protected function cf_between(
        $lo,
        $hi,
        string $fillrgb,
        string $fontrgb,
        bool $bold = false
    ): Conditional {
        $cf = new Conditional();
        $cf->setConditionType(Conditional::CONDITION_CELLIS);
        $cf->setOperatorType(Conditional::OPERATOR_BETWEEN);
        $cf->addCondition($lo);
        $cf->addCondition($hi);
        return $this->cf_style($cf, $fillrgb, $fontrgb, $bold);
    }

    /**
     * A rule that colors values equal to one value.
     *
     * @param int $v
     * @param string $fillrgb
     * @param string $fontrgb
     * @return Conditional
     */
    protected function cf_equal($v, string $fillrgb, string $fontrgb): Conditional {
        $cf = new Conditional();
        $cf->setConditionType(Conditional::CONDITION_CELLIS);
        $cf->setOperatorType(Conditional::OPERATOR_EQUAL);
        $cf->addCondition($v);
        return $this->cf_style($cf, $fillrgb, $fontrgb);
    }

    /**
     * A rule that colors values at or above one value.
     *
     * @param int $v
     * @param string $fillrgb
     * @param string $fontrgb
     * @return Conditional
     */
    protected function cf_gte($v, string $fillrgb, string $fontrgb): Conditional {
        $cf = new Conditional();
        $cf->setConditionType(Conditional::CONDITION_CELLIS);
        $cf->setOperatorType(Conditional::OPERATOR_GREATERTHANOREQUAL);
        $cf->addCondition($v);
        return $this->cf_style($cf, $fillrgb, $fontrgb);
    }

    /**
     * Set a rule's fill, font color and weight.
     *
     * @param Conditional $cf
     * @param string $fillrgb
     * @param string $fontrgb
     * @param bool $bold
     * @return Conditional
     */
    protected function cf_style(
        Conditional $cf,
        string $fillrgb,
        string $fontrgb,
        bool $bold = false
    ): Conditional {
        $cf->getStyle()->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB($fillrgb);
        $cf->getStyle()->getFont()->getColor()->setRGB($fontrgb);
        if ($bold) {
            $cf->getStyle()->getFont()->setBold(true);
        }
        return $cf;
    }

    // Aggregation helpers.

    /**
     * Counts, averages and the score range of one class.
     *
     * @param \stdClass $course
     * @return array
     */
    public static function class_aggregate(\stdClass $course): array {
        $active = $red = $dis = 0;
        $attsum = $behsum = 0.0;
        $attn = $behn = 0;
        $hi = -INF;
        $lo = INF;
        foreach ($course->students as $st) {
            if (!empty($st->dismissed)) {
                $dis++;
                continue;
            }
            if (!empty($st->redeployed)) {
                $red++;
                continue;
            }
            $active++;
            if ($st->attbeh && $st->attbeh->attendance !== null) {
                $attsum += (float)$st->attbeh->attendance;
                $attn++;
            }
            if ($st->attbeh && $st->attbeh->behavior !== null) {
                $behsum += (float)$st->attbeh->behavior;
                $behn++;
            }
            $exams = ($st->examtotal && isset($st->examtotal->exams))
                ? $st->examtotal->exams : [];
            $sum = 0;
            $n = 0;
            foreach ($exams as $e) {
                if ($e->percent !== null) {
                    $sum += $e->percent;
                    $n++;
                }
            }
            if ($n > 0) {
                $mean = $sum / $n;
                $hi = max($hi, $mean);
                $lo = min($lo, $mean);
            }
        }
        return [
            'active'     => $active,
            'redeployed' => $red,
            'dismissed'  => $dis,
            'avg_att'    => $attn > 0 ? $attsum / $attn : 0,
            'avg_beh'    => $behn > 0 ? $behsum / $behn : 0,
            'highest'    => $hi === -INF ? null : $hi,
            'lowest'     => $lo === INF ? null : $lo,
        ];
    }

    // Helpers.

    /**
     * Order students by first name, then last name.
     *
     * @param \stdClass $a
     * @param \stdClass $b
     * @return int
     */
    protected function cmp_student(\stdClass $a, \stdClass $b): int {
        $c = strcasecmp($a->firstname ?? '', $b->firstname ?? '');
        return $c !== 0 ? $c : strcasecmp($a->lastname ?? '', $b->lastname ?? '');
    }

    /**
     * The column letter of a 1-based column index.
     *
     * @param int $index
     * @return string
     */
    protected function column_letter(int $index): string {
        return Coordinate::stringFromColumnIndex($index);
    }

    /**
     * A sheet title with the characters Excel refuses replaced, cut to 31 characters.
     *
     * @param string $name
     * @return string
     */
    protected function sanitize_sheet_title(string $name): string {
        $clean = preg_replace('/[\\/\\\\?*\\[\\]:]/u', '-', $name);
        $clean = trim($clean);
        if (mb_strlen($clean) > 31) {
            $clean = mb_substr($clean, 0, 31);
        }
        return $clean ?: self::str('crx_col_class');
    }

    /**
     * The class label for a scheme-bound group.
     *
     * @param \stdClass $course
     * @return string
     */
    public static function short_class_label(\stdClass $course): string {
        // The "course" object here is actually a scheme-bound group;
        // its name field already holds the desired class label
        // (e.g. "L1-O"). Fall back to host course shortname.
        return $course->name ?? ($course->shortname ?? self::str('crx_col_class'));
    }

    /**
     * The name prefix the report's cohorts share.
     *
     * @param array $cohorts
     * @return string
     */
    public static function program_stem(array $cohorts): string {
        $names = [];
        foreach ($cohorts as $c) {
            $names[] = $c->name;
        }
        if (empty($names)) {
            return '';
        }
        // Find common prefix up to last dash before a letter.
        $first = $names[0];
        $prefix = '';
        for ($i = 0; $i < strlen($first); $i++) {
            $ch = $first[$i];
            foreach ($names as $n) {
                if (!isset($n[$i]) || $n[$i] !== $ch) {
                    return rtrim($prefix, '-');
                }
            }
            $prefix .= $ch;
        }
        return rtrim($prefix, '-');
    }
}
