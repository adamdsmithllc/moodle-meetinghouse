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
 * Post-install script: creates custom user profile fields needed by the transcript system.
 *
 * Fields created:
 *   - native_name: Text field for name in native language/script
 *   - id_type: Dropdown for identification document type
 *   - id_number: Text field for identification document number
 *
 * All fields are placed in a "Transcript Information" category.
 * If fields already exist (e.g. from a previous install), they are skipped.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Installs the profile fields and defaults the plugin needs.
 *
 * @return void
 */
function xmldb_local_meetinghouse_transcript_install() {
    global $DB;

    // Create or find the profile field category.
    $categoryname = get_string('install_profile_category', 'local_meetinghouse_transcript');
    $category = $DB->get_record('user_info_category', ['name' => $categoryname]);

    if (!$category) {
        $maxsort = $DB->get_field_sql("SELECT MAX(sortorder) FROM {user_info_category}") ?? 0;
        $category = new stdClass();
        $category->name = $categoryname;
        $category->sortorder = $maxsort + 1;
        $category->id = $DB->insert_record('user_info_category', $category);
    }

    // Helper that creates a profile field if it does not exist.
    $createfield = function (string $shortname, array $params) use ($DB, $category) {
        if ($DB->record_exists('user_info_field', ['shortname' => $shortname])) {
            return; // Already exists, skip.
        }

        $maxsort = $DB->get_field_sql(
            "SELECT MAX(sortorder) FROM {user_info_field} WHERE categoryid = ?",
            [$category->id]
        ) ?? 0;

        $field = new stdClass();
        $field->shortname   = $shortname;
        $field->name        = $params['name'];
        $field->datatype    = $params['datatype'];
        $field->description = $params['description'] ?? '';
        $field->descriptionformat = FORMAT_HTML;
        $field->categoryid  = $category->id;
        $field->sortorder   = $maxsort + 1;
        $field->required    = $params['required'] ?? 0;
        $field->locked      = $params['locked'] ?? 0;
        $field->visible     = $params['visible'] ?? 2; // 2 = visible to everyone.
        $field->forceunique = $params['forceunique'] ?? 0;
        $field->signup      = $params['signup'] ?? 0;
        $field->defaultdata = $params['defaultdata'] ?? '';
        $field->defaultdataformat = 0;
        $field->param1      = $params['param1'] ?? ''; // For menu: newline-separated options.
        $field->param2      = $params['param2'] ?? ''; // For text: max length. For menu: default.
        $field->param3      = $params['param3'] ?? '';
        $field->param4      = $params['param4'] ?? '';
        $field->param5      = $params['param5'] ?? '';

        \local_meetinghouse_core\profile_field_params::apply($field);

        $DB->insert_record('user_info_field', $field);
    };

    // Native language name.
    $createfield('native_name', [
        'name'        => get_string('name_native', 'local_meetinghouse_transcript'),
        'datatype'    => 'text',
        'description' => get_string('install_field_native_name_desc', 'local_meetinghouse_transcript'),
        'required'    => 0,
        'visible'     => 2,
        'locked'      => 0,
        'param1'      => 30, // Display size.
        'param2'      => 255, // Max length.
    ]);

    // ID type.
    $createfield('id_type', [
        'name'        => get_string('id_type', 'local_meetinghouse_transcript'),
        'datatype'    => 'menu',
        'description' => get_string('install_field_id_type_desc', 'local_meetinghouse_transcript'),
        'required'    => 0,
        'visible'     => 2,
        'locked'      => 0,
        'defaultdata' => get_string('national_id', 'local_meetinghouse_transcript'),
        'param1'      => implode("\n", [
            get_string('national_id', 'local_meetinghouse_transcript'),
            get_string('install_idtype_passport', 'local_meetinghouse_transcript'),
            get_string('install_idtype_residence', 'local_meetinghouse_transcript'),
            get_string('install_idtype_driver', 'local_meetinghouse_transcript'),
            get_string('install_idtype_student', 'local_meetinghouse_transcript'),
            get_string('install_idtype_military', 'local_meetinghouse_transcript'),
            get_string('install_idtype_other', 'local_meetinghouse_transcript'),
        ]),
    ]);

    // ID number.
    $createfield('id_number', [
        'name'        => get_string('id_number', 'local_meetinghouse_transcript'),
        'datatype'    => 'text',
        'description' => get_string('install_field_id_number_desc', 'local_meetinghouse_transcript'),
        'required'    => 0,
        'visible'     => 2, // Visible to user + admin.
        'locked'      => 0,
        'forceunique' => 0, // Not forced unique  -  different doc types may collide.
        'param1'      => 30, // Display size.
        'param2'      => 50, // Max length.
    ]);

    require_once(__DIR__ . '/upgradelib.php');
    local_meetinghouse_transcript_class_rating_labels();

    \local_meetinghouse_transcript\rating_scales::load_ready_made();
}
