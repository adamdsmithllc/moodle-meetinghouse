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
 * Withdraw leftover teaching access from classes that have already ended.
 *
 * Ending a class used to close only its schedule rows, leaving the group
 * membership and the course-level teaching role behind. Those leftovers
 * accumulate one cohort at a time: a teacher picks up a role on a level
 * shell and still holds it while a later cohort runs in that same
 * shell, which lets them take attendance for classes they have never
 * taught and puts them in the student body of class lists.
 *
 * local_meetinghouse_hub\closeout now runs when a class is ended, so this only
 * has to clear the backlog. Dry run by default; nothing is written until
 * the word "go" is passed.
 *
 * Usage:
 *   php cli/closeout_classes.php                 - report every ended class
 *   php cli/closeout_classes.php --cohort=NAME   - one cohort
 *   php cli/closeout_classes.php --class=42      - one class
 *   php cli/closeout_classes.php go              - write
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

$commit = false;
$cohortfilter = '';
$classfilter = 0;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === 'go') {
        $commit = true;
    } else if (strpos($arg, '--cohort=') === 0) {
        $cohortfilter = trim(substr($arg, 9));
    } else if (strpos($arg, '--class=') === 0) {
        $classfilter = (int) substr($arg, 8);
    } else {
        cli_writeln(get_string('cli_closeout_badarg', 'local_meetinghouse_hub', $arg));
        cli_writeln(get_string('cli_closeout_usage', 'local_meetinghouse_hub'));
        exit(1);
    }
}

$params = [];
$where = "cl.status = 'ended'";
if ($classfilter) {
    $where = 'cl.id = :classid';
    $params['classid'] = $classfilter;
}

$classes = $DB->get_records_sql(
    "SELECT cl.id, cl.courseid, cl.groupid, cl.status, cl.enddate,
            g.name AS groupname, c.shortname AS coursename
       FROM {local_meetinghouse_hub_classes} cl
  LEFT JOIN {groups} g ON g.id = cl.groupid
       JOIN {course} c ON c.id = cl.courseid
      WHERE $where
   ORDER BY g.name ASC",
    $params
);

// A class whose group was deleted is exactly the backlog this exists to
// clear; an inner join would hide it.
foreach ($classes as $cl) {
    if ($cl->groupname === null) {
        $cl->groupname = get_string('groupdeleted', 'local_meetinghouse_hub');
    }
}

if ($cohortfilter !== '') {
    $classes = array_filter(
        $classes,
        static fn($cl) => stripos($cl->groupname, $cohortfilter) !== false
    );
}

if (empty($classes)) {
    cli_writeln(get_string('cli_closeout_nomatch', 'local_meetinghouse_hub'));
    exit(0);
}

cli_writeln(get_string($commit ? 'cli_closeout_applying' : 'cli_closeout_dryrun', 'local_meetinghouse_hub'));
cli_writeln('');

$totalwrites = 0;
$totalskips = 0;

foreach ($classes as $cl) {
    $plan = \local_meetinghouse_hub\closeout::plan((int) $cl->id);
    if (empty($plan)) {
        continue;
    }

    $writes = array_filter($plan, static fn($p) => $p['action'] !== 'skip');
    $skips = array_filter($plan, static fn($p) => $p['action'] === 'skip');

    cli_writeln(get_string(
        'cli_closeout_class',
        'local_meetinghouse_hub',
        (object) ['group' => $cl->groupname, 'course' => $cl->coursename, 'id' => $cl->id]
    ));

    $writeword = get_string($commit ? 'cli_closeout_done' : 'cli_closeout_would', 'local_meetinghouse_hub');
    $keepword = get_string('cli_closeout_keep', 'local_meetinghouse_hub');
    foreach ($writes as $p) {
        cli_writeln('  ' . $writeword . '  ' . $p['fullname'] . ' - ' . $p['detail']);
    }
    foreach ($skips as $p) {
        cli_writeln('  ' . $keepword . '  ' . $p['fullname'] . ' - ' . $p['detail']);
    }

    if (empty($writes)) {
        cli_writeln('  ' . get_string('cli_closeout_nothing', 'local_meetinghouse_hub'));
    }
    cli_writeln('');

    $totalwrites += count($writes);
    $totalskips += count($skips);

    if ($commit && !empty($writes)) {
        \local_meetinghouse_hub\closeout::apply((int) $cl->id, $plan);
    }
}

cli_writeln('---');
cli_writeln(get_string(
    $commit ? 'cli_closeout_totaldone' : 'cli_closeout_totalwould',
    'local_meetinghouse_hub',
    (object) ['writes' => $totalwrites, 'skips' => $totalskips]
));
if (!$commit && $totalwrites > 0) {
    cli_writeln(get_string('cli_closeout_rerun', 'local_meetinghouse_hub'));
}
