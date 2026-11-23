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
 * CLI: manually refresh exam review aggregates for one quiz or all flagged exam quizzes.
 *
 * Run:
 *   php local/transcript/cli/refresh_exam_review.php --quizid=123
 *   php local/transcript/cli/refresh_exam_review.php --all
 *   php local/transcript/cli/refresh_exam_review.php --all --since=1714380000
 *
 * Use this to bootstrap historic exam data after first install, to
 * test changes to the aggregator, or to refresh a specific quiz right
 * after attempts finish without waiting for Saturday's cron.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_meetinghouse_transcript\examreview\aggregator;

[$options, $unrecognized] = cli_get_params([
    'quizid' => 0,
    'all'    => false,
    'since'  => 0,
    'help'   => false,
], [
    'h' => 'help',
]);

if ($options['help'] || (empty($options['quizid']) && empty($options['all']))) {
    cli_writeln(<<<EOT
Refresh exam review aggregates from quiz attempt data.

Options:
  --quizid=N    Refresh just one quiz (must be flagged as an exam).
  --all         Refresh every flagged exam quiz with recent attempts.
  --since=TS    With --all, only re-process attempts updated after this
                unix timestamp. 0 = all attempts.
  -h, --help    Show this help.

Examples:
  php cli/refresh_exam_review.php --quizid=123
  php cli/refresh_exam_review.php --all
EOT);
    exit(0);
}

if (!empty($options['quizid'])) {
    $quizid = (int) $options['quizid'];
    cli_writeln("Refreshing quizid=$quizid ...");
    if (!aggregator::is_flagged_exam($quizid)) {
        cli_error("Quiz $quizid is not flagged as an exam. " .
            "Flag it under Site admin > Reports > Flag quizzes as exams first.");
    }
    $start = microtime(true);
    $n = aggregator::refresh_quiz($quizid, (int) $options['since']);
    $elapsed = round(microtime(true) - $start, 2);
    cli_writeln("Done. Processed $n attempts in {$elapsed}s.");
    cli_writeln("Inspect with:");
    cli_writeln("  SELECT userid, totalscore, totalmax, durationsec");
    cli_writeln("  FROM mdl_mh_transcript_examrev_attempt WHERE quizid=$quizid;");
    exit(0);
}

if ($options['all']) {
    cli_writeln('Refreshing all flagged exam quizzes...');
    $start = microtime(true);
    $stats = aggregator::refresh_all((int) $options['since']);
    $elapsed = round(microtime(true) - $start, 2);
    cli_writeln(sprintf(
        "Done in %ss: %d quizzes, %d attempts, %d errors.",
        $elapsed,
        $stats['quizzes'],
        $stats['attempts'],
        $stats['errors']
    ));
    exit(0);
}
