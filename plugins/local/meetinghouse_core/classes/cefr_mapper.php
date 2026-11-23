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
 * GSE to CEFR mapper.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * CEFR levels and sub-levels by GSE score, with IELTS and TOEFL iBT equivalents.
 *
 * This is the one GSE to CEFR table in the suite; mod_mhcat, the transcript
 * reports and the admin placement page all read it.
 *
 * Sources:
 *   GSE to CEFR: Pearson, "Developing Global Scale of English Learning
 *     Objectives aligned to the Common European Framework" (2016), Table 2.
 *     Pearson labels GSE 10 to 21 "Below A1"; the suite calls it Pre-A1.
 *   IELTS by CEFR: the IELTS partners' "IELTS and the CEFR" comparison
 *     (ielts.org). It maps no IELTS band below B1 and publishes nothing
 *     finer than the CEFR level, so the plus sub-levels share their level's
 *     range.
 *   TOEFL iBT by CEFR: ETS TOEFL iBT score scale update (January 2026),
 *     1-6 band scale and its 0-120 concordance. ETS validates the test at
 *     B1 to C1; the A1 and A2 figures are what ETS publishes but the test
 *     measures poorly there.
 *
 * A level runs from its gse_min up to the next level's gse_min, so a
 * fractional score such as 29.6 stays in A1.
 *
 * A reporting ceiling (B1, B2 or C1) is set per activity. Past the
 * ceiling's band every score reads "Above" plus the ceiling, so an activity
 * that does not measure C1 never names it. Callers that pass no ceiling see
 * the full scale.
 */
class cefr_mapper {
    /**
     * Marker for the levels the IELTS comparison does not cover. Entries
     * carry the translated text (string ielts_below_range), never this value.
     */
    public const BELOW_IELTS = 'Below the IELTS concordance range';

    /** Marker for a TOEFL iBT 1-6 score under the test's range (string toefl_below_range_scaled). */
    private const BELOW_TOEFL_SCALED = '< 1.0 (below test range)';

    /** Marker for a TOEFL iBT 0-120 score under the test's range (string toefl_below_range). */
    private const BELOW_TOEFL = 'Below test range';

    /**
     * CEFR sub-levels in ascending order: label => [band, gse_min, gse_max].
     *
     * The plus cut points for A2, B1 and B2 (36, 51, 67) are Pearson's published GSE
     * alignment. Pearson publishes no minus levels and no A1+, so the minus and middle
     * splits follow the NELTCAT placement bank's lo and hi buckets, which sit inside the
     * Pearson bands; A1 and A1+ divide NELTCAT's A1hi bucket (26 to 29). Pearson leaves
     * GSE 10 to 21 undivided; the Pre-A1 cuts at 14 and 18 are NELT's own, placed at
     * Pearson's first reading objectives in context (14) and in sentences (18).
     */
    private const SUBLEVELS = [
        'Pre-A1-' => ['band' => 'Pre-A1', 'gse_min' => 10, 'gse_max' => 13],
        'Pre-A1'  => ['band' => 'Pre-A1', 'gse_min' => 14, 'gse_max' => 17],
        'Pre-A1+' => ['band' => 'Pre-A1', 'gse_min' => 18, 'gse_max' => 21],
        'A1-'     => ['band' => 'A1', 'gse_min' => 22, 'gse_max' => 25],
        'A1'      => ['band' => 'A1', 'gse_min' => 26, 'gse_max' => 27],
        'A1+'     => ['band' => 'A1', 'gse_min' => 28, 'gse_max' => 29],
        'A2-'     => ['band' => 'A2', 'gse_min' => 30, 'gse_max' => 32],
        'A2'      => ['band' => 'A2', 'gse_min' => 33, 'gse_max' => 35],
        'A2+'     => ['band' => 'A2', 'gse_min' => 36, 'gse_max' => 42],
        'B1-'     => ['band' => 'B1', 'gse_min' => 43, 'gse_max' => 46],
        'B1'      => ['band' => 'B1', 'gse_min' => 47, 'gse_max' => 50],
        'B1+'     => ['band' => 'B1', 'gse_min' => 51, 'gse_max' => 58],
        'B2-'     => ['band' => 'B2', 'gse_min' => 59, 'gse_max' => 62],
        'B2'      => ['band' => 'B2', 'gse_min' => 63, 'gse_max' => 66],
        'B2+'     => ['band' => 'B2', 'gse_min' => 67, 'gse_max' => 75],
        'C1'      => ['band' => 'C1', 'gse_min' => 76, 'gse_max' => 84],
        'C2'      => ['band' => 'C2', 'gse_min' => 85, 'gse_max' => 90],
    ];

