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
 * Intake upload: creates users from a registration spreadsheet.
 *
 * Accepts a registration sheet (.xlsx or .csv), creates the accounts and the
 * cohort, and enrolls the students in the placement test course in one step.
 *
 * Columns are matched by header name, in any order: First name, Last name,
 * Email address and Phone number, then one optional column for each profile
 * field chosen in the block's settings, then the exam columns of the English
 * exams register catalog, each with an optional "<column> Date" column.
 *
 * The admin supplies the cohort name and the target course at upload time.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\intake_refused;
use block_meetinghouse_admin\local\school;

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/cohort/lib.php');

require_login();
access::require_can(access::INTAKE);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/intake_upload.php');
$PAGE->set_title(get_string('intake_title', $component));
$PAGE->set_heading(get_string('intake_title', $component));
$PAGE->set_pagelayout('admin');

// A school member with no cohort yet may still start one, so membership of an
// active school is what this page asks for.
school::stop_if_no_school();

/**
 * Parse an xlsx or csv file into an array of associative rows.
 *
 * @param string $filepath
 * @param string $ext 'csv' or 'xlsx'
 * @return array [headers, rows], the rows keyed by header
 */
function block_meetinghouse_admin_intake_parse_file(string $filepath, string $ext): array {
    $grid = [];
    if ($ext === 'csv') {
        // A sheet's CSV is read as text, so a leading zero in a phone or an
        // ID number survives.
        $fh = fopen($filepath, 'r');
        while (($line = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
            $grid[] = $line;
        }
        fclose($fh);
    } else {
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader('Xlsx');
        $reader->setReadDataOnly(true);
        $grid = $reader->load($filepath)->getActiveSheet()->toArray('', true, false, false);
    }

    // A number cell arrives as a float; a whole one is written without the
    // exponent or the trailing ".0" a plain cast can give it.
    $text = function ($value): string {
        if (is_float($value) && floor($value) == $value && abs($value) < 1e15) {
            return sprintf('%.0f', $value);
        }
        return trim((string) ($value ?? ''));
    };

    $headers = null;
    $rows = [];
    foreach ($grid as $line) {
        $line = array_map($text, $line);
        if ($headers === null) {
            $headers = $line;
            continue;
        }
        $rows[] = array_combine($headers, array_slice(array_pad($line, count($headers), ''), 0, count($headers)));
    }
    return [$headers ?? [], $rows];
}

/**
 * Normalise a header string for flexible matching: its letters and digits,
 * in lower case.
 *
 * Two forms are returned. The first keeps the letters and digits of every
 * script, because a profile field or a translated column header may be named
 * in Arabic or any other script, and an ASCII-only match would drop that
 * column without a word. The second is the ASCII-only form, so a header that
 * carries a translation beside its English name still matches as it always did.
 *
 * @param string $s Header text
 * @return string[] the non-empty forms
 */
function block_meetinghouse_admin_intake_norm(string $s): array {
    $forms = [];
    // Null when the text is not valid UTF-8 (a sheet saved in an old code page).
    $any = preg_replace('/[^\p{L}\p{M}\p{N}]/u', '', $s);
    if ($any !== null && $any !== '') {
        $forms[] = core_text::strtolower($any);
    }
    $ascii = strtolower(preg_replace('/[^a-z0-9]/i', '', $s));
    if ($ascii !== '' && !in_array($ascii, $forms, true)) {
        $forms[] = $ascii;
    }
    return $forms;
}

/**
 * Find a value in a row by trying multiple possible header names.
 *
 * @param array $row Row keyed by header
 * @param array $candidates Header names to try
 * @return string Trimmed value, empty when no header matches
 */
function block_meetinghouse_admin_intake_get(array $row, array $candidates): string {
    $wanted = [];
    foreach ($candidates as $c) {
        foreach (block_meetinghouse_admin_intake_norm((string) $c) as $form) {
            $wanted[$form] = true;
        }
    }
    foreach ($row as $key => $val) {
        foreach (block_meetinghouse_admin_intake_norm((string) $key) as $form) {
            if (isset($wanted[$form])) {
                return trim((string) $val);
            }
        }
    }
    return '';
}

/**
 * Exam columns the register recognizes: code => header names, from the
 * transcript's catalog. Empty when the register is not installed.
 */
function block_meetinghouse_admin_intake_exam_columns(): array {
    if (!class_exists('\\local_meetinghouse_transcript\\extexam\\register')) {
        return [];
    }
    $out = [];
    foreach (\local_meetinghouse_transcript\extexam\catalog::exams() as $code => $def) {
        if (!empty($def['intakeheaders'])) {
            $out[$code] = $def['intakeheaders'];
        }
    }
    return $out;
}

/**
 * A spreadsheet date (text or Excel serial) as the register's stored day, or null.
 *
 * @param string $value Cell value
 * @return int|null
 */
function block_meetinghouse_admin_intake_exam_date(string $value): ?int {
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $tz = core_date::get_server_timezone();
    if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
        // Excel serial days count from 1899-12-30.
        $unix = ((int) $value - 25569) * DAYSECS;
        [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-m-d', $unix)));
    } else if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $value, $mm)) {
        [$y, $m, $d] = [(int) $mm[3], (int) $mm[2], (int) $mm[1]];
    } else if (($t = strtotime($value . ' 12:00 UTC')) !== false) {
        [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-m-d', $t)));
    } else {
        return null;
    }
    if (!checkdate($m, $d, $y)) {
        return null;
    }
    return \local_meetinghouse_transcript\extexam\register::date_to_store(make_timestamp($y, $m, $d, 0, 0, 0, $tz), $tz);
}

