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
 * Placement review and group assignment - unified page.
 *
 * Pulls all grade items from the placement course, applies per-level
 * mastery analysis to the fixed-form placement quiz, rubric-aware scoring
 * for writing and speaking, weighted recommendations, flags concerns, and
 * lets the admin create named groups and assign students to them.
 *
 * The placement quiz is the quiz whose name carries one of the words in
 * the block setting placementquizname. It is scored by CEFR band mastery
 * (80% threshold) rather than raw totals. Each question name carries its
 * level (for example CEFR-A1). Placement = highest level where the student
 * meets the threshold AND all levels below also pass.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;

require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->libdir . '/enrollib.php');

require_login();
access::require_can(access::INTAKE);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/placement.php');
$PAGE->set_title(get_string('link_placement_review', $component));
$PAGE->set_heading(get_string('link_placement_review', $component));
$PAGE->set_pagelayout('admin');

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHA);

// Schools live in local_meetinghouse_transcript, which this block does not
// depend on; without it there is nothing to partition by. With it, a
// viewer bounded by a school picks only that school's cohorts, and a
// cohort id from another school is refused like one that does not exist.
$schoolscoped = class_exists('\\local_meetinghouse_transcript\\school_scope')
    && \local_meetinghouse_transcript\school_scope::is_scoped();
if ($schoolscoped) {
    if (\local_meetinghouse_transcript\school_scope::is_empty()) {
        echo $OUTPUT->header();
        echo $OUTPUT->notification(\local_meetinghouse_transcript\school_scope::empty_notice(), 'info');
        echo $OUTPUT->footer();
        exit;
    }
    if ($cohortid && !\local_meetinghouse_transcript\school_scope::can_see_cohort($cohortid)) {
        throw new moodle_exception('nopermissions', 'error', '', 'cohort');
    }
}

/** Mastery threshold: student must get this fraction correct to "own" a level. */
const BLOCK_MEETINGHOUSE_ADMIN_PLACEMENT_MASTERY = 0.80;

// Colors of the recommended placement levels, indexed as
// block_meetinghouse_admin_placement_rubric_level() returns them.
$levelcolors = [
    -1 => 'background:#8b0000;color:#fff', // Unenrollable: dark red.
];
foreach (['Pre-A1', 'A1', 'A2', 'B1', 'B2'] as $i => $band) {
    $levelcolors[$i] = \local_meetinghouse_core\cefr_mapper::band_style($band);
}

/**
 * The name of a recommended placement level.
 *
 * @param int $level -1 (unenrollable) to 4 (B2 or above)
 * @return string
 */
function block_meetinghouse_admin_placement_level_label(int $level): string {
    switch ($level) {
        case -1:
            return get_string('placement_level_unenrollable', 'block_meetinghouse_admin');
        case 4:
            return get_string('placement_level_b2plus', 'block_meetinghouse_admin');
    }
    // The CEFR codes themselves are the same in every language.
    return ['Pre-A1', 'A1', 'A2', 'B1'][$level] ?? get_string('placement_levelnumber', 'block_meetinghouse_admin', $level);
}

/**
 * Get per-level placement quiz mastery for a student by analyzing their quiz attempt.
 *
 * Queries the quiz attempt, groups questions by CEFR band (taken from a
 * question name such as "Reading 014 CEFR-A1"), and returns per-band stats.
 *
 * @param int $userid The student's user ID.
 * @param int $quizid The quiz activity ID.
 * @return object With ->bands, ->raw_correct, ->raw_total, ->mastered_level,
 *                ->has_attempt, ->inconsistent.
 */
function block_meetinghouse_admin_placement_quiz_mastery(int $userid, int $quizid): object {
    global $DB;

    $result = new stdClass();
    $result->bands = [];
    $result->raw_correct = 0;
    $result->raw_total = 0;
    $result->mastered_level = 0;
    $result->has_attempt = false;
    $result->inconsistent = false;

    // Get the student's best finished attempt.
    $attempt = $DB->get_record_sql(
        "SELECT qa.id, qa.uniqueid, qa.sumgrades
           FROM {quiz_attempts} qa
          WHERE qa.quiz = :quizid AND qa.userid = :userid AND qa.state = :state
          ORDER BY qa.sumgrades DESC, qa.timestart DESC",
        ['quizid' => $quizid, 'userid' => $userid, 'state' => 'finished'],
        IGNORE_MULTIPLE
    );

    if (!$attempt) {
        return $result;
    }
    $result->has_attempt = true;

    // Get per-question results from this attempt: the state of each
    // question's last step.
    $qresults = $DB->get_records_sql(
        "SELECT qat.id, q.name AS qname, qas.state AS final_state
           FROM {question_attempts} qat
           JOIN {question} q ON q.id = qat.questionid
      LEFT JOIN {question_attempt_steps} qas ON qas.questionattemptid = qat.id
                AND qas.sequencenumber = (SELECT MAX(qas2.sequencenumber)
                                            FROM {question_attempt_steps} qas2
                                           WHERE qas2.questionattemptid = qat.id)
          WHERE qat.questionusageid = :qubaid
          ORDER BY qat.slot ASC",
        ['qubaid' => $attempt->uniqueid]
    );

    // Group by CEFR band.
    $bandstats = [];
    foreach ($qresults as $qr) {
        // The CEFR level is read from the question name: "... CEFR-A1".
        if (!preg_match('/CEFR-([A-Z]\d\+?)/i', $qr->qname, $m)) {
            continue; // A question with no level in its name (an essay, say) is not counted.
        }
        $band = strtoupper($m[1]);
        if (!isset($bandstats[$band])) {
            $bandstats[$band] = ['correct' => 0, 'total' => 0];
        }
        $bandstats[$band]['total']++;
        $result->raw_total++;

        if ($qr->final_state === 'gradedright') {
            $bandstats[$band]['correct']++;
            $result->raw_correct++;
        }
    }

    // Calculate mastery per band.
    $orderedbands = ['A1', 'A2', 'B1'];
    foreach ($orderedbands as $band) {
        $bs = $bandstats[$band] ?? ['correct' => 0, 'total' => 0];
        $pct = $bs['total'] > 0 ? ($bs['correct'] / $bs['total']) : 0;
        $mastered = ($bs['total'] > 0 && $pct >= BLOCK_MEETINGHOUSE_ADMIN_PLACEMENT_MASTERY);
        $result->bands[$band] = (object) [
            'correct' => $bs['correct'],
            'total'   => $bs['total'],
            'pct'     => $pct,
            'mastered' => $mastered,
        ];
    }

    // Determine highest mastered level with cumulative requirement.
    $bandtolevel = ['A1' => 1, 'A2' => 2, 'B1' => 3];
    $highest = 0;
    foreach ($orderedbands as $band) {
        if (!$result->bands[$band]->mastered) {
            break;
        }
        $highest = $bandtolevel[$band];
    }
    $result->mastered_level = $highest;

    // Inconsistency check: fails lower band but passes higher one.
    foreach ($orderedbands as $i => $band) {
        if (!$result->bands[$band]->mastered) {
            for ($j = $i + 1; $j < count($orderedbands); $j++) {
                if ($result->bands[$orderedbands[$j]]->mastered) {
                    $result->inconsistent = true;
                    break 2;
                }
            }
        }
    }

    return $result;
}

/**
 * Get integrity indicators for a student's quiz attempt.
 *
 * Returns timing data and basic pattern flags. Detailed analysis
 * lives in integrity_report.php; this is the quick-flag version.
 *
 * @param int $userid The student's user ID.
 * @param int $quizid The quiz activity ID.
 * @return object With ->has_attempt, ->duration_seconds, ->avg_seconds,
 *                ->total_questions, ->flags (array of string flags).
 */
