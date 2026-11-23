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
 * Reset Student Password - student accounts ONLY.
 *
 * Lets a holder of local/meetinghouse_transcript:resetstudentpassword (lead
 * teachers, managers) set a new password for a student. Hard
 * server-side guards: the target must hold the student role somewhere,
 * must hold NO teacher / coordinator / manager / lead-teacher role in
 * any context, must not be a site administrator, and must use an
 * internal authentication method, and must be a student of the requester's
 * school (site admins: any school). All other accounts are rejected
 * regardless of what the requester submits.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/authlib.php');

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:resetstudentpassword', $syscontext);

$search = trim(optional_param('search', '', PARAM_TEXT));
$userid = optional_param('userid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/reset_student_password.php'));
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('rsp_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('rsp_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

/**
 * Role shortnames that disqualify an account from being reset here.
 *
 * Anyone holding one of these anywhere is treated as staff. Every role
 * of a staff archetype counts too, so a custom teacher role is caught.
 */
const LOCAL_MEETINGHOUSE_TRANSCRIPT_RSP_FORBIDDEN_ROLES = [
    'manager', 'coursecreator', 'editingteacher', 'teacher',
    'pm_coordinator', 'pm_client', 'pm_leadteacher', 'pm_teacher',
];
/** Role archetypes that count as staff. */
const LOCAL_MEETINGHOUSE_TRANSCRIPT_RSP_STAFF_ARCHETYPES = ['manager', 'coursecreator', 'editingteacher', 'teacher'];

/**
 * Decide whether this account may have its password reset here.
 * Returns [bool $ok, string $reason]; the reason is safe to print.
 *
 * @param stdClass $user Account to check
 * @return array
 */
function local_meetinghouse_transcript_rsp_check_target(stdClass $user): array {
    global $DB;

    if ($user->deleted) {
        return [false, get_string('rsp_reason_deleted', 'local_meetinghouse_transcript')];
    }
    if (!\local_meetinghouse_transcript\school_scope::can_see_user((int) $user->id)) {
        return [false, get_string('rsp_reason_school', 'local_meetinghouse_transcript')];
    }
    if (isguestuser($user) || is_siteadmin($user)) {
        return [false, get_string('rsp_reason_notstudent', 'local_meetinghouse_transcript')];
    }

    $roles = $DB->get_records_sql(
        'SELECT DISTINCT r.id, r.shortname, r.archetype
           FROM {role_assignments} ra
           JOIN {role} r ON r.id = ra.roleid
          WHERE ra.userid = :userid',
        ['userid' => $user->id]
    );

    $isstudent = false;
    foreach ($roles as $r) {
        if (
            in_array($r->shortname, LOCAL_MEETINGHOUSE_TRANSCRIPT_RSP_FORBIDDEN_ROLES, true)
                || in_array((string) $r->archetype, LOCAL_MEETINGHOUSE_TRANSCRIPT_RSP_STAFF_ARCHETYPES, true)
        ) {
            return [false, get_string('rsp_reason_staff', 'local_meetinghouse_transcript', s($r->shortname))];
        }
        // The pm_student role has the student archetype; the former-student role has no archetype.
        if (
            (string) $r->archetype === 'student'
                || $r->shortname === \local_meetinghouse_transcript\pm_roles::FORMER_STUDENT
        ) {
            $isstudent = true;
        }
    }
    if (!$isstudent) {
        return [false, get_string('rsp_reason_norole', 'local_meetinghouse_transcript')];
    }

    $auth = get_auth_plugin($user->auth);
    if (!$auth->is_internal() || !$auth->can_change_password()) {
        return [false, get_string('rsp_reason_extauth', 'local_meetinghouse_transcript', s($user->auth))];
    }

    return [true, ''];
}

/**
 * The National ID as intake stores it: the id_number profile field. An account
 * with none there falls back to user.idnumber, where older sites kept it.
 *
 * @param stdClass $user Account
 * @return string
 */
function local_meetinghouse_transcript_rsp_national_id(stdClass $user): string {
    return trim((string) ($user->national_id ?? '')) !== ''
        ? trim((string) $user->national_id) : trim((string) $user->idnumber);
}

// Handle the reset action.
if ($action === 'reset' && $userid && confirm_sesskey()) {
    require_sesskey();
    $target = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
    [$ok, $reason] = local_meetinghouse_transcript_rsp_check_target($target);
    if (!$ok) {
        redirect(
            $PAGE->url,
            get_string('rsp_refused', 'local_meetinghouse_transcript', $reason),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $newpassword = optional_param('newpassword', '', PARAM_RAW);
    $confirm = optional_param('confirmpassword', '', PARAM_RAW);
    $forcechange = optional_param('forcechange', 0, PARAM_BOOL);

    if ($newpassword === '' || $newpassword !== $confirm) {
        redirect(
            new moodle_url($PAGE->url, ['userid' => $userid]),
            get_string('rsp_mismatch', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $errmsg = '';
    if (!check_password_policy($newpassword, $errmsg, $target)) {
        redirect(
            new moodle_url($PAGE->url, ['userid' => $userid]),
            $errmsg,
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    update_internal_user_password($target, $newpassword, false);

    if ($forcechange) {
        set_user_preference('auth_forcepasswordchange', 1, $target);
    } else {
        unset_user_preference('auth_forcepasswordchange', $target);
    }

    // Clear any failed-login lockout and log the student out everywhere.
    login_unlock_account($target);
    // The kill_user_sessions() function is deprecated since 4.5; the plugin still allows 4.4, which has only that name.
    if (method_exists(\core\session\manager::class, 'destroy_user_sessions')) {
        \core\session\manager::destroy_user_sessions($target->id);
    } else {
        \core\session\manager::kill_user_sessions($target->id);
    }

    redirect(
        $PAGE->url,
        get_string(
            $forcechange ? 'rsp_updated_force' : 'rsp_updated',
            'local_meetinghouse_transcript',
            s(fullname($target))
        ),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('rsp_title', 'local_meetinghouse_transcript'), 3);
echo html_writer::tag('p', get_string('rsp_intro', 'local_meetinghouse_transcript'), ['class' => 'text-muted small']);

// Step 2: the reset form for a chosen student.
if ($userid) {
    $target = $DB->get_record('user', ['id' => $userid]);
    if (!$target) {
        echo $OUTPUT->notification(get_string('rsp_notfound', 'local_meetinghouse_transcript'), 'error');
    } else {
        // The card reads the same field as the list.
        $target->national_id = (string) $DB->get_field_sql(
            "SELECT d.data
               FROM {user_info_data} d
               JOIN {user_info_field} f ON f.id = d.fieldid AND f.shortname = 'id_number'
              WHERE d.userid = :uid",
            ['uid' => $target->id]
        );
        [$ok, $reason] = local_meetinghouse_transcript_rsp_check_target($target);
        if (!$ok) {
            echo $OUTPUT->notification(get_string('rsp_refused', 'local_meetinghouse_transcript', $reason), 'error');
        } else {
            echo '<div class="card" style="max-width:560px"><div class="card-body">';
            echo '<h5 class="card-title mb-1">' . s(fullname($target)) . '</h5>';
            $nationalid = local_meetinghouse_transcript_rsp_national_id($target);
            echo '<div class="small text-muted mb-3">'
                . s($target->username) . ' &middot; ' . s($target->email)
                . ($nationalid !== '' ? ' &middot; ' . get_string('rsp_id', 'local_meetinghouse_transcript', s($nationalid)) : '')
                . '</div>';

            echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="reset">';
            echo '<input type="hidden" name="userid" value="' . (int) $target->id . '">';

            echo '<div class="mb-2"><label class="form-label small mb-0">'
                . get_string('rsp_newpassword', 'local_meetinghouse_transcript') . '</label>'
                . '<input type="password" name="newpassword" class="form-control" '
                . 'autocomplete="new-password" required></div>';
            echo '<div class="mb-2"><label class="form-label small mb-0">'
                . get_string('rsp_confirmpassword', 'local_meetinghouse_transcript') . '</label>'
                . '<input type="password" name="confirmpassword" class="form-control" '
                . 'autocomplete="new-password" required></div>';
            echo '<div class="form-check mb-3">'
                . '<input class="form-check-input" type="checkbox" name="forcechange" '
                . 'value="1" id="rsp-force" checked>'
                . '<label class="form-check-label small" for="rsp-force">'
                . get_string('rsp_forcechange', 'local_meetinghouse_transcript') . '</label></div>';

            echo '<button type="submit" class="btn btn-primary">'
                . get_string('rsp_setpassword', 'local_meetinghouse_transcript') . '</button> ';
            echo html_writer::link($PAGE->url, get_string('cancel'), ['class' => 'btn btn-secondary']);
            echo '</form>';

            echo '<div class="small text-muted mt-3">' . get_string('rsp_signout_note', 'local_meetinghouse_transcript') . '</div>';
            echo '</div></div>';
        }
    }
    echo html_writer::tag(
        'div',
        html_writer::link($PAGE->url, '&laquo; ' . get_string('rsp_back', 'local_meetinghouse_transcript')),
        ['class' => 'mt-3 small']
    );
    echo $OUTPUT->footer();
    exit;
}

// Step 1: search for a student.
echo '<form method="get" action="' . $PAGE->url->out_omit_querystring()
    . '" class="row g-2 mb-3" style="max-width:560px">';
echo '<div class="col-9"><input type="text" name="search" class="form-control" '
    . 'placeholder="' . s(get_string('rsp_search_placeholder', 'local_meetinghouse_transcript'))
    . '" value="' . s($search) . '"></div>';
echo '<div class="col-3"><button type="submit" class="btn btn-primary w-100">' . get_string('search') . '</button></div>';
echo '</form>';

if ($search !== '') {
    $like = '%' . $DB->sql_like_escape($search) . '%';
    $fullnamefield = $DB->sql_concat('u.firstname', "' '", 'u.lastname');
    [$schoolsql, $schoolparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('u.id', 'rsps');
    $schoolwhere = $schoolsql === '' ? '' : "AND $schoolsql";
    $sql = "SELECT u.*, nid.data AS national_id
              FROM {user} u
         LEFT JOIN {user_info_field} nf ON nf.shortname = 'id_number'
         LEFT JOIN {user_info_data} nid ON nid.fieldid = nf.id AND nid.userid = u.id
             WHERE u.deleted = 0
               $schoolwhere
               AND (" . $DB->sql_like($fullnamefield, ':p1', false) . "
                OR " . $DB->sql_like('u.username', ':p2', false) . "
                OR " . $DB->sql_like('u.email', ':p3', false) . "
                OR " . $DB->sql_like('u.idnumber', ':p4', false) . "
                OR " . $DB->sql_like('nid.data', ':p5', false) . ")
          ORDER BY u.firstname, u.lastname";
    $matches = $DB->get_records_sql(
        $sql,
        ['p1' => $like, 'p2' => $like, 'p3' => $like, 'p4' => $like, 'p5' => $like] + $schoolparams,
        0,
        50
    );

    if (empty($matches)) {
        echo $OUTPUT->notification(get_string('rsp_nomatches', 'local_meetinghouse_transcript'), 'info');
    } else {
        echo '<table class="table table-sm" style="max-width:860px"><thead><tr>'
            . '<th>' . get_string('name') . '</th><th>' . get_string('username') . '</th><th>' . get_string('email')
            . '</th><th>' . get_string('rsp_col_idnumber', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('status') . '</th><th></th></tr></thead><tbody>';
        foreach ($matches as $u) {
            [$ok, $reason] = local_meetinghouse_transcript_rsp_check_target($u);
            if ($ok) {
                $status = '<span class="badge text-bg-success">'
                    . get_string('student', 'local_meetinghouse_transcript') . '</span>';
                $btn = html_writer::link(
                    new moodle_url($PAGE->url, ['userid' => $u->id]),
                    get_string('rsp_reset', 'local_meetinghouse_transcript'),
                    ['class' => 'btn btn-sm btn-outline-primary']
                );
            } else {
                $status = '<span class="badge text-bg-secondary" title="'
                    . s($reason) . '">' . get_string('rsp_noteligible', 'local_meetinghouse_transcript') . '</span>';
                $btn = '';
            }
            echo '<tr><td>' . s(fullname($u)) . '</td>'
                . '<td class="small">' . s($u->username) . '</td>'
                . '<td class="small">' . s($u->email) . '</td>'
                . '<td class="small">' . s(local_meetinghouse_transcript_rsp_national_id($u)) . '</td>'
                . '<td>' . $status . '</td>'
                . '<td class="text-end">' . $btn . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="small text-muted">' . get_string('rsp_limit_note', 'local_meetinghouse_transcript') . '</p>';
    }
}

echo $OUTPUT->footer();
