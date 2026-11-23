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
 * Faculty Roster: departments and statuses of every teacher.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/roster.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('roster_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('roster_title', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

// Schools are kept apart: a non-admin lists and edits the roster of their
// own school's staff only, and a viewer in no school gets nothing.
$scope = \local_meetinghouse_hub\school_scope::for_user();
[$staffsql, $staffparams] = $scope->staff_sql('u.id');

$statuses = [
    'active' => get_string('active', 'local_meetinghouse_hub'),
    'onleave' => get_string('onleave', 'local_meetinghouse_hub'),
    'former' => get_string('roster_status_former', 'local_meetinghouse_hub'),
    'candidate' => get_string('roster_status_candidate', 'local_meetinghouse_hub'),
];
$leavetypes = [
    'annual' => get_string('leavetype_annual', 'local_meetinghouse_hub'),
    'sick' => get_string('leavetype_sick', 'local_meetinghouse_hub'),
    'personal' => get_string('leavetype_personal', 'local_meetinghouse_hub'),
    'emergency' => get_string('leavetype_emergency', 'local_meetinghouse_hub'),
    'other' => get_string('leavetype_other', 'local_meetinghouse_hub'),
];

// Departments are whatever this tenant has entered on the roster so far.
$departments = [];
$existingdepts = $DB->get_fieldset_sql(
    "SELECT DISTINCT department FROM {local_meetinghouse_hub_roster} WHERE department <> '' ORDER BY department"
);
foreach ($existingdepts as $d) {
    if (!in_array($d, $departments)) {
        $departments[] = $d;
    }
}
sort($departments);

// Handle bulk save.
if ($action === 'bulksave' && confirm_sesskey()) {
    $depts = optional_param_array('dept', [], PARAM_TEXT);
    $statusvals = optional_param_array('stat', [], PARAM_ALPHA);

    $count = 0;
    $refused = 0;
    $withdrawn = [];
    foreach ($depts as $uid => $dept) {
        $uid = (int)$uid;
        if (!$scope->can_see_staff($uid)) {
            $refused++;
            continue;
        }
        $status = $statusvals[$uid] ?? 'active';
        if (!isset($statuses[$status])) {
            $status = 'active';
        }

        $existing = $DB->get_record('local_meetinghouse_hub_roster', ['userid' => $uid]);
        if ($existing) {
            $oldstatus = $existing->status;
            $existing->department = $dept;
            $existing->status = $status;
            $existing->timemodified = $now;
            $DB->update_record('local_meetinghouse_hub_roster', $existing);

            // If set to former, end all active schedule entries and close out
            // each class they were on. The rows end one second back because
            // closeout counts a row ending this second as still in force, which
            // would keep the role while two classes share a course.
            if ($status === 'former' && $oldstatus !== 'former') {
                $liveclassids = $DB->get_fieldset_sql(
                    "SELECT DISTINCT classid
                       FROM {local_meetinghouse_hub_schedule}
                      WHERE userid = :userid AND classid IS NOT NULL
                        AND (effectiveto IS NULL OR effectiveto > :now)",
                    ['userid' => $uid, 'now' => $now]
                );
                $DB->execute(
                    "UPDATE {local_meetinghouse_hub_schedule}
                        SET effectiveto = :ended, timemodified = :now2
                      WHERE userid = :userid AND (effectiveto IS NULL OR effectiveto > :now3)",
                    ['ended' => $now - 1, 'now2' => $now, 'userid' => $uid, 'now3' => $now]
                );
                foreach ($liveclassids as $classid) {
                    $withdrawn = array_merge(
                        $withdrawn,
                        \local_meetinghouse_hub\closeout::release($uid, (int) $classid)
                    );
                }
            }
        } else {
            $record = new stdClass();
            $record->userid = $uid;
            $record->department = $dept;
            $record->status = $status;
            $record->notes = '';
            $record->timecreated = $now;
            $record->timemodified = $now;
            $DB->insert_record('local_meetinghouse_hub_roster', $record);
        }
        $count++;
    }

    // A form holding rows of another school saves the viewer's own rows and
    // skips the rest, so the notice has to say both, not only the refusal.
    if ($refused && $count) {
        redirect(
            $PAGE->url,
            get_string(
                'roster_updatedskipped',
                'local_meetinghouse_hub',
                (object) ['count' => $count, 'refused' => $refused]
            ) . \local_meetinghouse_hub\closeout::notice($withdrawn),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    if ($refused) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    redirect(
        $PAGE->url,
        get_string('roster_updated', 'local_meetinghouse_hub', $count)
        . \local_meetinghouse_hub\closeout::notice($withdrawn),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// The roster lists the members of the staff cohort the core setting names.
$staffcohortname = \local_meetinghouse_core\staff_cohort::name();
$facultycohort = $DB->get_record('cohort', ['name' => $staffcohortname], '*', IGNORE_MULTIPLE);
$cohortmembers = [];
if ($facultycohort) {
    $namefields = \core_user\fields::for_name()->get_sql('u')->selects;
    $sql = "SELECT u.id, u.email, u.lastaccess $namefields
              FROM {user} u
              JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
             WHERE u.deleted = 0 AND $staffsql
          ORDER BY u.lastname, u.firstname";
    $cohortmembers = $DB->get_records_sql($sql, ['cohortid' => $facultycohort->id] + $staffparams);
}

// Get existing roster entries.
$rosterbyuser = [];
$rosterrecords = $DB->get_records('local_meetinghouse_hub_roster');
foreach ($rosterrecords as $r) {
    $rosterbyuser[$r->userid] = $r;
}

// Get approved leave for on-leave display.
$activeleave = [];
$leaverecs = $DB->get_records_sql(
    "SELECT * FROM {local_meetinghouse_hub_leave}
      WHERE status = 'approved' AND startdate <= :now AND enddate >= :now2",
    ['now' => $now, 'now2' => $now]
);
foreach ($leaverecs as $l) {
    $activeleave[$l->userid] = $l;
}

// Filters.
$filterdept = optional_param('dept_filter', '', PARAM_TEXT);
$filterstatus = optional_param('status_filter', 'active', PARAM_ALPHA);
$sort = optional_param('sort', 'name_asc', PARAM_ALPHANUMEXT);

echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

if (!$facultycohort) {
    echo $OUTPUT->notification(get_string('roster_nocohort', 'local_meetinghouse_hub', s($staffcohortname)), 'error');
    echo $OUTPUT->footer();
    die();
}

// Status filter tabs.
echo '<ul class="nav nav-tabs mb-3">';
$filtertabs = [
    'active' => get_string('active', 'local_meetinghouse_hub'),
    'onleave' => get_string('onleave', 'local_meetinghouse_hub'),
    'candidate' => get_string('roster_tab_candidates', 'local_meetinghouse_hub'),
    'former' => get_string('roster_status_former', 'local_meetinghouse_hub'),
    'all' => get_string('all', 'local_meetinghouse_hub'),
    'unassigned' => get_string('roster_tab_unassigned', 'local_meetinghouse_hub'),
];
foreach ($filtertabs as $fval => $flabel) {
    $active = ($filterstatus === $fval) ? ' active' : '';
    $url = new moodle_url($PAGE->url, ['status_filter' => $fval, 'dept_filter' => $filterdept, 'sort' => $sort]);
    echo '<li class="nav-item">' . html_writer::link($url, $flabel, ['class' => 'nav-link' . $active]) . '</li>';
}
echo '</ul>';

// Department filter.
echo '<div class="d-flex gap-3 mb-3 align-items-center">';
echo '<form method="get" class="d-inline-flex gap-2 align-items-center">';
echo '<input type="hidden" name="status_filter" value="' . s($filterstatus) . '">';
echo '<input type="hidden" name="sort" value="' . s($sort) . '">';
echo '<label class="form-label mb-0" for="roster-dept-filter">'
    . get_string('roster_departmentlabel', 'local_meetinghouse_hub') . '</label>';
echo '<select name="dept_filter" id="roster-dept-filter" class="form-select form-select-sm" style="width:auto">';
echo '<option value="">' . get_string('roster_alldepartments', 'local_meetinghouse_hub') . '</option>';
foreach ($departments as $d) {
    $sel = ($filterdept === $d) ? ' selected' : '';
    echo '<option value="' . s($d) . '"' . $sel . '>' . s($d) . '</option>';
}
echo '</select>';
// A plain button applies the filter, so the page needs no script for it.
echo '<button type="submit" class="btn btn-sm btn-secondary">'
    . get_string('filter', 'local_meetinghouse_hub') . '</button>';
echo '</form>';

// Count summary - based on current department filter.
$activecount = 0;
$onleavecount = 0;
$candidatecount = 0;
foreach ($cohortmembers as $u) {
    $r = $rosterbyuser[$u->id] ?? null;
    $dept = $r ? $r->department : '';
    if (!empty($filterdept) && $dept !== $filterdept) {
        continue;
    }
    $st = $r ? $r->status : 'unassigned';
    if ($st === 'active') {
        $activecount++;
    } else if ($st === 'onleave') {
        $onleavecount++;
    } else if ($st === 'candidate') {
        $candidatecount++;
    }
}
echo '<span class="text-muted small">';
echo get_string('roster_counts', 'local_meetinghouse_hub', (object) [
    'active' => $activecount, 'onleave' => $onleavecount, 'candidates' => $candidatecount,
]);
echo '</span>';
echo '</div>';

// Build display list.
$displaylist = [];
foreach ($cohortmembers as $u) {
    $roster = $rosterbyuser[$u->id] ?? null;
    $dept = $roster ? $roster->department : '';
    $status = $roster ? $roster->status : 'unassigned';

    if ($filterstatus === 'unassigned' && $roster) {
        continue;
    }
    if ($filterstatus !== 'all' && $filterstatus !== 'unassigned' && $status !== $filterstatus) {
        continue;
    }
    if (!empty($filterdept) && $dept !== $filterdept) {
        continue;
    }

    $displaylist[] = ['user' => $u, 'roster' => $roster];
}

// Sort.
usort($displaylist, function ($a, $b) use ($sort) {
    $ua = $a['user'];
    $ub = $b['user'];
    switch ($sort) {
        case 'name_desc':
            return strcmp($ub->lastname . $ub->firstname, $ua->lastname . $ua->firstname);
        case 'dept_asc':
            $da = $a['roster'] ? $a['roster']->department : '';
            $db = $b['roster'] ? $b['roster']->department : '';
            return strcmp($da, $db) ?: strcmp($ua->lastname, $ub->lastname);
        case 'dept_desc':
            $da = $a['roster'] ? $a['roster']->department : '';
            $db = $b['roster'] ? $b['roster']->department : '';
            return strcmp($db, $da) ?: strcmp($ua->lastname, $ub->lastname);
        default: // Sort name_asc.
            return strcmp($ua->lastname . $ua->firstname, $ub->lastname . $ub->firstname);
    }
});

// A column heading that sorts by its field, flipping direction on a second click.
$sortlink = function (string $field, string $label) use ($PAGE, $filterstatus, $filterdept, $sort): string {
    $dir = ($sort === $field . '_asc') ? 'desc' : 'asc';
    $url = new moodle_url($PAGE->url, [
        'status_filter' => $filterstatus, 'dept_filter' => $filterdept,
        'sort' => $field . '_' . $dir,
    ]);
    return html_writer::link($url, $label, ['class' => 'text-decoration-none']);
};

if (empty($displaylist)) {
    echo $OUTPUT->notification(get_string('roster_nomatch', 'local_meetinghouse_hub'), 'info');
} else {
    echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="bulksave">';

    echo '<table class="table table-striped table-sm">';
    echo '<thead><tr>';
    echo '<th>' . $sortlink('name', get_string('name', 'local_meetinghouse_hub')) . '</th>';
    echo '<th>' . get_string('email', 'local_meetinghouse_hub') . '</th>';
    echo '<th>' . $sortlink('dept', get_string('department', 'local_meetinghouse_hub')) . '</th>';
    echo '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>';
    echo '<th>' . get_string('roster_leave', 'local_meetinghouse_hub') . '</th>';
    echo '<th>' . get_string('roster_lastaccess', 'local_meetinghouse_hub') . '</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($displaylist as $item) {
        $u = $item['user'];
        $r = $item['roster'];
        $uid = (int) $u->id;
        $currentstatus = $r ? $r->status : 'active';
        $leave = $activeleave[$uid] ?? null;

        echo '<tr>';
        echo '<td>' . html_writer::link(new moodle_url('/user/profile.php', ['id' => $u->id]), s(fullname($u))) . '</td>';
        echo '<td class="small text-muted">' . s($u->email) . '</td>';

        // Department.
        echo '<td>';
        echo '<input type="text" name="dept[' . $uid . ']" class="form-control form-control-sm"'
            . ' list="dept-list" value="' . s($r ? $r->department : '') . '"'
            . ' placeholder="' . s(get_string('roster_departmenthint', 'local_meetinghouse_hub')) . '"'
            . ' aria-label="' . s(get_string('department', 'local_meetinghouse_hub')) . '" style="width:100px">';
        echo '</td>';

        // Status.
        echo '<td>';
        echo '<select name="stat[' . $uid . ']" class="form-select form-select-sm" style="width:auto"'
            . ' aria-label="' . s(get_string('status', 'local_meetinghouse_hub')) . '">';
        foreach ($statuses as $sval => $slabel) {
            $sel = ($currentstatus === $sval) ? ' selected' : '';
            echo '<option value="' . $sval . '"' . $sel . '>' . s($slabel) . '</option>';
        }
        echo '</select></td>';

        // Leave indicator.
        echo '<td>';
        if ($leave) {
            $leaverange = get_string('daterange', 'local_meetinghouse_hub', (object) [
                'from' => userdate($leave->startdate, '%Y-%m-%d'),
                'to' => userdate($leave->enddate, '%Y-%m-%d'),
            ]);
            echo '<span class="badge bg-warning text-dark" title="' . s($leaverange) . '">';
            echo s($leavetypes[$leave->leavetype] ?? $leave->leavetype) . '</span>';
        } else {
            echo '-';
        }
        echo '</td>';

        // Last access.
        echo '<td class="small text-muted">';
        echo $u->lastaccess ? userdate($u->lastaccess, '%Y-%m-%d %H:%M')
            : get_string('roster_never', 'local_meetinghouse_hub');
        echo '</td>';

        echo '</tr>';
    }

    echo '</tbody></table>';

    echo '<datalist id="dept-list">';
    foreach ($departments as $d) {
        echo '<option value="' . s($d) . '">';
    }
    echo '</datalist>';

    echo '<button type="submit" class="btn btn-primary">'
        . get_string('roster_saveall', 'local_meetinghouse_hub') . '</button>';
    echo '</form>';
}

echo html_writer::tag('p', get_string('roster_members', 'local_meetinghouse_hub', (object) [
    'count' => count($cohortmembers),
    'cohort' => format_string($facultycohort->name),
    'url' => (new moodle_url('/cohort/assign.php', ['id' => $facultycohort->id]))->out(),
]), ['class' => 'mt-3 text-muted small']);

echo $OUTPUT->footer();
