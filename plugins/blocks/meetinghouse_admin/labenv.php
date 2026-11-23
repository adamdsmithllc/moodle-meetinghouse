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
 * Lab connection diagnostic.
 *
 * Shows exactly what the server receives for the current request: the
 * resolved client IP, any proxy-forwarded addresses, and the user agent.
 * Open this from two different lab machines to see whether anything
 * distinguishes them once they share a public IP.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();
// The page prints proxy headers and the reverse proxy settings, so it sits with the forensics pages.
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/labenv.php');
$PAGE->set_title(get_string('link_lab_diagnostic', $component));
$PAGE->set_heading(get_string('link_lab_diagnostic', $component));
$PAGE->set_pagelayout('admin');

// Nothing here belongs to a school, but a viewer in none is stopped as on
// every page of the feature.
school::stop_if_no_school();

// The page exists to show the request headers exactly as they arrive, so
// they are read raw here and escaped where they are printed.
$notset = get_string('labenv_notset', $component);
$server = function (string $key) use ($notset): string {
    return (isset($_SERVER[$key]) && $_SERVER[$key] !== '')
        ? (string) $_SERVER[$key] : $notset;
};

// Header and server variable names are shown as they are spelled on the wire.
$rows = [
    [get_string('labenv_resolvedip', $component), getremoteaddr()],
    [get_string('labenv_remoteaddr', $component), $server('REMOTE_ADDR')],
    ['X-Forwarded-For', $server('HTTP_X_FORWARDED_FOR')],
    ['X-Real-IP', $server('HTTP_X_REAL_IP')],
    ['Client-IP', $server('HTTP_CLIENT_IP')],
    ['Forwarded', $server('HTTP_FORWARDED')],
    [get_string('loginaudit_col_useragent', $component), $server('HTTP_USER_AGENT')],
    [get_string('labenv_reverseproxy', $component),
        get_string(!empty($CFG->reverseproxy) ? 'labenv_on' : 'labenv_off', $component)],
    [get_string('labenv_servertime', $component), userdate(time(), '%Y-%m-%d %H:%M:%S')],
    [get_string('labenv_loggedinas', $component), fullname($USER) . ' (' . $USER->username . ')'],
];

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_lab_diagnostic', $component));
echo html_writer::tag('p', get_string('labenv_intro', $component), ['class' => 'text-muted']);

$table = new html_table();
$table->head = [get_string('labenv_col_field', $component), get_string('labenv_col_value', $component)];
$table->attributes['class'] = 'generaltable';
foreach ($rows as $r) {
    $table->data[] = [s($r[0]), s((string) $r[1])];
}
echo html_writer::table($table);

echo $OUTPUT->footer();
