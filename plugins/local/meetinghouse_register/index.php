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
 * Public language picker. No login required.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php'); // phpcs:ignore moodle.Files.RequireLogin.Missing -- Public signup page, no login by design.

use local_meetinghouse_register\local\languages;
use local_meetinghouse_register\local\link_manager;

$btoken = optional_param('b', '', PARAM_ALPHANUMEXT);

\local_meetinghouse_register\local\registrar::require_open();

$link = link_manager::require_by_token($btoken);
if ($link && !empty($link->leadform)) {
    redirect(link_manager::public_url($btoken, true));
}
$partner = $link ? format_string($link->name) : '';

$urlparams = $btoken !== '' ? ['b' => $btoken] : [];
$PAGE->set_url(new moodle_url('/local/meetinghouse_register/index.php', $urlparams));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('base');
$PAGE->set_title(get_string('picker_title', 'local_meetinghouse_register'));
$PAGE->set_heading('');
$PAGE->add_body_class('mhreg-page');

// Build a register link for a language code carrying the partner token.
$reglink = function ($code) use ($btoken) {
    $p = ['lang' => $code];
    if ($btoken !== '') {
        $p['b'] = $btoken;
    }
    return new moodle_url('/local/meetinghouse_register/register.php', $p);
};

echo $OUTPUT->header();

echo html_writer::start_div('mhreg-picker');

if ($partner !== '') {
    echo html_writer::div(
        get_string('picker_partner', 'local_meetinghouse_register', $partner),
        'mhreg-partner'
    );
}

echo html_writer::tag(
    'h1',
    get_string('picker_heading', 'local_meetinghouse_register'),
    ['class' => 'mhreg-heading']
);

// Top languages: large buttons.
echo html_writer::start_div('mhreg-top');
foreach (languages::top() as $code => $def) {
    $dir = $def['rtl'] ? 'rtl' : 'ltr';
    $inner = html_writer::div($def['autonym'], 'mhreg-autonym') .
             html_writer::div($def['tagline'], 'mhreg-tagline');
    echo html_writer::link(
        $reglink($code),
        $inner,
        ['class' => 'mhreg-btn mhreg-btn-top', 'dir' => $dir, 'lang' => $code]
    );
}
echo html_writer::end_div();

// Common languages: column grid, alphabetised.
echo html_writer::tag(
    'h2',
    get_string('picker_more', 'local_meetinghouse_register'),
    ['class' => 'mhreg-subheading']
);
echo html_writer::start_div('mhreg-grid');
foreach (languages::common() as $code => $def) {
    $dir = $def['rtl'] ? 'rtl' : 'ltr';
    $inner = html_writer::span($def['autonym'], 'mhreg-autonym-sm') .
             html_writer::span($def['tagline'], 'mhreg-tagline-sm');
    echo html_writer::link(
        $reglink($code),
        $inner,
        ['class' => 'mhreg-btn mhreg-btn-grid', 'dir' => $dir, 'lang' => $code]
    );
}
echo html_writer::end_div();

echo html_writer::end_div();

echo $OUTPUT->footer();
