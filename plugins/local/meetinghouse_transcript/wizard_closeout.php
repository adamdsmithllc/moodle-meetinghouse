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
 * End of program wizard.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;
require_login();

$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$step = optional_param('step', 1, PARAM_INT);
$cohortid = required_param('cohortid', PARAM_INT);

// Every step, and both generating POSTs, key on this id, so another
// school's cohort is refused before anything runs.
if (!school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url(
    '/local/meetinghouse_transcript/wizard_closeout.php',
    ['step' => $step, 'cohortid' => $cohortid]
));
$PAGE->set_title(get_string('closeout_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('closeout_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);
$totalsteps = 4;

// Handle submissions.
if (data_submitted() && confirm_sesskey()) {
    switch ($step) {
        case 1: // Audit  -  just advance.
            redirect(new moodle_url(
                '/local/meetinghouse_transcript/wizard_closeout.php',
                ['step' => 2, 'cohortid' => $cohortid]
            ));
            break;

        case 2: // Generate transcripts.
            $members = $DB->get_fieldset_select(
                'cohort_members',
                'userid',
                'cohortid = ?',
                [$cohortid]
            );
            $members = array_diff($members, array_keys(
                \local_meetinghouse_transcript\student_status::dismissed($members, $cohortid)
                + \local_meetinghouse_transcript\student_status::suspended($members)
            ));
            $fields = \local_meetinghouse_transcript\field_manager::get_default_fields();
            $generated = 0;

            foreach ($members as $userid) {
                $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid);
                if (empty($data['student'])) {
                    continue;
                }

                $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();

                // Store in file area.
                $pdf = new \local_meetinghouse_transcript\transcript_pdf($data, $fields, $verifycode);
                $content = $pdf->render();

                $fs = get_file_storage();
                $filename = clean_filename($data['student']->name_en . '_transcript.pdf');
                $filerecord = [
                    'contextid' => $context->id, 'component' => 'local_meetinghouse_transcript',
                    'filearea' => 'generated', 'itemid' => $userid,
                    'filepath' => '/', 'filename' => $filename,
                ];
                $existing = $fs->get_file(
                    $context->id,
                    'local_meetinghouse_transcript',
                    'generated',
                    $userid,
                    '/',
                    $filename
                );
                if ($existing) {
                    $existing->delete();
                }
                $fs->create_file_from_string($filerecord, $content);

                $DB->insert_record('local_meetinghouse_transcript_issues', (object) ([
                    'studentid' => $userid, 'userid' => $userid, 'groupid' => null,
                    'verifycode' => $verifycode, 'format' => 'pdf',
                    'fieldsjson' => json_encode($fields), 'generatedby' => $USER->id,
                    'timecreated' => time(),
                ] + \local_meetinghouse_transcript\transcript_pdf::issue_details((int) $userid, 'pdf', $fields)));
                $generated++;
            }

            redirect(
                new moodle_url(
                    '/local/meetinghouse_transcript/wizard_closeout.php',
                    ['step' => 3, 'cohortid' => $cohortid]
                ),
                get_string('transcripts_generated', 'local_meetinghouse_transcript', $generated)
            );
            break;

        case 3: // Generate certificates.
            $members = $DB->get_fieldset_select(
                'cohort_members',
                'userid',
                'cohortid = ?',
                [$cohortid]
            );
            $members = array_diff($members, array_keys(
                \local_meetinghouse_transcript\student_status::dismissed($members, $cohortid)
                + \local_meetinghouse_transcript\student_status::suspended($members)
            ));
            $generated = 0;

            foreach ($members as $userid) {
                $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid);
                if (empty($data['student'])) {
                    continue;
                }

                $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();

                $pdf = new \local_meetinghouse_transcript\certificate_pdf($data, $verifycode);
                $content = $pdf->render();

                $fs = get_file_storage();
                $filename = clean_filename($data['student']->name_en . '_certificate.pdf');
                $filerecord = [
                    'contextid' => $context->id, 'component' => 'local_meetinghouse_transcript',
                    'filearea' => 'certificates', 'itemid' => $userid,
                    'filepath' => '/', 'filename' => $filename,
                ];
                $existing = $fs->get_file(
                    $context->id,
                    'local_meetinghouse_transcript',
                    'certificates',
                    $userid,
                    '/',
                    $filename
                );
                if ($existing) {
                    $existing->delete();
                }
                $fs->create_file_from_string($filerecord, $content);

                $DB->insert_record('local_meetinghouse_transcript_issues', (object) ([
                    'studentid' => $userid, 'userid' => $userid, 'groupid' => null,
                    'verifycode' => $verifycode, 'format' => 'certificate',
                    'fieldsjson' => '[]', 'generatedby' => $USER->id,
                    'timecreated' => time(),
                ] + \local_meetinghouse_transcript\transcript_pdf::issue_details((int) $userid, 'certificate', [])));
                $generated++;
            }

            redirect(
                new moodle_url(
                    '/local/meetinghouse_transcript/wizard_closeout.php',
                    ['step' => 4, 'cohortid' => $cohortid]
                ),
                get_string('certificates_generated', 'local_meetinghouse_transcript', $generated)
            );
            break;

        case 4: // Done  -  go to dashboard.
            redirect(
                new moodle_url(
                    '/local/meetinghouse_transcript/dashboard.php',
                    ['cohortid' => $cohortid]
                ),
                get_string('closeout_complete', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
            break;
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('closeout_wizard_for', 'local_meetinghouse_transcript', s($cohort->name)));

// Progress bar.
$steplabels = [
    1 => get_string('step_audit', 'local_meetinghouse_transcript'),
    2 => get_string('step_transcripts', 'local_meetinghouse_transcript'),
    3 => get_string('step_certificates', 'local_meetinghouse_transcript'),
    4 => get_string('step_summary', 'local_meetinghouse_transcript'),
];

echo html_writer::start_div('d-flex gap-1 mb-4');
foreach ($steplabels as $num => $label) {
    $active = ($num === $step) ? 'btn-primary' : ($num < $step ? 'btn-success' : 'btn-outline-secondary');
    echo html_writer::tag('span', "{$num}. {$label}", [
        'class' => "btn btn-sm {$active} disabled flex-fill text-center",
    ]);
}
echo html_writer::end_div();

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => (new moodle_url(
        '/local/meetinghouse_transcript/wizard_closeout.php',
        ['step' => $step, 'cohortid' => $cohortid]
    ))->out(false),
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

switch ($step) {
    case 1: // Attendance audit.
        echo $OUTPUT->heading(get_string('step_audit', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_audit_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        // The cohort's own registers: a class register whose group holds a member,
        // or a whole-course register that names no other cohort. On a course two
        // schools share, the other school's class is not this cohort's to audit.
        $registerids = \local_meetinghouse_transcript\cohort_analytics::cohort_register_ids($cohortid);
        sort($registerids);

        $totaloverdue = 0;
        foreach ($registerids as $registerid) {
            $inst = $DB->get_record('mhattendance', ['id' => $registerid]);
            if (!$inst) {
                continue;
            }
            $overdue = \mod_mhattendance\api::get_overdue_per_class($inst->id);
            $count = count($overdue);
            $totaloverdue += $count;

            $icon = $count === 0 ? '&#10003;' : '&#9888;';
            $cls = $count === 0 ? 'text-success' : 'text-danger';

            echo html_writer::div(
                "<span class=\"{$cls} h5\">{$icon}</span> " .
                format_string($inst->name) . ": " .
                ($count === 0
                    ? get_string('all_attendance_complete', 'local_meetinghouse_transcript')
                    : get_string('overdue_sessions', 'local_meetinghouse_transcript', $count)),
                'mb-2'
            );

            if ($count > 0) {
                $cm = get_coursemodule_from_instance('mhattendance', $inst->id);
                if ($cm) {
                    echo html_writer::link(
                        new moodle_url('/mod/mhattendance/audit.php', ['id' => $cm->id]),
                        get_string('fix_overdue', 'local_meetinghouse_transcript'),
                        ['class' => 'btn btn-sm btn-outline-danger mb-3', 'target' => '_blank']
                    );
                }
            }
        }

        if ($totaloverdue === 0) {
            echo $OUTPUT->notification(get_string('audit_all_clear', 'local_meetinghouse_transcript'), 'success');
        } else {
            echo $OUTPUT->notification(
                get_string('audit_has_overdue', 'local_meetinghouse_transcript', $totaloverdue),
                'warning'
            );
        }
        break;

    case 2: // Generate transcripts.
        echo $OUTPUT->heading(get_string('step_transcripts', 'local_meetinghouse_transcript'), 3);

        $membercount = $DB->count_records('cohort_members', ['cohortid' => $cohortid]);
        $existingcount = $DB->count_records_sql(
            "SELECT COUNT(DISTINCT ti.userid)
               FROM {local_meetinghouse_transcript_issues} ti
               JOIN {cohort_members} cm ON cm.userid = ti.userid
              WHERE cm.cohortid = :cid AND ti.format = 'pdf'",
            ['cid' => $cohortid]
        );

        echo html_writer::tag('p', get_string('transcripts_to_generate', 'local_meetinghouse_transcript', [
            'total' => $membercount,
            'existing' => $existingcount,
        ]), ['class' => 'text-muted']);

        echo $OUTPUT->notification(
            get_string('transcripts_will_generate', 'local_meetinghouse_transcript', $membercount),
            'info'
        );
        break;

    case 3: // Generate certificates.
        echo $OUTPUT->heading(get_string('step_certificates', 'local_meetinghouse_transcript'), 3);

        $membercount = $DB->count_records('cohort_members', ['cohortid' => $cohortid]);

        echo html_writer::tag('p', get_string(
            'certificates_to_generate',
            'local_meetinghouse_transcript',
            $membercount
        ), ['class' => 'text-muted']);

        echo $OUTPUT->notification(
            get_string('certificates_will_generate', 'local_meetinghouse_transcript', $membercount),
            'info'
        );
        break;

    case 4: // Summary.
        echo $OUTPUT->heading(get_string('step_summary', 'local_meetinghouse_transcript'), 3);

        $summary = \local_meetinghouse_transcript\cohort_analytics::get_portal_data($cohortid);
        $s = $summary->summary;

        echo html_writer::start_div('row g-3 mb-4', ['style' => 'max-width:600px']);
        $items = [
            [get_string('total_enrolled', 'local_meetinghouse_transcript'), $s->total],
            [get_string('avg_attendance_label', 'local_meetinghouse_transcript'), ($s->avg_attendance ?? '-') . '%'],
            [get_string('avg_grade_label', 'local_meetinghouse_transcript'), ($s->avg_grade ?? '-') . '%'],
            [get_string('avg_behavior_label', 'local_meetinghouse_transcript'), ($s->avg_behavior ?? '-') . '%'],
        ];
        foreach ($items as [$label, $value]) {
            echo html_writer::start_div('col-6');
            echo html_writer::start_div('card');
            echo html_writer::start_div('card-body p-3 text-center');
            echo html_writer::tag('div', $value, ['class' => 'h3 mb-0']);
            echo html_writer::tag('div', $label, ['class' => 'text-muted small']);
            echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
        }
        echo html_writer::end_div();

        echo $OUTPUT->notification(get_string('closeout_ready', 'local_meetinghouse_transcript'), 'success');
        break;
}

// Navigation.
echo html_writer::start_div('d-flex justify-content-between mt-4');
if ($step > 1) {
    echo html_writer::link(
        new moodle_url(
            '/local/meetinghouse_transcript/wizard_closeout.php',
            ['step' => $step - 1, 'cohortid' => $cohortid]
        ),
        '&laquo; ' . get_string('back', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-secondary']
    );
} else {
    echo html_writer::tag('span', '');
}

$labels = [
    1 => get_string('continue_to_transcripts', 'local_meetinghouse_transcript'),
    2 => get_string('generate_all_transcripts', 'local_meetinghouse_transcript'),
    3 => get_string('generate_all_certificates', 'local_meetinghouse_transcript'),
    4 => get_string('go_to_dashboard', 'local_meetinghouse_transcript'),
];
echo html_writer::tag('button', $labels[$step] . ' &raquo;', [
    'type' => 'submit', 'class' => 'btn btn-primary',
]);
echo html_writer::end_div();

echo html_writer::end_tag('form');
echo $OUTPUT->footer();