function block_meetinghouse_admin_placement_quiz_integrity(int $userid, int $quizid): object {
    global $DB;

    $result = new stdClass();
    $result->has_attempt = false;
    $result->duration_seconds = 0;
    $result->avg_seconds = 0;
    $result->total_questions = 0;
    $result->flags = [];

    // Get best finished attempt (same logic as mastery).
    $attempt = $DB->get_record_sql(
        "SELECT qa.id, qa.uniqueid, qa.timestart, qa.timefinish, qa.sumgrades
           FROM {quiz_attempts} qa
          WHERE qa.quiz = :quizid AND qa.userid = :userid AND qa.state = :state
          ORDER BY qa.sumgrades DESC, qa.timestart DESC",
        ['quizid' => $quizid, 'userid' => $userid, 'state' => 'finished'],
        IGNORE_MULTIPLE
    );

    if (!$attempt || !$attempt->timefinish) {
        return $result;
    }
    $result->has_attempt = true;
    $result->duration_seconds = (int) ($attempt->timefinish - $attempt->timestart);

    // Count questions in this attempt.
    $result->total_questions = (int) $DB->count_records(
        'question_attempts',
        ['questionusageid' => $attempt->uniqueid]
    );

    if ($result->total_questions > 0) {
        $result->avg_seconds = $result->duration_seconds / $result->total_questions;
    }

    if ($result->avg_seconds > 0 && $result->avg_seconds < 5) {
        // Extreme rush: less than 5 seconds per question on average.
        $result->flags[] = get_string(
            'placement_flag_extremerush',
            'block_meetinghouse_admin',
            round($result->avg_seconds, 1)
        );
    } else if ($result->avg_seconds > 0 && $result->avg_seconds < 10) {
        // Rushing: less than 10 seconds per question on average.
        $result->flags[] = get_string(
            'placement_flag_rushed',
            'block_meetinghouse_admin',
            round($result->avg_seconds, 1)
        );
    }

    // Flag: suspiciously uniform answer pattern.
    // The answer each question was left with, in attempt order: the value
    // on the last step that carries one.
    $answers = $DB->get_records_sql(
        "SELECT qat.id, qat.slot, qasd.value AS chosen
           FROM {question_attempts} qat
      LEFT JOIN {question_attempt_steps} qas ON qas.questionattemptid = qat.id
                AND qas.sequencenumber = (SELECT MAX(qas2.sequencenumber)
                                            FROM {question_attempt_steps} qas2
                                            JOIN {question_attempt_step_data} qasd2 ON qasd2.attemptstepid = qas2.id
                                           WHERE qas2.questionattemptid = qat.id AND qasd2.name = 'answer')
      LEFT JOIN {question_attempt_step_data} qasd ON qasd.attemptstepid = qas.id AND qasd.name = 'answer'
          WHERE qat.questionusageid = :qubaid
          ORDER BY qat.slot ASC",
        ['qubaid' => $attempt->uniqueid]
    );

    $choices = [];
    foreach ($answers as $ans) {
        if ($ans->chosen !== null && $ans->chosen !== '') {
            $choices[] = (int) $ans->chosen;
        }
    }

    if (count($choices) >= 10) {
        // Check for single-answer dominance (same choice > 70%).
        $counts = array_count_values($choices);
        $dominance = max($counts) / count($choices);
        if ($dominance >= 0.70) {
            $result->flags[] = get_string(
                'placement_flag_sameanswer',
                'block_meetinghouse_admin',
                round($dominance * 100)
            );
        }
    }

    return $result;
}

/**
 * Map GSE score to its CEFR sub-level (for displaying CAT results).
 *
 * @param float $gse
 * @param string|null $ceiling the CAT Quiz's highest level reported; past it the "Above" label
 */
function block_meetinghouse_admin_placement_gse_label(float $gse, ?string $ceiling = null): string {
    return \local_meetinghouse_core\cefr_mapper::gse_to_level($gse, $ceiling)['label'];
}

/**
 * Rubric score (0-5) to placement level index.
 * 0 = unenrollable (-1), 1 = Pre-A1 (0), 2 = A1 (1), 3 = A2 (2), 4 = B1 (3),
 * 5 = B2 or above (4).
 *
 * @param float $score Rubric score
 * @return int
 */
function block_meetinghouse_admin_placement_rubric_level(float $score): int {
    if ($score < 0.5) {
        return -1;
    }
    if ($score < 1.5) {
        return 0;
    }
    if ($score < 2.5) {
        return 1;
    }
    if ($score < 3.5) {
        return 2;
    }
    if ($score < 4.5) {
        return 3;
    }
    return 4;
}

/**
 * Writing total (0-15) to placement level index.
 * Parts 1, 3, 4 each scored /5. Part 2 (alphabet) is reference only.
 * Total = P1 + P3 + P4 = max 15. Average = total/3 = max 5.
 *
 * @param float $score Writing total
 * @return int
 */
function block_meetinghouse_admin_placement_writing_level(float $score): int {
    return block_meetinghouse_admin_placement_rubric_level($score / 3.0);
}

/**
 * Render a CEFR badge with the suite's CEFR colors (inline styles), one
 * light-to-dark ramp from Pre-A1 to C2.
 *
 * @param string $label Badge text
 * @param string|null $cefr CEFR level that picks the color, the label's first word when null
 * @return string HTML
 */
function block_meetinghouse_admin_placement_cefr_badge(string $label, ?string $cefr = null): string {
    if ($label === '-') {
        return '<span class="text-muted">-</span>';
    }
    // A label such as 'Above B2' takes its color from the level it opens with.
    $style = \local_meetinghouse_core\cefr_mapper::band_style($cefr ?? strtok($label, ' '));
    return '<span class="badge" style="' . $style . '">' . s($label) . '</span>';
}

/**
 * The badge of a rubric level: a dash below Pre-A1, as a rubric score
 * that low places nobody.
 *
 * @param int $level Placement level index
 * @return string HTML
 */
function block_meetinghouse_admin_placement_level_badge(int $level): string {
    if ($level < 0) {
        return block_meetinghouse_admin_placement_cefr_badge('-');
    }
    return block_meetinghouse_admin_placement_cefr_badge(
        block_meetinghouse_admin_placement_level_label($level),
        ['Pre-A1', 'A1', 'A2', 'B1', 'B2'][$level]
    );
}

/**
 * A student's final grade on one grade item, or null when there is none.
 *
 * @param int $userid Student user id
 * @param int $itemid Grade item id
 * @return float|null
 */
function block_meetinghouse_admin_placement_item_grade(int $userid, int $itemid): ?float {
    global $DB;
    $grade = $DB->get_field('grade_grades', 'finalgrade', [
        'itemid' => $itemid, 'userid' => $userid,
    ]);
    return ($grade !== false && $grade !== null) ? (float) $grade : null;
}

/**
 * A student's final grade on a grade category's total, or null when there is none.
 *
 * @param int $userid Student user id
 * @param int $categoryid Grade category id
 * @param int $courseid Course id
 * @return float|null
 */
function block_meetinghouse_admin_placement_category_grade(int $userid, int $categoryid, int $courseid): ?float {
    global $DB;
    $grade = $DB->get_field_sql(
        "SELECT gg.finalgrade
           FROM {grade_grades} gg
           JOIN {grade_items} gi ON gi.id = gg.itemid
          WHERE gi.courseid = :cid AND gi.itemtype = 'category'
            AND gi.iteminstance = :catid AND gg.userid = :uid",
        ['cid' => $courseid, 'catid' => $categoryid, 'uid' => $userid],
        IGNORE_MULTIPLE
    );
    return ($grade !== false && $grade !== null) ? (float) $grade : null;
}

