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
 * Cohort setup wizard.
 *
 * Creates a transcript hub course for a cohort with:
 *   - Course named "Cohort-XX Transcript"
 *   - All cohort members enrolled
 *   - Class Attendance activity added and configured
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/lib/enrollib.php');
require_once($CFG->dirroot . '/cohort/lib.php');

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/setup.php'));
$PAGE->set_title(get_string('setup_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('setup_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// Build the form.
$mform = new \local_meetinghouse_transcript\form\setup_form();

if ($mform->is_cancelled()) {
    redirect(new moodle_url('/local/meetinghouse_transcript/index.php'));
}

if ($data = $mform->get_data()) {
    if (!\local_meetinghouse_transcript\school_scope::can_see_cohort((int) $data->cohortid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
    }
    $result = \local_meetinghouse_transcript\setup_helper::create_cohort_hub($data);

    if ($result->success) {
        redirect(
            new moodle_url('/course/view.php', ['id' => $result->courseid]),
            get_string('setup_success', 'local_meetinghouse_transcript', [
                'coursename' => $result->coursename,
                'enrolled' => $result->enrolled,
            ]),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        redirect(
            new moodle_url('/local/meetinghouse_transcript/setup.php'),
            $result->error,
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('setup_wizard', 'local_meetinghouse_transcript'));
echo html_writer::tag(
    'p',
    get_string('setup_wizard_desc', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted mb-3']
);
if (\local_meetinghouse_transcript\school_scope::is_empty()) {
    echo $OUTPUT->notification(\local_meetinghouse_transcript\school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}
$mform->display();
echo $OUTPUT->footer();
