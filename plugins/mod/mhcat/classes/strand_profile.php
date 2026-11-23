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

namespace mod_mhcat;

use mod_mhcat\irt\ability_estimator;
use mod_mhcat\irt\model_3pl;

/**
 * Per-strand rows of an attempt: the strand check and a strand-only estimate.
 *
 * For each strand with at least MIN_CHECK scored answers: O = right answers,
 * E = sum of P at the overall estimate, V = sum of P(1 - P), z = (O - E) / sqrt(V);
 * z <= -2 reads lower, z >= 2 higher, anything between in line. Counts are of
 * scored answers, because rapid answers left out of the level would otherwise
 * drag the check toward chance. The rows are stored whether or not the strand
 * check is shown, because the calibration reads them.
 *
 * Pure computation: no database access.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class strand_profile {
    /** Fewest scored answers on a strand for the check to say anything. */
    public const MIN_CHECK = 8;

    /** The |z| at which a strand is marked. */
    public const Z_LIMIT = 2.0;

    /**
     * Compute the strand rows.
     *
     * @param array $responses Each array or object with strand, a, b, c, correct, scored.
     * @param float $theta Overall estimate.
     * @param float $mintheta
     * @param float $maxtheta
     * @param string[] $order Strand codes in quota order, so rows come out in that order.
     * @param string|null $bound 'floor' or 'ceiling' when the overall estimate sits at that end of the scale (see bound()).
     * @return array[] code => [strand, answered, correct, expected, variance, zscore, checkflag, theta, se]
     */
    public static function compute(
        array $responses,
        float $theta,
        float $mintheta = -4.0,
        float $maxtheta = 4.0,
        array $order = [],
        ?string $bound = null
    ): array {
        $groups = [];
        foreach ($order as $code) {
            $groups[$code] = [];
        }
        foreach ($responses as $r) {
            $r = (array) $r;
            if (isset($r['scored']) && !(int) $r['scored']) {
                continue;
            }
            $code = (string) ($r['strand'] ?? '');
            $groups[$code][] = $r;
        }
        $estimator = new ability_estimator($mintheta, $maxtheta);
        $rows = [];
        foreach ($groups as $code => $list) {
            $o = 0;
            $e = 0.0;
            $v = 0.0;
            $ll = ability_estimator::empty_loglik();
            foreach ($list as $r) {
                $a = (float) $r['a'];
                $b = (float) $r['b'];
                $c = (float) $r['c'];
                $p = model_3pl::probability($theta, $a, $b, $c);
                $o += (int) $r['correct'];
                $e += $p;
                $v += $p * (1.0 - $p);
                ability_estimator::add_response($ll, $a, $b, $c, (int) $r['correct']);
            }
            $n = count($list);
            $z = $v > 0 ? ($o - $e) / sqrt($v) : null;
            if ($n < self::MIN_CHECK || $z === null) {
                $flag = 'toofew';
            } else if ($z <= -self::Z_LIMIT && $bound !== 'floor') {
                $flag = 'lower';
            } else if ($z >= self::Z_LIMIT && $bound !== 'ceiling') {
                $flag = 'higher';
            } else {
                $flag = 'inline';
            }
            $est = $n > 0 ? $estimator->estimate_from_loglik($ll) : null;
            $rows[$code] = [
                'strand'    => (string) $code,
                'answered'  => $n,
                'correct'   => $o,
                'expected'  => round($e, 4),
                'variance'  => round($v, 4),
                'zscore'    => $z === null ? null : round($z, 4),
                'checkflag' => $flag,
                'theta'     => $est ? round($est['theta'], 4) : null,
                'se'        => $est ? round($est['se'], 4) : null,
            ];
        }
        return $rows;
    }

    /**
     * Which end of the scale, if any, holds the overall estimate.
     *
     * At the floor the overall estimate is held up by the scale's end, so every
     * strand's expected count is too high and a strand at chance would read
     * lower although nothing differs between strands; the ceiling mirrors this.
     *
     * @param float $theta Overall estimate.
     * @param float $mintheta
     * @param float $maxtheta
     * @param array|null $placement From cefr_mapper::get_placement(), when known.
     * @return string|null 'floor', 'ceiling' or null
     */
    public static function bound(float $theta, float $mintheta, float $maxtheta, ?array $placement = null): ?string {
        $edge = 0.05;
        if ($theta <= $mintheta + $edge) {
            return 'floor';
        }
        if ($theta >= $maxtheta - $edge) {
            return 'ceiling';
        }
        $sub = (string) ($placement['cefr_sub'] ?? '');
        $labels = \local_meetinghouse_core\cefr_mapper::all_labels();
        if ($sub !== '' && $labels && $sub === reset($labels)) {
            return 'floor';
        }
        return null;
    }
}
