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

namespace block_meetinghouse_admin\output;

use block_meetinghouse_admin\local\psychometrics_engine as engine;
use block_meetinghouse_admin\local\stats;

/**
 * The cohort psychometrics report in words, for the page and the CSV file.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class cohort_psychometrics implements \renderable, \templatable {
    /** Correlation from which the placement test is said to predict well. */
    private const STRONG = 0.5;

    /** Correlation from which it is said to predict fairly well. */
    private const MODERATE = 0.35;

    /** Bootstrap tone of each verdict. */
    private const TONES = ['strong' => 'success', 'moderate' => 'info', 'weak' => 'warning', 'negative' => 'danger',
        'none' => 'warning', 'insufficient' => 'secondary'];

    /** Bootstrap tone of each student status. */
    private const STATUS_TONES = ['above' => 'info', 'below' => 'warning', 'expected' => 'success'];

    /** @var \stdClass From psychometrics_engine::build(). */
    private \stdClass $figures;

    /**
     * Constructor.
     *
     * @param \stdClass $figures from psychometrics_engine::build()
     */
    public function __construct(\stdClass $figures) {
        $this->figures = $figures;
    }

    /**
     * A string of this page.
     *
     * @param string $key without the psych_ prefix
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string('psych_' . $key, 'block_meetinghouse_admin', $a);
    }

    /**
     * A number for the page, a dash where there is none.
     *
     * @param float|null $value
     * @param int $decimals
     * @param bool $sign show a plus sign
     * @return string
     */
    private static function num(?float $value, int $decimals = 1, bool $sign = false): string {
        if ($value === null) {
            return '-';
        }
        // Rounding first keeps "-0.0" off the page.
        $value = round($value, $decimals) + 0.0;
        return ($sign && $value > 0 ? '+' : '') . format_float($value, $decimals);
    }

    /**
     * The verdict on the placement test: strong, moderate, weak, negative, none or insufficient.
     *
     * @return string
     */
    public function verdict(): string {
        $validity = $this->figures->validity;
        if ($validity->r === null) {
            return 'insufficient';
        }
        if ($validity->p >= engine::ALPHA) {
            return 'none';
        }
        if ($validity->r < 0) {
            return 'negative';
        }
        return $validity->r >= self::STRONG ? 'strong' : ($validity->r >= self::MODERATE ? 'moderate' : 'weak');
    }

    /**
     * Cells of a correlation, or the reason there is none.
     *
     * @param \stdClass $figure from stats::correlation(), with rho where it has one
     * @return array
     */
    private static function correlation(\stdClass $figure): array {
        if ($figure->r === null) {
            return ['n' => $figure->n, 'withheld' => $figure->n < engine::MIN_STUDENTS
                ? self::str('withheld', engine::MIN_STUDENTS) : self::str('nospread')];
        }
        return ['n' => $figure->n, 'withheld' => false, 'r' => self::num($figure->r, 2),
            'range' => self::str('range', (object) ['low' => self::num($figure->low, 2), 'high' => self::num($figure->high, 2)]),
            'holds' => $figure->p < engine::ALPHA, 'rho' => self::num($figure->rho ?? null, 2)];
    }

    /**
     * What the figures say, one sentence or two for each point.
     *
     * @return string[]
     */
    private function findings(): array {
        $f = $this->figures;
        $lines = [];
        if ($f->validity->r === null) {
            $lines[] = $f->validity->n < engine::MIN_STUDENTS
                ? self::str('find_toofew', (object) ['n' => $f->validity->n, 'min' => engine::MIN_STUDENTS,
                    'minset' => engine::MIN_SET])
                : self::str('find_nospread');
        } else {
            $lines[] = self::str('find_link', (object) ['n' => $f->validity->n, 'sets' => $f->validity->sets,
                'r' => self::num($f->validity->r, 2), 'low' => self::num($f->validity->low, 2),
                'high' => self::num($f->validity->high, 2)]);
        }
        if ($f->miss !== null) {
            $lines[] = self::str('find_miss', (object) ['miss' => self::num($f->miss), 'base' => self::num($f->basemiss)]);
        }
        if ($f->coverage->judged) {
            $lines[] = self::str('find_flagged', (object) ['above' => $f->coverage->above, 'below' => $f->coverage->below,
                'judged' => $f->coverage->judged, 'chance' => self::num(engine::ALPHA * $f->coverage->judged)]);
        }
        // The sets are in order of size, so the first with a figure rests on the most students.
        $sem = array_values(array_filter(array_column($f->sets, 'sem')))[0] ?? null;
        if ($sem !== null) {
            // Two totals each carry the error, so their difference carries it twice (1.96 x root 2).
            $lines[] = self::str('find_sem', (object) ['sem' => self::num($sem), 'gap' => self::num(1.96 * M_SQRT2 * $sem)]);
        }
        if ($f->coverage->ceiling) {
            $lines[] = self::str('find_ceiling', $f->coverage->ceiling);
        }
        if ($f->both->p1 !== null) {
            $placement = $f->both->p1 < engine::ALPHA;
            $attendance = $f->both->p2 < engine::ALPHA;
            $lines[] = self::str('find_' . ($placement ? ($attendance ? 'both' : 'placement')
                : ($attendance ? 'attendance' : 'neither')));
        }
        return $lines;
    }

    /**
     * What to know about one student, and what to do about it.
     *
     * @param \stdClass $student from psychometrics_engine::build()
     * @return string
     */
    private static function note(\stdClass $student): string {
        if ($student->status === 'unmeasured') {
            return implode(' ', array_map(fn($why) => self::str('why_' . $why), $student->why));
        }
        if ($student->status === 'nopeers') {
            return self::str('note_nopeers', engine::MIN_SET);
        }
        if (!in_array($student->status, ['above', 'below'], true)) {
            return '';
        }
        $note = self::str('note_' . $student->status, self::num(abs($student->residual)));
        if ($student->left) {
            return $note;
        }
        if ($student->lowattendance) {
            return $note . ' ' . self::str('do_attendance', self::num($student->attendance, 0));
        }
        return $note . ' ' . self::str($student->strong ? 'do_' . $student->status : 'do_check');
    }

    /**
     * Data for the template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $f = $this->figures;
        $tiles = [];
        foreach (['members', 'placement', 'exams', 'attendance', 'unmeasured', 'compared'] as $tile) {
            $tiles[] = ['label' => self::str('tile_' . $tile), 'value' => $f->coverage->$tile];
        }
        $named = fn($rows) => array_values(array_map(fn($row) => self::correlation($row) + ['name' => $row->name,
            'mean' => self::num($row->mean ?? null), 'sd' => self::num($row->sd ?? null)], $rows));
        $verdict = $this->verdict();
        $validity = null;
        if ($f->regression) {
            $validity = self::correlation($f->validity) + [
                'explained' => self::num(100 * $f->regression->r2, 0),
                'slope' => self::num($f->regression->slope, 2),
                'se' => self::num($f->regression->se),
                'corrected' => self::num($f->validity->corrected, 2),
                'correctednote' => self::str('stat_corrected_note', (object) ['narrow' => self::num($f->validity->sdx),
                    'wide' => self::num($f->validity->sdtested)]),
            ];
        }
        $both = $f->both->beta1 === null ? null : [
            'summary' => self::str('stat_both', (object) ['n' => $f->both->n, 'shared' => self::num($f->both->r12, 2),
                'explained' => self::num(100 * $f->both->r2, 0)]),
            'rows' => [
                ['name' => self::str('col_placement'), 'beta' => self::num($f->both->beta1, 2),
                    'points' => self::num($f->both->b1, 2), 'holds' => $f->both->p1 < engine::ALPHA],
                ['name' => self::str('col_attendance'), 'beta' => self::num($f->both->beta2, 2),
                    'points' => self::num($f->both->b2, 2), 'holds' => $f->both->p2 < engine::ALPHA],
            ],
        ];
        $trend = $f->trend->lines ? ['summary' => self::str('trend_summary', $f->trend)] : null;

        return [
            'tiles' => $tiles,
            'tone' => self::TONES[$verdict],
            'headline' => self::str('verdict_' . $verdict),
            'findings' => $this->findings(),
            'validity' => $validity,
            'both' => $both,
            'parts' => $named($f->parts),
            'hasparts' => (bool) $f->parts,
            'agreement' => $named($f->agreement),
            'sections' => $named($f->sections),
            'hassections' => (bool) $f->sections,
            'sets' => array_values(array_map(fn($set) => ['names' => implode(', ', $set->names), 'n' => $set->n,
                'mean' => self::num($set->mean), 'sd' => self::num($set->sd), 'sem' => self::num($set->sem),
                'alpha' => $set->alpha === null && $set->n < engine::MIN_STUDENTS
                    ? self::str('withheld', engine::MIN_STUDENTS) : self::num($set->alpha, 2)], $f->sets)),
            'hassets' => (bool) $f->sets,
            'classes' => array_map(fn($class) => ['name' => $class->name, 'n' => $class->n,
                'mean' => $class->mean === null ? self::str('withheld', engine::MIN_SET) : self::num($class->mean),
                'sd' => self::num($class->sd),
                'overlap' => $class->overlap === null ? '-' : self::percent(100 * $class->overlap),
                'mixed' => $class->overlap > 0.5], $f->classes),
            'hasclasses' => count($f->classes) > 1,
            'trend' => $trend,
            'notrend' => self::str('notrend', (object) ['min' => engine::MIN_STUDENTS, 'exams' => engine::MIN_EXAMS]),
            'method' => self::str('method', (object) ['min' => engine::MIN_STUDENTS, 'minset' => engine::MIN_SET]),
            'students' => $this->student_rows(),
            'hasstudents' => (bool) $f->students,
        ];
    }

    /**
     * A percent for the page, a dash where there is none.
     *
     * @param float|null $value
     * @return string
     */
    private static function percent(?float $value): string {
        return $value === null ? '-' : get_string('percents', 'moodle', self::num($value, 0));
    }

    /**
     * The table of students.
     *
     * @return array
     */
    private function student_rows(): array {
        $rows = [];
        foreach ($this->figures->students as $userid => $student) {
            $line = $student->line;
            $rows[] = [
                'name' => $student->name,
                'url' => (new \moodle_url('/user/profile.php', ['id' => $userid]))->out(false),
                'left' => $student->left,
                'classname' => $student->classname,
                'level' => $student->level,
                'gse' => self::num($student->gse),
                'total' => self::num($student->total),
                'exams' => $student->exams,
                'predicted' => self::num($student->predicted),
                'gap' => self::num($student->residual, 1, true),
                'attendance' => self::percent($student->attendance),
                'slope' => self::num($line->slope ?? null, 1, true),
                'direction' => empty($line->direction) ? '' : self::str('trend_' . $line->direction),
                'gaining' => ($line->direction ?? '') === 'gaining',
                'next' => isset($line->low) ? self::str('next', (object) ['next' => self::num($line->next, 0, true),
                    'low' => self::num($line->low, 0, true), 'high' => self::num($line->high, 0, true)]) : '-',
                'status' => self::str('status_' . $student->status),
                'tone' => self::STATUS_TONES[$student->status] ?? 'secondary',
                'note' => self::note($student),
            ];
        }
        return $rows;
    }

    /**
     * Send the table of students as a CSV file.
     *
     * @param string $name file name without the extension
     */
    public function send_csv(string $name): void {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . clean_filename($name . '.csv') . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        $write = fn($row) => fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '');
        $write(array_map(fn($col) => self::str('col_' . $col), ['student', 'class', 'level', 'gse', 'total', 'exams',
            'predicted', 'gap', 'gapp', 'attendance', 'slope', 'next', 'nextlow', 'nexthigh', 'status', 'note']));
        $round = fn($value, $decimals = 1) => $value === null ? '' : round($value, $decimals);
        foreach ($this->figures->students as $student) {
            $line = $student->line;
            $write([$student->name, $student->classname, $student->level, $round($student->gse), $round($student->total),
                $student->exams, $round($student->predicted), $round($student->residual), $round($student->p, 4),
                $round($student->attendance), $round($line->slope ?? null), $round($line->next ?? null),
                $round($line->low ?? null), $round($line->high ?? null),
                self::str('status_' . $student->status), self::note($student)]);
        }
        fclose($out);
    }

    /**
     * One CSV cell. Not csv_export_writer, which puts an apostrophe before a
     * negative number too and so turns gaps and slopes into text.
     *
     * @param mixed $value
     * @return string
     */
    private static function cell($value): string {
        $value = (string) $value;
        if ($value !== '' && !is_numeric($value) && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'" . $value;
        }
        return $value;
    }
}
