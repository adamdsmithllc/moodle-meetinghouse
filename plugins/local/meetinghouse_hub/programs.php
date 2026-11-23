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
 * Client and Program Management.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHANUMEXT);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/programs.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('programs_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('programs_title', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();
$programstatuses = [
    'active' => get_string('programstatus_active', 'local_meetinghouse_hub'),
    'upcoming' => get_string('programstatus_upcoming', 'local_meetinghouse_hub'),
    'onhold' => get_string('programstatus_onhold', 'local_meetinghouse_hub'),
    'completed' => get_string('programstatus_completed', 'local_meetinghouse_hub'),
];
$statusbadges = ['active' => 'bg-success', 'upcoming' => 'bg-info text-dark', 'onhold' => 'bg-warning text-dark',
    'completed' => 'bg-secondary'];

// Schools are kept apart. A program is seen through its cohort. A branch
// carries the school that owns it and its clients and portfolios follow it;
// 0 is shared, which every school sees and files programs under but only a
// site admin changes. A program with no cohort is seen by its creator and by
// the school that owns its client's branch.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$noschool = !$scope->sees_all() && !$scope->tenant_ids();
$branches = $scope->branches();
$branchfilter = optional_param('branch', 0, PARAM_INT);
if ($branchfilter && !isset($branches[$branchfilter])) {
    $branchfilter = 0;
}
$redir = new moodle_url('/local/meetinghouse_hub/programs.php', ['branch' => $branchfilter]);
$cohorts = $scope->cohorts();
$requireprogram = function (int $programid) use ($scope, $DB, $USER, $redir): void {
    $program = $DB->get_record('local_meetinghouse_hub_programs', ['id' => $programid]);
    $ok = $program && ($program->cohortid
        ? $scope->can_see_cohort((int)$program->cohortid)
        : ($scope->sees_all() || $scope->can_edit_client((int)$program->clientid)
            // The creator keeps it only while it is under a shared branch: once
            // they move school, another school's client is no longer theirs.
            || ((int)$program->createdby === (int)$USER->id
                && $scope->can_see_client((int)$program->clientid))));
    if (!$ok) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
};
// Refuses, with the reason, a change to a row the viewer may not change.
// Another school's id answers like one that does not exist.
$requireeditable = function (bool $cansee, bool $canedit) use ($scope, $redir): void {
    if (!$cansee) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (!$canedit) {
        redirect($redir, $scope->shared_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
};

// The page itself prints the notice for a viewer in no school.
if ($action !== '' && $noschool) {
    redirect($redir);
}

// IDs of cohorts flagged as mock.
$mockcohortids = [];
if ($DB->get_manager()->table_exists('local_meetinghouse_hub_cohort_mock')) {
    $mockcohortids = array_flip($DB->get_fieldset_sql(
        "SELECT cohortid FROM {local_meetinghouse_hub_cohort_mock}"
    ));
}

// Branch actions.
if ($action === 'addbranch' && confirm_sesskey()) {
    $owner = $scope->new_owner(optional_param('tenantid', 0, PARAM_INT));
    if ($owner === null) {
        redirect(
            $redir,
            get_string('school_unknown', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $record = new stdClass();
    $record->name = core_text::substr(trim(required_param('branchname', PARAM_TEXT)), 0, 100);
    $record->shortname = core_text::substr(trim(required_param('branchshort', PARAM_TEXT)), 0, 20);
    $record->description = null;
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_branches');
    $record->tenantid = $owner;
    $DB->insert_record('local_meetinghouse_hub_branches', $record);
    redirect(
        $redir,
        get_string('branch_added', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'deletebranch' && confirm_sesskey() && $id) {
    $requireeditable($scope->can_see_branch($id), $scope->can_edit_branch($id));
    // Every client counts here, not only the viewer's: a client of another
    // school under a shared branch would otherwise lose its parent.
    if ($DB->record_exists('local_meetinghouse_hub_clients', ['branchid' => $id])) {
        redirect(
            $redir,
            get_string('branch_hasclients', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($DB->record_exists('local_meetinghouse_hub_classes', ['branchid' => $id])) {
        redirect(
            $redir,
            get_string('branch_inuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_branches', ['id' => $id]);
    redirect(
        new moodle_url('/local/meetinghouse_hub/programs.php'),
        get_string('branch_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Moving a branch between schools moves every client and portfolio under
// it, so it is the site admin's call alone.
if ($action === 'setbranchschool' && confirm_sesskey() && $id) {
    if (!$scope->sees_all() || !$DB->record_exists('local_meetinghouse_hub_branches', ['id' => $id])) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $owner = $scope->new_owner(required_param('tenantid', PARAM_INT));
    if ($owner === null) {
        redirect(
            $redir,
            get_string('school_unknown', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->set_field('local_meetinghouse_hub_branches', 'tenantid', $owner, ['id' => $id]);
    redirect(
        $redir,
        get_string('school_saved', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Client actions.
if ($action === 'addclient' && confirm_sesskey()) {
    $record = new stdClass();
    $record->branchid = required_param('branchid', PARAM_INT);
    $requireeditable($scope->can_see_branch((int)$record->branchid), $scope->can_edit_branch((int)$record->branchid));
    $record->name = required_param('clientname', PARAM_TEXT);
    $record->shortname = optional_param('clientshort', '', PARAM_TEXT);
    $record->contactname = optional_param('contactname', '', PARAM_TEXT);
    $record->contactemail = optional_param('contactemail', '', PARAM_TEXT);
    $record->ismock = optional_param('ismock', 0, PARAM_INT) ? 1 : 0;
    $record->notes = '';
    $record->timecreated = $now;
    $record->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_clients', $record);
    redirect(
        $redir,
        get_string('client_added', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'toggleclientmock' && confirm_sesskey() && $id) {
    $requireeditable($scope->can_see_client($id), $scope->can_edit_client($id));
    $cli = $DB->get_record('local_meetinghouse_hub_clients', ['id' => $id], '*', MUST_EXIST);
    $cli->ismock = empty($cli->ismock) ? 1 : 0;
    $cli->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_clients', $cli);
    $msg = get_string($cli->ismock ? 'client_markedmock' : 'client_mockremoved', 'local_meetinghouse_hub');
    redirect($redir, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Toggle a cohort's mock status. Presence in local_meetinghouse_hub_cohort_mock
// = mock; absence = not mock.
if ($action === 'togglecohortmock' && confirm_sesskey() && $id) {
    if (!$scope->can_see_cohort($id)) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $existing = $DB->get_record('local_meetinghouse_hub_cohort_mock', ['cohortid' => $id]);
    if ($existing) {
        $DB->delete_records('local_meetinghouse_hub_cohort_mock', ['id' => $existing->id]);
        $msg = get_string('cohort_mockremoved', 'local_meetinghouse_hub');
    } else {
        $DB->insert_record('local_meetinghouse_hub_cohort_mock', (object)[
            'cohortid' => $id,
            'timemodified' => $now,
        ]);
        $msg = get_string('cohort_markedmock', 'local_meetinghouse_hub');
    }
    redirect($redir, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($action === 'deleteclient' && confirm_sesskey() && $id) {
    $requireeditable($scope->can_see_client($id), $scope->can_edit_client($id));
    if ($DB->count_records('local_meetinghouse_hub_portfolios', ['clientid' => $id]) > 0) {
        redirect(
            $redir,
            get_string('client_hasportfolios', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_clients', ['id' => $id]);
    redirect(
        $redir,
        get_string('client_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Portfolio actions.
if ($action === 'addportfolio' && confirm_sesskey()) {
    $record = new stdClass();
    $record->clientid = required_param('clientid', PARAM_INT);
    $requireeditable($scope->can_see_client((int)$record->clientid), $scope->can_edit_client((int)$record->clientid));
    $record->name = required_param('portfolioname', PARAM_TEXT);
    $record->shortname = optional_param('portfolioshort', '', PARAM_TEXT);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_portfolios', ['clientid' => $record->clientid]);
    $record->timecreated = $now;
    $record->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_portfolios', $record);
    redirect(
        $redir,
        get_string('portfolio_added', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'deleteportfolio' && confirm_sesskey() && $id) {
    $requireeditable($scope->can_see_portfolio($id), $scope->can_edit_portfolio($id));
    if ($DB->count_records('local_meetinghouse_hub_programs', ['portfolioid' => $id]) > 0) {
        redirect(
            $redir,
            get_string('portfolio_hasprograms', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_portfolios', ['id' => $id]);
    redirect(
        $redir,
        get_string('portfolio_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Program actions.
if ($action === 'addprogram' && confirm_sesskey()) {
    $record = new stdClass();
    $record->clientid = required_param('clientid', PARAM_INT);
    $record->portfolioid = required_param('portfolioid', PARAM_INT);
    // Any school files programs under a client it can see, shared ones
    // included, but only into a portfolio of that same client.
    if (!$scope->can_see_client((int)$record->clientid)) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (!$scope->can_see_portfolio((int)$record->portfolioid, (int)$record->clientid)) {
        redirect(
            $redir,
            get_string('portfolio_wrongclient', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $record->name = required_param('programname', PARAM_TEXT);
    $record->cohortid = optional_param('cohortid', 0, PARAM_INT) ?: null;
    if ($record->cohortid && !$scope->can_see_cohort((int)$record->cohortid)) {
        redirect($redir, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $record->status = optional_param('programstatus', 'active', PARAM_ALPHA);
    $startdate = optional_param('startdate', '', PARAM_TEXT);
    $enddate = optional_param('enddate', '', PARAM_TEXT);
    $record->startdate = !empty($startdate) ? strtotime($startdate) : null;
    $record->enddate = !empty($enddate) ? strtotime($enddate) : null;
    $record->notes = '';
    $record->createdby = $USER->id;
    $record->timecreated = $now;
    $record->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_programs', $record);
    redirect(
        $redir,
        get_string('program_added', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'setstatus' && confirm_sesskey() && $id) {
    $requireprogram($id);
    $newstatus = required_param('status', PARAM_ALPHA);
    if (isset($programstatuses[$newstatus])) {
        $DB->set_field('local_meetinghouse_hub_programs', 'status', $newstatus, ['id' => $id]);
        $DB->set_field('local_meetinghouse_hub_programs', 'timemodified', $now, ['id' => $id]);
    }
    redirect(
        $redir,
        get_string('program_statusupdated', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'deleteprogram' && confirm_sesskey() && $id) {
    $requireprogram($id);
    $DB->delete_records('local_meetinghouse_hub_programs', ['id' => $id]);
    redirect(
        $redir,
        get_string('program_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();

// A school with no cohorts yet still sets up its branches and clients, so
// the page stops only for a viewer in no school at all.
if ($noschool) {
    echo $OUTPUT->notification($scope->noschool_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

$schooloptions = $scope->school_options();

// Branches come before Add Client because a client can be filed only
// under a branch the viewer may change, so a school adds its own here first.
echo '<h3>' . get_string('branches', 'local_meetinghouse_hub') . '</h3>';
if ($branches) {
    $clientcounts = $DB->get_records_sql_menu(
        "SELECT branchid, COUNT(1) FROM {local_meetinghouse_hub_clients} GROUP BY branchid"
    );
    echo '<table class="table table-sm mb-2"><tbody>';
    foreach ($branches as $b) {
        $bowner = (int)$b->tenantid;
        echo '<tr><td>' . format_string($b->name) . ' <small class="text-muted">(' . s($b->shortname) . ')</small>';
        if ($schooloptions) {
            echo ' <span class="badge ' . ($bowner ? 'bg-info text-dark' : 'bg-secondary') . '">'
                . s($scope->owner_label($bowner)) . '</span>';
        }
        $nclients = (int)($clientcounts[$b->id] ?? 0);
        echo '</td><td class="small text-muted">' . ($nclients === 1
            ? get_string('branch_clientcountone', 'local_meetinghouse_hub')
            : get_string('branch_clientcount', 'local_meetinghouse_hub', $nclients)) . '</td>';
        echo '<td class="text-end">';
        if ($scope->sees_all() && $schooloptions) {
            echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="d-inline-flex gap-1 align-items-center me-1">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="setbranchschool">';
            echo '<input type="hidden" name="id" value="' . (int)$b->id . '">';
            echo '<input type="hidden" name="branch" value="' . $branchfilter . '">';
            echo '<label class="visually-hidden" for="branchschool' . (int)$b->id . '">'
                . get_string('school', 'local_meetinghouse_hub') . '</label>';
            echo '<select name="tenantid" id="branchschool' . (int)$b->id
                . '" class="form-select form-select-sm" style="width:auto">';
            foreach ($schooloptions as $sid => $sname) {
                $sel = ((int)$sid === $bowner) ? ' selected' : '';
                echo '<option value="' . (int)$sid . '"' . $sel . '>' . s($sname) . '</option>';
            }
            echo '</select>';
            echo '<button type="submit" class="btn btn-sm btn-outline-primary">'
                . get_string('school_save', 'local_meetinghouse_hub') . '</button>';
            echo '</form>';
        }
        if ($scope->can_edit_owner($bowner)) {
            $delurl = new moodle_url($PAGE->url, ['action' => 'deletebranch', 'id' => $b->id, 'sesskey' => sesskey()]);
            echo $OUTPUT->action_link(
                $delurl,
                get_string('delete', 'local_meetinghouse_hub'),
                new confirm_action(get_string('branch_deleteconfirm', 'local_meetinghouse_hub')),
                ['class' => 'btn btn-sm btn-outline-danger']
            );
        } else {
            echo '<span class="small text-muted">' . get_string('school_sharedhelp', 'local_meetinghouse_hub') . '</span>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="addbranch">';
echo '<input type="hidden" name="branch" value="' . $branchfilter . '">';
echo '<div class="row g-2 align-items-end">';
echo '<div class="col-auto"><label class="form-label" for="new-branch-name">'
    . get_string('branch_name', 'local_meetinghouse_hub') . '</label>';
echo '<input type="text" name="branchname" id="new-branch-name" class="form-control" maxlength="100" required></div>';
echo '<div class="col-auto"><label class="form-label" for="new-branch-short">'
    . get_string('branch_shortname', 'local_meetinghouse_hub') . '</label>';
echo '<input type="text" name="branchshort" id="new-branch-short" class="form-control" maxlength="20" required></div>';
// A member of one school has no choice to make: the branch is theirs.
if (count($schooloptions) > 1) {
    echo '<div class="col-auto"><label class="form-label" for="new-branch-school">'
        . get_string('school', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="tenantid" id="new-branch-school" class="form-select">';
    foreach ($schooloptions as $sid => $sname) {
        echo '<option value="' . (int)$sid . '">' . s($sname) . '</option>';
    }
    echo '</select></div>';
}
echo '<div class="col-auto"><button type="submit" class="btn btn-secondary">'
    . get_string('branch_add', 'local_meetinghouse_hub') . '</button></div>';
echo '</div></form>';

// Branch tabs.
echo '<ul class="nav nav-tabs mb-3">';
echo '<li class="nav-item">' . html_writer::link(
    new moodle_url($PAGE->url, ['branch' => 0]),
    get_string('all', 'local_meetinghouse_hub'),
    ['class' => 'nav-link' . ($branchfilter == 0 ? ' active' : '')]
) . '</li>';
foreach ($branches as $b) {
    $act = ($branchfilter == $b->id) ? ' active' : '';
    echo '<li class="nav-item">' . html_writer::link(
        new moodle_url($PAGE->url, ['branch' => $b->id]),
        get_string(
            'branch_nameshort',
            'local_meetinghouse_hub',
            (object) ['name' => format_string($b->name), 'shortname' => s($b->shortname)]
        ),
        ['class' => 'nav-link' . $act]
    ) . '</li>';
}
echo '</ul>';

// Add client form. A client is filed only under a branch the viewer may
// change, which for a school member means one their school owns.
$filebranches = array_filter($branches, function ($b) use ($scope) {
    return $scope->can_edit_owner((int)$b->tenantid);
});
echo html_writer::tag('h3', get_string('client_add', 'local_meetinghouse_hub'));
if (!$filebranches) {
    // Shared branches are listed above but are not the viewer's to file under.
    echo $OUTPUT->notification(get_string(
        $branches ? 'branch_noneown' : 'branch_none',
        'local_meetinghouse_hub'
    ), 'info');
} else {
    echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="addclient">';
    echo '<input type="hidden" name="branch" value="' . $branchfilter . '">';
    echo '<div class="row g-2 align-items-end">';
    echo '<div class="col-auto"><label class="form-label" for="new-client-branch">'
        . get_string('branch', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="branchid" id="new-client-branch" class="form-select" required>';
    foreach ($filebranches as $b) {
        $sel = ($branchfilter == $b->id) ? ' selected' : '';
        echo '<option value="' . (int) $b->id . '"' . $sel . '>' . s($b->shortname) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-auto"><label class="form-label" for="new-client-name">'
        . get_string('client_name', 'local_meetinghouse_hub') . '</label>';
    echo '<input type="text" name="clientname" id="new-client-name" class="form-control" placeholder="'
        . s(get_string('client_namehint', 'local_meetinghouse_hub')) . '" required></div>';
    echo '<div class="col-auto"><label class="form-label" for="new-client-short">'
        . get_string('client_shortname', 'local_meetinghouse_hub') . '</label>';
    echo '<input type="text" name="clientshort" id="new-client-short" class="form-control" placeholder="'
        . s(get_string('client_shortnamehint', 'local_meetinghouse_hub')) . '"></div>';
    echo '<div class="col-auto"><label class="form-label" for="new-client-contact">'
        . get_string('client_contact', 'local_meetinghouse_hub') . '</label>';
    echo '<input type="text" name="contactname" id="new-client-contact" class="form-control" placeholder="'
        . s(get_string('client_contacthint', 'local_meetinghouse_hub')) . '"></div>';
    echo '<div class="col-auto"><label class="form-label" for="new-client-email">'
        . get_string('email', 'local_meetinghouse_hub') . '</label>';
    echo '<input type="email" name="contactemail" id="new-client-email" class="form-control" placeholder="name@example.com"></div>';
    echo '<div class="col-auto"><label class="form-label">&nbsp;</label>';
    echo '<div class="form-check"><input type="checkbox" name="ismock" value="1" '
        . 'id="new-client-mock" class="form-check-input">';
    echo '<label for="new-client-mock" class="form-check-label">'
        . get_string('mock', 'local_meetinghouse_hub') . '</label></div></div>';
    echo '<div class="col-auto"><button type="submit" class="btn btn-primary">'
        . get_string('client_add', 'local_meetinghouse_hub') . '</button></div>';
    echo '</div></form>';
}

// One clause says which programs the viewer may see: those on a cohort of
// their school, unlinked ones they created themselves, and unlinked ones
// under a branch their school owns. It filters the program rows and the
// counts on each client card.
$pwhere = '';
$pscopeparams = [];
if (!$scope->sees_all()) {
    $pclauses = ["(p.cohortid IS NULL AND p.createdby = :creator AND EXISTS (SELECT 1
                                                    FROM {local_meetinghouse_hub_clients} ccl
                                                    JOIN {local_meetinghouse_hub_branches} cb ON cb.id = ccl.branchid
                                                   WHERE ccl.id = p.clientid AND cb.tenantid = 0))"];
    $pscopeparams['creator'] = $USER->id;
    if ($cohorts) {
        [$pinsql, $pinparams] = $DB->get_in_or_equal(array_keys($cohorts), SQL_PARAMS_NAMED, 'pc');
        $pclauses[] = "p.cohortid $pinsql";
        $pscopeparams += $pinparams;
    }
    [$powsql, $powparams] = $scope->owner_sql('pb.tenantid', 'pown', true);
    $pclauses[] = "(p.cohortid IS NULL AND EXISTS (SELECT 1
                                                    FROM {local_meetinghouse_hub_clients} pcl
                                                    JOIN {local_meetinghouse_hub_branches} pb ON pb.id = pcl.branchid
                                                   WHERE pcl.id = p.clientid AND $powsql))";
    $pscopeparams += $powparams;
    $pwhere = ' AND (' . implode(' OR ', $pclauses) . ')';
}

// Load clients: those under a branch the viewer may see, which is their
// school's and the shared ones.
$clientwhere = [];
$clientparams = [];
if ($branchfilter) {
    $clientwhere[] = 'c.branchid = :bid';
    $clientparams['bid'] = $branchfilter;
}
[$cowsql, $cowparams] = $scope->owner_sql('b.tenantid', 'cown');
$clientwhere[] = $cowsql;
$clientparams += $cowparams;
$clientwhere = 'WHERE ' . implode(' AND ', $clientwhere);
$sql = "SELECT c.*, b.shortname AS branchshort, b.tenantid AS branchtenantid
          FROM {local_meetinghouse_hub_clients} c
          JOIN {local_meetinghouse_hub_branches} b ON b.id = c.branchid
          $clientwhere
      ORDER BY b.sortorder, c.name";
$clients = $DB->get_records_sql($sql, $clientparams);

if (empty($clients)) {
    echo $OUTPUT->notification(get_string('client_none', 'local_meetinghouse_hub'), 'info');
} else {
    foreach ($clients as $client) {
        // Load portfolios for this client.
        $portfolios = $DB->get_records('local_meetinghouse_hub_portfolios', ['clientid' => $client->id], 'sortorder ASC');

        // Count the programs the viewer may see, not the client's whole book.
        $countparams = ['cid' => $client->id] + $pscopeparams;
        $activecount = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {local_meetinghouse_hub_programs} p WHERE p.clientid = :cid AND p.status = 'active' $pwhere",
            $countparams
        );
        $totalcount = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {local_meetinghouse_hub_programs} p WHERE p.clientid = :cid $pwhere",
            $countparams
        );

        echo '<div class="card mb-4">';
        echo '<div class="card-header d-flex justify-content-between align-items-center">';
        echo '<div>';
        echo '<h4 class="mb-0">' . format_string($client->name);
        if ($client->shortname) {
            echo ' <small class="text-muted">(' . s($client->shortname) . ')</small>';
        }
        echo ' <span class="badge bg-primary">' . s($client->branchshort) . '</span>';
        if (!empty($client->ismock)) {
            echo ' <span class="badge bg-dark">' . get_string('mock', 'local_meetinghouse_hub') . '</span>';
        }
        echo '</h4>';
        echo '<small class="text-muted">' . get_string(
            'client_programcounts',
            'local_meetinghouse_hub',
            (object) ['active' => (int) $activecount, 'total' => (int) $totalcount]
        ) . '</small>';
        if ($client->contactname || $client->contactemail) {
            echo '<br><small class="text-muted">' . get_string(
                'client_contactline',
                'local_meetinghouse_hub',
                s(trim(($client->contactname ?? '') . ' ' . ($client->contactemail ?? '')))
            ) . '</small>';
        }
        echo '</div>';
        // A client under a shared branch is the site admin's to change; a
        // school member files programs under it and nothing more.
        $clientedit = $scope->can_edit_owner((int)$client->branchtenantid);
        echo '<div>';
        if ($clientedit) {
            $togurl = new moodle_url(
                $PAGE->url,
                ['action' => 'toggleclientmock', 'id' => $client->id,
                'sesskey' => sesskey(),
                'branch' => $branchfilter]
            );
            $togtext = get_string(
                !empty($client->ismock) ? 'client_unmarkmock' : 'client_markmock',
                'local_meetinghouse_hub'
            );
            echo html_writer::link($togurl, $togtext, ['class' => 'btn btn-sm btn-outline-secondary me-1']);
            $delurl = new moodle_url(
                $PAGE->url,
                ['action' => 'deleteclient', 'id' => $client->id, 'sesskey' => sesskey(), 'branch' => $branchfilter]
            );
            echo $OUTPUT->action_link(
                $delurl,
                get_string('delete', 'local_meetinghouse_hub'),
                new confirm_action(get_string('client_deleteconfirm', 'local_meetinghouse_hub')),
                ['class' => 'btn btn-sm btn-outline-danger']
            );
        } else {
            echo '<span class="badge bg-secondary">' . get_string('school_sharedbadge', 'local_meetinghouse_hub') . '</span>';
        }
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';

        // Add portfolio form.
        if ($clientedit) {
            echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-3">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="addportfolio">';
            echo '<input type="hidden" name="clientid" value="' . (int) $client->id . '">';
            echo '<input type="hidden" name="branch" value="' . $branchfilter . '">';
            echo '<div class="row g-2 align-items-end">';
            echo '<div class="col-auto"><label class="form-label small" for="pf-name-' . (int) $client->id . '">'
                . get_string('portfolio_add', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="text" name="portfolioname" id="pf-name-' . (int) $client->id
                . '" class="form-control form-control-sm" placeholder="'
                . s(get_string('portfolio_namehint', 'local_meetinghouse_hub')) . '" required></div>';
            echo '<div class="col-auto"><label class="form-label small" for="pf-short-' . (int) $client->id . '">'
                . get_string('portfolio_short', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="text" name="portfolioshort" id="pf-short-' . (int) $client->id
                . '" class="form-control form-control-sm" placeholder="'
                . s(get_string('client_shortnamehint', 'local_meetinghouse_hub')) . '" style="width:80px"></div>';
            echo '<div class="col-auto"><button type="submit" class="btn btn-sm btn-secondary">'
                . get_string('portfolio_add', 'local_meetinghouse_hub') . '</button></div>';
            echo '</div></form>';
        } else {
            echo '<p class="text-muted small">' . get_string('school_sharedhelp', 'local_meetinghouse_hub') . '</p>';
        }

        // Display portfolios.
        if (empty($portfolios)) {
            echo html_writer::tag('p', get_string('portfolio_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
        }

        foreach ($portfolios as $pf) {
            $pparams = ['pfid' => $pf->id] + $pscopeparams;
            $programs = $DB->get_records_sql(
                "SELECT p.*, co.name AS cohortname
                   FROM {local_meetinghouse_hub_programs} p
              LEFT JOIN {cohort} co ON co.id = p.cohortid
                  WHERE p.portfolioid = :pfid $pwhere
               ORDER BY p.status ASC, p.startdate DESC",
                $pparams
            );

            echo '<div class="border-start border-3 border-primary ps-3 mb-3">';
            echo '<div class="d-flex justify-content-between align-items-center mb-2">';
            echo '<h5 class="mb-0">' . format_string($pf->name);
            if ($pf->shortname) {
                echo ' <small class="text-muted">(' . s($pf->shortname) . ')</small>';
            }
            echo ' <span class="badge bg-secondary">' . count($programs) . '</span>';
            echo '</h5>';
            if ($clientedit) {
                $delurl = new moodle_url(
                    $PAGE->url,
                    ['action' => 'deleteportfolio', 'id' => $pf->id, 'sesskey' => sesskey(), 'branch' => $branchfilter]
                );
                echo $OUTPUT->action_link(
                    $delurl,
                    get_string('delete', 'local_meetinghouse_hub'),
                    new confirm_action(get_string('portfolio_deleteconfirm', 'local_meetinghouse_hub')),
                    ['class' => 'btn btn-sm btn-outline-danger']
                );
            }
            echo '</div>';

            // Programs table.
            if (!empty($programs)) {
                echo '<table class="table table-sm table-striped mb-2">';
                echo '<thead><tr>'
                    . '<th>' . get_string('program', 'local_meetinghouse_hub') . '</th>'
                    . '<th>' . get_string('cohort', 'local_meetinghouse_hub') . '</th>'
                    . '<th>' . get_string('program_dates', 'local_meetinghouse_hub') . '</th>'
                    . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
                    . '<th>' . get_string('actions', 'local_meetinghouse_hub') . '</th>'
                    . '</tr></thead>';
                echo '<tbody>';
                foreach ($programs as $p) {
                    echo '<tr>';
                    echo '<td>' . format_string($p->name) . '</td>';
                    echo '<td>';
                    if ($p->cohortname) {
                        echo html_writer::link(new moodle_url(
                            '/local/meetinghouse_transcript/dashboard.php',
                            ['cohortid' => $p->cohortid]
                        ), format_string($p->cohortname));
                        if (isset($mockcohortids[$p->cohortid])) {
                            echo ' <span class="badge bg-dark">' . get_string('mock', 'local_meetinghouse_hub') . '</span>';
                        }
                    } else {
                        echo '<span class="text-muted">-</span>';
                    }
                    echo '</td>';
                    echo '<td class="small">';
                    if ($p->startdate && $p->enddate) {
                        echo get_string('daterange', 'local_meetinghouse_hub', (object) [
                            'from' => userdate($p->startdate, '%Y-%m-%d'),
                            'to' => userdate($p->enddate, '%Y-%m-%d'),
                        ]);
                    } else if ($p->startdate) {
                        echo userdate($p->startdate, '%Y-%m-%d');
                    } else if ($p->enddate) {
                        echo get_string('program_untildate', 'local_meetinghouse_hub', userdate($p->enddate, '%Y-%m-%d'));
                    }
                    echo '</td>';
                    echo '<td><span class="badge ' . ($statusbadges[$p->status] ?? 'bg-secondary') . '">'
                        . s($programstatuses[$p->status] ?? $p->status) . '</span></td>';
                    echo '<td class="text-nowrap">';
                    foreach ($programstatuses as $sv => $sl) {
                        if ($sv === $p->status) {
                            continue;
                        }
                        $surl = new moodle_url($PAGE->url, [
                            'action' => 'setstatus', 'id' => $p->id, 'status' => $sv,
                            'sesskey' => sesskey(), 'branch' => $branchfilter,
                        ]);
                        // The whole label, not a cut of it: a clipped word means nothing once translated.
                        echo html_writer::link($surl, s($sl), ['class' => 'btn btn-sm btn-outline-secondary me-1',
                            'title' => get_string('program_setstatus', 'local_meetinghouse_hub', $sl)]);
                    }
                    // Toggle cohort mock (only if the program is linked to a cohort).
                    if ($p->cohortid) {
                        $cmurl = new moodle_url($PAGE->url, [
                            'action' => 'togglecohortmock', 'id' => $p->cohortid,
                            'sesskey' => sesskey(), 'branch' => $branchfilter,
                        ]);
                        $cmtext = get_string(
                            isset($mockcohortids[$p->cohortid]) ? 'program_unmock' : 'mock',
                            'local_meetinghouse_hub'
                        );
                        echo html_writer::link($cmurl, $cmtext, ['class' => 'btn btn-sm btn-outline-dark me-1',
                            'title' => get_string('program_togglecohortmock', 'local_meetinghouse_hub')]);
                    }
                    $delurl = new moodle_url($PAGE->url, [
                        'action' => 'deleteprogram', 'id' => $p->id, 'sesskey' => sesskey(), 'branch' => $branchfilter,
                    ]);
                    echo $OUTPUT->action_link(
                        $delurl,
                        get_string('delete', 'local_meetinghouse_hub'),
                        new confirm_action(get_string('program_deleteconfirm', 'local_meetinghouse_hub')),
                        ['class' => 'btn btn-sm btn-outline-danger']
                    );
                    echo '</td></tr>';
                }
                echo '</tbody></table>';
            }

            // Add program form.
            echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="addprogram">';
            $pfkey = (int) $pf->id;
            echo '<input type="hidden" name="clientid" value="' . (int) $client->id . '">';
            echo '<input type="hidden" name="portfolioid" value="' . $pfkey . '">';
            echo '<input type="hidden" name="branch" value="' . $branchfilter . '">';
            echo '<div class="row g-2 align-items-end">';
            echo '<div class="col-auto"><label class="form-label small" for="prog-name-' . $pfkey . '">'
                . get_string('program', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="text" name="programname" id="prog-name-' . $pfkey
                . '" class="form-control form-control-sm" placeholder="'
                . s(get_string('program_namehint', 'local_meetinghouse_hub')) . '" required style="width:120px"></div>';
            echo '<div class="col-auto"><label class="form-label small" for="prog-cohort-' . $pfkey . '">'
                . get_string('cohort', 'local_meetinghouse_hub') . '</label>';
            echo '<select name="cohortid" id="prog-cohort-' . $pfkey . '" class="form-select form-select-sm" style="width:auto">';
            echo '<option value="">-</option>';
            foreach ($cohorts as $c) {
                echo '<option value="' . (int) $c->id . '">' . format_string($c->name) . '</option>';
            }
            echo '</select></div>';
            echo '<div class="col-auto"><label class="form-label small" for="prog-status-' . $pfkey . '">'
                . get_string('status', 'local_meetinghouse_hub') . '</label>';
            echo '<select name="programstatus" id="prog-status-' . $pfkey
                . '" class="form-select form-select-sm" style="width:auto">';
            foreach ($programstatuses as $sv => $sl) {
                echo '<option value="' . $sv . '">' . s($sl) . '</option>';
            }
            echo '</select></div>';
            echo '<div class="col-auto"><label class="form-label small" for="prog-start-' . $pfkey . '">'
                . get_string('program_start', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="date" name="startdate" id="prog-start-' . $pfkey . '" class="form-control form-control-sm"></div>';
            echo '<div class="col-auto"><label class="form-label small" for="prog-end-' . $pfkey . '">'
                . get_string('program_end', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="date" name="enddate" id="prog-end-' . $pfkey . '" class="form-control form-control-sm"></div>';
            echo '<div class="col-auto"><button type="submit" class="btn btn-sm btn-outline-primary">'
                . get_string('program_add', 'local_meetinghouse_hub') . '</button></div>';
            echo '</div></form>';

            echo '</div>';
        }

        echo '</div></div>';
    }
}

echo $OUTPUT->footer();
