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
 * Cohort coordinator assignment.
 *
 * Supports two types:
 *   program = internal staff coordinator (pm_coordinator, manager, editingteacher)
 *   client  = client-side coordinator (pm_client)
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $syscontext);

$PAGE->set_url('/local/meetinghouse_transcript/cohort_coordinators.php');
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('cohort_coordinators', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('cohort_coordinators', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

$action   = optional_param('action', '', PARAM_ALPHA);
$cohortid = optional_param('cohortid', 0, PARAM_INT);

// Roles that qualify each coordinator type.
$rolesprogram = ['pm_coordinator'];
$rolesclient  = ['pm_client'];

// Actions.
if ($action === 'assign' && confirm_sesskey()) {
    $cid  = required_param('cohortid', PARAM_INT);
    $uid  = required_param('userid', PARAM_INT);
    $type = required_param('coord_type', PARAM_ALPHA);
    if (!in_array($type, ['program', 'client'], true)) {
        throw new \moodle_exception('invalidaction');
    }

    $DB->get_record('user', ['id' => $uid, 'deleted' => 0], 'id', MUST_EXIST);
    $DB->get_record('cohort', ['id' => $cid], 'id', MUST_EXIST);
    if (!school_scope::can_see_cohort($cid)) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_manage_cohort', 'local_meetinghouse_transcript')
        );
    }
    // The person assigned must be staff of the viewer's school too, so a
    // crafted user id cannot hand a cohort to someone from another school.
    [$staffsql, $staffparams] = school_scope::staff_in_sql('u.id', 'as');
    if (
        $staffsql !== '' && !$DB->record_exists_sql(
            "SELECT 1 FROM {user} u WHERE u.id = :uid AND {$staffsql}",
            ['uid' => $uid] + $staffparams
        )
    ) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_assign_user', 'local_meetinghouse_transcript')
        );
    }

    $existing = $DB->get_record(
        'local_meetinghouse_transcript_cohort_coords',
        ['cohortid' => $cid, 'userid' => $uid]
    );
    if ($existing) {
        if ($existing->coord_type !== $type) {
            // Switch the type rather than double-assign.
            $DB->set_field(
                'local_meetinghouse_transcript_cohort_coords',
                'coord_type',
                $type,
                ['id' => $existing->id]
            );
            \core\notification::success(get_string('coordinator_type_changed', 'local_meetinghouse_transcript'));
        } else {
            \core\notification::info(get_string('coordinator_already_assigned', 'local_meetinghouse_transcript'));
        }
    } else {
        $DB->insert_record('local_meetinghouse_transcript_cohort_coords', (object)[
            'cohortid'    => $cid,
            'userid'      => $uid,
            'coord_type'  => $type,
            'timecreated' => time(),
        ]);
        \core\notification::success(get_string('coordinator_assigned', 'local_meetinghouse_transcript'));
    }
    redirect(new moodle_url('/local/meetinghouse_transcript/cohort_coordinators.php', ['cohortid' => $cid]));
}

if ($action === 'remove' && confirm_sesskey()) {
    $cid = required_param('cohortid', PARAM_INT);
    $uid = required_param('userid', PARAM_INT);
    if (!school_scope::can_see_cohort($cid)) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_manage_cohort', 'local_meetinghouse_transcript')
        );
    }
    $DB->delete_records(
        'local_meetinghouse_transcript_cohort_coords',
        ['cohortid' => $cid, 'userid' => $uid]
    );
    \core\notification::success(get_string('coordinator_removed', 'local_meetinghouse_transcript'));
    redirect(new moodle_url('/local/meetinghouse_transcript/cohort_coordinators.php', ['cohortid' => $cid]));
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('cohort_coordinators', 'local_meetinghouse_transcript'));

// Helpers.

