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
 * Post-install hook for local_meetinghouse_core.
 *
 * Seeds the built-in learner types. Institution is not created here - that
 * happens when the setup wizard runs. Division types are seeded at wizard
 * time based on the selected institution type.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Post-install function called automatically by Moodle after install.xml runs.
 */
function xmldb_local_meetinghouse_core_install() {
    global $DB;

    $now = time();

    // The seeded labels, field names and menu options come from the language
    // pack, so a site installed in another language is seeded in it. The
    // rows are plain data afterwards: the site edits them as it likes.
    $fieldname = static fn(string $shortname): string
        => get_string('profilefield_' . $shortname, 'local_meetinghouse_core');
    $fieldoptions = static fn(string $shortname): array
        => array_map('trim', explode(',', get_string('profilefield_' . $shortname . '_options', 'local_meetinghouse_core')));

    // Seed built-in learner types. The military, academic year and clearance
    // templates follow United States usage and are examples to edit.
    $learnertypes = [
        [
            'typekey' => 'academic',
            'label' => get_string('learnertype_academic', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_academic_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'student_id', 'name' => $fieldname('student_id'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'major', 'name' => $fieldname('major'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'academic_year', 'name' => $fieldname('academic_year'), 'datatype' => 'menu', 'required' => 0,
                 'options' => $fieldoptions('academic_year')],
                ['shortname' => 'advisor', 'name' => $fieldname('advisor'), 'datatype' => 'text', 'required' => 0],
            ],
            'sub_classification' => null,
            'sortorder' => 10,
        ],
        [
            'typekey' => 'corporate',
            'label' => get_string('learnertype_corporate', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_corporate_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'employee_id', 'name' => $fieldname('employee_id'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'job_title', 'name' => $fieldname('job_title'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'department', 'name' => $fieldname('department'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'manager', 'name' => $fieldname('manager'), 'datatype' => 'text', 'required' => 0],
            ],
            'sub_classification' => null,
            'sortorder' => 20,
        ],
        [
            'typekey' => 'military',
            'label' => get_string('learnertype_military', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_military_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'service_id', 'name' => $fieldname('service_id'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'rank', 'name' => $fieldname('rank'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'unit', 'name' => $fieldname('unit'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'branch', 'name' => $fieldname('branch'), 'datatype' => 'menu', 'required' => 0,
                 'options' => $fieldoptions('branch')],
                ['shortname' => 'officer_status', 'name' => $fieldname('officer_status'), 'datatype' => 'text',
                 'required' => 0, 'auto_derived' => 1, 'readonly' => 1],
            ],
            'sub_classification' => [
                'derived_field' => 'officer_status',
                'source_field' => 'rank',
                'method' => 'regex_match',
                'case_insensitive' => true,
                'categories' => [
                    'officer' => [
                        '^(2LT|1LT|CPT|MAJ|LTC|COL|BG|MG|LG|GEN)$',
                        '^(ENS|LTJG|LT|LCDR|CDR|CAPT|RADM|VADM|ADM)$',
                        '^(2ndLt|1stLt|Capt|Maj|LtCol|Col|BGen|MajGen|LtGen|Gen)$',
                    ],
                    'enlisted' => [
                        '^(PVT|PV2|PFC|SPC|CPL|SGT|SSG|SFC|MSG|1SG|SGM|CSM|SMA)$',
                        '^(SR|SA|SN|PO3|PO2|PO1|CPO|SCPO|MCPO|MCPON)$',
                        '^(AB|Amn|A1C|SrA|SSgt|TSgt|MSgt|SMSgt|CMSgt|CCM|CMSAF)$',
                        '^(Pvt|PFC|LCpl|Cpl|Sgt|SSgt|GySgt|MSgt|1stSgt|MGySgt|SgtMaj|SMMC)$',
                    ],
                ],
                'default' => null,
            ],
            'sortorder' => 30,
        ],
        [
            'typekey' => 'k12',
            'label' => get_string('learnertype_k12', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_k12_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'student_id', 'name' => $fieldname('student_id'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'grade_level', 'name' => $fieldname('grade_level'), 'datatype' => 'menu', 'required' => 1,
                 'options' => ['K', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12']],
                ['shortname' => 'guardian_name', 'name' => $fieldname('guardian_name'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'guardian_contact', 'name' => $fieldname('guardian_contact'), 'datatype' => 'text',
                 'required' => 0],
            ],
            'sub_classification' => null,
            'sortorder' => 40,
        ],
        [
            'typekey' => 'government',
            'label' => get_string('learnertype_government', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_government_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'employee_id', 'name' => $fieldname('employee_id'), 'datatype' => 'text', 'required' => 1],
                ['shortname' => 'agency', 'name' => $fieldname('agency'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'position', 'name' => $fieldname('position'), 'datatype' => 'text', 'required' => 0],
                ['shortname' => 'clearance_level', 'name' => $fieldname('clearance_level'), 'datatype' => 'menu',
                 'required' => 0,
                 'options' => $fieldoptions('clearance_level')],
            ],
            'sub_classification' => null,
            'sortorder' => 50,
        ],
        [
            'typekey' => 'general',
            'label' => get_string('learnertype_general', 'local_meetinghouse_core'),
            'description' => get_string('learnertype_general_desc', 'local_meetinghouse_core'),
            'profile_fields' => [
                ['shortname' => 'student_id', 'name' => $fieldname('student_id'), 'datatype' => 'text', 'required' => 0],
            ],
            'sub_classification' => null,
            'sortorder' => 60,
        ],
    ];

    foreach ($learnertypes as $lt) {
        $record = new stdClass();
        $record->institution_id = null;
        $record->typekey = $lt['typekey'];
        $record->label = $lt['label'];
        $record->description = $lt['description'];
        $record->profile_field_template_json = json_encode($lt['profile_fields']);
        $record->sub_classification_rules_json = $lt['sub_classification'] === null
            ? null
            : json_encode($lt['sub_classification']);
        $record->is_system = 1;
        $record->sortorder = $lt['sortorder'];
        $record->timecreated = $now;
        $record->timemodified = $now;
        $DB->insert_record('local_meetinghouse_core_learner_types', $record);
    }
}
