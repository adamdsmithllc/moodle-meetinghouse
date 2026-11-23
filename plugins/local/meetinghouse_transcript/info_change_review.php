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
 * Info change review.
 *
 * PM/admin approves or denies student-submitted
 * changes to identity/contact fields. Approval applies the change
 * immediately to the user record (or to the custom profile field).
 * A reviewer sees and acts on their own school's students only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:reviewinfochange', $syscontext);

$PAGE->set_url('/local/meetinghouse_transcript/info_change_review.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('ic_review_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('ic_review_title', 'local_meetinghouse_transcript'));

$statusfilter = optional_param('status', 'pending', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

// Handle approve/deny.
if (in_array($action, ['approve', 'deny']) && confirm_sesskey()) {
    $requestid = required_param('requestid', PARAM_INT);
    $reviewnote = trim(optional_param('reviewnote', '', PARAM_TEXT));

    $req = $DB->get_record(
        'local_meetinghouse_transcript_info_changes',
        ['id' => $requestid],
        '*',
        MUST_EXIST
    );
    if (!\local_meetinghouse_transcript\school_scope::can_see_user((int) $req->userid)) {
        throw new dml_missing_record_exception('local_meetinghouse_transcript_info_changes', '', ['id' => $requestid]);
    }

    if ($req->status !== 'pending') {
        \core\notification::warning(
            get_string('ic_err_not_pending', 'local_meetinghouse_transcript')
        );
        redirect(new moodle_url($PAGE->url, ['status' => $statusfilter]));
    }

    // What applying the change did besides the change itself; the reviewer's
    // own note is kept apart so it reaches the record and the student.
    $applynote = null;
    if ($action === 'approve') {
        $conflict = local_meetinghouse_transcript_info_change_conflict($req);
        if ($conflict !== '') {
            \core\notification::error($conflict);
            redirect(new moodle_url($PAGE->url, ['status' => $statusfilter]));
        }
        $applied = local_meetinghouse_transcript_apply_info_change($req, $applynote);
        if (!$applied) {
            \core\notification::error(
                get_string('ic_err_apply_failed', 'local_meetinghouse_transcript')
            );
            redirect(new moodle_url($PAGE->url, ['status' => $statusfilter]));
        }
        $req->status = 'approved';
    } else {
        $req->status = 'denied';
    }
    $req->reviewedby = $USER->id;
    $req->reviewnote = $reviewnote !== '' ? $reviewnote : null;
    $req->reviewedat = time();
    $req->timemodified = time();
    $DB->update_record('local_meetinghouse_transcript_info_changes', $req);

    // Documents already issued carry the old name; Verify shows both from now on.
    if ($req->status === 'approved' && in_array($req->field_key, ['firstname', 'lastname'], true)) {
        $issued = $DB->count_records_select(
            'local_meetinghouse_transcript_issues',
            'userid = :uid AND timecreated < :now',
            ['uid' => $req->userid, 'now' => $req->reviewedat]
        );
        if ($issued > 0) {
            \core\notification::warning(
                get_string('ic_name_issued', 'local_meetinghouse_transcript', $issued)
            );
        }
    }

    // Notify the student.
    $student = $DB->get_record('user', ['id' => $req->userid]);
    if ($student && !$student->deleted && !$student->suspended && $student->email) {
        $subject = get_string(
            'ic_student_email_subject_' . $req->status,
            'local_meetinghouse_transcript'
        );
        $body = get_string('ic_student_email_body', 'local_meetinghouse_transcript', [
            'field' => get_string('ic_field_' . $req->field_key, 'local_meetinghouse_transcript'),
            'newvalue' => $req->new_value,
            'status' => get_string('ic_status_' . $req->status, 'local_meetinghouse_transcript'),
            'note' => $reviewnote !== '' ? $reviewnote : '-',
        ]);
        try {
            email_to_user(
                $student,
                \core_user::get_noreply_user(),
                $subject,
                $body,
                $body
            );
        } catch (\Throwable $e) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Empty on purpose.
            // The review is already saved; a failed email must not turn it into an error page.
        }
    }

    \core\notification::success(
        get_string('ic_' . $req->status, 'local_meetinghouse_transcript')
    );
    if ($applynote !== null) {
        \core\notification::info($applynote);
    }
    redirect(new moodle_url($PAGE->url, ['status' => $statusfilter]));
}

