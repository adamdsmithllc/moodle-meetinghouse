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
 * Admin tool: manually trigger a full exam review refresh.
 *
 * Resets the examrev_last_refresh watermark to 0 and runs the
 * aggregator inline so newly-flagged exams (whose attempts finished
 * before the last Saturday 02:00 cron) get picked up without waiting
 * for next Saturday. Equivalent to:
 *   set_config('examrev_last_refresh', 0, 'local_meetinghouse_transcript')
 *   sudo -u www-data php admin/cli/scheduled_task.php
 *       --execute='\local_meetinghouse_transcript\task\refresh_exam_review'
 *
 * Restricted to admin-tier capability. The aggregator is fast (typical
 * full run: ~6 quizzes / 120 attempts / under one second), so it
 * runs synchronously and shows the trace output on return.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\aggregator;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:viewexamreview_admin', $syscontext);

$confirm = optional_param('confirm', 0, PARAM_BOOL);

$baseurl = new moodle_url('/local/meetinghouse_transcript/examrev_refresh.php');
$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examrev_refresh_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_refresh_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

global $DB, $OUTPUT;

$flaggedcount = $DB->count_records('local_meetinghouse_transcript_examrev_flagged');
$lastrefresh  = (int) get_config('local_meetinghouse_transcript', 'examrev_last_refresh');

// Cancel leads to this plugin's own report index: the admin block is a
// separate plugin and has no page to return to.
$homeurl = new moodle_url('/local/meetinghouse_transcript/admin_exam_psychometrics.php');

echo $OUTPUT->header();

if (!$confirm) {
    // Show state + confirmation.
    echo html_writer::start_div('container-fluid');

    echo html_writer::tag(
        'p',
        get_string('examrev_refresh_intro', 'local_meetinghouse_transcript')
    );

    echo html_writer::start_tag('dl', ['class' => 'row']);
    echo html_writer::tag(
        'dt',
        get_string('examrev_refresh_lastrun', 'local_meetinghouse_transcript'),
        ['class' => 'col-sm-4 text-muted']
    );
    echo html_writer::tag(
        'dd',
        $lastrefresh > 0
            ? userdate($lastrefresh)
            : get_string('examrev_refresh_never', 'local_meetinghouse_transcript'),
        ['class' => 'col-sm-8']
    );
    echo html_writer::tag(
        'dt',
        get_string('examrev_refresh_flaggedcount', 'local_meetinghouse_transcript'),
        ['class' => 'col-sm-4 text-muted']
    );
    echo html_writer::tag(
        'dd',
        (int) $flaggedcount,
        ['class' => 'col-sm-8']
    );
    echo html_writer::end_tag('dl');

    if ($flaggedcount === 0) {
        echo $OUTPUT->notification(
            get_string('examrev_refresh_noflagged', 'local_meetinghouse_transcript'),
            'warning'
        );
        $flagurl = new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php');
        echo $OUTPUT->single_button(
            $flagurl,
            get_string('examrev_flag_title', 'local_meetinghouse_transcript'),
            'get'
        );
    } else {
        $confirmurl = new moodle_url($baseurl, [
            'confirm' => 1,
            'sesskey' => sesskey(),
        ]);
        echo $OUTPUT->confirm(
            get_string(
                'examrev_refresh_confirm',
                'local_meetinghouse_transcript',
                (int) $flaggedcount
            ),
            $confirmurl,
            $homeurl
        );
    }

    echo html_writer::end_div();
    echo $OUTPUT->footer();
    exit;
}

require_sesskey();

// Avoid web timeouts on large backlogs; aggregator is normally sub-second.
core_php_time_limit::raise(600);
raise_memory_limit(MEMORY_EXTRA);

// Force a full re-aggregation pass: watermark to 0 means every flagged
// quiz's attempts are eligible, including ones flagged after the last run.
set_config('examrev_last_refresh', 0, 'local_meetinghouse_transcript');

$started = microtime(true);
$error = null;
$stats = ['quizzes' => 0, 'attempts' => 0, 'errors' => 0];

try {
    $stats = aggregator::refresh_all(0);
    // Mark a fresh watermark so next Saturday's cron only does the delta.
    set_config('examrev_last_refresh', time(), 'local_meetinghouse_transcript');
} catch (Throwable $e) {
    $error = $e->getMessage();
}

$elapsed = round(microtime(true) - $started, 2);

if ($error !== null) {
    echo $OUTPUT->notification(
        get_string('examrev_refresh_fail', 'local_meetinghouse_transcript', s($error)),
        'error'
    );
} else {
    echo $OUTPUT->notification(
        get_string('examrev_refresh_done', 'local_meetinghouse_transcript', (object) [
            'quizzes'  => (int) ($stats['quizzes'] ?? 0),
            'attempts' => (int) ($stats['attempts'] ?? 0),
            'errors'   => (int) ($stats['errors'] ?? 0),
            'elapsed'  => $elapsed,
        ]),
        ($stats['errors'] ?? 0) > 0 ? 'warning' : 'success'
    );
}

echo $OUTPUT->single_button(
    new moodle_url('/local/meetinghouse_transcript/admin_exam_psychometrics.php'),
    get_string('examrev_refresh_viewreports', 'local_meetinghouse_transcript'),
    'get'
);

echo $OUTPUT->single_button(
    $baseurl,
    get_string('back'),
    'get'
);

echo $OUTPUT->footer();
