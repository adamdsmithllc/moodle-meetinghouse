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
 * Teacher Profiles - bulk edit employee IDs and join dates.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();

// Privacy: bulk edit is for managers of appraisals; teachers see their own via profile or appraisal.
access::require_can(access::MANAGEAPPRAISALS);

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/teacher_profiles.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('tp_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('tp_heading', 'block_meetinghouse_admin'));

// The page works cohort by cohort, so a school with no cohort has nothing here.
school::stop_if_empty();

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
// Another school's cohort answers like one that does not exist: no members.
$cohortvisible = !school::is_scoped() || \local_meetinghouse_transcript\school_scope::can_see_cohort($cohortid);

// Handle save.
if ($action === 'save' && confirm_sesskey()) {
    $userids = optional_param_array('userids', [], PARAM_INT);
    $empids = optional_param_array('employee_ids', [], PARAM_TEXT);
    $joindates = optional_param_array('join_dates', [], PARAM_TEXT);
    $now = time();
    $count = 0;

    // The ids come back from the form, so each is held to the school here: a
    // person outside it is refused like one that does not exist.
    $allowed = array_flip(school::filter_people($userids));
    $refused = 0;

    foreach ($userids as $idx => $uid) {
        if (school::is_scoped() && !isset($allowed[(int) $uid])) {
            $refused++;
            continue;
        }
        $empid = trim($empids[$idx] ?? '');
        $jd = !empty($joindates[$idx]) ? strtotime($joindates[$idx]) : 0;

        $existing = $DB->get_record('block_meetinghouse_admin_teacher_profiles', ['userid' => $uid]);
        if ($existing) {
            $existing->employee_id = $empid;
            $existing->join_date = $jd;
            $existing->timemodified = $now;
            $DB->update_record('block_meetinghouse_admin_teacher_profiles', $existing);
        } else {
            $DB->insert_record('block_meetinghouse_admin_teacher_profiles', (object) [
                'userid' => $uid,
                'employee_id' => $empid,
                'join_date' => $jd,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
        $count++;
    }

    \core\notification::success(get_string('tp_updated', 'block_meetinghouse_admin', $count));
    if ($refused) {
        \core\notification::warning(get_string('tp_refused', 'block_meetinghouse_admin', $refused));
    }
    redirect(new moodle_url('/blocks/meetinghouse_admin/teacher_profiles.php', ['cohortid' => $cohortid]));
}

echo $OUTPUT->header();

// Cohort selector.
$allcohorts = \local_meetinghouse_transcript\school_scope::cohorts();

echo '<div class="card mb-4"><div class="card-body">';
echo '<form method="get" class="row g-3 align-items-end">';
echo '<div class="col-md-6">';
echo '<label class="form-label fw-bold" for="mh-tp-cohort">' . get_string('tp_cohort', 'block_meetinghouse_admin') . '</label>';
echo '<select name="cohortid" id="mh-tp-cohort" class="form-select">';
echo '<option value="">' . get_string('appraisal_select_cohort', 'block_meetinghouse_admin') . '</option>';
foreach ($allcohorts as $c) {
    $membercount = $DB->count_records('cohort_members', ['cohortid' => $c->id]);
    $sel = ($cohortid == $c->id) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $sel . '>' . get_string('appraisal_cohort_option', 'block_meetinghouse_admin', [
        'name' => format_string($c->name, true, ['context' => $syscontext]),
        'count' => $membercount,
    ]) . '</option>';
}
echo '</select></div>';
echo '<div class="col-md-6"><button type="submit" class="btn btn-primary">' . get_string('obs_load', 'block_meetinghouse_admin')
    . '</button></div>';
echo '</form>';
echo '</div></div>';

if (!$cohortid) {
    echo '<p class="text-muted">' . get_string('tp_select_prompt', 'block_meetinghouse_admin') . '</p>';
    echo $OUTPUT->footer();
    exit;
}

// Get cohort members.
$members = !$cohortvisible ? [] : $DB->get_records_sql(
    "SELECT u.id, u.firstname, u.lastname, u.email
       FROM {user} u
       JOIN {cohort_members} cm ON cm.userid = u.id
      WHERE cm.cohortid = :cid AND u.deleted = 0
   ORDER BY u.lastname, u.firstname",
    ['cid' => $cohortid]
);

if (empty($members)) {
    echo '<div class="alert alert-warning">' . get_string('tp_no_members', 'block_meetinghouse_admin') . '</div>';
    echo $OUTPUT->footer();
    exit;
}

// Load existing profiles.
$uids = array_keys($members);
[$insql, $params] = $DB->get_in_or_equal($uids, SQL_PARAMS_NAMED);
$profiles = $DB->get_records_select(
    'block_meetinghouse_admin_teacher_profiles',
    "userid {$insql}",
    $params,
    '',
    'userid, employee_id, join_date'
);

$cohort = $DB->get_record('cohort', ['id' => $cohortid]);
echo '<h4>' . get_string('tp_cohort_heading', 'block_meetinghouse_admin', [
    'cohort' => format_string($cohort->name, true, ['context' => $syscontext]),
    'count' => count($members),
]) . '</h4>';

echo '<form method="post" action="">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="save">';
echo '<input type="hidden" name="cohortid" value="' . $cohortid . '">';

echo '<table class="table table-striped">';
echo '<thead><tr><th>' . get_string('name') . '</th><th>' . get_string('email') . '</th>'
    . '<th>' . get_string('tp_employee_id', 'block_meetinghouse_admin') . '</th><th>'
    . get_string('tp_join_date', 'block_meetinghouse_admin') . '</th></tr></thead>';
echo '<tbody>';

$idx = 0;
foreach ($members as $m) {
    $p = $profiles[$m->id] ?? null;
    $empid = $p->employee_id ?? '';
    $jdval = ($p && !empty($p->join_date)) ? date('Y-m-d', $p->join_date) : '';

    echo '<tr>';
    echo '<td><a href="' . (new moodle_url('/user/profile.php', ['id' => $m->id]))->out(false) . '">'
        . s($m->lastname . ', ' . $m->firstname) . '</a>';
    echo '<input type="hidden" name="userids[' . $idx . ']" value="' . $m->id . '">';
    echo '</td>';
    echo '<td class="text-muted small">' . s($m->email) . '</td>';
    echo '<td><input type="text" name="employee_ids[' . $idx . ']" class="form-control form-control-sm" '
        . 'value="' . s($empid) . '" placeholder="' . s(get_string('tp_employee_placeholder', 'block_meetinghouse_admin'))
        . '" aria-label="' . s(get_string('tp_employee_id', 'block_meetinghouse_admin')) . '"></td>';
    echo '<td><input type="date" name="join_dates[' . $idx . ']" class="form-control form-control-sm" '
        . 'value="' . $jdval . '" aria-label="' . s(get_string('tp_join_date', 'block_meetinghouse_admin')) . '"></td>';
    echo '</tr>';
    $idx++;
}

echo '</tbody></table>';
echo '<button type="submit" class="btn btn-success btn-lg">' . get_string('tp_save_all', 'block_meetinghouse_admin') . '</button>';
echo '</form>';

echo $OUTPUT->footer();