/**
 * Why an approved value cannot be applied: another account already carries
 * it. The user API refuses neither a duplicate email nor a duplicate ID.
 *
 * @param \stdClass $req request record
 * @return string Message for the reviewer, '' when the value is free
 */
function local_meetinghouse_transcript_info_change_conflict(\stdClass $req): string {
    global $DB;

    $value = trim((string) $req->new_value);
    $user = $DB->get_record('user', ['id' => $req->userid]);
    if ($value === '' || !$user) {
        return '';
    }
    $taken = false;
    if ($req->field_key === 'email') {
        $taken = $DB->record_exists_select(
            'user',
            $DB->sql_equal('email', ':v', false) . ' AND id <> :id AND deleted = 0',
            ['v' => $value, 'id' => $user->id]
        );
        // The username follows the email it was made from, so that must be free too.
        $newusername = local_meetinghouse_transcript_username_for_email($user, $value);
        if (!$taken && $newusername !== null) {
            $taken = $DB->record_exists_select(
                'user',
                'username = :v AND mnethostid = :mnet AND id <> :id AND deleted = 0',
                ['v' => $newusername, 'mnet' => $user->mnethostid, 'id' => $user->id]
            );
        }
    } else if ($req->field_key === 'id_number') {
        // The user_info_data.data field is a text column, which not every database compares with =.
        $taken = $DB->record_exists_sql(
            "SELECT 1
               FROM {user_info_data} d
               JOIN {user_info_field} f ON f.id = d.fieldid AND f.shortname = 'id_number'
               JOIN {user} u ON u.id = d.userid AND u.deleted = 0
              WHERE " . $DB->sql_compare_text('d.data', 255) . " = " . $DB->sql_compare_text(':v', 255) . "
                AND u.id <> :id",
            ['v' => $value, 'id' => $user->id]
        )
            || $DB->record_exists_select(
                'user',
                'idnumber = :v AND id <> :id AND deleted = 0',
                ['v' => $value, 'id' => $user->id]
            );
    }
    return $taken
        ? get_string(
            'ic_err_duplicate',
            'local_meetinghouse_transcript',
            get_string('ic_field_' . $req->field_key, 'local_meetinghouse_transcript')
        )
        : '';
}

/**
 * Intake makes the username from the email, so an email change moves the
 * username with it; an account named any other way keeps its username.
 *
 * @param \stdClass $user
 * @return bool
 */
function local_meetinghouse_transcript_username_follows_email(\stdClass $user): bool {
    return $user->username !== '' && core_text::strtolower($user->username) === core_text::strtolower($user->email);
}

/**
 * The username an email change carries with it, or null when the username stays: the account
 * was not named from its email, or the new address holds a character a username cannot (a plus
 * sign), which core would refuse for the whole record.
 *
 * @param \stdClass $user
 * @param string $email The new address
 * @return string|null
 */
function local_meetinghouse_transcript_username_for_email(\stdClass $user, string $email): ?string {
    if (!local_meetinghouse_transcript_username_follows_email($user)) {
        return null;
    }
    $candidate = core_text::strtolower(trim($email));
    return clean_param($candidate, PARAM_USERNAME) === $candidate ? $candidate : null;
}

/**
 * Apply an approved info change to the target user. Handles core user
 * fields (firstname, lastname, email, phone1) via user_update_user and
 * custom profile fields (native_name, id_number) via profile_save_data.
 *
 * @param \stdClass $req request record
 * @param string|null $note Set when the reviewer should hear what else happened
 * @return bool true on success
 */