    /**
     * Prefix of the label reported past a ceiling ("Above B2"). The label is
     * a stored code as well as a text, so it stays English; display_label()
     * gives the translated text.
     */
    public const ABOVE_PREFIX = 'Above ';

    /** Ceilings an activity may set; C2 or empty means the full scale. */
    public const CEILINGS = ['B1', 'B2', 'C1', 'C2'];

    /**
     * CEFR levels in ascending order with their external equivalents and
     * badge colors. The colors are one light-to-dark ramp so the order of
     * the levels reads at a glance; every text color meets 4.5:1 on its
     * background.
     */
    private const BANDS = [
        'Pre-A1' => ['gse_min' => 10, 'gse_max' => 21, 'ielts' => self::BELOW_IELTS,
                     'toefl' => self::BELOW_TOEFL_SCALED, 'toefl_legacy' => self::BELOW_TOEFL,
                     'bg' => '#DDE3F0', 'fg' => '#1A1F2E'],
        'A1'     => ['gse_min' => 22, 'gse_max' => 29, 'ielts' => self::BELOW_IELTS,
                     'toefl' => '1.0 - 1.5', 'toefl_legacy' => '0 - 23',
                     'bg' => '#B4C0DB', 'fg' => '#1A1F2E'],
        'A2'     => ['gse_min' => 30, 'gse_max' => 42, 'ielts' => self::BELOW_IELTS,
                     'toefl' => '2.0 - 2.5', 'toefl_legacy' => '24 - 43',
                     'bg' => '#8C9FC6', 'fg' => '#1A1F2E'],
        'B1'     => ['gse_min' => 43, 'gse_max' => 58, 'ielts' => '4.0 - 5.0',
                     'toefl' => '3.0 - 3.5', 'toefl_legacy' => '44 - 71',
                     'bg' => '#5B74AB', 'fg' => '#FFFFFF'],
        'B2'     => ['gse_min' => 59, 'gse_max' => 75, 'ielts' => '5.5 - 6.5',
                     'toefl' => '4.0 - 4.5', 'toefl_legacy' => '72 - 94',
                     'bg' => '#3A5596', 'fg' => '#FFFFFF'],
        'C1'     => ['gse_min' => 76, 'gse_max' => 84, 'ielts' => '7.0 - 8.0',
                     'toefl' => '5.0 - 5.5', 'toefl_legacy' => '95 - 113',
                     'bg' => '#1E3A84', 'fg' => '#FFFFFF'],
        'C2'     => ['gse_min' => 85, 'gse_max' => 90, 'ielts' => '8.5 - 9.0',
                     'toefl' => '6.0', 'toefl_legacy' => '114 - 120',
                     'bg' => '#061C71', 'fg' => '#FFFFFF'],
    ];

    /**
     * The sub-level table with each sub-level's band equivalents merged in.
     *
     * @return array[] label => [label, band, gse_min, gse_max, ielts, toefl,
     *                 toefl_legacy, bg, fg]
     */
    public static function get_table(): array {
        $table = [];
        foreach (self::SUBLEVELS as $label => $sub) {
            $band = self::BANDS[$sub['band']];
            $table[$label] = [
                'label'        => $label,
                'band'         => $sub['band'],
                'gse_min'      => $sub['gse_min'],
                'gse_max'      => $sub['gse_max'],
                'ielts'        => self::equivalent_text($band['ielts']),
                'toefl'        => self::equivalent_text($band['toefl']),
                'toefl_legacy' => self::equivalent_text($band['toefl_legacy']),
                'bg'           => $band['bg'],
                'fg'           => $band['fg'],
            ];
        }
        return $table;
    }

    /**
     * An equivalent as shown to the reader: a score range as it is, a
     * "below range" marker as its translated text.
     *
     * @param string $value a range such as '4.0 - 5.0', or one of the markers
     * @return string
     */
    private static function equivalent_text(string $value): string {
        switch ($value) {
            case self::BELOW_IELTS:
                return get_string('ielts_below_range', 'local_meetinghouse_core');
            case self::BELOW_TOEFL_SCALED:
                return get_string('toefl_below_range_scaled', 'local_meetinghouse_core');
            case self::BELOW_TOEFL:
                return get_string('toefl_below_range', 'local_meetinghouse_core');
            default:
                return $value;
        }
    }

    /**
     * The text to show for a level label: an "Above" label translated, any
     * other label (a CEFR code) as it is.
     *
     * @param string|null $label e.g. 'B1+' or 'Above B2'
     * @return string
     */
    public static function display_label(?string $label): string {
        $label = (string) $label;
        if (!self::is_above($label)) {
            return $label;
        }
        return get_string(
            'cefr_above',
            'local_meetinghouse_core',
            self::normalize_ceiling(substr($label, strlen(self::ABOVE_PREFIX)))
        );
    }

