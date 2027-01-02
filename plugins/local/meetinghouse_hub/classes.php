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
 * Class Management: create, edit and assign hub classes.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/group/lib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_login();
require_capability('local/meetinghouse_hub:manageschedule', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/classes.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('classmanagement', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('classmanagement', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

// Schools are kept apart: a non-admin only sees, edits or ends classes whose
// group belongs to their school's cohorts, and the ids in the request come
// from the browser, so each one is checked against that scope.
$scope = \local_meetinghouse_hub\school_scope::for_user();

// The school of a class: its group's students, or its course while the
// group is still empty. The rule lives in school_scope because the shifts
// page asks the same question of every class on a shift.
$groupschoolsql = function (string $groupexpr, string $courseexpr, string $prefix) use ($scope): array {
    return $scope->class_or_course_sql($groupexpr, $courseexpr, $prefix);
};
$canseegroup = function (int $groupid) use ($scope, $groupschoolsql, $DB): bool {
    if ($groupid <= 0) {
        return false;
    }
    if ($scope->sees_all()) {
        return true;
    }
    [$sql, $params] = $groupschoolsql('g.id', 'g.courseid', 'gs');
    $params['groupid'] = $groupid;
    return $DB->record_exists_sql("SELECT 1 FROM {groups} g WHERE g.id = :groupid AND $sql", $params);
};
$canseeclass = function (int $classid) use ($scope, $groupschoolsql, $DB): bool {
    if ($classid <= 0) {
        return false;
    }
    if ($scope->sees_all()) {
        return $DB->record_exists('local_meetinghouse_hub_classes', ['id' => $classid]);
    }
    [$sql, $params] = $groupschoolsql('cl.groupid', 'cl.courseid', 'cs');
    $params['classid'] = $classid;
    return $DB->record_exists_sql("SELECT 1 FROM {local_meetinghouse_hub_classes} cl WHERE cl.id = :classid AND $sql", $params);
};
// The refusal names the real reason: a group of another school's students,
// or a group with nobody of the viewer's school in a course that has none.
$groupmessage = function (int $groupid) use ($scope, $DB): string {
    $held = $DB->record_exists_sql(
        "SELECT 1 FROM {groups_members} gm JOIN {cohort_members} cm ON cm.userid = gm.userid
          WHERE gm.groupid = :groupid",
        ['groupid' => $groupid]
    );
    if ($held || !get_string_manager()->string_exists('school_groupnostudents', 'local_meetinghouse_hub')) {
        return $scope->foreign_message();
    }
    return get_string('school_groupnostudents', 'local_meetinghouse_hub');
};
$requireclass = function (int $classid) use ($canseeclass, $scope, $PAGE): void {
    if (!$canseeclass($classid)) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
};

// One clause naming every grant a closeout withdrew, or nothing when it
// withdrew nothing. Shared by the End, Delete and edit-path notices so an
// operator can read whose access changed off the notice itself.
$withdrawnnotice = function (array $withdrawn): string {
    if (empty($withdrawn)) {
        return '';
    }
    $a = (object) ['count' => count($withdrawn), 'lines' => s(implode('; ', $withdrawn))];
    return ' ' . get_string(
        count($withdrawn) === 1 ? 'closeoutwithdrewone' : 'closeoutwithdrew',
        'local_meetinghouse_hub',
        $a
    );
};

// Handle create.
if ($action === 'create' && confirm_sesskey()) {
    $courseid = required_param('courseid', PARAM_INT);
    $groupid = required_param('groupid', PARAM_INT);
    $shiftid = required_param('shiftid', PARAM_INT);
    $campusid = optional_param('campusid', 0, PARAM_INT) ?: null;
    $buildingid = optional_param('buildingid', 0, PARAM_INT) ?: null;
    $roomid = optional_param('roomid', 0, PARAM_INT) ?: null;
    $startdate = required_param('startdate', PARAM_TEXT);
    $enddate = optional_param('enddate', '', PARAM_TEXT);

    if (!$canseegroup($groupid)) {
        redirect($PAGE->url, $groupmessage($groupid), null, \core\output\notification::NOTIFY_ERROR);
    }
    // The register is built in the posted course, and only the group was
    // checked against the viewer's school. A group posted with a course
    // that is not its own would put an attendance activity, and the class,
    // in a course the viewer may have no part in.
    $groupcourseid = $DB->get_field('groups', 'courseid', ['id' => $groupid]);
    if ($groupcourseid === false || (int) $groupcourseid !== $courseid) {
        redirect(
            $PAGE->url,
            get_string('class_groupnotincourse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if (\local_meetinghouse_hub\transcript_link::is_transcript_course($courseid)) {
        redirect(
            $PAGE->url,
            get_string('class_intranscriptcourse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $location = $scope->resolve_location($campusid, $buildingid, $roomid);
    if ($location === null) {
        redirect(
            $PAGE->url,
            get_string('school_locationrefused', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    [$campusid, $buildingid, $roomid] = $location;
    $branchid = optional_param('branchid', 0, PARAM_INT) ?: null;
    if ($branchid && !$scope->can_see_branch($branchid)) {
        redirect(
            $PAGE->url,
            get_string('school_branchrefused', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    // Check for duplicate.
    $exists = $DB->get_record('local_meetinghouse_hub_classes', [
        'courseid' => $courseid, 'groupid' => $groupid, 'shiftid' => $shiftid, 'status' => 'active',
    ]);
    if ($exists) {
        redirect(
            $PAGE->url,
            get_string('class_duplicate', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $record = new stdClass();
    $record->courseid = $courseid;
    $record->groupid = $groupid;
    $record->shiftid = $shiftid;
    $record->campusid = $campusid;
    $record->buildingid = $buildingid;
    $record->roomid = $roomid;
    $record->startdate = strtotime($startdate);
    $record->enddate = !empty($enddate) ? strtotime($enddate) : null;
    $record->status = 'active';
    $record->branchid = $branchid;
    $record->ismock = optional_param('ismock', 0, PARAM_INT) ? 1 : 0;
    $record->createdby = $USER->id;
    $record->timecreated = $now;
    $record->timemodified = $now;
    $record->id = $DB->insert_record('local_meetinghouse_hub_classes', $record);
    // After the class is saved: a register several classes share keeps its days under the class's id.
    $attendanceid = \local_meetinghouse_hub\class_register::ensure($record);
    $DB->set_field('local_meetinghouse_hub_classes', 'attendanceid', $attendanceid, ['id' => $record->id]);
    \local_meetinghouse_hub\transcript_link::class_changed($groupid);

    redirect(
        $PAGE->url,
        get_string($attendanceid ? 'class_createdlinked' : 'class_created', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Handle end class.
if ($action === 'end' && confirm_sesskey() && $id) {
    $requireclass($id);
    $cls = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $id], '*', MUST_EXIST);
    // The End link stays reachable by URL after the button has gone; a
    // second run would re-stamp the schedule rows and report a closeout
    // that already happened as if it had just happened.
    if ($cls->status === 'ended') {
        redirect(
            $PAGE->url,
            get_string(
                'classalreadyended',
                'local_meetinghouse_hub',
                \local_meetinghouse_core\schedule_day::format($cls->enddate ?: $cls->timemodified, '%Y-%m-%d')
            ),
            null,
            \core\output\notification::NOTIFY_INFO
        );
    }
    $withdrawn = \local_meetinghouse_hub\closeout::end_class($id) ?? [];

    redirect(
        $PAGE->url,
        get_string('classended', 'local_meetinghouse_hub') . $withdrawnnotice($withdrawn),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Handle delete.
if ($action === 'delete' && confirm_sesskey() && $id) {
    $requireclass($id);
    // Deleting a class ends it as far as access goes. The plan is drawn
    // from the schedule rows, so it has to run before they go; afterwards
    // nothing can find the residue.
    $withdrawn = \local_meetinghouse_hub\closeout::run($id);
    $deleted = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $id], '*', MUST_EXIST);
    $DB->delete_records('local_meetinghouse_hub_schedule', ['classid' => $id]);
    $DB->delete_records('local_meetinghouse_hub_classes', ['id' => $id]);
    \local_meetinghouse_hub\class_register::class_deleted($deleted);
    \local_meetinghouse_hub\transcript_link::class_changed((int) $deleted->groupid);
    redirect(
        $PAGE->url,
        get_string('classdeleted', 'local_meetinghouse_hub') . $withdrawnnotice($withdrawn),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Handle edit.
if ($action === 'edit' && confirm_sesskey() && $id) {
    $requireclass($id);
    $cls = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $id], '*', MUST_EXIST);
    $oldshiftid = (int) $cls->shiftid;
    $cls->shiftid = required_param('shiftid', PARAM_INT);
    // The edit form now shows the class's own branch, so it saves it too; a
    // request that does not send the field leaves the branch as it was.
    // A value the site admin set outside the viewer's school is kept when
    // it comes back unchanged; only a changed value is checked.
    $postedbranch = optional_param('branchid', -1, PARAM_INT);
    if ($postedbranch >= 0) {
        $newbranch = $postedbranch ?: null;
        if ((int)$newbranch !== (int)$cls->branchid && $newbranch && !$scope->can_see_branch($newbranch)) {
            redirect(
                $PAGE->url,
                get_string('school_branchrefused', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        $cls->branchid = $newbranch;
    }
    $newcampus = optional_param('campusid', 0, PARAM_INT) ?: null;
    $newbuilding = optional_param('buildingid', 0, PARAM_INT) ?: null;
    $newroom = optional_param('roomid', 0, PARAM_INT) ?: null;
    $locationchanged = (int)$newcampus !== (int)$cls->campusid
        || (int)$newbuilding !== (int)$cls->buildingid
        || (int)$newroom !== (int)$cls->roomid;
    if ($locationchanged) {
        $location = $scope->resolve_location($newcampus, $newbuilding, $newroom);
        if ($location === null) {
            redirect(
                $PAGE->url,
                get_string('school_locationrefused', 'local_meetinghouse_hub'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        [$newcampus, $newbuilding, $newroom] = $location;
    }
    $cls->campusid = $newcampus;
    $cls->buildingid = $newbuilding;
    $cls->roomid = $newroom;
    $newstart = optional_param('startdate', '', PARAM_TEXT);
    $newend = optional_param('enddate', '', PARAM_TEXT);
    if (!empty($newstart)) {
        $cls->startdate = strtotime($newstart);
    }
    $runson = \local_meetinghouse_hub\closeout::is_run_on($cls, !empty($newend) ? (int) strtotime($newend) : 0);
    $stopped = $runson ? \local_meetinghouse_hub\class_register::stopped_on($cls) : 0;
    $cls->enddate = !empty($newend) ? strtotime($newend) : null;
    $cls->ismock = optional_param('ismock', 0, PARAM_INT) ? 1 : 0;

    // If the new enddate has already passed and the class is still active,
    // mark it ended automatically so it stops appearing under "Active". The
    // end date is the midnight of the class's last day, which it still runs on.
    $autoended = false;
    if (
        !empty($cls->enddate) && $cls->enddate < \local_meetinghouse_core\schedule_day::today()
            && $cls->status === 'active'
    ) {
        $cls->status = 'ended';
        $autoended = true;
    }

    // An ended class whose end date moves on runs again, or a class that the night has ended could not be extended.
    if ($runson) {
        $refusal = \local_meetinghouse_hub\closeout::run_on_refusal($cls);
        if ($refusal !== '') {
            redirect($PAGE->url, $refusal, null, \core\output\notification::NOTIFY_ERROR);
        }
        $cls->status = 'active';
    }

    $cls->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_classes', $cls);
    if ($cls->attendanceid) {
        \local_meetinghouse_hub\class_register::sync($cls, (int) $cls->attendanceid, (int) $cls->shiftid !== $oldshiftid);
    }

    // The schedule rows carry a copy of the class's location, so a move has
    // to reach them or the timetable keeps sending teachers to the old room.
    if ($locationchanged) {
        $building = $cls->buildingid ? $DB->get_record('local_meetinghouse_hub_buildings', ['id' => $cls->buildingid]) : null;
        $room = $cls->roomid ? $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $cls->roomid]) : null;
        $DB->execute(
            "UPDATE {local_meetinghouse_hub_schedule}
                SET campusid = :campusid, buildingid = :buildingid, roomid = :roomid,
                    building = :building, floor = :floor, classroom = :classroom, timemodified = :now
              WHERE classid = :classid",
            ['campusid' => $cls->campusid, 'buildingid' => $cls->buildingid, 'roomid' => $cls->roomid,
             'building' => $building ? $building->name : null, 'floor' => ($room && $room->floor) ? $room->floor : null,
            'classroom' => $room ? $room->name : null,
            'now' => $now,
            'classid' => $id]
        );
    }

    // Keep schedule.effectiveto consistent with the class's enddate so that
    // teachers don't appear scheduled on a class that has finished or had its
    // window shortened. Two cases:
    // 1. Class auto-ended: clamp to the enddate (or now if enddate is null).
    // 2. Still active with a finite enddate: clamp any rows extending past it.
    if ($autoended) {
        $closedat = $cls->enddate ?: $now;
        $DB->execute(
            "UPDATE {local_meetinghouse_hub_schedule}
                SET effectiveto = :closedat, timemodified = :now
              WHERE classid = :classid
                AND (effectiveto IS NULL OR effectiveto > :closedat2)",
            ['closedat' => $closedat, 'now' => $now, 'classid' => $id, 'closedat2' => $closedat]
        );
    } else if (!empty($cls->enddate)) {
        $DB->execute(
            "UPDATE {local_meetinghouse_hub_schedule}
                SET effectiveto = :enddate, timemodified = :now
              WHERE classid = :classid
                AND (effectiveto IS NULL OR effectiveto > :enddate2)",
            ['enddate' => $cls->enddate, 'now' => $now, 'classid' => $id, 'enddate2' => $cls->enddate]
        );
    }

    $msg = get_string('class_updated', 'local_meetinghouse_hub');
    if ($autoended) {
        $withdrawn = \local_meetinghouse_hub\closeout::run((int) $cls->id);
        $msg = get_string('classupdatedended', 'local_meetinghouse_hub') . $withdrawnnotice($withdrawn);
    } else if ($runson) {
        $teachers = \local_meetinghouse_hub\closeout::run_on($cls, $stopped);
        $msg = get_string('class_runson', 'local_meetinghouse_hub') . ' ' . ($teachers->back
            ? get_string('class_runson_teachers', 'local_meetinghouse_hub', implode(', ', $teachers->back))
            : get_string('class_runson_none', 'local_meetinghouse_hub'));
        if ($teachers->left) {
            $msg .= ' ' . get_string('class_runson_left', 'local_meetinghouse_hub', implode('; ', $teachers->left));
        }
    }
    redirect($PAGE->url, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}

// Check if we're editing an existing class (pre-fill form).
$editclass = null;
if ($editid = optional_param('edit', 0, PARAM_INT)) {
    $requireclass($editid);
    $editclass = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $editid]);
}

// Arriving from a page that just made a group: it is already picked.
$prefillcourse = optional_param('prefillcourse', 0, PARAM_INT);
$prefillgroup = optional_param('prefillgroup', 0, PARAM_INT);
$prefill = null;
if (!$editclass && $prefillgroup && $canseegroup($prefillgroup)) {
    $prefill = $DB->get_record('groups', ['id' => $prefillgroup, 'courseid' => $prefillcourse]) ?: null;
}

// Load data.
$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');
$cohorts = $scope->cohorts();
if ($scope->sees_all()) {
    $courses = $DB->get_records('course', ['visible' => 1], 'shortname ASC', 'id, fullname, shortname');
} else {
    // A school member is offered the courses that hold a group they could
    // make a class for, so another school's course names stay out of the list.
    [$coursegroupsql, $coursegroupparams] = $groupschoolsql('cg.id', 'cg.courseid', 'cc');
    $courses = $DB->get_records_sql(
        "SELECT c.id, c.fullname, c.shortname
           FROM {course} c
          WHERE c.visible = 1
            AND EXISTS (SELECT 1 FROM {groups} cg WHERE cg.courseid = c.id AND $coursegroupsql)
       ORDER BY c.shortname ASC",
        $coursegroupparams
    );
    // The class being edited shows its own course whatever the list holds.
    if ($editclass && !isset($courses[$editclass->courseid])) {
        $editcourse = $DB->get_record('course', ['id' => $editclass->courseid], 'id, fullname, shortname');
        if ($editcourse) {
            $courses[$editcourse->id] = $editcourse;
        }
    }
}
unset($courses[SITEID]);
$courses = array_filter(
    $courses,
    static fn($course) => !\local_meetinghouse_hub\transcript_link::is_transcript_course((int) $course->id)
);
$campuses = $scope->campuses();
$branches = $scope->branches();

echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

// Create/edit class form.
$formtitle = get_string($editclass ? 'class_edit' : 'class_create', 'local_meetinghouse_hub');
$formaction = $editclass ? 'edit' : 'create';
$formbtn = get_string($editclass ? 'class_update' : 'class_create', 'local_meetinghouse_hub');
// The placeholders the pickers start with; the class form module writes the same strings.
$pickerstrings = [
    'selectcourse' => get_string('selectcourse', 'local_meetinghouse_hub'),
    'selectcoursefirst' => get_string('selectcoursefirst', 'local_meetinghouse_hub'),
    'selectcampus' => get_string('selectcampus', 'local_meetinghouse_hub'),
    'selectbuilding' => get_string('selectbuilding', 'local_meetinghouse_hub'),
];

echo '<h3>' . $formtitle . '</h3>';
if ($editclass) {
    echo '<div class="alert alert-info py-2 small">'
        . get_string('class_editing', 'local_meetinghouse_hub', (object) [
            'course' => s($DB->get_field('course', 'shortname', ['id' => $editclass->courseid]) ?: ''),
            'group' => s($DB->get_field('groups', 'name', ['id' => $editclass->groupid]) ?: ''),
        ])
        . ' <a href="' . $PAGE->url->out() . '" class="ms-2">' . get_string('cancel') . '</a></div>';
}
echo '<form method="post" action="' . $PAGE->url->out() . '" class="mb-4" id="hub-class-form">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="' . $formaction . '">';
if ($editclass) {
    echo '<input type="hidden" name="id" value="' . $editclass->id . '">';
}
echo '<div class="row g-3">';

// Branch.
echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('branch', 'local_meetinghouse_hub') . '</label>';
echo '<select name="branchid" class="form-select" id="sel-branch">';
echo '<option value="0">-</option>';
// A branch the site admin set from outside the viewer's list stays on the
// class: it is offered as the selected value so an unchanged save keeps it.
if ($editclass && $editclass->branchid && !isset($branches[$editclass->branchid])) {
    $keptbranch = $DB->get_record('local_meetinghouse_hub_branches', ['id' => $editclass->branchid], 'id, shortname');
    if ($keptbranch) {
        echo '<option value="' . (int)$keptbranch->id . '" selected>'
            . s(get_string('school_keptoption', 'local_meetinghouse_hub', $keptbranch->shortname)) . '</option>';
    }
}
foreach ($branches as $b) {
    $sel = ($editclass && (int) $editclass->branchid === (int) $b->id) ? ' selected' : '';
    echo '<option value="' . $b->id . '" data-short="' . s($b->shortname) . '"' . $sel . '>' . s($b->shortname) . '</option>';
}
echo '</select></div>';

// Cohort filter.
echo '<div class="col-md-3">';
echo '<label class="form-label">' . get_string('cohort', 'local_meetinghouse_hub') . '</label>';
echo '<select class="form-select" id="sel-cohort">';
echo '<option value="">' . get_string('allcourses', 'local_meetinghouse_hub') . '</option>';
foreach ($cohorts as $c) {
    echo '<option value="' . $c->id . '">' . format_string($c->name) . '</option>';
}
echo '</select></div>';

// Course.
echo '<div class="col-md-4">';
echo '<label class="form-label">' . get_string('course') . '</label>';
$cdis = $editclass ? ' disabled' : '';
echo '<select name="courseid" class="form-select" required id="sel-course"' . $cdis . '>';
echo '<option value="">' . s($pickerstrings['selectcourse']) . '</option>';
foreach ($courses as $c) {
    $csel = (($editclass && $editclass->courseid == $c->id) || ($prefill && $prefill->courseid == $c->id)) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $csel . '>' . format_string($c->shortname) . '</option>';
}
echo '</select>';
if ($editclass) {
    echo '<input type="hidden" name="courseid" value="' . (int) $editclass->courseid . '">';
}
echo '</div>';

// Group.
echo '<div class="col-md-3">';
echo '<label class="form-label">' . get_string('group') . '</label>';
$gdis = $editclass ? ' disabled' : '';
echo '<select name="groupid" class="form-select" required id="sel-group"' . $gdis . '>';
if ($editclass) {
    $gname = $DB->get_field('groups', 'name', ['id' => $editclass->groupid]);
    echo '<option value="' . $editclass->groupid . '" selected>' . format_string($gname) . '</option>';
    echo '</select><input type="hidden" name="groupid" value="' . $editclass->groupid . '">';
} else if ($prefill) {
    echo '<option value="' . $prefill->id . '" selected>' . format_string($prefill->name) . '</option></select>';
} else {
    echo '<option value="">' . s($pickerstrings['selectcoursefirst']) . '</option></select>';
}
echo '</div>';

// Shift.
echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('shift', 'local_meetinghouse_hub') . '</label>';
echo '<select name="shiftid" class="form-select" required>';
echo '<option value="">' . get_string('selectprompt', 'local_meetinghouse_hub') . '</option>';
foreach ($shifts as $s) {
    $ssel = ($editclass && $editclass->shiftid == $s->id) ? ' selected' : '';
    echo '<option value="' . $s->id . '"' . $ssel . '>' . format_string($s->name) . '</option>';
}
echo '</select></div>';

// Location.
echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('campus', 'local_meetinghouse_hub') . '</label>';
echo '<select name="campusid" class="form-select" id="sel-campus">';
echo '<option value="">-</option>';
// A campus outside the viewer's list (the site admin set it, or moved the
// campus to another school) is kept the same way as a kept branch, and its
// building and room are printed as stored, since the lookup that fills them
// answers nothing for a campus the viewer may not see.
$keptcampus = null;
if ($editclass && $editclass->campusid && !isset($campuses[$editclass->campusid])) {
    $keptcampus = $DB->get_record('local_meetinghouse_hub_campuses', ['id' => $editclass->campusid], 'id, name');
    if ($keptcampus) {
        echo '<option value="' . (int)$keptcampus->id . '" selected>'
            . s(get_string('school_keptoption', 'local_meetinghouse_hub', format_string($keptcampus->name))) . '</option>';
    }
}
foreach ($campuses as $c) {
    $cpsel = ($editclass && $editclass->campusid == $c->id) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $cpsel . '>' . format_string($c->name) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('building', 'local_meetinghouse_hub') . '</label>';
echo '<select name="buildingid" class="form-select" id="sel-building">';
if ($keptcampus) {
    echo '<option value="">-</option>';
    $keptbuilding = $editclass->buildingid
        ? $DB->get_record('local_meetinghouse_hub_buildings', ['id' => $editclass->buildingid], 'id, name') : null;
    if ($keptbuilding) {
        echo '<option value="' . (int)$keptbuilding->id . '" selected>' . format_string($keptbuilding->name) . '</option>';
    }
} else {
    echo '<option value="">' . s($pickerstrings['selectcampus']) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('room', 'local_meetinghouse_hub') . '</label>';
echo '<select name="roomid" class="form-select" id="sel-room">';
if ($keptcampus) {
    echo '<option value="">-</option>';
    $keptroom = $editclass->roomid
        ? $DB->get_record('local_meetinghouse_hub_rooms', ['id' => $editclass->roomid], 'id, name') : null;
    if ($keptroom) {
        echo '<option value="' . (int)$keptroom->id . '" selected>' . format_string($keptroom->name) . '</option>';
    }
} else {
    echo '<option value="">' . s($pickerstrings['selectbuilding']) . '</option>';
}
echo '</select></div>';

// Dates.
$startval = $editclass ? date('Y-m-d', $editclass->startdate) : date('Y-m-d');
$endval = ($editclass && $editclass->enddate) ? date('Y-m-d', $editclass->enddate) : '';

echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('startdate', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="startdate" class="form-control" value="' . $startval . '" required>';
echo '</div>';

echo '<div class="col-md-2">';
echo '<label class="form-label">' . get_string('enddate', 'local_meetinghouse_hub') . '</label>';
echo '<input type="date" name="enddate" class="form-control" value="' . $endval . '">';
echo '</div>';

echo '<div class="col-md-2 d-flex align-items-end">';
$mockchecked = ($editclass && !empty($editclass->ismock)) ? ' checked' : '';
echo '<div class="form-check"><input type="checkbox" name="ismock" value="1" '
    . 'id="cls-ismock" class="form-check-input"' . $mockchecked . '>';
echo '<label for="cls-ismock" class="form-check-label">' . get_string('mock', 'local_meetinghouse_hub') . '</label>';
echo '<div class="form-text small">' . get_string('class_mockhelp', 'local_meetinghouse_hub') . '</div></div>';
echo '</div>';

echo '<div class="col-md-2 d-flex align-items-end">';
echo '<button type="submit" class="btn btn-primary">' . $formbtn . '</button>';
if ($editclass) {
    echo ' <a href="' . $PAGE->url->out() . '" class="btn btn-outline-secondary ms-1">' . get_string('cancel') . '</a>';
}
echo '</div>';

echo '</div></form>';

// A kept campus is printed with its building and room as stored, since the
// lookup answers nothing for a campus the viewer may not see.
$autoload = $editclass && $editclass->campusid && !$keptcampus;
$PAGE->requires->js_call_amd('local_meetinghouse_hub/class_form', 'init', [
    (new moodle_url('/local/meetinghouse_hub/ajax.php'))->out(false),
    $autoload ? (int) $editclass->campusid : 0,
    $autoload ? (int) ($editclass->buildingid ?? 0) : 0,
    $autoload ? (int) ($editclass->roomid ?? 0) : 0,
]);

// Current classes.
echo '<hr><h3>' . get_string('activeclasses', 'local_meetinghouse_hub') . '</h3>';

$filterstatus = optional_param('filterstatus', 'active', PARAM_ALPHA);
$filtercohortid = optional_param('filtercohortid', 0, PARAM_INT);
$filterbranchid = optional_param('filterbranchid', 0, PARAM_INT);
// A branch outside the viewer's list is no filter, as an unknown cohort is.
if ($filterbranchid && !isset($branches[$filterbranchid])) {
    $filterbranchid = 0;
}
$filtershiftid  = optional_param('filtershiftid', 0, PARAM_INT);

echo '<ul class="nav nav-tabs mb-3">';
$statuslabels = [
    'active' => get_string('active', 'local_meetinghouse_hub'),
    'ended' => get_string('ended', 'local_meetinghouse_hub'),
];
foreach ($statuslabels + ['all' => get_string('all')] as $fv => $fl) {
    $act = ($filterstatus === $fv) ? ' active' : '';
    $tabparams = ['filterstatus' => $fv];
    if ($filtercohortid) {
        $tabparams['filtercohortid'] = $filtercohortid;
    }
    if ($filterbranchid) {
        $tabparams['filterbranchid'] = $filterbranchid;
    }
    if ($filtershiftid) {
        $tabparams['filtershiftid'] = $filtershiftid;
    }
    echo '<li class="nav-item"><a class="nav-link' . $act . '" href="'
        . (new moodle_url($PAGE->url, $tabparams))->out() . '">' . $fl . '</a></li>';
}
echo '</ul>';

// Filter bar: cohort, branch, shift. Preserves status via hidden input.
echo '<form method="get" action="' . $PAGE->url->out_omit_querystring() . '" class="row g-2 mb-3 align-items-end">';
echo '<input type="hidden" name="filterstatus" value="' . s($filterstatus) . '">';

echo '<div class="col-md-4"><label class="form-label mb-0 small">' . get_string('cohort', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filtercohortid" class="form-select form-select-sm">';
echo '<option value="0">' . get_string('allcohorts', 'local_meetinghouse_hub') . '</option>';
foreach ($cohorts as $c) {
    $sel = ($filtercohortid == $c->id) ? ' selected' : '';
    echo '<option value="' . $c->id . '"' . $sel . '>' . format_string($c->name) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-2"><label class="form-label mb-0 small">' . get_string('branch', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filterbranchid" class="form-select form-select-sm">';
echo '<option value="0">' . get_string('allbranches', 'local_meetinghouse_hub') . '</option>';
foreach ($branches as $b) {
    $sel = ($filterbranchid == $b->id) ? ' selected' : '';
    echo '<option value="' . $b->id . '"' . $sel . '>' . s($b->shortname) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-2"><label class="form-label mb-0 small">' . get_string('shift', 'local_meetinghouse_hub') . '</label>';
echo '<select name="filtershiftid" class="form-select form-select-sm">';
echo '<option value="0">' . get_string('allshifts', 'local_meetinghouse_hub') . '</option>';
foreach ($shifts as $sh) {
    $sel = ($filtershiftid == $sh->id) ? ' selected' : '';
    echo '<option value="' . $sh->id . '"' . $sel . '>' . s($sh->name) . '</option>';
}
echo '</select></div>';

echo '<div class="col-md-2"><button type="submit" class="btn btn-sm btn-outline-secondary">' . get_string('apply') . '</button>';
if ($filtercohortid || $filterbranchid || $filtershiftid) {
    echo ' <a href="' . (new moodle_url($PAGE->url, ['filterstatus' => $filterstatus]))->out()
        . '" class="btn btn-sm btn-link">' . get_string('clear') . '</a>';
}
echo '</div>';
echo '</form>';

$where = '1=1';
$params = [];
if ($filterstatus !== 'all') {
    $where .= " AND cl.status = :status";
    $params['status'] = $filterstatus;
}
if ($filterbranchid) {
    $where .= " AND cl.branchid = :branchid";
    $params['branchid'] = $filterbranchid;
}
if ($filtershiftid) {
    $where .= " AND cl.shiftid = :shiftid";
    $params['shiftid'] = $filtershiftid;
}
if ($filtercohortid && !$scope->can_see_cohort($filtercohortid)) {
    $filtercohortid = 0;
}
if ($filtercohortid) {
    $where .= " AND gc.cohortid = :cohortid";
    $params['cohortid'] = $filtercohortid;
}
// A class whose group has no cohort member yet stays visible to the school
// whose course it sits in, so a class just created does not vanish.
[$scopesql, $scopeparams] = $groupschoolsql('cl.groupid', 'cl.courseid', 'ls');
$where .= " AND $scopesql";
$params += $scopeparams;

// A retired student keeps their group membership, so their grades for the
// level keep resolving, and only their role changes. Counting raw group
// members therefore counts staff and people who have already left. The
// transcript plugin owns what "retired" means; without it nobody is.
$formerexclude = '';
$formerparams = [];
if (method_exists('\\local_meetinghouse_transcript\\promotion_engine', 'former_role_exclusion_sql')) {
    [$formerexclude, $formerparams] =
        \local_meetinghouse_transcript\promotion_engine::former_role_exclusion_sql('gm.userid', 'cl.courseid');
}

$sql = "SELECT cl.*, co.shortname AS courseshortname, co.fullname AS coursefullname,
               g.name AS groupname, sh.name AS shiftname,
               camp.name AS campusname, bld.name AS buildingname, rm.name AS roomname,
               br.shortname AS branchshort,
               COALESCE(cht.name, :unassigned) AS cohortname,
               (SELECT COUNT(DISTINCT gm.userid)
                  FROM {groups_members} gm
                  JOIN {user} gu ON gu.id = gm.userid AND gu.deleted = 0
                  JOIN {role_assignments} ra ON ra.userid = gm.userid
                  JOIN {context} ctx ON ctx.id = ra.contextid
                                    AND ctx.contextlevel = :ctxcourse
                                    AND ctx.instanceid = cl.courseid
                  JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
                 WHERE gm.groupid = cl.groupid $formerexclude) AS studentcount,
               (SELECT COUNT(DISTINCT sc.userid) FROM {local_meetinghouse_hub_schedule} sc
                 WHERE sc.classid = cl.id AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now3)) AS teachercount
          FROM {local_meetinghouse_hub_classes} cl
          JOIN {course} co ON co.id = cl.courseid
     LEFT JOIN {groups} g ON g.id = cl.groupid
          JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
     LEFT JOIN {local_meetinghouse_hub_campuses} camp ON camp.id = cl.campusid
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
         WHERE $where
      ORDER BY cohortname ASC, co.shortname ASC, g.name ASC";
// A row runs through its last day, so a teacher counts until that day is over.
$params['now3'] = \local_meetinghouse_core\schedule_day::today();
$params['ctxcourse'] = CONTEXT_COURSE;
$params['unassigned'] = get_string('unassigned', 'local_meetinghouse_hub');
$params['staffcohort'] = \local_meetinghouse_core\staff_cohort::name();
$params += $formerparams;
$classes = $DB->get_records_sql($sql, $params);

// A student set to Former Student, dismissed or suspended still holds the role
// the count above tests. The transcript plugin owns what "left" means. The
// members asked about are the ones the count holds: a former-student role
// built on the student archetype was already left out above, and must not
// be subtracted a second time here.
if (class_exists('\\local_meetinghouse_transcript\\student_status')) {
    $memberexclude = '';
    $memberparams = [];
    if ($formerexclude !== '') {
        [$memberexclude, $memberparams] =
            \local_meetinghouse_transcript\promotion_engine::former_role_exclusion_sql('gm.userid', ':mxcourseid', 'mx');
    }
    foreach ($classes as $cl) {
        if (empty($cl->studentcount)) {
            continue;
        }
        $members = $DB->get_fieldset_sql(
            "SELECT DISTINCT gm.userid
               FROM {groups_members} gm
               JOIN {role_assignments} ra ON ra.userid = gm.userid
               JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :ctxcourse AND ctx.instanceid = :courseid
               JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
              WHERE gm.groupid = :groupid $memberexclude",
            ['ctxcourse' => CONTEXT_COURSE, 'courseid' => $cl->courseid, 'groupid' => $cl->groupid,
            'mxcourseid' => $cl->courseid] + $memberparams
        );
        $cl->studentcount -= count(\local_meetinghouse_transcript\student_status::inactive_in_course(
            (int) $cl->courseid,
            array_map('intval', $members)
        ));
    }
}

// A class outlives its group: the row must stay listed, with its End and
// Delete actions, or the teaching access it holds open can never be
// withdrawn from here.
foreach ($classes as $cl) {
    if ((int) $cl->groupid === 0 && $cl->status === 'ended') {
        // Ended by the group observer: the admin's Delete still withdraws the teaching access.
        $cl->groupname = get_string('classgroupdeleted', 'local_meetinghouse_hub', userdate($cl->timemodified, '%Y-%m-%d'));
    } else if ($cl->groupname === null) {
        $cl->groupname = get_string('groupdeleted', 'local_meetinghouse_hub');
    }
}

if (empty($classes)) {
    echo $OUTPUT->notification(get_string('class_nonefound', 'local_meetinghouse_hub'), 'info');
} else {
    echo '<table class="table table-striped table-sm">';
    echo '<thead><tr>';
    foreach (
        [get_string('cohort', 'local_meetinghouse_hub'), get_string('branch', 'local_meetinghouse_hub'),
            get_string('course'), get_string('group'), get_string('shift', 'local_meetinghouse_hub'),
            get_string('location'), get_string('students'), get_string('teachers'),
            get_string('dates', 'local_meetinghouse_hub'), get_string('status', 'local_meetinghouse_hub'),
            get_string('actions')] as $heading
    ) {
        echo '<th>' . $heading . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($classes as $cl) {
        $statusbadge = $cl->status === 'active' ? 'bg-success' : 'bg-secondary';
        $loc = array_filter([
            $cl->campusname ?? '',
            $cl->buildingname ? get_string('bldgshort', 'local_meetinghouse_hub', $cl->buildingname) : '',
            $cl->roomname ?? '',
        ]);

        echo '<tr>';
        echo '<td class="small">' . format_string($cl->cohortname) . '</td>';
        echo '<td>' . ($cl->branchshort !== null && $cl->branchshort !== ''
            ? '<span class="badge bg-primary">' . s($cl->branchshort) . '</span>'
            : '<span class="text-muted">-</span>') . '</td>';
        echo '<td><a href="' . (new moodle_url('/course/view.php', ['id' => $cl->courseid]))->out(false) . '">'
            . format_string($cl->courseshortname) . '</a>'
            . (!empty($cl->ismock)
                ? ' <span class="badge bg-dark">' . get_string('mock', 'local_meetinghouse_hub') . '</span>'
                : '')
            . '</td>';
        echo '<td>' . format_string($cl->groupname) . '</td>';
        echo '<td>' . format_string($cl->shiftname) . '</td>';
        echo '<td class="small">' . (empty($loc) ? '-' : s(implode(', ', $loc))) . '</td>';
        echo '<td>' . (int) $cl->studentcount . '</td>';
        echo '<td>' . (int) $cl->teachercount . '</td>';
        $dates = \local_meetinghouse_core\schedule_day::format($cl->startdate, '%Y-%m-%d');
        if ($cl->enddate) {
            $dates = get_string(
                'daterange',
                'local_meetinghouse_hub',
                (object) ['from' => $dates, 'to' => \local_meetinghouse_core\schedule_day::format($cl->enddate, '%Y-%m-%d')]
            );
        }
        echo '<td class="small">' . $dates . '</td>';
        echo '<td><span class="badge ' . $statusbadge . '">' . s($statuslabels[$cl->status] ?? $cl->status) . '</span></td>';
        echo '<td class="text-nowrap">';

        if ($cl->status === 'active') {
            $editurl = new moodle_url($PAGE->url, ['edit' => $cl->id, 'filterstatus' => $filterstatus]);
            echo '<a href="' . $editurl->out() . '" class="btn btn-sm btn-outline-secondary me-1">' . get_string('edit') . '</a>';
            $schedurl = new moodle_url('/local/meetinghouse_hub/schedule.php', ['classid' => $cl->id]);
            echo '<a href="' . $schedurl->out() . '" class="btn btn-sm btn-outline-primary me-1">'
                . get_string('class_assignteachers', 'local_meetinghouse_hub') . '</a>';
            $endurl = new moodle_url(
                $PAGE->url,
                ['action' => 'end', 'id' => $cl->id, 'sesskey' => sesskey(), 'filterstatus' => $filterstatus]
            );
            echo '<a href="' . $endurl->out() . '" class="btn btn-sm btn-outline-warning me-1"'
                . \local_meetinghouse_core\confirm_modal::html(get_string('class_endconfirm', 'local_meetinghouse_hub'))
                . '>' . get_string('class_end', 'local_meetinghouse_hub') . '</a>';
        }
        $delurl = new moodle_url(
            $PAGE->url,
            ['action' => 'delete', 'id' => $cl->id, 'sesskey' => sesskey(), 'filterstatus' => $filterstatus]
        );
        echo '<a href="' . $delurl->out() . '" class="btn btn-sm btn-outline-danger"'
            . \local_meetinghouse_core\confirm_modal::html(get_string('class_deleteconfirm', 'local_meetinghouse_hub'))
            . '>' . get_string('delete') . '</a>';

        echo '</td></tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
