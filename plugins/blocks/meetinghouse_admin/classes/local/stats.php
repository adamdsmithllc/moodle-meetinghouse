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

namespace block_meetinghouse_admin\local;

/**
 * Statistics for the cohort psychometrics page.
 *
 * Every method answers null, never a number, when the data cannot carry the
 * figure: too few cases, or a column in which everyone has the same value.
 * Arrays are keyed by user id and matched on the key, so a student missing
 * from one column drops out of a pair instead of shifting everybody else.
 *
 * Exams differ in difficulty and classes differ in level, so scores are only
 * ever compared inside a set of students who sat the same exams. The methods
 * that take $sets work on the deviations from each set's own mean and pay one
 * degree of freedom for each set; with one set they are the ordinary textbook
 * figures.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class stats {
    /**
     * Arithmetic mean.
     *
     * @param float[] $values
     * @return float|null
     */
    public static function mean(array $values): ?float {
        return $values ? array_sum($values) / count($values) : null;
    }

    /**
     * Median.
     *
     * @param float[] $values
     * @return float|null
     */
    public static function median(array $values): ?float {
        if (!$values) {
            return null;
        }
        sort($values);
        $mid = intdiv(count($values), 2);
        return count($values) % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /**
     * Sample standard deviation (n - 1).
     *
     * @param float[] $values
     * @return float|null null under two values
     */
    public static function sd(array $values): ?float {
        if (count($values) < 2) {
            return null;
        }
        return sqrt(self::sum_products(self::centered($values)) / (count($values) - 1));
    }

    /**
     * Deviations from the mean, exactly zero when every value is the same.
     * Without that, rounding in the mean leaves a column of equal decimals a
     * tiny spread, and a tiny spread reads as a real one once divided by.
     *
     * @param float[] $values
     * @return float[] same keys
     */
    private static function centered(array $values): array {
        if (!$values) {
            return [];
        }
        if (max($values) - min($values) <= 1e-9 * max(1.0, abs(max($values)))) {
            return array_fill_keys(array_keys($values), 0.0);
        }
        $mean = array_sum($values) / count($values);
        return array_map(fn($v) => $v - $mean, $values);
    }

    /**
     * Sum of products of two columns, or of squares of one.
     *
     * @param float[] $a
     * @param float[]|null $b same keys as $a; null for $a itself
     * @return float
     */
    private static function sum_products(array $a, ?array $b = null): float {
        $sum = 0.0;
        foreach ($a as $key => $value) {
            $sum += $value * ($b === null ? $value : $b[$key]);
        }
        return $sum;
    }

    /**
     * Students present in every column, by set, sets under the minimum dropped.
     *
     * @param array[] $columns each userid => float
     * @param array $sets userid => set key
     * @param int $minset fewest students a set needs to be used
     * @return array set key => userid[]
     */
    private static function cases(array $columns, array $sets, int $minset): array {
        $cases = [];
        foreach ($sets as $userid => $set) {
            foreach ($columns as $column) {
                if (!isset($column[$userid])) {
                    continue 2;
                }
            }
            $cases[$set][] = $userid;
        }
        return array_filter($cases, fn($ids) => count($ids) >= max(2, $minset));
    }

    /**
     * One column as deviations from each set's mean.
     *
     * @param float[] $column userid => value
     * @param array $cases from cases()
     * @return float[] userid => deviation
     */
    private static function within(array $column, array $cases): array {
        $out = [];
        foreach ($cases as $ids) {
            $values = [];
            foreach ($ids as $userid) {
                $values[$userid] = (float) $column[$userid];
            }
            $out += self::centered($values);
        }
        return $out;
    }

    /**
     * Correlation of two columns inside the sets, with its test and interval.
     *
     * The test has n - (number of sets) - 1 degrees of freedom and the interval
     * is Fisher's, with the same allowance for the sets.
     *
     * @param float[] $x userid => value
     * @param float[] $y userid => value
     * @param array $sets userid => set key
     * @param int $minset fewest students a set needs to be used
     * @return \stdClass n, sets, df, r, p, low, high, sdx (SD of x inside the sets), sdxall (SD of the same
     *     students' x over all sets); r, p, low and high are null when the data cannot carry them
     */
    public static function correlation(array $x, array $y, array $sets, int $minset = 2): \stdClass {
        $cases = self::cases([$x, $y], $sets, $minset);
        $dx = self::within($x, $cases);
        $dy = self::within($y, $cases);
        $n = count($dx);
        $k = count($cases);
        $out = (object) ['n' => $n, 'sets' => $k, 'df' => $n - $k - 1, 'r' => null, 'p' => null,
            'low' => null, 'high' => null, 'sdx' => null, 'sdxall' => self::sd(array_intersect_key($x, $dx))];
        $sxx = self::sum_products($dx);
        $syy = self::sum_products($dy);
        if ($n > $k) {
            $out->sdx = sqrt($sxx / ($n - $k));
        }
        if ($out->df < 1 || $sxx <= 0.0 || $syy <= 0.0) {
            return $out;
        }
        $out->r = max(-1.0, min(1.0, self::sum_products($dx, $dy) / sqrt($sxx * $syy)));
        $unexplained = 1.0 - $out->r * $out->r;
        if ($unexplained < 1e-12) {
            $out->p = 0.0;
            $out->low = $out->high = $out->r;
            return $out;
        }
        $out->p = self::t_two_tailed($out->r * sqrt($out->df / $unexplained), $out->df);
        if ($out->df > 1) {
            $z = atanh($out->r);
            $margin = 1.959963984540054 / sqrt($out->df - 1);
            $out->low = tanh($z - $margin);
            $out->high = tanh($z + $margin);
        }
        return $out;
    }

    /**
     * Rank correlation inside the sets: correlation() on each student's rank in
     * their set. Ranks are put on a 0 to 1 scale so a large set does not count
     * for more than its number of students. With one set it is Spearman's rho.
     *
     * @param float[] $x userid => value
     * @param float[] $y userid => value
     * @param array $sets userid => set key
     * @param int $minset fewest students a set needs to be used
     * @return float|null
     */
    public static function rank_correlation(array $x, array $y, array $sets, int $minset = 2): ?float {
        $rankx = [];
        $ranky = [];
        foreach (self::cases([$x, $y], $sets, $minset) as $ids) {
            $keys = array_flip($ids);
            foreach (self::ranks(array_intersect_key($x, $keys)) as $userid => $rank) {
                $rankx[$userid] = $rank / (count($ids) + 1);
            }
            foreach (self::ranks(array_intersect_key($y, $keys)) as $userid => $rank) {
                $ranky[$userid] = $rank / (count($ids) + 1);
            }
        }
        return self::correlation($rankx, $ranky, $sets, $minset)->r;
    }

    /**
     * Ranks from 1, tied values sharing the middle of the ranks they take up.
     *
     * @param float[] $values
     * @return float[] same keys
     */
    public static function ranks(array $values): array {
        asort($values);
        $keys = array_keys($values);
        $sorted = array_values($values);
        $n = count($sorted);
        $ranks = [];
        for ($i = 0; $i < $n; $i = $j) {
            $j = $i + 1;
            while ($j < $n && $sorted[$j] == $sorted[$i]) {
                $j++;
            }
            for ($m = $i; $m < $j; $m++) {
                $ranks[$keys[$m]] = ($i + 1 + $j) / 2;
            }
        }
        return $ranks;
    }

    /**
     * Straight-line prediction of y from x with one slope and a level of its own
     * for each set, and how far each student fell from it.
     *
     * A student's own result pulls the line toward itself, so the test of each
     * student (t, p) and the honest size of a miss (loo) are computed as if the
     * line had been fitted without that student.
     *
     * @param float[] $x userid => value
     * @param float[] $y userid => value
     * @param array $sets userid => set key
     * @param int $minset fewest students a set needs to be used
     * @return \stdClass|null n, sets, df, slope, se (residual SD), r2, cases: userid => predicted, residual,
     *     loo (residual when the student is left out), base (the same with the set mean as the prediction), t, p
     */
    public static function regression(array $x, array $y, array $sets, int $minset = 2): ?\stdClass {
        $cases = self::cases([$x, $y], $sets, $minset);
        $dx = self::within($x, $cases);
        $dy = self::within($y, $cases);
        $n = count($dx);
        $df = $n - count($cases) - 1;
        $sxx = self::sum_products($dx);
        if ($df < 2 || $sxx <= 0.0) {
            return null;
        }
        $slope = self::sum_products($dx, $dy) / $sxx;
        $syy = self::sum_products($dy);
        $sse = 0.0;
        $rows = [];
        foreach ($cases as $ids) {
            $size = count($ids);
            foreach ($ids as $userid) {
                $residual = $dy[$userid] - $slope * $dx[$userid];
                $sse += $residual * $residual;
                $rows[$userid] = (object) [
                    'predicted' => $y[$userid] - $residual,
                    'residual' => $residual,
                    'leverage' => 1 / $size + $dx[$userid] ** 2 / $sxx,
                    'base' => $dy[$userid] * $size / ($size - 1),
                ];
            }
        }
        foreach ($rows as $row) {
            $row->loo = $row->t = $row->p = null;
            $free = 1.0 - $row->leverage;
            if ($free < 1e-9) {
                continue;
            }
            $row->loo = $row->residual / $free;
            $variance = ($sse - $row->residual ** 2 / $free) / ($df - 1);
            if ($variance > 1e-9 * max($syy, 1e-9)) {
                $row->t = $row->residual / sqrt($variance * $free);
                $row->p = self::t_two_tailed($row->t, $df - 1);
            }
        }
        return (object) ['n' => $n, 'sets' => count($cases), 'df' => $df, 'slope' => $slope, 'se' => sqrt($sse / $df),
            'r2' => $syy > 0.0 ? 1.0 - $sse / $syy : null, 'cases' => $rows];
    }

    /**
     * Two predictors of y at once, inside the sets: what each adds once the
     * other is known.
     *
     * @param float[] $x1 userid => value
     * @param float[] $x2 userid => value
     * @param float[] $y userid => value
     * @param array $sets userid => set key
     * @param int $minset fewest students a set needs to be used
     * @return \stdClass n, sets, df and, null when the data cannot carry them, beta1, beta2 (standardized
     *     weights), b1, b2 (points of y for a point of x), p1, p2, r2, r12 (the predictors' own correlation)
     */
    public static function two_predictors(array $x1, array $x2, array $y, array $sets, int $minset = 2): \stdClass {
        $cases = self::cases([$x1, $x2, $y], $sets, $minset);
        $d1 = self::within($x1, $cases);
        $d2 = self::within($x2, $cases);
        $dy = self::within($y, $cases);
        $out = (object) ['n' => count($dy), 'sets' => count($cases), 'df' => count($dy) - count($cases) - 2,
            'beta1' => null, 'beta2' => null, 'b1' => null, 'b2' => null, 'p1' => null, 'p2' => null,
            'r2' => null, 'r12' => null];
        $s11 = self::sum_products($d1);
        $s22 = self::sum_products($d2);
        $syy = self::sum_products($dy);
        if ($out->df < 1 || $s11 <= 0.0 || $s22 <= 0.0 || $syy <= 0.0) {
            return $out;
        }
        $s12 = self::sum_products($d1, $d2);
        $out->r12 = $s12 / sqrt($s11 * $s22);
        $separate = 1.0 - $out->r12 ** 2;
        // Predictors that are copies of each other cannot be told apart.
        if ($separate < 1e-9) {
            return $out;
        }
        $s1y = self::sum_products($d1, $dy);
        $s2y = self::sum_products($d2, $dy);
        $det = $s11 * $s22 * $separate;
        $out->b1 = ($s22 * $s1y - $s12 * $s2y) / $det;
        $out->b2 = ($s11 * $s2y - $s12 * $s1y) / $det;
        $out->beta1 = $out->b1 * sqrt($s11 / $syy);
        $out->beta2 = $out->b2 * sqrt($s22 / $syy);
        $sse = max(0.0, $syy - $out->b1 * $s1y - $out->b2 * $s2y);
        $out->r2 = 1.0 - $sse / $syy;
        if ($sse > 1e-12 * $syy) {
            $variance = $sse / $out->df;
            $out->p1 = self::t_two_tailed($out->b1 / sqrt($variance / ($s11 * $separate)), $out->df);
            $out->p2 = self::t_two_tailed($out->b2 / sqrt($variance / ($s22 * $separate)), $out->df);
        }
        return $out;
    }

    /**
     * Each student's line through a series of exams, against the other students
     * who sat the same series.
     *
     * Scores enter as distance from the set's average on each exam, so a hard
     * paper does not read as everybody declining. A line through three or four
     * points has almost nothing to estimate its own error from, so the error is
     * estimated once from all the students' lines together.
     *
     * @param array $series set key => userid => scores in exam order, every student of a set with the same count
     * @param int $minset fewest students a set needs to be used
     * @param int $minexams fewest exams a set needs to be used
     * @return \stdClass n, df, se (scatter around a line), lines: userid => slope, p, next, low, high (the next
     *     exam against the set's average with its 95 percent range); p, low and high null when df is 0
     */
    public static function trends(array $series, int $minset, int $minexams = 3): \stdClass {
        $lines = [];
        $sse = 0.0;
        $df = 0;
        foreach ($series as $students) {
            $n = count($students);
            $m = $n ? count(reset($students)) : 0;
            if ($n < max(2, $minset) || $m < max(3, $minexams)) {
                continue;
            }
            $students = array_map('array_values', $students);
            $average = [];
            for ($j = 0; $j < $m; $j++) {
                $average[$j] = array_sum(array_column($students, $j)) / $n;
            }
            $middle = ($m - 1) / 2;
            $sxx = $m * ($m * $m - 1) / 12;
            // The part of a student's error that the set's own average does not already hold.
            $share = 1 - 1 / $n;
            foreach ($students as $userid => $scores) {
                $level = 0.0;
                $slope = 0.0;
                foreach ($scores as $j => $score) {
                    $level += ($score - $average[$j]) / $m;
                    $slope += ($score - $average[$j]) * ($j - $middle) / $sxx;
                }
                foreach ($scores as $j => $score) {
                    $sse += ($score - $average[$j] - $level - $slope * ($j - $middle)) ** 2;
                }
                $lines[$userid] = (object) [
                    'slope' => $slope,
                    'next' => $level + $slope * ($m - $middle),
                    'slopevar' => $share / $sxx,
                    'nextvar' => $share * (1 + 1 / $m + ($m - $middle) ** 2 / $sxx),
                    'p' => null, 'low' => null, 'high' => null,
                ];
            }
            $df += ($n - 1) * ($m - 2);
        }
        $se = $df > 0 ? sqrt($sse / $df) : null;
        if ($se !== null && $se > 1e-9) {
            $reach = self::t_critical($df) * $se;
            foreach ($lines as $line) {
                $line->p = self::t_two_tailed($line->slope / ($se * sqrt($line->slopevar)), $df);
                $line->low = $line->next - $reach * sqrt($line->nextvar);
                $line->high = $line->next + $reach * sqrt($line->nextvar);
            }
        }
        foreach ($lines as $line) {
            unset($line->slopevar, $line->nextvar);
        }
        return (object) ['n' => count($lines), 'df' => $df, 'se' => $se, 'lines' => $lines];
    }

    /**
     * Holm's adjustment: p values raised to allow for how many were looked at,
     * so that under 5 in 100 such tables hold even one false finding.
     *
     * @param array $pvalues key => float|null; nulls are not counted as tests
     * @return array same keys
     */
    public static function holm(array $pvalues): array {
        $tested = array_filter($pvalues, fn($p) => $p !== null);
        asort($tested);
        $left = count($tested);
        $floor = 0.0;
        foreach ($tested as $key => $p) {
            $floor = max($floor, min(1.0, $p * $left--));
            $pvalues[$key] = $floor;
        }
        return $pvalues;
    }

    /**
     * Correlation expected in the whole group, from the one seen among students
     * already sorted on the predictor (Thorndike's case 2).
     *
     * @param float|null $r seen in the sorted, narrower group
     * @param float|null $sdnarrow SD of the predictor there
     * @param float|null $sdwide SD of the predictor in the whole group
     * @return float|null null unless the group really is narrower
     */
    public static function range_corrected(?float $r, ?float $sdnarrow, ?float $sdwide): ?float {
        if ($r === null || !$sdnarrow || !$sdwide || $sdwide <= $sdnarrow) {
            return null;
        }
        $u = $sdwide / $sdnarrow;
        return $r * $u / sqrt(1 + $r * $r * ($u * $u - 1));
    }

    /**
     * Cronbach's alpha of a total made of parts, over students with every part.
     *
     * @param array $rows userid => part key => what the part adds to the total, weight included
     * @return \stdClass n (students with every part), alpha, sd (of the total), sem (standard error of the
     *     total); alpha is null under two parts or with no spread, and sem also when alpha is not above zero
     */
    public static function alpha(array $rows): \stdClass {
        $parts = [];
        foreach ($rows as $row) {
            $parts += $row;
        }
        $k = count($parts);
        $rows = array_filter($rows, fn($row) => count($row) === $k);
        $out = (object) ['n' => count($rows), 'alpha' => null, 'sd' => self::sd(array_map('array_sum', $rows)),
            'sem' => null];
        if ($k < 2 || !$out->sd) {
            return $out;
        }
        $partvariance = 0.0;
        foreach (array_keys($parts) as $part) {
            $partvariance += self::sd(array_column($rows, $part)) ** 2;
        }
        $out->alpha = $k / ($k - 1) * (1 - $partvariance / $out->sd ** 2);
        if ($out->alpha > 0) {
            $out->sem = $out->sd * sqrt(max(0.0, 1 - $out->alpha));
        }
        return $out;
    }

    /**
     * Share of two normal curves that lies on top of each other, 0 to 1.
     *
     * @param float|null $m1
     * @param float|null $s1
     * @param float|null $m2
     * @param float|null $s2
     * @return float|null null unless both have some spread
     */
    public static function overlap(?float $m1, ?float $s1, ?float $m2, ?float $s2): ?float {
        if ($m1 === null || $m2 === null || !$s1 || !$s2) {
            return null;
        }
        $low = min($m1 - 8 * $s1, $m2 - 8 * $s2);
        $high = max($m1 + 8 * $s1, $m2 + 8 * $s2);
        $steps = max(2000, (int) ceil(20 * ($high - $low) / min($s1, $s2)));
        $width = ($high - $low) / $steps;
        $area = 0.0;
        for ($i = 0; $i < $steps; $i++) {
            $at = $low + ($i + 0.5) * $width;
            $area += min(
                exp(-0.5 * (($at - $m1) / $s1) ** 2) / $s1,
                exp(-0.5 * (($at - $m2) / $s2) ** 2) / $s2
            );
        }
        return min(1.0, $area * $width / sqrt(2 * M_PI));
    }

    /**
     * Chance of a Student t at least this far from zero, either side.
     *
     * @param float $t
     * @param int $df
     * @return float|null
     */
    public static function t_two_tailed(float $t, int $df): ?float {
        return $df < 1 ? null : self::incomplete_beta($df / 2, 0.5, $df / ($df + $t * $t));
    }

    /**
     * The t beyond which 5 percent lie, both sides together.
     *
     * @param int $df
     * @return float|null
     */
    public static function t_critical(int $df): ?float {
        if ($df < 1) {
            return null;
        }
        $low = 1.0;
        $high = 13.0;
        for ($i = 0; $i < 60; $i++) {
            $mid = ($low + $high) / 2;
            if (self::t_two_tailed($mid, $df) > 0.05) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }
        return ($low + $high) / 2;
    }

    /**
     * Regularized incomplete beta function, by its continued fraction (Lentz).
     *
     * @param float $a
     * @param float $b
     * @param float $x
     * @return float
     */
    private static function incomplete_beta(float $a, float $b, float $x): float {
        if ($x <= 0.0 || $x >= 1.0) {
            return $x <= 0.0 ? 0.0 : 1.0;
        }
        // The fraction converges fast only on this side of the mean; the other side is its complement.
        if ($x > ($a + 1) / ($a + $b + 2)) {
            return 1.0 - self::incomplete_beta($b, $a, 1.0 - $x);
        }
        $front = exp(self::log_gamma($a + $b) - self::log_gamma($a) - self::log_gamma($b)
            + $a * log($x) + $b * log(1.0 - $x)) / $a;
        $tiny = 1e-300;
        $c = 1.0;
        $d = 1.0 - ($a + $b) * $x / ($a + 1);
        $d = 1.0 / (abs($d) < $tiny ? $tiny : $d);
        $fraction = $d;
        for ($m = 1; $m <= 500; $m++) {
            $before = $fraction;
            $even = $m * ($b - $m) * $x / (($a + 2 * $m - 1) * ($a + 2 * $m));
            $odd = -($a + $m) * ($a + $b + $m) * $x / (($a + 2 * $m) * ($a + 2 * $m + 1));
            foreach ([$even, $odd] as $term) {
                $d = 1.0 + $term * $d;
                $d = 1.0 / (abs($d) < $tiny ? $tiny : $d);
                $c = 1.0 + $term / $c;
                $c = abs($c) < $tiny ? $tiny : $c;
                $fraction *= $c * $d;
            }
            if (abs($fraction - $before) < 1e-14 * abs($fraction)) {
                break;
            }
        }
        return $front * $fraction;
    }

    /**
     * Natural logarithm of the gamma function (Lanczos), which PHP does not have.
     *
     * @param float $x above zero
     * @return float
     */
    private static function log_gamma(float $x): float {
        $sum = 1.000000000190015;
        foreach (
            [76.18009172947146, -86.50532032941677, 24.01409824083091, -1.231739572450155,
            0.1208650973866179e-2, -0.5395239384953e-5] as $i => $coefficient
        ) {
            $sum += $coefficient / ($x + $i + 1);
        }
        $base = $x + 5.5;
        return ($x + 0.5) * log($base) - $base + log(2.5066282746310005 * $sum / $x);
    }
}
