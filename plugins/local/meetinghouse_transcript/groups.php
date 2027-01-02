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
 * Group management page.
 *
 * Two tools:
 *   1. Bulk enroll: take all members of a group in Course A and
 *      enroll them in Course B (optionally into a group there).
 *   2. Move students: move selected students from one group to
 *      another within the same course.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/lib/enrollib.php');
require_once($CFG->dirroot . '/cohort/lib.php');

use local_meetinghouse_transcript\class_move_engine;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$action = optional_param('action', '', PARAM_ALPHA);
$tab = optional_param('tab', 'enroll', PARAM_ALPHA);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/groups.php', ['tab' => $tab]));
$PAGE->set_title(get_string('group_management', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('group_management', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

/**
 * A posted course id outside the viewer's school behaves like a course
 * that does not exist: it can only arrive by crafting the request.
 *
 * @param int $courseid Course id
 * @return void
 */
function local_meetinghouse_transcript_groups_require_course(int $courseid): void {
    if (!class_move_engine::course_allowed($courseid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_course', 'local_meetinghouse_transcript'));
    }
}

/**
 * The group for a posted id, when its course is within the viewer's
 * school and the group is not another school's; otherwise the same
 * refusal as for a course.
 *
 * @param int $groupid Group id
 * @return stdClass
 */
function local_meetinghouse_transcript_groups_require_group(int $groupid): stdClass {
    $group = $groupid > 0 ? groups_get_group($groupid) : false;
    if (
        !$group || !class_move_engine::course_allowed((int)$group->courseid)
            || !isset(class_move_engine::course_groups((int)$group->courseid)[$groupid])
    ) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_group', 'local_meetinghouse_transcript'));
    }
    return $group;
}

/**
 * Posted user ids, each one a student of the viewer's school.
 *
 * @param int[] $userids
 * @return int[]
 */
function local_meetinghouse_transcript_groups_require_users(array $userids): array {
    $out = [];
    foreach ($userids as $uid) {
        $uid = (int)$uid;
        if ($uid <= 0) {
            continue;
        }
        if (!\local_meetinghouse_transcript\school_scope::can_see_user($uid)) {
            throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_user', 'local_meetinghouse_transcript'));
        }
        $out[] = $uid;
    }
    return $out;
}

/**
 * Members of a group the viewer may see: a group that spans schools
 * shows a school member only their own students.
 *
 * @param int $groupid Group id
 * @return stdClass[] id => user with name fields and email
 */
function local_meetinghouse_transcript_groups_members(int $groupid): array {
    global $DB;
    [$scopesql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql('u.id', 'gmu');
    $params['groupid'] = $groupid;
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
    return $DB->get_records_sql(
        "SELECT u.id, u.email $namefields
           FROM {user} u
           JOIN {groups_members} gm ON gm.userid = u.id
          WHERE gm.groupid = :groupid" . ($scopesql === '' ? '' : " AND $scopesql") . "
       ORDER BY u.lastname ASC, u.firstname ASC",
        $params
    );
}

/**
 * The groups a group drop-down may offer, keyed by course, for the group picker module.
 *
 * @param array $allgroups Group records with courseid, name and membercount.
 * @return string JSON
 */
function local_meetinghouse_transcript_groups_by_course_json(array $allgroups): string {
    return json_encode(array_reduce(array_values($allgroups), function ($carry, $g) {
        $carry[$g->courseid][] = ['id' => $g->id, 'name' => $g->name, 'count' => $g->membercount];
        return $carry;
    }, []));
}

// A school member with nothing to see can do nothing here: a POST is a
// crafted request, a GET gets the notice the report pages print.
if (\local_meetinghouse_transcript\school_scope::is_empty()) {
    if (data_submitted()) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_school', 'local_meetinghouse_transcript'));
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('group_management', 'local_meetinghouse_transcript'));
    echo $OUTPUT->notification(\local_meetinghouse_transcript\school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Handle actions.
if (data_submitted() && confirm_sesskey()) {
    if ($action === 'bulkenroll') {
        $sourcegroupid = required_param('sourcegroup', PARAM_INT);
        $targetcourseid = required_param('targetcourse', PARAM_INT);
        $targetgroupid = optional_param('targetgroup', 0, PARAM_INT);
        $newgroupname = optional_param('newgroupname', '', PARAM_TEXT);
        $markcompleted = optional_param('markcompleted', 0, PARAM_INT);

        // Source group, target course and target group all have to sit
        // inside the viewer's school; the members are the school's own.
        $sourcegroup = local_meetinghouse_transcript_groups_require_group($sourcegroupid);
        $sourcecourseid = $sourcegroup->courseid;
        local_meetinghouse_transcript_groups_require_course($targetcourseid);
        if ($targetgroupid > 0) {
            $targetgroup = local_meetinghouse_transcript_groups_require_group($targetgroupid);
            if ((int)$targetgroup->courseid !== $targetcourseid) {
                throw new moodle_exception(
                    'nopermissions',
                    'error',
                    '',
                    get_string('noperm_group', 'local_meetinghouse_transcript')
                );
            }
        }

        $members = local_meetinghouse_transcript_groups_members($sourcegroupid);

        if (empty($members)) {
            redirect(
                $PAGE->url,
                get_string('group_empty', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        // Ensure manual enrolment is enabled for target course.
        $enrol = enrol_get_plugin('manual');
        $instances = enrol_get_instances($targetcourseid, true);
        $manualinstance = null;
        foreach ($instances as $inst) {
            if ($inst->enrol === 'manual') {
                $manualinstance = $inst;
                break;
            }
        }

        if (!$manualinstance) {
            $enrol->add_default_instance($DB->get_record('course', ['id' => $targetcourseid]));
            $instances = enrol_get_instances($targetcourseid, true);
            foreach ($instances as $inst) {
                if ($inst->enrol === 'manual') {
                    $manualinstance = $inst;
                    break;
                }
            }
        }

        $coursecontext = context_course::instance($targetcourseid);
        if (!$manualinstance && array_filter($members, fn($user) => !is_enrolled($coursecontext, $user->id))) {
            redirect(
                $PAGE->url,
                get_string('promote_no_manual_enrol', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }

        // Get or create target group.
        if (!empty(trim($newgroupname))) {
            $groupdata = new stdClass();
            $groupdata->courseid = $targetcourseid;
            $groupdata->name = trim($newgroupname);
            $groupdata->timecreated = time();
            $groupdata->timemodified = time();
            $targetgroupid = groups_create_group($groupdata);
        }

        $enrolled = 0;
        $grouped = 0;
        // This tab takes the whole group and asks about nobody: a student who
        // has left the source class stays suspended in the target course.
        $left = \local_meetinghouse_transcript\student_status::inactive_in_course(
            (int) $sourcecourseid,
            array_map('intval', array_column($members, 'id'))
        );

        foreach ($members as $user) {
            // Enroll in target course.
            if (
                \local_meetinghouse_transcript\promotion_engine::enrol_in_force(
                    $manualinstance,
                    (int) $user->id,
                    $coursecontext,
                    !isset($left[(int) $user->id])
                )->enrolled
            ) {
                $enrolled++;
            }

            // Add to target group if specified.
            if ($targetgroupid) {
                if (!groups_is_member($targetgroupid, $user->id)) {
                    groups_add_member($targetgroupid, $user->id);
                    $grouped++;
                }
                // Moving a class up a level comes through here as well as Promote,
                // and the grade sheet lists only members of the scheme's cohort.
                $jointo = class_move_engine::cohort_to_join((int) $targetgroupid, (int) $user->id);
                if ($jointo) {
                    cohort_add_member($jointo, $user->id);
                }
            }
        }

        // Mark as completed in source course if requested. As on the Promote
        // tab, only the role changes: the source group is what keeps the
        // finished level's grades on the transcript.
        $completedcount = 0;
        $completedroleid = \local_meetinghouse_transcript\promotion_engine::get_completed_roleid();
        if ($markcompleted && $completedroleid <= 0) {
            \core\notification::warning(get_string('promote_no_former_role_warning', 'local_meetinghouse_transcript'));
        } else if ($markcompleted && $sourcecourseid) {
            $studentroleids = \local_meetinghouse_transcript\promotion_engine::get_student_roleids();
            $sourcectx = context_course::instance($sourcecourseid);
            [$rolein, $roleparams] = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'sr');
            $now = time();
            foreach ($members as $user) {
                // A teacher in the class group is not completing anything.
                if (
                    !$DB->record_exists_select(
                        'role_assignments',
                        "userid = :uid AND contextid = :ctx AND roleid $rolein",
                        ['uid' => $user->id, 'ctx' => $sourcectx->id] + $roleparams
                    )
                ) {
                    continue;
                }
                \local_meetinghouse_transcript\promotion_engine::apply_completed_role(
                    (int) $user->id,
                    $sourcectx,
                    $studentroleids,
                    $completedroleid
                );
                $DB->insert_record('local_meetinghouse_transcript_promotions', (object) [
                    'userid' => $user->id,
                    'sourcecourseid' => $sourcecourseid,
                    'sourcegroupid' => $sourcegroupid,
                    'destcourseid' => $targetcourseid,
                    'destgroupid' => $targetgroupid,
                    'sourceaction' => 'completedrole',
                    'completedroleid' => $completedroleid,
                    'promotedby' => $USER->id,
                    'timepromoted' => $now,
                ]);
                \local_meetinghouse_transcript\transcript_course_builder::move_recorded((int) $user->id);
                $completedcount++;
            }
        }
        class_move_engine::warn_not_class((int) $targetgroupid);

        $targetcourse = $DB->get_record('course', ['id' => $targetcourseid]);

        $msg = get_string('bulk_enroll_success', 'local_meetinghouse_transcript', [
            'enrolled' => $enrolled,
            'grouped' => $grouped,
            'group' => format_string($sourcegroup->name),
            'course' => format_string($targetcourse->fullname),
        ]);
        if ($completedcount > 0) {
            $msg .= ' ' . get_string('marked_completed', 'local_meetinghouse_transcript', [
                'count' => $completedcount,
                'sourcecourse' => format_string(
                    $DB->get_field('course', 'fullname', ['id' => $sourcecourseid])
                ),
            ]);
        }

        redirect(
            new moodle_url($PAGE->url, ['tab' => 'enroll']),
            $msg,
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }

    if ($action === 'movestudents') {
        global $USER;

        $userids = optional_param_array('userids', [], PARAM_INT);
        $fromgroupid = required_param('fromgroup', PARAM_INT);
        $togroupid = required_param('togroup', PARAM_INT);

        // Both groups and every student must be the viewer's school's own.
        $fromgroup = local_meetinghouse_transcript_groups_require_group($fromgroupid);
        $togroup = local_meetinghouse_transcript_groups_require_group($togroupid);
        $userids = local_meetinghouse_transcript_groups_require_users($userids);

        if (empty($userids)) {
            redirect(
                new moodle_url($PAGE->url, ['tab' => 'move']),
                get_string('no_students_selected', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $result = class_move_engine::move($userids, $fromgroup, $togroup, (int) $USER->id);
        redirect(new moodle_url($PAGE->url, ['tab' => 'move']), $result->message, null, $result->type);
    }

    if ($action === 'promotestudents') {
        global $USER;

        $userids = optional_param_array('userids', [], PARAM_INT);
        $sourcegroupid = required_param('sourcegroup', PARAM_INT);
        $destcourseid = required_param('destcourse', PARAM_INT);
        $destgroupid = optional_param('destgroup', 0, PARAM_INT);
        $newgroupname = trim(optional_param('newgroupname', '', PARAM_TEXT));
        $sourceaction = optional_param('sourceaction', 'keep', PARAM_ALPHA);
        if (!in_array($sourceaction, class_move_engine::SOURCE_ACTIONS, true)) {
            $sourceaction = 'keep';
        }

        // Source group, destination course and group, and every student
        // must be the viewer's school's own.
        local_meetinghouse_transcript_groups_require_group($sourcegroupid);
        local_meetinghouse_transcript_groups_require_course($destcourseid);
        if ($destgroupid > 0) {
            local_meetinghouse_transcript_groups_require_group($destgroupid);
        }
        $userids = local_meetinghouse_transcript_groups_require_users($userids);

        if (empty($userids)) {
            redirect(
                new moodle_url($PAGE->url, ['tab' => 'promote']),
                get_string('no_students_selected', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }

        $result = class_move_engine::promote(
            $userids,
            $sourcegroupid,
            $destcourseid,
            $destgroupid,
            $newgroupname,
            $sourceaction,
            (int) $USER->id
        );
        redirect(new moodle_url($PAGE->url, ['tab' => 'promote']), $result->message, null, $result->type);
    }
}

/**
 * Build the WHERE clause and parameter array for promotion-history filters.
 * Reads optional_param() values directly. Returns [whereclause, params].
 */
function local_meetinghouse_transcript_promotions_filter_sql(): array {
    $where = [];
    $params = [];

    $datefrom = optional_param('datefrom', '', PARAM_RAW);
    $dateto = optional_param('dateto', '', PARAM_RAW);
    if ($datefrom !== '') {
        $ts = strtotime($datefrom . ' 00:00:00');
        if ($ts) {
            $where[] = 'p.timepromoted >= :datefrom';
            $params['datefrom'] = $ts;
        }
    }
    if ($dateto !== '') {
        $ts = strtotime($dateto . ' 23:59:59');
        if ($ts) {
            $where[] = 'p.timepromoted <= :dateto';
            $params['dateto'] = $ts;
        }
    }

    $sourcecourseid = optional_param('f_sourcecourse', 0, PARAM_INT);
    if ($sourcecourseid > 0) {
        $where[] = 'p.sourcecourseid = :sourcecourseid';
        $params['sourcecourseid'] = $sourcecourseid;
    }
    $destcourseid = optional_param('f_destcourse', 0, PARAM_INT);
    if ($destcourseid > 0) {
        $where[] = 'p.destcourseid = :destcourseid';
        $params['destcourseid'] = $destcourseid;
    }

    $sourceaction = optional_param('f_sourceaction', '', PARAM_ALPHA);
    if (in_array($sourceaction, ['keep', 'completedrole', 'completed', 'unenrol', 'move'], true)) {
        $where[] = 'p.sourceaction = :sourceaction';
        $params['sourceaction'] = $sourceaction;
    }

    $promotedby = optional_param('f_promotedby', 0, PARAM_INT);
    if ($promotedby > 0) {
        $where[] = 'p.promotedby = :promotedby';
        $params['promotedby'] = $promotedby;
    }

    $studentq = trim(optional_param('f_student', '', PARAM_TEXT));
    if ($studentq !== '') {
        $where[] = '(' . $GLOBALS['DB']->sql_like('u.firstname', ':sq1', false)
            . ' OR ' . $GLOBALS['DB']->sql_like('u.lastname', ':sq2', false)
            . ' OR ' . $GLOBALS['DB']->sql_like('u.email', ':sq3', false) . ')';
        $params['sq1'] = '%' . $GLOBALS['DB']->sql_like_escape($studentq) . '%';
        $params['sq2'] = '%' . $GLOBALS['DB']->sql_like_escape($studentq) . '%';
        $params['sq3'] = '%' . $GLOBALS['DB']->sql_like_escape($studentq) . '%';
    }

    // A school member sees only their own students' history.
    [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('p.userid', 'ph');
    if ($scopesql !== '') {
        $where[] = $scopesql;
        $params += $scopeparams;
    }

    $whereclause = empty($where) ? '1 = 1' : implode(' AND ', $where);
    return [$whereclause, $params];
}

// CSV export handler must run before any output. Triggered with ?export=csv on history tab.
if ($tab === 'history' && optional_param('export', '', PARAM_ALPHA) === 'csv') {
    require_sesskey();
    [$whereclause, $params] = local_meetinghouse_transcript_promotions_filter_sql();
    $sql = "SELECT p.id, p.timepromoted, p.sourceaction,
                   u.firstname AS sfirstname, u.lastname AS slastname, u.email AS semail,
                   sc.shortname AS sourcecourse, sg.name AS sourcegroup,
                   dc.shortname AS destcourse, dg.name AS destgroup,
                   pb.firstname AS pbfirstname, pb.lastname AS pblastname
              FROM {local_meetinghouse_transcript_promotions} p
         LEFT JOIN {user} u ON u.id = p.userid
         LEFT JOIN {course} sc ON sc.id = p.sourcecourseid
         LEFT JOIN {course} dc ON dc.id = p.destcourseid
         LEFT JOIN {groups} sg ON sg.id = p.sourcegroupid
         LEFT JOIN {groups} dg ON dg.id = p.destgroupid
         LEFT JOIN {user} pb ON pb.id = p.promotedby
             WHERE {$whereclause}
          ORDER BY p.timepromoted DESC, u.firstname ASC, u.lastname ASC";
    $rows = $DB->get_records_sql($sql, $params);

    $filename = 'promotion_history_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF"; // BOM for Excel.
    $out = fopen('php://output', 'w');
    $deleted = get_string('promote_history_deleted', 'local_meetinghouse_transcript');
    fputcsv($out, [
        get_string('promote_history_when', 'local_meetinghouse_transcript'),
        get_string('student', 'local_meetinghouse_transcript'),
        get_string('email'),
        get_string('promote_history_sourcecourse', 'local_meetinghouse_transcript'),
        get_string('promote_source_group', 'local_meetinghouse_transcript'),
        get_string('promote_history_destcourse', 'local_meetinghouse_transcript'),
        get_string('promote_history_destgroup', 'local_meetinghouse_transcript'),
        get_string('promote_history_action', 'local_meetinghouse_transcript'),
        get_string('promote_history_promotedby', 'local_meetinghouse_transcript'),
    ], ',', '"', '\\');
    foreach ($rows as $r) {
        fputcsv($out, [
            userdate($r->timepromoted, '%Y-%m-%d %H:%M'),
            trim(($r->sfirstname ?? '') . ' ' . ($r->slastname ?? '')),
            $r->semail ?? '',
            $r->sourcecourse ?? $deleted,
            $r->sourcegroup ?? $deleted,
            $r->destcourse ?? $deleted,
            $r->destgroup ?? $deleted,
            $r->sourceaction,
            trim(($r->pbfirstname ?? '') . ' ' . ($r->pblastname ?? '')),
        ], ',', '"', '\\');
    }
    fclose($out);
    exit;
}

echo $OUTPUT->header();

// Tabs.
$tabs = [
    new tabobject(
        'enroll',
        new moodle_url($PAGE->url, ['tab' => 'enroll']),
        get_string('bulk_enroll_tab', 'local_meetinghouse_transcript')
    ),
    new tabobject(
        'move',
        new moodle_url($PAGE->url, ['tab' => 'move']),
        get_string('move_students_tab', 'local_meetinghouse_transcript')
    ),
    new tabobject(
        'promote',
        new moodle_url($PAGE->url, ['tab' => 'promote']),
        get_string('promote_students_tab', 'local_meetinghouse_transcript')
    ),
    new tabobject(
        'history',
        new moodle_url($PAGE->url, ['tab' => 'history']),
        get_string('promote_history_tab', 'local_meetinghouse_transcript')
    ),
];
echo $OUTPUT->tabtree($tabs, $tab);

// Build course/group data for both tabs.
$courses = $DB->get_records_select('course', 'id != ?', [SITEID], 'fullname ASC');
// A school member picks only among the school's courses.
$courses = array_filter($courses, fn($c) => class_move_engine::course_allowed((int)$c->id));
$allgroups = [];
foreach ($courses as $c) {
    $cgroups = class_move_engine::course_groups((int) $c->id);
    foreach ($cgroups as $g) {
        $g->coursename = format_string($c->shortname ?: $c->fullname);
        $g->membercount = $DB->count_records('groups_members', ['groupid' => $g->id]);
        $allgroups[$g->id] = $g;
    }
}

if ($tab === 'enroll') {
    // Bulk enroll tab.
    echo $OUTPUT->heading(get_string('bulk_enroll_heading', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag(
        'p',
        get_string('bulk_enroll_desc', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );

    echo html_writer::start_tag('form', [
        'method' => 'post',
        'action' => (new moodle_url($PAGE->url, ['tab' => 'enroll']))->out(false),
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'bulkenroll']);

    echo html_writer::start_div('row g-3', ['style' => 'max-width:700px']);

    // Source group.
    echo html_writer::start_div('col-md-6');
    echo html_writer::tag(
        'label',
        get_string('source_group', 'local_meetinghouse_transcript'),
        ['class' => 'form-label fw-bold']
    );
    $sourceopts = ['' => '...'];
    foreach ($allgroups as $g) {
        $sourceopts[$g->id] = format_string($g->coursename) . ' &gt; ' . format_string($g->name)
            . ' (' . (int) $g->membercount . ')';
    }
    echo html_writer::select(
        $sourceopts,
        'sourcegroup',
        '',
        false,
        ['class' => 'form-select', 'required' => 'required', 'id' => 'sourcegroup']
    );
    echo html_writer::end_div();

    // Target course.
    echo html_writer::start_div('col-md-6');
    echo html_writer::tag(
        'label',
        get_string('target_course', 'local_meetinghouse_transcript'),
        ['class' => 'form-label fw-bold']
    );
    $courseopts = ['' => '...'];
    foreach ($courses as $c) {
        $courseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
    }
    echo html_writer::select(
        $courseopts,
        'targetcourse',
        '',
        false,
        ['class' => 'form-select', 'required' => 'required', 'id' => 'targetcourse']
    );
    echo html_writer::end_div();

    // Target group (existing or new).
    echo html_writer::start_div('col-md-6');
    echo html_writer::tag(
        'label',
        get_string('target_group_existing', 'local_meetinghouse_transcript'),
        ['class' => 'form-label fw-bold']
    );
    echo html_writer::tag(
        'div',
        get_string('target_group_help', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted small mb-1']
    );
    // This will be populated by JS based on target course selection.
    echo '<select name="targetgroup" id="targetgroup" class="form-select"'
        . ' data-groups="' . s(local_meetinghouse_transcript_groups_by_course_json($allgroups)) . '">'
        . '<option value="0">' . get_string('no_group', 'local_meetinghouse_transcript') . '</option>'
        . '</select>';
    echo html_writer::end_div();

    echo html_writer::start_div('col-md-6');
    echo html_writer::tag(
        'label',
        get_string('or_create_group', 'local_meetinghouse_transcript'),
        ['class' => 'form-label fw-bold']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'newgroupname',
        'class' => 'form-control',
        'placeholder' => get_string('new_group_placeholder', 'local_meetinghouse_transcript'),
    ]);
    echo html_writer::tag(
        'small',
        get_string('new_group_help', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );
    echo html_writer::end_div();

    // Mark as completed in source course.
    $hasformerrole = \local_meetinghouse_transcript\promotion_engine::get_completed_roleid() > 0;
    echo html_writer::start_div('col-12');
    echo html_writer::start_div('card bg-light');
    echo html_writer::start_div('card-body p-3');
    if (!$hasformerrole) {
        echo $OUTPUT->notification(
            get_string('promote_no_former_role_warning', 'local_meetinghouse_transcript'),
            'warning'
        );
    }
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', [
        'type' => 'checkbox', 'name' => 'markcompleted', 'value' => '1',
        'id' => 'markcompleted', 'class' => 'form-check-input',
    ] + ($hasformerrole ? [] : ['disabled' => 'disabled']));
    echo html_writer::tag(
        'label',
        get_string('mark_completed_label', 'local_meetinghouse_transcript'),
        ['for' => 'markcompleted', 'class' => 'form-check-label fw-bold']
    );
    echo html_writer::end_div();
    echo html_writer::tag(
        'small',
        get_string('mark_completed_help', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo html_writer::end_div();

    echo html_writer::start_div('col-12');
    echo html_writer::tag('button', get_string('enroll_group', 'local_meetinghouse_transcript'), [
        'type' => 'submit', 'class' => 'btn btn-primary',
    ]);
    echo html_writer::end_div();

    echo html_writer::end_div();
    echo html_writer::end_tag('form');

    $PAGE->requires->js_call_amd('local_meetinghouse_transcript/group_picker', 'init', ['targetcourse', 'targetgroup', false]);
} else if ($tab === 'move') {
    // Move students tab.
    echo $OUTPUT->heading(get_string('move_students_heading', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag(
        'p',
        get_string('move_students_desc', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );

    $selectedfrom = optional_param('fromgroup', 0, PARAM_INT);
    $selectedcourse = optional_param('courseid', 0, PARAM_INT);
    if ($selectedcourse && !class_move_engine::course_allowed($selectedcourse)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_course', 'local_meetinghouse_transcript'));
    }

    // Course + group selector.
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'class' => 'd-flex gap-2 align-items-end mb-4',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'move']);

    echo html_writer::start_div('');
    echo html_writer::tag(
        'label',
        get_string('select_course', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small']
    );
    $courseopts = ['' => '...'];
    foreach ($courses as $c) {
        $cgroups = class_move_engine::course_groups((int) $c->id);
        if (!empty($cgroups)) {
            $courseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
        }
    }
    echo html_writer::select(
        $courseopts,
        'courseid',
        $selectedcourse,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    if ($selectedcourse) {
        $coursegroups = class_move_engine::course_groups((int) $selectedcourse);
        echo html_writer::start_div('');
        echo html_writer::tag(
            'label',
            get_string('from_group', 'local_meetinghouse_transcript'),
            ['class' => 'form-label small']
        );
        $fromgroupopts = ['' => '...'];
        foreach ($coursegroups as $g) {
            $count = $DB->count_records('groups_members', ['groupid' => $g->id]);
            $fromgroupopts[$g->id] = format_string($g->name) . " ({$count})";
        }
        echo html_writer::select(
            $fromgroupopts,
            'fromgroup',
            $selectedfrom,
            false,
            ['class' => 'form-select form-select-sm']
        );
        echo html_writer::end_div();
    }
    echo html_writer::tag(
        'button',
        get_string('apply', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
    );

    echo html_writer::end_tag('form');

    // Show group members if a group is selected.
    if ($selectedfrom && $selectedcourse) {
        $fromgroup = local_meetinghouse_transcript_groups_require_group($selectedfrom);
        $members = local_meetinghouse_transcript_groups_members($selectedfrom);
        $coursegroups = class_move_engine::course_groups((int) $selectedcourse);

        if (empty($members)) {
            echo $OUTPUT->notification(get_string('group_empty', 'local_meetinghouse_transcript'), 'info');
        } else {
            echo html_writer::start_tag('form', [
                'method' => 'post',
                'action' => (new moodle_url($PAGE->url, ['tab' => 'move']))->out(false),
            ]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'movestudents']);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'fromgroup', 'value' => $selectedfrom]);

            // Destination group selector.
            echo html_writer::start_div('d-flex gap-2 align-items-end mb-3');
            echo html_writer::start_div('');
            echo html_writer::tag(
                'label',
                get_string('move_to', 'local_meetinghouse_transcript'),
                ['class' => 'form-label small fw-bold']
            );
            $togroupopts = [];
            foreach ($coursegroups as $g) {
                if ($g->id != $selectedfrom) {
                    $togroupopts[$g->id] = format_string($g->name);
                }
            }
            if (empty($togroupopts)) {
                echo html_writer::tag(
                    'p',
                    get_string('no_other_groups', 'local_meetinghouse_transcript'),
                    ['class' => 'text-warning']
                );
            } else {
                echo html_writer::select(
                    $togroupopts,
                    'togroup',
                    '',
                    false,
                    ['class' => 'form-select form-select-sm', 'required' => 'required']
                );
            }
            echo html_writer::end_div();
            echo html_writer::end_div();

            // One core toggle button ticks or clears every student box.
            echo html_writer::start_div('mb-2 d-flex gap-2');
            echo $OUTPUT->render(new \core\output\checkbox_toggleall('mhgroups-users', true, [
                'id' => 'mhgroups-users-toggle',
                'name' => 'mhgroups-users-toggle',
                'classes' => 'btn-sm btn-outline-secondary',
                'selectall' => get_string('select_all', 'local_meetinghouse_transcript'),
                'deselectall' => get_string('select_none', 'local_meetinghouse_transcript'),
            ], true));
            echo html_writer::end_div();

            // Student table.
            echo '<table class="table table-sm table-striped"><thead><tr>'
                . '<th style="width:40px"></th>'
                . '<th>' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
                . '<th>' . get_string('email') . '</th>'
                . '</tr></thead><tbody>';

            foreach ($members as $m) {
                echo '<tr>'
                    . '<td>' . $OUTPUT->render(new \core\output\checkbox_toggleall('mhgroups-users', false, [
                        'id' => 'mhgroups-user-' . (int) $m->id,
                        'name' => 'userids[]',
                        'value' => (int) $m->id,
                        'classes' => 'form-check-input',
                        'label' => s(fullname($m)),
                        'labelclasses' => 'accesshide',
                    ])) . '</td>'
                    . '<td>' . s(fullname($m)) . '</td>'
                    . '<td class="text-muted small">' . s($m->email) . '</td>'
                    . '</tr>';
            }
            echo '</tbody></table>';

            if (!empty($togroupopts)) {
                echo html_writer::tag('button', get_string('move_selected', 'local_meetinghouse_transcript'), [
                    'type' => 'submit', 'class' => 'btn btn-warning',
                ]);
            }

            echo html_writer::end_tag('form');
        }
    }
} else if ($tab === 'promote') {
    // Promote students tab.
    echo $OUTPUT->heading(get_string('promote_students_heading', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag(
        'p',
        get_string('promote_students_desc', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );

    $selectedsourcecourse = optional_param('sourcecourse', 0, PARAM_INT);
    $selectedsourcegroup = optional_param('sourcegroup', 0, PARAM_INT);
    if ($selectedsourcecourse && !class_move_engine::course_allowed($selectedsourcecourse)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_course', 'local_meetinghouse_transcript'));
    }

    // Step 1: source course + source group (GET form for round-trip).
    echo html_writer::start_tag('form', [
        'method' => 'get',
        'class' => 'd-flex gap-2 align-items-end mb-4 flex-wrap',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'promote']);

    echo html_writer::start_div('');
    echo html_writer::tag(
        'label',
        get_string('promote_source_course', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    $sourcecourseopts = ['' => '...'];
    foreach ($courses as $c) {
        $cgroups = class_move_engine::course_groups((int) $c->id);
        if (!empty($cgroups)) {
            $sourcecourseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
        }
    }
    echo html_writer::select(
        $sourcecourseopts,
        'sourcecourse',
        $selectedsourcecourse,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    if ($selectedsourcecourse) {
        $sourcecoursegroups = class_move_engine::course_groups((int) $selectedsourcecourse);
        echo html_writer::start_div('');
        echo html_writer::tag(
            'label',
            get_string('promote_source_group', 'local_meetinghouse_transcript'),
            ['class' => 'form-label small fw-bold']
        );
        $sgopts = ['' => '...'];
        foreach ($sourcecoursegroups as $g) {
            $cnt = $DB->count_records('groups_members', ['groupid' => $g->id]);
            $sgopts[$g->id] = format_string($g->name) . " ({$cnt})";
        }
        echo html_writer::select(
            $sgopts,
            'sourcegroup',
            $selectedsourcegroup,
            false,
            ['class' => 'form-select form-select-sm']
        );
        echo html_writer::end_div();
    }
    echo html_writer::tag(
        'button',
        get_string('apply', 'local_meetinghouse_transcript'),
        ['type' => 'submit', 'class' => 'btn btn-sm btn-outline-secondary']
    );
    echo html_writer::end_tag('form');

    // Step 2: members + destination + action (POST form once source group is chosen).
    if ($selectedsourcegroup && $selectedsourcecourse) {
        $sourcegroup = local_meetinghouse_transcript_groups_require_group($selectedsourcegroup);
        $members = local_meetinghouse_transcript_groups_members($selectedsourcegroup);

        if (empty($members)) {
            echo $OUTPUT->notification(get_string('group_empty', 'local_meetinghouse_transcript'), 'info');
        } else {
            echo html_writer::start_tag('form', [
                'method' => 'post',
                'action' => (new moodle_url($PAGE->url, ['tab' => 'promote']))->out(false),
            ]);
            echo html_writer::empty_tag(
                'input',
                ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]
            );
            echo html_writer::empty_tag(
                'input',
                ['type' => 'hidden', 'name' => 'action', 'value' => 'promotestudents']
            );
            echo html_writer::empty_tag(
                'input',
                ['type' => 'hidden', 'name' => 'sourcegroup', 'value' => $selectedsourcegroup]
            );

            // Destination row: course + existing group + or new group name.
            echo html_writer::start_div('row g-3 mb-3', ['style' => 'max-width:900px']);

            // Destination course.
            echo html_writer::start_div('col-md-4');
            echo html_writer::tag(
                'label',
                get_string('promote_dest_course', 'local_meetinghouse_transcript'),
                ['class' => 'form-label small fw-bold']
            );
            $destcourseopts = ['' => '...'];
            foreach ($courses as $c) {
                if ((int) $c->id === (int) $selectedsourcecourse) {
                    continue;
                }
                $destcourseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
            }
            echo html_writer::select(
                $destcourseopts,
                'destcourse',
                '',
                false,
                ['class' => 'form-select form-select-sm', 'required' => 'required', 'id' => 'destcourse']
            );
            echo html_writer::end_div();

            // Destination existing group (populated by JS).
            echo html_writer::start_div('col-md-4');
            echo html_writer::tag(
                'label',
                get_string('promote_dest_group', 'local_meetinghouse_transcript'),
                ['class' => 'form-label small fw-bold']
            );
            echo '<select name="destgroup" id="destgroup" class="form-select form-select-sm"'
                . ' data-groups="' . s(local_meetinghouse_transcript_groups_by_course_json($allgroups)) . '">'
                . '<option value="0">' . get_string('no_group', 'local_meetinghouse_transcript') . '</option>'
                . '</select>';
            echo html_writer::tag(
                'div',
                get_string('promote_dest_group_help', 'local_meetinghouse_transcript'),
                ['class' => 'text-muted small']
            );
            echo html_writer::end_div();

            // Or new group name.
            echo html_writer::start_div('col-md-4');
            echo html_writer::tag(
                'label',
                get_string('or_create_group', 'local_meetinghouse_transcript'),
                ['class' => 'form-label small fw-bold']
            );
            echo html_writer::empty_tag('input', [
                'type' => 'text', 'name' => 'newgroupname',
                'class' => 'form-control form-control-sm',
                'placeholder' => get_string('new_group_placeholder', 'local_meetinghouse_transcript'),
            ]);
            echo html_writer::end_div();
            echo html_writer::end_div(); // Closes the row.

            // Source-handling radio.
            echo html_writer::start_div('card bg-light mb-3', ['style' => 'max-width:900px']);
            echo html_writer::start_div('card-body p-3');
            echo html_writer::tag(
                'label',
                get_string('promote_source_action', 'local_meetinghouse_transcript'),
                ['class' => 'form-label fw-bold mb-2']
            );

            // The role swap leads because it is the only option that leaves
            // group membership intact, and therefore the only one that keeps
            // the finished level on the student's transcript.
            $hasformerrole =
                \local_meetinghouse_transcript\promotion_engine::get_completed_roleid() > 0;
            if (!$hasformerrole) {
                echo $OUTPUT->notification(
                    get_string('promote_no_former_role_warning', 'local_meetinghouse_transcript'),
                    'warning'
                );
            }

            $opts = [
                'completedrole' => 'promote_action_completedrole',
                'keep'          => 'promote_action_keep',
                'completed'     => 'promote_action_completed',
                'unenrol'       => 'promote_action_unenrol',
            ];
            $default = $hasformerrole ? 'completedrole' : 'keep';
            foreach ($opts as $val => $strkey) {
                $unavailable = ($val === 'completedrole' && !$hasformerrole);
                $attrs = [
                    'type' => 'radio', 'name' => 'sourceaction', 'value' => $val,
                    'id' => 'sa_' . $val, 'class' => 'form-check-input',
                ];
                if ($val === $default) {
                    $attrs['checked'] = 'checked';
                }
                if ($unavailable) {
                    $attrs['disabled'] = 'disabled';
                }
                echo html_writer::start_div('form-check');
                echo html_writer::empty_tag('input', $attrs);
                $label = get_string($strkey, 'local_meetinghouse_transcript');
                if ($unavailable) {
                    $label .= ' '
                        . get_string('promote_action_unavailable', 'local_meetinghouse_transcript');
                }
                echo html_writer::tag('label', $label, [
                    'for' => 'sa_' . $val,
                    'class' => 'form-check-label' . ($unavailable ? ' text-muted' : ''),
                ]);
                echo html_writer::end_div();
            }
            echo html_writer::end_div();
            echo html_writer::end_div();

            // One core toggle button ticks or clears every student box.
            echo html_writer::start_div('mb-2 d-flex gap-2');
            echo $OUTPUT->render(new \core\output\checkbox_toggleall('mhgroups-users', true, [
                'id' => 'mhgroups-users-toggle',
                'name' => 'mhgroups-users-toggle',
                'classes' => 'btn-sm btn-outline-secondary',
                'selectall' => get_string('select_all', 'local_meetinghouse_transcript'),
                'deselectall' => get_string('select_none', 'local_meetinghouse_transcript'),
            ], true));
            echo html_writer::end_div();

            // Member table (alphabetised firstname, lastname).
            $membersarr = array_values($members);
            usort($membersarr, function ($a, $b) {
                $cmp = strcasecmp($a->firstname ?? '', $b->firstname ?? '');
                if ($cmp !== 0) {
                    return $cmp;
                }
                return strcasecmp($a->lastname ?? '', $b->lastname ?? '');
            });

            echo '<table class="table table-sm table-striped"><thead><tr>'
                . '<th style="width:40px"></th>'
                . '<th>' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
                . '<th>' . get_string('email') . '</th>'
                . '</tr></thead><tbody>';

            foreach ($membersarr as $m) {
                echo '<tr>'
                    . '<td>' . $OUTPUT->render(new \core\output\checkbox_toggleall('mhgroups-users', false, [
                        'id' => 'mhgroups-user-' . (int) $m->id,
                        'name' => 'userids[]',
                        'value' => (int) $m->id,
                        'classes' => 'form-check-input',
                        'label' => s(fullname($m)),
                        'labelclasses' => 'accesshide',
                    ])) . '</td>'
                    . '<td>' . s(fullname($m)) . '</td>'
                    . '<td class="text-muted small">' . s($m->email) . '</td>'
                    . '</tr>';
            }
            echo '</tbody></table>';

            echo html_writer::tag(
                'button',
                get_string('promote_submit', 'local_meetinghouse_transcript', format_string($sourcegroup->name)),
                [
                'type' => 'submit', 'class' => 'btn btn-primary',
                ]
            );

            echo html_writer::end_tag('form');

            $PAGE->requires->js_call_amd(
                'local_meetinghouse_transcript/group_picker',
                'init',
                ['destcourse', 'destgroup', true]
            );
        }
    }
} else if ($tab === 'history') {
    // Promotion history tab.
    echo $OUTPUT->heading(get_string('promote_history_heading', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag(
        'p',
        get_string('promote_history_desc', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );

    [$whereclause, $params] = local_meetinghouse_transcript_promotions_filter_sql();

    // Filter form (GET).
    $datefrom = optional_param('datefrom', '', PARAM_RAW);
    $dateto = optional_param('dateto', '', PARAM_RAW);
    $fsourcecourse = optional_param('f_sourcecourse', 0, PARAM_INT);
    $fdestcourse = optional_param('f_destcourse', 0, PARAM_INT);
    $fsourceaction = optional_param('f_sourceaction', '', PARAM_ALPHA);
    $fpromotedby = optional_param('f_promotedby', 0, PARAM_INT);
    $fstudent = trim(optional_param('f_student', '', PARAM_TEXT));

    // Build course options (only courses that appear in promotions; alphabetised).
    $usedsourcecourses = $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.shortname, c.fullname
           FROM {local_meetinghouse_transcript_promotions} p
           JOIN {course} c ON c.id = p.sourcecourseid
       ORDER BY c.shortname ASC"
    );
    $useddestcourses = $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.shortname, c.fullname
           FROM {local_meetinghouse_transcript_promotions} p
           JOIN {course} c ON c.id = p.destcourseid
       ORDER BY c.shortname ASC"
    );
    $usedpromoters = $DB->get_records_sql(
        "SELECT DISTINCT u.id, u.firstname, u.lastname
           FROM {local_meetinghouse_transcript_promotions} p
           JOIN {user} u ON u.id = p.promotedby
       ORDER BY u.firstname ASC, u.lastname ASC"
    );

    $sourcecourseopts = [0 => get_string('any', 'local_meetinghouse_transcript')];
    foreach ($usedsourcecourses as $c) {
        $sourcecourseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
    }
    $destcourseopts = [0 => get_string('any', 'local_meetinghouse_transcript')];
    foreach ($useddestcourses as $c) {
        $destcourseopts[$c->id] = format_string($c->shortname ?: $c->fullname);
    }
    $promoteropts = [0 => get_string('any', 'local_meetinghouse_transcript')];
    foreach ($usedpromoters as $u) {
        $promoteropts[$u->id] = trim($u->firstname . ' ' . $u->lastname);
    }
    $actionopts = [
        '' => get_string('any', 'local_meetinghouse_transcript'),
        'keep' => get_string('promote_action_keep_short', 'local_meetinghouse_transcript'),
        'completedrole' => get_string('promote_action_completedrole_short', 'local_meetinghouse_transcript'),
        'completed' => get_string('promote_action_completed_short', 'local_meetinghouse_transcript'),
        'unenrol' => get_string('promote_action_unenrol_short', 'local_meetinghouse_transcript'),
        'move' => get_string('promote_action_move_short', 'local_meetinghouse_transcript'),
    ];

    echo html_writer::start_tag('form', [
        'method' => 'get',
        'class' => 'mb-3',
    ]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'tab', 'value' => 'history']);

    echo html_writer::start_div('row g-2', ['style' => 'max-width:1100px']);

    // Date from.
    echo html_writer::start_div('col-md-2');
    echo html_writer::tag(
        'label',
        get_string('promote_history_from', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'date', 'name' => 'datefrom', 'value' => s($datefrom),
        'class' => 'form-control form-control-sm',
    ]);
    echo html_writer::end_div();

    // Date to.
    echo html_writer::start_div('col-md-2');
    echo html_writer::tag(
        'label',
        get_string('promote_history_to', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'date', 'name' => 'dateto', 'value' => s($dateto),
        'class' => 'form-control form-control-sm',
    ]);
    echo html_writer::end_div();

    // Student search.
    echo html_writer::start_div('col-md-3');
    echo html_writer::tag(
        'label',
        get_string('promote_history_student', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::empty_tag('input', [
        'type' => 'text', 'name' => 'f_student', 'value' => s($fstudent),
        'class' => 'form-control form-control-sm',
        'placeholder' => get_string('promote_history_student_help', 'local_meetinghouse_transcript'),
    ]);
    echo html_writer::end_div();

    // Source action.
    echo html_writer::start_div('col-md-2');
    echo html_writer::tag(
        'label',
        get_string('promote_history_action', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::select(
        $actionopts,
        'f_sourceaction',
        $fsourceaction,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    // Source course.
    echo html_writer::start_div('col-md-3');
    echo html_writer::tag(
        'label',
        get_string('promote_history_sourcecourse', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::select(
        $sourcecourseopts,
        'f_sourcecourse',
        $fsourcecourse,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    // Dest course.
    echo html_writer::start_div('col-md-3');
    echo html_writer::tag(
        'label',
        get_string('promote_history_destcourse', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::select(
        $destcourseopts,
        'f_destcourse',
        $fdestcourse,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    // Promoted by.
    echo html_writer::start_div('col-md-3');
    echo html_writer::tag(
        'label',
        get_string('promote_history_promotedby', 'local_meetinghouse_transcript'),
        ['class' => 'form-label small fw-bold']
    );
    echo html_writer::select(
        $promoteropts,
        'f_promotedby',
        $fpromotedby,
        false,
        ['class' => 'form-select form-select-sm']
    );
    echo html_writer::end_div();

    // Buttons.
    echo html_writer::start_div('col-md-3 d-flex align-items-end gap-2');
    echo html_writer::tag('button', get_string('filter', 'local_meetinghouse_transcript'), [
        'type' => 'submit', 'class' => 'btn btn-sm btn-primary',
    ]);
    echo html_writer::tag('a', get_string('reset', 'local_meetinghouse_transcript'), [
        'href' => (new moodle_url($PAGE->url, ['tab' => 'history']))->out(false),
        'class' => 'btn btn-sm btn-outline-secondary',
    ]);
    echo html_writer::end_div();

    echo html_writer::end_div(); // Closes the row.
    echo html_writer::end_tag('form');

    // Pagination.
    $page = optional_param('page', 0, PARAM_INT);
    $perpage = 50;
    $offset = $page * $perpage;

    // Count total matching rows.
    $countsql = "SELECT COUNT('x')
                   FROM {local_meetinghouse_transcript_promotions} p
              LEFT JOIN {user} u ON u.id = p.userid
                  WHERE {$whereclause}";
    $total = (int) $DB->count_records_sql($countsql, $params);

    if ($total === 0) {
        echo $OUTPUT->notification(get_string('promote_history_empty', 'local_meetinghouse_transcript'), 'info');
    } else {
        // Export CSV link (preserves filters via current URL params).
        $exporturl = new moodle_url($PAGE->url, [
            'tab' => 'history',
            'export' => 'csv',
            'sesskey' => sesskey(),
            'datefrom' => $datefrom,
            'dateto' => $dateto,
            'f_sourcecourse' => $fsourcecourse,
            'f_destcourse' => $fdestcourse,
            'f_sourceaction' => $fsourceaction,
            'f_promotedby' => $fpromotedby,
            'f_student' => $fstudent,
        ]);
        echo html_writer::start_div('d-flex justify-content-between align-items-center mb-2');
        echo html_writer::tag(
            'span',
            get_string('promote_history_count', 'local_meetinghouse_transcript', $total),
            ['class' => 'text-muted small']
        );
        echo html_writer::tag(
            'a',
            get_string('export_csv', 'local_meetinghouse_transcript'),
            ['href' => $exporturl->out(false), 'class' => 'btn btn-sm btn-outline-secondary']
        );
        echo html_writer::end_div();

        $sql = "SELECT p.id, p.timepromoted, p.sourceaction,
                       p.userid, p.promotedby,
                       p.sourcecourseid, p.sourcegroupid,
                       p.destcourseid, p.destgroupid,
                       u.firstname AS sfirstname, u.lastname AS slastname,
                       sc.shortname AS sourcecourse, sg.name AS sourcegroup,
                       dc.shortname AS destcourse, dg.name AS destgroup,
                       pb.firstname AS pbfirstname, pb.lastname AS pblastname
                  FROM {local_meetinghouse_transcript_promotions} p
             LEFT JOIN {user} u ON u.id = p.userid
             LEFT JOIN {course} sc ON sc.id = p.sourcecourseid
             LEFT JOIN {course} dc ON dc.id = p.destcourseid
             LEFT JOIN {groups} sg ON sg.id = p.sourcegroupid
             LEFT JOIN {groups} dg ON dg.id = p.destgroupid
             LEFT JOIN {user} pb ON pb.id = p.promotedby
                 WHERE {$whereclause}
              ORDER BY p.timepromoted DESC, u.firstname ASC, u.lastname ASC";
        $rows = $DB->get_records_sql($sql, $params, $offset, $perpage);

        $actionlabels = [
            'keep' => get_string('promote_action_keep_short', 'local_meetinghouse_transcript'),
            'completedrole' => get_string('promote_action_completedrole_short', 'local_meetinghouse_transcript'),
            'completed' => get_string('promote_action_completed_short', 'local_meetinghouse_transcript'),
            'unenrol' => get_string('promote_action_unenrol_short', 'local_meetinghouse_transcript'),
            'move' => get_string('promote_action_move_short', 'local_meetinghouse_transcript'),
        ];
        $actionbadges = [
            'keep' => 'bg-secondary',
            'completedrole' => 'bg-success',
            'completed' => 'bg-success',
            'unenrol' => 'bg-warning text-dark',
            'move' => 'bg-info text-dark',
        ];

        echo '<div class="table-responsive"><table class="table table-sm table-striped"><thead><tr>'
            . '<th>' . get_string('promote_history_when', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('student_name', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('promote_history_from', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('promote_history_to', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('promote_history_action', 'local_meetinghouse_transcript') . '</th>'
            . '<th>' . get_string('promote_history_promotedby', 'local_meetinghouse_transcript') . '</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $deleteduser = get_string('promote_history_deleted_user', 'local_meetinghouse_transcript');
            $deleted = get_string('promote_history_deleted', 'local_meetinghouse_transcript');
            $studentname = trim(($r->sfirstname ?? '') . ' ' . ($r->slastname ?? '')) ?: $deleteduser;
            $promotedby = trim(($r->pbfirstname ?? '') . ' ' . ($r->pblastname ?? '')) ?: $deleteduser;
            $sourcecourse = $r->sourcecourse ?? $deleted;
            $sourcegroup = $r->sourcegroup ?? $deleted;
            $destcourse = $r->destcourse ?? $deleted;
            $destgroup = $r->destgroup ?? $deleted;
            $badgeclass = $actionbadges[$r->sourceaction] ?? 'bg-secondary';
            $actionlabel = $actionlabels[$r->sourceaction] ?? $r->sourceaction;

            echo '<tr>'
                . '<td class="small text-muted">' . userdate($r->timepromoted, '%Y-%m-%d %H:%M') . '</td>'
                . '<td>' . s($studentname) . '</td>'
                . '<td class="small">' . s($sourcecourse) . ' &rarr; <em>' . s($sourcegroup) . '</em></td>'
                . '<td class="small">' . s($destcourse) . ' &rarr; <em>' . s($destgroup) . '</em></td>'
                . '<td><span class="badge ' . $badgeclass . '">' . s($actionlabel) . '</span></td>'
                . '<td class="small">' . s($promotedby) . '</td>'
                . '</tr>';
        }
        echo '</tbody></table></div>';

        // Pagination bar.
        if ($total > $perpage) {
            $baseurl = new moodle_url($PAGE->url, [
                'tab' => 'history',
                'datefrom' => $datefrom,
                'dateto' => $dateto,
                'f_sourcecourse' => $fsourcecourse,
                'f_destcourse' => $fdestcourse,
                'f_sourceaction' => $fsourceaction,
                'f_promotedby' => $fpromotedby,
                'f_student' => $fstudent,
            ]);
            echo $OUTPUT->paging_bar($total, $page, $perpage, $baseurl);
        }
    }
}

echo $OUTPUT->footer();
