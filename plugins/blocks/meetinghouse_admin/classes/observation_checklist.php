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
 * Class Observation checklist structure.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_meetinghouse_admin;

/**
 * Defines the structured checklist for class observations,
 * matching the Faculty Observation Form.
 */
class observation_checklist {
    /**
     * Return the checklist sections and items.
     * Each item has: key, label, type (yesno or text).
     */
    public static function get_structure(): array {
        return [
            'before_class' => [
                'label' => get_string('obs_sec_before_class', 'block_meetinghouse_admin'),
                'items' => [
                    'arrive_early' => [
                        'label' => get_string('obs_item_before_class_arrive_early', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'book_smartboard' => [
                        'label' => get_string('obs_item_before_class_book_smartboard', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'times_whiteboard' => [
                        'label' => get_string('obs_item_before_class_times_whiteboard', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'materials_ready' => [
                        'label' => get_string('obs_item_before_class_materials_ready', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                ],
            ],
            'start_class' => [
                'label' => get_string('obs_sec_start_class', 'block_meetinghouse_admin'),
                'items' => [
                    'start_ontime' => [
                        'label' => get_string('obs_item_start_class_start_ontime', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'attendance_taken' => [
                        'label' => get_string('obs_item_start_class_attendance_taken', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'late_marked' => [
                        'label' => get_string('obs_item_start_class_late_marked', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'absent_marked' => [
                        'label' => get_string('obs_item_start_class_absent_marked', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                ],
            ],
            'during_pacing' => [
                'label' => get_string('obs_sec_during_pacing', 'block_meetinghouse_admin'),
                'items' => [
                    'adequate_time' => [
                        'label' => get_string('obs_item_during_pacing_adequate_time', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                ],
            ],
            'during_communication' => [
                'label' => get_string('obs_sec_during_communication', 'block_meetinghouse_admin'),
                'items' => [
                    'clear_instructions' => [
                        'label' => get_string('obs_item_during_communication_clear_instructions', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                    'checking_understanding' => [
                        'label' => get_string('obs_item_during_communication_checking_understanding', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                    'eliciting_responses' => [
                        'label' => get_string('obs_item_during_communication_eliciting_responses', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                ],
            ],
            'during_activity' => [
                'label' => get_string('obs_sec_during_activity', 'block_meetinghouse_admin'),
                'items' => [
                    'teacher_time' => [
                        'label' => get_string('obs_item_during_activity_teacher_time', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                ],
            ],
            'during_management' => [
                'label' => get_string('obs_sec_during_management', 'block_meetinghouse_admin'),
                'items' => [
                    'disruptions' => [
                        'label' => get_string('obs_item_during_management_disruptions', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                    'guide_ontask' => [
                        'label' => get_string('obs_item_during_management_guide_ontask', 'block_meetinghouse_admin'),
                        'type' => 'text'],
                ],
            ],
            'end_class' => [
                'label' => get_string('obs_sec_end_class', 'block_meetinghouse_admin'),
                'items' => [
                    'end_time_efficient' => [
                        'label' => get_string('obs_item_end_class_end_time_efficient', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'end_ontime' => [
                        'label' => get_string('obs_item_end_class_end_ontime', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                    'break_ontime' => [
                        'label' => get_string('obs_item_end_class_break_ontime', 'block_meetinghouse_admin'),
                        'type' => 'yesno'],
                ],
            ],
        ];
    }

    /**
     * The display label of a stored yes/no answer.
     *
     * @param string $answer 'yes', 'no' or 'na' as saved with the observation
     * @return string
     */
    public static function answer_label(string $answer): string {
        switch ($answer) {
            case 'yes':
                return get_string('yes');
            case 'no':
                return get_string('no');
            case 'na':
                return get_string('obs_answer_na', 'block_meetinghouse_admin');
        }
        return $answer;
    }

    /**
     * The label of each overall rating, 1 to 5.
     *
     * @return string[]
     */
    public static function rating_labels(): array {
        $labels = [];
        for ($i = 1; $i <= 5; $i++) {
            $labels[$i] = get_string('obs_rating_' . $i, 'block_meetinghouse_admin');
        }
        return $labels;
    }

    /**
     * Note sections (free text).
     */
    public static function get_note_sections(): array {
        return [
            'notes_before' => get_string('obs_note_notes_before', 'block_meetinghouse_admin'),
            'notes_during' => get_string('obs_note_notes_during', 'block_meetinghouse_admin'),
            'notes_end' => get_string('obs_note_notes_end', 'block_meetinghouse_admin'),
            'teacher_targets' => get_string('obs_note_teacher_targets', 'block_meetinghouse_admin'),
            'overall_notes' => get_string('obs_note_overall_notes', 'block_meetinghouse_admin'),
        ];
    }
}
