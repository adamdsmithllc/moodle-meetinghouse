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
 * Teacher absences: a manager records an approved absence with a cover teacher
 * for each teaching day, then edits, extends, shortens or cancels it.
 *
 * The rules are in classes/absence.php.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_hub\absence;
use local_meetinghouse_hub\school_scope;

require_once(__DIR__ . '/../../config.php');

require_login();
$context = context_system::instance();
// Checked as Leave review checks it: the teacher-page rule in staff_access
// lets any rostered teacher through.
require_capability('local/meetinghouse_hub:manage', $context);

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$view = optional_param('view', 'current', PARAM_ALPHA) === 'all' ? 'all' : 'current';

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/absences.php'));
$PAGE->set_context($context);
$PAGE->set_title(get_string('absences', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('absences', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$scope = school_scope::for_user();
$today = schedule_day::today();
$listurl = new moodle_url('/local/meetinghouse_hub/absences.php');
$editurl = fn(int $lid): moodle_url => new moodle_url('/local/meetinghouse_hub/absences.php', ['id' => $lid]);
$fail = function (moodle_url $url, string $msg): void {
    redirect($url, $msg, null, \core\output\notification::NOTIFY_ERROR);
};
$nameof = function (int $uid) use ($DB): string {
    $u = $DB->get_record('user', ['id' => $uid], 'id, ' . implode(', ', \core_user\fields::get_name_fields()));
    return $u ? fullname($u) : get_string('wb_unknownuser', 'local_meetinghouse_hub', $uid);
};
$dayfmt = fn(int $day): string => schedule_day::format($day, get_string('strftimedaydate', 'langconfig'));

// A leave id comes from the browser: one of another school's teachers is
// refused as foreign, and only an approved absence can be changed here.
$loadleave = function (int $lid) use ($DB, $scope, $listurl, $fail): stdClass {
    $leave = $DB->get_record('local_meetinghouse_hub_leave', ['id' => $lid]);
    if (!$leave || !$scope->can_see_staff((int) $leave->userid)) {
        $fail($listurl, $scope->foreign_message());
    }
    if ($leave->status !== 'approved') {
        $fail($listurl, get_string('abs_err_notapproved', 'local_meetinghouse_hub'));
    }
    return $leave;
};
// A form posts what it showed. When another manager has changed the absence
// since (its dates, type or note, or cancelled it), nothing is written and the
// page shows it as it now is.
// A browser sends a text area's line breaks as CRLF and drops a leading one, so
// notes are compared with their line breaks made alike and the ends trimmed.
$norm = fn(string $text): string => trim(str_replace(["\r\n", "\r"], "\n", $text));
$loadshown = function (int $lid, array $fields) use ($DB, $scope, $listurl, $editurl, $fail, $norm): stdClass {
    $leave = $DB->get_record('local_meetinghouse_hub_leave', ['id' => $lid]);
    if (!$leave || !$scope->can_see_staff((int) $leave->userid)) {
        $fail($listurl, $scope->foreign_message());
    }
    $stored = [
        'shownstart' => absence::ymd((int) $leave->startdate),
        'shownend' => absence::ymd((int) $leave->enddate),
        'showntype' => (string) $leave->leavetype,
        'shownnote' => (string) $leave->reason,
    ];
    $changed = $leave->status !== 'approved';
    foreach ($fields as $field) {
        $posted = optional_param($field, null, PARAM_RAW);
        $type = $field === 'shownnote' ? PARAM_TEXT : PARAM_ALPHANUMEXT;
        if ($posted === null || $norm(clean_param($posted, $type)) !== $norm(clean_param($stored[$field], $type))) {
            $changed = true;
        }
    }
    if ($changed) {
        $fail($leave->status === 'approved' ? $editurl($lid) : $listurl, get_string('abs_err_changed', 'local_meetinghouse_hub'));
    }
    return $leave;
};
// One notice per cover teacher and one to the absent teacher for each save.
$notifycovers = function (int $absentid, array $gained, array $lost, array $days, bool $tellabsent = true): void {
    \local_meetinghouse_hub\notify::absence_cover($absentid, $gained, $lost, $days, $tellabsent);
};
// Cover rows on days the teacher also teaches elsewhere stay when the absence
// shrinks or is cancelled; the notice names them.
$keptnote = fn(array $days): string => $days ? ' ' . get_string(
    'abs_keptelsewhere',
    'local_meetinghouse_hub',
    implode(', ', array_map($dayfmt, $days))
) : '';
// A posted cover for a day the teacher also teaches outside the viewer's
// schools is refused: that day's cover is a site administrator's to set.
$refuseelsewhere = function (stdClass $leave, array $covers, array $was) use ($scope, $editurl, $fail): void {
    $days = absence::teaching_days((int) $leave->userid, (int) $leave->startdate, (int) $leave->enddate, $scope);
    foreach ($covers as $day => $cid) {
        if (isset($days[(int) $day]) && $days[(int) $day]->elsewhere && (int) $cid !== (int) ($was[$day] ?? -1)) {
            $fail($editurl((int) $leave->id), get_string('abs_err_elsewhere', 'local_meetinghouse_hub'));
        }
    }
};
$elsewherenote = fn(int $n): string => $n ? ' ' . get_string('abs_elsewheredays', 'local_meetinghouse_hub', $n) : '';

if ($action === 'create') {
    require_sesskey();
    $userid = required_param('userid', PARAM_INT);
    $type = optional_param('leavetype', 'sick', PARAM_ALPHA);
    $start = absence::read_date(optional_param('startdate', '', PARAM_TEXT));
    $end = absence::read_date(optional_param('enddate', '', PARAM_TEXT));
    $coverid = optional_param('coverid', 0, PARAM_INT);
    $note = optional_param('note', '', PARAM_TEXT);
    $back = new moodle_url($listurl, ['userid' => $userid]);
    if (!$scope->can_see_staff($userid) || ($coverid && !$scope->can_see_staff($coverid))) {
        $fail($listurl, $scope->foreign_message());
    }
    $faculty = absence::staff($scope, false);
    $coverers = absence::staff($scope, true);
    if (!isset($faculty[$userid])) {
        $fail($listurl, get_string('abs_err_teacher', 'local_meetinghouse_hub'));
    }
    if (!in_array($type, absence::TYPES, true)) {
        $fail($back, get_string('abs_err_type', 'local_meetinghouse_hub'));
    }
    if ($coverid && ($coverid === $userid || !isset($coverers[$coverid]))) {
        $fail($back, get_string('abs_err_cover', 'local_meetinghouse_hub'));
    }
    $error = absence::check_dates($start, $end, $userid);
    if ($error !== null) {
        $fail($back, $error);
    }
    $tx = $DB->start_delegated_transaction();
    $made = absence::create($userid, $type, $start, $end, $note, $coverid, (int) $USER->id, $scope);
    $tx->allow_commit();
    $notifycovers($userid, $made['gained'], [], absence::teaching_days($userid, $start, $end, $scope));
    redirect(
        $editurl((int) $made['leave']->id),
        get_string('abs_recorded', 'local_meetinghouse_hub', (object) [
            'name' => s($nameof($userid)), 'days' => $made['days'], 'covered' => $made['covered'], 'kept' => $made['kept'],
        ]) . $elsewherenote($made['elsewhere']),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'save' && $id) {
    require_sesskey();
    $leave = $loadshown($id, ['showntype', 'shownstart', 'shownend', 'shownnote']);
    $uid = (int) $leave->userid;
    $type = optional_param('leavetype', $leave->leavetype, PARAM_ALPHA);
    $start = absence::read_date(optional_param('startdate', '', PARAM_TEXT));
    $end = absence::read_date(optional_param('enddate', '', PARAM_TEXT));
    $note = optional_param('note', '', PARAM_TEXT);
    $covers = optional_param_array('cover', [], PARAM_INT);
    $was = optional_param_array('was', [], PARAM_INT);
    if (!in_array($type, absence::TYPES, true)) {
        $fail($editurl($id), get_string('abs_err_type', 'local_meetinghouse_hub'));
    }
    $coverers = absence::staff($scope, true);
    $current = absence::covers($uid, (int) $leave->startdate, (int) $leave->enddate);
    foreach ($covers as $day => $cid) {
        $cid = (int) $cid;
        // A cover teacher shown because someone set them there stays allowed as it is.
        if (!$cid || (isset($current[(int) $day]) && (int) $current[(int) $day]->coveredby === $cid)) {
            continue;
        }
        if (!$scope->can_see_staff($cid)) {
            $fail($editurl($id), $scope->foreign_message());
        }
        if ($cid === $uid || !isset($coverers[$cid])) {
            $fail($editurl($id), get_string('abs_err_cover', 'local_meetinghouse_hub'));
        }
    }
    $refuseelsewhere($leave, $covers, $was);
    $error = absence::check_dates($start, $end, $uid, $id);
    if ($error !== null) {
        $fail($editurl($id), $error);
    }
    $datesmoved = $start !== (int) $leave->startdate || $end !== (int) $leave->enddate;
    $tx = $DB->start_delegated_transaction();
    $c = absence::save($leave, $type, $start, $end, $note, $covers, $was, $scope);
    $tx->allow_commit();
    $notifycovers($uid, $c['gained'], $c['lost'], absence::teaching_days($uid, $start, $end, $scope));

    $msg = get_string('abs_saved', 'local_meetinghouse_hub') . ' '
        . get_string('abs_savedcounts', 'local_meetinghouse_hub', (object) [
            'added' => $c['added'], 'changed' => $c['changed'], 'cleared' => $c['cleared'], 'removed' => $c['removed'],
        ]);
    if ($c['joined']) {
        $msg .= ' ' . get_string('abs_joined', 'local_meetinghouse_hub', (object) [
            'joined' => $c['joined'], 'covered' => $c['joinedcovered'], 'kept' => $c['joinedkept'],
            'none' => $c['joined'] - $c['joinedcovered'] - $c['joinedkept'],
        ]);
    }
    $msg .= $elsewherenote($c['elsewhere']) . $keptnote($c['keptelsewhere']);
    if ($c['stale']) {
        $msg .= ' ' . get_string('abs_stale', 'local_meetinghouse_hub', implode(', ', array_map($dayfmt, $c['stale'])));
    }
    redirect(
        $datesmoved || $c['stale'] ? $editurl($id) : $listurl,
        $msg,
        null,
        $c['stale'] ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'extend' && $id) {
    require_sesskey();
    $leave = $loadshown($id, ['shownstart', 'shownend']);
    $to = absence::read_date(optional_param('to', '', PARAM_TEXT));
    if ($to === null) {
        $fail($editurl($id), get_string('abs_err_dates', 'local_meetinghouse_hub'));
    }
    if ($to <= (int) $leave->enddate) {
        $fail($editurl($id), get_string('abs_err_extend', 'local_meetinghouse_hub', absence::ymd((int) $leave->enddate)));
    }
    $error = absence::check_dates((int) $leave->startdate, $to, (int) $leave->userid, $id);
    if ($error !== null) {
        $fail($editurl($id), $error);
    }
    $tx = $DB->start_delegated_transaction();
    $c = absence::save($leave, (string) $leave->leavetype, (int) $leave->startdate, $to, (string) $leave->reason, [], [], $scope);
    $tx->allow_commit();
    $notifycovers(
        (int) $leave->userid,
        $c['gained'],
        $c['lost'],
        absence::teaching_days((int) $leave->userid, (int) $leave->startdate, $to, $scope)
    );
    $msg = get_string('abs_extended', 'local_meetinghouse_hub', absence::ymd($to));
    if ($c['joined']) {
        $msg .= ' ' . get_string('abs_joined', 'local_meetinghouse_hub', (object) [
            'joined' => $c['joined'], 'covered' => $c['joinedcovered'], 'kept' => $c['joinedkept'],
            'none' => $c['joined'] - $c['joinedcovered'] - $c['joinedkept'],
        ]);
    }
    redirect($editurl($id), $msg . $elsewherenote($c['elsewhere']), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($action === 'cancel' && $id) {
    require_sesskey();
    $leave = $loadshown($id, ['shownstart', 'shownend']);
    $tx = $DB->start_delegated_transaction();
    $gone = absence::cancel($leave, $scope);
    $tx->allow_commit();
    $notifycovers((int) $leave->userid, [], $gone['lost'], [], false);
    redirect(
        $listurl,
        get_string('abs_cancelled', 'local_meetinghouse_hub', (object) [
            'name' => s($nameof((int) $leave->userid)), 'removed' => $gone['removed'],
        ]) . $keptnote($gone['kept']),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$editleave = $id ? $loadleave($id) : null;

echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

if ($editleave) {
    $page = new \local_meetinghouse_hub\output\absence_edit($editleave, $scope);
    echo $OUTPUT->render_from_template('local_meetinghouse_hub/absence_edit', $page->export_for_template($OUTPUT));
} else {
    $newuserid = optional_param('userid', 0, PARAM_INT);
    if ($newuserid && !$scope->can_see_staff($newuserid)) {
        echo $OUTPUT->notification($scope->foreign_message(), 'error');
        $newuserid = 0;
    }
    $page = new \local_meetinghouse_hub\output\absences_list($scope, $view, $newuserid, $today);
    echo $OUTPUT->render_from_template('local_meetinghouse_hub/absences_list', $page->export_for_template($OUTPUT));
}
$PAGE->requires->js_call_amd('local_meetinghouse_hub/absences', 'init');

echo $OUTPUT->footer();
