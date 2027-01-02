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
 * Transcript plugin home page, or a student's own transcripts and certificates.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();

// A student holds view-own, not generate: the same link brings them to their own documents.
if (!has_capability('local/meetinghouse_transcript:generate', $context)) {
    require_capability('local/meetinghouse_transcript:viewown', $context);

    $PAGE->set_context($context);
    $PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/index.php'));
    $PAGE->set_title(get_string('my_documents', 'local_meetinghouse_transcript'));
    $PAGE->set_heading(get_string('my_documents', 'local_meetinghouse_transcript'));
    $PAGE->set_pagelayout('standard');

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('my_documents', 'local_meetinghouse_transcript'));

    $fs = get_file_storage();
    $rows = [];
    foreach (['generated' => 'transcript', 'certificates' => 'certificate'] as $area => $kind) {
        $files = $fs->get_area_files(
            $context->id,
            'local_meetinghouse_transcript',
            $area,
            $USER->id,
            'timecreated DESC',
            false
        );
        foreach ($files as $file) {
            $url = moodle_url::make_pluginfile_url(
                $context->id,
                'local_meetinghouse_transcript',
                $area,
                $USER->id,
                $file->get_filepath(),
                $file->get_filename(),
                false
            );
            $rows[] = [
                get_string($kind, 'local_meetinghouse_transcript'),
                html_writer::link($url, s($file->get_filename())),
                userdate($file->get_timecreated(), get_string('strftimedatetime', 'langconfig')),
            ];
        }
    }
    if ($rows) {
        $table = new html_table();
        $table->head = [get_string('format', 'local_meetinghouse_transcript'), get_string('file'),
            get_string('date', 'local_meetinghouse_transcript')];
        $table->attributes['class'] = 'table table-striped';
        $table->data = $rows;
        echo html_writer::table($table);
    } else {
        echo $OUTPUT->notification(
            get_string('my_documents_none', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
    }
    echo $OUTPUT->footer();
    exit;
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/index.php'));
$PAGE->set_title(get_string('pluginname', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('pluginname', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

echo $OUTPUT->header();

// Tenant context for scoping.
$tc = \local_meetinghouse_transcript\tenant_context::current();

// Action buttons.
echo html_writer::start_div('d-flex flex-wrap gap-2 mb-4');
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/generate.php'),
    get_string('generate_transcript', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-primary']
);
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/documents.php'),
    get_string('docs_title', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-outline-primary']
);
if (has_capability('local/meetinghouse_transcript:manage', $context) || $tc->is_tenant_admin()) {
    // Check if first-time setup is needed (super admin only).
    if ($tc->is_super_admin() && !get_config('local_meetinghouse_transcript', 'setup_complete')) {
        echo html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/wizard_setup.php'),
            get_string('setup_wizard_title', 'local_meetinghouse_transcript'),
            ['class' => 'btn btn-warning']
        );
    }

    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/wizard_intake.php'),
        get_string('intake_wizard', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-primary']
    );

    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/groups.php'),
        get_string('group_management', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-secondary']
    );

    // Placement review dropdown. The review page needs site configuration
    // rights, so the menu goes only to those who can open it.
    $cohorts = $tc->get_visible_cohorts();
    if (!empty($cohorts) && has_capability('moodle/site:config', $context)) {
        echo html_writer::start_div('dropdown d-inline-block');
        echo html_writer::tag('button', get_string('placement_review', 'local_meetinghouse_transcript'), [
            'class' => 'btn btn-outline-success dropdown-toggle',
            'type' => 'button',
            'data-bs-toggle' => 'dropdown',
        ]);
        echo html_writer::start_tag('ul', ['class' => 'dropdown-menu']);
        foreach ($cohorts as $c) {
            echo html_writer::start_tag('li');
            echo html_writer::link(
                new moodle_url('/local/meetinghouse_transcript/placement_review.php', ['cohortid' => $c->id]),
                format_string($c->name),
                ['class' => 'dropdown-item']
            );
            echo html_writer::end_tag('li');
        }
        echo html_writer::end_tag('ul');
        echo html_writer::end_div();
    }

    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/transcript_course.php'),
        get_string('tcourse_title', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-primary']
    );

    // Dashboard dropdown  -  scoped to visible cohorts.
    $cohorts = $tc->get_visible_cohorts();
    if (!empty($cohorts)) {
        echo html_writer::start_div('dropdown d-inline-block');
        echo html_writer::tag('button', get_string('dashboard', 'local_meetinghouse_transcript'), [
            'class' => 'btn btn-outline-info dropdown-toggle',
            'type' => 'button',
            'data-bs-toggle' => 'dropdown',
        ]);
        echo html_writer::start_tag('ul', ['class' => 'dropdown-menu']);
        foreach ($cohorts as $c) {
            echo html_writer::start_tag('li');
            echo html_writer::link(
                new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $c->id]),
                format_string($c->name),
                ['class' => 'dropdown-item']
            );
            echo html_writer::end_tag('li');
        }
        echo html_writer::end_tag('ul');
        echo html_writer::end_div();

        // Closeout dropdown.
        echo html_writer::start_div('dropdown d-inline-block');
        echo html_writer::tag('button', get_string('closeout_wizard', 'local_meetinghouse_transcript'), [
            'class' => 'btn btn-outline-danger dropdown-toggle',
            'type' => 'button',
            'data-bs-toggle' => 'dropdown',
        ]);
        echo html_writer::start_tag('ul', ['class' => 'dropdown-menu']);
        foreach ($cohorts as $c) {
            echo html_writer::start_tag('li');
            echo html_writer::link(
                new moodle_url('/local/meetinghouse_transcript/wizard_closeout.php', ['cohortid' => $c->id]),
                format_string($c->name),
                ['class' => 'dropdown-item']
            );
            echo html_writer::end_tag('li');
        }
        echo html_writer::end_tag('ul');
        echo html_writer::end_div();
    }
}
echo html_writer::link(
    new moodle_url('/local/meetinghouse_transcript/verify.php'),
    get_string('verify_transcript', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-outline-secondary']
);
if ($tc->is_super_admin()) {
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/analytics.php'),
        get_string('institutional_analytics', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-info']
    );
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/tenants.php'),
        get_string('manage_tenants', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-dark']
    );
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/roles_setup.php'),
        get_string('roles_setup', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-dark']
    );
}
echo html_writer::end_div();

// Recent transcript issues  -  scoped to visible students.
global $DB;
[$reachsql, $params] = \local_meetinghouse_transcript\issued_documents::reach_sql('i');
$issues = $DB->get_records_sql(
    "SELECT i.* FROM {local_meetinghouse_transcript_issues} i WHERE {$reachsql} ORDER BY i.timecreated DESC",
    $params,
    0,
    50
);

if ($issues) {
    echo $OUTPUT->heading(get_string('recent_transcripts', 'local_meetinghouse_transcript'), 4);

    $table = new html_table();
    $table->head = [
        get_string('student_name', 'local_meetinghouse_transcript'),
        get_string('format', 'local_meetinghouse_transcript'),
        get_string('verification_code', 'local_meetinghouse_transcript'),
        get_string('date', 'local_meetinghouse_transcript'),
    ];
    $table->attributes['class'] = 'table table-striped';

    foreach ($issues as $issue) {
        // Look up from Moodle user table.
        $user = $DB->get_record('user', ['id' => $issue->userid, 'deleted' => 0]);
        $name = $user ? html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/documents.php', ['userid' => $user->id]),
            s(fullname($user))
        ) : get_string('unknown', 'local_meetinghouse_transcript');

        $verifylink = html_writer::link(
            new moodle_url('/local/meetinghouse_transcript/verify.php', ['code' => $issue->verifycode]),
            s($issue->verifycode),
            ['class' => 'font-monospace small']
        );

        $table->data[] = [
            $name,
            s(strtoupper($issue->format)),
            $verifylink,
            userdate($issue->timecreated, get_string('strftimedatetime', 'langconfig')),
        ];
    }

    echo html_writer::table($table);
} else {
    echo $OUTPUT->notification(
        get_string('no_transcripts_yet', 'local_meetinghouse_transcript'),
        \core\output\notification::NOTIFY_INFO
    );
}

echo $OUTPUT->footer();
