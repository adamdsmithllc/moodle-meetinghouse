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
 * Three-Parameter Logistic (3PL) IRT Model.
 *
 * P(theta) = c + (1 - c) / (1 + exp(-a * (theta - b)))
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class model_3pl {
    /**
     * Calculate the probability of a correct response.
     *
     * @param float $theta Ability estimate.
     * @param float $a Discrimination parameter.
     * @param float $b Difficulty parameter.
     * @param float $c Guessing (pseudo-chance) parameter.
     * @return float Probability [c, 1.0].
     */
    public static function probability(float $theta, float $a, float $b, float $c): float {
        $exponent = -$a * ($theta - $b);
        // Clamp to prevent overflow.
        $exponent = max(-40.0, min(40.0, $exponent));
        return $c + (1.0 - $c) / (1.0 + exp($exponent));
    }

    /**
     * Calculate Fisher Information at a given theta.
     *
     * I(theta) = a^2 * (P - c)^2 * (1 - P) / ((1 - c)^2 * P)
     *
     * @param float $theta Ability estimate.
     * @param float $a Discrimination parameter.
     * @param float $b Difficulty parameter.
     * @param float $c Guessing parameter.
     * @return float Fisher information value.
     */
    public static function information(float $theta, float $a, float $b, float $c): float {
        $p = self::probability($theta, $a, $b, $c);
        if ($p <= 0.0 || $c >= 1.0) {
            return 0.0;
        }
        return ($a * $a) * (($p - $c) ** 2) * (1.0 - $p) / (((1.0 - $c) ** 2) * $p);
    }

    /**
     * First derivative of the log-likelihood with respect to theta.
     *
     * @param float $theta Ability estimate.
     * @param float $a Discrimination.
     * @param float $b Difficulty.
     * @param float $c Guessing.
     * @param int $response 0 or 1.
     * @return float First derivative.
     */
    public static function log_likelihood_d1(
        float $theta,
        float $a,
        float $b,
        float $c,
        int $response
    ): float {
        $p = self::probability($theta, $a, $b, $c);
        $p = max(0.0001, min(0.9999, $p));

        // The derivative dP/dtheta is a * (P - c) * (1 - P) / (1 - c).
        $dp = $a * ($p - $c) * (1.0 - $p) / (1.0 - $c);

        if ($response === 1) {
            return $dp / $p;
        } else {
            return -$dp / (1.0 - $p);
        }
    }

    /**
     * Second derivative of the log-likelihood with respect to theta.
     *
     * @param float $theta Ability estimate.
     * @param float $a Discrimination.
     * @param float $b Difficulty.
     * @param float $c Guessing.
     * @param int $response 0 or 1.
     * @return float Second derivative.
     */
    public static function log_likelihood_d2(
        float $theta,
        float $a,
        float $b,
        float $c,
        int $response
    ): float {
        $p = self::probability($theta, $a, $b, $c);
        $p = max(0.0001, min(0.9999, $p));

        $q = 1.0 - $p;
        $dp = $a * ($p - $c) * $q / (1.0 - $c);
        $d2p = $dp * $a * (1.0 - 2.0 * $p + $c) / (1.0 - $c);

        if ($response === 1) {
            return ($d2p * $p - $dp * $dp) / ($p * $p);
        } else {
            return (-$d2p * $q - $dp * $dp) / ($q * $q);
        }
    }
}
