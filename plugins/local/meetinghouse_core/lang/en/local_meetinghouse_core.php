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
 * English language strings for local_meetinghouse_core.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['addclient'] = 'Add client';
$string['adddivision'] = 'Add division';
$string['archive'] = 'Archive';
$string['cannotdeletesystemlearnertype'] = 'System learner types cannot be deleted. Edit instead.';
$string['cannotmoveintoself'] = 'Cannot move a division into its own subtree.';
$string['cefr_above'] = 'Above {$a}';
$string['cefr_or_higher'] = '{$a} or higher';
$string['client'] = 'Client';
$string['clientarchived'] = 'Client archived.';
$string['clientcreated'] = 'Client created.';
$string['clientdivision'] = 'Division';
$string['clienthascohorts'] = 'Client has cohorts attached. Archive, or remove cohorts first.';
$string['clientlearnertype'] = 'Learner type';
$string['clientname'] = 'Name';
$string['clients'] = 'Clients';
$string['clientshortname'] = 'Short name';
$string['clientshortnameexists'] = 'A client with this short name already exists.';
$string['clientstatus'] = 'Status';
$string['clientstatus_active'] = 'Active';
$string['clientstatus_archived'] = 'Archived';
$string['clientstatus_inactive'] = 'Inactive';
$string['cohortalreadyextended'] = 'Cohort already has a NELT Meetinghouse extension record.';
$string['confirmarchiveclient'] = 'Archive this client?';
$string['confirmdeletedivision'] = 'Delete this division and all its descendants? This cannot be undone.';
$string['deletedivision'] = 'Delete division';
$string['division'] = 'Division';
$string['divisioncreated'] = 'Division created.';
$string['divisiondeleted'] = 'Division deleted.';
$string['divisionhasclients'] = 'Division has clients attached. Remove or reassign them first.';
$string['divisionname'] = 'Name';
$string['divisionnoparent'] = '(no parent, root division)';
$string['divisionparent'] = 'Parent division';
$string['divisions'] = 'Divisions';
$string['divisionshortname'] = 'Short name';
$string['divisiontype'] = 'Division type';
$string['divisiontype_agency'] = 'Agency';
$string['divisiontype_agency_plural'] = 'Agencies';
$string['divisiontype_branch'] = 'Branch';
$string['divisiontype_branch_plural'] = 'Branches';
$string['divisiontype_bureau'] = 'Bureau';
$string['divisiontype_bureau_plural'] = 'Bureaus';
$string['divisiontype_business_unit'] = 'Business unit';
$string['divisiontype_business_unit_plural'] = 'Business units';
$string['divisiontype_campus'] = 'Campus';
$string['divisiontype_campus_plural'] = 'Campuses';
$string['divisiontype_center'] = 'Center';
$string['divisiontype_center_plural'] = 'Centers';
$string['divisiontype_client_account'] = 'Client account';
$string['divisiontype_client_account_plural'] = 'Client accounts';
$string['divisiontype_client_engagement'] = 'Client engagement';
$string['divisiontype_client_engagement_plural'] = 'Client engagements';
$string['divisiontype_college'] = 'College';
$string['divisiontype_college_plural'] = 'Colleges';
$string['divisiontype_department'] = 'Department';
$string['divisiontype_department_plural'] = 'Departments';
$string['divisiontype_division_gov'] = 'Division';
$string['divisiontype_division_gov_plural'] = 'Divisions';
$string['divisiontype_institute'] = 'Institute';
$string['divisiontype_institute_plural'] = 'Institutes';
$string['divisiontype_location'] = 'Location';
$string['divisiontype_location_plural'] = 'Locations';
$string['divisiontype_office'] = 'Office';
$string['divisiontype_office_plural'] = 'Offices';
$string['divisiontype_program'] = 'Program';
$string['divisiontype_program_area'] = 'Program area';
$string['divisiontype_program_area_plural'] = 'Program areas';
$string['divisiontype_program_plural'] = 'Programs';
$string['divisiontype_region'] = 'Region';
$string['divisiontype_region_plural'] = 'Regions';
$string['divisiontype_school'] = 'School';
$string['divisiontype_school_plural'] = 'Schools';
$string['divisiontype_team'] = 'Team';
$string['divisiontype_team_plural'] = 'Teams';
$string['divisiontypeinuse'] = 'Division type is in use by one or more divisions. Delete or reassign them first.';
$string['divisiontypekeyexists'] = 'A division type with this key already exists for this institution.';
$string['editclient'] = 'Edit client';
$string['editdivision'] = 'Edit division';
$string['enforcewizardredirect'] = 'Enforce setup wizard redirect';
$string['enforcewizardredirect_desc'] = 'When enabled, administrators are hard-redirected to the setup wizard on login until setup is complete. When disabled, only a navigation nudge is shown.';
$string['generalsettings'] = 'General settings';
$string['ielts_below_range'] = 'Below the IELTS concordance range';
$string['institution_defaultlanguage'] = 'Default UI language';
$string['institution_defaultnativelanguage'] = 'Default student native language';
$string['institution_defaultnativelanguage_help'] = 'The default native language applied to students when one is not explicitly provided at creation or import. Uses ISO 639-1 codes (e.g., en, ar, es, zh, ja). Can be overridden per-client and per-student.';
$string['institution_logo'] = 'Logo';
$string['institution_name'] = 'Institution name';
$string['institution_placementcourse'] = 'Placement test course short name';
$string['institution_placementcourse_help'] = 'The short name of the course that holds the placement test. Intake upload enrolls new students in it, and placement review, the integrity report and early warnings read results from it. Run this wizard again to change it; left empty, it is GEN-ENG-PT.';
$string['institution_primarycolor'] = 'Primary color';
$string['institution_shortname'] = 'Short name';
$string['institution_shortname_help'] = 'A brief identifier for the institution. Used in URLs, exported filenames, and internal references. Lowercase letters, numbers, and hyphens recommended.';
$string['institution_shownativenamefield'] = 'Show "Name in [language]" field for students';
$string['institution_timezone'] = 'Timezone';
$string['institutionexists'] = 'An institution record already exists. Use update instead of create.';
$string['institutionnotfound'] = 'Institution record not found. Run the setup wizard first.';
$string['institutiontype_company'] = 'Company or business';
$string['institutiontype_government'] = 'Government or military';
$string['institutiontype_mixed'] = 'Mixed';
$string['institutiontype_trainingcenter'] = 'Training center';
$string['institutiontype_university'] = 'University or college';
$string['invalidclient'] = 'Invalid client.';
$string['invaliddivision'] = 'Invalid division.';
$string['invalidhexcolor'] = 'Please enter a valid hex color (e.g., #1a5490 or #fff).';
$string['learnertype_academic'] = 'Academic';
$string['learnertype_academic_desc'] = 'University, college, or language institute students.';
$string['learnertype_corporate'] = 'Corporate';
$string['learnertype_corporate_desc'] = 'Corporate training engagements.';
$string['learnertype_custom'] = 'Custom';
$string['learnertype_fieldcount'] = '{$a} field(s)';
$string['learnertype_fields'] = 'Profile fields';
$string['learnertype_general'] = 'General';
$string['learnertype_general_desc'] = 'Minimal data collection for other populations.';
$string['learnertype_government'] = 'Government';
$string['learnertype_government_desc'] = 'Government employees in training programs.';
$string['learnertype_k12'] = 'K-12';
$string['learnertype_k12_desc'] = 'Primary and secondary school students.';
$string['learnertype_key'] = 'Key';
$string['learnertype_label'] = 'Label';
$string['learnertype_military'] = 'Military';
$string['learnertype_military_desc'] = 'Military personnel.';
$string['learnertype_scope'] = 'Scope';
$string['learnertype_subclassification'] = 'Sub-classification';
$string['learnertype_system'] = 'Built-in';
$string['learnertypeinuse'] = 'Learner type is in use by one or more clients. Reassign them first.';
$string['learnertypes_editnote'] = 'Editing built-in learner types and creating custom types is not available yet. The six built-in types can be assigned to clients as they are.';
$string['learnertypes_intro'] = 'Learner types define profile field templates and optional sub-classification rules for different learner populations. Each client is assigned one learner type.';
$string['manageclients'] = 'Clients';
$string['managedivisions'] = 'Divisions';
$string['managelearnertypes'] = 'Learner types';
$string['meetinghouse'] = 'NELT Meetinghouse';
$string['meetinghouse_core:assigndivisionusers'] = 'Assign users to divisions';
$string['meetinghouse_core:manageclients'] = 'Manage clients';
$string['meetinghouse_core:managecohorts'] = 'Manage cohort extensions';
$string['meetinghouse_core:managedivisions'] = 'Manage divisions';
$string['meetinghouse_core:managedivisiontypes'] = 'Manage division type vocabulary';
$string['meetinghouse_core:manageinstitution'] = 'Manage institution settings';
$string['meetinghouse_core:managelearnertypes'] = 'Manage learner types';
$string['meetinghouse_core:viewclients'] = 'View clients';
$string['meetinghouse_core:viewdivisions'] = 'View divisions';
$string['missinginstitutionfields'] = 'Missing required institution fields: name, short name, or type.';
$string['noclientsyet'] = 'No clients yet. Click "Add client" to create your first one.';
$string['nodivisionsyet'] = 'No divisions created yet. Click "Add division" to create your first one.';
$string['nolearnertypesyet'] = 'No learner types available.';
$string['novocabulary'] = 'No division type vocabulary is configured for this institution. Run the setup wizard first, or add division types manually.';
$string['parentinstitutionmismatch'] = 'Parent division belongs to a different institution.';
$string['pluginname'] = 'NELT Meetinghouse Core';