/**
 * Analyze a student's placement data and generate a recommendation.
 *
 * Placement quiz mastery per level (80%) is the primary placement signal.
 * Writing and speaking are validators: if either is 2+ levels below the
 * quiz, the recommendation pulls down by 1 per divergent skill.
 *
 * @param object $s Student row
 * @param array $grades Final grades keyed by grade item id
 * @param array $itemmap Grade item ids keyed by role
 * @param object|null $mastery Quiz mastery data
 * @param object|null $integrity Integrity data
 * @param float|null $catgse CAT GSE score
 * @param string|null $catceiling CAT ceiling label
 * @return object Recommendation with flags and concerns
 */
function block_meetinghouse_admin_placement_analyze(
    object $s,
    array $grades,
    array $itemmap,
    ?object $mastery,
    ?object $integrity,
    ?float $catgse,
    ?string $catceiling = null
): object {
    $c = 'block_meetinghouse_admin';
    $a = new stdClass();
    $a->flags = [];
    $a->concerns = [];
    $a->quiz_mastery = $mastery;
    $a->integrity = $integrity;
    $a->cat_gse = $catgse;
    $a->cat_ceiling = $catceiling;
    $a->cat_cefr = $catgse !== null ? block_meetinghouse_admin_placement_gse_label($catgse, $catceiling) : null;

    // Writing sub-part flags.
    if (isset($itemmap['writing_p1']) && ($g = $grades[$itemmap['writing_p1']] ?? null) !== null) {
        if ($g < 4) {
            $a->flags[] = get_string('placement_flag_writingpart1', $c, round($g, 1));
        }
    }
    if (isset($itemmap['writing_p2']) && ($g = $grades[$itemmap['writing_p2']] ?? null) !== null) {
        if ($g < 0.5) {
            $a->concerns[] = get_string('placement_flag_noalphabet', $c);
        } else if ($g < 1) {
            $a->flags[] = get_string('placement_flag_alphabetincomplete', $c);
        }
    }
    if (isset($itemmap['writing_p3']) && ($g = $grades[$itemmap['writing_p3']] ?? null) !== null) {
        if ($g < 3) {
            $a->flags[] = get_string('placement_flag_writingpart3', $c, round($g, 1));
        }
    }
    if (isset($itemmap['writing_p4']) && ($g = $grades[$itemmap['writing_p4']] ?? null) !== null) {
        if ($g < 2.5) {
            $a->flags[] = get_string('placement_flag_writingpart4', $c, round($g, 1));
        }
    }
    if (isset($itemmap['speaking']) && ($g = $grades[$itemmap['speaking']] ?? null) !== null) {
        if ($g < 0.5) {
            $a->concerns[] = get_string('placement_flag_speakingzero', $c);
        }
    }

    // Quiz mastery flags.
    if ($mastery !== null && $mastery->has_attempt && $mastery->inconsistent) {
        $a->flags[] = get_string('placement_flag_inconsistent', $c);
    }

    // Integrity flags from timing/pattern analysis.
    if ($integrity !== null && $integrity->has_attempt) {
        foreach ($integrity->flags as $iflag) {
            $a->flags[] = $iflag;
        }
    }

    // Earlier English exams from the register against the quiz result (6.1).
    // Detection only: the flags never move the recommendation.
    if ($mastery !== null && $mastery->has_attempt && !empty($s->priors)) {
        $quizlabels = [0 => 'Pre-A1', 1 => 'A1', 2 => 'A2', 3 => 'B1'];
        $quizlabel = $quizlabels[$mastery->mastered_level] ?? null;
        if ($quizlabel !== null) {
            $quizflags = \local_meetinghouse_transcript\extexam\placement_check::flags($s->priors, $quizlabel);
            $s->extexam_flags = array_merge($s->extexam_flags ?? [], $quizflags);
            foreach ($quizflags as $flag) {
                $a->flags[] = $flag['detail'];
            }
        }
    }

    // Component levels.
    $quizlevel = null;
    $writinglevel = null;
    $speakinglevel = null;

    if ($mastery !== null && $mastery->has_attempt) {
        $quizlevel = $mastery->mastered_level;
    }

    if (isset($itemmap['writing_cat_total'])) {
        $wt = $grades[$itemmap['writing_cat_total']] ?? null;
        if ($wt !== null) {
            $writinglevel = block_meetinghouse_admin_placement_writing_level($wt);
        }
    }

    if (isset($itemmap['speaking'])) {
        $sp = $grades[$itemmap['speaking']] ?? null;
        if ($sp !== null) {
            $speakinglevel = block_meetinghouse_admin_placement_rubric_level($sp);
        }
    }

    $a->quiz_level = $quizlevel;
    $a->writing_level = $writinglevel;
    $a->speaking_level = $speakinglevel;

    // Combine: the quiz is primary, writing/speaking are adjusters.
    $base = $quizlevel;
    $pulldown = 0;

    if ($base !== null) {
        if ($writinglevel !== null && $writinglevel >= 0 && ($base - $writinglevel) >= 2) {
            $pulldown++;
            $a->flags[] = get_string('placement_flag_writingbelow', $c, $base - $writinglevel);
        }
        if ($speakinglevel !== null && $speakinglevel >= 0 && ($base - $speakinglevel) >= 2) {
            $pulldown++;
            $a->flags[] = get_string('placement_flag_speakingbelow', $c, $base - $speakinglevel);
        }
        $a->recommended_level = max(0, $base - $pulldown);
    } else if ($writinglevel !== null || $speakinglevel !== null) {
        // No quiz attempt: fall back to writing/speaking.
        $totalw = 0;
        $weighted = 0;
        if ($writinglevel !== null && $writinglevel >= 0) {
            $weighted += $writinglevel * 0.75;
            $totalw += 0.75;
        }
        if ($speakinglevel !== null && $speakinglevel >= 0) {
            $weighted += $speakinglevel * 0.25;
            $totalw += 0.25;
        }
        $a->recommended_level = $totalw > 0 ? max(0, (int) round($weighted / $totalw)) : null;
        $a->flags[] = get_string('placement_flag_noquiz', $c);
    } else {
        $a->recommended_level = null;
    }

    $a->flags = array_merge($a->concerns, $a->flags);

    // Band score: 0-100 composite showing strength within the recommended level.
    // Higher = stronger within the band. Used for sorting students within the same rec.
    $a->band_score = null;
    if ($a->recommended_level !== null && $mastery !== null && $mastery->has_attempt) {
        $rec = $a->recommended_level;
        $bandmap = [0 => null, 1 => 'A1', 2 => 'A2', 3 => 'B1'];
        $nextmap = [0 => 'A1', 1 => 'A2', 2 => 'B1', 3 => null];

        // Component 1: Mastery % of the placed band (40%).
        $placedband = $bandmap[$rec] ?? null;
        $placedpct = 0;
        if ($placedband && isset($mastery->bands[$placedband])) {
            $placedpct = $mastery->bands[$placedband]->pct;
        } else if ($rec === 0) {
            // Pre-A1: use A1 band inversely -- low A1 score confirms Pre-A1.
            $placedpct = isset($mastery->bands['A1'])
                ? max(0, 1.0 - $mastery->bands['A1']->pct) : 0.5;
        }

        // Component 2: Partial mastery of next band up (20%).
        $nextband = $nextmap[$rec] ?? null;
        $nextpct = 0;
        if ($nextband && isset($mastery->bands[$nextband])) {
            $nextpct = $mastery->bands[$nextband]->pct;
        }

        // Component 3: Writing alignment (20%). Default: no data.
        $walign = 0.5;
        if ($writinglevel !== null && $writinglevel >= 0) {
            $diff = $writinglevel - $rec;
            // At or above the recommendation, one below, two or more below.
            $walign = $diff >= 0 ? 1.0 : ($diff == -1 ? 0.5 : 0.25);
        }

        // Component 4: Speaking alignment (20%).
        $salign = 0.5;
        if ($speakinglevel !== null && $speakinglevel >= 0) {
            $diff = $speakinglevel - $rec;
            $salign = $diff >= 0 ? 1.0 : ($diff == -1 ? 0.5 : 0.25);
        }

        $a->band_score = (int) round(
            ($placedpct * 40) + ($nextpct * 20) + ($walign * 20) + ($salign * 20)
        );
    }

    return $a;
}