    /**
     * The ceiling as a band code, or null for the full scale.
     *
     * @param string|null $ceiling 'B1', 'B2', 'C1', 'C2', '' or null
     * @return string|null 'B1', 'B2' or 'C1'; null when nothing is cut off.
     */
    public static function normalize_ceiling(?string $ceiling): ?string {
        $ceiling = strtoupper(trim((string) $ceiling));
        if ($ceiling === '' || $ceiling === 'C2' || !in_array($ceiling, self::CEILINGS, true)) {
            return null;
        }
        return $ceiling;
    }

    /**
     * The band that follows a band on the scale.
     *
     * @param string $band
     * @return string|null
     */
    public static function next_band(string $band): ?string {
        $order = array_keys(self::BANDS);
        $i = array_search($band, $order, true);
        return ($i === false || !isset($order[$i + 1])) ? null : $order[$i + 1];
    }

    /**
     * The first GSE point past a ceiling, or null for the full scale.
     *
     * @param string|null $ceiling
     * @return int|null 76 for B2.
     */
    public static function above_gse(?string $ceiling): ?int {
        $ceiling = self::normalize_ceiling($ceiling);
        return $ceiling === null ? null : self::BANDS[$ceiling]['gse_max'] + 1;
    }

    /**
     * Whether a label is an "Above" label.
     *
     * @param string|null $label
     * @return bool
     */
    public static function is_above(?string $label): bool {
        $label = (string) $label;
        if (strpos($label, self::ABOVE_PREFIX) !== 0) {
            return false;
        }
        return self::normalize_ceiling(substr($label, strlen(self::ABOVE_PREFIX))) !== null;
    }

    /**
     * The entry reported past a ceiling. The equivalents are the lower ends of
     * the next band's published ranges, read as "or higher", because the
     * activity does not measure far enough above the ceiling to say more.
     *
     * @param string|null $ceiling
     * @return array|null Entry shaped as in get_table() plus 'above' => true.
     */
    public static function above_entry(?string $ceiling): ?array {
        $ceiling = self::normalize_ceiling($ceiling);
        if ($ceiling === null) {
            return null;
        }
        $next = self::BANDS[self::next_band($ceiling)];
        $label = self::ABOVE_PREFIX . $ceiling;
        $lower = function (string $range): string {
            $parts = preg_split('/\s+-\s+/', trim($range));
            return get_string('cefr_or_higher', 'local_meetinghouse_core', trim($parts[0]));
        };
        return [
            'label'        => $label,
            'band'         => $label,
            'gse_min'      => $next['gse_min'],
            'gse_max'      => 90,
            'ielts'        => $lower($next['ielts']),
            'toefl'        => $lower($next['toefl']),
            'toefl_legacy' => $lower($next['toefl_legacy']),
            'bg'           => $next['bg'],
            'fg'           => $next['fg'],
            'above'        => true,
        ];
    }

    /**
     * The sub-level entry for a GSE score. Scores outside 10 to 90 are held
     * to the ends of the scale.
     *
     * @param int|float $gse
     * @param string|null $ceiling Highest level the activity reports; past it the "Above" entry.
     * @return array|null Entry as in get_table(), or null if $gse is not numeric.
     */
    public static function gse_to_level($gse, ?string $ceiling = null): ?array {
        if (!is_numeric($gse)) {
            return null;
        }
        $gse = (float) $gse;
        $above = self::above_gse($ceiling);
        if ($above !== null && $gse >= $above) {
            return self::above_entry($ceiling);
        }
        $table = self::get_table();
        $found = reset($table);
        foreach ($table as $entry) {
            if ($gse >= $entry['gse_min']) {
                $found = $entry;
            }
        }
        return $found;
    }

    /**
     * The CEFR level (Pre-A1 to C2, or "Above" the ceiling) for a GSE score.
     *
     * @param int|float $gse
     * @param string|null $ceiling
     * @return string|null
     */
    public static function gse_to_band($gse, ?string $ceiling = null): ?string {
        $level = self::gse_to_level($gse, $ceiling);
        return $level ? $level['band'] : null;
    }

    /**
     * CEFR levels in ascending order.
     *
     * @return string[]
     */
    public static function band_order(): array {
        return array_keys(self::BANDS);
    }

