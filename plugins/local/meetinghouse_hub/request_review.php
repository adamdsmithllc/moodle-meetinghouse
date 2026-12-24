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
 * Requests Management: one queue for every request type sent to admin.
 *
 * Requests Management  -  unified queue for every request type submitted
 * to admin from teachers, students, coordinators, and clients.
 *
 * Currently aggregates:
 *   - local_meetinghouse_hub_requests  (teacher: attendance adjust, behavior remove)
 *   - local_meetinghouse_hub_leave     (teacher: leave)
 *   - local_meetinghouse_hub_pd        (teacher: PD activity)
 *   - local_meetinghouse_transcript_absences  (student: absence report)
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
$syscontext = context_system::instance();
$canmanageall = has_capability('local/meetinghouse_hub:manage', $syscontext);
if (!$canmanageall) {
    require_capability('local/meetinghouse_hub:reviewattendancerequests', $syscontext);
}
$scope = \local_meetinghouse_hub\school_scope::for_user();
// Restricted reviewers (lead teachers) only handle attendance-related
// request types. null means unrestricted (full managers).
$allowedtypes = null;
if (!$canmanageall) {
    $allowedtypes = ['attendance_adjust', 'behavior_remove'];
    if (has_capability('local/meetinghouse_transcript:manageabsences', $syscontext)) {
        $allowedtypes[] = 'absence';
    }
}

