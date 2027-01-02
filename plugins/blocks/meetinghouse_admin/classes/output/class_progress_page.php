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

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\class_progress_engine;
use local_meetinghouse_core\cefr_mapper;
use moodle_url;
use stdClass;

/**
 * The Class progress report: the class list, one class, or one student of a class.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class class_progress_page implements \renderable, \templatable {
    /** Page the report lives on. */
    public const URL = '/blocks/meetinghouse_admin/class_progress.php';

    /** Chart colors by series, the same series always in the same color. */
    private const COLORS = ['focus' => '#257de0', 'earlier' => '#f47230', 'samestart' => '#00b894'];

    /** @var class_progress_engine */
    private class_progress_engine $engine;

    /** @var stdClass|null Class report, null for the list */
    private ?stdClass $report;

    /** @var stdClass|null The student shown, null for the whole class */
    private ?stdClass $student;

    /** @var bool Whether the list also shows classes that have ended */
    private bool $all;

    /** @var float Percentage under which a result counts as at risk */
    private float $risk;

    /**
     * Constructor.
     *
     * @param class_progress_engine $engine
     * @param stdClass|null $report From class_report(), null for the list
     * @param stdClass|null $student One of the report's students
     * @param bool $all Whether the list also shows classes that have ended
     */
    public function __construct(
        class_progress_engine $engine,
        ?stdClass $report = null,
        ?stdClass $student = null,
        bool $all = false
    ) {
        $this->engine = $engine;
        $this->report = $report;
        $this->student = $student;
        $this->all = $all;
        $this->risk = (float) (get_config('local_meetinghouse_transcript', 'risk_grade') ?: 60);
    }

    /**
     * Template for what the page shows.
     *
     * @return string
     */
    public function template(): string {
        $view = $this->student ? 'student' : ($this->report ? 'class' : 'list');
        return 'block_meetinghouse_admin/class_progress_' . $view;
    }

    /**
     * Data for the template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        if ($this->student) {
            return $this->export_student($output);
        }
        return $this->report ? $this->export_class($output) : $this->export_list();
    }

    /**
     * The class list.
     *
     * @return array
     */
    private function export_list(): array {
        $classes = [];
        foreach ($this->engine->classes() as $c) {
            // A class no hub record describes has no end to go by, so it stays in view.
            if (!$this->all && $c->hub && !$c->active) {
                continue;
            }
            $status = $c->hub ? ($c->active ? 'cprog_status_current' : 'cprog_status_ended') : 'cprog_status_norecord';
            $classes[] = [
                'cohort' => format_string($c->cohortname),
                'name' => format_string($c->name),
                'url' => self::class_url($c)->out(false),
                'mock' => $c->mock,
                'course' => format_string($c->course),
                'students' => count($c->roster),
                'graded' => $c->total ? self::str('cprog_ofvalue', ['part' => $c->graded, 'whole' => $c->total]) : '-',
                'average' => self::number($c->average, 2),
                'status' => self::str($status),
            ];
        }
        $scopes = [];
        foreach ([false => 'cprog_scope_current', true => 'cprog_scope_all'] as $all => $label) {
            $scopes[] = [
                'url' => (new moodle_url(self::URL, $all ? ['scope' => 'all'] : []))->out(false),
                'label' => self::str($label),
                'selected' => (bool) $all === $this->all,
            ];
        }
        return ['scopes' => $scopes, 'hasclasses' => (bool) $classes, 'classes' => $classes];
    }

    /**
     * One class.
     *
     * @param \renderer_base $output
     * @return array
     */
    private function export_class(\renderer_base $output): array {
        $r = $this->report;
        $c = $r->class;
        $sum = $r->summary;

        $band = $this->engine->course_band($c->courseid, $c->tenantid);
        $facts = [format_string($c->cohortname), format_string($c->course) . ($band ? ' (' . $band . ')' : '')];
        if ($c->startdate) {
            $date = fn(int $time): string => userdate($time, get_string('strftimedate', 'langconfig'));
            $facts[] = $c->enddate
                ? self::str('cprog_dates', ['from' => $date($c->startdate), 'to' => $date($c->enddate)])
                : self::str('cprog_datefrom', $date($c->startdate));
        }

        $actions = [['url' => (new moodle_url(self::class_url($c), ['download' => 'csv']))->out(false),
            'label' => self::str('cprog_download')]];
        if (access::can(access::INTAKE)) {
            $actions[] = ['url' => (new moodle_url(
                '/blocks/meetinghouse_admin/placement.php',
                ['cohortid' => $c->cohortid]
            ))->out(false), 'label' => self::str('link_placement_review')];
        }
        if ($c->scheme && has_capability('local/meetinghouse_transcript:manageexamschemes', \context_system::instance())) {
            $actions[] = ['url' => (new moodle_url(
                '/local/meetinghouse_transcript/exam_schemes.php',
                ['id' => $c->scheme->id]
            ))->out(false), 'label' => self::str('cprog_examscheme')];
        }

        $notices = [];
        if ($c->mock) {
            $notices[] = self::str('cprog_mocknote');
        }
        if (!$c->scheme) {
            $notices[] = self::str('cprog_noscheme');
        } else if (!$r->exams) {
            $notices[] = self::str($c->scheme->released ? 'cprog_noexams' : 'cprog_notreleased');
        }

        $tiles = [
            self::tile('cprog_students', (string) $sum->students),
            self::tile('cprog_asrecommended', (string) $sum->asrecommended),
            self::tile('cprog_above', (string) $sum->above),
            self::tile('cprog_below', (string) $sum->below),
            self::tile('cprog_notcompared', (string) $sum->notcompared, self::str('cprog_notcompared_sub')),
        ];
        if ($r->exams) {
            $tiles[] = self::tile('cprog_examsgraded', self::str(
                'cprog_ofvalue',
                ['part' => $sum->graded, 'whole' => count($r->exams)]
            ));
            $tiles[] = self::tile('cprog_classaverage', self::number($sum->average, 2));
        }

        $refrows = [];
        foreach (['class' => 'cprog_classmean', 'earlier' => 'cprog_earlier', 'samestart' => 'cprog_samestart'] as $set => $label) {
            $refrows[] = [
                'label' => self::str($label),
                'cells' => array_values(array_map(fn($p) => self::figure($p->$set, $set !== 'class'), $r->papers)),
            ];
        }

        $papers = [];
        foreach ($r->exams as $id => $e) {
            $p = $r->papers[$id];
            $papers[] = self::exam($e) + [
                'figures' => [
                    self::figure($p->class, false),
                    self::figure($p->cohort, true),
                    self::figure($p->earlier, true),
                    self::figure($p->samestart, true, true),
                ],
                'diffs' => [
                    ['value' => self::difference($p->class, $p->earlier)],
                    ['value' => self::difference($p->class, $p->samestart)],
                ],
            ];
        }

        $menu = [];
        foreach ($this->engine->class_menu() as $cohort => $classes) {
            $options = [];
            foreach ($classes as $key => $name) {
                [$groupid, $cohortid] = explode('-', $key);
                $url = new moodle_url(self::URL, ['groupid' => $groupid, 'cohortid' => $cohortid]);
                $options[$url->out_as_local_url(false)] = format_string($name);
            }
            $menu[] = [format_string($cohort) => $options];
        }
        $switcher = new \url_select($menu, self::class_url($c)->out_as_local_url(false), null);
        $switcher->set_label(self::str('cprog_switch'), ['class' => 'visually-hidden']);

        return [
            'listurl' => (new moodle_url(self::URL))->out(false),
            'switcher' => $output->render($switcher),
            'name' => format_string($c->name),
            'mock' => $c->mock,
            'facts' => $facts,
            'actions' => $actions,
            'notices' => $notices,
            'tiles' => $tiles,
            'hasexams' => (bool) $r->exams,
            'leadcols' => 4,
            'exams' => array_values(array_map([self::class, 'exam'], $r->exams)),
            'students' => array_values(array_map(fn($s) => $this->export_row($s), $r->students)),
            'refrows' => $refrows,
            'chart' => $r->exams ? $this->class_chart($output) : '',
            'startnote' => $r->start ? self::str('cprog_startnote', [
                'count' => $r->start->count,
                'of' => $r->start->of,
                'course' => format_string($r->start->course, true, ['escape' => false]),
            ]) : '',
            'papers' => $papers,
            'breakdown' => array_map([self::class, 'breakdown_row'], $r->breakdown),
            'minimum' => class_progress_engine::MIN_REFERENCE,
        ];
    }

    /**
     * One student's row on the class page.
     *
     * @param stdClass $s
     * @return array
     */
    private function export_row(stdClass $s): array {
        return [
            'name' => fullname($s->user),
            'url' => (new moodle_url(self::class_url($this->report->class), ['userid' => $s->userid]))->out(false),
            'status' => $s->status === 'active' ? '' : self::str('cprog_status_' . $s->status),
            'recommended' => $s->placement
                ? ['label' => $s->placement->label, 'style' => cefr_mapper::band_style($s->placement->band)] : false,
            'placed' => $s->placed ? format_string($s->placed->course) : '-',
            'match' => self::match($s->match),
            'now' => $s->now ? format_string($s->now->course) : '-',
            'results' => array_values(array_map(
                fn($pct, $id) => $this->result($pct, isset($s->flagged[$id])),
                $s->pct,
                array_keys($s->pct)
            )),
            'total' => self::number($s->total, 2),
            'average' => self::number($s->average, 2),
            'vsstart' => self::signed($s->vsstart),
            'vsstartsub' => $s->vsstartn ? self::exams($s->vsstartn) : '',
        ];
    }

    /**
     * One student.
     *
     * @param \renderer_base $output
     * @return array
     */
    private function export_student(\renderer_base $output): array {
        $r = $this->report;
        $c = $r->class;
        $s = $this->student;
        $band = fn(?stdClass $step): string => $step
            ? (string) $this->engine->course_band($step->courseid, $c->tenantid) : '';

        $path = [];
        foreach ($s->path as $step) {
            $path[] = [
                'course' => format_string($step->course),
                'name' => format_string($step->name),
                'date' => $step->time ? userdate($step->time, get_string('strftimedate', 'langconfig'))
                    : self::str('cprog_undated'),
            ];
        }

        $exams = [];
        foreach ($r->exams as $id => $e) {
            $p = $s->papers[$id];
            $exams[] = self::exam($e) + [
                'result' => $this->result($s->pct[$id], isset($s->flagged[$id])),
                'class' => self::figure($r->papers[$id]->class, true),
                'samestart' => self::figure($p->samestart, true, true),
                'diff' => self::signed($p->diff),
                'percentile' => self::number($p->percentile, 0),
            ];
        }

        return [
            'classurl' => self::class_url($c)->out(false),
            'name' => fullname($s->user),
            'facts' => [format_string($c->name), format_string($c->cohortname), self::str('cprog_status_' . $s->status)],
            'tiles' => [
                self::tile('cprog_recommended', $s->placement->label ?? '-'),
                self::tile(
                    'cprog_placed',
                    $s->placed ? format_string($s->placed->course, true, ['escape' => false]) : '-',
                    self::match($s->match) ?: $band($s->placed)
                ),
                self::tile(
                    'cprog_now',
                    $s->now ? format_string($s->now->course, true, ['escape' => false]) : '-',
                    $band($s->now)
                ),
                self::tile('cprog_total', self::number($s->total, 2)),
                self::tile('cprog_average', self::number($s->average, 2)),
                self::tile('cprog_vsstart', self::signed($s->vsstart), $s->vsstartn ? self::exams($s->vsstartn) : ''),
            ],
            'path' => $path,
            'hasplacement' => (bool) $s->placement,
            'placement' => $s->placement ? self::placement_rows($s->placement) : [],
            'placementurl' => access::can(access::INTAKE) ? (new moodle_url(
                '/blocks/meetinghouse_admin/placement.php',
                ['cohortid' => $c->cohortid]
            ))->out(false) : '',
            'hasexams' => (bool) $r->exams,
            'chart' => $r->exams ? $this->student_chart($output) : '',
            'exams' => $exams,
            'minimum' => class_progress_engine::MIN_REFERENCE,
        ];
    }

    /**
     * The placement results behind a recommendation.
     *
     * @param stdClass $p
     * @return array[] label, result, level
     */
    private static function placement_rows(stdClass $p): array {
        $rows = [];
        $levels = \block_meetinghouse_admin\local\placement_recommendation::class;
        $name = fn(int $level): string => $level < 0 ? self::str('placement_level_unenrollable')
            : ($level === 4 ? self::str('placement_level_b2plus') : $levels::BANDS[$level]);
        if ($p->quiz) {
            $rows[] = [
                'label' => self::str('cprog_test_quiz'),
                'result' => self::str('cprog_ofvalue', ['part' => $p->quiz->raw_correct, 'whole' => $p->quiz->raw_total]),
                'level' => $name($p->quiz->mastered_level),
            ];
        }
        if ($p->writing !== null) {
            $rows[] = ['label' => self::str('cprog_test_writing'), 'result' => self::number($p->writing, 1),
                'level' => $name($levels::writing_level($p->writing))];
        }
        if ($p->speaking !== null) {
            $rows[] = ['label' => self::str('cprog_test_speaking'), 'result' => self::number($p->speaking, 1),
                'level' => $name($levels::rubric_level($p->speaking))];
        }
        foreach (['cat' => 'cprog_test_cat', 'retest' => 'cprog_test_retest'] as $field => $label) {
            $cat = $p->$field;
            if ($cat) {
                // Past the ceiling the number would read as a higher level, so only its floor is shown.
                $gse = cefr_mapper::is_above($cat->label) ? $cat->above . '+' : (string) round($cat->gse, 1);
                $rows[] = [
                    'label' => self::str($label),
                    'result' => self::str('cprog_catresult', ['gse' => $gse, 'date' => $cat->time
                        ? userdate($cat->time, get_string('strftimedate', 'langconfig')) : '-']),
                    'level' => cefr_mapper::display_label($cat->label),
                ];
            }
        }
        $rows[] = [
            'label' => self::str('cprog_recommended'),
            'result' => self::str($p->fromtests ? 'cprog_fromtests' : 'cprog_fromcat'),
            'level' => $p->label,
        ];
        return $rows;
    }

    // Charts.

    /**
     * The class beside its comparisons, or nothing when every comparison is too thin to draw.
     *
     * @param \renderer_base $output
     * @return string
     */
    private function class_chart(\renderer_base $output): string {
        $papers = $this->report->papers;
        $set = fn(string $name): array => array_map(fn($p) => $p->$name->enough ? $p->$name->mean : null, $papers);
        return $this->chart($output, array_map(fn($p) => $p->class->mean, $papers), self::str('cprog_thisclass'), [
            'earlier' => [self::str('cprog_earlier'), $set('earlier')],
            'samestart' => [self::str('cprog_samestart'), $set('samestart')],
        ]);
    }

    /**
     * The student beside the class and the students who started at the same level.
     *
     * @param \renderer_base $output
     * @return string
     */
    private function student_chart(\renderer_base $output): string {
        $class = array_map(fn($p) => $p->class->enough ? $p->class->mean : null, $this->report->papers);
        $start = array_map(fn($p) => $p->samestart->enough ? $p->samestart->mean : null, $this->student->papers);
        return $this->chart($output, $this->student->pct, fullname($this->student->user), [
            'earlier' => [self::str('cprog_classmean'), $class],
            'samestart' => [self::str('cprog_samestart'), $start],
        ]);
    }

    /**
     * A bar for each series on each exam. The chart carries its own table of the figures.
     *
     * @param \renderer_base $output
     * @param array $focus Percentages of whoever the page is about, by exam
     * @param string $label
     * @param array $others color key => [label, percentages by exam]
     * @return string Empty when there is nothing to compare
     */
    private function chart(\renderer_base $output, array $focus, string $label, array $others): string {
        $drawn = fn(array $values): bool => (bool) array_filter($values, fn($v) => $v !== null);
        $others = array_filter($others, fn($o) => $drawn($o[1]));
        if (!$drawn($focus) || !$others) {
            return '';
        }
        $chart = new \core\chart_bar();
        foreach (['focus' => [$label, $focus]] + $others as $key => [$name, $values]) {
            $series = new \core\chart_series(
                $name,
                array_values(array_map(fn($v) => $v === null ? null : round($v, 1), $values))
            );
            $series->set_color(self::COLORS[$key]);
            $chart->add_series($series);
        }
        $chart->set_labels(array_values(array_map(
            fn($e) => format_string($e->name, true, ['escape' => false]),
            $this->report->exams
        )));
        $axis = $chart->get_yaxis(0, true);
        $axis->set_min(0);
        $axis->set_label(self::str('cprog_percent'));
        return $output->render($chart);
    }

    // Small pieces.

    /**
     * Address of a class.
     *
     * @param stdClass $c
     * @return moodle_url
     */
    public static function class_url(stdClass $c): moodle_url {
        return new moodle_url(self::URL, ['groupid' => $c->groupid, 'cohortid' => $c->cohortid]);
    }

    /**
     * An exam's name with its level and weight.
     *
     * @param stdClass $e
     * @return array
     */
    private static function exam(stdClass $e): array {
        $weight = self::str('cprog_weight', format_float($e->weight, 1, true, true));
        return ['name' => format_string($e->name), 'sub' => $e->level === '' ? $weight : $e->level . ', ' . $weight];
    }

    /**
     * A headline figure.
     *
     * @param string $label String key
     * @param string $value
     * @param string $sub
     * @return array
     */
    private static function tile(string $label, string $value, string $sub = ''): array {
        return ['label' => self::str($label), 'value' => $value, 'sub' => $sub];
    }

    /**
     * A row of the table by cohort and class.
     *
     * @param stdClass $row
     * @return array
     */
    private static function breakdown_row(stdClass $row): array {
        $tag = '';
        if ($row->focal) {
            $tag = self::str($row->class ? 'cprog_thisclass' : 'cprog_thiscohort');
        } else if ($row->earlier) {
            $tag = self::str('cprog_tag_earlier');
        }
        return [
            'iscohort' => $row->class === null,
            'name' => format_string($row->class->name ?? $row->cohort->name),
            'url' => $row->class && !$row->focal ? self::class_url($row->class)->out(false) : '',
            'tag' => $tag,
            'focal' => $row->focal && $row->class,
            'cells' => array_values(array_map(fn($d) => self::figure($d, true), $row->cells)),
        ];
    }

    /**
     * Data for the figure partial.
     *
     * @param stdClass $d
     * @param bool $guard Hide the figure when too few students stand behind it
     * @param bool $range Show the middle half too
     * @return array
     */
    private static function figure(stdClass $d, bool $guard, bool $range = false): array {
        return [
            'none' => $d->n === 0,
            'few' => $guard && !$d->enough,
            'value' => self::number($d->mean, 1),
            'range' => $range && $d->n ? self::str(
                'cprog_range',
                ['low' => format_float($d->p25, 0), 'high' => format_float($d->p75, 0)]
            ) : '',
            'n' => $d->n,
        ];
    }

    /**
     * How far one group's mean stands from another's, when both are large enough to say.
     *
     * @param stdClass $a
     * @param stdClass $b
     * @return string
     */
    private static function difference(stdClass $a, stdClass $b): string {
        return self::signed($a->enough && $b->enough ? $a->mean - $b->mean : null);
    }

    /**
     * A student's result, marked when it is at risk.
     *
     * @param float|null $pct
     * @param bool $flagged Under an academic integrity flag
     * @return array value, low, flagged
     */
    private function result(?float $pct, bool $flagged): array {
        return ['value' => self::number($pct, 1), 'low' => $pct !== null && $pct < $this->risk, 'flagged' => $flagged];
    }

    /**
     * Placement against the recommendation in words.
     *
     * @param int|null $match
     * @return string Empty when they agree or cannot be compared
     */
    private static function match(?int $match): string {
        if (!$match) {
            return '';
        }
        $key = $match > 0 ? 'cprog_match_above' : 'cprog_match_below';
        return self::str(abs($match) === 1 ? $key . 'one' : $key, abs($match));
    }

    /**
     * A count of exams.
     *
     * @param int $n
     * @return string
     */
    private static function exams(int $n): string {
        return $n === 1 ? self::str('cprog_oneexam') : self::str('cprog_nexams', $n);
    }

    /**
     * A number in the reader's format, a dash for none.
     *
     * @param float|null $value
     * @param int $places
     * @return string
     */
    private static function number(?float $value, int $places): string {
        return $value === null ? '-' : format_float($value, $places);
    }

    /**
     * A difference in points with its sign, a dash for none.
     *
     * @param float|null $value
     * @return string
     */
    private static function signed(?float $value): string {
        return ($value !== null && round($value, 1) > 0 ? '+' : '') . self::number($value, 1);
    }

    /**
     * One of the block's strings.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'block_meetinghouse_admin', $a);
    }

    // Download.

    /**
     * The class as a table: a heading row, then a row for each student. Numbers are left in plain form.
     *
     * @return array[]
     */
    public function csv_rows(): array {
        $r = $this->report;
        $c = $r->class;
        $num = fn(?float $v, int $places = 2) => $v === null ? '' : round($v, $places);
        $name = fn(?string $text): string => format_string((string) $text, true, ['escape' => false]);

        $head = [get_string('firstname'), get_string('lastname'), self::str('cprog_status'), self::str('cprog_recommended'),
            self::str('cprog_csv_source'), self::str('cprog_placed'), self::str('cprog_csv_placedlevel'),
            self::str('cprog_csv_match'), self::str('cprog_now'), self::str('cprog_path')];
        foreach ($r->exams as $e) {
            $head[] = self::str('cprog_csv_exam', $name($e->name));
        }
        array_push(
            $head,
            self::str('cprog_total'),
            self::str('cprog_average'),
            self::str('cprog_vsstart'),
            self::str('cprog_csv_compared')
        );

        $rows = [$head];
        foreach ($r->students as $s) {
            $path = array_map(fn($step) => $name($step->course) . ' / ' . $name($step->name)
                . ($step->time ? ' ' . userdate($step->time, '%Y-%m-%d') : ''), $s->path);
            $row = [
                $s->user->firstname,
                $s->user->lastname,
                self::str('cprog_status_' . $s->status),
                $s->placement->label ?? '',
                $s->placement ? self::str($s->placement->fromtests ? 'cprog_fromtests' : 'cprog_fromcat') : '',
                $name($s->placed->course ?? ''),
                $s->placed ? (string) $this->engine->course_band($s->placed->courseid, $c->tenantid) : '',
                $s->match ?? '',
                $name($s->now->course ?? ''),
                implode(' > ', $path),
            ];
            foreach ($s->pct as $pct) {
                $row[] = $num($pct);
            }
            array_push($row, $num($s->total), $num($s->average), $num($s->vsstart), $s->vsstartn);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Send the class table as a CSV file and stop.
     */
    public function send_csv(): void {
        // Not csv_export_writer: it puts an apostrophe before every value starting with '-',
        // which turns a negative difference into text.
        $filename = clean_filename('class-progress-' . $this->report->class->name . '-' . userdate(time(), '%Y%m%d') . '.csv');
        \core\session\manager::write_close();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, must-revalidate, max-age=0');
        $out = fopen('php://output', 'w');
        // The byte order mark is what makes a spreadsheet read accented names correctly.
        fwrite($out, "\xEF\xBB\xBF");
        foreach ($this->csv_rows() as $row) {
            fputcsv($out, array_map([self::class, 'csv_cell'], $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /**
     * One cell: numbers stay raw; text a spreadsheet would run as a formula is held as text.
     *
     * @param mixed $value
     * @return string
     */
    private static function csv_cell($value): string {
        $value = (string) $value;
        if ($value !== '' && !is_numeric($value) && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'" . $value;
        }
        return $value;
    }
}