/**
 * Writes one exam column value into the register as an unverified row.
 *
 * @param int $userid Student user id
 * @param int $cohortid Cohort id
 * @param string $code Exam code
 * @param string $value Cell value
 * @param int|null $testdate Test day, or null when unknown
 * @return string 'added', 'existing' or 'text' (kept in the notes, not a valid score)
 */
function block_meetinghouse_admin_intake_save_exam(
    int $userid,
    int $cohortid,
    string $code,
    string $value,
    ?int $testdate
): string {
    $component = 'local_meetinghouse_transcript';
    $catalog = '\\local_meetinghouse_transcript\\extexam\\catalog';
    $score = is_numeric($value) ? (float) $value : null;
    $record = (object) [
        'id' => null, 'userid' => $userid, 'cohortid' => $cohortid, 'examcode' => $code,
        'examvariant' => $catalog::guess_variant($code, $score), 'status' => 'taken',
        'testdate' => $testdate, 'overall' => $score, 'scores' => [],
    ];
    if ($testdate === null) {
        $record->timing = 'before';
        $record->timingnote = get_string('extexam_intake_note', $component);
    }
    $result = 'added';
    $check = $catalog::validate((array) $record);
    if ($score === null || !empty($check['errors']['overall']) || !empty($check['errors']['examvariant'])) {
        $record->overall = null;
        $record->notes = get_string('extexam_intake_badnote', $component, $value);
        if (!empty($check['errors']['examvariant'])) {
            $record->examvariant = null;
        }
        $result = 'text';
    }
    $saved = \local_meetinghouse_transcript\extexam\register::save($record, 'intake');
    // The same sheet uploaded twice must add nothing.
    return !empty($saved['duplicate']) ? 'existing' : $result;
}

/**
 * Send the welcome email to a new student, in the language of their account.
 *
 * The password exists in clear only in this message: it is never shown on
 * the page or written to a log.
 *
 * @param object $user Recipient user record
 * @param string $cohortname Cohort name
 * @param string $password New password
 * @return bool whether the mail was handed to the mailer
 */
function block_meetinghouse_admin_intake_send_welcome(object $user, string $cohortname, string $password): bool {
    // Each school's site writes from its own support address.
    $from = \core_user::get_support_user();
    $strings = get_string_manager();
    $line = fn(string $key, $a = null): string
        => $strings->get_string($key, 'block_meetinghouse_admin', $a, $user->lang ?: null);

    $body = implode("\n", [
        $line('intake_welcome_greeting', $user->firstname),
        '',
        $line('intake_welcome_intro', $cohortname),
        '',
        $line('intake_welcome_details'),
        '  ' . $line('intake_welcome_website', (new moodle_url('/'))->out(false)),
        '  ' . $line('intake_welcome_username', $user->username),
        '  ' . $line('intake_welcome_password', $password),
        '',
        $line('intake_welcome_change'),
        '',
        $line('intake_welcome_help'),
    ]);

    return (bool) email_to_user($user, $from, $line('intake_welcome_subject'), $body);
}

/**
 * Get or create cohort by name (system context).
 *
 * @param string $name Cohort name
 * @return int Cohort id
 */
function block_meetinghouse_admin_intake_get_or_create_cohort(string $name): int {
    global $DB;
    $existing = $DB->get_record(
        'cohort',
        ['name' => $name, 'contextid' => context_system::instance()->id],
        'id',
        IGNORE_MULTIPLE
    );
    if ($existing) {
        return (int) $existing->id;
    }
    $cohort = (object) [
        'name'          => $name,
        'idnumber'      => '',
        'description'   => '',
        'contextid'     => context_system::instance()->id,
        'visible'       => 1,
        'timecreated'   => time(),
        'timemodified'  => time(),
        'component'     => '',
    ];
    return cohort_add_cohort($cohort);
}

/**
 * The school a cohort of this name already belongs to, or null.
 *
 * @param string $name Cohort name
 * @return object|null
 */
function block_meetinghouse_admin_intake_cohort_owner(string $name): ?object {
    global $DB;
    if (!class_exists('\\local_meetinghouse_transcript\\tenant_manager')) {
        return null;
    }
    $cohortid = (int) $DB->get_field(
        'cohort',
        'id',
        ['name' => $name, 'contextid' => context_system::instance()->id],
        IGNORE_MULTIPLE
    );
    return $cohortid ? \local_meetinghouse_transcript\tenant_manager::get_cohort_tenant($cohortid) : null;
}

/**
 * The account a sheet row stands for, found by its address or, failing
 * that, by the username a new account would take.
 *
 * @param string $email Address from the sheet, in lower case
 * @param string $username Username a new account would be given
 * @return stdClass|null The user record, or null when the row is a new person
 */
