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
 * Manage Schedule: assign teachers to classes and timeslots.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/group/lib.php');
require_login();
require_capability('local/meetinghouse_hub:manageschedule', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$filterclassid = optional_param('classid', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/schedule.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('manageschedule', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('manageschedule', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();
$daynames = [
    0 => get_string('sunday', 'local_meetinghouse_hub'),
    1 => get_string('monday', 'local_meetinghouse_hub'),
    2 => get_string('tuesday', 'local_meetinghouse_hub'),
    3 => get_string('wednesday', 'local_meetinghouse_hub'),
    4 => get_string('thursday', 'local_meetinghouse_hub'),
    5 => get_string('friday', 'local_meetinghouse_hub'),
    6 => get_string('saturday', 'local_meetinghouse_hub'),
];
// The day pickers and grids run from the teaching week's first day.
$days = [];
foreach (\local_meetinghouse_hub\work_week::all_day_numbers() as $d) {
    $days[$d] = $daynames[$d];
}
$dayshort = [
    0 => get_string('sun', 'calendar'),
    1 => get_string('mon', 'calendar'),
    2 => get_string('tue', 'calendar'),
    3 => get_string('wed', 'calendar'),
    4 => get_string('thu', 'calendar'),
    5 => get_string('fri', 'calendar'),
    6 => get_string('sat', 'calendar'),
];
// The days ticked by default are the suite's teaching week.
$workdays = \local_meetinghouse_hub\work_week::day_numbers();

// Schools are kept apart: a non-admin only schedules, lists or removes
// assignments on classes of their own school, and only offers or accepts
// teachers who are staff of that school. Every id in the request comes from
// the browser, so each one is checked against that scope.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$foreignnotice = '';
if ($filterclassid && !$scope->can_see_class($filterclassid)) {
    $foreignnotice = $scope->foreign_message();
    $filterclassid = 0;
}
// A schedule entry belongs to the school of its class; an entry with no
// class belongs to no school and is a site admin's to remove.
$entriesinscope = function (array $entryids) use ($scope, $DB): array {
    $entryids = array_values(array_filter(array_map('intval', $entryids)));
    if (empty($entryids)) {
        return [];
    }
    if ($scope->sees_all()) {
        return $entryids;
    }
    [$insql, $inparams] = $DB->get_in_or_equal($entryids, SQL_PARAMS_NAMED, 'e');
    [$scopesql, $scopeparams] = $scope->class_sql('cl.groupid');
    return array_map('intval', $DB->get_fieldset_sql(
        "SELECT s.id FROM {local_meetinghouse_hub_schedule} s JOIN {local_meetinghouse_hub_classes} cl ON cl.id = s.classid
          WHERE s.id $insql AND $scopesql",
        $inparams + $scopeparams
    ));
};

// Handle add - assign teacher to a class.
if ($action === 'add' && confirm_sesskey()) {
    $userid = required_param('userid', PARAM_INT);
    $classid = required_param('classid', PARAM_INT);
    if (!$scope->can_see_class($classid) || !$scope->can_see_staff($userid)) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $selecteddays = optional_param_array('days', [], PARAM_INT);
    $timeslotid = optional_param('timeslotid', 0, PARAM_INT);
    $effectivefrom = required_param('effectivefrom', PARAM_TEXT);
    $effectiveto = optional_param('effectiveto', '', PARAM_TEXT);

    if (empty($selecteddays)) {
        redirect(
            $PAGE->url,
            get_string('sched_nodays', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Get class details.
    $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid], '*', MUST_EXIST);

    // Resolved before anything is written, so a site with no teaching role
    // gets a notice and no half-made assignment.
    $teacherroleid = \local_meetinghouse_hub\teaching_role::resolve();
    if (!$teacherroleid) {
        redirect(
            $PAGE->url,
            get_string(
                'teachingrolemissing',
                'local_meetinghouse_hub',
                \local_meetinghouse_hub\teaching_role::DEFAULT_SHORTNAME
            ),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // A teacher covers the whole shift unless one time slot of it is chosen.
    if ($timeslotid) {
        $slot = $DB->get_record('local_meetinghouse_hub_timeslots', ['id' => $timeslotid]);
        if (!$slot || (int) $slot->shiftid !== (int) $class->shiftid) {
            redirect(
                $PAGE->url,
                get_string('timeslotnotinshift', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        $timeslots = [$slot];
    } else {
        $timeslots = $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $class->shiftid], 'sortorder ASC');
    }
    if (empty($timeslots)) {
        redirect(
            $PAGE->url,
            get_string('sched_noslots', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $from = strtotime($effectivefrom);
    $to = !empty($effectiveto) ? strtotime($effectiveto) : null;

    // Auto-enrol teacher in course and add to group. Enrolment comes through
    // the course's manual method; with none enabled the teacher could not
    // enter the course, so nothing is written and the notice says why.
    $coursecontext = context_course::instance($class->courseid);
    if (!is_enrolled($coursecontext, $userid)) {
        $enrolplugin = enrol_get_plugin('manual');
        $manualinstance = null;
        foreach (enrol_get_instances($class->courseid, true) as $inst) {
            if ($inst->enrol === 'manual') {
                $manualinstance = $inst;
                break;
            }
        }
        if (!$enrolplugin || !$manualinstance) {
            redirect(
                $PAGE->url,
                get_string(
                    'assign_noenrolmethod',
                    'local_meetinghouse_hub',
                    format_string($DB->get_field('course', 'shortname', ['id' => $class->courseid]))
                ),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        $enrolplugin->enrol_user($manualinstance, $userid, $teacherroleid);
    }
    // Closeout withdraws the teaching role when a class ends but leaves the
    // enrolment, so a teacher coming back to this course arrives enrolled
    // and roleless. Whatever closeout took away, assignment gives back. The
    // test is for the plain course-level grant closeout owns: a role
    // inherited from a category or the site is not what it withdraws, so it
    // must not stand in for it.
    if (
        is_enrolled($coursecontext, $userid) && !$DB->record_exists('role_assignments', [
            'roleid' => $teacherroleid, 'userid' => $userid, 'contextid' => $coursecontext->id,
            'component' => '', 'itemid' => 0])
    ) {
        role_assign($teacherroleid, $userid, $coursecontext->id);
    }
    if (!groups_is_member($class->groupid, $userid)) {
        groups_add_member($class->groupid, $userid);
    }

    // Get location from class.
    $building = '';
    if ($class->buildingid) {
        $brecord = $DB->get_record('local_meetinghouse_hub_buildings', ['id' => $class->buildingid]);
        if ($brecord) {
            $building = $brecord->name;
        }
    }
    $classroom = '';
    $floor = '';
    if ($class->roomid) {
        $rmrecord = $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $class->roomid]);
        if ($rmrecord) {
            $classroom = $rmrecord->name;
            $floor = $rmrecord->floor ?: '';
        }
    }

    $warnings = [];
    $added = 0;
    $skippedsame = 0;
    foreach ($selecteddays as $dow) {
        if (!isset($days[$dow])) {
            continue;
        }

        foreach ($timeslots as $ts) {
            // Conflict = an existing schedule entry for this teacher, at the same
            // timeslot and dayofweek, whose date range actually OVERLAPS with the
            // new assignment's date range. A future assignment (e.g. starts next
            // week) should not block an assignment for today.
            //
            // Standard range-overlap test:  new.from <= old.to  AND  new.to >= old.from
            // -  If old.effectiveto is NULL, treat as "forever" (old.to >= anything).
            // -  If new.to is NULL, treat as "forever" by passing PHP_INT_MAX as :newto.
            $newto = $to ?? PHP_INT_MAX;
            $existing = $DB->get_record_sql(
                "SELECT s.id, s.classid,
                        co.shortname AS courseshortname,
                        g.name AS groupname
                   FROM {local_meetinghouse_hub_schedule} s
              LEFT JOIN {local_meetinghouse_hub_classes} c ON c.id = s.classid
              LEFT JOIN {course} co ON co.id = c.courseid
              LEFT JOIN {groups} g ON g.id = c.groupid
                  WHERE s.userid = :userid
                    AND s.timeslotid = :slot
                    AND s.dayofweek = :dow
                    AND s.effectivefrom <= :newto
                    AND (s.effectiveto IS NULL OR s.effectiveto >= :newfrom)",
                [
                    'userid' => $userid,
                    'slot' => $ts->id,
                    'dow' => $dow,
                    'newfrom' => $from,
                    'newto' => $newto,
                ]
            );
            if ($existing) {
                // Same class  -  idempotent no-op, don't warn.
                if ((int) $existing->classid === (int) $classid) {
                    $skippedsame++;
                    continue;
                }
                // Different class  -  real conflict, show which one.
                $conflictparts = [];
                if (!empty($existing->courseshortname)) {
                    $conflictparts[] = format_string($existing->courseshortname);
                }
                if (!empty($existing->groupname)) {
                    $conflictparts[] = format_string($existing->groupname);
                }
                $conflict = !empty($conflictparts)
                    ? implode(' - ', $conflictparts)
                    : get_string('sched_classnumber', 'local_meetinghouse_hub', (int) $existing->classid);
                $warnings[] = get_string('sched_conflict', 'local_meetinghouse_hub', (object) [
                    'day' => $days[$dow],
                    'slot' => format_string($ts->name),
                    'class' => $conflict,
                ]);
                continue;
            }

            $record = new stdClass();
            $record->userid = $userid;
            $record->timeslotid = $ts->id;
            $record->dayofweek = $dow;
            $record->courseid = $class->courseid;
            $record->groupid = $class->groupid;
            $record->building = $building ?: null;
            $record->floor = $floor ?: null;
            $record->classroom = $classroom ?: null;
            $record->campusid = $class->campusid;
            $record->buildingid = $class->buildingid;
            $record->roomid = $class->roomid;
            $record->classid = $classid;
            $record->effectivefrom = $from;
            $record->effectiveto = $to;
            $record->iscore = optional_param('iscore', 1, PARAM_INT) ? 1 : 0;
            $record->timecreated = $now;
            $record->timemodified = $now;
            $DB->insert_record('local_meetinghouse_hub_schedule', $record);
            $added++;
        }
    }

    // A membership coverage made for one day is the assignment's now that
    // schedule rows rely on it, so the morning-after revoke must leave it
    // alone. An assignment that wrote nothing changes nothing here.
    if ($added + $skippedsame > 0) {
        $DB->execute(
            "UPDATE {groups_members} SET component = '', itemid = 0
                       WHERE groupid = :groupid AND userid = :userid AND component = :component",
            ['groupid' => $class->groupid, 'userid' => $userid, 'component' => \local_meetinghouse_hub\coverage::COMPONENT]
        );
    }

    // Build user-facing message.
    $parts = [];
    $parts[] = $added === 1
        ? get_string('sched_addedone', 'local_meetinghouse_hub')
        : get_string('sched_added', 'local_meetinghouse_hub', $added);
    if ($skippedsame > 0) {
        $parts[] = get_string('sched_skippedsame', 'local_meetinghouse_hub', $skippedsame);
    }
    $msg = implode(' ', $parts);
    if (!empty($warnings)) {
        $msg .= ' ' . get_string('sched_conflicts', 'local_meetinghouse_hub', implode('; ', $warnings));
    }

    if ($added > 0) {
        \local_meetinghouse_hub\notify::assigned($userid, $class, $from);
    }

    // Pick notification level  -  error if nothing happened at all.
    if ($added === 0 && $skippedsame === 0 && !empty($warnings)) {
        $level = \core\output\notification::NOTIFY_ERROR;
    } else if (!empty($warnings)) {
        $level = \core\output\notification::NOTIFY_WARNING;
    } else {
        $level = \core\output\notification::NOTIFY_SUCCESS;
    }

    $redirecturl = $filterclassid ? new moodle_url($PAGE->url, ['classid' => $filterclassid]) : $PAGE->url;
    redirect($redirecturl, $msg, null, $level);
}

// Build the redirect URL preserving both teacher and class filters so the
// admin doesn't bounce back to the unfiltered list after every removal.
$preserve = [];
$pftid = optional_param('filterteacher', 0, PARAM_INT);
if ($pftid) {
    $preserve['filterteacher'] = $pftid;
}
if ($filterclassid) {
    $preserve['classid'] = $filterclassid;
}
$redirecturl = !empty($preserve) ? new moodle_url($PAGE->url, $preserve) : $PAGE->url;

// Deleting rows takes a teacher off a class, so the course role and the class
// group the rows were holding open must go with them, as when a class ends.
$deleterows = function (array $ids) use ($DB): string {
    [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'd');
    $rows = $DB->get_records_select(
        'local_meetinghouse_hub_schedule',
        "id $insql AND classid IS NOT NULL",
        $inparams,
        '',
        'id, userid, classid'
    );
    $DB->delete_records_select('local_meetinghouse_hub_schedule', "id $insql", $inparams);
    $pairs = [];
    foreach ($rows as $row) {
        $pairs[$row->userid . ':' . $row->classid] = $row;
    }
    $withdrawn = [];
    foreach ($pairs as $row) {
        $withdrawn = array_merge(
            $withdrawn,
            \local_meetinghouse_hub\closeout::release((int) $row->userid, (int) $row->classid)
        );
    }
    return \local_meetinghouse_hub\closeout::notice($withdrawn);
};

if ($action === 'delete' && confirm_sesskey() && $id) {
    if (!$entriesinscope([$id])) {
        redirect($redirecturl, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $notice = $deleterows([$id]);
    redirect(
        $redirecturl,
        get_string('sched_deleted', 'local_meetinghouse_hub') . $notice,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Bulk delete: checkbox-driven removal of multiple schedule entries at once.
// Lets the admin drop a teacher from N days in a single round trip instead of
// clicking the per-cell X repeatedly.
if ($action === 'bulkdelete' && confirm_sesskey()) {
    $delids = optional_param_array('delids', [], PARAM_INT);
    $requested = count(array_filter(array_map('intval', $delids)));
    $delids = $entriesinscope($delids);
    if ($requested && empty($delids)) {
        redirect($redirecturl, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (empty($delids)) {
        redirect(
            $redirecturl,
            get_string('sched_noneselected', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    $notice = $deleterows($delids);
    $count = count($delids);
    redirect(
        $redirecturl,
        ($count === 1 ? get_string('sched_deleted', 'local_meetinghouse_hub')
            : get_string('sched_deletedcount', 'local_meetinghouse_hub', $count)) . $notice,
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Load data.
$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');

// Active classes for the dropdown  -  include derived cohort (from group members).
[$classscopesql, $classscopeparams] = $scope->class_sql('cl.groupid');
$sql = "SELECT cl.id, co.shortname AS courseshortname, g.name AS groupname, sh.name AS shiftname,
               rm.name AS roomname, bld.name AS buildingname, cl.branchid, cl.shiftid,
               cl.ismock,
               br.shortname AS branchshort,
               cht.name AS cohortname,
               COALESCE(cht.id, 0) AS cohortid
          FROM {local_meetinghouse_hub_classes} cl
          JOIN {course} co ON co.id = cl.courseid
          JOIN {groups} g ON g.id = cl.groupid
          JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
     LEFT JOIN {local_meetinghouse_hub_buildings} bld ON bld.id = cl.buildingid
     LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = cl.roomid
     LEFT JOIN {local_meetinghouse_hub_branches} br ON br.id = cl.branchid
     LEFT JOIN (
            SELECT gm.groupid, MIN(c.id) AS cohortid
              FROM {groups_members} gm
              JOIN {cohort_members} cm ON cm.userid = gm.userid
              JOIN {cohort} c ON c.id = cm.cohortid AND c.name <> :staffcohort
             GROUP BY gm.groupid
          ) gc ON gc.groupid = cl.groupid
     LEFT JOIN {cohort} cht ON cht.id = gc.cohortid
         WHERE cl.status = 'active' AND $classscopesql
      ORDER BY co.shortname ASC, g.name ASC";
$staffcohortname = \local_meetinghouse_core\staff_cohort::name();
$activeclasses = $DB->get_records_sql($sql, ['staffcohort' => $staffcohortname] + $classscopeparams);
// A class whose group sits in no cohort is listed under a translated label;
// the list below is grouped and sorted by cohort name in PHP.
foreach ($activeclasses as $cl) {
    if ($cl->cohortname === null) {
        $cl->cohortname = get_string('sched_unassigned', 'local_meetinghouse_hub');
    }
}

// A class carries its tenant's branch name when it has one and nothing when
// it has none; there is no default branch to fall back on.
$branchprefix = function (?string $branch): string {
    return ($branch === null || $branch === '') ? '' : '[' . $branch . '] ';
};

// The text of a class in the two class pickers and the filter notice. The
// long form adds the location and marks a mock class.
$classlabel = function (\stdClass $cl, bool $long = false) use ($branchprefix): string {
    $details = [format_string($cl->shiftname)];
    if ($long && !empty($cl->buildingname)) {
        $details[] = get_string('sched_building', 'local_meetinghouse_hub', format_string($cl->buildingname));
    }
    if ($long && !empty($cl->roomname)) {
        $details[] = format_string($cl->roomname);
    }
    $label = s($branchprefix($cl->branchshort)) . get_string('sched_classoption', 'local_meetinghouse_hub', (object) [
        'course' => format_string($cl->courseshortname),
        'group' => format_string($cl->groupname),
        'details' => implode(', ', $details),
    ]);
    return ($long && !empty($cl->ismock))
        ? get_string('sched_mockoption', 'local_meetinghouse_hub', $label) : $label;
};

// The fullname() call wants every name field the site may be configured to show.
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;

// Teachers come from the staff cohort the core setting names.
$facultycohort = $DB->get_record('cohort', ['name' => $staffcohortname], '*', IGNORE_MULTIPLE);
$teachers = [];
$deptlist = [];
if ($facultycohort) {
    [$staffsql, $staffparams] = $scope->staff_sql('u.id');
    $sql = "SELECT DISTINCT u.id, $namefields, COALESCE(r.department, '') AS department
              FROM {user} u
              JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
         LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
             WHERE u.deleted = 0
               AND (r.status IS NULL OR r.status = 'active')
               AND $staffsql
          ORDER BY u.lastname, u.firstname";
    $teachers = $DB->get_records_sql($sql, ['cohortid' => $facultycohort->id] + $staffparams);
    uasort($teachers, function ($a, $b) {
        return strcmp(fullname($a), fullname($b));
    });
    $deptlist = array_unique(array_filter(array_map(function ($t) {
        return $t->department;
    }, $teachers)));
    sort($deptlist);
}

echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}
if ($foreignnotice !== '') {
    echo $OUTPUT->notification($foreignnotice, 'error');
}

// Assign teacher form.
echo html_writer::tag('h3', get_string('sched_assignheading', 'local_meetinghouse_hub'));
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="add">';
echo '<div class="row g-3">';

// Class selector  -  options grouped by cohort (alphabetized) then class (alphabetized).
echo '<div class="col-md-5">';
echo '<label class="form-label" for="sel-class">' . get_string('class', 'local_meetinghouse_hub') . '</label>';
echo '<select name="classid" id="sel-class" class="form-select" required>';
if ($filterclassid && isset($activeclasses[$filterclassid])) {
    $fc = $activeclasses[$filterclassid];
    echo '<option value="' . (int) $fc->id . '" selected data-shiftid="' . (int) $fc->shiftid
        . '" data-cohort="' . s($fc->cohortname) . '">' . $classlabel($fc) . '</option>';
} else {
    echo '<option value="">' . get_string('sched_selectclass', 'local_meetinghouse_hub') . '</option>';
}
// Build cohort -> classes map for optgroup rendering.
$byccohort = [];
foreach ($activeclasses as $cl) {
    if ($filterclassid && $cl->id == $filterclassid) {
        continue;
    }
    $byccohort[$cl->cohortname][] = $cl;
}
ksort($byccohort, SORT_NATURAL | SORT_FLAG_CASE);
foreach ($byccohort as $cname => $clsgroup) {
    echo '<optgroup label="' . s($cname) . '">';
    foreach ($clsgroup as $cl) {
        echo '<option value="' . (int) $cl->id . '" data-shiftid="' . (int) $cl->shiftid
            . '" data-cohort="' . s($cl->cohortname) . '">' . $classlabel($cl, true) . '</option>';
    }
    echo '</optgroup>';
}
echo '</select></div>';

// Department filter + teacher.
echo '<div class="col-md-2">';
echo '<label class="form-label" for="dept-filter">' . get_string('department', 'local_meetinghouse_hub') . '</label>';
echo '<select class="form-select" id="dept-filter">';
echo '<option value="">' . get_string('all', 'local_meetinghouse_hub') . '</option>';
foreach ($deptlist as $d) {
    echo '<option value="' . s($d) . '">' . s($d) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-3">';
echo '<label class="form-label" for="sel-teacher">' . get_string('teacher', 'local_meetinghouse_hub') . '</label>';
echo '<select name="userid" class="form-select" required id="sel-teacher">';
echo '<option value="">' . get_string('sched_selectteacher', 'local_meetinghouse_hub') . '</option>';
foreach ($teachers as $t) {
    $tlabel = $t->department
        ? get_string(
            'sched_teacherdept',
            'local_meetinghouse_hub',
            (object) ['name' => fullname($t), 'department' => $t->department]
        )
        : fullname($t);
    echo '<option value="' . (int) $t->id . '" data-dept="' . s($t->department) . '">' . s($tlabel) . '</option>';
}
echo '</select></div>';

// Time slot.
$allslots = $DB->get_records('local_meetinghouse_hub_timeslots', null, 'shiftid ASC, sortorder ASC');
$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');
echo '<div class="col-md-3" id="timeslot-container">';
echo '<label class="form-label" for="sel-timeslot">' . get_string('timeslot', 'local_meetinghouse_hub') . '</label>';
echo '<select name="timeslotid" class="form-select" id="sel-timeslot">';
echo '<option value="">' . get_string('sched_wholeshift', 'local_meetinghouse_hub') . '</option>';
foreach ($shifts as $sh) {
    foreach ($allslots as $sl) {
        if ($sl->shiftid == $sh->id) {
            echo '<option value="' . (int) $sl->id . '" data-shiftid="' . (int) $sh->id . '">'
                . get_string('sched_slotoption', 'local_meetinghouse_hub', (object) [
                    'shift' => format_string($sh->name),
                    'slot' => format_string($sl->name),
                    'start' => s($sl->starttime),
                    'end' => s($sl->endtime),
                ]) . '</option>';
        }
    }
}
echo '</select></div>';

// Days.
echo '<div class="col-md-8">';
echo '<label class="form-label">' . get_string('sched_days', 'local_meetinghouse_hub') . '</label><br>';
foreach ($days as $d => $dname) {
    $checked = in_array($d, $workdays) ? ' checked' : '';
    echo '<div class="form-check form-check-inline">';
    echo '<input class="form-check-input" type="checkbox" name="days[]" value="' . $d . '" id="day' . $d . '"' . $checked . '>';
    echo '<label class="form-check-label" for="day' . $d . '">' . s($dname) . '</label></div>';
}
echo '</div>';

// Dates.
echo '<div class="col-md-2">';
echo '<label class="form-label" for="sch-from">' . get_string('from', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="effectivefrom" id="sch-from" class="form-control" value="' . date('Y-m-d') . '" required>';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label" for="sch-to">' . get_string('to', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="effectiveto" id="sch-to" class="form-control">';
echo '</div>';

echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('sched_corehours', 'local_meetinghouse_hub') . '</label>';
echo '<div class="form-check"><input type="checkbox" name="iscore" value="1" '
    . 'id="sch-iscore" class="form-check-input" checked>';
echo '<label for="sch-iscore" class="form-check-label">'
    . get_string('sched_countscore', 'local_meetinghouse_hub') . '</label></div>';
echo '</div>';

echo '<div class="col-12">';
echo '<button type="submit" class="btn btn-primary">' . get_string('sched_assign', 'local_meetinghouse_hub') . '</button>';
echo ' ' . html_writer::link(
    new moodle_url('/local/meetinghouse_hub/classes.php'),
    get_string('sched_manageclasses', 'local_meetinghouse_hub'),
    ['class' => 'btn btn-outline-secondary']
);
echo '</div>';

echo '</div></form>';

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
$PAGE->requires->js_call_amd('local_meetinghouse_hub/schedule', 'init');

// Current assignments.
echo '<hr>' . html_writer::tag('h3', get_string('sched_current', 'local_meetinghouse_hub'));

$filterteacher = optional_param('filterteacher', 0, PARAM_INT);
if ($filterteacher && !$scope->can_see_staff($filterteacher)) {
    $filterteacher = 0;
}

// If a class filter is active (e.g. the admin arrived via the Manage Classes
// "Schedule" button, which passes ?classid=), make it visible and clearable.
// Previously this filter was applied with no on-screen indication, so
// assignments to every other class looked like they had disappeared.
if ($filterclassid && isset($activeclasses[$filterclassid])) {
    $fc = $activeclasses[$filterclassid];
    $clearurl = new moodle_url($PAGE->url, $filterteacher ? ['filterteacher' => $filterteacher] : []);
    echo '<div class="alert alert-info d-flex justify-content-between align-items-center py-2">';
    echo '<span>' . get_string(
        'sched_oneclass',
        'local_meetinghouse_hub',
        html_writer::tag('strong', $classlabel($fc))
    ) . '</span>';
    echo html_writer::link(
        $clearurl,
        get_string('sched_showall', 'local_meetinghouse_hub'),
        ['class' => 'btn btn-sm btn-outline-primary ms-2 text-nowrap']
    );
    echo '</div>';
}

echo '<form method="get" class="mb-3"><div class="row g-2 align-items-end">';
if ($filterclassid) {
    echo '<input type="hidden" name="classid" value="' . $filterclassid . '">';
}
echo '<div class="col-auto"><label class="form-label" for="sch-filterteacher">'
    . get_string('sched_filterteacher', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filterteacher" id="sch-filterteacher" class="form-select"><option value="0">'
    . get_string('all', 'local_meetinghouse_hub') . '</option>';
foreach ($teachers as $t) {
    $sel = ($filterteacher == $t->id) ? ' selected' : '';
    echo '<option value="' . (int) $t->id . '"' . $sel . '>' . s(fullname($t)) . '</option>';
}
echo '</select></div>';
echo '<div class="col-auto"><button type="submit" class="btn btn-secondary">'
    . get_string('filter', 'local_meetinghouse_hub') . '</button></div>';
echo '</div></form>';

// Show assignments that are current OR upcoming (effectivefrom in the future);
// only genuinely expired rows (effectiveto already past) are hidden. Previously
// this clause also required effectivefrom <= now, which meant a freshly created
// future-dated assignment vanished from the list the moment it was saved.
$where = "(sc.effectiveto IS NULL OR sc.effectiveto >= :now)";
$params = ['now' => $now];
if (!$scope->sees_all()) {
    [$entryscopesql, $entryscopeparams] = $scope->class_sql('scl.groupid', 'escope');
    $where .= " AND EXISTS (SELECT 1 FROM {local_meetinghouse_hub_classes} scl WHERE scl.id = sc.classid AND $entryscopesql)";
    $params += $entryscopeparams;
}
if ($filterteacher) {
    $where .= " AND sc.userid = :uid";
    $params['uid'] = $filterteacher;
}
if ($filterclassid) {
    $where .= " AND sc.classid = :clid";
    $params['clid'] = $filterclassid;
}

$sql = "SELECT sc.*, $namefields, ts.name AS slotname, ts.starttime, ts.endtime,
               sh.name AS shiftname, co.shortname AS courseshortname, g.name AS groupname,
               camp.name AS campusname, bld.name AS buildingname, rm.name AS roomname
          FROM {local_meetinghouse_hub_schedule} sc
          JOIN {user} u ON u.id = sc.userid
          JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
          JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = ts.shiftid
     LEFT JOIN {course} co ON co.id = sc.courseid
     LEFT JOIN {groups} g ON g.id = sc.groupid
     LEFT JOIN {local_meetinghouse_hub_campuses} camp ON camp.id = sc.campusid
     LEFT JOIN {local_meetinghouse_hub_buildings} bld ON bld.id = sc.buildingid
     LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = sc.roomid
         WHERE $where
      ORDER BY u.lastname, u.firstname, sh.sortorder, sc.dayofweek, ts.sortorder";
$allschedules = $DB->get_records_sql($sql, $params);

if (empty($allschedules)) {
    echo $OUTPUT->notification(get_string('sched_none', 'local_meetinghouse_hub'), 'info');
} else {
    $byteacher = [];
    foreach ($allschedules as $sc) {
        $byteacher[$sc->userid]['name'] = fullname($sc);
        $byteacher[$sc->userid]['entries'][$sc->dayofweek][] = $sc;
    }
    uasort($byteacher, function ($a, $b) {
        return strcmp($a['name'], $b['name']);
    });

    foreach ($byteacher as $tuid => $tdata) {
        echo '<div class="card mb-3">';

        // Form wraps the entire card so checkboxes scope to one teacher.
        echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
        echo '<input type="hidden" name="action" value="bulkdelete">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="filterteacher" value="' . $filterteacher . '">';
        if ($filterclassid) {
            echo '<input type="hidden" name="classid" value="' . $filterclassid . '">';
        }

        echo '<div class="card-header d-flex justify-content-between align-items-center">';
        echo '<h5 class="mb-0">' . s($tdata['name']) . '</h5>';
        echo '<div>';
        echo '<button type="button" class="btn btn-sm btn-outline-secondary me-2"'
            . ' data-mh-check="1" data-mh-check-target=".mh-delid" data-mh-check-scope="form">'
            . get_string('selectall', 'local_meetinghouse_hub') . '</button>';
        echo '<button type="button" class="btn btn-sm btn-outline-secondary me-2"'
            . ' data-mh-check="0" data-mh-check-target=".mh-delid" data-mh-check-scope="form">'
            . get_string('sched_clear', 'local_meetinghouse_hub') . '</button>';
        // The schedule module asks before this submits, naming how many entries are ticked.
        echo '<button type="submit" class="btn btn-sm btn-danger" data-mh-bulkdelete="1">'
            . get_string('sched_deleteselected', 'local_meetinghouse_hub') . '</button>';
        echo '</div></div>';

        echo '<div class="card-body p-0"><div class="table-responsive">';
        echo '<table class="table table-bordered table-sm mb-0"><thead class="table-light"><tr>';
        foreach ($days as $d => $dname) {
            echo '<th class="text-center">' . s($dayshort[$d]) . '</th>';
        }
        echo '</tr></thead><tbody><tr>';

        foreach ($days as $d => $dname) {
            echo '<td class="align-top small">';
            $entries = $tdata['entries'][$d] ?? [];
            foreach ($entries as $sc) {
                $ismock = \local_meetinghouse_hub\hours::is_schedule_mock($sc);
                $isot = empty($sc->iscore);
                $isupcoming = ((int) $sc->effectivefrom > $now);
                $cellclasses = 'border rounded p-1 mb-1';
                if ($ismock) {
                    $cellclasses .= ' bg-light border-dashed';
                }
                if ($isupcoming) {
                    $cellclasses .= ' border-info';
                }
                echo '<div class="' . $cellclasses . '">';
                // Checkbox + label in a flex row so the X stays on the right.
                echo '<div class="d-flex justify-content-between align-items-start">';
                echo '<label class="form-check d-flex align-items-center mb-0 me-1" style="min-width:0">';
                echo '<input type="checkbox" name="delids[]" value="' . (int) $sc->id
                    . '" class="form-check-input me-1 mh-delid"> ';
                // Badge row: Mock takes priority, OT shows as secondary.
                if ($ismock) {
                    echo '<span class="badge bg-dark me-1">' . get_string('mock', 'local_meetinghouse_hub') . '</span>';
                } else if ($isot) {
                    echo '<span class="badge bg-warning text-dark me-1">'
                        . get_string('sched_ot', 'local_meetinghouse_hub') . '</span>';
                }
                if ($isupcoming) {
                    echo '<span class="badge bg-info text-dark me-1">'
                        . get_string('sched_upcoming', 'local_meetinghouse_hub') . '</span>';
                }
                echo '<strong>' . s($sc->starttime . '-' . $sc->endtime) . '</strong>';
                echo '</label>';
                $delurl = new moodle_url($PAGE->url, [
                    'action' => 'delete', 'id' => $sc->id, 'sesskey' => sesskey(),
                    'filterteacher' => $filterteacher, 'classid' => $filterclassid,
                ]);
                echo $OUTPUT->action_link(
                    $delurl,
                    '&#x2715;',
                    new confirm_action(get_string('sched_removeconfirm', 'local_meetinghouse_hub')),
                    ['class' => 'text-danger ms-1', 'aria-label' => get_string('delete', 'local_meetinghouse_hub')]
                );
                echo '</div>';

                if ($sc->courseshortname) {
                    echo html_writer::link(
                        new moodle_url('/course/view.php', ['id' => $sc->courseid]),
                        format_string($sc->courseshortname)
                    );
                }
                if ($sc->groupname) {
                    echo '<br><span class="badge bg-primary">' . format_string($sc->groupname) . '</span>';
                }
                $loc = array_filter([
                    format_string($sc->campusname ?? ''),
                    $sc->buildingname
                        ? get_string('sched_building', 'local_meetinghouse_hub', format_string($sc->buildingname)) : '',
                    format_string($sc->roomname ?? ''),
                ]);
                if (!empty($loc)) {
                    echo '<br><small class="text-muted">' . implode(', ', $loc) . '</small>';
                }
                if ($isupcoming) {
                    echo '<br><small class="text-info-emphasis">' . get_string(
                        'sched_starts',
                        'local_meetinghouse_hub',
                        userdate((int) $sc->effectivefrom, get_string('strftimedate', 'langconfig'))
                    ) . '</small>';
                }
                echo '</div>';
            }
            if (empty($entries)) {
                echo '<span class="text-muted">--</span>';
            }
            echo '</td>';
        }
        echo '</tr></tbody></table></div></div>';
        echo '</form>';
        echo '</div>';
    }
}

// Coverage assignments. Shows today + future coverage rows. When a
// teacher filter is active, matches either the covered teacher or the
// covering teacher  -  this is the answer to "did my coverage assignment
// stick?" the admin will be looking for after using assign_coverage.php.
$dbman = $DB->get_manager();
if ($dbman->table_exists('local_meetinghouse_hub_coverage')) {
    echo '<hr>' . html_writer::tag('h3', get_string('sched_coverage', 'local_meetinghouse_hub'));
    $todaymid = usergetmidnight(time());
    $covwhere = "c.coveragedate >= :today";
    $covparams = ['today' => $todaymid];
    // Coverage belongs to a school through its teachers: either side being
    // school staff makes it that school's business.
    if (!$scope->sees_all()) {
        [$reqsql, $reqparams] = $scope->staff_sql('c.requesterid', 'creq');
        [$covsql, $covbyparams] = $scope->staff_sql('c.coveredby', 'ccov');
        $covwhere .= " AND ($reqsql OR $covsql)";
        $covparams += $reqparams + $covbyparams;
    }
    if ($filterteacher) {
        $covwhere .= " AND (c.requesterid = :uid1 OR c.coveredby = :uid2)";
        $covparams['uid1'] = $filterteacher;
        $covparams['uid2'] = $filterteacher;
    }
    $covrows = $DB->get_records_sql(
        "SELECT c.id, c.coveragedate, c.requesterid, c.coveredby,
                r.firstname AS rfirst, r.lastname AS rlast,
                cb.firstname AS cbfirst, cb.lastname AS cblast,
                c.requestid
           FROM {local_meetinghouse_hub_coverage} c
           JOIN {user} r ON r.id = c.requesterid
           JOIN {user} cb ON cb.id = c.coveredby
          WHERE $covwhere
       ORDER BY c.coveragedate ASC, r.lastname ASC",
        $covparams
    );
    if (empty($covrows)) {
        echo $OUTPUT->notification(get_string('sched_nocoverage', 'local_meetinghouse_hub'), 'info');
    } else {
        echo '<div class="table-responsive"><table class="table table-sm '
            . 'table-bordered align-middle"><thead class="table-light"><tr>'
            . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
            . '<th>' . get_string('sched_teachercovered', 'local_meetinghouse_hub') . '</th>'
            . '<th>' . get_string('sched_coveringteacher', 'local_meetinghouse_hub') . '</th>'
            . '<th>' . get_string('sched_origin', 'local_meetinghouse_hub') . '</th></tr></thead><tbody>';
        foreach ($covrows as $cv) {
            $datestr = userdate(
                (int) $cv->coveragedate,
                get_string('strftimedateshort', 'core_langconfig')
            );
            $rname = trim($cv->rfirst . ' ' . $cv->rlast);
            $cbname = trim($cv->cbfirst . ' ' . $cv->cblast);
            $origin = empty($cv->requestid)
                ? '<span class="badge bg-info">' . get_string('sched_manual', 'local_meetinghouse_hub') . '</span>'
                : '<span class="badge bg-secondary">' . get_string('sched_teacherrequest', 'local_meetinghouse_hub') . '</span>';
            echo '<tr><td>' . s($datestr) . '</td><td>' . s($rname)
                . '</td><td>' . s($cbname) . '</td><td>' . $origin
                . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo html_writer::tag(
            'p',
            get_string(
                'sched_managecoverage',
                'local_meetinghouse_hub',
                (new moodle_url('/local/meetinghouse_hub/assign_coverage.php'))->out()
            ),
            ['class' => 'small text-muted']
        );
    }
}

echo $OUTPUT->footer();
