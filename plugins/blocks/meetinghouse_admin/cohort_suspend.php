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
 * Bulk-suspend or unsuspend every member of a chosen system cohort.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('moodle/site:config', context_system::instance());

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHA);     // Either suspend or unsuspend.
$confirm  = optional_param('confirm', 0, PARAM_INT);

$baseurl = new moodle_url('/blocks/meetinghouse_admin/cohort_suspend.php');
$PAGE->set_url($baseurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('cohort_suspend_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('cohort_suspend_title', 'block_meetinghouse_admin'));

// All system cohorts, alphabetised by name.
$cohorts = $DB->get_records_sql(
    "SELECT c.id, c.name, c.idnumber,
            (SELECT COUNT(*) FROM {cohort_members} cm
              WHERE cm.cohortid = c.id) AS total,
            (SELECT COUNT(*) FROM {cohort_members} cm
                JOIN {user} u ON u.id = cm.userid
              WHERE cm.cohortid = c.id
                AND u.deleted = 0
                AND u.suspended = 1) AS suspended_count,
            (SELECT COUNT(*) FROM {cohort_members} cm
                JOIN {user} u ON u.id = cm.userid
              WHERE cm.cohortid = c.id
                AND u.deleted = 0
                AND u.suspended = 0) AS active_count
       FROM {cohort} c
      WHERE c.contextid = :sysctx
   ORDER BY c.name ASC",
    ['sysctx' => context_system::instance()->id]
);

echo $OUTPUT->header();

// Handle confirmed action.
if ($action && $cohortid && $confirm && confirm_sesskey()) {
    $suspend = ($action === 'suspend');
    $result = \block_meetinghouse_admin\local\write_engine::set_cohort_members_suspended(
        $cohortid,
        $suspend
    );
    if ($result->ok) {
        echo $OUTPUT->notification(
            $result->message,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        echo $OUTPUT->notification(
            $result->message,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    echo html_writer::link(
        $baseurl,
        get_string('cohort_suspend_back', 'block_meetinghouse_admin'),
        ['class' => 'btn btn-secondary']
    );
    echo $OUTPUT->footer();
    exit;
}

// Confirmation step.
if ($action && $cohortid && !$confirm) {
    if (!isset($cohorts[$cohortid])) {
        throw new moodle_exception('invalidcohort', 'block_meetinghouse_admin');
    }
    $c = $cohorts[$cohortid];
    $suspend = ($action === 'suspend');

    // The preview and the action read one plan, so it promises what happens.
    $plan = \block_meetinghouse_admin\local\write_engine::cohort_suspend_plan($cohortid, $suspend);
    $flipcount = count($plan->userids);

    $heading = $suspend
        ? get_string('cohort_suspend_confirm_suspend_heading', 'block_meetinghouse_admin')
        : get_string('cohort_suspend_confirm_unsuspend_heading', 'block_meetinghouse_admin');
    echo $OUTPUT->heading($heading, 3);

    echo html_writer::tag('p', $c->idnumber
        ? get_string(
            'cohort_suspend_name_idnumber',
            'block_meetinghouse_admin',
            ['name' => s($c->name), 'idnumber' => s($c->idnumber)]
        )
        : s($c->name));

    $msg = $suspend
        ? get_string('cohort_suspend_confirm_suspend', 'block_meetinghouse_admin', $flipcount)
        : get_string('cohort_suspend_confirm_unsuspend', 'block_meetinghouse_admin', $flipcount);
    if ($plan->movedon) {
        $msg .= ' ' . get_string('cohort_suspend_movedon', 'block_meetinghouse_admin', $plan->movedon);
    }
    if ($plan->otherreason) {
        $msg .= ' ' . get_string('cohort_suspend_otherreason', 'block_meetinghouse_admin', $plan->otherreason);
    }
    echo html_writer::tag('p', $msg, ['class' => 'alert alert-warning']);

    if ($flipcount > 0) {
        // Preview list: first 50 affected users, firstname->lastname.
        [$insql, $previewparams] = $DB->get_in_or_equal($plan->userids, SQL_PARAMS_NAMED, 'p');
        // The fullname() call needs every name field, or it raises a developer notice.
        $namefields = implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
        $preview = $DB->get_records_sql(
            "SELECT u.id, $namefields, u.username
               FROM {user} u
              WHERE u.id $insql
           ORDER BY u.firstname ASC, u.lastname ASC",
            $previewparams,
            0,
            50
        );
        echo html_writer::start_tag('details', ['class' => 'mb-3']);
        echo html_writer::tag(
            'summary',
            get_string(
                'cohort_suspend_preview',
                'block_meetinghouse_admin',
                ['shown' => count($preview), 'total' => $flipcount]
            )
        );
        echo html_writer::start_tag('ul', ['class' => 'small text-muted']);
        foreach ($preview as $u) {
            echo html_writer::tag(
                'li',
                s(fullname($u)) . ' &lt;' . s($u->username) . '&gt;'
            );
        }
        echo html_writer::end_tag('ul');
        echo html_writer::end_tag('details');
    }

    $confirmurl = new moodle_url($baseurl, [
        'cohortid' => $cohortid,
        'action'   => $action,
        'confirm'  => 1,
        'sesskey'  => sesskey(),
    ]);
    $btnclass = $suspend ? 'btn-danger' : 'btn-success';
    $btntext = $suspend
        ? get_string('cohort_suspend_btn_confirm_suspend', 'block_meetinghouse_admin')
        : get_string('cohort_suspend_btn_confirm_unsuspend', 'block_meetinghouse_admin');

    if ($flipcount > 0) {
        echo html_writer::link(
            $confirmurl,
            $btntext,
            ['class' => 'btn ' . $btnclass . ' me-2']
        );
    }
    echo html_writer::link(
        $baseurl,
        get_string('cancel'),
        ['class' => 'btn btn-secondary']
    );

    echo $OUTPUT->footer();
    exit;
}

// Default landing page: cohort picker with status.
echo html_writer::tag(
    'p',
    get_string('cohort_suspend_intro', 'block_meetinghouse_admin')
);

if (empty($cohorts)) {
    echo $OUTPUT->notification(
        get_string('cohort_suspend_no_cohorts', 'block_meetinghouse_admin'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

// Optional filter box (client-side; long lists are always filterable).
echo html_writer::start_div('mb-3');
echo html_writer::tag(
    'label',
    get_string('cohort_suspend_filter', 'block_meetinghouse_admin'),
    ['for' => 'cohortfilter', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type' => 'text', 'id' => 'cohortfilter',
    'class' => 'form-control', 'style' => 'max-width:24em',
    'placeholder' => get_string(
        'cohort_suspend_filter_placeholder',
        'block_meetinghouse_admin'
    ),
]);
echo html_writer::end_div();
$PAGE->requires->js_call_amd('block_meetinghouse_admin/row_filter', 'init', ['cohortfilter', 'tr.bp-cohortrow', '']);

$t = new html_table();
$t->head = [
    get_string('cohort_suspend_col_name', 'block_meetinghouse_admin'),
    get_string('cohort_suspend_col_idnumber', 'block_meetinghouse_admin'),
    get_string('cohort_suspend_col_total', 'block_meetinghouse_admin'),
    get_string('cohort_suspend_col_active', 'block_meetinghouse_admin'),
    get_string('cohort_suspend_col_suspended', 'block_meetinghouse_admin'),
    get_string('cohort_suspend_col_actions', 'block_meetinghouse_admin'),
];
$t->attributes['class'] = 'generaltable';
$t->data = [];

foreach ($cohorts as $c) {
    $suspendurl = new moodle_url($baseurl, [
        'cohortid' => $c->id, 'action' => 'suspend',
    ]);
    $unsuspendurl = new moodle_url($baseurl, [
        'cohortid' => $c->id, 'action' => 'unsuspend',
    ]);
    $actions = html_writer::link(
        $suspendurl,
        get_string('cohort_suspend_btn_suspend', 'block_meetinghouse_admin'),
        ['class' => 'btn btn-sm btn-outline-danger me-1',
        'title' => get_string(
            'cohort_suspend_btn_suspend',
            'block_meetinghouse_admin'
        )]
    );
    $actions .= html_writer::link(
        $unsuspendurl,
        get_string('cohort_suspend_btn_unsuspend', 'block_meetinghouse_admin'),
        ['class' => 'btn btn-sm btn-outline-success',
        'title' => get_string(
            'cohort_suspend_btn_unsuspend',
            'block_meetinghouse_admin'
        )]
    );

    $row = new html_table_row([
        s($c->name),
        s($c->idnumber ?: ''),
        (int) $c->total,
        (int) $c->active_count,
        (int) $c->suspended_count,
        $actions,
    ]);
    $row->attributes['class'] = 'bp-cohortrow';
    $row->attributes['data-search'] = strtolower($c->name . ' ' . $c->idnumber);
    $t->data[] = $row;
}

echo html_writer::table($t);

echo $OUTPUT->footer();
