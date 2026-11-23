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

namespace local_meetinghouse_transcript\extexam;

/**
 * NELT's own CEFR estimates for STEP and ALCPT (ruling X4).
 *
 * Neither Etec nor DLIELC publishes a CEFR table for its test. Adam ruled
 * that the lack of an official comparison does not stop NELT from making
 * one, so these bands chain published correspondences together and keep
 * the uncertainty as a range. Every display labels them "NELT estimate,
 * unofficial" and puts the raw score first.
 *
 * STEP: two Saudi university admissions tables (King Saud, updated
 * 12 January 2023; Jeddah, undated) give IELTS and TOEFL iBT equivalents,
 * each read through that owner's own CEFR table.
 *
 * ALCPT: the ALCPT Handbook placement guidelines (May 2025), DLIELC's ECL
 * Student Profile Charts, the ALCPT 80 screening point for an OPI of 2/2,
 * and ACTFL's 2016 CEFR ratings for the ILR 2 range. Scores under 30 are
 * guessing by DLIELC's own account and get no estimate.
 *
 * The version is stored on every row. Changing a band means a new
 * VERSION and an upgrade step that recomputes and logs the rows.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class estimates {
    /** Version stored in estimatever. */
    public const VERSION = '2026-10-05';

    /**
     * Bands, highest first: [lowest score, cefr, qualifier, low, high].
     * A STEP score under 52 has no table below it, so it reads "Below B1"
     * with the whole range under B1.
     */
    private const BANDS = [
        'step' => [
            [97, 'B2', null, 'B2', 'C1'],
            [75, 'B1', null, 'B1', 'B2'],
            [60, 'B1', null, 'A2', 'B1'],
            [52, 'A2', null, 'A2', 'A2'],
            [0, 'B1', 'below', 'Pre-A1', 'A2'],
        ],
        'alcpt' => [
            [85, 'B2', null, 'B2', 'C1'],
            [78, 'B2', null, 'B1', 'B2'],
            [65, 'B1', null, 'A2', 'B1'],
            [50, 'A2', null, 'A1', 'B1'],
            [30, 'A1', null, 'Pre-A1', 'A2'],
        ],
    ];

    /** Score ranges each estimate accepts. */
    private const SCALES = [
        'step' => [0, 100],
        'alcpt' => [0, 100],
    ];

    /**
     * Whether the exam has a NELT estimate at all.
     *
     * @param string $code
     * @return bool
     */
    public static function covers(string $code): bool {
        return isset(self::BANDS[$code]);
    }

    /**
     * The estimate for a score.
     *
     * @param string $code 'step' or 'alcpt'
     * @param float $score Raw score
     * @return array|null ['cefr', 'qual', 'low', 'high', 'ver']; null for
     *                    an exam without an estimate, a score off the
     *                    scale, or an ALCPT score under 30
     */
    public static function lookup(string $code, float $score): ?array {
        if (!isset(self::BANDS[$code])) {
            return null;
        }
        [$min, $max] = self::SCALES[$code];
        if ($score < $min || $score > $max) {
            return null;
        }
        foreach (self::BANDS[$code] as [$from, $cefr, $qual, $low, $high]) {
            if ($score >= $from) {
                return ['cefr' => $cefr, 'qual' => $qual, 'low' => $low, 'high' => $high, 'ver' => self::VERSION];
            }
        }
        return null;
    }

    /**
     * The bands of one exam for the help text, lowest first.
     *
     * @param string $code
     *
     * @return array[] ['from', 'to', 'cefr', 'qual', 'low', 'high']; for
     *                 ALCPT the first row is 0 to 29 with no level
     */
    public static function table(string $code): array {
        if (!isset(self::BANDS[$code])) {
            return [];
        }
        $rows = [];
        $to = self::SCALES[$code][1];
        foreach (self::BANDS[$code] as [$from, $cefr, $qual, $low, $high]) {
            $rows[] = ['from' => $from, 'to' => $to, 'cefr' => $cefr, 'qual' => $qual, 'low' => $low, 'high' => $high];
            $to = $from - 1;
        }
        $bands = self::BANDS[$code];
        $lowest = $bands[count($bands) - 1][0];
        if ($lowest > self::SCALES[$code][0]) {
            $rows[] = ['from' => self::SCALES[$code][0], 'to' => $lowest - 1, 'cefr' => null, 'qual' => null,
                'low' => null, 'high' => null];
        }
        return array_reverse($rows);
    }

    /**
     * The GSE span of a CEFR range, from the suite's core table, so staff
     * pages can say "GSE about 43 to 58" and never give a single number.
     *
     * @param string|null $low
     * @param string|null $high
     *
     * @return array|null [min, max]
     */
    public static function gse_range(?string $low, ?string $high): ?array {
        if (!class_exists('\local_meetinghouse_core\cefr_mapper') || !$low || !$high) {
            return null;
        }
        $min = null;
        $max = null;
        foreach (\local_meetinghouse_core\cefr_mapper::get_table() as $row) {
            if ($row['band'] === $low) {
                $min = $min === null ? $row['gse_min'] : min($min, $row['gse_min']);
            }
            if ($row['band'] === $high) {
                $max = $max === null ? $row['gse_max'] : max($max, $row['gse_max']);
            }
        }
        return ($min === null || $max === null) ? null : [(int)$min, (int)$max];
    }

    /**
     * Where the bands come from, for the help text.
     *
     * @return array[] [label, url]
     */
    public static function sources(): array {
        return [
            ['King Saud University, Deanship of Graduate Studies, '
                . 'English tests accepted and equivalent scores (updated 12 January 2023)',
                'https://graduatestudies.ksu.edu.sa/en/node/1821'],
            ['University of Jeddah, Deanship of Graduate Studies, Language Proficiency Tests (undated)',
                'https://dgs.uj.edu.sa/en/language-proficiency-tests'],
            ['DLIELC, American Language Course Placement Test Handbook, May 2025 edition',
                'https://dlielc.edu/wp-content/uploads/2026/01/ALCPT_Handbook_2025.pdf'],
            ['DLIELC, English Language Training Support for Security Cooperation Organizations FY17',
                'https://globalnetplatform.org/system/files/sco_handbook.pdf'],
            ['ACTFL, Assigning CEFR Ratings to ACTFL Assessments, 2016',
                'https://www.actfl.org/uploads/files/general/Assigning_CEFR_Ratings_To_ACTFL_Assessments.pdf'],
            ['BILC, Policy Recommendation on the Portability of STANAG 6001 Language Certifications, February 2018',
                'https://nato-bilc.org/wp-content/uploads/2024/11/'
                    . 'BILC-Policy-Recommendation-on-the-Portability-of-STANAG-6001-Language-Certifications-Feb-18.pdf'],
        ];
    }
}
