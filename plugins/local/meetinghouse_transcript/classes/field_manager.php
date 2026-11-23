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

namespace local_meetinghouse_transcript;

/**
 * Registry of all available transcript fields.
 *
 * Each field has a key, label, category, and knows how to extract its
 * value from the data_collector output. Admins can configure defaults;
 * users can override per-generation.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class field_manager {
    /** @var array Field definitions. */
    private static array $fields = [];

    /**
     * Get all available field definitions.
     *
     * @return array key => [label, category, default_on]
     */
    public static function get_all_fields(): array {
        if (empty(self::$fields)) {
            self::$fields = [
                // Student identity.
                'name_en'       => ['label' => 'field_name_en', 'category' => 'identity', 'default' => true],
                'native_name'   => ['label' => 'field_native_name', 'category' => 'identity', 'default' => true],
                'id_type'       => ['label' => 'field_id_type', 'category' => 'identity', 'default' => false],
                'id_number'     => ['label' => 'field_id_number', 'category' => 'identity', 'default' => false],
                'student_photo' => ['label' => 'field_student_photo', 'category' => 'identity', 'default' => false],

                // Program info.
                'program_dates' => ['label' => 'field_program_dates', 'category' => 'program', 'default' => true],
                'group_name'    => ['label' => 'field_group_name', 'category' => 'program', 'default' => true],
                'class_names'   => ['label' => 'field_class_names', 'category' => 'program', 'default' => true],

                // Placement test.
                'placement'                => ['label' => 'field_placement', 'category' => 'placement', 'default' => true],
                'placement_cefr'           => ['label' => 'field_placement_cefr', 'category' => 'placement', 'default' => true],
                'placement_gse'            => ['label' => 'field_placement_gse', 'category' => 'placement', 'default' => false],
                'placement_ielts'          => ['label' => 'field_placement_ielts', 'category' => 'placement', 'default' => true],
                'placement_toefl'          => ['label' => 'field_placement_toefl', 'category' => 'placement', 'default' => true],
                'placement_toefl_legacy'   => ['label' => 'field_placement_toefl_legacy', 'category' => 'placement',
                    'default' => false],
                'placement_theta'          => ['label' => 'field_placement_theta', 'category' => 'placement', 'default' => false],

                // English exams taken elsewhere; NELT-verified results only (ruling X5).
                'extexams'       => ['label' => 'field_extexams', 'category' => 'external', 'default' => false],
                'extexams_parts' => ['label' => 'field_extexams_parts', 'category' => 'external', 'default' => false],

                // Academic performance.
                'exams'         => ['label' => 'field_exams', 'category' => 'academic', 'default' => true],
                'final_grade'   => ['label' => 'field_final_grade', 'category' => 'academic', 'default' => true],

                // Attendance.
                'attendance'    => ['label' => 'field_attendance', 'category' => 'attendance', 'default' => true],
                'attendance_detail' => ['label' => 'field_attendance_detail', 'category' => 'attendance', 'default' => false],

                // Behavior.
                'behavior'      => ['label' => 'field_behavior', 'category' => 'behavior', 'default' => true],
                'behavior_detail' => ['label' => 'field_behavior_detail', 'category' => 'behavior', 'default' => false],

                // End-of-program levels.
                'end_level_cefr' => ['label' => 'field_end_level_cefr', 'category' => 'levels', 'default' => true],
                'end_level_gse'  => ['label' => 'field_end_level_gse', 'category' => 'levels', 'default' => false],

                // Verification.
                'verify_code'   => ['label' => 'field_verify_code', 'category' => 'meta', 'default' => true],
                'issue_date'    => ['label' => 'field_issue_date', 'category' => 'meta', 'default' => true],
            ];
        }
        return self::$fields;
    }

    /**
     * Get field definitions as a menu (key => localized label).
     */
    public static function get_field_menu(): array {
        $menu = [];
        foreach (self::get_all_fields() as $key => $def) {
            // The English exams label names the second verifier through {$a}.
            $menu[$key] = get_string(
                $def['label'],
                'local_meetinghouse_transcript',
                \local_meetinghouse_transcript\extexam\verification::verifier_name()
            );
        }
        return $menu;
    }

    /**
     * Get field definitions grouped by category.
     */
    public static function get_fields_by_category(): array {
        $grouped = [];
        foreach (self::get_all_fields() as $key => $def) {
            $grouped[$def['category']][$key] = $def;
        }
        return $grouped;
    }

    /**
     * Get default field keys (admin-configured or built-in defaults).
     */
    public static function get_default_fields(): array {
        $configured = get_config('local_meetinghouse_transcript', 'default_fields');
        if ($configured) {
            // A saved list can name fields the suite no longer offers;
            // those are dropped here rather than carried into new issues.
            return array_values(array_intersect(
                explode(',', $configured),
                array_keys(self::get_all_fields())
            ));
        }

        // Built-in defaults.
        $defaults = [];
        foreach (self::get_all_fields() as $key => $def) {
            if ($def['default']) {
                $defaults[] = $key;
            }
        }
        return $defaults;
    }

    /**
     * Get categories with localized labels.
     */
    public static function get_categories(): array {
        return [
            'identity'   => get_string('category_identity', 'local_meetinghouse_transcript'),
            'program'    => get_string('category_program', 'local_meetinghouse_transcript'),
            'placement'  => get_string('category_placement', 'local_meetinghouse_transcript'),
            'external'   => get_string('category_external', 'local_meetinghouse_transcript'),
            'academic'   => get_string('category_academic', 'local_meetinghouse_transcript'),
            'attendance' => get_string('category_attendance', 'local_meetinghouse_transcript'),
            'behavior'   => get_string('category_behavior', 'local_meetinghouse_transcript'),
            'levels'     => get_string('category_levels', 'local_meetinghouse_transcript'),
            'meta'       => get_string('category_meta', 'local_meetinghouse_transcript'),
        ];
    }
}
