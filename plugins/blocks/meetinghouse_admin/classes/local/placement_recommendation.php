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

use core_text;

/**
 * The level the placement course recommends for a student.
 *
 * The placement page and the Class progress report both read it here, so the
 * level a student was recommended cannot differ between the two.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class placement_recommendation {
    /** Mastery threshold: a student must get this fraction correct to "own" a level. */
    public const MASTERY = 0.80;

    /** The CEFR band of each placement level index; the last one means that band or above. */
    public const BANDS = ['Pre-A1', 'A1', 'A2', 'B1', 'B2'];

    /** The bands the fixed-form placement quiz tests, lowest first, with their level index. */
    private const QUIZ_BANDS = ['A1' => 1, 'A2' => 2, 'B1' => 3];

    /**
     * The placement course's grade items, sorted by the part each one plays.
     *
     * @param int $courseid Placement course, 0 for none
     * @return \stdClass items and categories (records keyed by id), map (role => grade item id, or
     *                   'cat_' and a category id for the writing total), quizid (0 for none)
     */
    public static function grade_map(int $courseid): \stdClass {
        global $DB;

        $out = (object) ['items' => [], 'categories' => [], 'map' => [], 'quizid' => 0];
        if (!$courseid) {
            return $out;
        }

        // The words that mark the fixed-form placement quiz by its name: the
        // school's own, from the block settings. With none set there is no such
        // quiz and the CAT, writing and speaking are read alone.
        // Keys are split on semicolons, not commas, because a quiz name may hold a
        // comma ("Reading, grammar and vocabulary") and so may its key.
        $quizkeys = array_filter(
            array_map('trim', explode(
                ';',
                core_text::strtolower((string) get_config('block_meetinghouse_admin', 'placementquizname'))
            )),
            fn($key) => $key !== ''
        );
        $isplacementquiz = function (string $name) use ($quizkeys): bool {
            foreach ($quizkeys as $key) {
                if (str_contains($name, $key)) {
                    return true;
                }
            }
            return false;
        };

        $out->categories = $DB->get_records(
            'grade_categories',
            ['courseid' => $courseid],
            'depth ASC, fullname ASC',
            'id,fullname,parent,depth'
        );
        $out->items = $DB->get_records_sql(
            "SELECT gi.id, gi.itemname, gi.itemtype, gi.itemmodule, gi.iteminstance,
                    gi.grademax, gi.categoryid
               FROM {grade_items} gi
              WHERE gi.courseid = :cid AND gi.itemtype IN ('mod', 'manual')
              ORDER BY gi.sortorder ASC",
            ['cid' => $courseid]
        );

        foreach ($out->items as $gi) {
            $n = core_text::strtolower($gi->itemname ?? '');
            if (str_contains($n, 'part 1') || str_contains($n, 'word level')) {
                $out->map['writing_p1'] = $gi->id;
            } else if (str_contains($n, 'part 2') || str_contains($n, 'alphabet')) {
                $out->map['writing_p2'] = $gi->id;
            } else if (str_contains($n, 'part 3') || str_contains($n, 'sentence')) {
                $out->map['writing_p3'] = $gi->id;
            } else if (str_contains($n, 'part 4') || str_contains($n, 'paragraph')) {
                $out->map['writing_p4'] = $gi->id;
            } else if (str_contains($n, 'speaking') || str_contains($n, 'oral')) {
                $out->map['speaking'] = $gi->id;
            } else if ($isplacementquiz($n) && ($gi->itemmodule ?? '') !== 'mhcat') {
                // The adaptive test may share the quiz's name; it is told apart
                // by its module, below.
                $out->map['quiz'] = $gi->id;
                if (($gi->itemmodule ?? '') === 'quiz') {
                    $out->quizid = (int) $gi->iteminstance;
                }
            }
            if (($gi->itemmodule ?? '') === 'mhcat') {
                $out->map['cat'] = $gi->id;
            }
        }

        // If the placement item was found but not as a quiz, look for the quiz
        // in the course by its name.
        if ($out->quizid === 0 && isset($out->map['quiz'])) {
            foreach ($DB->get_records('quiz', ['course' => $courseid], 'id ASC', 'id, name') as $q) {
                if ($isplacementquiz(core_text::strtolower($q->name))) {
                    $out->quizid = (int) $q->id;
                    break;
                }
            }
        }

        foreach ($out->categories as $gc) {
            if (str_contains(core_text::strtolower($gc->fullname ?? ''), 'writing')) {
                $out->map['writing_cat_total'] = 'cat_' . $gc->id;
            }
        }
        return $out;
    }

    /**
     * Mastery per band from one quiz attempt's question results.
     *
     * The placement is the highest band mastered with every band below it
     * mastered too. A question with no level in its name (an essay, say) is
     * not counted.
     *
     * @param iterable $results Rows with qname ("... CEFR-A1") and final_state
     * @return \stdClass bands, raw_correct, raw_total, mastered_level, inconsistent
     */
    public static function mastery(iterable $results): \stdClass {
        $out = (object) ['bands' => [], 'raw_correct' => 0, 'raw_total' => 0, 'mastered_level' => 0,
            'inconsistent' => false];
        $stats = [];
        foreach ($results as $qr) {
            if (!preg_match('/CEFR-([A-Z]\d\+?)/i', $qr->qname, $m)) {
                continue;
            }
            $band = strtoupper($m[1]);
            $stats[$band] = $stats[$band] ?? ['correct' => 0, 'total' => 0];
            $stats[$band]['total']++;
            $out->raw_total++;
            if ($qr->final_state === 'gradedright') {
                $stats[$band]['correct']++;
                $out->raw_correct++;
            }
        }

        $gap = false;
        foreach (self::QUIZ_BANDS as $band => $level) {
            $bs = $stats[$band] ?? ['correct' => 0, 'total' => 0];
            $pct = $bs['total'] > 0 ? ($bs['correct'] / $bs['total']) : 0;
            $mastered = $bs['total'] > 0 && $pct >= self::MASTERY;
            $out->bands[$band] = (object) [
                'correct' => $bs['correct'],
                'total' => $bs['total'],
                'pct' => $pct,
                'mastered' => $mastered,
            ];
            if (!$mastered) {
                $gap = true;
            } else if ($gap) {
                // A higher band passed above a failed one.
                $out->inconsistent = true;
            } else {
                $out->mastered_level = $level;
            }
        }
        return $out;
    }

    /**
     * Rubric score (0-5) to placement level index.
     * 0 = unenrollable (-1), 1 = Pre-A1 (0), 2 = A1 (1), 3 = A2 (2), 4 = B1 (3),
     * 5 = B2 or above (4).
     *
     * @param float $score Rubric score
     * @return int
     */
    public static function rubric_level(float $score): int {
        return $score < 0.5 ? -1 : min(4, (int) floor($score - 0.5));
    }

    /**
     * Writing total (0-15) to placement level index.
     * Parts 1, 3, 4 each scored /5. Part 2 (alphabet) is reference only.
     *
     * @param float $score Writing total
     * @return int
     */
    public static function writing_level(float $score): int {
        return self::rubric_level($score / 3.0);
    }

    /**
     * The recommended level from the parts a student has a result on.
     *
     * The quiz is the primary signal. Writing and speaking validate it: each
     * one two or more levels below the quiz pulls the recommendation down by
     * one. Without a quiz attempt they are weighed three to one.
     *
     * @param int|null $quiz Level index mastered on the quiz, null without an attempt
     * @param int|null $writing Writing level index, null when not marked
     * @param int|null $speaking Speaking level index, null when not marked
     * @return \stdClass level (index or null), writinggap and speakinggap (levels below the quiz, 0 for
     *                   no pull), noquiz (bool, the level rests on writing and speaking alone)
     */
    public static function combine(?int $quiz, ?int $writing, ?int $speaking): \stdClass {
        $out = (object) ['level' => null, 'writinggap' => 0, 'speakinggap' => 0, 'noquiz' => false];
        if ($quiz !== null) {
            $gap = fn(?int $level): int => ($level !== null && $level >= 0 && $quiz - $level >= 2) ? $quiz - $level : 0;
            $out->writinggap = $gap($writing);
            $out->speakinggap = $gap($speaking);
            $out->level = max(0, $quiz - ($out->writinggap ? 1 : 0) - ($out->speakinggap ? 1 : 0));
            return $out;
        }
        if ($writing === null && $speaking === null) {
            return $out;
        }
        $out->noquiz = true;
        $weighted = 0;
        $weights = 0;
        foreach ([[$writing, 0.75], [$speaking, 0.25]] as [$level, $weight]) {
            if ($level !== null && $level >= 0) {
                $weighted += $level * $weight;
                $weights += $weight;
            }
        }
        $out->level = $weights > 0 ? max(0, (int) round($weighted / $weights)) : null;
        return $out;
    }
}