// Handle group assignment submission.
$assignedcount = 0;
$assignerrors  = [];
$assignnotices = [];

/**
 * Would these students join a same-named group that already holds another
 * school's students? Group names are only unique per course, and a shared
 * course holds several schools.
 *
 * @param int $groupid
 * @param int[] $userids
 * @param int[] $viewerschools The viewer's active schools; empty for a site admin
 * @return bool
 */
function block_meetinghouse_admin_placement_school_clash(int $groupid, array $userids, array $viewerschools = []): bool {
    global $DB;
    if (!$userids || !$DB->get_manager()->table_exists('local_meetinghouse_transcript_tenant_cohorts')) {
        return false;
    }
    // A school member is measured against their own schools, never against
    // schools read from the posted students: a list that names one student of
    // the other school would otherwise make that school's group look like home.
    $schools = $viewerschools;
    if (!$schools) {
        [$uin, $params] = $DB->get_in_or_equal(array_values($userids), SQL_PARAMS_NAMED, 'pu');
        $schools = $DB->get_fieldset_sql(
            "SELECT DISTINCT tc.tenantid
               FROM {local_meetinghouse_transcript_tenant_cohorts} tc
               JOIN {cohort_members} cm ON cm.cohortid = tc.cohortid
              WHERE cm.userid $uin",
            $params
        );
    }
    if (!$schools) {
        return false;
    }
    [$tin, $params] = $DB->get_in_or_equal($schools, SQL_PARAMS_NAMED, 'pt', false);
    $params['groupid'] = $groupid;
    return $DB->record_exists_sql(
        "SELECT 1
           FROM {groups_members} gm
           JOIN {cohort_members} cm ON cm.userid = gm.userid
           JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
          WHERE gm.groupid = :groupid AND tc.tenantid $tin",
        $params
    );
}

/**
 * Has the student a record in this class? Then leaving it is a move or a
 * promotion, which carry the record, not a corrected placement.
 *
 * @param int $groupid
 * @param int $userid
 * @return bool
 */
function block_meetinghouse_admin_placement_has_record(int $groupid, int $userid): bool {
    global $DB;
    $params = ['groupid' => $groupid, 'userid' => $userid];
    $dbman = $DB->get_manager();
    if (
        $dbman->table_exists('mhattendance_records') && $DB->record_exists_sql(
            "SELECT 1 FROM {mhattendance_records} r
               JOIN {mhattendance} a ON a.id = r.instanceid
              WHERE a.groupid = :groupid AND r.userid = :userid",
            $params
        )
    ) {
        return true;
    }
    return $dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups') && $DB->record_exists_sql(
        "SELECT 1 FROM {local_meetinghouse_transcript_exam_grades} g
           JOIN {local_meetinghouse_transcript_exams} e ON e.id = g.examid
           JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = e.schemeid
          WHERE sg.groupid = :groupid AND g.userid = :userid",
        $params
    );
}

/**
 * The classes a new placement replaces: the group this page last put the
 * student in, and any other class of the same course. Another course's group
 * is left alone unless this page made it, since a finished level's group is
 * what keeps that level's grades on the transcript.
 *
 * @param int $userid
 * @param int $courseid
 * @param int $groupid The group they are being placed in now
 * @return int[]
 */
function block_meetinghouse_admin_placement_replaced(int $userid, int $courseid, int $groupid): array {
    global $DB;
    $out = [];
    $earlier = (int) get_user_preferences('block_meetinghouse_admin_placedgroup', 0, $userid);
    if ($earlier && $earlier !== $groupid && groups_is_member($earlier, $userid)) {
        $out[$earlier] = $earlier;
    }
    if ($DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
        $sql = "SELECT DISTINCT cl.groupid
                  FROM {local_meetinghouse_hub_classes} cl
                  JOIN {groups_members} gm ON gm.groupid = cl.groupid AND gm.userid = :userid
                 WHERE cl.courseid = :courseid AND cl.groupid <> :groupid";
        foreach ($DB->get_fieldset_sql($sql, ['userid' => $userid, 'courseid' => $courseid, 'groupid' => $groupid]) as $gid) {
            $out[(int) $gid] = (int) $gid;
        }
    }
    return $out;
}

if ($action === 'assign' && confirm_sesskey()) {
    $groupsdata = json_decode(required_param('groups_data', PARAM_RAW), true);

    if (!empty($groupsdata) && is_array($groupsdata)) {
        foreach ($groupsdata as $gd) {
            $gname   = clean_param(trim($gd['name'] ?? ''), PARAM_TEXT);
            $tcourse = (int) ($gd['course'] ?? 0);
            $userids = $gd['users'] ?? [];
            if (empty($gname) || empty($tcourse) || empty($userids) || !is_array($userids)) {
                continue;
            }
            // The course comes from the posted data, so a school member is held
            // to the courses the picker offers: visible, never the site itself,
            // and not a course only other schools use.
            if (
                $schoolscoped && ($tcourse == SITEID || !$DB->record_exists('course', ['id' => $tcourse, 'visible' => 1])
                    || !\block_meetinghouse_admin\local\school::can_use_course($tcourse))
            ) {
                continue;
            }

            // The posted list is built client-side, so a school member is held
            // to their own school's students here as well. The students are
            // checked before the group is made, so a refused post leaves no
            // empty group behind.
            $placeids = [];
            foreach ($userids as $uid) {
                $uid = (int) $uid;
                if (!$uid) {
                    continue;
                }
                if ($schoolscoped && !\local_meetinghouse_transcript\school_scope::can_see_user($uid)) {
                    $assignerrors[] = get_string('placement_assign_notyours', 'block_meetinghouse_admin', $uid);
                    continue;
                }
                $placeids[] = $uid;
            }
            if (!$placeids) {
                continue;
            }

            $group = $DB->get_record('groups', ['courseid' => $tcourse, 'name' => $gname], '*', IGNORE_MULTIPLE);
            if (
                $group && (block_meetinghouse_admin_placement_school_clash(
                    (int) $group->id,
                    $placeids,
                    $schoolscoped ? \block_meetinghouse_admin\local\school::tenant_ids() : []
                )
                    || \block_meetinghouse_admin\local\school::group_is_elsewhere((int) $group->id))
            ) {
                $assignerrors[] = get_string('placement_group_otherschool', 'block_meetinghouse_admin', $gname);
                continue;
            }

            if (!$group) {
                $groupid = groups_create_group((object) [
                    'courseid' => $tcourse, 'name' => $gname,
                    'timecreated' => time(), 'timemodified' => time(),
                ]);
            } else {
                $groupid = $group->id;
            }

            foreach ($placeids as $uid) {
                try {
                    $ctx = context_course::instance($tcourse);
                    if (!is_enrolled($ctx, $uid)) {
                        $enrol = enrol_get_plugin('manual');
                        $instance = $DB->get_record('enrol', [
                            'courseid' => $tcourse, 'enrol' => 'manual', 'status' => 0,
                        ]);
                        if (!$instance) {
                            $iid = $enrol->add_default_instance(get_course($tcourse));
                            $instance = $DB->get_record('enrol', ['id' => $iid]);
                        }
                        $studentrole = $DB->get_record('role', ['shortname' => 'student']);
                        $enrol->enrol_user($instance, $uid, $studentrole->id);
                    }
                    if (!groups_is_member($groupid, $uid)) {
                        groups_add_member($groupid, $uid);
                    }
                    foreach (block_meetinghouse_admin_placement_replaced($uid, $tcourse, (int) $groupid) as $oldgroupid) {
                        if (block_meetinghouse_admin_placement_has_record($oldgroupid, $uid)) {
                            $assignerrors[] = get_string('placement_kept_oldgroup', 'block_meetinghouse_admin', (object) [
                                'student' => fullname($DB->get_record('user', ['id' => $uid])),
                                'group' => $DB->get_field('groups', 'name', ['id' => $oldgroupid]),
                            ]);
                            continue;
                        }
                        groups_remove_member($oldgroupid, $uid);
                    }
                    set_user_preference('block_meetinghouse_admin_placedgroup', (int) $groupid, $uid);
                    $assignedcount++;
                } catch (Exception $e) {
                    debugging('Placement assign error: ' . $e->getMessage(), DEBUG_DEVELOPER);
                    $assignerrors[] = get_string('placement_assign_failed', 'block_meetinghouse_admin', $uid);
                }
            }
            if (class_exists('\\local_meetinghouse_hub\\class_register')) {
                $assignnotices[(int) $groupid] = \local_meetinghouse_hub\class_register::missing_notice((int) $groupid);
            }
        }
    }
}

