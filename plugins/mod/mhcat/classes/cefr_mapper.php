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

use local_meetinghouse_core\cefr_mapper as gse_scale;

/**
 * CEFR level and score framework mapper.
 *
 * Maps theta ability estimates to GSE scores, then GSE to the CEFR level,
 * CEFR sub-level, IELTS band range and TOEFL iBT ranges. The GSE to CEFR
 * step and the equivalents are local_meetinghouse_core\cefr_mapper, which
 * names the published sources.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class cefr_mapper {
    /** @var array CEFR boundaries indexed by level name => theta threshold. */
    private array $boundaries;

    /** @var string|null Highest level the activity reports (B1, B2, C1), null for the full scale. */
    private ?string $ceiling;

    /**
     * Constructor.
     *
     * @param object $mhcat The mhcat instance with CEFR boundary fields.
     */
    public function __construct(object $mhcat) {
        $this->boundaries = [
            'A1' => (float) $mhcat->cefr_a1,
            'A2' => (float) $mhcat->cefr_a2,
            'B1' => (float) $mhcat->cefr_b1,
            'B2' => (float) $mhcat->cefr_b2,
            'C1' => (float) $mhcat->cefr_c1,
        ];
        $this->ceiling = gse_scale::normalize_ceiling($mhcat->reportceiling ?? null);
    }

    /**
     * The activity's ceiling, or null for the full scale.
     *
     * @return string|null
     */
    public function get_ceiling(): ?string {
        return $this->ceiling;
    }

    /**
     * Map theta to broad CEFR level (Pre-A1, A1, A2, B1, B2, C1) using the
     * activity's own theta boundaries.
     *
     * @param float $theta Ability estimate.
     * @return string Broad CEFR level string.
     */
    public function theta_to_cefr(float $theta): string {
        if ($theta < $this->boundaries['A1']) {
            return 'Pre-A1';
        } else if ($theta < $this->boundaries['A2']) {
            return 'A1';
        } else if ($theta < $this->boundaries['B1']) {
            return 'A2';
        } else if ($theta < $this->boundaries['B2']) {
            return 'B1';
        } else if ($theta < $this->boundaries['C1']) {
            return 'B2';
        } else {
            return 'C1';
        }
    }

    /**
     * Map theta to GSE score (10-90 scale).
     *
     * Uses linear transformation from theta range [-4, 4] to GSE [10, 90].
     *
     * @param float $theta Ability estimate.
     * @return float GSE score.
     */
    public function theta_to_gse(float $theta): float {
        $gse = 50.0 + ($theta * 10.0);
        return max(10.0, min(90.0, round($gse, 1)));
    }

    /**
     * The CEFR sub-level entry for a GSE score.
     *
     * @param float $gse GSE score (10-90).
     * @return array Entry from local_meetinghouse_core\cefr_mapper::get_table().
     */
    public function gse_to_level_row(float $gse): array {
        return gse_scale::gse_to_level($gse, $this->ceiling);
    }

    /**
     * Get the CEFR range based on theta +/- 1.96*SE confidence interval,
     * read through the same GSE table as the primary result.
     *
     * @param float $theta Ability estimate.
     * @param float $se Standard error.
     * @return array ['lower' => string, 'upper' => string, 'primary' => string].
     */
    public function cefr_confidence_range(float $theta, float $se): array {
        return [
            'lower'   => gse_scale::gse_to_band($this->theta_to_gse($theta - 1.96 * $se), $this->ceiling),
            'upper'   => gse_scale::gse_to_band($this->theta_to_gse($theta + 1.96 * $se), $this->ceiling),
            'primary' => gse_scale::gse_to_band($this->theta_to_gse($theta), $this->ceiling),
        ];
    }

    /**
     * Get full placement result for a theta/SE pair, through the activity's ceiling.
     *
     * Past the ceiling the GSE is held at the first point above it ("76+")
     * because a number such as 81 reads as C1 to anyone who knows the scale,
     * and with the items above the next band out of the pool the test does not
     * measure up there. Staff pages read the estimate itself from raw_gse,
     * gse_lower, gse_upper and the est_ keys.
     *
     * @param float $theta Ability estimate.
     * @param float $se Standard error.
     * @return array Complete placement data.
     */
    public function get_placement(float $theta, float $se): array {
        $rawgse    = $this->theta_to_gse($theta);
        $gselower = $this->theta_to_gse($theta - 1.96 * $se);
        $gseupper = $this->theta_to_gse($theta + 1.96 * $se);
        $row       = $this->gse_to_level_row($rawgse);
        $above     = !empty($row['above']);
        $gse       = $above ? (float) gse_scale::above_gse($this->ceiling) : $rawgse;
        // Staff read the estimate itself, past the ceiling too (Adam's ruling N1, 2026-10-05);
        // the keys above stay capped because candidates and placement read them.
        $est       = gse_scale::gse_to_level($rawgse);

        $placement = [
            'theta'       => round($theta, 4),
            'se'          => round($se, 4),

            'gse'         => $gse,
            'raw_gse'     => $rawgse,
            'gse_lower'   => $gselower,
            'gse_upper'   => $gseupper,
            'above'       => $above,
            'ceiling'     => $this->ceiling,

            'cefr'        => $row['band'],
            'cefr_sub'    => $row['label'],
            'cefr_range'  => $this->cefr_confidence_range($theta, $se),

            'ielts'         => $row['ielts'],
            'toefl'         => $row['toefl'],
            'toefl_legacy'  => $row['toefl_legacy'],

            'est_cefr'         => $est['band'],
            'est_sub'          => $est['label'],
            'est_ielts'        => $est['ielts'],
            'est_toefl'        => $est['toefl'],
            'est_toefl_legacy' => $est['toefl_legacy'],
        ];
        $placement['gse_display'] = self::format_gse($placement);
        $placement['range_display'] = self::format_range($placement);
        return $placement;
    }

    /**
     * The GSE as shown: "76+" past the ceiling, else the number.
     *
     * @param array $placement from get_placement()
     * @return string
     */
    public static function format_gse(array $placement): string {
        if (!empty($placement['above'])) {
            return (int) $placement['gse'] . '+';
        }
        return (string) round((float) $placement['gse'], 1);
    }

    /**
     * The 95% range as shown: "from 72" past the ceiling, else "41.2 to 53.4".
     *
     * @param array $placement from get_placement()
     * @return string
     */
    public static function format_range(array $placement): string {
        $lo = round((float) $placement['gse_lower'], 1);
        $hi = round((float) $placement['gse_upper'], 1);
        $a = (object) ['lower' => $lo, 'upper' => $hi];
        $sm = function_exists('get_string_manager') ? get_string_manager() : null;
        if (!empty($placement['above'])) {
            return ($sm && $sm->string_exists('gserange_from', 'mhcat'))
                ? get_string('gserange_from', 'mhcat', $a) : 'from ' . $lo;
        }
        return ($sm && $sm->string_exists('gserange', 'mhcat'))
            ? get_string('gserange', 'mhcat', $a) : $lo . ' to ' . $hi;
    }
}