function local_meetinghouse_transcript_apply_info_change(\stdClass $req, ?string &$note = null): bool {
    global $DB;

    $user = $DB->get_record('user', ['id' => $req->userid]);
    if (!$user || $user->deleted) {
        return false;
    }

    $corefields = ['firstname', 'lastname', 'email', 'phone1'];
    $customfields = ['native_name', 'id_number'];

    if (in_array($req->field_key, $corefields, true)) {
        $update = new \stdClass();
        $update->id = $req->userid;
        $update->{$req->field_key} = $req->new_value;
        if ($req->field_key === 'email') {
            $newusername = local_meetinghouse_transcript_username_for_email($user, (string) $req->new_value);
            if ($newusername !== null) {
                $update->username = $newusername;
            } else if (local_meetinghouse_transcript_username_follows_email($user)) {
                $note = get_string('ic_username_kept', 'local_meetinghouse_transcript', s($user->username));
            }
        }
        try {
            // Moodle 5.3 deprecates user_update_user() (MDL-82650); 5.1 lacks the replacement.
            if (method_exists(\core\user::class, 'update_user')) {
                \core\user::update_user($update, false, true);
            } else {
                user_update_user($update, false, true);
            }
        } catch (\Throwable $e) {
            return false;
        }
        return true;
    }

    if (in_array($req->field_key, $customfields, true)) {
        $field = $DB->get_record(
            'user_info_field',
            ['shortname' => $req->field_key]
        );
        if (!$field) {
            return false;
        }
        $existing = $DB->get_record('user_info_data', [
            'userid' => $req->userid, 'fieldid' => $field->id,
        ]);
        if ($existing) {
            $existing->data = $req->new_value;
            $DB->update_record('user_info_data', $existing);
        } else {
            $DB->insert_record('user_info_data', (object) [
                'userid' => $req->userid,
                'fieldid' => $field->id,
                'data' => $req->new_value,
                'dataformat' => 0,
            ]);
        }
        // A site that also keyed the account by the National ID follows the change.
        if (
            $req->field_key === 'id_number' && $user->idnumber !== ''
                && $user->idnumber === (string) $req->old_value
        ) {
            $DB->set_field('user', 'idnumber', $req->new_value, ['id' => $user->id]);
        }
        return true;
    }

    return false;
}

// List.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('ic_review_title', 'local_meetinghouse_transcript'));