// Fetch base data.
$allcohorts = $schoolscoped
    ? \local_meetinghouse_transcript\school_scope::cohorts('id,name')
    : $DB->get_records('cohort', [], 'name ASC', 'id,name');

$placementcourseid = 0;
$placementcoursename = '';
if (!$courseid) {
    $ptcourse = $DB->get_record(
        'course',
        ['shortname' => \local_meetinghouse_core\institution::placement_course_shortname()],
        'id,fullname'
    );
    if ($ptcourse && $schoolscoped && !\block_meetinghouse_admin\local\school::can_use_course((int) $ptcourse->id)) {
        $ptcourse = false;
    }
    if ($ptcourse) {
        $courseid = (int) $ptcourse->id;
        $placementcourseid = $courseid;
        $placementcoursename = $ptcourse->fullname;
    }
} else {
    $crs = $DB->get_record('course', ['id' => $courseid], 'id,fullname,visible');
    // A hidden course, or one only other schools use, reads as one that does not exist.
    if (
        $crs && $schoolscoped
            && (!$crs->visible || !\block_meetinghouse_admin\local\school::can_use_course($courseid))
    ) {
        $crs = false;
        $courseid = 0;
    }
    if ($crs) {
        $placementcourseid = $courseid;
        $placementcoursename = $crs->fullname;
    }
}

