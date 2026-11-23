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
 * Creates the account, applies profile data, enrols, adds to cohort, logs the lead.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\local;

/**
 * Creates the account, applies profile data, enrols, adds to cohort, logs the lead.
 */
class registrar {
    /** Max accounts allowed from one IP per hour. */
    const IP_HOURLY_LIMIT = 12;

    /**
     * Stop with the closed message unless registration is open: the plugin's
     * own switch is on and the site allows self-registration. With
     * self-registration off no anonymous visitor creates an account,
     * whatever this plugin's setting says.
     *
     * @throws \moodle_exception when registration is closed
     */
    public static function require_open(): void {
        global $CFG;
        require_once($CFG->libdir . '/authlib.php');

        if (empty(get_config('local_meetinghouse_register', 'enabled'))) {
            throw new \moodle_exception('registration_disabled', 'local_meetinghouse_register');
        }
        if (signup_is_enabled() === false) {
            throw new \moodle_exception('selfregistration_off', 'local_meetinghouse_register');
        }
    }

    /**
     * Whether a new account waits for its email address to be confirmed.
     *
     * Confirmation is the site's own signup flow (the confirmation mail and
     * login/confirm.php), so it needs this plugin's setting and a signup
     * method that confirms, which email-based self-registration is. Without
     * both the account is a confirmed manual one, as it always was.
     */
    public static function confirms_by_email(): bool {
        global $CFG;
        require_once($CFG->libdir . '/authlib.php');

        return !empty(get_config('local_meetinghouse_register', 'requireconfirmation'))
            && signup_get_user_confirmation_authplugin() !== false;
    }

    /**
     * Check whether the requesting IP has exceeded the hourly signup limit.
     *
     * @param string $ip
     * @return bool
     */
    public static function ip_throttled($ip) {
        global $DB;
        if (empty($ip)) {
            return false;
        }
        $since = time() - HOURSECS;
        $count = $DB->count_records_select(
            'local_meetinghouse_register_signups',
            'ip = ? AND timecreated > ?',
            [$ip, $since]
        );
        return $count >= self::IP_HOURLY_LIMIT;
    }

