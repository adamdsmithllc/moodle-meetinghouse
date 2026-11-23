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
 * Early warnings: students flagged at risk in a cohort.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;
require_login();

$cohortid = required_param('cohortid', PARAM_INT);
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $context);

// Another school's cohort behaves like one that does not exist.
if (!school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/warnings.php', ['cohortid' => $cohortid]));
$PAGE->set_title(get_string('early_warnings', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('early_warnings', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('report');

$cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('early_warnings_for', 'local_meetinghouse_transcript', s($cohort->name)));

$warnings = \local_meetinghouse_transcript\early_warning::get_cohort_warnings($cohortid);

if (empty($warnings)) {
    echo $OUTPUT->notification(get_string('no_warnings', 'local_meetinghouse_transcript'), 'success');
} else {
    // Summary counts.
    $high = 0;
    $medium = 0;
    foreach ($warnings as $w) {
        foreach ($w->warnings as $ww) {
            if ($ww->severity === 'high') {
                $high++;
            }
            if ($ww->severity === 'medium') {
                $medium++;
            }
        }
    }

    echo html_writer::start_div('d-flex gap-3 mb-4');
    echo html_writer::div(
        html_writer::tag('span', count($warnings), ['class' => 'h3 text-danger']) .
        html_writer::tag('span', ' ' . get_string('students_flagged', 'local_meetinghouse_transcript'), ['class' => 'text-muted']),
        'p-2'
    );
    echo html_writer::div(
        html_writer::tag('span', $high, ['class' => 'h3 text-danger']) .
        html_writer::tag('span', ' ' . get_string('high_severity', 'local_meetinghouse_transcript'), ['class' => 'text-muted']),
        'p-2'
    );
    echo html_writer::div(
        html_writer::tag('span', $medium, ['class' => 'h3 text-warning']) .
        html_writer::tag('span', ' ' . get_string('medium_severity', 'local_meetinghouse_transcript'), ['class' => 'text-muted']),
        'p-2'
    );
    echo html_writer::end_div();

    // Warning cards per student.
    foreach ($warnings as $w) {
        $student = $w->student;
        if (!$student) {
            continue;
        }

        $borderclass = $w->severity >= 6 ? 'border-danger' : ($w->severity >= 3 ? 'border-warning' : 'border-secondary');

        echo html_writer::start_div("card mb-3 {$borderclass}");
        echo html_writer::start_div('card-body');

        // Student header.
        echo html_writer::start_div('d-flex justify-content-between align-items-start mb-2');
        echo html_writer::start_div('');
        echo html_writer::tag('h6', s($student->name_en), ['class' => 'mb-0']);
        if (!empty($student->native_name)) {
            echo html_writer::tag('small', s($student->native_name), ['class' => 'text-muted', 'dir' => 'auto']);
        }
        echo html_writer::end_div();

        echo html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/view.php', ['users' => $student->userid]),
            get_string('view_transcript', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-sm btn-outline-primary']
        );
        echo html_writer::end_div();

        // Warning list.
        foreach ($w->warnings as $warning) {
            $icon = $warning->severity === 'high' ? '&#9888;' : '&#9679;';
            $colorclass = $warning->severity === 'high' ? 'text-danger' : 'text-warning';
            $typebadge = html_writer::tag(
                'span',
                get_string('warning_type_' . $warning->type, 'local_meetinghouse_transcript'),
                ['class' => 'badge text-bg-secondary me-2']
            );

            echo html_writer::div(
                html_writer::tag('span', $icon, ['class' => $colorclass . ' me-1']) .
                $typebadge .
                html_writer::tag('span', $warning->message),
                'mb-1 small'
            );
        }

        echo html_writer::end_div();
        echo html_writer::end_div();
    }
}

echo html_writer::tag('a', get_string('back_to_dashboard', 'local_meetinghouse_transcript'), [
    'href' => new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $cohortid]),
    'class' => 'btn btn-secondary mt-3',
]);

echo $OUTPUT->footer();