// The words that mark the fixed-form placement quiz by its name: the
// school's own, from the block settings. With none set there is no such
// quiz and the page reads the CAT, writing and speaking only.
// Keys are split on semicolons, not commas, because a quiz name may hold a
// comma ("Reading, grammar and vocabulary") and so may its key.
$quizkeys = array_filter(
    array_map(
        'trim',
        explode(';', core_text::strtolower((string) get_config($component, 'placementquizname')))
    ),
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

// Discover grade items and quiz ID.
$gradeitems = [];
$gradecats  = [];
$itemmap    = [];
$placementquizid = 0;

if ($courseid) {
    $gradecats = $DB->get_records(
        'grade_categories',
        ['courseid' => $courseid],
        'depth ASC, fullname ASC',
        'id,fullname,parent,depth'
    );

    $gradeitems = $DB->get_records_sql(
        "SELECT gi.id, gi.itemname, gi.itemtype, gi.itemmodule, gi.iteminstance,
                gi.grademax, gi.categoryid
           FROM {grade_items} gi
          WHERE gi.courseid = :cid AND gi.itemtype IN ('mod', 'manual')
          ORDER BY gi.sortorder ASC",
        ['cid' => $courseid]
    );

    foreach ($gradeitems as $gi) {
        $n = core_text::strtolower($gi->itemname ?? '');
        if (str_contains($n, 'part 1') || str_contains($n, 'word level')) {
            $itemmap['writing_p1'] = $gi->id;
        } else if (str_contains($n, 'part 2') || str_contains($n, 'alphabet')) {
            $itemmap['writing_p2'] = $gi->id;
        } else if (str_contains($n, 'part 3') || str_contains($n, 'sentence')) {
            $itemmap['writing_p3'] = $gi->id;
        } else if (str_contains($n, 'part 4') || str_contains($n, 'paragraph')) {
            $itemmap['writing_p4'] = $gi->id;
        } else if (str_contains($n, 'speaking') || str_contains($n, 'oral')) {
            $itemmap['speaking'] = $gi->id;
        } else if ($isplacementquiz($n) && ($gi->itemmodule ?? '') !== 'mhcat') {
            // The adaptive test may share the quiz's name; it is told apart
            // by its module, below.
            $itemmap['quiz'] = $gi->id;
            // Get the quiz ID if this is a quiz module grade item.
            if (($gi->itemmodule ?? '') === 'quiz') {
                $placementquizid = (int) $gi->iteminstance;
            }
        }
        // Detect CAT quiz grade item (informational).
        if (($gi->itemmodule ?? '') === 'mhcat') {
            $itemmap['cat'] = $gi->id;
        }
    }

    // If the placement item was found but not as a quiz, look for the quiz
    // in the course by its name.
    if ($placementquizid === 0 && isset($itemmap['quiz'])) {
        $quizzes = $DB->get_records_sql(
            "SELECT q.id, q.name FROM {quiz} q WHERE q.course = :cid",
            ['cid' => $courseid]
        );
        foreach ($quizzes as $q) {
            if ($isplacementquiz(core_text::strtolower($q->name))) {
                $placementquizid = (int) $q->id;
                break;
            }
        }
    }

    foreach ($gradecats as $gc) {
        $cn = core_text::strtolower($gc->fullname ?? '');
        if (str_contains($cn, 'writing')) {
            $itemmap['writing_cat_total'] = 'cat_' . $gc->id;
        }
    }
}

// Fetch student data.
$students = [];
// The admin block depends only on core, so the register is optional here.
$extexamon = class_exists('\\local_meetinghouse_transcript\\extexam\\placement_check')
    && has_capability('local/meetinghouse_transcript:viewextexams', context_system::instance());

if ($cohortid && $courseid) {
    // One row a student, however many enrolment methods put them in the course.
    $members = $DB->get_records_sql(
        "SELECT u.id, u.email, " . implode(', ', array_map(
            fn($f) => 'u.' . $f,
            \core_user\fields::get_name_fields()
        )) . "
           FROM {user} u
           JOIN {cohort_members} cm ON cm.userid = u.id
          WHERE cm.cohortid = :cohortid AND u.deleted = 0
            AND EXISTS (SELECT 1
                          FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                         WHERE ue.userid = u.id AND e.courseid = :courseid)
          ORDER BY u.firstname ASC, u.lastname ASC",
        ['cohortid' => $cohortid, 'courseid' => $courseid]
    );

    foreach ($members as $user) {
        $s = new stdClass();
        $s->id = $user->id;
        $s->name = fullname($user);
        $s->priors = null;
        $s->extexam_flags = [];

        $s->grades = [];
        foreach ($gradeitems as $gi) {
            $s->grades[$gi->id] = block_meetinghouse_admin_placement_item_grade($user->id, $gi->id);
        }

        foreach ($gradecats as $gc) {
            $cn = core_text::strtolower($gc->fullname ?? '');
            if (str_contains($cn, 'writing')) {
                $s->grades['cat_' . $gc->id] = block_meetinghouse_admin_placement_category_grade(
                    $user->id,
                    $gc->id,
                    $courseid
                );
            }
        }

        // Quiz per-level mastery and integrity analysis.
        $mastery = null;
        $integrity = null;
        if ($placementquizid > 0) {
            $mastery = block_meetinghouse_admin_placement_quiz_mastery($user->id, $placementquizid);
            $integrity = block_meetinghouse_admin_placement_quiz_integrity($user->id, $placementquizid);
        }

        // CAT result (informational only).
        $catgse = null;
        $catconfidence = null;
        $catcefr = null;
        $catceiling = null;
        if (isset($itemmap['cat'])) {
            $catgse = block_meetinghouse_admin_placement_item_grade($user->id, $itemmap['cat']);
            // Load mhcat attempt for confidence scoring.
            $catattempt = $DB->get_record_sql(
                "SELECT ca.*, cq.reportceiling FROM {mhcat_attempts} ca
                   JOIN {mhcat} cq ON cq.id = ca.catquizid
                  WHERE ca.userid = :uid AND cq.course = :cid AND ca.status = 'completed'
                  ORDER BY ca.timemodified DESC",
                ['uid' => $user->id, 'cid' => $courseid],
                IGNORE_MULTIPLE
            );
            if ($catattempt) {
                if ($extexamon) {
                    $s->priors = \local_meetinghouse_transcript\extexam\placement_check::priors(
                        (int) $user->id,
                        (int) $catattempt->timemodified,
                        \local_meetinghouse_transcript\extexam\placement_check::is_entry_sitting((int) $catattempt->id)
                    );
                }
                $catgse = (float) $catattempt->gselevel;
                $catceiling = $catattempt->reportceiling ?: null;
                // Past the ceiling staff see the estimate itself (ruling N1), as
                // the mod_mhcat staff pages do; the capped label still places.
                $s->cat_staff = null;
                if (
                    class_exists('\\mod_mhcat\\cefr_mapper')
                        && ($catrec = $DB->get_record('mhcat', ['id' => $catattempt->catquizid]))
                ) {
                    $catp = (new \mod_mhcat\cefr_mapper($catrec))->get_placement(
                        (float) $catattempt->currenttheta,
                        (float) $catattempt->currentse
                    );
                    $s->cat_staff = !empty($catp['above']) ? $catp : null;
                }
                // The stored cefrlevel keeps the level table in force when
                // the attempt finished; the GSE is read through today's.
                $catcefr = \local_meetinghouse_core\cefr_mapper::gse_to_band($catgse, $catceiling)
                    ?? $catattempt->cefrlevel;
                // Compute confidence if integrity_analyzer is available.
                if (class_exists('\\mod_mhcat\\integrity_analyzer')) {
                    $catquizinstance = $DB->get_record('mhcat', ['id' => $catattempt->catquizid]);
                    if ($catquizinstance) {
                        $catresps = $DB->get_records_sql(
                            "SELECT r.*, i.difficulty FROM {mhcat_responses} r
                               JOIN {mhcat_items} i ON i.id = r.itemid
                              WHERE r.attemptid = :aid ORDER BY r.sequencenumber",
                            ['aid' => $catattempt->id]
                        );
                        $analyzer = new \mod_mhcat\integrity_analyzer(
                            $catquizinstance,
                            $catattempt,
                            $catresps
                        );
                        $integ = $analyzer->analyze();

                        // Earlier exams sit beside the effort check and never
                        // lower its confidence: a stale or wrong exam is not the
                        // sitting's fault.
                        if ($extexamon && $s->priors && $catcefr) {
                            $extraflags = \local_meetinghouse_transcript\extexam\placement_check::flags(
                                $s->priors,
                                (string) $catcefr
                            );
                            $s->extexam_flags = array_merge($s->extexam_flags, $extraflags);
                            $integ->flags = array_merge($integ->flags, $extraflags);
                        }

                        $catconfidence = $integ;
                    }
                }
            }
        }
        if ($extexamon && $s->priors === null) {
            $s->priors = \local_meetinghouse_transcript\extexam\placement_check::priors((int) $user->id, time(), true);
        }
        $s->cat_confidence = $catconfidence;
        $s->cat_cefr_raw = $catcefr;

        // Assigned courses and groups (excluding the placement course).
        $groupsbycourse = [];
        $usergroups = $DB->get_records_sql(
            "SELECT g.id, g.courseid, g.name
               FROM {groups} g
               JOIN {groups_members} gm ON gm.groupid = g.id
              WHERE gm.userid = :uid
              ORDER BY g.name ASC",
            ['uid' => $user->id]
        );
        foreach ($usergroups as $g) {
            $groupsbycourse[$g->courseid][] = $g->name;
        }
        $s->assignments = $DB->get_records_sql(
            "SELECT DISTINCT c.id AS courseid, c.fullname AS coursename
               FROM {course} c
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid = :uid AND c.id <> :ptcourse AND c.id <> :siteid
              ORDER BY c.fullname ASC",
            ['uid' => $user->id, 'ptcourse' => $courseid, 'siteid' => SITEID]
        );
        foreach ($s->assignments as $asg) {
            $asg->groupnames = implode(', ', $groupsbycourse[$asg->courseid] ?? []);
        }

        $s->analysis = block_meetinghouse_admin_placement_analyze(
            $s,
            $s->grades,
            $itemmap,
            $mastery,
            $integrity,
            $catgse,
            $catceiling
        );
        $students[] = $s;
    }
}

// Output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_placement_review', $component));

if ($assignedcount > 0) {
    echo $OUTPUT->notification(get_string('placement_assigned', $component, $assignedcount), 'success');
}
foreach ($assignerrors as $err) {
    echo $OUTPUT->notification(s($err), 'error');
}
foreach (array_filter($assignnotices) as $notice) {
    echo $OUTPUT->notification($notice, 'warning');
}

// Step 1: Selectors.
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
echo html_writer::start_div('card p-3');
echo html_writer::tag('h5', get_string('placement_select_heading', $component));
echo html_writer::start_div('row g-3');

echo html_writer::start_div('col-md-4');
echo html_writer::tag(
    'label',
    get_string('placement_cohort', $component),
    ['class' => 'form-label fw-bold', 'for' => 'placement-cohortid']
);
$cohortopt = [0 => get_string('placement_selectcohort', $component)];
foreach ($allcohorts as $c) {
    $cohortopt[$c->id] = format_string($c->name);
}
echo html_writer::select($cohortopt, 'cohortid', $cohortid, false, ['class' => 'form-select', 'id' => 'placement-cohortid']);
echo html_writer::end_div();

echo html_writer::start_div('col-md-4 d-flex align-items-end');
if ($placementcoursename) {
    echo html_writer::div(get_string(
        'placement_course',
        $component,
        html_writer::tag('strong', format_string($placementcoursename))
    ), 'text-muted small');
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $placementcourseid]);
} else {
    echo html_writer::div(get_string(
        'placement_nocourse',
        $component,
        s(\local_meetinghouse_core\institution::placement_course_shortname())
    ), 'text-danger small');
}
echo html_writer::end_div();

