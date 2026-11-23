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
 * The exams the register knows, with each owner's own CEFR table.
 *
 * Each exam is read through the table its owner publishes, never through
 * another owner's concordance: owners disagree by up to one CEFR level,
 * and mixing them would hide that. STEP and ALCPT have no owner table and
 * take NELT's banded estimate from estimates.php instead.
 *
 * Nothing here is stored in the database. A correction to a table is a
 * code change with a version bump and its own recompute step, so a stored
 * level always records the table it was read through.
 *
 * Variant keys:
 *   min, max, step      overall scale; step null means any number
 *   parts               part => [min, max, step]
 *   overallparts        parts that make up the overall under overallrule
 *   overallrule         ielts_mean, sum, mean, itp, certificate, none
 *   cefr                level => lowest score, highest level first
 *   below               level a score under every cut is "Below"
 *   orabove             top level that is open ("C1 or above")
 *   certificate         ['avg' => 650, 'level' => 'B2'] (Michigan)
 *   partcefr            part => [level => lowest score], shown per part
 *   partbelow           level a part score under every cut is "Below"
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class catalog {
    /** CEFR levels in ascending order; the index is the level's rank. */
    public const LEVELS = ['Pre-A1', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2'];

    /** Statuses a row may hold. */
    public const STATUSES = ['taken', 'not_taken', 'awaiting'];

    /** Delivery modes. */
    public const DELIVERIES = ['paper', 'computer', 'online'];

    /** Timings staff may set by hand. */
    public const TIMINGS = ['before', 'during', 'after'];

    /** Results older than this many years draw a warning on save. */
    private const OLD_YEARS = 5;

    /**
     * The catalog of section 2.2 of the design, in display order.
     *
     * @return array code => definition
     */
    private static function definitions(): array {
        $four = fn(float $min, float $max, ?float $step): array => [
            'listening' => [$min, $max, $step], 'reading' => [$min, $max, $step],
            'writing' => [$min, $max, $step], 'speaking' => [$min, $max, $step],
        ];
        $fourkeys = ['listening', 'reading', 'writing', 'speaking'];
        $ielts = [
            'min' => 0, 'max' => 9, 'step' => 0.5,
            'parts' => $four(0, 9, 0.5), 'overallparts' => $fourkeys, 'overallrule' => 'ielts_mean',
            'cefr' => ['C2' => 8.5, 'C1' => 7.0, 'B2' => 5.5, 'B1' => 4.0], 'below' => 'B1',
        ];
        $cambridgecefr = ['C2' => 200, 'C1' => 180, 'B2' => 160, 'B1' => 140, 'A2' => 120];
        $cambridgeparts = fn(int $min, int $max): array => [
            'reading' => [$min, $max, 1], 'useofenglish' => [$min, $max, 1], 'writing' => [$min, $max, 1],
            'listening' => [$min, $max, 1], 'speaking' => [$min, $max, 1],
        ];
        $cambridgekeys = ['reading', 'useofenglish', 'writing', 'listening', 'speaking'];
        $cambridge = fn(int $min, int $max): array => [
            'min' => $min, 'max' => $max, 'step' => 1, 'parts' => $cambridgeparts($min, $max),
            'overallparts' => $cambridgekeys, 'overallrule' => 'mean', 'cefr' => $cambridgecefr,
        ];
        $michigan = fn(string $level): array => [
            'min' => 0, 'max' => 1000, 'step' => 1, 'parts' => $four(0, 1000, 1),
            'overallparts' => $fourkeys, 'overallrule' => 'certificate',
            'certificate' => ['avg' => 650, 'level' => $level], 'cefr' => [],
        ];
        $itep = [
            'min' => 0, 'max' => 6, 'step' => 0.1,
            'parts' => ['grammar' => [0, 6, 0.1]] + $four(0, 6, 0.1), 'overallrule' => 'none',
            'cefr' => ['C2' => 5.5, 'C1' => 4.5, 'B2' => 3.5, 'B1' => 2.5, 'A2' => 2.0, 'A1' => 0.0],
        ];
        $languagecertparts = $four(0, 100, 1);

        return [
            'ielts' => [
                'owner' => 'British Council, IDP, Cambridge University Press and Assessment',
                'variants' => ['academic' => $ielts, 'general' => $ielts],
                // Migrated rows never recorded the module; both modules share one table.
                'novariant' => $ielts,
                'printslevel' => false,
                'basis' => 'official',
                'intakeheaders' => ['ielts', 'ielts overall', 'ielts band'],
                'source' => 'IDP, IELTS and CEFR levels, 02/07/2026; ielts.org, IELTS scoring in detail',
            ],
            'toefl_ibt' => [
                'owner' => 'ETS',
                'variants' => [
                    'band' => [
                        'min' => 1, 'max' => 6, 'step' => 0.5,
                        'parts' => $four(1, 6, 0.5) + ['comparable' => [0, 120, 1]],
                        'overallparts' => $fourkeys, 'overallrule' => 'mean',
                        'cefr' => ['C2' => 6, 'C1' => 5, 'B2' => 4, 'B1' => 3, 'A2' => 2, 'A1' => 1],
                    ],
                    'legacy' => [
                        'min' => 0, 'max' => 120, 'step' => 1,
                        'parts' => $four(0, 30, 1), 'overallparts' => $fourkeys, 'overallrule' => 'sum',
                        'cefr' => ['C2' => 114, 'C1' => 95, 'B2' => 72, 'B1' => 44, 'A2' => 24, 'A1' => 0],
                    ],
                ],
                'printslevel' => true,
                'basis' => 'official',
                'intakeheaders' => ['toefl', 'toefl ibt'],
                'source' => 'ETS, TOEFL iBT Score Scale Update; Papageorgiou et al., April 2026',
            ],
            'toefl_itp' => [
                'owner' => 'ETS',
                'variants' => [
                    'level1' => [
                        'min' => 310, 'max' => 677, 'step' => 1,
                        'parts' => ['listening' => [31, 68, 1], 'structure' => [31, 68, 1], 'reading' => [31, 67, 1]],
                        'overallparts' => ['listening', 'structure', 'reading'], 'overallrule' => 'itp',
                        'cefr' => ['C1' => 620, 'B2' => 543, 'B1' => 433, 'A2' => 343], 'below' => 'A2',
                    ],
                    'level2' => [
                        'min' => 200, 'max' => 500, 'step' => 1,
                        'parts' => ['listening' => [20, 50, 1], 'structure' => [20, 50, 1], 'reading' => [20, 50, 1]],
                        'overallparts' => ['listening', 'structure', 'reading'], 'overallrule' => 'itp',
                        'cefr' => ['B1' => 433, 'A2' => 343], 'below' => 'A2',
                    ],
                ],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'ETS, Scoring: TOEFL ITP Assessment Series, read 2026-10-05',
            ],
            'det' => [
                'owner' => 'Duolingo',
                'variants' => ['' => [
                    'min' => 10, 'max' => 160, 'step' => 5, 'parts' => $four(10, 160, 5),
                    'overallparts' => $fourkeys, 'overallrule' => 'mean',
                    'cefr' => ['C2' => 155, 'C1' => 130, 'B2' => 100, 'B1' => 60], 'below' => 'B1',
                ]],
                'printslevel' => false,
                'basis' => 'official',
                'intakeheaders' => ['duolingo', 'det'],
                'source' => 'Duolingo, Is the Duolingo English Test aligned with the CEFR?, 17 October 2024',
            ],
            'pte_academic' => [
                'owner' => 'Pearson',
                'variants' => ['' => [
                    'min' => 10, 'max' => 90, 'step' => 1,
                    'parts' => ['listening' => [10, 90, 1], 'reading' => [10, 90, 1],
                        'speaking' => [10, 90, 1], 'writing' => [10, 90, 1]],
                    'overallrule' => 'none',
                    'cefr' => ['C2' => 85, 'C1' => 76, 'B2' => 59, 'B1' => 43, 'A2' => 30], 'below' => 'A2',
                ]],
                'printslevel' => false,
                'basis' => 'official',
                // Pearson reports PTE Academic on the GSE itself.
                'gse' => 'same',
                'intakeheaders' => ['pte', 'pte academic'],
                'source' => 'PTE Academic Institution Score Guide, July 2025',
            ],
            'cambridge' => [
                'owner' => 'Cambridge University Press and Assessment',
                'variants' => [
                    'b2first' => $cambridge(122, 190),
                    'c1advanced' => $cambridge(142, 210),
                    'c2proficiency' => $cambridge(162, 230),
                ],
                // One function on the Cambridge English Scale gives every grade
                // table, so a registration answer without the qualification
                // still reads correctly.
                'novariant' => $cambridge(122, 230),
                'printslevel' => true,
                'printed' => ['grade'],
                'basis' => 'official',
                'source' => 'Cambridge, Results for Cambridge English Qualifications; '
                    . 'Cambridge English Scale factsheet, April 2015',
            ],
            'linguaskill' => [
                'owner' => 'Cambridge University Press and Assessment',
                'variants' => ['' => [
                    'min' => 82, 'max' => 180, 'step' => 1, 'parts' => $four(82, 180, 1),
                    'overallparts' => $fourkeys, 'overallrule' => 'none',
                    'cefr' => ['C1' => 180, 'B2' => 160, 'B1' => 140, 'A2' => 120, 'A1' => 100],
                    'below' => 'A1', 'orabove' => 'C1',
                ]],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'Cambridge, Linguaskill: how results are presented, read 2026-10-05',
            ],
            'toeic_lr' => [
                'owner' => 'ETS',
                'variants' => ['' => [
                    'min' => 10, 'max' => 990, 'step' => 5,
                    'parts' => ['listening' => [5, 495, 5], 'reading' => [5, 495, 5]],
                    'overallparts' => ['listening', 'reading'], 'overallrule' => 'sum',
                    'cefr' => ['C1' => 945, 'B2' => 785, 'B1' => 550, 'A2' => 225, 'A1' => 120], 'below' => 'A1',
                    // ETS asks score users to read the two sections separately.
                    'partcefr' => [
                        'listening' => ['C1' => 490, 'B2' => 400, 'B1' => 275, 'A2' => 110, 'A1' => 60],
                        'reading' => ['C1' => 455, 'B2' => 385, 'B1' => 275, 'A2' => 115, 'A1' => 60],
                    ],
                    'partbelow' => 'A1',
                ]],
                'printslevel' => false,
                'basis' => 'official',
                'source' => 'ETS Global, Mapping table: TOEIC Listening and Reading test scores and the CEFR levels, 2025',
            ],
            'met' => [
                'owner' => 'Michigan Language Assessment',
                'variants' => ['' => [
                    'min' => 0, 'max' => 80, 'step' => 1, 'parts' => $four(0, 80, 1),
                    'overallparts' => $fourkeys, 'overallrule' => 'mean',
                    'cefr' => ['C1' => 64, 'B2' => 53, 'B1' => 40, 'A2' => 27], 'below' => 'A2',
                ]],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'MET Test Taker Handbook, October 2025',
            ],
            'ecce' => [
                'owner' => 'Michigan Language Assessment',
                'variants' => ['' => $michigan('B2')],
                'printslevel' => false,
                'printed' => ['result'],
                'basis' => 'official',
                'source' => 'ECCE 2025 Annual Test Report, June 2026',
            ],
            'ecpe' => [
                'owner' => 'Michigan Language Assessment',
                'variants' => ['' => $michigan('C2')],
                'printslevel' => false,
                'printed' => ['result'],
                'basis' => 'official',
                'source' => 'ECPE annual test reports, Michigan Language Assessment',
            ],
            'ote' => [
                'owner' => 'Oxford University Press',
                'variants' => [
                    'standard' => [
                        'min' => 51, 'max' => 140, 'step' => 1,
                        'parts' => ['speaking' => [51, 140, 1], 'listening' => [51, 140, 1],
                            'reading' => [51, 140, 1], 'writing' => [51, 140, 1]],
                        'overallparts' => $fourkeys, 'overallrule' => 'mean',
                        'cefr' => ['B2' => 111, 'B1' => 81, 'A2' => 51], 'below' => 'A2',
                    ],
                    'advanced' => [
                        'min' => 0, 'max' => 170, 'step' => 1,
                        'parts' => ['speaking' => [0, 170, 1], 'listening' => [0, 170, 1],
                            'reading' => [0, 170, 1], 'writing' => [0, 170, 1]],
                        'overallparts' => $fourkeys, 'overallrule' => 'mean',
                        'cefr' => ['C1' => 141, 'B2' => 111], 'below' => 'B2',
                    ],
                ],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'OUP, Oxford Test of English: A guide for test takers; '
                    . 'Oxford Test of English Advanced Test Specifications, April 2026',
            ],
            'languagecert' => [
                'owner' => 'PeopleCert',
                'variants' => [
                    'academic' => [
                        'min' => 0, 'max' => 100, 'step' => 1, 'parts' => $languagecertparts, 'overallrule' => 'none',
                        'cefr' => ['C2' => 90, 'C1' => 75, 'B2' => 60, 'B1' => 40], 'below' => 'B1',
                    ],
                    'general' => [
                        'min' => 0, 'max' => 100, 'step' => 1, 'parts' => $languagecertparts, 'overallrule' => 'none',
                        // General tops out at C1, so a General score above 82 still reads C1.
                        'cefr' => ['C1' => 75, 'B2' => 60, 'B1' => 40, 'A2' => 20], 'below' => 'A2',
                    ],
                ],
                // The two tables differ, so without the test there is no level.
                'novariant' => [
                    'min' => 0, 'max' => 100, 'step' => 1, 'parts' => $languagecertparts,
                    'overallrule' => 'none', 'cefr' => [],
                ],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'Ecctis, LanguageCert General and Academic Tests: referencing, October 2023',
            ],
            'aptis' => [
                'owner' => 'British Council',
                'variants' => [
                    'general' => [
                        'min' => 0, 'max' => 250, 'step' => 1,
                        'parts' => $four(0, 50, 1) + ['grammarvocab' => [0, 50, 1]], 'overallrule' => 'none',
                        // The overall level is read from the report, never computed.
                        'cefr' => [],
                        'partcefr' => [
                            'listening' => ['C1' => 42, 'B2' => 34, 'B1' => 24, 'A2' => 16, 'A1' => 8],
                            'reading' => ['C1' => 46, 'B2' => 38, 'B1' => 26, 'A2' => 16, 'A1' => 8],
                            'writing' => ['C1' => 48, 'B2' => 40, 'B1' => 26, 'A2' => 18, 'A1' => 6],
                            'speaking' => ['C1' => 48, 'B2' => 41, 'B1' => 26, 'A2' => 16, 'A1' => 4],
                        ],
                        'partbelow' => 'A1', 'partorabove' => 'C1',
                    ],
                    'other' => [
                        'min' => 0, 'max' => 250, 'step' => 1,
                        'parts' => $four(0, 50, 1) + ['grammarvocab' => [0, 50, 1]], 'overallrule' => 'none',
                        'cefr' => [],
                    ],
                ],
                'novariant' => 'general',
                'printslevel' => true,
                'basis' => 'printed',
                'source' => 'British Council, Aptis Scoring System, technical report version 2.0',
            ],
            'itep' => [
                'owner' => 'iTEP International',
                'variants' => ['academic' => $itep, 'other' => $itep],
                'novariant' => $itep,
                'printslevel' => false,
                'basis' => 'official',
                'source' => 'iTEP, Manual for Setting iTEP CEFR Scores, January 2019',
            ],
            'emsat' => [
                'owner' => 'UAE Ministry of Education',
                'variants' => ['' => [
                    'min' => 300, 'max' => 2000, 'step' => 1,
                    'parts' => [], 'overallrule' => 'none',
                    // The specification prints A1 for 500 to 850 too, though its
                    // descriptor is A2 wording; the register follows the print (X8).
                    'cefr' => ['C2' => 2000, 'C1' => 1625, 'B2' => 1250, 'B1' => 875, 'A1' => 300],
                ]],
                // Reading and Writing are reported as CEFR bands, not numbers.
                'cefrparts' => ['reading', 'writing'],
                'printslevel' => true,
                'basis' => 'official',
                'source' => 'EmSAT Achieve English Public Test Specification, September 2019',
            ],
            'step' => [
                'owner' => 'Education and Training Evaluation Commission (Qiyas)',
                'variants' => ['' => [
                    'min' => 0, 'max' => 100, 'step' => null, 'parts' => [], 'overallrule' => 'none', 'cefr' => [],
                ]],
                'estimate' => true,
                'printslevel' => false,
                'basis' => 'estimate',
                'intakeheaders' => ['step', 'step score', 'entry step', 'step_score', 'entry_step'],
                'source' => 'NELT estimate, unofficial (estimates.php)',
            ],
            'alcpt' => [
                'owner' => 'Defense Language Institute English Language Center',
                'variants' => ['' => [
                    'min' => 0, 'max' => 100, 'step' => 1, 'parts' => [], 'overallrule' => 'none', 'cefr' => [],
                ]],
                // DLIELC: "a score from 0 to 29 can be attributed to guessing".
                'invalidbelow' => 30,
                'estimate' => true,
                'printslevel' => false,
                'basis' => 'estimate',
                'intakeheaders' => ['alcpt', 'alcpt score', 'entry alcpt', 'alcpt_score', 'entry_alcpt'],
                'source' => 'NELT estimate, unofficial (estimates.php)',
            ],
            'other' => [
                'owner' => '',
                'variants' => ['' => [
                    'min' => null, 'max' => null, 'step' => null, 'parts' => [], 'overallrule' => 'none', 'cefr' => [],
                ]],
                'printed' => ['scale'],
                'printslevel' => true,
                'basis' => 'printed',
                'source' => '',
            ],
        ];
    }

    /** @var array|null Built once per request. */
    private static ?array $cache = null;

    /**
     * Every exam, code => definition, in display order with "other" last.
     *
     * @return array
     */
    public static function exams(): array {
        if (self::$cache === null) {
            self::$cache = self::definitions();
        }
        return self::$cache;
    }

    /**
     * One exam's definition, or null for an unknown code.
     *
     * @param string $code
     * @return array|null
     */
    public static function exam(string $code): ?array {
        return self::exams()[$code] ?? null;
    }

    /**
     * Whether the exam asks staff to pick a variant (TOEFL iBT scale,
     * Cambridge qualification, and so on).
     *
     * @param string $code
     * @return bool
     */
    public static function has_variants(string $code): bool {
        $exam = self::exam($code);
        return $exam !== null && !isset($exam['variants']['']);
    }

    /**
     * The scale and tables of one variant. A null or empty variant on an
     * exam that has variants gives the exam's "novariant" reading when it
     * has one (migrated IELTS rows, registration answers), else null.
     *
     * @param string $code
     * @param string|null $variant
     * @return array|null
     */
    public static function variant(string $code, ?string $variant): ?array {
        $exam = self::exam($code);
        if ($exam === null) {
            return null;
        }
        $variant = (string)$variant;
        if (isset($exam['variants'][$variant])) {
            return $exam['variants'][$variant];
        }
        if ($variant === '' && isset($exam['novariant'])) {
            $nv = $exam['novariant'];
            return is_string($nv) ? ($exam['variants'][$nv] ?? null) : $nv;
        }
        return null;
    }

    /**
     * The variant a bare score most likely belongs to, for the intake list
     * and the registration form, which never ask for one. Null when the
     * exam has no variants or the score cannot tell.
     *
     * @param string $code
     * @param float|null $score
     * @return string|null
     */
    public static function guess_variant(string $code, ?float $score): ?string {
        if (!self::has_variants($code)) {
            return null;
        }
        switch ($code) {
            case 'toefl_ibt':
                if ($score === null) {
                    return null;
                }
                // The 1 to 6 scale moves in half steps; anything else is the old total.
                return ($score <= 6 && fmod($score * 2, 1.0) == 0.0) ? 'band' : 'legacy';
            case 'toefl_itp':
                return ($score !== null && $score > 500) ? 'level1' : null;
            case 'ote':
                return ($score !== null && $score > 140) ? 'advanced' : null;
            case 'aptis':
                return 'general';
            default:
                return null;
        }
    }

    /**
     * Normalize a row given as an array, a stdClass or a database record.
     *
     * @param array|\stdClass $row
     * @return array
     */
    private static function normalize($row): array {
        $row = (array)$row;
        $scores = $row['scores'] ?? [];
        if (is_string($scores)) {
            $decoded = json_decode($scores, true);
            $scores = is_array($decoded) ? $decoded : [];
        }
        $row['scores'] = is_array($scores) ? $scores : [];
        $row['examcode'] = (string)($row['examcode'] ?? '');
        $row['examvariant'] = isset($row['examvariant']) && $row['examvariant'] !== '' ? (string)$row['examvariant'] : null;
        $row['status'] = (string)($row['status'] ?? 'taken');
        $row['overall'] = self::num($row['overall'] ?? null);
        return $row;
    }

    /**
     * A score as a float, or null for blank or non-numeric input.
     *
     * @param mixed $value
     * @return float|null
     */
    private static function num($value): ?float {
        if ($value === null || $value === '' || is_bool($value)) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || !is_numeric($value)) {
                return null;
            }
        }
        return is_numeric($value) ? (float)$value : null;
    }

    /**
     * Whether a value sits on the scale's step, allowing for float noise.
     *
     * @param float $value
     * @param float $min
     * @param float|null $step
     * @return bool
     */
    private static function on_step(float $value, float $min, ?float $step): bool {
        if ($step === null || $step <= 0) {
            return true;
        }
        $n = ($value - $min) / $step;
        return abs($n - round($n)) < 1e-6;
    }

    /**
     * Normalize a CEFR label typed or printed on a report. Aptis prints
     * A0 and C; both are kept as printed in cefrprinted.
     *
     * @param string|null $level
     * @return string|null
     */
    private static function clean_level(?string $level): ?string {
        $level = trim((string)$level);
        if ($level === '') {
            return null;
        }
        $upper = strtoupper($level);
        if ($upper === 'PRE-A1' || $upper === 'PREA1') {
            return 'Pre-A1';
        }
        if (in_array($upper, ['A0', 'C'], true) || in_array($upper, self::LEVELS, true)) {
            return $upper;
        }
        return null;
    }

    /**
     * Check a row before save.
     *
     * @param array $row examcode, examvariant, examname, status, testdate,
     *                   overall, scores (array or JSON), cefrprinted,
     *                   timing, timingnote
     * @return array ['errors' => [field => string], 'warnings' => [string]]
     *               Part fields are keyed part_<key>.
     */
    public static function validate(array $row): array {
        $rawoverall = $row['overall'] ?? null;
        $row = self::normalize($row);
        $errors = [];
        $warnings = [];
        $code = $row['examcode'];
        $exam = self::exam($code);
        if ($exam === null) {
            return ['errors' => ['examcode' => get_string('extexam_err_exam', 'local_meetinghouse_transcript')],
                'warnings' => []];
        }
        $def = self::variant($code, $row['examvariant']);
        if ($def === null) {
            $errors['examvariant'] = get_string('extexam_err_variant', 'local_meetinghouse_transcript');
            return ['errors' => $errors, 'warnings' => []];
        }
        if ($code === 'other' && trim((string)($row['examname'] ?? '')) === '') {
            $errors['examname'] = get_string('extexam_err_examname', 'local_meetinghouse_transcript');
        }
        if (!in_array($row['status'], self::STATUSES, true)) {
            $errors['status'] = get_string('extexam_err_status', 'local_meetinghouse_transcript');
        }

        $testdate = isset($row['testdate']) && $row['testdate'] !== '' ? (int)$row['testdate'] : null;
        // A day ahead of now, because the stored day sits at 12:00 UTC.
        if ($testdate && $testdate > time() + DAYSECS && $row['status'] !== 'awaiting') {
            $errors['testdate'] = get_string('extexam_err_future', 'local_meetinghouse_transcript');
        }
        if ($testdate && $testdate < time() - self::OLD_YEARS * 365 * DAYSECS) {
            $warnings[] = get_string('extexam_warn_old', 'local_meetinghouse_transcript', self::OLD_YEARS);
        }

        $timing = $row['timing'] ?? null;
        if ($timing !== null && $timing !== '') {
            if (!in_array($timing, self::TIMINGS, true)) {
                $errors['timing'] = get_string('extexam_err_timing', 'local_meetinghouse_transcript');
            } else if (trim((string)($row['timingnote'] ?? '')) === '') {
                $errors['timingnote'] = get_string('extexam_err_timingnote', 'local_meetinghouse_transcript');
            }
        }

        $printed = $row['cefrprinted'] ?? null;
        $printedclean = self::clean_level($printed);
        if ($printed !== null && trim((string)$printed) !== '' && $printedclean === null) {
            $errors['cefrprinted'] = get_string('extexam_err_cefr', 'local_meetinghouse_transcript');
        }

        // Scores only count for a result that is out.
        if ($row['status'] !== 'taken') {
            return ['errors' => $errors, 'warnings' => $warnings];
        }

        $overall = $row['overall'];
        if ($overall !== null) {
            $err = self::check_value(
                get_string('extexam_overall', 'local_meetinghouse_transcript'),
                $overall,
                $def['min'],
                $def['max'],
                $def['step']
            );
            if ($err !== null) {
                $errors['overall'] = $err;
            }
        } else if (is_string($rawoverall) && trim($rawoverall) !== '') {
            $errors['overall'] = get_string('extexam_err_number', 'local_meetinghouse_transcript');
        }

        $parts = $def['parts'] ?? [];
        $cefrparts = $exam['cefrparts'] ?? [];
        $partvalues = [];
        foreach ($row['scores'] as $key => $value) {
            if (in_array($key, ['grade', 'result', 'scale'], true)) {
                continue;
            }
            if ($value === null || $value === '') {
                continue;
            }
            if (in_array($key, $cefrparts, true)) {
                if (self::clean_level((string)$value) === null) {
                    $errors['part_' . $key] = get_string('extexam_err_cefr', 'local_meetinghouse_transcript');
                }
                continue;
            }
            if (!isset($parts[$key])) {
                $errors['part_' . $key] = get_string('extexam_err_part', 'local_meetinghouse_transcript', s($key));
                continue;
            }
            $num = self::num($value);
            $label = get_string('extexam_part_' . $key, 'local_meetinghouse_transcript');
            if ($num === null) {
                $errors['part_' . $key] = get_string('extexam_err_number', 'local_meetinghouse_transcript');
                continue;
            }
            [$pmin, $pmax, $pstep] = $parts[$key];
            $err = self::check_value($label, $num, $pmin, $pmax, $pstep);
            if ($err !== null) {
                $errors['part_' . $key] = $err;
                continue;
            }
            $partvalues[$key] = $num;
        }

        if (!isset($errors['overall']) && $overall !== null) {
            $rule = $def['overallrule'] ?? 'none';
            $computed = self::compute_overall($def, $partvalues);
            if ($computed !== null) {
                $diff = abs($computed - $overall);
                if (in_array($rule, ['ielts_mean', 'sum'], true) && $diff > 1e-6) {
                    $errors['overall'] = get_string(
                        'extexam_err_overall',
                        'local_meetinghouse_transcript',
                        self::fmt($computed)
                    );
                } else if (
                    in_array($rule, ['mean', 'itp', 'certificate'], true)
                        && $diff > max((float)($def['step'] ?? 1), 1e-6) + 1e-6
                ) {
                    $warnings[] = get_string(
                        'extexam_warn_overall',
                        'local_meetinghouse_transcript',
                        self::fmt($computed)
                    );
                }
            }
        }

        if (!$errors && $printedclean !== null && empty($exam['estimate'])) {
            $computed = self::table_level($code, $row['examvariant'], $overall);
            $printednorm = self::printed_reading($printedclean);
            if (
                $computed !== null && ($computed['cefr'] !== $printednorm['cefr']
                    || $computed['cefrqual'] !== $printednorm['cefrqual'])
            ) {
                $warnings[] = get_string('extexam_warn_printed', 'local_meetinghouse_transcript', (object)[
                    'printed' => $printedclean,
                    'computed' => self::level_text($computed['cefr'], $computed['cefrqual']),
                ]);
            }
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Range and step check for one value; the error string or null.
     *
     * @param string $label
     * @param float $value
     * @param float|int|null $min
     * @param float|int|null $max
     * @param float|int|null $step
     * @return string|null
     */
    private static function check_value(string $label, float $value, $min, $max, $step): ?string {
        if ($min !== null && $max !== null && ($value < $min - 1e-9 || $value > $max + 1e-9)) {
            return get_string(
                'extexam_err_range',
                'local_meetinghouse_transcript',
                (object)['field' => $label, 'min' => self::fmt((float)$min), 'max' => self::fmt((float)$max)]
            );
        }
        if ($step !== null && !self::on_step($value, (float)($min ?? 0), (float)$step)) {
            return get_string(
                'extexam_err_step',
                'local_meetinghouse_transcript',
                (object)['field' => $label, 'step' => self::fmt((float)$step)]
            );
        }
        return null;
    }

    /**
     * A number without trailing zeros: 6.5, 95, 0.1.
     *
     * @param float $value
     * @return string
     */
    public static function fmt(float $value): string {
        $text = rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
        return $text === '-0' ? '0' : $text;
    }

    /**
     * The overall the exam's own rule gives from its parts, or null when
     * the rule computes nothing or a part is missing.
     *
     * @param array $def
     * @param array $parts
     * @return float|null
     */
    private static function compute_overall(array $def, array $parts): ?float {
        $rule = $def['overallrule'] ?? 'none';
        $keys = $def['overallparts'] ?? [];
        if ($rule === 'none' || !$keys) {
            return null;
        }
        $values = [];
        foreach ($keys as $key) {
            if (!isset($parts[$key])) {
                return null;
            }
            $values[] = (float)$parts[$key];
        }
        $sum = array_sum($values);
        $mean = $sum / count($values);
        switch ($rule) {
            case 'ielts_mean':
                // IELTS rounds .25 up to .5 and .75 up to the next band. The
                // small offset keeps a mean of 6.25 from reading as 6.2499.
                return min(9.0, max(0.0, floor($mean * 2 + 0.5 + 1e-9) / 2));
            case 'sum':
                return $sum;
            case 'itp':
                return round($sum * 10 / 3);
            case 'mean':
            case 'certificate':
                $step = (float)($def['step'] ?? 1) ?: 1.0;
                return round($mean / $step) * $step;
        }
        return null;
    }

    /**
     * The overall to store: as reported, or computed by the exam's rule
     * when blank and the rule is exact (IELTS rounding, a sum).
     *
     * @param array $row
     * @return float|null
     */
    public static function overall(array $row): ?float {
        $row = self::normalize($row);
        if ($row['overall'] !== null) {
            return $row['overall'];
        }
        if ($row['status'] !== 'taken') {
            return null;
        }
        $def = self::variant($row['examcode'], $row['examvariant']);
        if ($def === null || !in_array($def['overallrule'] ?? 'none', ['ielts_mean', 'sum'], true)) {
            return null;
        }
        $parts = [];
        foreach ($row['scores'] as $key => $value) {
            $num = self::num($value);
            if ($num !== null) {
                $parts[$key] = $num;
            }
        }
        return self::compute_overall($def, $parts);
    }

    /**
     * The level of a score through the variant's own table.
     *
     * @param string $code
     * @param string|null $variant
     * @param float|null $score
     *
     * @return array|null ['cefr' => level, 'cefrqual' => null|below|orabove]
     */
    private static function table_level(string $code, ?string $variant, ?float $score): ?array {
        $def = self::variant($code, $variant);
        $exam = self::exam($code);
        if ($def === null || $score === null) {
            return null;
        }
        if (!empty($def['certificate'])) {
            return $score >= $def['certificate']['avg']
                ? ['cefr' => $def['certificate']['level'], 'cefrqual' => null] : null;
        }
        $table = $def['cefr'] ?? [];
        if (!$table) {
            return null;
        }
        return self::lookup_table($table, $score, $def['below'] ?? null, $def['orabove'] ?? null);
    }

    /**
     * Read a score through a level => lowest score table.
     *
     * @param array $table
     * @param float $score
     * @param string|null $below
     * @param string|null $orabove
     * @return array|null
     */
    private static function lookup_table(array $table, float $score, ?string $below, ?string $orabove): ?array {
        foreach ($table as $level => $min) {
            if ($score >= $min - 1e-9) {
                return ['cefr' => $level, 'cefrqual' => ($orabove !== null && $level === $orabove) ? 'orabove' : null];
            }
        }
        if ($below !== null) {
            return ['cefr' => $below, 'cefrqual' => 'below'];
        }
        $levels = array_keys($table);
        return ['cefr' => end($levels), 'cefrqual' => 'below'];
    }

    /**
     * A printed level as stored: Aptis A0 is Below A1 and Aptis C is
     * C1 or above.
     *
     * @param string $printed
     * @return array
     */
    private static function printed_reading(string $printed): array {
        if ($printed === 'A0') {
            return ['cefr' => 'A1', 'cefrqual' => 'below'];
        }
        if ($printed === 'C') {
            return ['cefr' => 'C1', 'cefrqual' => 'orabove'];
        }
        return ['cefr' => $printed, 'cefrqual' => null];
    }

    /**
     * A level with its qualifier in words: "Below B1", "C1 or above", "B2".
     *
     * @param string|null $cefr
     * @param string|null $qual
     * @return string
     */
    public static function level_text(?string $cefr, ?string $qual): string {
        if ($cefr === null || $cefr === '') {
            return '';
        }
        if ($qual === 'below') {
            return get_string('extexam_below', 'local_meetinghouse_transcript', $cefr);
        }
        if ($qual === 'orabove') {
            return get_string('extexam_orabove', 'local_meetinghouse_transcript', $cefr);
        }
        return $cefr;
    }

    /**
     * The CEFR reading of a row, as stored.
     *
     * Owner's table first; a level copied from the report wins over it;
     * STEP and ALCPT take NELT's estimate; otherwise none.
     *
     * @param array $row
     *
     * @return array cefr, cefrqual, cefrbasis, cefrlow, cefrhigh, estimatever
     */
    public static function cefr(array $row): array {
        $row = self::normalize($row);
        $none = ['cefr' => null, 'cefrqual' => null, 'cefrbasis' => 'none',
            'cefrlow' => null, 'cefrhigh' => null, 'estimatever' => null];
        $code = $row['examcode'];
        $exam = self::exam($code);
        if ($exam === null || $row['status'] !== 'taken') {
            return $none;
        }
        $overall = self::overall($row);

        if (!empty($exam['estimate'])) {
            if ($overall === null) {
                return $none;
            }
            $est = estimates::lookup($code, $overall);
            if ($est === null) {
                return $none;
            }
            return ['cefr' => $est['cefr'], 'cefrqual' => $est['qual'], 'cefrbasis' => 'estimate',
                'cefrlow' => $est['low'], 'cefrhigh' => $est['high'], 'estimatever' => $est['ver']];
        }

        $printed = !empty($exam['printslevel']) ? self::clean_level($row['cefrprinted'] ?? null) : null;
        if ($printed !== null) {
            $reading = self::printed_reading($printed);
            return ['cefrbasis' => 'printed'] + $reading + $none;
        }

        $level = self::table_level($code, $row['examvariant'], $overall);
        if ($level === null) {
            return $none;
        }
        return ['cefrbasis' => 'official'] + $level + $none;
    }

    /**
     * The GSE of a row, only where the owner reports on the GSE.
     *
     * @param array $row
     * @return float|null
     */
    public static function gse(array $row): ?float {
        $row = self::normalize($row);
        $exam = self::exam($row['examcode']);
        if ($exam === null || ($exam['gse'] ?? '') !== 'same' || $row['status'] !== 'taken') {
            return null;
        }
        return self::overall($row);
    }

    /**
     * The level of one part, for exams whose owner reads parts on their
     * own (TOEIC sections, Aptis skills) or reports them as levels
     * (EmSAT). Display text such as "B2", "Below A1" or "C1 or above".
     *
     * @param string $code
     * @param string|null $variant
     * @param string $part
     * @param float|int|string|null $value
     * @return string|null
     */
    public static function part_cefr(string $code, ?string $variant, string $part, $value): ?string {
        $exam = self::exam($code);
        $def = self::variant($code, $variant);
        if ($exam === null || $def === null || $value === null || $value === '') {
            return null;
        }
        if (in_array($part, $exam['cefrparts'] ?? [], true)) {
            return self::clean_level((string)$value);
        }
        $table = $def['partcefr'][$part] ?? null;
        $num = self::num($value);
        if (!$table || $num === null) {
            return null;
        }
        $level = self::lookup_table($table, $num, $def['partbelow'] ?? null, $def['partorabove'] ?? null);
        return $level === null ? null : self::level_text($level['cefr'], $level['cefrqual']);
    }

    /**
     * Exam name with its variant: "TOEFL iBT (1 to 6 scale)". An "Other
     * exam" gives the generic name; pages print the typed name instead.
     *
     * @param string $code
     * @param string|null $variant
     * @return string
     */
    public static function label(string $code, ?string $variant): string {
        $sm = get_string_manager();
        $component = 'local_meetinghouse_transcript';
        $namekey = 'extexam_name_' . $code;
        $name = $sm->string_exists($namekey, $component) ? get_string($namekey, $component) : $code;
        if (!self::has_variants($code)) {
            return $name;
        }
        // Without a variant this is the exam's own name, as pickers and
        // group headings use it; row_label() says when a row lacks one.
        if (($variant ?? '') === '') {
            return $name;
        }
        $variantkey = 'extexam_variant_' . $code . '_' . $variant;
        if ($sm->string_exists($variantkey, $component)) {
            return $name . ' (' . get_string($variantkey, $component) . ')';
        }
        return $name;
    }

    /**
     * The label of a stored result. A row of an exam with variants but
     * none recorded, such as a result moved from the old IELTS page, says
     * so (design 4.1) rather than passing for the bare exam.
     *
     * @param string $code
     * @param string|null $variant
     * @return string
     */
    public static function row_label(string $code, ?string $variant): string {
        if (($variant ?? '') !== '' || !self::has_variants($code)) {
            return self::label($code, $variant);
        }
        $sm = get_string_manager();
        $component = 'local_meetinghouse_transcript';
        $key = 'extexam_variant_' . $code . '_none';
        $note = $sm->string_exists($key, $component) ? get_string($key, $component)
            : get_string('extexam_variant_none', $component);
        return self::label($code, null) . ' (' . $note . ')';
    }

    /**
     * Exams offered on the public registration form, "other" last.
     *
     * @return array code => name
     */
    public static function registration_choices(): array {
        $choices = [];
        $component = 'local_meetinghouse_transcript';
        foreach (array_keys(self::exams()) as $code) {
            if ($code === 'other') {
                continue;
            }
            $choices[$code] = get_string('extexam_name_' . $code, $component);
        }
        $choices['other'] = get_string('extexam_name_other', $component);
        return $choices;
    }

    /**
     * Rank of a level on the CEFR scale (Pre-A1 0 to C2 6), or null.
     *
     * @param string|null $level
     * @return int|null
     */
    public static function level_rank(?string $level): ?int {
        $i = array_search((string)$level, self::LEVELS, true);
        return $i === false ? null : (int)$i;
    }
}