    /**
     * Position of a CEFR level or sub-level on the scale, for sorting.
     * Unknown labels sort after C2.
     *
     * @param string|null $label e.g. 'B1', 'B1+', 'Pre-A1'
     * @return int
     */
    public static function rank(?string $label): int {
        $labels = array_keys(self::SUBLEVELS);
        if (self::is_above($label)) {
            // Right after the ceiling's top sub-level; it shares that slot with
            // the next band's first sub-level, which the same activity never reports.
            $ceiling = substr((string) $label, strlen(self::ABOVE_PREFIX));
            $top = 0;
            foreach ($labels as $i => $l) {
                if (self::SUBLEVELS[$l]['band'] === $ceiling) {
                    $top = $i;
                }
            }
            return $top + 1;
        }
        $i = array_search((string) $label, $labels, true);
        if ($i === false) {
            $band = self::band_of((string) $label);
            $i = array_search($band, $labels, true);
            if ($i === false && $band !== null) {
                foreach ($labels as $j => $l) {
                    if (self::SUBLEVELS[$l]['band'] === $band) {
                        $i = $j;
                        break;
                    }
                }
            }
        }
        return $i === false ? count($labels) : (int) $i;
    }

    /**
     * The CEFR level a level or sub-level label belongs to ('B1+' => 'B1').
     *
     * @param string $label
     * @return string|null
     */
    public static function band_of(string $label): ?string {
        if (self::is_above($label)) {
            return trim($label);
        }
        if (isset(self::SUBLEVELS[$label])) {
            return self::SUBLEVELS[$label]['band'];
        }
        $stripped = preg_replace('/[-+]$/', '', trim($label));
        return isset(self::BANDS[$stripped]) ? $stripped : null;
    }

    /**
     * Badge colors for a CEFR level or sub-level. An "Above" label takes the
     * colors of the band after its ceiling.
     *
     * @param string|null $label
     * @return array ['bg' => '#RRGGBB', 'fg' => '#RRGGBB']
     */
    public static function band_colors(?string $label): array {
        if (self::is_above($label)) {
            $entry = self::above_entry(substr((string) $label, strlen(self::ABOVE_PREFIX)));
            return ['bg' => $entry['bg'], 'fg' => $entry['fg']];
        }
        $band = self::band_of((string) $label) ?? 'Pre-A1';
        return ['bg' => self::BANDS[$band]['bg'], 'fg' => self::BANDS[$band]['fg']];
    }

    /**
     * Inline CSS for a CEFR badge.
     *
     * @param string|null $label
     * @return string e.g. 'background:#5B74AB;color:#FFFFFF;'
     */
    public static function band_style(?string $label): string {
        $c = self::band_colors($label);
        return 'background:' . $c['bg'] . ';color:' . $c['fg'] . ';';
    }

    /**
     * Convert a theta (IRT ability estimate) to GSE.
     *
     * Formula: GSE = 10 + (theta + 4.0) * (48 / 6.42)
     * Theta capped at 2.42.
     *
     * Not the transform mod_mhcat uses for its placement results; that one
     * is mod_mhcat\cefr_mapper::theta_to_gse().
     *
     * @param float $theta
     * @return int GSE score (rounded)
     */
    public static function theta_to_gse(float $theta): int {
        $theta = min($theta, 2.42);
        $theta = max($theta, -4.0);
        $gse = 10 + ($theta + 4.0) * (48.0 / 6.42);
        return (int) round($gse);
    }

    /**
     * Convert a theta directly to a CEFR sub-level entry.
     *
     * @param float $theta
     * @return array|null
     */
    public static function theta_to_level(float $theta): ?array {
        return self::gse_to_level(self::theta_to_gse($theta));
    }

    /**
     * Get a sub-level entry by its label (e.g. 'A2+', 'C1').
     *
     * @param string $label
     * @return array|null
     */
    public static function get_level(string $label): ?array {
        $table = self::get_table();
        return $table[$label] ?? null;
    }

    /**
     * List all CEFR sub-level labels in order; with a ceiling, the labels up
     * to it followed by its "Above" label.
     *
     * @param string|null $ceiling
     * @return string[]
     */
    public static function all_labels(?string $ceiling = null): array {
        $ceiling = self::normalize_ceiling($ceiling);
        if ($ceiling === null) {
            return array_keys(self::SUBLEVELS);
        }
        $above = self::above_gse($ceiling);
        $labels = [];
        foreach (self::SUBLEVELS as $label => $sub) {
            if ($sub['gse_min'] < $above) {
                $labels[] = $label;
            }
        }
        $labels[] = self::ABOVE_PREFIX . $ceiling;
        return $labels;
    }

    /**
     * Check whether a label is one of the sub-levels.
     *
     * @param string $label
     * @return bool
     */
    public static function is_valid_label(string $label): bool {
        return isset(self::SUBLEVELS[$label]);
    }
}
