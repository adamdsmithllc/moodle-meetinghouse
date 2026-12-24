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
 * Public registration form.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\form;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/formslib.php');

use local_meetinghouse_register\local\languages;
use local_meetinghouse_register\local\setup;

/**
 * Public registration form.
 */
class register_form extends \moodleform {
    /** @var string Internal language code from the picker; drives plugin string resolution. */
    protected $lang = 'en';

    /**
     * A plugin string in the language the visitor picked (see languages::str()).
     *
     * @param string $id String identifier
     * @param mixed $a Substitution data
     * @return string
     */
    private function str($id, $a = null) {
        return languages::str($id, $this->lang, $a);
    }

    /**
     * Form elements, in the language the visitor picked.
     */
    protected function definition() {
        $mform = $this->_form;
        $this->lang = $this->_customdata['lang'] ?? 'en';
        $btoken = $this->_customdata['btoken'] ?? '';

        $mform->addElement('hidden', 'lang', $this->lang);
        $mform->setType('lang', PARAM_ALPHANUMEXT);
        $mform->addElement('hidden', 'b', $btoken);
        $mform->setType('b', PARAM_ALPHANUMEXT);

        // Honeypot. Real users never see or fill this.
        $mform->addElement('text', 'website', $this->str('leaveblank'));
        $mform->setType('website', PARAM_RAW);
        $mform->addHelpButton('website', 'leaveblank', 'local_meetinghouse_register');

        $mform->addElement('text', 'firstname', $this->str('field_firstname'), ['maxlength' => 100]);
        $mform->setType('firstname', PARAM_TEXT);
        $mform->addRule('firstname', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'middlename', $this->str('field_middlename'), ['maxlength' => 100]);
        $mform->setType('middlename', PARAM_TEXT);

        $mform->addElement('text', 'lastname', $this->str('field_lastname'), ['maxlength' => 100]);
        $mform->setType('lastname', PARAM_TEXT);
        $mform->addRule('lastname', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'email', $this->str('field_email'), ['maxlength' => 100]);
        $mform->setType('email', PARAM_RAW_TRIMMED);
        $mform->addRule('email', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'phone', $this->str('field_phone'), ['maxlength' => 30]);
        $mform->setType('phone', PARAM_TEXT);
        $mform->addRule('phone', get_string('required'), 'required', null, 'client');

        // Birth country: full Moodle country list, value is ISO code.
        $countries = ['' => $this->str('field_choose')] + get_string_manager()->get_list_of_countries(true);
        $mform->addElement('select', 'birthcountry', $this->str('field_birthcountry'), $countries);
        $mform->addRule('birthcountry', get_string('required'), 'required', null, 'client');

        // Native language: stored as English name for clean reporting.
        $langopts = ['' => $this->str('field_choose')];
        foreach (languages::all() as $def) {
            $langopts[$def['english']] = $def['english'];
        }
        $mform->addElement('select', 'nativelanguage', $this->str('field_nativelanguage'), $langopts);
        $mform->addRule('nativelanguage', get_string('required'), 'required', null, 'client');
        $current = languages::get($this->lang);
        if ($current) {
            $mform->setDefault('nativelanguage', $current['english']);
        }

        $mform->addElement(
            'date_selector',
            'dateofbirth',
            $this->str('field_dateofbirth'),
            ['startyear' => 1940, 'stopyear' => (int) date('Y'), 'optional' => false]
        );

        $mform->addElement(
            'select',
            'gender',
            $this->str('field_gender'),
            ['' => $this->str('field_choose'), 'Male' => $this->str('gender_male'),
            'Female' => $this->str('gender_female')]
        );
        $mform->addRule('gender', get_string('required'), 'required', null, 'client');

        $mform->addElement('text', 'city', $this->str('field_city'), ['maxlength' => 120]);
        $mform->setType('city', PARAM_TEXT);
        $mform->addRule('city', get_string('required'), 'required', null, 'client');

        $jobs = ['' => $this->str('field_choose')];
        foreach (setup::JOB_CATEGORIES as $value => $stringkey) {
            $jobs[$value] = $this->str($stringkey);
        }
        $mform->addElement('select', 'jobcategory', $this->str('field_jobcategory'), $jobs);
        $mform->addRule('jobcategory', get_string('required'), 'required', null, 'client');

        if (self::asks_exams()) {
            $this->add_exam_question($mform);
        }

        // The site's own choice for self-registration: a captcha when the
        // registration method asks for one and the keys are set.
        if (self::captcha_enabled()) {
            $mform->addElement('recaptcha', 'recaptcha_element', get_string('security_question', 'auth'));
            $mform->addHelpButton('recaptcha_element', 'recaptcha', 'auth');
            $mform->closeHeaderBefore('recaptcha_element');
        }

        $this->add_action_buttons(false, $this->str('submit_register'));
    }

    /**
     * Whether the site asks self-registering visitors for a captcha.
     */
    private static function captcha_enabled(): bool {
        global $CFG;
        require_once($CFG->libdir . '/authlib.php');

        return signup_is_enabled() !== false && signup_captcha_enabled();
    }

