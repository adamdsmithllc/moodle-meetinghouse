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
 * Public registration form. No login required.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php'); // phpcs:ignore moodle.Files.RequireLogin.Missing -- Public signup page, no login by design.

use local_meetinghouse_register\form\register_form;
use local_meetinghouse_register\local\languages;
use local_meetinghouse_register\local\link_manager;
use local_meetinghouse_register\local\registrar;

$lang = optional_param('lang', 'en', PARAM_ALPHANUMEXT);
$btoken = optional_param('b', '', PARAM_ALPHANUMEXT);

$config = get_config('local_meetinghouse_register');
\local_meetinghouse_register\local\registrar::require_open();

// Validate the chosen language; fall back to English.
if (!languages::get($lang)) {
    $lang = 'en';
}
$langdef = languages::get($lang);
$link = link_manager::get_by_token($btoken);

// Every plugin string in the language the visitor picked; a language whose
// pack is not installed on the site reads in English.
$s = fn($id, $a = null) => languages::str($id, $lang, $a);

// The same language for core's own texts (date selector, buttons) and the text direction.
$moodlelang = languages::moodle_code($lang);
force_current_language($moodlelang);

$urlparams = ['lang' => $lang];
if ($btoken !== '') {
    $urlparams['b'] = $btoken;
}
$PAGE->set_url(new moodle_url('/local/meetinghouse_register/register.php', $urlparams));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('base');
$PAGE->set_title($s('form_title'));
$PAGE->set_heading('');
$PAGE->add_body_class('mhreg-page');

$backurl = new moodle_url('/local/meetinghouse_register/index.php', $btoken !== '' ? ['b' => $btoken] : []);

$mform = new register_form($PAGE->url->out(false), ['lang' => $lang, 'btoken' => $btoken]);

if ($mform->is_cancelled()) {
    redirect($backurl);
}

if ($data = $mform->get_data()) {
    // Honeypot or throttle: pretend success without creating anything.
    if (!empty($data->website) || registrar::ip_throttled(getremoteaddr())) {
        echo $OUTPUT->header();
        echo $OUTPUT->notification(
            $s('thanks_generic'),
            \core\output\notification::NOTIFY_SUCCESS
        );
        echo $OUTPUT->footer();
        die();
    }

    $user = registrar::register($data, $link);

    $courseid = ($link && $link->courseid > 0)
        ? $link->courseid
        : (int) ($config->defaultcourseid ?? 0);

    if (empty($user->confirmed) || !empty($config->requireconfirmation)) {
        // No auto-login: ask them to check email. An unconfirmed account
        // cannot log in before the mailed link is opened, so the login
        // button is only for the confirmed one.
        echo $OUTPUT->header();
        echo $OUTPUT->notification(
            $s('success_checkemail', s($user->email)),
            \core\output\notification::NOTIFY_SUCCESS
        );
        if (!empty($user->confirmed)) {
            echo html_writer::link(
                new moodle_url('/login/index.php'),
                $s('go_to_login'),
                ['class' => 'btn btn-primary']
            );
        }
        echo $OUTPUT->footer();
        die();
    }

    // Default path: auto-login and drop them straight into the course.
    complete_user_login($user);
    $dest = $courseid
        ? new moodle_url('/course/view.php', ['id' => $courseid])
        : new moodle_url('/');
    redirect($dest, $s('success_enrolled'), 2);
}

echo $OUTPUT->header();
echo html_writer::start_div('mhreg-form', ['dir' => $langdef['rtl'] ? 'rtl' : 'ltr', 'lang' => $lang]);
echo html_writer::tag('h1', $s('form_heading'), ['class' => 'mhreg-heading']);
if ($link) {
    echo html_writer::div($s('picker_partner', format_string($link->name)), 'mhreg-partner');
}
echo html_writer::link($backurl, $s('change_language'), ['class' => 'mhreg-changelang']);
$mform->display();
echo html_writer::end_div();
echo $OUTPUT->footer();
