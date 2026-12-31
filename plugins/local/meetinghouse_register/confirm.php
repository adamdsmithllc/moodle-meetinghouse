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
 * The page behind the link in the confirmation mail. No login required.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php'); // phpcs:ignore moodle.Files.RequireLogin.Missing -- The registrant has no open account yet.

use local_meetinghouse_register\local\registrar;

$userid = required_param('u', PARAM_INT);
$secret = required_param('s', PARAM_ALPHANUM);

$PAGE->set_url(new moodle_url('/local/meetinghouse_register/confirm.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('login');
// The address of this page opens the account, so no other site is told it.
$PAGE->set_cacheable(false);
$PAGE->add_body_class('mhreg-confirm-page');
@header('Referrer-Policy: no-referrer');

$user = registrar::user_by_secret($userid, $secret);
$PAGE->set_title(get_string('confirm_title', 'local_meetinghouse_register'));
$PAGE->set_heading(format_string($SITE->fullname));

if ($user && $user->confirmed) {
    // The link signs a person in once; after that it is the password's job.
    if ((int) $USER->id !== (int) $user->id) {
        $SESSION->wantsurl = registrar::start_url($userid)->out(false);
        redirect(new moodle_url('/login/index.php'), get_string('confirm_already', 'local_meetinghouse_register'));
    }
    redirect(registrar::start_url($userid));
}

if ($user && data_submitted()) {
    registrar::confirm($user);
    complete_user_login(get_complete_user_data('id', $userid));
    \core\session\manager::apply_concurrent_login_limit($userid, session_id());
    redirect(registrar::start_url($userid), get_string('success_enrolled', 'local_meetinghouse_register'), 2);
}

// For this page only: a forced language would stay in the session and block the language menu.
$previouslang = $user ? force_current_language($user->lang) : null;

echo $OUTPUT->header();
echo html_writer::start_div('mhreg-confirm text-center');
if ($user) {
    // Mail filters open every link before the person does, and some run its scripts,
    // so the account opens only when somebody presses the button.
    echo html_writer::tag('h1', get_string('confirm_title', 'local_meetinghouse_register'), ['class' => 'h3']);
    echo html_writer::tag('p', get_string('confirm_press', 'local_meetinghouse_register'));
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out(false), 'id' => 'mhreg-confirm']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'u', 'value' => $userid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 's', 'value' => $secret]);
    echo html_writer::tag('button', get_string('confirm_button', 'local_meetinghouse_register'), [
        'type' => 'submit',
        'class' => 'btn btn-primary',
    ]);
    echo html_writer::end_tag('form');
    // The second request of a double click would come back signed out.
    $PAGE->requires->js_init_code("document.getElementById('mhreg-confirm').addEventListener('submit', "
        . "function() { this.querySelector('button').disabled = true; });");
} else {
    echo $OUTPUT->notification(get_string('confirm_bad', 'local_meetinghouse_register'), 'error', false);
    echo html_writer::link(new moodle_url('/login/index.php'), get_string('go_to_login', 'local_meetinghouse_register'), [
        'class' => 'btn btn-primary',
    ]);
}
echo html_writer::end_div();
echo $OUTPUT->footer();
if ($previouslang !== null) {
    force_current_language($previouslang);
}
