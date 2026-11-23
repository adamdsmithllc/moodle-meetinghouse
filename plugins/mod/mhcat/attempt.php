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
 * Takes a placement attempt: starts or resumes it and serves its items.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);

$engine = new \mod_mhcat\cat_engine($mhcat);
$running = $DB->get_record(
    'mhcat_attempts',
    ['catquizid' => $mhcat->id, 'userid' => $USER->id, 'status' => 'inprogress']
);
if ($running && $engine->close_if_expired($running)) {
    redirect(new moodle_url('/mod/mhcat/view.php', ['id' => $cm->id]));
}

// A refresh after the last answer lands here with nothing running; view.php shows
// the level and the date a new sitting opens, which an error page would not.
if (!$running && empty($engine->can_start((int) $USER->id)['allowed'])) {
    redirect(new moodle_url('/mod/mhcat/view.php', ['id' => $cm->id]));
}

// A stale Start button or a hand-made POST on an empty pool would create an attempt
// that closes at once as pool_exhausted and, with retakes off, use up the sitting.
if (!$running && $engine->first_item_problem() !== null) {
    redirect(
        new moodle_url('/mod/mhcat/view.php', ['id' => $cm->id]),
        get_string('noitems_student', 'mhcat'),
        null,
        \core\output\notification::NOTIFY_WARNING
    );
}

// The same rules as view.php: capability, password, open and close times, and
// the retake rule when this request would start a new attempt.
$engine->check_access($context, !$running);

// Starting runs the clock and uses up any open grant, so only the Start button
// on view.php may do it; resuming a running sitting stays a plain link.
if (!$running) {
    require_sesskey();
}

$attempt = $engine->start_attempt($USER->id);
$timeremaining = $engine->get_time_remaining($attempt);
$total = $engine->total_items($attempt);

$PAGE->set_url('/mod/mhcat/attempt.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($mhcat->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('popup');
// Moodle 5.3 adds a Previous/Next activity footer to every activity page; inside a timed test
// it is a way out of the paper. 5.1 has neither the footer nor the method.
if (method_exists($PAGE, 'set_show_navigation_footer')) {
    $PAGE->set_show_navigation_footer(false);
}

$PAGE->requires->js_call_amd('mod_mhcat/attempt', 'init', [
    $cm->id,
    $attempt->id,
    $total,
    $timeremaining,
]);

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($mhcat->name));

echo html_writer::start_div('mhcat-attempt-container');
echo html_writer::start_div('mhcat-progress mb-3');
echo html_writer::start_div('progress');
echo html_writer::div('', 'progress-bar bg-success', [
    'id' => 'mhcat-progressbar',
    'role' => 'progressbar',
    'style' => 'width: 0%',
    'aria-valuenow' => '0',
    'aria-valuemin' => '0',
    'aria-valuemax' => '100',
]);
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::div('', 'mhcat-status text-muted mb-3', ['id' => 'mhcat-status', 'aria-live' => 'polite']);

echo html_writer::div('', 'mhcat-timer mb-3', [
    'id' => 'mhcat-timer',
    'style' => $timeremaining > 0 ? '' : 'display:none',
]);

echo html_writer::div(
    html_writer::div(get_string('loading', 'mhcat'), 'mhcat-loading'),
    '',
    ['id' => 'mhcat-question-container']
);

echo html_writer::div(
    html_writer::tag('button', get_string('submitanswer', 'mhcat'), [
        'id' => 'mhcat-submit-btn',
        'class' => 'btn btn-primary mt-3',
        'style' => 'display:none',
    ]),
    'mhcat-submit-area'
);

echo html_writer::div('', 'mhcat-feedback mt-2', ['id' => 'mhcat-feedback', 'aria-live' => 'polite']);

echo html_writer::div('', '', ['id' => 'mhcat-results', 'style' => 'display:none']);

echo html_writer::end_div();

echo $OUTPUT->footer();
