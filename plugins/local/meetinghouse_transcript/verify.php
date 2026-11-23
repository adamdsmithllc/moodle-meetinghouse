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
 * Verify transcript: look up an issued document by its verification code.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_transcript:viewall', context_system::instance());

$code = optional_param('code', '', PARAM_ALPHANUMEXT);

$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/verify.php', ['code' => $code]));
$PAGE->set_title(get_string('verify_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('verify_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('verify_transcript', 'local_meetinghouse_transcript'));

if (empty($code)) {
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'action' => new moodle_url('/local/meetinghouse_transcript/verify.php'),
        'class' => 'mb-4',
    ]);
    echo html_writer::start_div('d-flex gap-2 align-items-end');
    echo html_writer::start_div('flex-grow-1');
    echo html_writer::tag('label', get_string('enter_code', 'local_meetinghouse_transcript'), [
        'for' => 'code', 'class' => 'form-label',
    ]);
    echo html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'code', 'id' => 'code',
        'class' => 'form-control', 'placeholder' => 'e.g. A1B2C3D4E5F6', 'maxlength' => 40,
    ]);
    echo html_writer::end_div();
    echo html_writer::tag('button', get_string('verify', 'local_meetinghouse_transcript'), [
        'type' => 'submit', 'class' => 'btn btn-primary',
    ]);
    echo html_writer::end_div();
    echo html_writer::end_tag('form');
} else {
    global $DB;

    // Rate limiting: max 10 lookups per IP per 15 minutes.
    $ip = getremoteaddr();
    $window = time() - (15 * 60);
    $cachekey = 'verify_attempts_' . md5($ip);
    $cache = cache::make('local_meetinghouse_transcript', 'verify_ratelimit');
    $attempts = $cache->get($cachekey);
    if ($attempts === false) {
        $attempts = ['count' => 0, 'first' => time()];
    }
    // Reset window if expired.
    if ($attempts['first'] < $window) {
        $attempts = ['count' => 0, 'first' => time()];
    }
    $attempts['count']++;
    $cache->set($cachekey, $attempts);

    if ($attempts['count'] > 10) {
        echo $OUTPUT->notification(
            get_string('verify_too_many_attempts', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_ERROR
        );
    } else {
        $issue = $DB->get_record('local_meetinghouse_transcript_issues', ['verifycode' => $code]);

        if ($issue) {
            $student = $DB->get_record('user', ['id' => $issue->userid, 'deleted' => 0]);

            echo $OUTPUT->notification(
                get_string('verify_valid', 'local_meetinghouse_transcript'),
                \core\output\notification::NOTIFY_SUCCESS
            );

            // The name the document carries, when an approved name change came after the issue.
            $nameatissue = $student ? local_meetinghouse_transcript_name_at_issue($student, (int) $issue->timecreated) : null;
            if ($nameatissue !== null) {
                echo $OUTPUT->notification(
                    get_string('verify_name_changed', 'local_meetinghouse_transcript', s($nameatissue)),
                    \core\output\notification::NOTIFY_WARNING
                );
            }

            $table = new html_table();
            $table->attributes['class'] = 'table table-striped w-auto';
            $table->data = [
                [get_string('student_name', 'local_meetinghouse_transcript'),
                    $student ? s(fullname($student)) : get_string('unknown', 'local_meetinghouse_transcript')],
                [get_string('verification_code', 'local_meetinghouse_transcript'), s($issue->verifycode)],
                [get_string('format', 'local_meetinghouse_transcript'), strtoupper(s($issue->format))],
                [get_string('generated_on', 'local_meetinghouse_transcript'),
                    userdate($issue->timecreated, get_string('strftimedate', 'langconfig'))],
            ];
            echo html_writer::table($table);
        } else {
            echo $OUTPUT->notification(
                get_string('verify_invalid', 'local_meetinghouse_transcript'),
                \core\output\notification::NOTIFY_ERROR
            );
        }
    }

    echo html_writer::tag('a', get_string('verify_another', 'local_meetinghouse_transcript'), [
        'href' => new moodle_url('/local/meetinghouse_transcript/verify.php'),
        'class' => 'btn btn-secondary mt-3',
    ]);
}

echo $OUTPUT->footer();

/**
 * The name on the document: today's record with every name change approved after the issue
 * undone, newest first. Null when the name has not changed since.
 *
 * @param stdClass $student
 * @param int $issuedat
 * @return string|null
 */
function local_meetinghouse_transcript_name_at_issue(stdClass $student, int $issuedat): ?string {
    global $DB;

    $changes = $DB->get_records_select(
        'local_meetinghouse_transcript_info_changes',
        "userid = :uid AND status = 'approved' AND field_key IN ('firstname', 'lastname') AND reviewedat > :t",
        ['uid' => $student->id, 't' => $issuedat],
        'reviewedat DESC, id DESC'
    );
    if (!$changes) {
        return null;
    }
    $then = clone $student;
    foreach ($changes as $change) {
        $then->{$change->field_key} = (string) $change->old_value;
    }
    $name = fullname($then);
    return $name === fullname($student) ? null : $name;
}
