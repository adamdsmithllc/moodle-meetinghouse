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
 * Student-facing page to request changes to identity/contact info.
 *
 * Six editable fields: firstname, lastname, native_name (Arabic name),
 * id_number (National ID), phone1, email. Changes don't take effect
 * until a PM approves them via info_change_review.php.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

require_login();
$syscontext = context_system::instance();
// Students hold the student role in their courses, not at site level, so the right is also looked for in any
// course they are enrolled in. The form, the save and the list of the student's own requests all sit behind this check.
$canrequest = has_capability('local/meetinghouse_transcript:requestinfochange', $syscontext);
if (!$canrequest) {
    foreach (enrol_get_users_courses($USER->id, true, 'id') as $enrolled) {
        if (has_capability('local/meetinghouse_transcript:requestinfochange', context_course::instance($enrolled->id))) {
            $canrequest = true;
            break;
        }
    }
}
if (!$canrequest) {
    throw new required_capability_exception($syscontext, 'local/meetinghouse_transcript:requestinfochange', 'nopermissions', '');
}

$PAGE->set_url('/local/meetinghouse_transcript/request_info_change.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('ic_page_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('ic_page_title', 'local_meetinghouse_transcript'));

$action = optional_param('action', '', PARAM_ALPHA);

// Current values for the user.
$user = $DB->get_record('user', ['id' => $USER->id], '*', MUST_EXIST);
$current = [
    'firstname' => $user->firstname ?? '',
    'lastname' => $user->lastname ?? '',
    'email' => $user->email ?? '',
    'phone1' => $user->phone1 ?? '',
    'native_name' => '',
    'id_number' => '',
];
foreach (['native_name', 'id_number'] as $key) {
    $val = $DB->get_field_sql(
        "SELECT d.data FROM {user_info_data} d
           JOIN {user_info_field} f ON f.id = d.fieldid
          WHERE d.userid = :uid AND f.shortname = :sn",
        ['uid' => $USER->id, 'sn' => $key]
    );
    $current[$key] = $val !== false ? $val : '';
}

// Pending requests for this user so we can show "pending" badges.
$pending = $DB->get_records(
    'local_meetinghouse_transcript_info_changes',
    ['userid' => $USER->id, 'status' => 'pending'],
    '',
    'id, field_key, new_value, timecreated'
);
$pendingmap = [];
foreach ($pending as $p) {
    $pendingmap[$p->field_key] = $p;
}

// Handle submit.
if ($action === 'submit' && confirm_sesskey()) {
    $reason = optional_param('reason', '', PARAM_TEXT);
    $fields = [
        'firstname' => PARAM_TEXT,
        'lastname' => PARAM_TEXT,
        'native_name' => PARAM_TEXT,
        'id_number' => PARAM_ALPHANUMEXT,
        'phone1' => PARAM_TEXT,
        'email' => PARAM_EMAIL,
    ];

    $submitted = 0;
    $skippedsame = 0;
    $skippedpending = 0;
    $errors = [];
    foreach ($fields as $key => $type) {
        $new = optional_param($key, '', $type);
        $new = trim($new);
        if ($new === '') {
            continue;
        }
        if ($new === $current[$key]) {
            $skippedsame++;
            continue;
        }
        // Reject if a pending request already exists for this field.
        if (isset($pendingmap[$key])) {
            $skippedpending++;
            continue;
        }
        // Email validation extra: require something that looks right.
        if ($key === 'email' && !validate_email($new)) {
            $errors[] = get_string('ic_err_email', 'local_meetinghouse_transcript');
            continue;
        }

        $rec = new stdClass();
        $rec->userid = $USER->id;
        $rec->field_key = $key;
        $rec->old_value = $current[$key];
        $rec->new_value = $new;
        $rec->reason = $reason;
        $rec->status = 'pending';
        $rec->timecreated = time();
        $rec->timemodified = time();
        $DB->insert_record('local_meetinghouse_transcript_info_changes', $rec);
        $submitted++;
    }

    if (!empty($errors)) {
        foreach ($errors as $err) {
            \core\notification::error($err);
        }
    }
    if ($submitted > 0) {
        // Notify reviewers.
        local_meetinghouse_transcript_notify_info_change_reviewers($USER, $submitted);
        \core\notification::success(
            get_string('ic_submitted', 'local_meetinghouse_transcript', $submitted)
        );
    } else if ($skippedsame > 0 && empty($errors)) {
        \core\notification::info(
            get_string('ic_no_changes', 'local_meetinghouse_transcript')
        );
    } else if ($skippedpending > 0) {
        \core\notification::info(
            get_string('ic_already_pending', 'local_meetinghouse_transcript')
        );
    }
    redirect(new moodle_url('/local/meetinghouse_transcript/request_info_change.php'));
}

/**
 * Notify the reviewers of the student's own school that a new request
 * has come in; site admins with the capability always qualify.
 * Lightweight email_to_user per reviewer.
 *
 * @param stdClass $student Student who made the request
 * @param int $count Number of changes requested
 * @return void
 */
