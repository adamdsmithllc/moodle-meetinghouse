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
 * CLI: bulk-suspend or unsuspend every member of a system cohort.
 *
 * Usage:
 *   php cohort_suspend.php --idnumber=COHORT-2026A --suspend
 *   php cohort_suspend.php --idnumber=COHORT-2026A --unsuspend
 *   php cohort_suspend.php --cohortid=23 --suspend
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognised] = cli_get_params([
    'idnumber'  => null,
    'cohortid'  => null,
    'suspend'   => false,
    'unsuspend' => false,
    'help'      => false,
], [
    'h' => 'help',
]);

if ($unrecognised) {
    cli_error(get_string(
        'cliunknowoption',
        'admin',
        implode("\n  ", $unrecognised)
    ));
}

if ($options['help']) {
    $component = 'block_meetinghouse_admin';
    echo get_string('cli_suspend_help', $component) . "\n\n"
        . get_string('cli_suspend_help_options', $component) . "\n"
        . '  --idnumber=STRING   ' . get_string('cli_suspend_help_idnumber', $component) . "\n"
        . '  --cohortid=INT      ' . get_string('cli_suspend_help_cohortid', $component) . "\n"
        . '  --suspend           ' . get_string('cli_suspend_help_suspend', $component) . "\n"
        . '  --unsuspend         ' . get_string('cli_suspend_help_unsuspend', $component) . "\n"
        . '  -h, --help          ' . get_string('cli_suspend_help_help', $component) . "\n\n"
        . get_string('cli_suspend_help_examples', $component) . "\n"
        . "  \$ sudo -u www-data php cohort_suspend.php --idnumber=COHORT-2026A --suspend\n"
        . "  \$ sudo -u www-data php cohort_suspend.php --idnumber=COHORT-2026A --unsuspend\n";
    exit(0);
}

if ($options['suspend'] && $options['unsuspend']) {
    cli_error(get_string('cli_suspend_both', 'block_meetinghouse_admin'));
}
if (!$options['suspend'] && !$options['unsuspend']) {
    cli_error(get_string('cli_suspend_neither', 'block_meetinghouse_admin'));
}
if (!$options['idnumber'] && !$options['cohortid']) {
    cli_error(get_string('cli_suspend_nocohortarg', 'block_meetinghouse_admin'));
}

if ($options['cohortid']) {
    $cohort = $DB->get_record('cohort', ['id' => (int) $options['cohortid']]);
} else {
    $cohort = $DB->get_record('cohort', ['idnumber' => $options['idnumber']]);
}

if (!$cohort) {
    cli_error(get_string('invalidcohort', 'block_meetinghouse_admin'));
}

$suspend = (bool) $options['suspend'];

cli_writeln(get_string(
    $suspend ? 'cli_suspend_progress_suspend' : 'cli_suspend_progress_unsuspend',
    'block_meetinghouse_admin',
    $cohort->idnumber ? $cohort->name . ' (' . $cohort->idnumber . ')' : $cohort->name
));

$result = \block_meetinghouse_admin\local\write_engine::set_cohort_members_suspended(
    (int) $cohort->id,
    $suspend
);

if (!$result->ok) {
    cli_error(html_entity_decode($result->message, ENT_QUOTES));
}

// The engine escapes its message for the web page; a terminal wants the plain text back.
cli_writeln(html_entity_decode($result->message, ENT_QUOTES));
exit(0);