$string['privacy:metadata:division_users'] = 'Roles given to users at a division of the institution.';
$string['privacy:metadata:division_users:division_id'] = 'The division the role applies to.';
$string['privacy:metadata:division_users:roleid'] = 'The role the user holds at the division.';
$string['privacy:metadata:division_users:timeassigned'] = 'When the role was given.';
$string['privacy:metadata:division_users:userid'] = 'The user who holds the role.';
$string['privacy:path:divisionroles'] = 'Division roles';
$string['profilefield_academic_year'] = 'Academic year';
$string['profilefield_academic_year_options'] = 'Freshman,Sophomore,Junior,Senior,Graduate';
$string['profilefield_advisor'] = 'Advisor';
$string['profilefield_agency'] = 'Agency';
$string['profilefield_branch'] = 'Service branch';
$string['profilefield_branch_options'] = 'Army,Navy,Air Force,Marines,Space Force,Coast Guard,Other';
$string['profilefield_clearance_level'] = 'Clearance level';
$string['profilefield_clearance_level_options'] = 'None,Public Trust,Confidential,Secret,Top Secret';
$string['profilefield_department'] = 'Department';
$string['profilefield_employee_id'] = 'Employee ID';
$string['profilefield_grade_level'] = 'Grade level';
$string['profilefield_guardian_contact'] = 'Guardian contact';
$string['profilefield_guardian_name'] = 'Guardian name';
$string['profilefield_job_title'] = 'Job title';
$string['profilefield_major'] = 'Major or field of study';
$string['profilefield_manager'] = 'Manager';
$string['profilefield_officer_status'] = 'Officer status';
$string['profilefield_position'] = 'Position';
$string['profilefield_rank'] = 'Rank';
$string['profilefield_service_id'] = 'Service ID';
$string['profilefield_student_id'] = 'Student ID';
$string['profilefield_unit'] = 'Unit';
$string['setting'] = 'Setting';
$string['setupwizard'] = 'Setup wizard';
$string['setupwizard_apply'] = 'Apply and finish';
$string['setupwizard_back'] = 'Back';
$string['setupwizard_completed'] = 'Setup completed successfully.';
$string['setupwizard_continue'] = 'Continue';
$string['setupwizard_divisionvocab'] = 'Division vocabulary';
$string['setupwizard_done_blocks'] = 'Dashboard blocks: Role setup gives each role the right to add its Meetinghouse block; each person adds it from their dashboard.';
$string['setupwizard_done_heading'] = 'What the wizard leaves to other pages';
$string['setupwizard_done_intake'] = 'Open Intake upload';
$string['setupwizard_done_intro'] = 'The institution is saved. Three jobs are done elsewhere:';
$string['setupwizard_done_placement'] = 'Placement course: the CAT activity\'s install seeds the placement question bank; the course with the short name {$a} holds the CAT activity, and Intake upload enrols each new student in it.';
$string['setupwizard_done_profilefields'] = 'Profile fields: the Registration plugin makes them when it is installed (setup::ensure_profile_fields()), and Intake upload fills them for each student it adds.';
$string['setupwizard_done_rolesetup'] = 'Open Role setup';
$string['setupwizard_features'] = 'Features';
$string['setupwizard_identity'] = 'Institution identity';
$string['setupwizard_institutiontype'] = 'Institution type';
$string['setupwizard_nativelanguage'] = 'Native language';
$string['setupwizard_placementcourse'] = 'Placement course';
$string['setupwizard_profilefields'] = 'Profile fields';
$string['setupwizard_review'] = 'Review and apply';
$string['setupwizard_rootdivision'] = 'Root division';
$string['setupwizard_skip'] = 'Skip';
$string['setupwizard_typeandidentity'] = 'Institution type and identity';
$string['setupwizard_welcome'] = 'Welcome';