function block_meetinghouse_admin_intake_find_account(string $email, string $username): ?stdClass {
    global $DB, $CFG;
    // The address is compared as core sign-up compares it (signup_validate_data()
    // in lib/authlib.php): case-insensitive and accent-sensitive among local
    // accounts, so a row in other capitals finds its person on every database.
    // Unlike core, the test ignores allowaccountssameemail: that setting lets
    // people share an address, but a sheet that skipped this test would make a
    // second account for everyone already on the site. Where accounts do share
    // the address, the oldest is taken so a re-upload always lands on the same one.
    $sql = "SELECT *
              FROM {user}
             WHERE " . $DB->sql_equal('email', ':email1', false, true) . "
               AND deleted = 0
               AND id IN (SELECT id
                            FROM {user}
                           WHERE " . $DB->sql_equal('email', ':email2', false, false) . "
                             AND mnethostid = :mnethostid)
          ORDER BY id";
    $params = ['email1' => $email, 'email2' => $email, 'mnethostid' => $CFG->mnet_localhost_id];
    $existing = $DB->get_record_sql($sql, $params, IGNORE_MULTIPLE);
    if (!$existing) {
        // A new account takes the address as its username, so an account
        // already holding that username is this row's person; making another
        // would stop the sheet halfway.
        $existing = $DB->get_record(
            'user',
            ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id, 'deleted' => 0]
        );
    }
    return $existing ?: null;
}

/**
 * Whether an existing account is one a school member must not touch: anyone
 * not already a student or staff member of the uploader's school (an account
 * in no school is not adopted by a sheet), a site admin, or anyone also in a
 * cohort or on the staff of a school the uploader is not in. Only asked for
 * an uploader held to a school, who always has at least one.
 *
 * @param int $userid User id
 * @return bool
 */
function block_meetinghouse_admin_intake_belongs_elsewhere(int $userid): bool {
    global $DB;
    if (!school::can_see_person($userid) || is_siteadmin($userid)) {
        return true;
    }
    $mine = school::tenant_ids();
    [$notmine, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'ibc', false);
    $params['ibcuid'] = $userid;
    if (
        $DB->record_exists_sql(
            "SELECT 1
               FROM {cohort_members} cm
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
              WHERE cm.userid = :ibcuid AND tc.tenantid $notmine",
            $params
        )
    ) {
        return true;
    }
    [$notmine, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'ibs', false);
    $params['ibsuid'] = $userid;
    return $DB->record_exists_select(
        'local_meetinghouse_transcript_tenant_users',
        "userid = :ibsuid AND tenantid $notmine",
        $params
    );
}

/**
 * Whether a group holds a student or a teacher of a school the uploader is not in.
 *
 * @param int $groupid Group id
 * @return bool
 */
function block_meetinghouse_admin_intake_group_elsewhere(int $groupid): bool {
    return school::group_is_elsewhere($groupid);
}

/**
 * An account on the sheet that is staff: a site admin, or a holder of any
 * role outside the student archetype. The sheet lists students; a staff
 * address on it must not be made a student anywhere.
 *
 * @param int $userid User id
 * @return bool
 */
function block_meetinghouse_admin_intake_is_staff(int $userid): bool {
    global $DB;
    if (is_siteadmin($userid)) {
        return true;
    }
    return $DB->record_exists_sql(
        "SELECT 1
           FROM {role_assignments} ra
           JOIN {role} r ON r.id = ra.roleid
          WHERE ra.userid = :uid AND r.archetype <> 'student' AND r.shortname <> 'pm_formerstudent'",
        ['uid' => $userid]
    );
}

/**
 * The role intake enrols with: the stock student role, as placement and
 * promotion do. pm_student carries the suite's own rights and none of
 * Moodle's, so a student with it alone cannot take a quiz.
 */
function block_meetinghouse_admin_intake_student_roleid(): int {
    global $DB;
    $id = $DB->get_field('role', 'id', ['shortname' => 'student']);
    return (int) ($id ?: $DB->get_field('role', 'id', ['shortname' => 'pm_student']));
}

/**
 * Report absence and Update my information check the student's rights at
 * system level, where a course role does not reach.
 *
 * @param int $userid User id
 * @return void
 */
function block_meetinghouse_admin_intake_grant_student_site_role(int $userid): void {
    global $DB;
    $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'pm_student']);
    if ($roleid) {
        role_assign($roleid, $userid, context_system::instance()->id);
    }
}

/**
 * Enroll a user in a course with the student role.
 *
 * @param int $userid User id
 * @param int $courseid Course id
 * @return void
 */
function block_meetinghouse_admin_intake_enroll_in_course(int $userid, int $courseid): void {
    global $DB;
    $context = context_course::instance($courseid);
    $enrol    = enrol_get_plugin('manual');
    $instance = $DB->get_record(
        'enrol',
        ['courseid' => $courseid, 'enrol' => 'manual', 'status' => 0],
        '*',
        IGNORE_MULTIPLE
    );
    if (!$instance) {
        $course     = get_course($courseid);
        $instanceid = $enrol->add_default_instance($course);
        $instance   = $DB->get_record('enrol', ['id' => $instanceid]);
    }
    // A student on the sheet again after a suspension is back.
    $existing = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $userid]);
    if ($existing && (int) $existing->status === ENROL_USER_SUSPENDED) {
        $enrol->update_user_enrol($instance, $userid, ENROL_USER_ACTIVE);
    }
    if (is_enrolled($context, $userid)) {
        return;
    }
    $enrol->enrol_user($instance, $userid, block_meetinghouse_admin_intake_student_roleid());
}

/**
 * The upload form: the sheet, the cohort, the school and the placement course.
 */