// Return users who hold any of the given roles, keyed by id.
// Excludes deleted/suspended users. Sorted by lastname, firstname.
$getuserswithroles = function (array $shortnames) use ($DB): array {
    [$insql, $params] = $DB->get_in_or_equal($shortnames, SQL_PARAMS_NAMED, 'rs');
    // Non-admins are offered only their own school's staff.
    [$staffsql, $staffparams] = school_scope::staff_in_sql('u.id', 'ps');
    $staffwhere = $staffsql !== '' ? " AND {$staffsql}" : '';
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    return $DB->get_records_sql(
        "SELECT DISTINCT u.id, $namefields, u.email
           FROM {user} u
           JOIN {role_assignments} ra ON ra.userid = u.id
           JOIN {role} r ON r.id = ra.roleid
          WHERE u.deleted = 0 AND u.suspended = 0
            AND r.shortname {$insql}{$staffwhere}
       ORDER BY u.lastname, u.firstname",
        $params + $staffparams
    );
};

$typebadge = function (string $type): string {
    if ($type === 'client') {
        return html_writer::tag(
            'span',
            get_string('coord_type_client', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-info']
        );
    }
    return html_writer::tag(
        'span',
        get_string('coord_type_program', 'local_meetinghouse_transcript'),
        ['class' => 'badge text-bg-primary']
    );
};

// Cohort selector.
$cohorts = school_scope::cohorts();
if (empty($cohorts)) {
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
        : get_string('no_cohorts_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    die;
}
if ($cohortid > 0 && !isset($cohorts[$cohortid])) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_manage_cohort', 'local_meetinghouse_transcript')
    );
}

// Core's confirmation modal (core/utility, loaded on every page) asks before
// a coordinator is removed, so the link carries no inline script.
$removeattrs = static function (moodle_url $removeurl): array {
    return [
        'class' => 'btn btn-sm btn-outline-danger',
        'data-modal' => 'confirmation',
        'data-modal-title-str' => json_encode(['confirm', 'core']),
        'data-modal-content-str' => json_encode(['confirm_remove_coordinator', 'local_meetinghouse_transcript']),
        'data-modal-yes-button-str' => json_encode(['remove', 'core']),
        'data-modal-destination' => $removeurl->out(false),
    ];
};

$cohortopts = [0 => get_string('select_cohort', 'local_meetinghouse_transcript')];
foreach ($cohorts as $c) {
    $cohortopts[$c->id] = format_string($c->name);
}
$cs = new single_select(
    new moodle_url('/local/meetinghouse_transcript/cohort_coordinators.php'),
    'cohortid',
    $cohortopts,
    $cohortid,
    null
);
$cs->label = get_string('cohort', 'local_meetinghouse_transcript');
echo html_writer::div($OUTPUT->render($cs), 'mb-4');

// No cohort selected: full matrix.
if ($cohortid <= 0) {
    [$scopesql, $scopeparams] = school_scope::cohort_in_sql('cc.cohortid');
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $assignments = $DB->get_records_sql(
        "SELECT cc.id, cc.cohortid, cc.userid, cc.coord_type,
                c.name AS cohortname,
                $namefields, u.email
           FROM {local_meetinghouse_transcript_cohort_coords} cc
           JOIN {cohort} c ON c.id = cc.cohortid
           JOIN {user} u ON u.id = cc.userid
          " . ($scopesql ? "WHERE {$scopesql}" : '') . "
          ORDER BY c.name, cc.coord_type, u.lastname",
        $scopeparams
    );

    if (empty($assignments)) {
        echo $OUTPUT->notification(get_string('no_assignments', 'local_meetinghouse_transcript'), 'info');
    } else {
        $table = new html_table();
        $table->head = [
            get_string('cohort', 'local_meetinghouse_transcript'),
            get_string('type', 'local_meetinghouse_transcript'),
            get_string('coordinator', 'local_meetinghouse_transcript'),
            get_string('email'),
            get_string('actions'),
        ];
        $table->attributes['class'] = 'generaltable';

        foreach ($assignments as $a) {
            $removeurl = new moodle_url('/local/meetinghouse_transcript/cohort_coordinators.php', [
                'action' => 'remove', 'cohortid' => $a->cohortid,
                'userid' => $a->userid, 'sesskey' => sesskey(),
            ]);
            $table->data[] = [
                format_string($a->cohortname),
                $typebadge($a->coord_type ?? 'program'),
                s(fullname($a)),
                s($a->email),
                html_writer::link($removeurl, get_string('remove'), $removeattrs($removeurl)),
            ];
        }
        echo html_writer::table($table);
    }

    echo $OUTPUT->footer();
    die;
}