$string['setupwizard_welcome_body'] = 'This wizard will configure your institution. You can re-run it at any time to change settings. Choices you make here will be reflected throughout the platform.';
$string['setupwizard_welcome_heading'] = 'Welcome to NELT Meetinghouse';

$string['staffcohortname'] = 'Staff cohort name';
$string['staffcohortname_desc'] = 'Name of the site cohort that holds the program\'s staff (teachers, coordinators and administrators). Meetinghouse pages use it to tell staff from students. Leave empty to use Faculty.';
$string['teachingweek'] = 'Teaching week';
$string['teachingweek_desc'] = 'The days on which classes are taught. The schedule, contracted hours, new attendance registers, the weekly digest and the program schedule all follow it. Leave every day unticked to follow the weekend set in the site calendar.';
$string['toefl_below_range'] = 'Below test range';
$string['toefl_below_range_scaled'] = '< 1.0 (below test range)';
$string['upgradetooold'] = 'This site runs a Meetinghouse version older than {$a}. Upgrade it to Meetinghouse {$a} first, then install this version.';
$string['value'] = 'Value';
$string['wizard_institutiontype_help'] = 'Choose the type that best describes your institution. This pre-populates division vocabulary and learner-type defaults. You can customize everything afterward.';
$string['wizard_review_help'] = 'Review your choices below. Click "Apply and finish" to save. You can return to the setup wizard later to change any of these values.';
$string['wizard_review_vocab_help'] = 'These division types will be seeded for your institution. You can add, rename, or remove them later from the Divisions admin page.';