echo html_writer::start_div('col-md-2 d-flex align-items-end');
echo html_writer::tag('button', get_string('placement_load', $component), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_div();

echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

// Student table.
if (!empty($students) && $courseid) {
    $total   = count($students);
    $scored  = count(array_filter($students, fn($s) => $s->analysis->recommended_level !== null));
    $flagged = count(array_filter($students, fn($s) => !empty($s->analysis->flags)));

    echo html_writer::start_div('d-flex gap-3 mb-3');
    foreach (
        [
        [get_string('placement_stat_students', $component), $total, 'text-bg-secondary'],
        [get_string('placement_stat_scored', $component), "$scored/$total", 'text-bg-info'],
        [get_string('placement_stat_flagged', $component), $flagged, $flagged > 0 ? 'text-bg-warning' : 'text-bg-secondary'],
        ] as [$label, $val, $badge]
    ) {
        echo html_writer::div(
            html_writer::tag('span', $val, ['class' => "badge $badge fs-6"])
            . html_writer::div($label, 'small text-muted'),
            'text-center'
        );
    }
    echo html_writer::end_div();

    // Detected items info.
    $det = [];
    foreach ([1, 2, 3, 4] as $part) {
        if (isset($itemmap['writing_p' . $part])) {
            $det[] = get_string('placement_det_writingpart', $component, $part);
        }
    }
    if (isset($itemmap['speaking'])) {
        $det[] = get_string('placement_det_speaking', $component);
    }
    if ($placementquizid > 0) {
        $det[] = get_string('placement_det_quiz', $component, $placementquizid);
    }
    if (isset($itemmap['cat'])) {
        $det[] = get_string('placement_det_cat', $component);
    }
    echo html_writer::start_div('alert alert-info py-2 small');
    echo get_string('placement_detected', $component, s(implode(', ', $det)));
    echo html_writer::empty_tag('br');
    echo get_string('placement_method', $component, BLOCK_MEETINGHOUSE_ADMIN_PLACEMENT_MASTERY * 100);
    if ($placementquizid > 0) {
        $reporturl = new moodle_url('/blocks/meetinghouse_admin/integrity_report.php', [
            'cohortid' => $cohortid, 'courseid' => $courseid,
        ]);
        echo html_writer::empty_tag('br') . html_writer::link($reporturl, get_string('placement_viewintegrity', $component));
    }
    echo html_writer::end_div();

    $th = fn(string $text, string $sort = '', string $class = ''): string => html_writer::tag(
        'th',
        s($text),
        array_filter(['class' => $class, 'data-sort' => $sort])
    );

    echo '<div class="table-responsive">';
    echo html_writer::start_tag('table', ['class' => 'table table-sm table-striped align-middle', 'id' => 'placement-table']);
    echo '<thead class="table-dark"><tr>';
    echo html_writer::tag(
        'th',
        html_writer::empty_tag('input', ['type' => 'checkbox', 'id' => 'select-all-visible',
        'title' => get_string('placement_selectallvisible', $component),
        'aria-label' => get_string('placement_selectallvisible', $component)]),
        ['class' => 'text-center', 'style' => 'width:30px']
    );
    echo $th(get_string('placement_col_name', $component), 'text');
    if ($extexamon) {
        echo $th(get_string('extexam_col_earlier', 'local_meetinghouse_transcript'), 'text');
    }
    foreach (['A1', 'A2', 'B1'] as $band) {
        echo $th(get_string('placement_col_quizband', $component, $band), 'num', 'text-center');
    }
    echo $th(get_string('placement_col_quizlevel', $component), 'text', 'text-center');
    echo $th(get_string('placement_col_catlevel', $component), 'text', 'text-center');
    echo $th(get_string('placement_col_catconfidence', $component), 'num', 'text-center');
    echo $th(get_string('placement_col_writing', $component), 'num', 'text-center');
    echo $th(get_string('placement_col_speaking', $component), 'num', 'text-center');
    echo $th(get_string('placement_col_recommendation', $component), 'text', 'text-center');
    echo $th(get_string('placement_col_bandscore', $component), 'num', 'text-center');
    echo $th(get_string('placement_col_assigned', $component), 'text');
    echo $th(get_string('placement_col_flags', $component));
    echo '</tr></thead><tbody>';

    $dash = '<td class="text-center text-muted">-</td>';

    foreach ($students as $s) {
        $a = $s->analysis;
        $rc = '';
        if (!empty($a->concerns)) {
            $rc = 'table-danger';
        } else if (!empty($a->flags)) {
            $rc = 'table-warning';
        }

        echo "<tr class=\"$rc\" data-userid=\"{$s->id}\" data-rec=\"" . ($a->recommended_level ?? '') . "\">";
        echo '<td class="text-center"><input type="checkbox" class="student-check" value="' . $s->id . '"></td>';
        echo '<td class="text-nowrap"><strong>' . s($s->name) . '</strong>';
        echo '</td>';
        if ($extexamon) {
            echo '<td><small>' . \local_meetinghouse_transcript\extexam\placement_check::cell($s->priors ?? [], $s->extexam_flags)
                . '</small></td>';
        }

        // Quiz per-band mastery columns.
        $qm = $a->quiz_mastery;
        foreach (['A1', 'A2', 'B1'] as $band) {
            if ($qm !== null && $qm->has_attempt && isset($qm->bands[$band])) {
                $b = $qm->bands[$band];
                $pct = $b->total > 0 ? round($b->pct * 100) : 0;
                if ($b->mastered) {
                    $cls = 'text-center text-success fw-bold';
                } else if ($b->total > 0 && $pct < 50) {
                    $cls = 'text-center text-danger';
                } else {
                    $cls = 'text-center text-warning';
                }
                echo "<td class=\"$cls\">{$b->correct}/{$b->total} <small>({$pct}%)</small></td>";
            } else {
                echo $dash;
            }
        }

        // Quiz mastery level.
        if ($qm !== null && $qm->has_attempt) {
            $level = ($a->quiz_level !== null && $a->quiz_level > 0) ? (int) $a->quiz_level : 0;
            echo '<td class="text-center">'
                . block_meetinghouse_admin_placement_cefr_badge(block_meetinghouse_admin_placement_level_label($level));
            echo '<br><small class="text-muted">' . $qm->raw_correct . '/' . $qm->raw_total . '</small></td>';
        } else {
            echo '<td class="text-center text-muted">' . get_string('placement_noattempt', $component) . '</td>';
        }

        // CAT result with CEFR badge.
        if ($a->cat_gse !== null) {
            $catcefrdisplay = $a->cat_cefr ?? block_meetinghouse_admin_placement_gse_label($a->cat_gse, $a->cat_ceiling);
            // Past the ceiling the number would read as a higher level, so only its floor is shown.
            $catgsedisplay = \local_meetinghouse_core\cefr_mapper::is_above($catcefrdisplay)
                ? \local_meetinghouse_core\cefr_mapper::above_gse($a->cat_ceiling) . '+'
                : round($a->cat_gse, 1);
            $staffp = $s->cat_staff ?? null;
            if ($staffp) {
                $catgsedisplay = (int) round((float) $staffp['raw_gse']) . ' ('
                    . get_string('rangeto', 'mhcat', (object) ['lower' => (int) round((float) $staffp['gse_lower']),
                        'upper' => (int) round((float) $staffp['gse_upper'])]) . ')';
            }
            echo '<td class="text-center">' . block_meetinghouse_admin_placement_cefr_badge($catcefrdisplay)
                . ($staffp ? '<br><small class="text-muted">' . s(get_string('estimatelevel', 'mhcat', $staffp['est_sub']))
                    . '</small>' : '')
                . '<br><small class="text-muted">' . get_string('placement_gse', $component, s($catgsedisplay))
                . '</small></td>';
        } else {
            echo $dash;
        }

        // CAT Confidence.
        $cc = $s->cat_confidence ?? null;
        if ($cc !== null) {
            if ($cc->confidence >= 80) {
                $ccstyle = 'background:#27ae60;color:#fff;';
            } else if ($cc->confidence >= 50) {
                $ccstyle = 'background:#f39c12;color:#000;';
            } else {
                $ccstyle = 'background:#c0392b;color:#fff;';
            }
            $ctooltip = [];
            foreach ($cc->flags as $f) {
                $ctooltip[] = '[' . strtoupper($f['severity']) . '] ' . strip_tags($f['detail']);
            }
            $ttip = !empty($ctooltip) ? implode("&#10;", $ctooltip) : get_string('placement_noconcerns', $component);
            echo '<td class="text-center"><span class="badge" style="' . $ccstyle . ';cursor:help" title="' . s($ttip) . '">'
                . $cc->confidence . '%</span>';
            if ($cc->severity === 'high') {
                echo ' <span title="' . s(get_string('placement_highseverity', $component))
                    . '" style="cursor:help">&#9888;</span>';
            }
            echo '</td>';
        } else {
            echo $dash;
        }

        // Writing total with CEFR badge.
        $wc = isset($itemmap['writing_cat_total']) ? ($s->grades[$itemmap['writing_cat_total']] ?? null) : null;
        if ($wc !== null) {
            echo '<td class="text-center">' . round($wc, 1)
                . ' <small class="text-muted">' . get_string('placement_average', $component, round($wc / 3, 1))
                . '</small><br>'
                . block_meetinghouse_admin_placement_level_badge(block_meetinghouse_admin_placement_writing_level($wc))
                . '</td>';
        } else {
            echo $dash;
        }

        // Speaking with CEFR badge.
        $sp = isset($itemmap['speaking']) ? ($s->grades[$itemmap['speaking']] ?? null) : null;
        if ($sp !== null) {
            $spc = ($sp < 0.5) ? ' text-danger fw-bold' : '';
            echo "<td class=\"text-center$spc\">" . round($sp, 1) . '<br>'
                . block_meetinghouse_admin_placement_level_badge(block_meetinghouse_admin_placement_rubric_level($sp))
                . '</td>';
        } else {
            echo $dash;
        }

        // Final recommendation.
        if ($a->recommended_level !== null) {
            $bg = $levelcolors[$a->recommended_level] ?? 'background:#6c757d;color:#fff';
            echo "<td class=\"text-center\"><span class=\"badge\" style=\"$bg\">"
                . s(block_meetinghouse_admin_placement_level_label((int) $a->recommended_level)) . '</span></td>';
        } else {
            echo '<td class="text-center text-muted">' . get_string('placement_noscores', $component) . '</td>';
        }

        // Band score.
        if ($a->band_score !== null) {
            $bs = $a->band_score;
            if ($bs >= 70) {
                $bsstyle = 'background:#27ae60;color:#fff';
            } else if ($bs >= 45) {
                $bsstyle = 'background:#f39c12;color:#000';
            } else {
                $bsstyle = 'background:#c0392b;color:#fff';
            }
            echo '<td class="text-center"><span class="badge" style="' . $bsstyle . '">' . $bs . '</span></td>';
        } else {
            echo $dash;
        }

        // Assigned course(s) and group(s).
        if (!empty($s->assignments)) {
            echo '<td><small>';
            $parts = [];
            foreach ($s->assignments as $asg) {
                $label = format_string($asg->coursename);
                if (!empty($asg->groupnames)) {
                    $label .= ' <span class="badge" style="background:#2471a3;color:#fff;font-size:0.75em">'
                        . s($asg->groupnames) . '</span>';
                }
                $parts[] = $label;
            }
            echo implode('<br>', $parts);
            echo '</small></td>';
        } else {
            echo '<td class="text-muted"><small>' . get_string('placement_unassigned', $component) . '</small></td>';
        }

        // Flags.
        echo '<td>';
        foreach ($a->flags as $f) {
            $fb = in_array($f, $a->concerns) ? 'bg-danger text-white' : 'bg-warning text-dark';
            echo "<span class=\"badge $fb d-block mb-1\" style=\"font-size:0.7em;white-space:normal\">" . s($f) . '</span>';
        }
        echo '</td></tr>';
    }

    echo '</tbody></table></div>';

    // Group assignment bar (sticky at bottom).
    [$usablesql, $usableparams] = \block_meetinghouse_admin\local\school::course_usable_sql('c.id', 'ptc');
    $targetcourses = $DB->get_records_sql(
        "SELECT c.id, c.fullname
           FROM {course} c
          WHERE c.visible = 1" . ($usablesql === '' ? '' : " AND $usablesql") . "
       ORDER BY c.fullname ASC",
        $usableparams
    );
    unset($targetcourses[SITEID]);

    echo html_writer::start_div('shadow-lg', [
        'id' => 'assign-bar',
        'style' => 'position:fixed;bottom:0;left:0;right:0;background:#2c3e50;padding:12px 24px;display:none;z-index:1050',
    ]);
    echo html_writer::start_tag('form', [
        'method' => 'post', 'action' => $PAGE->url->out(false), 'id' => 'assign-form',
        'class' => 'd-flex align-items-center gap-3 flex-wrap',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'assign']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cohortid', 'value' => $cohortid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'groups_data', 'id' => 'groups-data-input']);

    echo html_writer::tag(
        'span',
        get_string('placement_selectedcount', $component, 0),
        ['id' => 'selected-count', 'style' => 'color:#fff;font-weight:bold;min-width:120px']
    );

    echo html_writer::empty_tag('input', ['type' => 'text', 'id' => 'group-name-input',
        'class' => 'form-control form-control-sm', 'style' => 'max-width:200px',
        'placeholder' => get_string('placement_groupname', $component),
        'aria-label' => get_string('placement_groupname', $component)]);

    $targetopt = [0 => get_string('placement_targetcourse', $component)];
    foreach ($targetcourses as $c) {
        $targetopt[$c->id] = format_string($c->fullname);
    }
    echo html_writer::select($targetopt, 'targetcourse', 0, false, ['id' => 'target-course-select',
        'class' => 'form-select form-select-sm', 'style' => 'max-width:300px',
        'aria-label' => get_string('placement_targetcourse', $component)]);

    echo html_writer::tag('button', get_string('placement_assignbutton', $component), ['type' => 'button',
        'id' => 'assign-btn', 'class' => 'btn btn-sm', 'style' => 'background:#27ae60;color:#fff;font-weight:bold']);

    echo html_writer::end_tag('form');
    echo html_writer::end_div();

    // Selection, assignment, sort and filter.
    $PAGE->requires->js_call_amd('block_meetinghouse_admin/placement', 'init');
} else if ($cohortid && $courseid) {
    echo $OUTPUT->notification(get_string('placement_nostudents', $component), 'info');
}

echo $OUTPUT->footer();