// Selected cohort view.
$cohort = $cohorts[$cohortid];
echo '<h4>' . format_string($cohort->name) . '</h4>';

$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$current = $DB->get_records_sql(
    "SELECT cc.id, cc.userid, cc.coord_type, $namefields, u.email, cc.timecreated
       FROM {local_meetinghouse_transcript_cohort_coords} cc
       JOIN {user} u ON u.id = cc.userid
      WHERE cc.cohortid = :cohortid
      ORDER BY cc.coord_type, u.lastname",
    ['cohortid' => $cohortid]
);

// Bucket by type.
$bytype = ['program' => [], 'client' => []];
foreach ($current as $c) {
    $t = $c->coord_type ?: 'program';
    $bytype[$t][] = $c;
}

// Render each type in its own section with its own add form.
$sections = [
    'program' => [
        'heading' => get_string('program_coordinators', 'local_meetinghouse_transcript'),
        'empty'   => get_string('no_program_coords', 'local_meetinghouse_transcript'),
        'roles'   => $rolesprogram,
        'help'    => get_string('program_coords_help', 'local_meetinghouse_transcript'),
    ],
    'client' => [
        'heading' => get_string('client_coordinators', 'local_meetinghouse_transcript'),
        'empty'   => get_string('no_client_coords', 'local_meetinghouse_transcript'),
        'roles'   => $rolesclient,
        'help'    => get_string('client_coords_help', 'local_meetinghouse_transcript'),
    ],
];

foreach ($sections as $type => $meta) {
    echo '<h5 class="mt-4">' . s($meta['heading']) . '</h5>';
    echo '<p class="small text-muted">' . s($meta['help']) . '</p>';

    if (empty($bytype[$type])) {
        echo '<p class="text-muted small">' . s($meta['empty']) . '</p>';
    } else {
        $table = new html_table();
        $table->head = [
            get_string('name'),
            get_string('email'),
            get_string('assigned_date', 'local_meetinghouse_transcript'),
            get_string('actions'),
        ];
        $table->attributes['class'] = 'generaltable';

        foreach ($bytype[$type] as $c) {
            $removeurl = new moodle_url('/local/meetinghouse_transcript/cohort_coordinators.php', [
                'action' => 'remove', 'cohortid' => $cohortid,
                'userid' => $c->userid, 'sesskey' => sesskey(),
            ]);
            $table->data[] = [
                s(fullname($c)), s($c->email), userdate($c->timecreated),
                html_writer::link($removeurl, get_string('remove'), $removeattrs($removeurl)),
            ];
        }
        echo html_writer::table($table);
    }

    // Add form filtered to role shortnames for this type.
    $currentids = array_column($bytype[$type], 'userid');
    $allusers = $getuserswithroles($meta['roles']);
    $available = [];
    foreach ($allusers as $u) {
        if (!in_array($u->id, $currentids, true)) {
            $available[$u->id] = fullname($u) . ' (' . $u->email . ')';
        }
    }

    if (empty($available)) {
        echo '<p class="text-muted small">'
            . get_string('no_available_coordinators_type', 'local_meetinghouse_transcript') . '</p>';
    } else {
        echo '<form method="post" action="cohort_coordinators.php" class="d-flex gap-2 align-items-end">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="assign">';
        echo '<input type="hidden" name="cohortid" value="' . $cohortid . '">';
        echo '<input type="hidden" name="coord_type" value="' . $type . '">';

        echo '<div>';
        echo '<label class="form-label small">' . s($meta['heading']) . '</label>';
        echo '<select name="userid" class="form-select form-select-sm" required>';
        echo '<option value="">' . get_string('select_coordinator', 'local_meetinghouse_transcript') . '</option>';
        foreach ($available as $uid => $label) {
            echo '<option value="' . $uid . '">' . s($label) . '</option>';
        }
        echo '</select></div>';

        echo '<div><button type="submit" class="btn btn-sm btn-primary">'
            . get_string('assign', 'local_meetinghouse_transcript') . '</button></div>';
        echo '</form>';
    }
}

echo $OUTPUT->footer();