class block_meetinghouse_admin_intake_form extends moodleform {
    /**
     * Form fields. The page hands in the lists it has already scoped.
     */
    protected function definition() {
        $mform = $this->_form;
        $data = $this->_customdata;

        $mform->addElement(
            'filepicker',
            'intakefile',
            get_string('intake_file', 'block_meetinghouse_admin'),
            null,
            ['accepted_types' => ['.csv', '.xlsx'], 'maxfiles' => 1]
        );
        $mform->addRule('intakefile', null, 'required');
        $mform->addElement('static', 'intakefilehint', '', $data['columnshint']);

        $mform->addElement(
            'text',
            'cohortname',
            get_string('intake_cohortname', 'block_meetinghouse_admin'),
            ['placeholder' => get_string('intake_cohortname_example', 'block_meetinghouse_admin'), 'size' => 40]
        );
        $mform->setType('cohortname', PARAM_TEXT);
        $mform->addRule('cohortname', null, 'required', null, 'client');

        if ($data['tenants'] !== null) {
            $mform->addElement(
                'select',
                'tenantid',
                get_string('intake_school', 'block_meetinghouse_admin'),
                $data['tenants']
            );
            $mform->addElement('static', 'tenanthint', '', get_string('intake_school_help', 'block_meetinghouse_admin'));
        }

        if ($data['onlycourse'] !== null) {
            $mform->addElement('hidden', 'courseid', $data['onlycourse']->id);
            $mform->addElement(
                'static',
                'coursename',
                get_string('intake_placementcourse', 'block_meetinghouse_admin'),
                format_string($data['onlycourse']->fullname)
            );
        } else {
            $mform->addElement(
                'select',
                'courseid',
                get_string('intake_placementcourse', 'block_meetinghouse_admin'),
                $data['courses']
            );
            $mform->setDefault('courseid', $data['defaultcourse']);
        }
        $mform->setType('courseid', PARAM_INT);

        $mform->addElement('html', $data['clienthtml']);
        $mform->addElement('html', $data['infohtml']);

        $this->add_action_buttons(false, get_string('intake_submit', 'block_meetinghouse_admin'));
    }
}

// The profile fields the admin chose as extra intake columns, each matched
// on the sheet by its name or its short name.
$intakefields = [];
$chosen = array_filter(explode(',', (string) get_config($component, 'intakefields')));
if ($chosen) {
    $intakefields = $DB->get_records_list('user_info_field', 'shortname', $chosen, 'sortorder ASC', 'id, shortname, name');
}
$fieldheaders = [];
$fieldnames = [];
foreach ($intakefields as $field) {
    $fieldnames[$field->shortname] = html_entity_decode(
        format_string($field->name, true, ['context' => context_system::instance()]),
        ENT_QUOTES | ENT_HTML5,
        'UTF-8'
    );
    $fieldheaders[$field->shortname] = [$fieldnames[$field->shortname], $field->name, $field->shortname];
}

// The four columns every sheet has. The template's own headers come first,
// then the spellings sheets commonly use.
$columns = [
    'firstname' => [get_string('intake_col_firstname', $component), 'First Name', 'FirstName', 'First', 'Given Name'],
    'lastname' => [get_string('intake_col_lastname', $component), 'Last Name', 'LastName', 'Family Name', 'FamilyName',
        'Surname'],
    'email' => [get_string('intake_col_email', $component), 'Email Address', 'Email', 'E-mail'],
    'phone' => [get_string('intake_col_phone', $component), 'Phone Number', 'Phone', 'Mobile'],
];
$examcolumns = block_meetinghouse_admin_intake_exam_columns();

// Lists for the form.

$tenants = null;
if (class_exists('\\local_meetinghouse_transcript\\tenant_manager')) {
    if (school::is_scoped()) {
        // A school member files the cohort under one of their own schools,
        // never under none, where they could no longer see it.
        $tenants = [];
        foreach (school::tenant_ids() as $tid) {
            if ($t = \local_meetinghouse_transcript\tenant_manager::get_tenant($tid)) {
                $tenants[$tid] = format_string($t->name);
            }
        }
    } else {
        $tenants = [0 => get_string('intake_school_none', $component)];
        foreach (\local_meetinghouse_transcript\tenant_manager::get_active_tenants() as $t) {
            $tenants[$t->id] = format_string($t->name);
        }
    }
}

// Placement course: the courses that hold a CAT activity, else every course.
// A school member is offered only the courses their school may use, so a
// course only other schools use is neither listed nor accepted.
[$usablesql, $usableparams] = school::course_usable_sql('c.id', 'ipc');
$usablesql = $usablesql === '' ? '' : " AND $usablesql";
$placementcourses = [];
if ($DB->get_manager()->table_exists('mhcat')) {
    $placementcourses = $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.fullname, c.shortname
           FROM {course} c
           JOIN {mhcat} cq ON cq.course = c.id
          WHERE c.visible = 1{$usablesql}
       ORDER BY c.fullname ASC",
        $usableparams
    );
}
if (empty($placementcourses)) {
    $placementcourses = $DB->get_records_sql(
        "SELECT c.id, c.fullname, c.shortname
           FROM {course} c
          WHERE c.visible = 1{$usablesql}
       ORDER BY c.fullname ASC",
        $usableparams
    );
    unset($placementcourses[SITEID]);
}
$onlycourse = count($placementcourses) == 1 ? reset($placementcourses) : null;
$courseopt = [0 => get_string('intake_selectcourse', $component)];
foreach ($placementcourses as $pc) {
    $courseopt[$pc->id] = format_string($pc->fullname);
}
// The course the setup wizard named is offered first.
$wizardcourse = \local_meetinghouse_core\institution::placement_course_id();