function local_meetinghouse_transcript_notify_info_change_reviewers(
    \stdClass $student,
    int $count
): void {
    $syscontext = \context_system::instance();
    // The email_to_user() function reads the username, the mail format and every name field.
    $namefields = \core_user\fields::for_name()->get_sql('u')->selects;
    $reviewers = get_users_by_capability(
        $syscontext,
        'local/meetinghouse_transcript:reviewinfochange',
        'u.id, u.username, u.email, u.mailformat, u.auth, u.deleted, u.suspended' . $namefields
    );
    if (empty($reviewers)) {
        return;
    }
    $subject = get_string('ic_email_subject', 'local_meetinghouse_transcript');
    $body = get_string('ic_email_body', 'local_meetinghouse_transcript', [
        'student' => fullname($student),
        'count' => $count,
        'url' => (new \moodle_url('/local/meetinghouse_transcript/info_change_review.php'))->out(false),
    ]);
    $from = \core_user::get_noreply_user();
    foreach ($reviewers as $r) {
        if (empty($r->email) || !empty($r->deleted) || !empty($r->suspended)) {
            continue;
        }
        if (!\local_meetinghouse_transcript\tenant_context::for_user((int) $r->id)->can_see_user((int) $student->id)) {
            continue;
        }
        try {
            email_to_user($r, $from, $subject, $body, $body);
        } catch (\Throwable $e) {
            // The request is already saved, and one failed delivery must not stop the other reviewers' emails.
            continue;
        }
    }
}

// Render.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('ic_page_title', 'local_meetinghouse_transcript'));

echo html_writer::tag(
    'p',
    get_string('ic_intro', 'local_meetinghouse_transcript'),
    ['class' => 'text-muted']
);

// History: last 10 submissions.
$history = $DB->get_records(
    'local_meetinghouse_transcript_info_changes',
    ['userid' => $USER->id],
    'timecreated DESC',
    '*',
    0,
    10
);
if (!empty($history)) {
    echo html_writer::start_div('card mb-4');
    echo html_writer::start_div('card-body');
    echo html_writer::tag(
        'h6',
        get_string('ic_history', 'local_meetinghouse_transcript'),
        ['class' => 'card-title']
    );
    $htable = new html_table();
    $htable->attributes['class'] = 'table table-sm mb-0';
    $htable->head = [
        get_string('ic_field', 'local_meetinghouse_transcript'),
        get_string('ic_requested_change', 'local_meetinghouse_transcript'),
        get_string('ic_status', 'local_meetinghouse_transcript'),
        get_string('ic_submitted_on', 'local_meetinghouse_transcript'),
    ];
    foreach ($history as $h) {
        $badge = match ($h->status) {
            'pending' => 'text-bg-warning',
            'approved' => 'text-bg-success',
            'denied' => 'text-bg-danger',
            default => 'text-bg-secondary',
        };
        $htable->data[] = [
            get_string('ic_field_' . $h->field_key, 'local_meetinghouse_transcript'),
            '<small class="text-muted">' . s($h->old_value ?? '-') . '</small> &rarr; '
                . s($h->new_value),
            html_writer::tag(
                'span',
                get_string('ic_status_' . $h->status, 'local_meetinghouse_transcript'),
                ['class' => 'badge ' . $badge]
            ),
            userdate($h->timecreated, get_string('strftimedatefullshort', 'langconfig')),
        ];
    }
    echo html_writer::table($htable);
    echo html_writer::end_div() . html_writer::end_div();
}

// Form.
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'card p-3',
]);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'action', 'value' => 'submit',
]);
echo html_writer::empty_tag('input', [
    'type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey(),
]);

$renderfield = function (string $key, string $type = 'text')
 use ($current, $pendingmap) {
    $out = html_writer::start_div('mb-3');
    $out .= html_writer::tag(
        'label',
        get_string('ic_field_' . $key, 'local_meetinghouse_transcript'),
        ['for' => 'field-' . $key, 'class' => 'form-label']
    );

    if (isset($pendingmap[$key])) {
        $out .= ' ' . html_writer::tag(
            'span',
            get_string('ic_pending_badge', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-warning']
        );
    }

    $out .= html_writer::tag(
        'div',
        get_string(
            'ic_current_value',
            'local_meetinghouse_transcript',
            s($current[$key] ?: '-')
        ),
        ['class' => 'small text-muted mb-1']
    );

    $attrs = [
        'type' => $type,
        'name' => $key,
        'id' => 'field-' . $key,
        'class' => 'form-control',
        'placeholder' => get_string('ic_new_placeholder', 'local_meetinghouse_transcript'),
    ];
    if (isset($pendingmap[$key])) {
        $attrs['disabled'] = 'disabled';
        $attrs['value'] = $pendingmap[$key]->new_value;
    }
    $out .= html_writer::empty_tag('input', $attrs);
    $out .= html_writer::end_div();
    return $out;
};

echo '<div class="row g-3"><div class="col-md-6">';
echo $renderfield('firstname');
echo $renderfield('lastname');
echo $renderfield('native_name');
echo '</div><div class="col-md-6">';
echo $renderfield('id_number');
echo $renderfield('phone1', 'tel');
echo $renderfield('email', 'email');
echo '</div></div>';

echo html_writer::start_div('mb-3');
echo html_writer::tag(
    'label',
    get_string('ic_reason', 'local_meetinghouse_transcript'),
    ['for' => 'reason', 'class' => 'form-label']
);
echo html_writer::tag(
    'textarea',
    '',
    ['name' => 'reason', 'id' => 'reason', 'rows' => 3,
     'class' => 'form-control',
    'placeholder' => get_string(
        'ic_reason_placeholder',
        'local_meetinghouse_transcript'
    )]
);
echo html_writer::end_div();

echo html_writer::tag(
    'button',
    get_string('ic_submit', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_tag('form');

echo $OUTPUT->footer();