    /**
     * Whether the form asks about English exams taken before (ruling X11).
     * The register plugin depends only on core, so without the transcript
     * plugin the question is simply absent.
     */
    public static function asks_exams(): bool {
        return (bool) get_config('local_meetinghouse_register', 'askexams')
            && class_exists('\\local_meetinghouse_transcript\\extexam\\register');
    }

    /**
     * One earlier exam. Files are never taken here: an anonymous visitor has
     * no draft area, and an open upload on a public page invites abuse.
     *
     * @param \MoodleQuickForm $mform
     * @return void
     */
    private function add_exam_question(\MoodleQuickForm $mform): void {
        $mform->addElement('header', 'prevexamheader', $this->str('section_prevexam'));
        $mform->setExpanded('prevexamheader');
        $mform->addElement(
            'select',
            'prevexam',
            $this->str('field_prevexam'),
            ['' => $this->str('field_choose'), 'no' => $this->str('prevexam_no'), 'yes' => $this->str('prevexam_yes')]
        );
        $mform->addRule('prevexam', get_string('required'), 'required', null, 'client');

        $choices = ['' => $this->str('field_choose')]
            + \local_meetinghouse_transcript\extexam\catalog::registration_choices();
        $mform->addElement('select', 'prevexamcode', $this->str('field_prevexamcode'), $choices);
        $mform->hideIf('prevexamcode', 'prevexam', 'neq', 'yes');

        $mform->addElement('text', 'prevexamname', $this->str('field_prevexamname'), ['maxlength' => 100]);
        $mform->setType('prevexamname', PARAM_TEXT);
        $mform->hideIf('prevexamname', 'prevexam', 'neq', 'yes');
        $mform->hideIf('prevexamname', 'prevexamcode', 'neq', 'other');

        // Month and year only: most people remember no more than that.
        $months = ['' => '-'];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = sprintf('%02d', $m);
        }
        $thisyear = (int) date('Y');
        $years = ['' => '-'];
        for ($y = $thisyear; $y >= $thisyear - 30; $y--) {
            $years[$y] = (string) $y;
        }
        $mform->addGroup([
            $mform->createElement('select', 'month', '', $months),
            $mform->createElement('select', 'year', '', $years),
            $mform->createElement('checkbox', 'nodate', '', $this->str('prevexam_nodate')),
        ], 'prevexamdate', $this->str('field_prevexamdate'), ' ', true);
        $mform->hideIf('prevexamdate', 'prevexam', 'neq', 'yes');
        $mform->disabledIf('prevexamdate[month]', 'prevexamdate[nodate]', 'checked');
        $mform->disabledIf('prevexamdate[year]', 'prevexamdate[nodate]', 'checked');

        $mform->addElement('text', 'prevexamscore', $this->str('field_prevexamscore'), ['maxlength' => 20, 'size' => 8]);
        $mform->setType('prevexamscore', PARAM_RAW_TRIMMED);
        $mform->hideIf('prevexamscore', 'prevexam', 'neq', 'yes');

        $mform->addElement('text', 'prevexamref', $this->str('field_prevexamref'), ['maxlength' => 100]);
        $mform->setType('prevexamref', PARAM_TEXT);
        $mform->hideIf('prevexamref', 'prevexam', 'neq', 'yes');