    /**
     * Create and provision a new public registrant.
     *
     * @param object $data validated form data
     * @param object|false $link B2B link record, or false for public
     * @return object created user record
     */
    public static function register($data, $link = false) {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/user/lib.php');
        require_once($CFG->dirroot . '/user/profile/lib.php');
        require_once($CFG->dirroot . '/cohort/lib.php');
        require_once($CFG->libdir . '/enrollib.php');

        // The pages check this too; here it covers every path to an account.
        self::require_open();

        $config = get_config('local_meetinghouse_register');

        // Resolve target course and cohort.
        $courseid = (!empty($link) && $link->courseid > 0)
            ? $link->courseid
            : (int) ($config->defaultcourseid ?? 0);
        $cohortid = (!empty($link) && $link->cohortid > 0)
            ? $link->cohortid
            : setup::ensure_default_cohort();

        $confirm = self::confirms_by_email();

        // Build the user record. An account that waits for confirmation is
        // issued as the site's signup issues it: under the signup method,
        // with the secret that login/confirm.php checks the mailed link against.
        $user = new \stdClass();
        $user->auth         = $confirm ? $CFG->registerauth : 'manual';
        $user->confirmed    = $confirm ? 0 : 1;
        if ($confirm) {
            $user->secret   = random_string(15);
        }
        $user->mnethostid   = $CFG->mnet_localhost_id;
        $user->username     = self::unique_username($data->email);
        $user->email        = $data->email;
        $user->firstname    = $data->firstname;
        $user->middlename   = isset($data->middlename) ? $data->middlename : '';
        $user->lastname     = $data->lastname;
        $user->phone1       = isset($data->phone) ? $data->phone : '';
        $user->city         = isset($data->city) ? $data->city : '';
        $user->country      = isset($data->birthcountry) ? $data->birthcountry : '';
        $user->lang         = languages::moodle_code($data->lang);
        $user->password     = generate_password(12);

        // Moodle 5.3 deprecates user_create_user() in favor of \core\user::create_user() (MDL-82650);
        // 5.1 has only the function, so both paths stay while 5.1 is supported.
        $userid = method_exists(\core\user::class, 'create_user')
            ? \core\user::create_user($user, true, false)
            : user_create_user($user, true, false);
        $user->id = $userid;

        // Custom profile fields.
        $profile = new \stdClass();
        $profile->id = $userid;
        $profile->profile_field_birthcountry   = isset($data->birthcountry) ? $data->birthcountry : '';
        $profile->profile_field_nativelanguage = isset($data->nativelanguage) ? $data->nativelanguage : '';
        $profile->profile_field_dateofbirth    = isset($data->dateofbirth) ? $data->dateofbirth : 0;
        $profile->profile_field_gender         = isset($data->gender) ? $data->gender : '';
        $profile->profile_field_jobcategory    = isset($data->jobcategory) ? $data->jobcategory : '';
        profile_save_data($profile);

        // Add to cohort.
        if ($cohortid) {
            cohort_add_member($cohortid, $userid);
        }

        // An earlier English exam goes to the transcript's register as
        // user-submitted, not verified. It must never block the account.
        if (\local_meetinghouse_register\form\register_form::asks_exams()) {
            try {
                $answer = \local_meetinghouse_register\form\register_form::exam_answer((object) $data);
                if ($answer) {
                    \local_meetinghouse_transcript\extexam\register::save_from_registration(
                        (int) $userid,
                        (int) $cohortid,
                        $answer
                    );
                }
            } catch (\Throwable $e) {
                debugging('local_meetinghouse_register: exam answer not saved: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        // Enrol into the target course as a student.
        if ($courseid) {
            self::enrol_student($courseid, $userid);
        }

        // Report absence and Update my information check the student's
        // rights at system level, where a course role does not reach. A
        // system role for an unverified public account is the admin's
        // choice, so it waits for the setting (off on a new install).
        if (get_config('local_meetinghouse_register', 'assignsystemrole')) {
            $pmstudent = (int) $DB->get_field('role', 'id', ['shortname' => 'pm_student']);
            if ($pmstudent) {
                role_assign($pmstudent, $userid, \context_system::instance()->id);
            }
        }

        // A partner's registrants form a class group in the course, named
        // after their cohort, as an intake upload's students do.
        if (!empty($link) && $courseid && $cohortid) {
            self::add_to_partner_group($courseid, $cohortid, $userid);
        }

        // Lead log.
        $native = isset($data->nativelanguage) ? $data->nativelanguage : '';
        $DB->insert_record('local_meetinghouse_register_signups', (object) [
            'userid'      => $userid,
            'linkid'      => (!empty($link)) ? (int) $link->id : 0,
            'source'      => (!empty($link)) ? 'b2b' : 'public',
            'nativelang'  => \core_text::substr($native, 0, 64),
            'ip'          => getremoteaddr(),
            'timecreated' => time(),
        ]);

        if (!empty($link)) {
            link_manager::bump_count($link->id);
        }

        // The complete_user_login() call and the confirmation mail need the full
        // record (currentlogin, deleted, secret and the name fields), not the
        // partial one built above.
        $record = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

        // The account exists either way, so a mail that fails is not an
        // error page: core mails the link again when the registrant asks for
        // a password reset.
        if ($confirm && !send_confirmation_email($record)) {
            debugging('local_meetinghouse_register: confirmation mail not sent to user ' . $userid, DEBUG_DEVELOPER);
        }

        // Welcome email with login + password-set instructions, in the registrant's chosen language.
        $lang = isset($data->lang) ? $data->lang : 'en';
        self::send_welcome($user, $courseid, $lang);

        return $record;
    }

    /**
     * Find or create a manual enrol instance and enrol the user as a student.
     *
     * @param int $courseid
     * @param int $userid
     * @return void
     */
    protected static function enrol_student($courseid, $userid) {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course) {
            return;
        }
        $plugin = enrol_get_plugin('manual');
        if (!$plugin) {
            return;
        }
        $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual']);
        if (!$instance) {
            $instanceid = $plugin->add_default_instance($course);
            if (!$instanceid) {
                $instanceid = $plugin->add_instance($course);
            }
            $instance = $DB->get_record('enrol', ['id' => $instanceid]);
        }
        if (!$instance) {
            return;
        }
        // The suite's own student role once Role setup has made it.
        $roleid = (int) ($DB->get_field('role', 'id', ['shortname' => 'pm_student'])
            ?: $DB->get_field('role', 'id', ['shortname' => 'student']));
        $plugin->enrol_user($instance, $userid, $roleid);
    }

    /**
     * Put a partner-link registrant in the course group named after the link's cohort.
     *
     * The name is matched within the link's own school: a same-named group
     * holding another school's students is that school's class, and the
     * registrant stays out of it, as placement.php refuses since 11-05.
     *
     * @param int $courseid
     * @param int $cohortid Link cohort
     * @param int $userid
     * @return void
     */
    protected static function add_to_partner_group($courseid, $cohortid, $userid) {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        $name = $DB->get_field('cohort', 'name', ['id' => $cohortid]);
        if ($name === false || !$DB->record_exists('course', ['id' => $courseid])) {
            return;
        }
        $groupid = groups_get_group_by_name($courseid, $name);
        if ($groupid && self::group_of_other_school((int) $groupid, (int) $cohortid)) {
            debugging('local_meetinghouse_register: group "' . $name . '" in course ' . $courseid
                . ' holds another school\'s students; registrant ' . $userid . ' not added', DEBUG_DEVELOPER);
            return;
        }
        if (!$groupid) {
            $groupid = groups_create_group((object) ['courseid' => $courseid, 'name' => $name]);
        }
        if ($groupid && !groups_is_member($groupid, $userid)) {
            groups_add_member($groupid, $userid);
        }
    }

    /**
     * Whether a group holds a student of a school other than the link cohort's.
     * A cohort in no school counts as outside every school, so its registrants
     * never join a school's class; without the transcript's schools nothing is partitioned.
     *
     * @param int $groupid
     * @param int $cohortid Link cohort
     * @return bool
     */
    protected static function group_of_other_school(int $groupid, int $cohortid): bool {
        global $DB;
        if (!$DB->get_manager()->table_exists('local_meetinghouse_transcript_tenant_cohorts')) {
            return false;
        }
        $tenantid = (int) $DB->get_field(
            'local_meetinghouse_transcript_tenant_cohorts',
            'tenantid',
            ['cohortid' => $cohortid],
            IGNORE_MULTIPLE
        );
        return $DB->record_exists_sql(
            "SELECT 1
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
              WHERE gm.groupid = :groupid AND tc.tenantid <> :tenantid",
            ['groupid' => $groupid, 'tenantid' => $tenantid]
        );
    }

    /**
     * Generate a unique username derived from the email local part.
     *
     * @param string $email
     * @return string
     */
    protected static function unique_username($email) {
        global $DB, $CFG;
        $base = \core_text::strtolower(trim($email));
        $base = clean_param($base, PARAM_USERNAME);
        if ($base === '') {
            $base = 'user';
        }
        $username = $base;
        $i = 1;
        while ($DB->record_exists('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id])) {
            $i++;
            $username = $base . $i;
        }
        return $username;
    }

    /**
     * Send a branded welcome email pointing the learner into the course.
     *
     * @param \stdClass $user
     * @param int $courseid 0 for none
     * @param string $lang Internal language code from the picker
     * @return void
     */
    protected static function send_welcome($user, $courseid, $lang = 'en') {
        global $CFG, $DB;

        $sitename = format_string(get_site()->fullname);
        $loginurl = (new \moodle_url('/login/index.php'))->out(false);
        $reseturl = (new \moodle_url('/login/forgot_password.php'))->out(false);
        $courseurl = $courseid
            ? (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false)
            : (new \moodle_url('/'))->out(false);

        $a = (object) [
            'firstname' => $user->firstname,
            'sitename'  => $sitename,
            'email'     => $user->email,
            'loginurl'  => $loginurl,
            'reseturl'  => $reseturl,
            'courseurl' => $courseurl,
        ];

        $subject = languages::str('welcome_subject', $lang, $a);
        $body = languages::str('welcome_body', $lang, $a);

        $supportuser = \core_user::get_support_user();
        email_to_user($user, $supportuser, $subject, $body, text_to_html($body));
    }
}
