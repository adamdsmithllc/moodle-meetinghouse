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

namespace mod_mhcat\irt;

/**
 * Expected a posteriori (EAP) ability estimator on a fixed grid.
 *
 * EAP has no iteration that can fail, gives a finite estimate for all-right
 * and all-wrong patterns, and its standard error is the posterior standard
 * deviation, read straight off the grid. The prior is wide (SD 3, thirty GSE
 * points) so that it pulls results at the floor and the ceiling of the scale
 * by about one GSE point rather than two.
 *
 * Pure computation: no database access, so the simulation harness runs the
 * same code as a live sitting.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class ability_estimator {
    /** Lowest grid point. */
    public const GRID_MIN = -5.0;

    /** Grid step. */
    public const GRID_STEP = 0.05;

    /** Number of grid points (-5 to +5). */
    public const GRID_POINTS = 201;

    /** @var float */
    private float $mintheta;

    /** @var float */
    private float $maxtheta;

    /** @var float[] Log prior at each grid point. */
    private array $logprior = [];

    /** @var float[] Grid points. */
    private static array $grid = [];

    /**
     * Constructor.
     *
     * @param float $mintheta Lowest reported estimate.
     * @param float $maxtheta Highest reported estimate.
     * @param float $priormean Prior mean (0 is GSE 50).
     * @param float $priorsd Prior standard deviation in logits.
     */
    public function __construct(
        float $mintheta = -4.0,
        float $maxtheta = 4.0,
        float $priormean = 0.0,
        float $priorsd = 3.0
    ) {
        $this->mintheta = $mintheta;
        $this->maxtheta = $maxtheta;
        $var = max(1e-6, $priorsd * $priorsd);
        foreach (self::grid() as $k => $t) {
            $this->logprior[$k] = -(($t - $priormean) ** 2) / (2.0 * $var);
        }
    }

    /**
     * The grid points.
     *
     * @return float[]
     */
    public static function grid(): array {
        if (!self::$grid) {
            for ($k = 0; $k < self::GRID_POINTS; $k++) {
                self::$grid[$k] = self::GRID_MIN + $k * self::GRID_STEP;
            }
        }
        return self::$grid;
    }

    /**
     * A log-likelihood array of zeros, one per grid point.
     *
     * @return float[]
     */
    public static function empty_loglik(): array {
        return array_fill(0, self::GRID_POINTS, 0.0);
    }

    /**
     * Add one scored response to a log-likelihood array.
     *
     * @param float[] $ll Log-likelihood per grid point, updated in place.
     * @param float $a
     * @param float $b
     * @param float $c
     * @param int $response 1 right, 0 wrong.
     */
    public static function add_response(array &$ll, float $a, float $b, float $c, int $response): void {
        foreach (self::grid() as $k => $t) {
            $p = model_3pl::probability($t, $a, $b, $c);
            $p = max(1e-10, min(1.0 - 1e-10, $p));
            $ll[$k] += $response ? log($p) : log(1.0 - $p);
        }
    }

    /**
     * Estimate ability from responses.
     *
     * @param array $responses Each ['a' => float, 'b' => float, 'c' => float, 'response' => 0|1].
     * @param float $unused Kept for callers of the earlier signature; EAP needs no start value.
     * @return array ['theta' => float, 'se' => float, 'method' => 'eap'].
     */
    public function estimate(array $responses, float $unused = 0.0): array {
        $ll = self::empty_loglik();
        foreach ($responses as $r) {
            self::add_response($ll, (float) $r['a'], (float) $r['b'], (float) $r['c'], (int) $r['response']);
        }
        return $this->estimate_from_loglik($ll);
    }

    /**
     * Posterior mean and standard deviation from a log-likelihood array.
     *
     * @param float[] $ll
     * @return array ['theta' => float, 'se' => float, 'method' => 'eap'].
     */
    public function estimate_from_loglik(array $ll): array {
        $grid = self::grid();
        $max = -INF;
        $lp = [];
        foreach ($grid as $k => $t) {
            $lp[$k] = $ll[$k] + $this->logprior[$k];
            if ($lp[$k] > $max) {
                $max = $lp[$k];
            }
        }
        $sw = 0.0;
        $st = 0.0;
        $st2 = 0.0;
        foreach ($grid as $k => $t) {
            $w = exp($lp[$k] - $max);
            $sw += $w;
            $st += $w * $t;
            $st2 += $w * $t * $t;
        }
        $mean = $st / $sw;
        $var = max(0.0, $st2 / $sw - $mean * $mean);
        $theta = max($this->mintheta, min($this->maxtheta, $mean));
        return ['theta' => $theta, 'se' => sqrt($var), 'method' => 'eap'];
    }
}
