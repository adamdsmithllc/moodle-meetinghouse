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
 * Faculty Performance Appraisal - KPI definitions.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_meetinghouse_admin;

/**
 * KPI structure for the Faculty Appraisal.
 *
 * Each objective has a weight (sums to 100 across objectives).
 * Each KPI within an objective has a weight (sums to 100 within its objective).
 *
 * Scores are 0-10 with 0.5 increments (stored internally as 0-20 integer).
 * Final score = sum of (objective_weight/100 * sum_of(kpi_weight/100 * kpi_score)).
 */
class appraisal_kpis {
    /** Maximum score on the scale. */
    const MAX_SCORE = 10;

    /**
     * Get the score options for the dropdown (0.0, 0.5, 1.0, ... 10.0).
     * Returns array of internal_value => display_label.
     */
    public static function get_score_options(): array {
        $options = [];
        for ($i = 0; $i <= 20; $i++) {
            $display = number_format($i / 2, 1);
            $options[$i] = $display;
        }
        return $options;
    }

    /**
     * Convert internal stored value (0-20) to display score (0.0-10.0).
     *
     * @param int $internal Stored value
     * @return float
     */
    public static function to_display(int $internal): float {
        return $internal / 2.0;
    }

    /**
     * Return the full KPI structure.
     */
    public static function get_structure(): array {
        return [
            'instruction' => [
                'label' => get_string('appraisal_obj_instruction', 'block_meetinghouse_admin'),
                'weight' => 30,
                'kpis' => [
                    'explain_clearly' => [
                        'label' => get_string('appraisal_kpi_instruction_explain_clearly', 'block_meetinghouse_admin'),
                        'weight' => 30],
                    'remain_active' => [
                        'label' => get_string('appraisal_kpi_instruction_remain_active', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'focused_ontask' => [
                        'label' => get_string('appraisal_kpi_instruction_focused_ontask', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'ccq_icq' => [
                        'label' => get_string('appraisal_kpi_instruction_ccq_icq', 'block_meetinghouse_admin'),
                        'weight' => 30],
                ],
            ],
            'student_progress' => [
                'label' => get_string('appraisal_obj_student_progress', 'block_meetinghouse_admin'),
                'weight' => 5,
                'kpis' => [
                    'exam_reviews' => [
                        'label' => get_string('appraisal_kpi_student_progress_exam_reviews', 'block_meetinghouse_admin'),
                        'weight' => 40],
                    'available_questions' => [
                        'label' => get_string('appraisal_kpi_student_progress_available_questions', 'block_meetinghouse_admin'),
                        'weight' => 10],
                    'report_ability' => [
                        'label' => get_string('appraisal_kpi_student_progress_report_ability', 'block_meetinghouse_admin'),
                        'weight' => 30],
                    'homework' => [
                        'label' => get_string('appraisal_kpi_student_progress_homework', 'block_meetinghouse_admin'),
                        'weight' => 20],
                ],
            ],
            'academic_integrity' => [
                'label' => get_string('appraisal_obj_academic_integrity', 'block_meetinghouse_admin'),
                'weight' => 5,
                'kpis' => [
                    'no_reveal_exam' => [
                        'label' => get_string('appraisal_kpi_academic_integrity_no_reveal_exam', 'block_meetinghouse_admin'),
                        'weight' => 50],
                    'grading_policies' => [
                        'label' => get_string('appraisal_kpi_academic_integrity_grading_policies', 'block_meetinghouse_admin'),
                        'weight' => 50],
                ],
            ],
            'operations' => [
                'label' => get_string('appraisal_obj_operations', 'block_meetinghouse_admin'),
                'weight' => 5,
                'kpis' => [
                    'teaching_schedule' => [
                        'label' => get_string('appraisal_kpi_operations_teaching_schedule', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'assigned_admin' => [
                        'label' => get_string('appraisal_kpi_operations_assigned_admin', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'check_exams' => [
                        'label' => get_string('appraisal_kpi_operations_check_exams', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'data_entry' => [
                        'label' => get_string('appraisal_kpi_operations_data_entry', 'block_meetinghouse_admin'),
                        'weight' => 20],
                    'policies' => [
                        'label' => get_string('appraisal_kpi_operations_policies', 'block_meetinghouse_admin'),
                        'weight' => 20],
                ],
            ],
            'professional_dev' => [
                'label' => get_string('appraisal_obj_professional_dev', 'block_meetinghouse_admin'),
                'weight' => 25,
                'kpis' => [
                    'pd_hours' => [
                        'label' => get_string('appraisal_kpi_professional_dev_pd_hours', 'block_meetinghouse_admin'),
                        'weight' => 100],
                ],
            ],
            'institutional_standards' => [
                'label' => get_string('appraisal_obj_institutional_standards', 'block_meetinghouse_admin'),
                'weight' => 30,
                'kpis' => [
                    'classroom_mgmt' => [
                        'label' => get_string('appraisal_kpi_institutional_standards_classroom_mgmt', 'block_meetinghouse_admin'),
                        'weight' => 25],
                    'respectful' => [
                        'label' => get_string('appraisal_kpi_institutional_standards_respectful', 'block_meetinghouse_admin'),
                        'weight' => 25],
                    'cohesion' => [
                        'label' => get_string('appraisal_kpi_institutional_standards_cohesion', 'block_meetinghouse_admin'),
                        'weight' => 25],
                    'professionalism' => [
                        'label' => get_string('appraisal_kpi_institutional_standards_professionalism', 'block_meetinghouse_admin'),
                        'weight' => 25],
                ],
            ],
        ];
    }

    /**
     * One scorecard from every scorer's rows. Each KPI is the mean of the
     * scores given for it, so two appraisers of one teacher count equally
     * instead of whichever row happened to load last.
     *
     * @param \stdClass[] $rows block_meetinghouse_admin_appraisal_scores rows of one period and teacher
     * @return array ['scores' => [kpi => int 0-20], 'comments' => [kpi => string], 'scorers' => int]
     */
    public static function merge(array $rows): array {
        $sums = [];
        $counts = [];
        $comments = [];
        $scorers = [];
        foreach ($rows as $r) {
            $sums[$r->kpi_key] = ($sums[$r->kpi_key] ?? 0) + (int) $r->score;
            $counts[$r->kpi_key] = ($counts[$r->kpi_key] ?? 0) + 1;
            if (trim((string) $r->comment) !== '') {
                $comments[$r->kpi_key][] = trim((string) $r->comment);
            }
            $scorers[(int) $r->scorerid] = true;
        }
        $scores = [];
        foreach ($sums as $key => $sum) {
            $scores[$key] = (int) round($sum / $counts[$key]);
        }
        return [
            'scores' => $scores,
            'comments' => array_map(fn($c) => implode(' / ', array_unique($c)), $comments),
            'scorers' => count($scorers),
        ];
    }

    /**
     * One feedback sheet from every scorer's row. With one scorer the texts
     * are theirs as written; with more, each text carries its scorer's
     * name, so the teacher reads who said what rather than whichever row
     * the database returned first.
     *
     * @param \stdClass[] $rows block_meetinghouse_admin_appraisal_feedback rows of one period and teacher
     * @return \stdClass additional_feedback, training_recommendations, private_feedback
     */
    public static function merge_feedback(array $rows): \stdClass {
        global $DB;
        $fields = ['additional_feedback', 'training_recommendations', 'private_feedback'];
        $out = (object) array_fill_keys($fields, '');
        if (!$rows) {
            return $out;
        }
        $names = [];
        if (count($rows) > 1) {
            $ids = array_unique(array_map(fn($r) => (int) $r->scorerid, $rows));
            $namefields = implode(', ', array_merge(['id'], \core_user\fields::get_name_fields()));
            foreach ($DB->get_records_list('user', 'id', $ids, '', $namefields) as $u) {
                $names[(int) $u->id] = fullname($u);
            }
        }
        foreach ($fields as $field) {
            $parts = [];
            foreach ($rows as $r) {
                $text = trim((string) ($r->$field ?? ''));
                if ($text === '') {
                    continue;
                }
                $parts[] = $names ? ($names[(int) $r->scorerid] ?? '?') . ': ' . $text : $text;
            }
            $out->$field = implode("\n\n", $parts);
        }
        return $out;
    }

    /**
     * Calculate the final weighted score from stored internal values (0-20).
     *
     * @param array $scores Keyed by "objectiveid_kpiid" => int internal score (0-20).
     * @return array ['final' => float 0-10, 'objectives' => [id => float 0-10], 'pct' => float 0-100]
     */
    public static function calculate(array $scores): array {
        $structure = self::get_structure();
        $objectives = [];
        $final = 0.0;

        foreach ($structure as $objid => $obj) {
            $objscore = 0.0;
            foreach ($obj['kpis'] as $kpiid => $kpi) {
                $key = $objid . '_' . $kpiid;
                $s = isset($scores[$key]) ? self::to_display((int) $scores[$key]) : 0.0;
                $s = max(0.0, min(10.0, $s));
                $objscore += ($kpi['weight'] / 100.0) * $s;
            }
            $objectives[$objid] = round($objscore, 2);
            $final += ($obj['weight'] / 100.0) * $objscore;
        }

        return [
            'final' => round($final, 2),
            'pct' => round(($final / self::MAX_SCORE) * 100, 1),
            'objectives' => $objectives,
        ];
    }
}
