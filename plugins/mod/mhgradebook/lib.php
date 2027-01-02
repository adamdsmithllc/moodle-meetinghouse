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
 * Library of interface functions for mod_mhgradebook.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Declare supported features.
 *
 * @param string $feature
 * @return bool|string|null
 */
function mhgradebook_supports(string $feature): bool|string|null {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_BACKUP_MOODLE2:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Add a new instance.
 *
 * @param stdClass $data Form data
 * @param mod_mhgradebook_mod_form|null $mform
 * @return int New instance id
 */
function mhgradebook_add_instance(stdClass $data, $mform = null): int {
    global $DB;

    $data->groupid = mhgradebook_group_in_course((int) ($data->groupid ?? 0), (int) $data->course);
    $data->cohortid = (int) ($data->cohortid ?? 0);
    $data->timecreated = time();
    $data->timemodified = $data->timecreated;
    return (int) $DB->insert_record('mhgradebook', $data);
}

/**
 * Update an existing instance.
 *
 * @param stdClass $data Form data
 * @param mod_mhgradebook_mod_form|null $mform
 * @return bool
 */
function mhgradebook_update_instance(stdClass $data, $mform = null): bool {
    global $DB;

    $data->id = $data->instance;
    if (isset($data->groupid)) {
        $data->groupid = mhgradebook_group_in_course((int) $data->groupid, (int) $data->course);
    }
    $data->timemodified = time();
    return $DB->update_record('mhgradebook', $data);
}

/**
 * Delete an instance. The marks stay: they belong to the exams of the scheme, which outlive the page that shows them.
 *
 * @param int $id Instance id
 * @return bool
 */
function mhgradebook_delete_instance(int $id): bool {
    global $DB;

    if (!$DB->record_exists('mhgradebook', ['id' => $id])) {
        return false;
    }
    $DB->delete_records('mhgradebook', ['id' => $id]);
    return true;
}

/**
 * The group when it belongs to the course, else 0: a group of another course has no place here.
 *
 * @param int $groupid
 * @param int $courseid
 * @return int
 */
function mhgradebook_group_in_course(int $groupid, int $courseid): int {
    global $DB;
    return $groupid && $DB->record_exists('groups', ['id' => $groupid, 'courseid' => $courseid]) ? $groupid : 0;
}

/**
 * Course module information for the course page.
 *
 * @param stdClass $coursemodule
 * @return cached_cm_info|false
 */
function mhgradebook_get_coursemodule_info(stdClass $coursemodule): cached_cm_info|false {
    global $DB;

    $instance = $DB->get_record('mhgradebook', ['id' => $coursemodule->instance], 'id, name, intro, introformat');
    if (!$instance) {
        return false;
    }
    $info = new cached_cm_info();
    $info->name = $instance->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('mhgradebook', $instance, $coursemodule->id, false);
    }
    return $info;
}

/**
 * Course reset leaves the marks alone: they hang on the exam scheme, not on the course.
 *
 * @param stdClass $data Reset form data
 * @return array No status lines
 */
function mhgradebook_reset_userdata($data): array {
    return [];
}
