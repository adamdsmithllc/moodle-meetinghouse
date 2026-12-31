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
     * self-registration off no anonymous visitor creates an account, unless
     * the administrator opened these links alone (setting linksonly).
     *
     * @throws \moodle_exception when registration is closed
     */
    public static function require_open(): void {
        global $CFG;
        require_once($CFG->libdir . '/authlib.php');

        if (empty(get_config('local_meetinghouse_register', 'enabled'))) {
            throw new \moodle_exception('registration_disabled', 'local_meetinghouse_register');
        }
        if (signup_is_enabled() === false && empty(get_config('local_meetinghouse_register', 'linksonly'))) {
            throw new \moodle_exception('selfregistration_off', 'local_meetinghouse_register');
        }
    }

    /**
     * Whether a new account waits for its email address to be confirmed.
     *
     * The setting decides. Where the links are open although the site's
     * self-registration is off, nobody gets in without a proven address.
     *
     * @return bool
     */
    public static function confirms_by_email(): bool {
        global $CFG;
        require_once($CFG->libdir . '/authlib.php');

        return !empty(get_config('local_meetinghouse_register', 'requireconfirmation')) || signup_is_enabled() === false;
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

        // Resolve target courses and cohort.
        $lead = !empty($link) && !empty($link->leadform);
        $courseids = !empty($link) ? link_manager::course_ids($link) : [];
        if (!$courseids) {
            $courseids = array_filter([(int) ($config->defaultcourseid ?? 0)]);
        }
        // The first course is where the registrant starts.
        $courseid = reset($courseids) ?: 0;
        $cohortid = (!empty($link) && $link->cohortid > 0)
            ? $link->cohortid
            : setup::ensure_default_cohort();

        $confirm = self::confirms_by_email();

        // Build the user record. An account that waits for confirmation has
        // the secret that confirm.php checks the mailed link against.
        $user = new \stdClass();
        $user->auth         = 'manual';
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
        $user->country      = $data->country ?? $data->birthcountry ?? '';
        $user->institution  = $data->organization ?? '';
        $user->lang         = languages::moodle_code($data->lang);
        // Only the short form asks for a password; the others set one from the welcome mail.
        $user->password     = $lead && !empty($data->password) ? $data->password : generate_password(12);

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
        if (!$lead && \local_meetinghouse_register\form\register_form::asks_exams()) {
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

        // Enrol into the target courses as a student.
        foreach ($courseids as $i => $id) {
            self::enrol_student($id, $userid, $lead, $lead || $i > 0);
        }

        // Report absence and Update my information check the student's
        // rights at system level, where a course role does not reach. A
        // system role for an unverified public account is the admin's
        // choice, so it waits for the setting (off on a new install).
        if (!$lead && get_config('local_meetinghouse_register', 'assignsystemrole')) {
            $pmstudent = (int) $DB->get_field('role', 'id', ['shortname' => 'pm_student']);
            if ($pmstudent) {
                role_assign($pmstudent, $userid, \context_system::instance()->id);
            }
        }

        // A partner's registrants form a class group in the course, named
        // after their cohort, as an intake upload's students do.
        if (!empty($link) && !$lead && $cohortid) {
            foreach ($courseids as $id) {
                self::add_to_partner_group($id, $cohortid, $userid);
            }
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

        // The complete_user_login() call and the confirmation mail need the full
        // record (currentlogin, deleted, secret and the name fields), not the
        // partial one built above.
        $record = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);

        // One mail, in the registrant's chosen language: the welcome, which
        // carries the confirmation link where one is needed. The account exists
        // either way, so a mail that fails is not an error page: core mails the
        // link again from the login page and when a new password is asked for.
        $mail = ($lead ? 'welcome_lead' : 'welcome') . ($confirm ? '_confirm' : '');
        $lang = isset($data->lang) ? $data->lang : 'en';
        if (!self::send_welcome($record, $courseid, $lang, $mail, $lead ? self::link_owner($link) : null)) {
            debugging('local_meetinghouse_register: welcome mail not sent to user ' . $userid, DEBUG_DEVELOPER);
        }

        return $record;
    }

    /**
     * Count a registration on its link, and tell the owner of the link when it is a lead.
     *
     * This waits for the first login: only then is the account open, whether the
     * registrant confirmed the address or the staff did it by hand.
     *
     * @param int $userid
     * @return void
     */
    public static function complete(int $userid): void {
        global $DB;
        $open = ['userid' => $userid, 'completed' => 0];
        if (!$DB->record_exists('local_meetinghouse_register_signups', $open)) {
            return;
        }
        // Two logins at the same moment, and the owner should hear once.
        $lock = \core\lock\lock_config::get_lock_factory('local_meetinghouse_register')->get_lock('complete' . $userid, 5);
        if (!$lock) {
            return;
        }
        try {
            if (!$DB->record_exists('local_meetinghouse_register_signups', $open)) {
                return;
            }
            $DB->set_field('local_meetinghouse_register_signups', 'completed', 1, $open);
        } finally {
            $lock->release();
        }
        $link = self::signup_link($userid);
        if (!$link) {
            return;
        }
        link_manager::bump_count($link->id);
        if (!empty($link->leadform)) {
            self::tell_link_owner($link, \core_user::get_user($userid, '*', MUST_EXIST), self::link_owner($link));
        }
    }

    /**
     * The account that a mailed link belongs to, or null when the link is not good.
     *
     * @param int $userid
     * @param string $secret
     * @return \stdClass|null Full user record
     */
    public static function user_by_secret(int $userid, string $secret): ?\stdClass {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0, 'auth' => 'manual']);
        if (
            !$user || $secret === '' || !hash_equals((string) $user->secret, $secret)
            || !$DB->record_exists('local_meetinghouse_register_signups', ['userid' => $userid])
        ) {
            return null;
        }
        return $user;
    }

    /**
     * The registrant proved the address: open the account.
     *
     * @param \stdClass $user From user_by_secret()
     * @return void
     */
    public static function confirm(\stdClass $user): void {
        global $DB;
        $DB->set_field('user', 'confirmed', 1, ['id' => $user->id]);
        \core\event\user_updated::create_from_userid($user->id)->trigger();
    }

    /**
     * Where a registrant starts: the first course of the link, or the site's default course.
     * Either may have changed since the registration, so the person must be in it.
     *
     * @param int $userid
     * @return \moodle_url
     */
    public static function start_url(int $userid): \moodle_url {
        $link = self::signup_link($userid);
        $courseids = $link ? link_manager::course_ids($link) : [];
        $courseids[] = (int) get_config('local_meetinghouse_register', 'defaultcourseid');
        foreach (array_filter($courseids) as $courseid) {
            $context = \context_course::instance($courseid, IGNORE_MISSING);
            if ($context && is_enrolled($context, $userid)) {
                return new \moodle_url('/course/view.php', ['id' => $courseid]);
            }
        }
        return new \moodle_url('/my/');
    }

    /**
     * The link that a person registered through, unless it was deleted since.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    protected static function signup_link(int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record_sql(
            'SELECT l.*
               FROM {local_meetinghouse_register_links} l
               JOIN {local_meetinghouse_register_signups} s ON s.linkid = l.id
              WHERE s.userid = ?',
            [$userid],
            IGNORE_MULTIPLE
        ) ?: null;
    }

    /**
     * Find or create a manual enrol instance and enrol the user as a student.
     *
     * @param int $courseid
     * @param int $userid
     * @param bool $lead A lead takes Moodle's student role: the suite's own is for the school's students
     * @param bool $quiet Leave out the course's own welcome mail: a link into many courses would send one for each
     * @return void
     */
    protected static function enrol_student($courseid, $userid, $lead = false, $quiet = false) {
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
        if ($quiet) {
            $instance = clone $instance;
            $instance->customint1 = ENROL_DO_NOT_SEND_EMAIL;
        }
        // The suite's own student role once Role setup has made it.
        $roleid = (int) ((!$lead ? $DB->get_field('role', 'id', ['shortname' => 'pm_student']) : 0)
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
     * @param string $mail Which text: welcome or welcome_lead, with _confirm where the address must be proven
     * @param \stdClass|null $replyto Who gets a lead's reply
     * @return bool Whether the mail went out
     */
    protected static function send_welcome($user, $courseid, $lang, $mail, $replyto = null): bool {
        // Plain here: the HTML part escapes the whole text once.
        $sitename = format_string(get_site()->fullname, true, ['escape' => false]);
        $loginurl = (new \moodle_url('/login/index.php'))->out(false);
        $reseturl = (new \moodle_url('/login/forgot_password.php'))->out(false);
        $courseurl = $courseid
            ? (new \moodle_url('/course/view.php', ['id' => $courseid]))->out(false)
            : (new \moodle_url('/'))->out(false);

        $a = (object) [
            'firstname' => $user->firstname,
            'sitename'  => $sitename,
            'email'     => $user->email,
            'username'  => $user->username,
            'loginurl'  => $loginurl,
            'reseturl'  => $reseturl,
            'courseurl' => $courseurl,
            'confirmurl' => (new \moodle_url('/local/meetinghouse_register/confirm.php', [
                'u' => $user->id,
                's' => $user->secret,
            ]))->out(false),
        ];

        $subject = languages::str($mail . '_subject', $lang, $a);
        $body = languages::str($mail . '_body', $lang, $a);
        $html = self::mail_html(
            $body,
            [$loginurl, $reseturl, $courseurl],
            $a->confirmurl,
            languages::str('confirm_button', $lang),
            !empty(languages::get($lang)['rtl'])
        );

        $supportuser = \core_user::get_support_user();
        return email_to_user(
            $user,
            $supportuser,
            $subject,
            $body,
            $html,
            '',
            '',
            true,
            $replyto ? $replyto->email : '',
            $replyto ? fullname($replyto) : ''
        );
    }

    /**
     * The HTML part of a mail, made from its text, so that a translator writes one text.
     *
     * Only the addresses that the plugin itself put there become links. The text also holds what a
     * visitor typed, and nobody may send a link of their own under the school's name.
     *
     * @param string $body Plain text, with an empty line between paragraphs
     * @param string[] $links The addresses to link
     * @param string $buttonurl The address that stands alone in a paragraph and becomes the button
     * @param string $label The words on the button
     * @param bool $rtl Whether the language is written from right to left
     * @return string
     */
    protected static function mail_html(
        string $body,
        array $links = [],
        string $buttonurl = '',
        string $label = '',
        bool $rtl = false
    ): string {
        global $CFG, $PAGE;

        $config = get_config('local_meetinghouse_register');
        $color = (string) ($config->mailcolor ?? '');
        $output = $PAGE->get_renderer('core');

        $anchors = [];
        foreach ($links as $url) {
            $anchors[s($url)] = \html_writer::link($url, s($url), ['style' => 'color:#1f4e9e;']);
        }

        $blocks = [];
        foreach (preg_split('/\R{2,}/u', trim($body)) ?: [$body] as $paragraph) {
            if ($buttonurl !== '' && trim($paragraph) === $buttonurl) {
                $blocks[] = ['button' => ['url' => $buttonurl, 'label' => $label]];
                continue;
            }
            $blocks[] = ['html' => nl2br(strtr(s($paragraph), $anchors))];
        }
        return $output->render_from_template('local_meetinghouse_register/mail', [
            'color' => preg_match('/^(#[0-9a-f]{3}|#[0-9a-f]{6}|[a-z]+|(rgb|hsl)\([\d\s,.%]+\))$/i', $color) ? $color : '#0f6cbf',
            'direction' => $rtl ? 'rtl' : 'ltr',
            'align' => $rtl ? 'right' : 'left',
            'logourl' => !empty($config->maillogo) ? (string) $output->get_logo_url(null, 200) : '',
            'sitename' => format_string(get_site()->fullname, true, ['escape' => false]),
            'siteurl' => $CFG->wwwroot,
            'blocks' => $blocks,
        ]);
    }

    /**
     * Who hears about the leads of a link: the staff member who made it, as long
     * as that person may still manage links, and otherwise the site administrator.
     *
     * @param \stdClass $link
     * @return \stdClass
     */
    protected static function link_owner($link) {
        $owner = \core_user::get_user((int) $link->usercreated);
        $may = $owner && !$owner->deleted && !$owner->suspended
            && has_capability('local/meetinghouse_register:managelinks', \context_system::instance(), $owner);
        return $may ? $owner : get_admin();
    }

    /**
     * Tell the owner of the link about a new lead.
     *
     * @param \stdClass $link
     * @param \stdClass $user The new account
     * @param \stdClass $owner
     * @return void
     */
    protected static function tell_link_owner($link, $user, $owner) {
        $countries = get_string_manager()->get_list_of_countries(true);
        $a = (object) [
            'link' => format_string($link->name),
            'name' => fullname(\core_user::get_user($user->id)),
            'email' => $user->email,
            'organization' => $user->institution,
            'country' => $countries[$user->country] ?? '',
            'phone' => $user->phone1,
        ];
        $body = get_string('lead_body', 'local_meetinghouse_register', $a);
        email_to_user(
            $owner,
            \core_user::get_support_user(),
            get_string('lead_subject', 'local_meetinghouse_register', $a),
            $body,
            self::mail_html($body)
        );
    }
}