// Optional link to a client and portfolio. The portfolio list is filled by
// script once a client is chosen, so both are plain selects read on submit.
$clientopts = [];
if ($DB->get_manager()->table_exists('local_meetinghouse_hub_clients')) {
    // An older hub has no school on its branches; then every client is listed.
    $clientscope = ['1=1', []];
    if (
        class_exists('\\local_meetinghouse_hub\\school_scope')
            && method_exists('\\local_meetinghouse_hub\\school_scope', 'owner_sql')
    ) {
        $clientscope = \local_meetinghouse_hub\school_scope::for_user()->owner_sql('b.tenantid', 'icown');
    } else if (school::is_scoped()) {
        [$clientsql, $clientparams] = \local_meetinghouse_transcript\school_scope::client_in_sql('c.id', 'iccl');
        if ($clientsql !== '') {
            $clientscope = [$clientsql, $clientparams];
        }
    }
    $allclients = $DB->get_records_sql(
        "SELECT c.id, c.name, c.shortname, b.shortname AS branchshort
           FROM {local_meetinghouse_hub_clients} c
           JOIN {local_meetinghouse_hub_branches} b ON b.id = c.branchid
          WHERE {$clientscope[0]}
       ORDER BY b.sortorder, c.name",
        $clientscope[1]
    );
    foreach ($allclients as $ac) {
        // The html_writer::select() call prints option labels as given.
        $clientopts[$ac->id] = s('[' . $ac->branchshort . '] ' . $ac->name);
    }
}

// The portfolio list is answered by the hub, which asks for its manage
// right; a viewer without it gets no client link at all.
$canlinkclient = has_capability('local/meetinghouse_hub:manage', context_system::instance());
$clienthtml = html_writer::start_div('row g-3 mb-3');
$clienthtml .= html_writer::tag('p', get_string('intake_client_link', $component), ['class' => 'small text-muted mb-1 col-12']);
$clienthtml .= html_writer::start_div('col-md-4');
$clienthtml .= html_writer::tag(
    'label',
    get_string('intake_client', $component),
    ['class' => 'form-label', 'for' => 'intake_clientid']
);
$clienthtml .= html_writer::select(
    $clientopts,
    'intake_clientid',
    '',
    ['' => get_string('intake_client_none', $component)],
    ['class' => 'form-select', 'id' => 'intake_clientid']
);
$clienthtml .= html_writer::end_div();
$clienthtml .= html_writer::start_div('col-md-4');
$clienthtml .= html_writer::tag(
    'label',
    get_string('intake_portfolio', $component),
    ['class' => 'form-label', 'for' => 'intake_portfolioid']
);
$clienthtml .= html_writer::select(
    [],
    'intake_portfolioid',
    '',
    ['' => get_string('intake_portfolio_selectclient', $component)],
    [
        'class' => 'form-select', 'id' => 'intake_portfolioid',
    ]
);
$clienthtml .= html_writer::end_div();
$clienthtml .= html_writer::end_div();
if (!$canlinkclient) {
    $clienthtml = '';
}

$infoitems = [
    get_string('intake_info_accounts', $component),
    get_string('intake_info_defaults', $component),
];
if ($fieldnames) {
    $infoitems[] = get_string('intake_info_fields', $component, s(implode(', ', $fieldnames)));
}
if ($examcolumns) {
    $infoitems[] = get_string('intake_info_exams', $component);
}
$infoitems[] = get_string('intake_info_forcechange', $component);
$infoitems[] = get_string('intake_info_cohort', $component);
$infoitems[] = get_string('intake_info_enrol', $component);
$infoitems[] = get_string('intake_info_email', $component);
if ($canlinkclient) {
    $infoitems[] = get_string('intake_info_program', $component);
}
$infohtml = html_writer::div(
    html_writer::tag('strong', get_string('intake_info_heading', $component))
    . html_writer::alist($infoitems),
    'alert alert-info'
);

$columnshint = get_string(
    'intake_columns_required',
    $component,
    html_writer::tag('code', s(implode(', ', array_map(fn($names) => $names[0], $columns))))
);
if ($fieldnames) {
    $columnshint .= html_writer::empty_tag('br') . get_string(
        'intake_columns_optional',
        $component,
        html_writer::tag('code', s(implode(', ', $fieldnames)))
    );
}
if ($examcolumns) {
    $examnames = array_map(fn($h) => core_text::strtoupper($h[0]), $examcolumns);
    $columnshint .= html_writer::empty_tag('br') . get_string('intake_columns_exam', $component, (object) [
        'list' => html_writer::tag('code', s(implode(', ', $examnames))),
        'example' => s(reset($examnames)),
    ]);
}
$columnshint .= html_writer::empty_tag('br') . html_writer::link(
    new moodle_url('/blocks/meetinghouse_admin/intake_template.php'),
    get_string('intake_template_download', $component)
);

$form = new block_meetinghouse_admin_intake_form(null, [
    'columnshint' => $columnshint,
    'tenants' => $tenants,
    'onlycourse' => $onlycourse,
    'courses' => $courseopt,
    'defaultcourse' => isset($courseopt[$wizardcourse]) ? $wizardcourse : 0,
    'clienthtml' => $clienthtml,
    'infohtml' => $infohtml,
]);