$action = optional_param('action', '', PARAM_ALPHA);
$source = optional_param('source', '', PARAM_ALPHANUMEXT);
$id = optional_param('id', 0, PARAM_INT);
$filterstatus = optional_param('filterstatus', 'pending', PARAM_ALPHA);
$filtertype = optional_param('filtertype', '', PARAM_ALPHANUMEXT);
$filterrole = optional_param('filterrole', '', PARAM_ALPHA);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/request_review.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('reqrev_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('reqrev_title', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

/**
 * Apply an approved hub request (attendance adjust, behavior remove or
 * class coverage) to the underlying record.
 *
 * @param stdClass $req the local_meetinghouse_hub_requests row
 * @param \local_meetinghouse_hub\school_scope|null $scope the reviewer's schools, for the cover row's two-school rule
 * @return bool true if applied, false if the target already disappeared or the cover was refused
 */
function local_meetinghouse_hub_apply_request(stdClass $req, ?\local_meetinghouse_hub\school_scope $scope): bool {
    global $DB;

    // The attendance module is a separate plugin: without it there is no
    // record to change, which reads the same as a target that disappeared.
    $attendancedir = \core_component::get_plugin_directory('mod', 'mhattendance');

    if ($req->requesttype === 'attendance_adjust') {
        if (!$attendancedir || !$DB->get_manager()->table_exists('mhattendance_records')) {
            return false;
        }
        $att = $DB->get_record('mhattendance_records', ['id' => $req->targetid]);
        if (!$att) {
            return false;
        }
        $att->status = $req->requestedchange;
        $DB->update_record('mhattendance_records', $att);

        require_once($attendancedir . '/lib.php');
        $instance = $DB->get_record('mhattendance', ['id' => $att->instanceid]);
        if ($instance) {
            mhattendance_update_grades($instance, $att->userid);
        }
        return true;
    }

    if ($req->requesttype === 'behavior_remove') {
        if (!$attendancedir || !$DB->get_manager()->table_exists('mhattendance_behaviors')) {
            return false;
        }
        if (!$DB->record_exists('mhattendance_behaviors', ['id' => $req->targetid])) {
            return false;
        }
        $DB->delete_records('mhattendance_behaviors', ['id' => $req->targetid]);
        return true;
    }

    if ($req->requesttype === 'class_coverage') {
        // Approval metadata lives in the request row; caller supplies the
        // final coveredby in $req->requestedchange (re-purposed to carry the
        // approver's chosen userid). The date lives in targetid.
        $coveredby = (int) ($req->requestedchange ?? 0);
        $date = (int) $req->targetid;
        if (!$coveredby || !$date) {
            return false;
        }
        // One row per requester and date. A later approval for that date
        // decides who covers: the earlier teacher's grant goes, and the row
        // names the teacher the reviewer just picked. A coverage dated today
        // opens now; a later one waits for the daily task on the morning of
        // its date, which also revokes the access the morning after.
        $put = \local_meetinghouse_hub\coverage::put($scope, (int) $req->userid, $coveredby, $date, (int) $req->id);
        return $put['result'] !== 'refused';
    }

    return false;
}

// Action handlers. Each source has its own side-effect signature:
// - meetinghouse_hub_requests  -> applies change to target record
// - leave                -> flips roster status if leave covers today
// - pd                   -> simple status flip
// - absence              -> notifies student via absence_notifier.
if ($action && confirm_sesskey() && $id && $source) {
    // Restricted reviewers may only act on their allowed request types.
    // Resolve the real type (a local_meetinghouse_hub_requests row may be class_coverage,
    // which is not attendance-related and must be refused).
    if ($allowedtypes !== null) {
        $acttype = null;
        if ($source === 'meetinghouse_hub_requests') {
            $reqrow = $DB->get_record('local_meetinghouse_hub_requests', ['id' => $id], 'id, requesttype');
            $acttype = $reqrow ? $reqrow->requesttype : null;
        } else if ($source === 'leave') {
            $acttype = 'leave';
        } else if ($source === 'pd') {
            $acttype = 'pd';
        } else if ($source === 'absence') {
            $acttype = 'absence';
        }
        if ($acttype === null || !in_array($acttype, $allowedtypes, true)) {
            throw new \moodle_exception(
                'nopermissions',
                'error',
                '',
                get_string('reqrev_nopermission', 'local_meetinghouse_hub')
            );
        }
    }
    // Another school's teacher's request fails exactly like a missing one, as
    // the absence branch below does for its students.
    $staffsources = ['meetinghouse_hub_requests' => 'local_meetinghouse_hub_requests',
        'leave' => 'local_meetinghouse_hub_leave', 'pd' => 'local_meetinghouse_hub_pd'];
    if (isset($staffsources[$source])) {
        $ownerid = (int) $DB->get_field($staffsources[$source], 'userid', ['id' => $id]);
        if ($ownerid && !$scope->can_see_staff($ownerid)) {
            throw new dml_missing_record_exception($staffsources[$source], '', ['id' => $id]);
        }
    }
    $notes = optional_param('reviewnotes', '', PARAM_TEXT);
    $approve = ($action === 'approve');

    if ($source === 'meetinghouse_hub_requests') {
        $req = $DB->get_record('local_meetinghouse_hub_requests', ['id' => $id], '*', MUST_EXIST);
        if ($req->status !== 'pending') {
            redirect(
                $PAGE->url,
                get_string('reqrev_notpending', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        // One cover row opens every class the teacher has that day: when some
        // belong to another school, a site administrator decides, either way,
        // and the request stays pending.
        if (
            $req->requesttype === 'class_coverage'
                && \local_meetinghouse_hub\coverage::classes_elsewhere((int) $req->userid, (int) $req->targetid, $scope) > 0
        ) {
            redirect(
                new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
                'filtertype' => $filtertype, 'filterrole' => $filterrole]),
                get_string('coverage_elsewhere', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        // For class_coverage approvals, the admin must pick the covering
        // teacher on this page. We stash the chosen userid back into
        // requestedchange so local_meetinghouse_hub_apply_request picks it up.
        if ($approve && $req->requesttype === 'class_coverage') {
            $coveredby = optional_param('coveredby', 0, PARAM_INT);
            if (!$coveredby || $coveredby === (int) $req->userid || !$scope->can_see_staff($coveredby)) {
                redirect(
                    $PAGE->url,
                    get_string('reqrev_pickteacher', 'local_meetinghouse_hub'),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }
            $req->requestedchange = (string) $coveredby;
        }
        $applied = false;
        if ($approve) {
            $applied = local_meetinghouse_hub_apply_request($req, $scope);
        }
        $req->status = $approve ? 'approved' : 'rejected';
        $req->reviewedby = $USER->id;
        $req->reviewedon = $now;
        $req->reviewnotes = $notes;
        if ($approve) {
            $req->appliedat = $applied ? $now : null;
        }
        $req->timemodified = $now;
        $DB->update_record('local_meetinghouse_hub_requests', $req);

        \local_meetinghouse_hub\notify::decision((int) $req->userid, (string) $req->requesttype, $approve, $notes);
        if ($approve && $applied && $req->requesttype === 'class_coverage') {
            \local_meetinghouse_hub\notify::coverage((int) $req->userid, (int) $req->requestedchange, (int) $req->targetid);
        }

        $msg = $approve
            ? get_string($applied ? 'reqrev_applied' : 'reqrev_targetgone', 'local_meetinghouse_hub')
            : get_string('reqrev_rejected', 'local_meetinghouse_hub');
        redirect(
            new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
            'filtertype' => $filtertype, 'filterrole' => $filterrole]),
            $msg,
            null,
            ($approve && !$applied)
                ? \core\output\notification::NOTIFY_WARNING
            : \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($source === 'leave') {
        $leave = $DB->get_record('local_meetinghouse_hub_leave', ['id' => $id], '*', MUST_EXIST);
        // A decided leave is final here: approving a rejected one, or rejecting
        // one approved with cover on Teacher absences, would leave its cover and
        // the roster status behind.
        if ($leave->status !== 'pending') {
            redirect(
                new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
                'filtertype' => $filtertype, 'filterrole' => $filterrole]),
                get_string('reqrev_notpending', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        $leave->status = $approve ? 'approved' : 'rejected';
        $leave->reviewedby = $USER->id;
        $leave->reviewedon = $now;
        $leave->reviewnotes = $notes;
        $leave->timemodified = $now;
        $DB->update_record('local_meetinghouse_hub_leave', $leave);
        \local_meetinghouse_hub\notify::decision((int) $leave->userid, 'leave', $approve, $notes);

        // Mirror the side effect from the original leave_review.php: if the
        // approved leave covers today, flip the teacher's roster status. A
        // leave starting later is the daily task's to apply, and to undo after.
        $today = \local_meetinghouse_core\schedule_day::today();
        if ($approve && $leave->startdate <= $today && $leave->enddate >= $today) {
            \local_meetinghouse_hub\leave_status::set_onleave((int) $leave->userid);
        }
        redirect(
            new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
            'filtertype' => $filtertype, 'filterrole' => $filterrole]),
            get_string($approve ? 'reqrev_leaveapproved' : 'reqrev_leaverejected', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($source === 'pd') {
        $pd = $DB->get_record('local_meetinghouse_hub_pd', ['id' => $id], '*', MUST_EXIST);
        $pd->status = $approve ? 'approved' : 'rejected';
        $pd->reviewedby = $USER->id;
        $pd->reviewedon = $now;
        $pd->timemodified = $now;
        $DB->update_record('local_meetinghouse_hub_pd', $pd);
        \local_meetinghouse_hub\notify::decision((int) $pd->userid, 'pd', $approve);
        redirect(
            new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
            'filtertype' => $filtertype, 'filterrole' => $filterrole]),
            get_string($approve ? 'pdapproved' : 'pdrejected', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($source === 'absence') {
        $absence = $DB->get_record('local_meetinghouse_transcript_absences', ['id' => $id]);
        // Ruling X12: another school's absence fails exactly like a missing one.
        if (
            !$absence || (class_exists('\local_meetinghouse_transcript\school_scope')
                && !\local_meetinghouse_transcript\school_scope::can_see_user((int)$absence->userid))
        ) {
            throw new dml_missing_record_exception('local_meetinghouse_transcript_absences', '', ['id' => $id]);
        }
        $absence->status = $approve ? 'approved' : 'denied';
        $absence->reviewedby = $USER->id;
        $absence->reviewnote = $notes;
        $absence->reviewedat = $now;
        $absence->timemodified = $now;
        $DB->update_record('local_meetinghouse_transcript_absences', $absence);

        if ($approve && class_exists('\mod_mhattendance\api')) {
            \mod_mhattendance\api::excuse_day((int)$absence->userid, (int)$absence->absencedate);
        }

        // Mirror the side effect from absence_review.php: notify the student.
        if (class_exists('\local_meetinghouse_transcript\absence_notifier')) {
            try {
                \local_meetinghouse_transcript\absence_notifier::notify_student_on_review($absence, $USER);
            } catch (\Throwable $e) {
                debugging('absence_notifier failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        redirect(
            new moodle_url($PAGE->url, ['filterstatus' => $filterstatus,
            'filtertype' => $filtertype, 'filterrole' => $filterrole]),
            get_string($approve ? 'reqrev_absenceapproved' : 'reqrev_absencedenied', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
}

// Build the unified request list.
//
// Each row is a stdClass with this canonical shape:
// source         -> 'meetinghouse_hub_requests' | 'leave' | 'pd' | 'absence'
// sourceid       -> row id in its source table
// typecode       -> filter key (attendance_adjust, behavior_remove,
// leave, pd, absence)
// typelabel      -> human label for the type
// role           -> teacher | student | coordinator | client
// submittername  -> fullname of submitter
// summary        -> one-line description for the table
// reason         -> full-text reason/notes
// status         -> pending | approved | rejected | denied | cancelled
// reviewername   -> fullname or null
// reviewedon     -> timestamp or null
// timecreated    -> timestamp.

$rows = [];
$dbman = $DB->get_manager();

// 1. meetinghouse_hub_requests (attendance adjust + behavior remove).
if ($dbman->table_exists('local_meetinghouse_hub_requests')) {
    [$staffsql, $staffparams] = $scope->staff_sql('r.userid', 'sreq');
    $records = $DB->get_records_sql(
        "SELECT r.*, u.firstname, u.lastname,
                ru.firstname AS rfn, ru.lastname AS rln
           FROM {local_meetinghouse_hub_requests} r
           JOIN {user} u ON u.id = r.userid
      LEFT JOIN {user} ru ON ru.id = r.reviewedby
          WHERE $staffsql
       ORDER BY r.timecreated DESC",
        $staffparams,
        0,
        500
    );

    foreach ($records as $r) {
        $ctx = json_decode($r->targetcontext ?? '{}');
        $summary = '-';
        $typelabel = '?';
        if ($r->requesttype === 'attendance_adjust') {
            $typelabel = get_string('reqrev_type_attendance', 'local_meetinghouse_hub');
            $summary = get_string('reqrev_summary_attendance', 'local_meetinghouse_hub', (object) [
                'student' => $ctx->student ?? '?',
                'date' => $ctx->date ?? '?',
                'session' => (int) ($ctx->session ?? 0),
                'from' => $ctx->currentstatuslabel ?? '?',
                'to' => $ctx->newstatuslabel ?? '?',
            ]);
        } else if ($r->requesttype === 'behavior_remove') {
            $typelabel = get_string('reqrev_type_behavior', 'local_meetinghouse_hub');
            $summary = get_string('reqrev_summary_behavior', 'local_meetinghouse_hub', (object) [
                'student' => $ctx->student ?? '?',
                'date' => $ctx->date ?? '?',
                'type' => $ctx->typename ?? '?',
            ]);
        } else if ($r->requesttype === 'class_coverage') {
            $typelabel = get_string('reqrev_type_coverage', 'local_meetinghouse_hub');
            $classcount = is_array($ctx->classes ?? null) ? count($ctx->classes) : 0;
            $summary = get_string(
                $classcount === 1 ? 'reqrev_summary_coverageone' : 'reqrev_summary_coverage',
                'local_meetinghouse_hub',
                (object) ['date' => $ctx->date ?? '?', 'count' => $classcount]
            );
            if (!empty($ctx->suggested)) {
                $summary = get_string(
                    'reqrev_summary_suggested',
                    'local_meetinghouse_hub',
                    (object) ['summary' => $summary, 'teacher' => $ctx->suggested]
                );
            }
        }
        $rows[] = (object) [
            'source' => 'meetinghouse_hub_requests',
            'sourceid' => (int) $r->id,
            'typecode' => $r->requesttype,
            'typelabel' => $typelabel,
            'role' => 'teacher',
            'submittername' => trim($r->firstname . ' ' . $r->lastname),
            'summary' => $summary,
            'reason' => $r->reason,
            'status' => $r->status,
            'reviewername' => $r->rfn ? trim($r->rfn . ' ' . $r->rln) : null,
            'reviewedon' => $r->reviewedon ? (int) $r->reviewedon : null,
            'reviewnotes' => $r->reviewnotes ?? '',
            'timecreated' => (int) $r->timecreated,
            // Extra payload used only by class_coverage approval UI.
            'submitterid' => (int) $r->userid,
            'suggestedid' => isset($ctx->suggestedid) ? (int) $ctx->suggestedid : 0,
        ];
    }
}

// 2. Leave requests.
if ($dbman->table_exists('local_meetinghouse_hub_leave')) {
    $leavetypelabels = [
        'annual' => get_string('reqrev_leave_annual', 'local_meetinghouse_hub'),
        'sick' => get_string('reqrev_leave_sick', 'local_meetinghouse_hub'),
        'personal' => get_string('reqrev_leave_personal', 'local_meetinghouse_hub'),
        'emergency' => get_string('reqrev_leave_emergency', 'local_meetinghouse_hub'),
        'other' => get_string('reqrev_leave_other', 'local_meetinghouse_hub'),
    ];
    [$staffsql, $staffparams] = $scope->staff_sql('l.userid', 'slv');
    $records = $DB->get_records_sql(
        "SELECT l.*, u.firstname, u.lastname,
                ru.firstname AS rfn, ru.lastname AS rln
           FROM {local_meetinghouse_hub_leave} l
           JOIN {user} u ON u.id = l.userid
      LEFT JOIN {user} ru ON ru.id = l.reviewedby
          WHERE $staffsql
       ORDER BY l.timecreated DESC",
        $staffparams,
        0,
        500
    );
    foreach ($records as $r) {
        $rows[] = (object) [
            'source' => 'leave',
            'sourceid' => (int) $r->id,
            'typecode' => 'leave',
            'typelabel' => $leavetypelabels[$r->leavetype] ?? get_string('reqrev_type_leave', 'local_meetinghouse_hub'),
            'role' => 'teacher',
            'submittername' => trim($r->firstname . ' ' . $r->lastname),
            'summary' => get_string('daterange', 'local_meetinghouse_hub', (object) [
                'from' => \local_meetinghouse_core\schedule_day::format($r->startdate, '%Y-%m-%d'),
                'to' => \local_meetinghouse_core\schedule_day::format($r->enddate, '%Y-%m-%d'),
            ]),
            'reason' => $r->reason ?? '',
            'status' => $r->status,
            'reviewername' => $r->rfn ? trim($r->rfn . ' ' . $r->rln) : null,
            'reviewedon' => $r->reviewedon ? (int) $r->reviewedon : null,
            'reviewnotes' => $r->reviewnotes ?? '',
            'timecreated' => (int) $r->timecreated,
        ];
    }
}

// 3. PD activities pending review.
if ($dbman->table_exists('local_meetinghouse_hub_pd')) {
    $pdtypelabels = [
        'workshop' => get_string('pdtype_workshop', 'local_meetinghouse_hub'),
        'course' => get_string('pdtype_course', 'local_meetinghouse_hub'),
        'conference' => get_string('pdtype_conference', 'local_meetinghouse_hub'),
        'selfstudy' => get_string('pdtype_selfstudy', 'local_meetinghouse_hub'),
        'webinar' => get_string('pdtype_webinar', 'local_meetinghouse_hub'),
        'other' => get_string('pdtype_other', 'local_meetinghouse_hub'),
    ];
    [$staffsql, $staffparams] = $scope->staff_sql('p.userid', 'spd');
    $records = $DB->get_records_sql(
        "SELECT p.*, u.firstname, u.lastname,
                ru.firstname AS rfn, ru.lastname AS rln
           FROM {local_meetinghouse_hub_pd} p
           JOIN {user} u ON u.id = p.userid
      LEFT JOIN {user} ru ON ru.id = p.reviewedby
          WHERE $staffsql
       ORDER BY p.timecreated DESC",
        $staffparams,
        0,
        500
    );
    foreach ($records as $r) {
        $rows[] = (object) [
            'source' => 'pd',
            'sourceid' => (int) $r->id,
            'typecode' => 'pd',
            'typelabel' => get_string('reqrev_type_pd', 'local_meetinghouse_hub'),
            'role' => 'teacher',
            'submittername' => trim($r->firstname . ' ' . $r->lastname),
            'summary' => get_string('reqrev_summary_pd', 'local_meetinghouse_hub', (object) [
                'title' => $r->title,
                'type' => $pdtypelabels[$r->pdtype] ?? $r->pdtype,
                'hours' => number_format((float) $r->hours, 1),
            ]),
            'reason' => $r->description ?? '',
            'status' => $r->status,
            'reviewername' => $r->rfn ? trim($r->rfn . ' ' . $r->rln) : null,
            'reviewedon' => $r->reviewedon ? (int) $r->reviewedon : null,
            'reviewnotes' => '',
            'timecreated' => (int) ($r->timecreated ?? $r->startdate),
        ];
    }
}

// 4. Student absence reports.
if ($dbman->table_exists('local_meetinghouse_transcript_absences')) {
    $absreasons = [
        'medical' => get_string('reqrev_absreason_medical', 'local_meetinghouse_hub'),
        'personal' => get_string('reqrev_absreason_personal', 'local_meetinghouse_hub'),
        'family' => get_string('reqrev_absreason_family', 'local_meetinghouse_hub'),
        'other' => get_string('reqrev_absreason_other', 'local_meetinghouse_hub'),
    ];
    // Only the viewer's schools (ruling X12); a site admin sees all.
    $abswhere = '';
    $absparams = [];
    if (class_exists('\local_meetinghouse_transcript\school_scope')) {
        [$scopesql, $absparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('a.userid', 'abs');
        $abswhere = $scopesql === '' ? '' : "WHERE {$scopesql}";
    }
    $records = $DB->get_records_sql(
        "SELECT a.*, u.firstname, u.lastname,
                ru.firstname AS rfn, ru.lastname AS rln
           FROM {local_meetinghouse_transcript_absences} a
           JOIN {user} u ON u.id = a.userid
      LEFT JOIN {user} ru ON ru.id = a.reviewedby
           {$abswhere}
       ORDER BY a.timecreated DESC",
        $absparams,
        0,
        500
    );
    foreach ($records as $r) {
        $rows[] = (object) [
            'source' => 'absence',
            'sourceid' => (int) $r->id,
            'typecode' => 'absence',
            'typelabel' => get_string('reqrev_type_absence', 'local_meetinghouse_hub'),
            'role' => 'student',
            'submittername' => trim($r->firstname . ' ' . $r->lastname),
            'summary' => get_string('reqrev_summary_absence', 'local_meetinghouse_hub', (object) [
                'reason' => $absreasons[$r->reason] ?? $r->reason,
                'date' => userdate($r->absencedate, '%Y-%m-%d'),
            ]),
            'reason' => $r->details ?? '',
            'status' => $r->status,
            'reviewername' => $r->rfn ? trim($r->rfn . ' ' . $r->rln) : null,
            'reviewedon' => $r->reviewedat ? (int) $r->reviewedat : null,
            'reviewnotes' => $r->reviewnote ?? '',
            'timecreated' => (int) $r->timecreated,
        ];
    }
}

// Sort pending to the top, then newest first.
$pendinglike = ['pending'];
usort($rows, function ($a, $b) use ($pendinglike) {
    $apend = in_array($a->status, $pendinglike) ? 0 : 1;
    $bpend = in_array($b->status, $pendinglike) ? 0 : 1;
    if ($apend !== $bpend) {
        return $apend <=> $bpend;
    }
    return $b->timecreated <=> $a->timecreated;
});

// Restricted reviewers only see attendance-related request types.
if ($allowedtypes !== null) {
    $rows = array_values(array_filter(
        $rows,
        fn($r) => in_array($r->typecode, $allowedtypes, true)
    ));
}

// Apply filters.
$filtered = array_filter($rows, function ($r) use ($filterstatus, $filtertype, $filterrole) {
    if ($filterstatus !== 'all' && $r->status !== $filterstatus) {
        return false;
    }
    if (!empty($filtertype) && $r->typecode !== $filtertype) {
        return false;
    }
    if (!empty($filterrole) && $r->role !== $filterrole) {
        return false;
    }
    return true;
});

// Per-type pending counters for the top summary.
$countsbytype = ['attendance_adjust' => 0, 'behavior_remove' => 0,
    'class_coverage' => 0, 'leave' => 0, 'pd' => 0, 'absence' => 0];
foreach ($rows as $r) {
    if ($r->status === 'pending' && isset($countsbytype[$r->typecode])) {
        $countsbytype[$r->typecode]++;
    }
}
$totalpending = array_sum($countsbytype);

echo $OUTPUT->header();

// Summary cards.
echo '<div class="row g-2 mb-3">';
$typelabels = [
    'attendance_adjust' => get_string('reqrev_count_attendance', 'local_meetinghouse_hub'),
    'behavior_remove' => get_string('reqrev_count_behavior', 'local_meetinghouse_hub'),
    'class_coverage' => get_string('reqrev_type_coverage', 'local_meetinghouse_hub'),
    'leave' => get_string('reqrev_count_leave', 'local_meetinghouse_hub'),
    'pd' => get_string('reqrev_count_pd', 'local_meetinghouse_hub'),
    'absence' => get_string('reqrev_count_absence', 'local_meetinghouse_hub'),
];
$statuslabels = [
    'pending' => get_string('pending', 'local_meetinghouse_hub'),
    'approved' => get_string('approved', 'local_meetinghouse_hub'),
    'rejected' => get_string('rejected', 'local_meetinghouse_hub'),
    'denied' => get_string('denied', 'local_meetinghouse_hub'),
    'cancelled' => get_string('cancelled', 'local_meetinghouse_hub'),
];
$statusclasses = [
    'pending' => 'bg-warning text-dark',
    'approved' => 'bg-success',
    'rejected' => 'bg-danger',
    'denied' => 'bg-danger',
    'cancelled' => 'bg-secondary',
];
$rolelabels = [
    'teacher' => get_string('reqrev_role_teacher', 'local_meetinghouse_hub'),
    'student' => get_string('reqrev_role_student', 'local_meetinghouse_hub'),
    'coordinator' => get_string('reqrev_role_coordinator', 'local_meetinghouse_hub'),
    'client' => get_string('reqrev_role_client', 'local_meetinghouse_hub'),
];
$card = function (string $label, int $count, string $extraclass = ''): string {
    return '<div class="col-md-2"><div class="card h-100' . $extraclass . '"><div class="card-body py-2">'
        . '<div class="small text-muted">' . s($label) . '</div>'
        . '<div class="h3 mb-0">' . $count . '</div></div></div></div>';
};
echo $card(
    get_string('reqrev_totalpending', 'local_meetinghouse_hub'),
    (int) $totalpending,
    $totalpending > 0 ? ' bg-warning-subtle' : ''
);
foreach ($typelabels as $typecode => $label) {
    echo $card($label, (int) $countsbytype[$typecode]);
}
echo '</div>';

// Filter bar.
echo '<form method="get" action="' . $PAGE->url->out_omit_querystring()
    . '" class="row g-2 mb-3 align-items-end">';

echo '<div class="col-md-3"><label class="form-label mb-0 small" for="reqrev-status">'
    . get_string('status', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filterstatus" id="reqrev-status" class="form-select form-select-sm">';
foreach ($statuslabels + ['all' => get_string('all', 'local_meetinghouse_hub')] as $sk => $sl) {
    $sel = ($filterstatus === $sk) ? ' selected' : '';
    echo '<option value="' . s($sk) . '"' . $sel . '>' . s($sl) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-3"><label class="form-label mb-0 small" for="reqrev-type">'
    . get_string('type', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filtertype" id="reqrev-type" class="form-select form-select-sm">';
echo '<option value="">' . get_string('reqrev_alltypes', 'local_meetinghouse_hub') . '</option>';
foreach ($typelabels as $tk => $tl) {
    $sel = ($filtertype === $tk) ? ' selected' : '';
    echo '<option value="' . s($tk) . '"' . $sel . '>' . s($tl) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-3"><label class="form-label mb-0 small" for="reqrev-role">'
    . get_string('reqrev_submitterrole', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filterrole" id="reqrev-role" class="form-select form-select-sm">';
echo '<option value="">' . get_string('reqrev_allroles', 'local_meetinghouse_hub') . '</option>';
foreach (
    [
    'teacher' => get_string('reqrev_roles_teacher', 'local_meetinghouse_hub'),
    'student' => get_string('reqrev_roles_student', 'local_meetinghouse_hub'),
    'coordinator' => get_string('reqrev_roles_coordinator', 'local_meetinghouse_hub'),
    'client' => get_string('reqrev_roles_client', 'local_meetinghouse_hub'),
    ] as $rk => $rl
) {
    $sel = ($filterrole === $rk) ? ' selected' : '';
    echo '<option value="' . s($rk) . '"' . $sel . '>' . s($rl) . '</option>';
}
echo '</select></div>';

// A plain button applies the filters, so the page needs no script for it.
echo '<div class="col-md-3">';
echo '<button type="submit" class="btn btn-sm btn-secondary">'
    . get_string('filter', 'local_meetinghouse_hub') . '</button>';
if ($filterstatus !== 'pending' || !empty($filtertype) || !empty($filterrole)) {
    echo ' ' . html_writer::link(
        $PAGE->url,
        get_string('reqrev_clearfilters', 'local_meetinghouse_hub'),
        ['class' => 'btn btn-sm btn-link']
    );
}
echo '</div>';

echo '</form>';

if (empty($filtered)) {
    echo $OUTPUT->notification(
        get_string('reqrev_nomatch', 'local_meetinghouse_hub'),
        \core\output\notification::NOTIFY_INFO
    );
} else {
    echo '<table class="table table-sm table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('submitted', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('type', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqrev_submitter', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqrev_role', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqrev_details', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reason', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqrev_reviewer', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('reqrev_action', 'local_meetinghouse_hub') . '</th>'
        . '</tr></thead><tbody>';

    foreach ($filtered as $r) {
        $statusbadge = isset($statuslabels[$r->status])
            ? html_writer::span($statuslabels[$r->status], 'badge ' . $statusclasses[$r->status])
            : s($r->status);
        $reviewer = $r->reviewername
            ? get_string('reqrev_reviewedby', 'local_meetinghouse_hub', (object) [
                'name' => s($r->reviewername),
                'date' => userdate($r->reviewedon, '%Y-%m-%d'),
            ])
            : '-';

        echo '<tr>';
        echo '<td class="small">' . userdate($r->timecreated, '%Y-%m-%d') . '</td>';
        echo '<td class="small">' . s($r->typelabel) . '</td>';
        echo '<td>' . s($r->submittername) . '</td>';
        echo '<td class="small text-muted">' . s($rolelabels[$r->role] ?? $r->role) . '</td>';
        echo '<td class="small">' . s($r->summary) . '</td>';
        echo '<td class="small" style="max-width:240px">'
            . s(shorten_text($r->reason ?? '', 160)) . '</td>';
        echo '<td>' . $statusbadge . '</td>';
        echo '<td class="small">' . $reviewer . '</td>';
        echo '<td class="text-nowrap">';

        if ($r->status === 'pending') {
            $formurl = new moodle_url($PAGE->url, [
                'filterstatus' => $filterstatus,
                'filtertype' => $filtertype,
                'filterrole' => $filterrole,
            ]);
            echo '<form method="post" action="' . $formurl->out(false) . '" class="d-inline">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="id" value="' . (int) $r->sourceid . '">';
            echo '<input type="hidden" name="source" value="' . s($r->source) . '">';

            // Class coverage needs an additional field: which teacher is
            // actually going to cover. We pre-select the submitter's
            // suggestion if one was given.
            if ($r->typecode === 'class_coverage') {
                // Pull the school's active faculty (excluding the requester) to
                // offer as candidates. This runs per pending row; it's fine at
                // the typical volume of pending requests.
                [$staffsql, $staffparams] = $scope->staff_sql('u.id', 'scand');
                $candidates = $DB->get_records_sql(
                    "SELECT u.id, u.firstname, u.lastname
                       FROM {user} u
                       JOIN {local_meetinghouse_hub_roster} ro ON ro.userid = u.id
                      WHERE u.id <> :rid AND ro.status = 'active' AND $staffsql
                   ORDER BY u.firstname ASC, u.lastname ASC",
                    ['rid' => $r->submitterid] + $staffparams
                );
                echo '<select name="coveredby" class="form-select form-select-sm mb-1" '
                    . 'style="width:200px" required>';
                echo '<option value="">' . get_string('reqrev_selectteacher', 'local_meetinghouse_hub') . '</option>';
                foreach ($candidates as $cand) {
                    $sel = ((int) $r->suggestedid === (int) $cand->id) ? ' selected' : '';
                    echo '<option value="' . (int) $cand->id . '"' . $sel . '>'
                        . s(trim($cand->firstname . ' ' . $cand->lastname)) . '</option>';
                }
                echo '</select>';
            }

            echo '<input type="text" name="reviewnotes" class="form-control form-control-sm d-inline-block mb-1" '
                . 'placeholder="' . s(get_string('reqrev_noteshint', 'local_meetinghouse_hub')) . '" '
                . 'aria-label="' . s(get_string('reqrev_noteshint', 'local_meetinghouse_hub')) . '" style="width:160px">';
            echo '<br>';
            echo '<button type="submit" name="action" value="approve" '
                . 'class="btn btn-sm btn-success me-1">' . get_string('approve', 'local_meetinghouse_hub') . '</button>';
            echo '<button type="submit" name="action" value="reject" '
                . 'class="btn btn-sm btn-outline-danger">' . get_string('reject', 'local_meetinghouse_hub') . '</button>';
            echo '</form>';
        } else {
            // Provide a deep link to the specialized review page for detail.
            $deepurl = null;
            if ($r->source === 'leave') {
                $deepurl = new moodle_url('/local/meetinghouse_hub/leave_review.php');
            } else if ($r->source === 'pd') {
                $deepurl = new moodle_url('/local/meetinghouse_hub/pd_review.php');
            } else if ($r->source === 'absence') {
                $deepurl = new moodle_url('/local/meetinghouse_transcript/absence_review.php');
            }
            if ($deepurl) {
                echo html_writer::link(
                    $deepurl,
                    get_string('reqrev_detail', 'local_meetinghouse_hub'),
                    ['class' => 'btn btn-sm btn-link']
                );
            }
        }

        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
