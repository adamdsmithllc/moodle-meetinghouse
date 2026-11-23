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
 * My Availability: a teacher marks the shifts and days they can teach.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:editavailability', 'avail_action');

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/availability.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('myavailability', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('myavailability', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;

// The days shown are the suite's teaching week (the core teachingweek setting).
$days = \local_meetinghouse_hub\work_week::days();
$statuses = [
    'available' => get_string('available', 'local_meetinghouse_hub'),
    'unavailable' => get_string('unavailable', 'local_meetinghouse_hub'),
    'overtime_only' => get_string('overtimeonly', 'local_meetinghouse_hub'),
];

// Load shifts and their timeslots.
$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');
$allslots = $DB->get_records('local_meetinghouse_hub_timeslots', null, 'shiftid ASC, sortorder ASC');
$slotsbyshift = [];
foreach ($allslots as $slot) {
    $slotsbyshift[$slot->shiftid][] = $slot;
}

// Save availability: the form posts shift-level statuses, but storage
// remains per-timeslot (so existing readers in shifts.php and
// hours_report.php keep working). For each shift the user submits, we
// write the same status to every timeslot in that shift.
if (data_submitted() && confirm_sesskey()) {
    // ALPHAEXT, not ALPHA: the underscore in overtime_only has to survive
    // cleaning, or that choice never matches a known status and is dropped.
    $data = optional_param_array('avail', [], PARAM_ALPHAEXT);
    $now = time();

    foreach ($data as $key => $status) {
        // Key format: {shiftid}_{dayofweek}.
        if (!isset($statuses[$status])) {
            continue;
        }
        if (!preg_match('/^(\d+)_(\d+)$/', $key, $m)) {
            continue;
        }
        $shiftid = (int) $m[1];
        $dayofweek = (int) $m[2];

        $slots = $slotsbyshift[$shiftid] ?? [];
        foreach ($slots as $slot) {
            $existing = $DB->get_record('local_meetinghouse_hub_availability', [
                'userid' => $userid,
                'timeslotid' => $slot->id,
                'dayofweek' => $dayofweek,
            ]);

            if ($existing) {
                if ($existing->status !== $status) {
                    $existing->status = $status;
                    $existing->timemodified = $now;
                    $DB->update_record('local_meetinghouse_hub_availability', $existing);
                }
            } else {
                $record = new stdClass();
                $record->userid = $userid;
                $record->timeslotid = $slot->id;
                $record->dayofweek = $dayofweek;
                $record->status = $status;
                $record->timemodified = $now;
                $DB->insert_record('local_meetinghouse_hub_availability', $record);
            }
        }
    }

    redirect(
        $PAGE->url,
        get_string('availabilitysaved', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Load current availability: pick the most-common per-timeslot status
// per shift to derive the shift-level value. Since we always write the
// same status to every timeslot in a shift going forward, this will be
// uniform; the tally handles legacy data where slots may disagree.
$records = $DB->get_records('local_meetinghouse_hub_availability', ['userid' => $userid]);
$bytimeslot = [];
foreach ($records as $rec) {
    $bytimeslot[$rec->timeslotid . '_' . $rec->dayofweek] = $rec->status;
}

$shiftavail = [];
$mixedlegacy = false;

foreach ($shifts as $shift) {
    $slots = $slotsbyshift[$shift->id] ?? [];
    if (empty($slots)) {
        continue;
    }
    foreach ($days as $d => $dname) {
        $tally = ['available' => 0, 'unavailable' => 0, 'overtime_only' => 0];
        foreach ($slots as $slot) {
            $status = $bytimeslot[$slot->id . '_' . $d] ?? 'available';
            if (isset($tally[$status])) {
                $tally[$status]++;
            }
        }
        arsort($tally);
        $shiftavail[$shift->id . '_' . $d] = array_key_first($tally);
        if (count(array_filter($tally)) > 1) {
            $mixedlegacy = true;
        }
    }
}

echo $OUTPUT->header();

if (empty($shifts)) {
    echo $OUTPUT->notification(get_string('avail_noshifts', 'local_meetinghouse_hub'), 'info');
    echo $OUTPUT->footer();
    die();
}

if ($mixedlegacy) {
    echo $OUTPUT->notification(
        get_string('avail_mixedlegacy', 'local_meetinghouse_hub'),
        \core\output\notification::NOTIFY_INFO
    );
}

echo '<p class="text-muted">' . get_string('avail_intro', 'local_meetinghouse_hub') . '</p>';

echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';

echo '<div class="table-responsive">';
echo '<table class="table table-bordered table-sm align-middle">';
echo '<thead class="table-light"><tr><th>' . get_string('shift', 'local_meetinghouse_hub') . '</th>';
foreach ($days as $d => $dname) {
    echo '<th class="text-center">' . s($dname) . '</th>';
}
echo '</tr></thead><tbody>';

foreach ($shifts as $shift) {
    $slots = $slotsbyshift[$shift->id] ?? [];
    if (empty($slots)) {
        continue;
    }

    // Range of the shift: start of the first session to end of the last.
    $firstslot = reset($slots);
    $lastslot  = end($slots);
    $shiftrange = ($firstslot->starttime ?? '?') . ' - ' . ($lastslot->endtime ?? '?');

    echo '<tr>';
    echo '<td><strong>' . format_string($shift->name) . '</strong>';
    echo '<br><small class="text-muted">' . s($shiftrange) . '</small>';
    echo '</td>';

    foreach ($days as $d => $dname) {
        $key = $shift->id . '_' . $d;
        $current = $shiftavail[$key] ?? 'available';
        echo '<td class="text-center">';
        echo '<select name="avail[' . $key . ']" class="form-select form-select-sm avail-select"'
            . ' data-status="' . s($current) . '">';
        foreach ($statuses as $sval => $slabel) {
            $sel = ($current === $sval) ? ' selected' : '';
            echo '<option value="' . $sval . '"' . $sel . '>' . s($slabel) . '</option>';
        }
        echo '</select>';
        echo '</td>';
    }
    echo '</tr>';
}

echo '</tbody></table></div>';

echo '<button type="submit" class="btn btn-primary mt-3">' . get_string('avail_save', 'local_meetinghouse_hub') . '</button>';
echo '</form>';

echo '<style>
select.avail-select option[value="available"] { background-color: #d4edda; }
select.avail-select option[value="unavailable"] { background-color: #f8d7da; }
select.avail-select option[value="overtime_only"] { background-color: #fff3cd; }
select.avail-select[data-status="available"] { background-color: #d4edda; }
select.avail-select[data-status="unavailable"] { background-color: #f8d7da; }
select.avail-select[data-status="overtime_only"] { background-color: #fff3cd; }
</style>';
$PAGE->requires->js_call_amd('local_meetinghouse_hub/availability', 'init');

echo $OUTPUT->footer();