// Process the upload.
$results = [];
$showform = true;

if ($formdata = $form->get_data()) {
    $cohortname = trim($formdata->cohortname);
    $courseid   = (int) ($formdata->courseid ?? 0);
    $tenantid   = (int) ($formdata->tenantid ?? 0);

    $ext = strtolower(pathinfo((string) $form->get_new_filename('intakefile'), PATHINFO_EXTENSION));
    $content = $form->get_file_content('intakefile');

    if ($content === false || !in_array($ext, ['csv', 'xlsx'], true)) {
        \core\notification::error(get_string('intake_badtype', $component));
    } else {
        try {
            // The request directory is emptied when the page ends.
            $tmppath = make_request_directory() . '/intake.' . $ext;
            file_put_contents($tmppath, $content);
            [$headers, $rows] = block_meetinghouse_admin_intake_parse_file($tmppath, $ext);

            if (school::is_scoped()) {
                // The form offered only the uploader's own schools and the
                // listed courses; the posted ids are held to the same lists.
                if (!isset($tenants[$tenantid])) {
                    throw new intake_refused(get_string('intake_school_notyours', $component));
                }
                if ($courseid && !isset($placementcourses[$courseid])) {
                    throw new intake_refused(get_string('intake_course_notfound', $component));
                }
                // A cohort of this name the uploader cannot see is another
                // school's or nobody's, and either way not theirs to fill.
                $samename = $DB->get_fieldset_select(
                    'cohort',
                    'id',
                    'name = :name AND contextid = :ctx',
                    ['name' => $cohortname, 'ctx' => context_system::instance()->id]
                );
                foreach ($samename as $samecohortid) {
                    if (!\local_meetinghouse_transcript\school_scope::can_see_cohort((int) $samecohortid)) {
                        throw new intake_refused(
                            get_string('intake_cohort_notyours', $component, s($cohortname))
                        );
                    }
                }
                // The sheet's students join the group of the cohort's name in the
                // placement course, which must not be another school's class.
                $samegroup = $courseid ? groups_get_group_by_name($courseid, $cohortname) : false;
                if ($samegroup && block_meetinghouse_admin_intake_group_elsewhere((int) $samegroup)) {
                    throw new intake_refused(
                        get_string('intake_group_otherschool', $component, s($cohortname))
                    );
                }
            }

            // A cohort of another school is never pulled into this one: the
            // sheet's students would land on that school's registers.
            $owner = block_meetinghouse_admin_intake_cohort_owner($cohortname);
            if ($tenantid && $owner && (int) $owner->id !== $tenantid) {
                // A school member is told the name of a school only when it is one of theirs.
                if (school::is_scoped() && !in_array((int) $owner->id, school::tenant_ids(), true)) {
                    throw new intake_refused(
                        get_string('intake_cohort_notyours', $component, s($cohortname))
                    );
                }
                throw new intake_refused(get_string(
                    'intake_cohort_otherschool',
                    $component,
                    (object) ['cohort' => s($cohortname), 'school' => format_string($owner->name)]
                ));
            }

            // The cohort and its placement group are made when the first row
            // is written, so a sheet whose every row is skipped leaves neither.
            $cohortid = 0;
            $groupid = 0;
            $makecohort = function () use (&$cohortid, &$groupid, $cohortname, $tenantid, $courseid): void {
                if ($cohortid) {
                    return;
                }
                $cohortid = block_meetinghouse_admin_intake_get_or_create_cohort($cohortname);
                // The school's staff see the cohort only once it is theirs.
                if (
                    $tenantid && class_exists('\\local_meetinghouse_transcript\\tenant_manager')
                        && \local_meetinghouse_transcript\tenant_manager::get_tenant($tenantid)
                ) {
                    \local_meetinghouse_transcript\tenant_manager::assign_cohort($tenantid, $cohortid);
                }
                // Create or get a group in the placement course matching the cohort name.
                if ($courseid) {
                    $groupid = groups_get_group_by_name($courseid, $cohortname);
                    if (!$groupid) {
                        $groupdata = new stdClass();
                        $groupdata->courseid = $courseid;
                        $groupdata->name     = $cohortname;
                        $groupid = groups_create_group($groupdata);
                    }
                }
            };

            // Exam scores go to the English exams register, never to profile fields.
            $examadded = 0;
            $examtext = [];

            $created  = 0;
            $updated  = 0;
            $skipped  = 0;
            $errors   = [];

            foreach ($rows as $i => $row) {
                // Skip completely empty rows.
                if (empty(array_filter($row))) {
                    continue;
                }

                // Extract fields.
                $firstname = block_meetinghouse_admin_intake_get($row, $columns['firstname']);
                $lastname  = block_meetinghouse_admin_intake_get($row, $columns['lastname']);
                $email     = strtolower(trim(block_meetinghouse_admin_intake_get($row, $columns['email'])));

                // Validate minimum required fields.
                if (empty($email) || empty($firstname)) {
                    $errors[] = get_string('intake_missing_row', $component, $i + 2);
                    $skipped++;
                    continue;
                }
                // The email is the username, so a bad one would stop the whole
                // sheet halfway when the account is made.
                if (!validate_email($email)) {
                    $errors[] = get_string('intake_bademail_row', $component, (object) ['row' => $i + 2, 'email' => $email]);
                    $skipped++;
                    continue;
                }

                // Build username from email.
                $username = $email;
                $password = '';

                $existing = block_meetinghouse_admin_intake_find_account($email, $username);

                // An account outside the school is neither changed nor named:
                // the row is skipped with its number only.
                if ($existing && school::is_scoped() && block_meetinghouse_admin_intake_belongs_elsewhere((int) $existing->id)) {
                    $errors[] = get_string('intake_otherschool_row', $component, $i + 2);
                    $skipped++;
                    continue;
                }

                $makecohort();

                if ($existing) {
                    // Update profile fields only.
                    $userid = $existing->id;
                    $updated++;
                } else {
                    // Create user. No timezone is given, so the account follows
                    // the site's.
                    $newuser = (object) [
                        'auth'        => 'manual',
                        'confirmed'   => 1,
                        'username'    => $username,
                        'email'       => $email,
                        'firstname'   => $firstname,
                        'lastname'    => $lastname,
                        'maildisplay' => 0,
                        'mailformat'  => 1,
                        'lang'        => 'en',
                        'mnethostid'  => $CFG->mnet_localhost_id,
                        'timecreated' => time(),
                        'timemodified' => time(),
                        'password'    => 'to be hashed',
                    ];
                    // The sheet's phone number goes on the new account's own profile (Adam,
                    // 2026-11-13); an existing account's number is left as its owner set it.
                    $phone = clean_param(block_meetinghouse_admin_intake_get($row, $columns['phone']), PARAM_NOTAGS);
                    if ($phone !== '') {
                        $newuser->phone1 = core_text::substr($phone, 0, 20);
                    }

                    // Insert and set password properly.
                    // Moodle 5.3 deprecates user_create_user() (MDL-82650); 5.1 lacks the replacement.
                    $newuser->id = method_exists(\core\user::class, 'create_user')
                        ? \core\user::create_user($newuser, false, false)
                        : user_create_user($newuser, false, false);
                    // A random password the site's password policy accepts
                    // (ruling 9, 2026-11-13); an existing account keeps its own.
                    $password = generate_password();
                    update_internal_user_password($newuser, $password);

                    // Force password change on first login.
                    set_user_preference('auth_forcepasswordchange', 1, $newuser->id);

                    $userid  = $newuser->id;
                    $created++;
                }

                // A staff account on the sheet keeps its rights: no student
                // role at system level, where pm_student's prohibits would
                // take every staff page away, and no placement enrolment.
                $isstaff = !empty($existing) && block_meetinghouse_admin_intake_is_staff((int) $userid);
                if ($isstaff) {
                    $errors[] = get_string(
                        'intake_staff_row',
                        $component,
                        (object) ['row' => $i + 2, 'name' => trim("$firstname $lastname")]
                    );
                }

                // The extra columns the admin chose go to their profile fields.
                $profile = [];
                foreach ($fieldheaders as $shortname => $names) {
                    $value = block_meetinghouse_admin_intake_get($row, $names);
                    if ($value !== '') {
                        $profile['profile_field_' . $shortname] = $value;
                    }
                }
                if ($profile) {
                    profile_save_data((object) (['id' => $userid] + $profile));
                }

                // Add to cohort.
                if (!$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
                    cohort_add_member($cohortid, $userid);
                }

                foreach ($examcolumns as $code => $examheaders) {
                    $value = block_meetinghouse_admin_intake_get($row, $examheaders);
                    if ($value === '') {
                        continue;
                    }
                    $datevalue = block_meetinghouse_admin_intake_get($row, array_map(fn($h) => $h . ' Date', $examheaders));
                    try {
                        $outcome = block_meetinghouse_admin_intake_save_exam(
                            $userid,
                            $cohortid,
                            $code,
                            $value,
                            block_meetinghouse_admin_intake_exam_date($datevalue)
                        );
                    } catch (moodle_exception $e) {
                        $errors[] = get_string('intake_exam_row_error', $component, (object) [
                            'row' => $i + 2, 'exam' => strtoupper($code), 'message' => $e->getMessage()]);
                        continue;
                    }
                    if ($outcome !== 'existing') {
                        $examadded++;
                    }
                    if ($outcome === 'text') {
                        $examtext[] = get_string(
                            'extexam_intake_bad',
                            'local_meetinghouse_transcript',
                            (object) ['row' => $i + 2, 'exam' => strtoupper($code), 'value' => $value]
                        );
                    }
                }

                // Enroll in placement course and add to group.
                if ($courseid && !$isstaff) {
                    block_meetinghouse_admin_intake_enroll_in_course($userid, $courseid);
                    if ($groupid && !groups_is_member($groupid, $userid)) {
                        groups_add_member($groupid, $userid);
                    }
                }
                if (!$isstaff) {
                    block_meetinghouse_admin_intake_grant_student_site_role($userid);
                }

                // Send welcome email to new users only.
                if (empty($existing)) {
                    $userobj = $DB->get_record('user', ['id' => $userid]);
                    if (!block_meetinghouse_admin_intake_send_welcome($userobj, $cohortname, $password)) {
                        $errors[] = get_string(
                            'intake_welcome_failed_row',
                            $component,
                            (object) ['row' => $i + 2, 'email' => $email]
                        );
                    }
                }

                $results[] = [
                    'name'   => trim("$firstname $lastname"),
                    'email'  => $email,
                    'status' => empty($existing) ? 'created' : 'updated',
                ];
            }

            // Summary notification. The row messages carry text typed on the
            // sheet, so they are escaped here.
            \core\notification::success(get_string(
                'intake_done',
                $component,
                (object) ['created' => $created, 'updated' => $updated, 'skipped' => $skipped]
            ));
            foreach ($errors as $err) {
                \core\notification::warning(s($err));
            }
            if ($examcolumns) {
                \core\notification::success(get_string('extexam_intake_saved', 'local_meetinghouse_transcript', $examadded));
                foreach ($examtext as $msg) {
                    \core\notification::warning(s($msg));
                }
            } else if (
                array_filter($rows, fn($r) => block_meetinghouse_admin_intake_get(
                    $r,
                    ['IELTS', 'TOEFL', 'PTE', 'Duolingo']
                ) !== '')
            ) {
                \core\notification::warning(get_string('intake_exams_ignored', $component));
            }

            // Auto-create program record if client/portfolio specified.
            $intakeclientid = $canlinkclient ? optional_param('intake_clientid', 0, PARAM_INT) : 0;
            $intakeportfolioid = $canlinkclient ? optional_param('intake_portfolioid', 0, PARAM_INT) : 0;
            if ($intakeclientid && $intakeportfolioid && $cohortid) {
                // Check if program already exists for this cohort.
                $dbman = $DB->get_manager();
                $existingprog = $dbman->table_exists('local_meetinghouse_hub_programs')
                    && $DB->record_exists('local_meetinghouse_hub_programs', ['cohortid' => $cohortid]);
                if (!$existingprog) {
                    // The ids come from the form but are checked here: a
                    // portfolio of another client, or a client of a school
                    // the uploader cannot see, would file the program where
                    // nobody meant it to go.
                    $hubscope = (class_exists('\\local_meetinghouse_hub\\school_scope')
                        && method_exists('\\local_meetinghouse_hub\\school_scope', 'can_see_client'))
                        ? \local_meetinghouse_hub\school_scope::for_user() : null;
                    $portfolioclient = $dbman->table_exists('local_meetinghouse_hub_portfolios')
                        ? $DB->get_field('local_meetinghouse_hub_portfolios', 'clientid', ['id' => $intakeportfolioid]) : false;
                    $linkproblem = '';
                    if ((int) $portfolioclient !== (int) $intakeclientid) {
                        $linkproblem = $hubscope
                            ? get_string('portfolio_wrongclient', 'local_meetinghouse_hub')
                            : get_string('intake_portfolio_wrongclient', $component);
                    } else if ($hubscope && !$hubscope->can_see_client((int) $intakeclientid)) {
                        $linkproblem = get_string('school_notyours', 'local_meetinghouse_hub');
                    } else if (!$hubscope && !\local_meetinghouse_transcript\school_scope::can_see_client((int) $intakeclientid)) {
                        $linkproblem = get_string('intake_client_notfound', $component);
                    }
                    if ($linkproblem !== '') {
                        \core\notification::warning($linkproblem);
                    } else if ($dbman->table_exists('local_meetinghouse_hub_programs')) {
                        $prog = new stdClass();
                        $prog->clientid = $intakeclientid;
                        $prog->portfolioid = $intakeportfolioid;
                        $prog->name = $cohortname;
                        $prog->cohortid = $cohortid;
                        $prog->status = 'active';
                        $prog->startdate = time();
                        $prog->notes = '';
                        $prog->createdby = $USER->id;
                        $prog->timecreated = time();
                        $prog->timemodified = time();
                        $DB->insert_record('local_meetinghouse_hub_programs', $prog);
                        \core\notification::success(get_string('intake_program_created', $component, s($cohortname)));
                    }
                }
            }

            $showform = false;
        } catch (intake_refused $e) {
            \core\notification::error($e->getMessage());
        } catch (Exception $e) {
            debugging('Intake upload error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            \core\notification::error(get_string('intake_processerror', $component));
        }
    }
}

// Output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('intake_title', $component));

if ($showform) {
    $form->display();

    // Fill the portfolio list when a client is chosen.
    $PAGE->requires->js_call_amd('block_meetinghouse_admin/intake_upload', 'init', [
        (new moodle_url(
            '/local/meetinghouse_hub/ajax_programs.php',
            ['action' => 'getportfolios', 'sesskey' => sesskey()]
        ))->out(false),
    ]);
} else {
    echo $OUTPUT->single_button($PAGE->url, get_string('intake_another', $component), 'get');
}

// Results table.
if (!empty($results)) {
    echo $OUTPUT->heading(get_string('intake_results', $component), 4);
    $table = new html_table();
    $table->head = [
        get_string('intake_col_name', $component),
        get_string('intake_col_email', $component),
        get_string('intake_col_status', $component),
    ];
    $table->attributes['class'] = 'generaltable table-sm';
    foreach ($results as $r) {
        $badge = $r['status'] === 'created'
            ? html_writer::tag('span', get_string('intake_status_created', $component), ['class' => 'badge bg-success text-white'])
            : html_writer::tag('span', get_string('intake_status_updated', $component), ['class' => 'badge bg-info text-white']);
        $table->data[] = [s($r['name']), s($r['email']), $badge];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->footer();
