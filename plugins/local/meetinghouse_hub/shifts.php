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
 * Manage Shifts: shifts and their timeslots.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$shiftid = optional_param('shiftid', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/shifts.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('manageshifts', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('manageshifts', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();

// A shift carries no school of its own: it belongs to whoever teaches on
// it. A change to its slots rewrites the sessions of every running register
// on it, so a school member may change a shift only while every running
// class on it is one of their school's, by the rule Class Management
// applies. A shift another school teaches on is the site admin's to change.
// A viewer in no school changes nothing, as on the locations page.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$noschool = !$scope->sees_all() && !$scope->tenant_ids();
$lockedshifts = [];
if (!$scope->sees_all()) {
    [$minesql, $mineparams] = $scope->class_or_course_sql('cl.groupid', 'cl.courseid', 'sl');
    $lockedshifts = array_flip(array_map('intval', $DB->get_fieldset_sql(
        "SELECT DISTINCT cl.shiftid
           FROM {local_meetinghouse_hub_classes} cl
          WHERE cl.status = 'active' AND NOT ($minesql)",
        $mineparams
    )));
}
$requireeditable = function (int $shiftid) use ($lockedshifts, $PAGE): void {
    if (isset($lockedshifts[$shiftid])) {
        redirect(
            $PAGE->url,
            get_string('shift_otherschool', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
};
// The page itself prints the notice for a viewer in no school.
if ($action !== '' && $noschool) {
    redirect($PAGE->url);
}

// A register copies its shift's time slots when the class is made, so a
// change to the slots has to reach the registers of the shift's running
// classes, or attendance keeps the old session count and times. New times
// for the same number of sessions reach every one of them. A different
// number of sessions changes how many were possible on every day of a
// register's life, marks or not, so it reaches only registers that hold no
// marks yet; one with marks keeps its sessions and is named, for the
// register's own settings to change if the new count should apply.
$resyncregisters = function (int $shiftid) use ($DB): string {
    // The attendance module is a separate plugin; without it no register exists to bring in line.
    if (!$DB->get_manager()->table_exists('mhattendance')) {
        return '';
    }
    $timeslots = array_values($DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $shiftid], 'sortorder ASC'));
    $updated = [];
    $kept = [];
    foreach ($DB->get_records('local_meetinghouse_hub_classes', ['shiftid' => $shiftid, 'status' => 'active']) as $cls) {
        $att = $cls->attendanceid ? $DB->get_record('mhattendance', ['id' => $cls->attendanceid]) : null;
        if (!$att || isset($updated[$att->id]) || isset($kept[$att->id])) {
            continue;
        }
        if (count($timeslots) === (int) $att->sessions_per_day) {
            $sessions = array_values($DB->get_records('mhattendance_sessions', ['instanceid' => $att->id], 'sessionnumber ASC'));
            foreach ($sessions as $i => $session) {
                if (isset($timeslots[$i])) {
                    $DB->update_record('mhattendance_sessions', (object) ['id' => $session->id,
                        'starttime' => $timeslots[$i]->starttime, 'endtime' => $timeslots[$i]->endtime]);
                }
            }
            $updated[$att->id] = true;
        } else if ($DB->record_exists('mhattendance_records', ['instanceid' => $att->id])) {
            $kept[$att->id] = format_string($att->name);
        } else {
            \local_meetinghouse_hub\class_register::sync($cls, (int) $att->id, true);
            $updated[$att->id] = true;
        }
    }
    $notice = $updated ? ' ' . get_string('slots_registersupdated', 'local_meetinghouse_hub', count($updated)) : '';
    if ($kept) {
        $notice .= ' ' . get_string(
            'slots_registerskept',
            'local_meetinghouse_hub',
            (object) ['count' => count($kept), 'names' => implode(', ', $kept)]
        );
    }
    return $notice;
};

// Handle shift actions.
if ($action === 'addshift' && confirm_sesskey()) {
    $record = new stdClass();
    $record->name = required_param('name', PARAM_TEXT);
    $record->shortname = required_param('shortname', PARAM_ALPHANUMEXT);
    $record->weekhours = required_param('weekhours', PARAM_INT);
    $record->starttime = required_param('starttime', PARAM_TEXT);
    $record->endtime = required_param('endtime', PARAM_TEXT);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_shifts');
    $record->timecreated = $now;
    $record->timemodified = $now;
    $DB->insert_record('local_meetinghouse_hub_shifts', $record);
    redirect(
        $PAGE->url,
        get_string('shift_added', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'editshift' && confirm_sesskey() && $id) {
    $requireeditable($id);
    $record = $DB->get_record('local_meetinghouse_hub_shifts', ['id' => $id], '*', MUST_EXIST);
    $record->name = required_param('name', PARAM_TEXT);
    $record->shortname = required_param('shortname', PARAM_ALPHANUMEXT);
    $record->weekhours = required_param('weekhours', PARAM_INT);
    $record->starttime = required_param('starttime', PARAM_TEXT);
    $record->endtime = required_param('endtime', PARAM_TEXT);
    $record->timemodified = $now;
    $DB->update_record('local_meetinghouse_hub_shifts', $record);
    redirect(
        $PAGE->url,
        get_string('shift_updated', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'deleteshift' && confirm_sesskey() && $id) {
    $requireeditable($id);
    // Check no timeslots, contracts, or schedule entries reference this shift.
    $slotcount = $DB->count_records('local_meetinghouse_hub_timeslots', ['shiftid' => $id]);
    $contractcount = $DB->count_records('local_meetinghouse_hub_contracts', ['shiftid' => $id]);
    if ($slotcount > 0 || $contractcount > 0) {
        redirect(
            $PAGE->url,
            get_string('shift_hasslots', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($DB->record_exists('local_meetinghouse_hub_classes', ['shiftid' => $id])) {
        redirect(
            $PAGE->url,
            get_string('shift_inuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_shifts', ['id' => $id]);
    redirect(
        $PAGE->url,
        get_string('shift_deleted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Handle timeslot actions.
if ($action === 'addslot' && confirm_sesskey() && $shiftid) {
    $requireeditable($shiftid);
    $record = new stdClass();
    $record->shiftid = $shiftid;
    $record->name = required_param('slotname', PARAM_TEXT);
    $record->starttime = required_param('slotstarttime', PARAM_TEXT);
    $record->endtime = required_param('slotendtime', PARAM_TEXT);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_timeslots', ['shiftid' => $shiftid]);
    $DB->insert_record('local_meetinghouse_hub_timeslots', $record);
    redirect(
        $PAGE->url,
        get_string('slot_added', 'local_meetinghouse_hub') . $resyncregisters($shiftid),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'editslot' && confirm_sesskey() && $id) {
    $record = $DB->get_record('local_meetinghouse_hub_timeslots', ['id' => $id], '*', MUST_EXIST);
    $requireeditable((int) $record->shiftid);
    $record->name = required_param('slotname', PARAM_TEXT);
    $record->starttime = required_param('slotstarttime', PARAM_TEXT);
    $record->endtime = required_param('slotendtime', PARAM_TEXT);
    $DB->update_record('local_meetinghouse_hub_timeslots', $record);
    redirect(
        $PAGE->url,
        get_string('slot_updated', 'local_meetinghouse_hub') . $resyncregisters((int) $record->shiftid),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'deleteslot' && confirm_sesskey() && $id) {
    $slotshiftid = (int) $DB->get_field('local_meetinghouse_hub_timeslots', 'shiftid', ['id' => $id]);
    $requireeditable($slotshiftid);
    $schedcount = $DB->count_records('local_meetinghouse_hub_schedule', ['timeslotid' => $id]);
    $availcount = $DB->count_records('local_meetinghouse_hub_availability', ['timeslotid' => $id]);
    if ($schedcount > 0 || $availcount > 0) {
        redirect(
            $PAGE->url,
            get_string('slot_inuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_timeslots', ['id' => $id]);
    redirect(
        $PAGE->url,
        get_string('slot_deleted', 'local_meetinghouse_hub') . $resyncregisters($slotshiftid),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Load data.
$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');
$allslots = $DB->get_records('local_meetinghouse_hub_timeslots', null, 'shiftid ASC, sortorder ASC');
$slotsbyshift = [];
foreach ($allslots as $slot) {
    $slotsbyshift[$slot->shiftid][] = $slot;
}

echo $OUTPUT->header();

if ($noschool) {
    echo $OUTPUT->notification($scope->noschool_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

// Add shift form.
echo html_writer::tag('h3', get_string('shift_add', 'local_meetinghouse_hub'));
echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $PAGE->url->out(false),
    'class' => 'mb-4',
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'addshift']);

echo '<div class="row g-2 align-items-end">';
echo '<div class="col-auto">';
echo '<label class="form-label" for="shift-name">' . get_string('name', 'local_meetinghouse_hub') . '</label>';
echo '<input type="text" name="name" id="shift-name" class="form-control" placeholder="'
    . s(get_string('shift_namehint', 'local_meetinghouse_hub')) . '" required>';
echo '</div>';
echo '<div class="col-auto">';
echo '<label class="form-label" for="shift-shortname">' . get_string('shift_shortname', 'local_meetinghouse_hub') . '</label>';
echo '<input type="text" name="shortname" id="shift-shortname" class="form-control" placeholder="'
    . s(get_string('shift_shortnamehint', 'local_meetinghouse_hub')) . '" required>';
echo '</div>';
echo '<div class="col-auto">';
echo '<label class="form-label" for="shift-weekhours">' . get_string('weekhours', 'local_meetinghouse_hub') . '</label>';
echo '<input type="number" name="weekhours" id="shift-weekhours" class="form-control" value="20" min="1" max="40" required>';
echo '</div>';
echo '<div class="col-auto">';
echo '<label class="form-label" for="shift-starttime">' . get_string('starttime', 'local_meetinghouse_hub') . '</label>';
echo '<input type="time" name="starttime" id="shift-starttime" class="form-control" value="08:00" required>';
echo '</div>';
echo '<div class="col-auto">';
echo '<label class="form-label" for="shift-endtime">' . get_string('endtime', 'local_meetinghouse_hub') . '</label>';
echo '<input type="time" name="endtime" id="shift-endtime" class="form-control" value="14:00" required>';
echo '</div>';
echo '<div class="col-auto">';
echo '<button type="submit" class="btn btn-primary">' . get_string('shift_add', 'local_meetinghouse_hub') . '</button>';
echo '</div>';
echo '</div>';
echo html_writer::end_tag('form');

// Display shifts and their timeslots.
if (empty($shifts)) {
    echo $OUTPUT->notification(get_string('shift_none', 'local_meetinghouse_hub'), 'info');
} else {
    foreach ($shifts as $shift) {
        $slots = $slotsbyshift[$shift->id] ?? [];
        $locked = isset($lockedshifts[(int) $shift->id]);

        echo '<div class="card mb-4">';
        echo '<div class="card-header d-flex justify-content-between align-items-center">';
        echo '<div>';
        echo '<h4 class="mb-0">' . format_string($shift->name) . '</h4>';
        echo '<small class="text-muted">' . get_string('shift_summary', 'local_meetinghouse_hub', (object) [
            'start' => s($shift->starttime),
            'end' => s($shift->endtime),
            'hours' => (int) $shift->weekhours,
        ]) . '</small>';
        echo '</div>';
        echo '<div>';

        // Delete shift button.
        if (!$locked) {
            $deleteurl = new moodle_url($PAGE->url, [
                'action' => 'deleteshift',
                'id' => $shift->id,
                'sesskey' => sesskey(),
            ]);
            echo $OUTPUT->action_link(
                $deleteurl,
                get_string('shift_delete', 'local_meetinghouse_hub'),
                new confirm_action(get_string('shift_deleteconfirm', 'local_meetinghouse_hub')),
                ['class' => 'btn btn-sm btn-outline-danger']
            );
        }
        echo '</div>';
        echo '</div>';

        echo '<div class="card-body">';

        // Timeslots table.
        if (!empty($slots)) {
            echo '<table class="table table-sm table-striped">';
            echo '<thead><tr>'
                . '<th>' . get_string('slot_period', 'local_meetinghouse_hub') . '</th>'
                . '<th>' . get_string('slot_start', 'local_meetinghouse_hub') . '</th>'
                . '<th>' . get_string('slot_end', 'local_meetinghouse_hub') . '</th>'
                . '<th>' . get_string('actions', 'local_meetinghouse_hub') . '</th>'
                . '</tr></thead>';
            echo '<tbody>';
            foreach ($slots as $slot) {
                echo '<tr>';
                echo '<td>' . format_string($slot->name) . '</td>';
                echo '<td>' . s($slot->starttime) . '</td>';
                echo '<td>' . s($slot->endtime) . '</td>';
                echo '<td>';
                if (!$locked) {
                    $delsloturl = new moodle_url($PAGE->url, [
                        'action' => 'deleteslot',
                        'id' => $slot->id,
                        'sesskey' => sesskey(),
                    ]);
                    echo $OUTPUT->action_link(
                        $delsloturl,
                        get_string('delete', 'local_meetinghouse_hub'),
                        new confirm_action(get_string('slot_deleteconfirm', 'local_meetinghouse_hub')),
                        ['class' => 'btn btn-sm btn-outline-danger']
                    );
                }
                echo '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        } else {
            echo html_writer::tag('p', get_string('slot_none', 'local_meetinghouse_hub'), ['class' => 'text-muted']);
        }

        // A shift the viewer may not change shows why in place of the form.
        if ($locked) {
            echo html_writer::tag(
                'p',
                get_string('shift_otherschool', 'local_meetinghouse_hub'),
                ['class' => 'text-muted small mb-0']
            );
            echo '</div>';
            echo '</div>';
            continue;
        }

        // Add timeslot form.
        echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mt-2">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="addslot">';
        echo '<input type="hidden" name="shiftid" value="' . (int) $shift->id . '">';
        echo '<div class="row g-2 align-items-end">';
        echo '<div class="col-auto">';
        echo '<label class="form-label" for="slot-name-' . (int) $shift->id . '">'
            . get_string('slot_periodname', 'local_meetinghouse_hub') . '</label>';
        echo '<input type="text" name="slotname" id="slot-name-' . (int) $shift->id
            . '" class="form-control form-control-sm" placeholder="'
            . s(get_string('slot_periodhint', 'local_meetinghouse_hub')) . '" required>';
        echo '</div>';
        echo '<div class="col-auto">';
        echo '<label class="form-label" for="slot-start-' . (int) $shift->id . '">'
            . get_string('slot_start', 'local_meetinghouse_hub') . '</label>';
        echo '<input type="time" name="slotstarttime" id="slot-start-' . (int) $shift->id
            . '" class="form-control form-control-sm" required>';
        echo '</div>';
        echo '<div class="col-auto">';
        echo '<label class="form-label" for="slot-end-' . (int) $shift->id . '">'
            . get_string('slot_end', 'local_meetinghouse_hub') . '</label>';
        echo '<input type="time" name="slotendtime" id="slot-end-' . (int) $shift->id
            . '" class="form-control form-control-sm" required>';
        echo '</div>';
        echo '<div class="col-auto">';
        echo '<button type="submit" class="btn btn-sm btn-secondary">'
            . get_string('slot_add', 'local_meetinghouse_hub') . '</button>';
        echo '</div>';
        echo '</div>';
        echo '</form>';

        echo '</div>';
        echo '</div>';
    }
}

echo $OUTPUT->footer();