        $mform->addElement('static', 'prevexamhelp', '', \html_writer::span(
            s($this->str('prevexam_help')),
            'small text-muted'
        ));
        $mform->hideIf('prevexamhelp', 'prevexam', 'neq', 'yes');
    }

    /**
     * The exam answer in the shape register::save_from_registration() takes,
     * or null when the visitor answered No.
     *
     * @param \stdClass $data Submitted form data
     * @return \stdClass|null
     */
    public static function exam_answer(\stdClass $data): ?\stdClass {
        if (($data->prevexam ?? '') !== 'yes' || empty($data->prevexamcode)) {
            return null;
        }
        $date = (array) ($data->prevexamdate ?? []);
        $nodate = !empty($date['nodate']) || empty($date['month']) || empty($date['year']);
        return (object) [
            'examcode' => $data->prevexamcode,
            'examname' => trim((string) ($data->prevexamname ?? '')),
            // Mid-month noon, so no time zone can move it into another month.
            'testdate' => $nodate ? null : gmmktime(12, 0, 0, (int) $date['month'], 15, (int) $date['year']),
            'nodate' => $nodate,
            'score' => trim((string) ($data->prevexamscore ?? '')),
            'reportref' => trim((string) ($data->prevexamref ?? '')),
        ];
    }

    /**
     * Validate the submitted registration.
     *
     * @param array $data
     * @param array $files
     * @return array Errors by field name
     */
    public function validation($data, $files) {
        global $DB, $CFG;
        $errors = parent::validation($data, $files);

        // Honeypot tripped: reject silently with a generic error.
        if (!empty($data['website'])) {
            $errors['website'] = $this->str('field_required');
        }

        $email = trim($data['email']);
        if (!validate_email($email)) {
            $errors['email'] = $this->str('error_invalidemail');
        } else if (empty($CFG->allowaccountssameemail)) {
            // The same test as core self-registration (signup_validate_data() in
            // lib/authlib.php), so this form lets in no address that core would
            // refuse. Addresses are case-insensitive and accent-sensitive; the
            // accent-insensitive inner query can use the index on MySQL, which
            // keeps the slower outer test to a few rows. There is no deleted = 0
            // test, as in core: delete_user() replaces the address with a hash.
            $sql = "SELECT 'x'
                      FROM {user}
                     WHERE " . $DB->sql_equal('email', ':email1', false, true) . "
                       AND id IN (SELECT id
                                    FROM {user}
                                   WHERE " . $DB->sql_equal('email', ':email2', false, false) . "
                                     AND mnethostid = :mnethostid)";
            $params = ['email1' => $email, 'email2' => $email, 'mnethostid' => $CFG->mnet_localhost_id];
            if ($DB->record_exists_sql($sql, $params)) {
                $errors['email'] = $this->str('error_emailexists');
            }
        }
        if (!isset($errors['email'])) {
            $notallowed = email_is_not_allowed($email);
            if ($notallowed) {
                $errors['email'] = $notallowed;
            }
        }

        // Minimum age check.
        $minage = (int) (get_config('local_meetinghouse_register', 'minage') ?: 16);
        if (!empty($data['dateofbirth'])) {
            $age = (int) floor((time() - $data['dateofbirth']) / (365.25 * DAYSECS));
            if ($age < $minage) {
                $errors['dateofbirth'] = $this->str('error_minage', $minage);
            } else if ($this->below_digital_consent($age)) {
                $errors['dateofbirth'] = $this->str('error_digitalconsent');
            }
        }

        if (self::captcha_enabled()) {
            $response = $this->_form->_submitValues['g-recaptcha-response'] ?? '';
            $captcha = $this->_form->getElement('recaptcha_element');
            if ($response === '') {
                $errors['recaptcha_element'] = get_string('missingrecaptchachallengefield');
            } else if ($captcha->verify($response) !== true) {
                // Compared strictly: verify() answers true or the error text,
                // never false, so a loose test passes every wrong answer. It
                // also leaves that error on the element, as a list when Google
                // sent one, and the form cannot print a list as an attribute.
                $captcha->removeAttribute('error_message');
                $errors['recaptcha_element'] = get_string('incorrectpleasetryagain', 'auth');
            }
        }

        if (self::asks_exams() && ($data['prevexam'] ?? '') === 'yes') {
            $errors += $this->validate_exam($data);
        }

        return $errors;
    }

    /**
     * Whether the site's digital age of consent check is on and this age is
     * under it. The form has no country of residence, so the site's own
     * country decides, or the default age when the site has none.
     *
     * @param int $age
     * @return bool
     */
    private function below_digital_consent(int $age): bool {
        global $CFG;

        if (!\core_auth\digital_consent::is_age_digital_consent_verification_enabled()) {
            return false;
        }
        try {
            return \core_auth\digital_consent::is_minor($age, (string) ($CFG->country ?? ''));
        } catch (\Throwable $e) {
            // An unreadable consent map is the site's to fix; it must not close registration.
            debugging('local_meetinghouse_register: digital consent map not read: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * The exam is required; a score, when given, must fit the exam's scale.
     *
     * @param array $data Submitted form data
     * @return array Errors by field name
     */
    private function validate_exam(array $data): array {
        $errors = [];
        $catalog = '\\local_meetinghouse_transcript\\extexam\\catalog';
        $code = (string) ($data['prevexamcode'] ?? '');
        if ($code === '' || $catalog::exam($code) === null) {
            return ['prevexamcode' => $this->str('error_prevexamcode')];
        }
        if ($code === 'other' && trim((string) ($data['prevexamname'] ?? '')) === '') {
            $errors['prevexamname'] = $this->str('error_prevexamname');
        }
        $date = (array) ($data['prevexamdate'] ?? []);
        if (empty($date['nodate']) && (empty($date['month']) xor empty($date['year']))) {
            $errors['prevexamdate'] = $this->str('error_prevexamdate');
        }
        $score = trim((string) ($data['prevexamscore'] ?? ''));
        if ($score === '' || $code === 'other') {
            return $errors;
        }
        $variant = is_numeric($score) ? $catalog::guess_variant($code, (float) $score) : null;
        $def = $catalog::variant($code, $variant);
        $check = $catalog::validate(['examcode' => $code, 'examvariant' => $variant, 'status' => 'taken',
            'overall' => $score, 'scores' => []]);
        if (!is_numeric($score) || !empty($check['errors']['overall'])) {
            $errors['prevexamscore'] = $this->str('error_prevexamscore', (object) [
                'exam' => $catalog::label($code, null),
                'min' => isset($def['min']) ? $def['min'] + 0 : '',
                'max' => isset($def['max']) ? $def['max'] + 0 : '',
            ]);
        }
        return $errors;
    }
}
