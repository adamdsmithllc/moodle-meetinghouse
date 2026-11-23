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
 * Professional development review: managers approve or reject logged PD.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:reviewpd', context_system::instance());
require_once(__DIR__ . '/lib.php');
$scope = \local_meetinghouse_hub\school_scope::for_user();

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/pd_review.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('pd', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('pd_reviewheading', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

if (($action === 'approve' || $action === 'reject') && confirm_sesskey() && $id) {
    $pd = $DB->get_record('local_meetinghouse_hub_pd', ['id' => $id], '*', MUST_EXIST);
    if (!$scope->can_see_staff((int) $pd->userid)) {
        throw new dml_missing_record_exception('local_meetinghouse_hub_pd', '', ['id' => $id]);
    }
    $pd->status = ($action === 'approve') ? 'approved' : 'rejected';
    $pd->reviewedby = $USER->id;
    $pd->reviewedon = $now;
    $pd->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_pd', $pd);
    \local_meetinghouse_hub\notify::decision((int) $pd->userid, 'pd', $action === 'approve');
    $msg = ($action === 'approve')
        ? get_string('pdapproved', 'local_meetinghouse_hub')
        : get_string('pdrejected', 'local_meetinghouse_hub');
    redirect($PAGE->url, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

$filter = optional_param('filter', 'pending', PARAM_ALPHA);

[$staffsql, $params] = $scope->staff_sql('p.userid');
$where = "WHERE $staffsql";
if ($filter === 'pending') {
    $where .= ' AND p.status = :status';
    $params['status'] = 'pending';
} else if ($filter === 'approved') {
    $where .= ' AND p.status = :status';
    $params['status'] = 'approved';
} else if ($filter === 'rejected') {
    $where .= ' AND p.status = :status';
    $params['status'] = 'rejected';
}

$namefields = \core_user\fields::for_name()->get_sql('u')->selects;
$sql = "SELECT p.* $namefields
          FROM {local_meetinghouse_hub_pd} p
          JOIN {user} u ON u.id = p.userid
          $where
      ORDER BY p.timecreated DESC";
$records = $DB->get_records_sql($sql, $params);

$pdtypes = [
    'workshop' => get_string('pdtype_workshop', 'local_meetinghouse_hub'),
    'course' => get_string('pdtype_course', 'local_meetinghouse_hub'),
    'conference' => get_string('pdtype_conference', 'local_meetinghouse_hub'),
    'selfstudy' => get_string('pdtype_selfstudy', 'local_meetinghouse_hub'),
    'webinar' => get_string('pdtype_webinar', 'local_meetinghouse_hub'),
    'other' => get_string('pdtype_other', 'local_meetinghouse_hub'),
];
$statuslabels = [
    'pending' => get_string('pending', 'local_meetinghouse_hub'),
    'approved' => get_string('approved', 'local_meetinghouse_hub'),
    'rejected' => get_string('rejected', 'local_meetinghouse_hub'),
];
$statusbadge = [
    'pending' => 'bg-warning text-dark',
    'approved' => 'bg-success',
    'rejected' => 'bg-danger',
];

echo $OUTPUT->header();

// Workshop creation link.
echo '<div class="mb-3">';
echo html_writer::link(
    new moodle_url('/local/meetinghouse_hub/pd_workshop.php'),
    get_string('pd_createworkshop', 'local_meetinghouse_hub'),
    ['class' => 'btn btn-primary']
);
echo '</div>';

// Filter tabs.
$filters = $statuslabels + ['all' => get_string('all', 'local_meetinghouse_hub')];
echo '<ul class="nav nav-tabs mb-3">';
foreach ($filters as $fval => $flabel) {
    $active = ($filter === $fval) ? ' active' : '';
    $url = new moodle_url($PAGE->url, ['filter' => $fval]);
    echo '<li class="nav-item">' . html_writer::link($url, $flabel, ['class' => 'nav-link' . $active]) . '</li>';
}
echo '</ul>';

if (empty($records)) {
    echo $OUTPUT->notification(get_string('pd_nonefound', 'local_meetinghouse_hub'), 'info');
} else {
    echo '<table class="table table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('teacher', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('title', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('pdtype', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('hours', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('actions', 'local_meetinghouse_hub') . '</th>'
        . '</tr></thead>';
    echo '<tbody>';
    foreach ($records as $pd) {
        echo '<tr>';
        echo '<td>' . s(fullname($pd)) . '</td>';
        echo '<td>' . format_string($pd->title) . '</td>';
        echo '<td>' . s($pdtypes[$pd->pdtype] ?? $pd->pdtype) . '</td>';
        echo '<td>' . number_format((float)$pd->hours, 1) . '</td>';
        echo '<td>' . userdate($pd->startdate, '%Y-%m-%d') . '</td>';
        echo '<td><span class="badge ' . ($statusbadge[$pd->status] ?? 'bg-secondary') . '">';
        echo s($statuslabels[$pd->status] ?? $pd->status) . '</span></td>';
        echo '<td>';
        if ($pd->status === 'pending') {
            $approveurl = new moodle_url($PAGE->url, [
                'action' => 'approve', 'id' => $pd->id, 'sesskey' => sesskey(), 'filter' => $filter,
            ]);
            $rejecturl = new moodle_url($PAGE->url, [
                'action' => 'reject', 'id' => $pd->id, 'sesskey' => sesskey(), 'filter' => $filter,
            ]);
            echo html_writer::link(
                $approveurl,
                get_string('approve', 'local_meetinghouse_hub'),
                ['class' => 'btn btn-sm btn-success']
            ) . ' ';
            echo $OUTPUT->action_link(
                $rejecturl,
                get_string('reject', 'local_meetinghouse_hub'),
                new confirm_action(get_string('pd_rejectconfirm', 'local_meetinghouse_hub')),
                ['class' => 'btn btn-sm btn-danger']
            );
        }
        if ($pd->certfileid && ($certurl = local_meetinghouse_hub_certificate_url((int) $pd->certfileid))) {
            echo ' ' . html_writer::link(
                $certurl,
                get_string('certificate', 'local_meetinghouse_hub'),
                ['class' => 'btn btn-sm btn-outline-secondary']
            );
        }
        // The address was typed by the teacher, so it is cleaned again on the way out.
        $externalurl = clean_param((string) $pd->externalurl, PARAM_URL);
        if ($externalurl !== '') {
            echo ' ' . html_writer::link(
                $externalurl,
                get_string('link', 'local_meetinghouse_hub'),
                ['target' => '_blank', 'rel' => 'noopener', 'class' => 'btn btn-sm btn-outline-secondary']
            );
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