[$schoolsql, $schoolparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('ic.userid', 'icss');
$schoolwhere = $schoolsql === '' ? '1=1' : $schoolsql;

// Status filter tabs.
$statuses = ['pending', 'approved', 'denied', 'all'];
echo html_writer::start_div('mb-3 btn-group');
foreach ($statuses as $st) {
    $btnurl = new moodle_url($PAGE->url, ['status' => $st]);
    $active = $statusfilter === $st;
    $count = $DB->count_records_sql(
        "SELECT COUNT(1) FROM {local_meetinghouse_transcript_info_changes} ic
          WHERE $schoolwhere" . ($st === 'all' ? '' : ' AND ic.status = :status'),
        $schoolparams + ($st === 'all' ? [] : ['status' => $st])
    );
    echo html_writer::link(
        $btnurl,
        get_string('ic_status_' . $st, 'local_meetinghouse_transcript') . ' (' . $count . ')',
        ['class' => 'btn btn-sm ' . ($active ? 'btn-primary' : 'btn-outline-primary')]
    );
}
echo html_writer::end_div();

$where = "WHERE $schoolwhere" . (($statusfilter === 'all') ? '' : ' AND ic.status = :status');
$params = $schoolparams + (($statusfilter === 'all') ? [] : ['status' => $statusfilter]);
$rows = $DB->get_records_sql(
    "SELECT ic.*,
            u.firstname, u.lastname, u.email AS student_email,
            r.firstname AS rfirstname, r.lastname AS rlastname
       FROM {local_meetinghouse_transcript_info_changes} ic
       JOIN {user} u ON u.id = ic.userid
  LEFT JOIN {user} r ON r.id = ic.reviewedby
       {$where}
   ORDER BY ic.timecreated DESC",
    $params
);

if (empty($rows)) {
    echo $OUTPUT->notification(
        get_string('ic_no_requests', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

foreach ($rows as $r) {
    $studentname = s(trim($r->firstname . ' ' . $r->lastname));
    $reviewername = $r->reviewedby
        ? s(trim($r->rfirstname . ' ' . $r->rlastname))
        : null;
    $fieldlabel = get_string('ic_field_' . $r->field_key, 'local_meetinghouse_transcript');

    $borderclass = match ($r->status) {
        'pending' => 'border-warning',
        'approved' => 'border-success',
        'denied' => 'border-danger',
        default => '',
    };

    echo html_writer::start_div('card mb-3 ' . $borderclass);
    echo html_writer::start_div('card-body');

    // Header row.
    echo html_writer::start_div('d-flex justify-content-between align-items-start mb-2');
    echo html_writer::start_div();
    echo html_writer::tag('strong', $studentname);
    echo ' ' . html_writer::tag(
        'small',
        s($r->student_email),
        ['class' => 'text-muted']
    );
    echo html_writer::tag(
        'div',
        userdate($r->timecreated),
        ['class' => 'small text-muted']
    );
    echo html_writer::end_div();

    $badgeclass = match ($r->status) {
        'pending' => 'text-bg-warning',
        'approved' => 'text-bg-success',
        'denied' => 'text-bg-danger',
        default => 'text-bg-secondary',
    };
    echo html_writer::tag(
        'span',
        get_string('ic_status_' . $r->status, 'local_meetinghouse_transcript'),
        ['class' => 'badge ' . $badgeclass]
    );
    echo html_writer::end_div();

    // Field + values.
    echo html_writer::start_div('mb-2');
    echo html_writer::tag('strong', $fieldlabel . ':');
    echo ' <span class="text-muted small">' . s($r->old_value ?: '-') . '</span>';
    echo ' &rarr; ';
    echo '<span class="fw-semibold">' . s($r->new_value) . '</span>';
    echo html_writer::end_div();

    if (!empty($r->reason)) {
        echo html_writer::tag(
            'div',
            '<em>' . get_string('ic_reason', 'local_meetinghouse_transcript') . ':</em> '
            . s($r->reason),
            ['class' => 'small text-muted mb-2']
        );
    }

    if ($reviewername) {
        $reviewline = get_string('ic_reviewed_line', 'local_meetinghouse_transcript', [
            'who' => $reviewername,
            'when' => $r->reviewedat
                ? userdate($r->reviewedat) : '',
        ]);
        echo html_writer::tag(
            'div',
            $reviewline,
            ['class' => 'small text-muted']
        );
        if (!empty($r->reviewnote)) {
            echo html_writer::tag(
                'div',
                '<em>' . get_string('ic_reviewnote', 'local_meetinghouse_transcript') . ':</em> '
                . s($r->reviewnote),
                ['class' => 'small text-muted']
            );
        }
    }

    // Actions on pending items only.
    if ($r->status === 'pending') {
        echo html_writer::start_tag('form', [
            'method' => 'post',
            'action' => $PAGE->url->out_omit_querystring(),
            'class' => 'mt-2',
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'hidden', 'name' => 'requestid', 'value' => $r->id,
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey(),
        ]);
        echo html_writer::empty_tag('input', [
            'type' => 'hidden', 'name' => 'status', 'value' => $statusfilter,
        ]);
        echo html_writer::start_div('input-group input-group-sm');
        echo html_writer::empty_tag('input', [
            'type' => 'text', 'name' => 'reviewnote',
            'class' => 'form-control',
            'placeholder' => get_string('ic_reviewnote_placeholder', 'local_meetinghouse_transcript'),
        ]);
        echo html_writer::tag(
            'button',
            get_string('ic_approve', 'local_meetinghouse_transcript'),
            ['type' => 'submit', 'name' => 'action', 'value' => 'approve',
            'class' => 'btn btn-success']
        );
        echo html_writer::tag(
            'button',
            get_string('ic_deny', 'local_meetinghouse_transcript'),
            ['type' => 'submit', 'name' => 'action', 'value' => 'deny',
            'class' => 'btn btn-outline-danger']
        );
        echo html_writer::end_div();
        echo html_writer::end_tag('form');
    }

    echo html_writer::end_div(); // Closes card-body.
    echo html_writer::end_div(); // Closes card.
}

echo $OUTPUT->footer();
