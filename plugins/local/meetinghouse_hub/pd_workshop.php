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
 * PD Workshops: create workshops and record who attended.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:reviewpd', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/pd_workshop.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('pdworkshop_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('pdworkshop_title', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

// Schools are kept apart: a non-admin offers, assigns, lists and deletes
// workshop entries for their own school's staff only. A workshop is a set
// of per-teacher PD rows sharing title, provider and date, so a school
// member's delete removes their school's rows of it and leaves the rest.
$scope = \local_meetinghouse_hub\school_scope::for_user();
[$staffsql, $staffparams] = $scope->staff_sql('u.id');
[$pdstaffsql, $pdstaffparams] = $scope->staff_sql('p.userid', 'pst');

// Active faculty come from the staff cohort the core setting names.
$facultycohort = $DB->get_record(
    'cohort',
    ['name' => \local_meetinghouse_core\staff_cohort::name()],
    '*',
    IGNORE_MULTIPLE
);
$faculty = [];
if ($facultycohort) {
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $sql = "SELECT DISTINCT u.id, $namefields
              FROM {user} u
              JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
         LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
             WHERE u.deleted = 0 AND (r.status IS NULL OR r.status = 'active')
               AND $staffsql
          ORDER BY u.lastname, u.firstname";
    $faculty = $DB->get_records_sql($sql, ['cohortid' => $facultycohort->id] + $staffparams);
}

// Handle create workshop and assign faculty.
if ($action === 'create' && confirm_sesskey()) {
    $title = required_param('title', PARAM_TEXT);
    $provider = required_param('provider', PARAM_TEXT);
    $hours = required_param('hours', PARAM_FLOAT);
    $startdate = required_param('startdate', PARAM_TEXT);
    $enddate = optional_param('enddate', '', PARAM_TEXT);
    $description = optional_param('description', '', PARAM_CLEANHTML);
    $assignees = optional_param_array('assignees', [], PARAM_INT);

    $start = strtotime($startdate);
    $end = !empty($enddate) ? strtotime($enddate) : $start;

    if (empty($assignees)) {
        redirect(
            $PAGE->url,
            get_string('pdworkshop_noassignees', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    foreach ($assignees as $uid) {
        if (!$scope->can_see_staff((int)$uid)) {
            redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
        }
    }

    // Create a PD entry for each assigned faculty member.
    $count = 0;
    foreach ($assignees as $uid) {
        $record = new stdClass();
        $record->userid = (int)$uid;
        $record->title = $title;
        $record->pdtype = 'workshop';
        $record->provider = $provider;
        $record->description = $description;
        $record->hours = $hours;
        $record->startdate = $start;
        $record->enddate = $end;
        // A workshop the office itself creates needs no second approval.
        $record->status = 'approved';
        $record->reviewedby = $USER->id;
        $record->reviewedon = $now;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $DB->insert_record('local_meetinghouse_hub_pd', $record);
        $count++;
    }

    redirect(
        $PAGE->url,
        get_string('pdworkshop_created', 'local_meetinghouse_hub', $count),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Delete a workshop (removes all PD entries with same title+startdate+provider created by admin).
if ($action === 'delete' && confirm_sesskey() && $id) {
    $pd = $DB->get_record('local_meetinghouse_hub_pd', ['id' => $id]);
    if (!$pd || !$scope->can_see_staff((int)$pd->userid)) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    // Delete all entries matching this workshop, within the school.
    $DB->delete_records_select(
        'local_meetinghouse_hub_pd',
        "title = :title AND startdate = :start AND provider = :provider AND pdtype = 'workshop'
         AND EXISTS (SELECT 1 FROM {user} u WHERE u.id = userid AND $staffsql)",
        ['title' => $pd->title, 'start' => $pd->startdate, 'provider' => $pd->provider] + $staffparams
    );
    redirect(
        $PAGE->url,
        get_string('pdworkshop_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

// Create workshop form.
echo html_writer::tag('h3', get_string('pdworkshop_create', 'local_meetinghouse_hub'));
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="create">';

echo '<div class="row g-3">';

echo '<div class="col-md-4">';
echo '<label class="form-label" for="pdw-title">' . get_string('pdworkshop_name', 'local_meetinghouse_hub') . ' *</label>';
echo '<input type="text" name="title" id="pdw-title" class="form-control" required placeholder="'
    . s(get_string('pdworkshop_namehint', 'local_meetinghouse_hub')) . '">';
echo '</div>';

echo '<div class="col-md-4">';
echo '<label class="form-label" for="pdw-provider">' . get_string('pdworkshop_host', 'local_meetinghouse_hub') . ' *</label>';
echo '<input type="text" name="provider" id="pdw-provider" class="form-control" required placeholder="'
    . s(get_string('pdworkshop_hosthint', 'local_meetinghouse_hub')) . '">';
echo '</div>';

echo '<div class="col-md-2">';
echo '<label class="form-label" for="pdw-hours">' . get_string('hours', 'local_meetinghouse_hub') . ' *</label>';
echo '<input type="number" name="hours" id="pdw-hours" class="form-control" step="0.25" min="0.25" required>';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label" for="pdw-start">' . get_string('startdate', 'local_meetinghouse_hub') . ' *</label>';
echo '<input type="date" name="startdate" id="pdw-start" class="form-control" required>';
echo '</div>';

echo '<div class="col-md-3">';
echo '<label class="form-label" for="pdw-end">' . get_string('enddate', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="enddate" id="pdw-end" class="form-control">';
echo '</div>';

echo '<div class="col-md-6">';
echo '<label class="form-label" for="pdw-description">' . get_string('description', 'local_meetinghouse_hub') . '</label>';
echo '<textarea name="description" id="pdw-description" class="form-control" rows="2"></textarea>';
echo '</div>';

// Faculty assignment - checkboxes.
echo '<div class="col-md-12">';
echo '<label class="form-label">' . get_string('pdworkshop_assign', 'local_meetinghouse_hub') . ' *</label>';
echo '<div class="border rounded p-2" style="max-height:200px; overflow-y:auto">';
echo '<div class="mb-2">';
echo '<a href="#" data-mh-check="1" data-mh-check-target=".assignee-cb" class="small">'
    . get_string('selectall', 'local_meetinghouse_hub') . '</a>';
echo ' | <a href="#" data-mh-check="0" data-mh-check-target=".assignee-cb" class="small">'
    . get_string('deselectall', 'local_meetinghouse_hub') . '</a>';
echo '</div>';
foreach ($faculty as $f) {
    echo '<div class="form-check">';
    echo '<input class="form-check-input assignee-cb" type="checkbox" name="assignees[]" value="' . (int) $f->id
        . '" id="fac' . (int) $f->id . '">';
    echo '<label class="form-check-label" for="fac' . (int) $f->id . '">' . s(fullname($f)) . '</label>';
    echo '</div>';
}
echo '</div></div>';

echo '<div class="col-12">';
echo '<button type="submit" class="btn btn-primary">'
    . get_string('pdworkshop_createassign', 'local_meetinghouse_hub') . '</button>';
echo '</div>';

echo '</div></form>';

// Recent workshops: one row per title, provider and dates. The lowest PD id
// of each set leads, so every row has a unique key and Delete has a handle.
echo html_writer::tag('h3', get_string('pdworkshop_recent', 'local_meetinghouse_hub'));
$sql = "SELECT MIN(p.id) AS firstid, p.title, p.provider, p.startdate, p.enddate, p.hours,
               COUNT(1) AS attendees
          FROM {local_meetinghouse_hub_pd} p
         WHERE p.pdtype = 'workshop' AND p.reviewedby IS NOT NULL AND $pdstaffsql
      GROUP BY p.title, p.provider, p.startdate, p.enddate, p.hours
      ORDER BY p.startdate DESC";
$workshops = $DB->get_records_sql($sql, $pdstaffparams, 0, 20);

if (empty($workshops)) {
    echo html_writer::tag('p', get_string('pdworkshop_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
} else {
    echo '<table class="table table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('pdworkshop_workshop', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('pdworkshop_hostshort', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('hours', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('pdworkshop_attendees', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('actions', 'local_meetinghouse_hub') . '</th>'
        . '</tr></thead>';
    echo '<tbody>';
    foreach ($workshops as $w) {
        echo '<tr>';
        echo '<td>' . format_string($w->title) . '</td>';
        echo '<td>' . format_string($w->provider) . '</td>';
        echo '<td>';
        if ($w->enddate && $w->enddate != $w->startdate) {
            echo get_string('daterange', 'local_meetinghouse_hub', (object) [
                'from' => userdate($w->startdate, '%Y-%m-%d'),
                'to' => userdate($w->enddate, '%Y-%m-%d'),
            ]);
        } else {
            echo userdate($w->startdate, '%Y-%m-%d');
        }
        echo '</td>';
        echo '<td>' . number_format((float)$w->hours, 1) . '</td>';
        echo '<td>' . (int) $w->attendees . '</td>';
        echo '<td>';
        $delurl = new moodle_url($PAGE->url, [
            'action' => 'delete', 'id' => $w->firstid, 'sesskey' => sesskey(),
        ]);
        echo $OUTPUT->action_link(
            $delurl,
            get_string('delete', 'local_meetinghouse_hub'),
            new confirm_action(get_string('pdworkshop_deleteconfirm', 'local_meetinghouse_hub')),
            ['class' => 'btn btn-sm btn-outline-danger']
        );
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
