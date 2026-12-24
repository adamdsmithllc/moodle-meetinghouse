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
 * Hours Report: each teacher's teaching hours, overtime and deficit.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:viewall', context_system::instance());

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/hours_report.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('hoursreport', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('hoursreport', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$now = time();
$contracthours = \local_meetinghouse_hub\hours::contract_hours();

// Schools are kept apart: a non-admin reads the hours and availability of
// their own school's staff only, and a viewer in no school reads nothing.
$scope = \local_meetinghouse_hub\school_scope::for_user();
if ($scope->sees_nothing()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}
[$staffsql, $staffparams] = $scope->staff_sql('u.id');

// Get active faculty from the roster and the staff cohort.
$staffcohortname = \local_meetinghouse_core\staff_cohort::name();
$facultycohort = $DB->get_record('cohort', ['name' => $staffcohortname], '*', IGNORE_MULTIPLE);
if (!$facultycohort) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('hr_nostaffcohort', 'local_meetinghouse_hub', s($staffcohortname)), 'error');
    echo $OUTPUT->footer();
    die();
}

// Shift is no longer a roster attribute (it was dropped when we moved
// to per-schedule-entry shifts). Pull faculty basics without that join.
// The full set of name columns, so fullname() can follow the site's name display format.
$namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
$sql = "SELECT u.id, $namefields, u.email,
               r.department, r.status AS rosterstatus
          FROM {user} u
          JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
     LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
         WHERE u.deleted = 0
           AND (r.status IS NULL OR r.status = 'active')
           AND $staffsql
      ORDER BY u.lastname ASC, u.firstname ASC";
$faculty = $DB->get_records_sql($sql, ['cohortid' => $facultycohort->id] + $staffparams);

// For each teacher: breakdown into core, OT, deficit at 50-minute teaching
// hour rates, with mock entries excluded. Also derive their primary shift
// and current-week coverage delta (computed further below once per-teacher
// per-day breakdowns are available).

// Current week's bounds for coverage lookup.
// The server's day, as the schedule and the cover dates are kept.
$today = \local_meetinghouse_core\schedule_day::today();
$weekstart = \local_meetinghouse_hub\work_week::week_start($today);
$weekend = $weekstart + (7 * DAYSECS) - 1;

// Pre-compute breakdowns for each teacher using the shared hours helper.
// This pulls the schedule + iscore flag, converts to 50-minute teaching
// hours, and cascades mock exclusion through class/building/client/cohort.
$breakdowns = [];        // By user id: total, core, ot_gross, deficit, ot_payable and mock.
$hoursbydayteacher = []; // By user id and weekday: non-mock teaching hours, for the coverage delta.
$coredaybyteacher = [];  // By user id and weekday: core hours (iscore 1).
$otdaybyteacher = [];    // By user id and weekday: OT hours (iscore 0).
$shiftbyteacher = [];    // By user id: shift name and hours, or null.

foreach ($faculty as $f) {
    $sql = "SELECT sc.id, sc.courseid, sc.groupid, sc.dayofweek, sc.iscore,
                   ts.starttime, ts.endtime,
                   sh.id AS shiftid, sh.name AS shiftname, sh.weekhours AS shifthours
              FROM {local_meetinghouse_hub_schedule} sc
              JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
         LEFT JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = ts.shiftid
             WHERE sc.userid = :userid
               AND sc.effectivefrom <= :now
               AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now2)";
    $slots = $DB->get_records_sql(
        $sql,
        ['userid' => $f->id, 'now' => $now, 'now2' => \local_meetinghouse_core\schedule_day::today()]
    );

    $breakdowns[$f->id] = \local_meetinghouse_hub\hours::breakdown($slots);

    // Per-day hours for coverage delta: exclude mock. Split into core
    // vs OT so we know which bucket to credit/debit on coverage.
    $byday = [];          // Total non-mock hours per weekday.
    $bydaycore = [];     // Core non-mock hours per weekday.
    $bydayot = [];       // OT (iscore 0) non-mock hours per weekday.
    $shiftcount = [];
    $shiftmeta = [];
    foreach ($slots as $s) {
        if (\local_meetinghouse_hub\hours::is_schedule_mock($s)) {
            continue;
        }
        $h = \local_meetinghouse_hub\hours::slot_to_hours($s->starttime, $s->endtime);
        $dow = (int) $s->dayofweek;
        $byday[$dow] = ($byday[$dow] ?? 0.0) + $h;
        if (!empty($s->iscore)) {
            $bydaycore[$dow] = ($bydaycore[$dow] ?? 0.0) + $h;
        } else {
            $bydayot[$dow] = ($bydayot[$dow] ?? 0.0) + $h;
        }
        if (!empty($s->shiftid)) {
            $shiftcount[$s->shiftid] = ($shiftcount[$s->shiftid] ?? 0) + 1;
            $shiftmeta[$s->shiftid] = [
                'name' => $s->shiftname,
                'hours' => (int) ($s->shifthours ?? 0),
            ];
        }
    }
    $hoursbydayteacher[$f->id] = $byday;
    $coredaybyteacher[$f->id] = $bydaycore;
    $otdaybyteacher[$f->id] = $bydayot;

    if (!empty($shiftcount)) {
        arsort($shiftcount);
        $topid = array_key_first($shiftcount);
        $shiftbyteacher[$f->id] = $shiftmeta[$topid];
    } else {
        $shiftbyteacher[$f->id] = null;
    }
}

// Coverage delta for the current week per teacher. Tracks both the
// overall hour delta AND the core-vs-OT split so the covered teacher's
// core/deficit math reflects missed hours in the right bucket and the
// covering teacher's OT accrual reflects the additional work.
$coveragedeltadata = [];       // By user id: total delta, signed.
$coveragecoredelta = [];       // By user id: core hours delta, signed.
$coverageotdelta = [];         // By user id: OT hours delta, signed.
if ($DB->get_manager()->table_exists('local_meetinghouse_hub_coverage')) {
    $coveragerows = $DB->get_records_select(
        'local_meetinghouse_hub_coverage',
        'coveragedate >= :ws AND coveragedate <= :we',
        ['ws' => $weekstart, 'we' => $weekend]
    );
    foreach ($coveragerows as $cov) {
        $dow = (int) date('w', $cov->coveragedate);
        $reqid = (int) $cov->requesterid;
        $covid = (int) $cov->coveredby;

        $corehrs = $coredaybyteacher[$reqid][$dow] ?? 0.0;
        $othrs   = $otdaybyteacher[$reqid][$dow] ?? 0.0;
        $total    = $corehrs + $othrs;

        // Requester loses hours they did not work.
        $coveragedeltadata[$reqid] = ($coveragedeltadata[$reqid] ?? 0.0) - $total;
        $coveragecoredelta[$reqid] = ($coveragecoredelta[$reqid] ?? 0.0) - $corehrs;
        $coverageotdelta[$reqid]   = ($coverageotdelta[$reqid] ?? 0.0) - $othrs;

        // Covering teacher gains them. Picked-up hours are treated as
        // additional OT for the cover (they are above their own schedule),
        // which flows through the standard deficit-first ot_payable math.
        $coveragedeltadata[$covid] = ($coveragedeltadata[$covid] ?? 0.0) + $total;
        $coverageotdelta[$covid]   = ($coverageotdelta[$covid] ?? 0.0) + $total;
    }
}

// Filter.
$filterdept = optional_param('dept', '', PARAM_TEXT);

echo $OUTPUT->header();

if (empty($faculty)) {
    echo $OUTPUT->notification(get_string('hr_nofaculty', 'local_meetinghouse_hub'), 'info');
    echo $OUTPUT->footer();
    die();
}

// Department filter.
$departments = array_unique(array_filter(array_map(function ($f) {
    return $f->department ?? '';
}, $faculty)));
sort($departments);

if (!empty($departments)) {
    echo '<form method="get" class="mb-3 d-inline-flex gap-2 align-items-center">';
    echo '<label class="form-label mb-0" for="hub-dept">' . get_string('department', 'local_meetinghouse_hub')
        . get_string('labelsep', 'langconfig') . '</label>';
    echo '<select name="dept" id="hub-dept" class="form-select form-select-sm w-auto">';
    echo '<option value="">' . get_string('all') . '</option>';
    foreach ($departments as $d) {
        $sel = ($filterdept === $d) ? ' selected' : '';
        echo '<option value="' . s($d) . '"' . $sel . '>' . s($d) . '</option>';
    }
    echo '</select>';
    echo '<button type="submit" class="btn btn-sm btn-outline-secondary">' . get_string('apply') . '</button>';
    echo '</form>';
}

echo '<table class="table table-striped table-sm">';
echo '<thead><tr>';
foreach (
    ['teacher', 'deptshort', 'shift', 'hr_shifthrs', 'hr_core', 'hr_ot', 'deficit', 'hr_payableot',
        'hr_mockexcl', 'hr_covthisweek', 'hr_thisweek', 'status'] as $headingkey
) {
    echo '<th>' . get_string($headingkey, 'local_meetinghouse_hub') . '</th>';
}
echo '</tr></thead>';
echo '<tbody>';

foreach ($faculty as $f) {
    if (!empty($filterdept) && ($f->department ?? '') !== $filterdept) {
        continue;
    }

    $bd = $breakdowns[$f->id] ?? null;
    if (!$bd) {
        continue;
    }
    $corebase = $bd['core'];
    $otbase = $bd['ot_gross'];
    $mock = $bd['mock'];

    // Apply coverage deltas for the current week. Covered-teacher
    // core and OT are reduced by the missed hours (split by the
    // class's iscore flag); covering-teacher OT is bumped by the
    // picked-up hours.
    $coredelta = $coveragecoredelta[$f->id] ?? 0.0;
    $otdelta = $coverageotdelta[$f->id] ?? 0.0;
    $core = max(0.0, $corebase + $coredelta);
    $ot = max(0.0, $otbase + $otdelta);
    $deficit = max(0.0, $contracthours - $core);
    $payableot = max(0.0, $ot - $deficit);

    $covdelta = $coveragedeltadata[$f->id] ?? 0.0;
    $thisweek = $bd['total'] + $covdelta;

    $shift = $shiftbyteacher[$f->id] ?? null;
    $shiftname = $shift['name'] ?? '-';
    $shifthours = $shift['hours'] ?? $contracthours;

    // Status: deficit is the governing concern. If there's a deficit AND
    // OT fully covers it, status is neutral (on target with OT filling the
    // gap). If OT doesn't cover the deficit, they owe hours. If no deficit
    // and payable OT exists, it's paid overtime. Otherwise on target.
    if ($deficit > 0.001 && $payableot < 0.001) {
        $remainingdeficit = max(0.0, $deficit - $ot);
        $diffclass = 'text-danger';
        $difflabel = get_string('hr_owes', 'local_meetinghouse_hub', number_format($remainingdeficit, 1));
    } else if ($payableot > 0.001) {
        $diffclass = 'text-warning';
        $difflabel = get_string('hr_plusot', 'local_meetinghouse_hub', number_format($payableot, 1));
    } else {
        $diffclass = 'text-success';
        $difflabel = get_string('ontarget', 'local_meetinghouse_hub');
    }

    // Shift-structural gap (for example a shift of 18 hours against a
    // 20-hour contract). Shown as a badge on the Shift hrs
    // cell so admins can see at a glance why someone is expected to pick
    // up OT.
    $shiftnote = '';
    if ($shifthours && $shifthours < $contracthours) {
        $gap = $contracthours - $shifthours;
        $shiftnote = ' <span class="badge bg-secondary">' . get_string('hr_gap', 'local_meetinghouse_hub', $gap) . '</span>';
    }

    // Coverage cell.
    if ($covdelta > 0.001) {
        $covcell = '<span class="text-info">+' . number_format($covdelta, 1) . '</span>';
    } else if ($covdelta < -0.001) {
        $covcell = '<span class="text-warning">' . number_format($covdelta, 1) . '</span>';
    } else {
        $covcell = '<span class="text-muted">0</span>';
    }

    echo '<tr>';
    echo '<td>' . s(fullname($f)) . '</td>';
    echo '<td>' . s($f->department ?? '-') . '</td>';
    echo '<td>' . s($shiftname) . '</td>';
    echo '<td>' . ((float) $shifthours ?: '-') . $shiftnote . '</td>';
    echo '<td>' . number_format($core, 1) . '</td>';
    echo '<td>' . number_format($ot, 1) . '</td>';
    echo '<td>'
        . ($deficit > 0.001
            ? '<span class="text-danger">' . number_format($deficit, 1) . '</span>'
            : '<span class="text-muted">0</span>')
        . '</td>';
    echo '<td>'
        . ($payableot > 0.001
            ? '<span class="text-warning fw-bold">+' . number_format($payableot, 1) . '</span>'
            : '<span class="text-muted">0</span>')
        . '</td>';
    echo '<td>'
        . ($mock > 0.001
            ? '<span class="text-muted">' . number_format($mock, 1) . '</span>'
            : '<span class="text-muted">0</span>')
        . '</td>';
    echo '<td>' . $covcell . '</td>';
    echo '<td>' . number_format($thisweek, 1) . '</td>';
    echo '<td class="' . $diffclass . ' fw-bold">' . $difflabel . '</td>';
    echo '</tr>';
}

echo '</tbody></table>';

echo '<p class="text-muted small">' . get_string('hr_legend', 'local_meetinghouse_hub', $contracthours) . '</p>';

// Availability matrix summary.
echo '<h3 class="mt-4">' . get_string('hr_availmatrix', 'local_meetinghouse_hub') . '</h3>';

$shifts = $DB->get_records('local_meetinghouse_hub_shifts', null, 'sortorder ASC');
$allslots = $DB->get_records('local_meetinghouse_hub_timeslots', null, 'shiftid ASC, sortorder ASC');
$days = \local_meetinghouse_hub\work_week::short_days();

$sql = "SELECT a.*, u.firstname, u.lastname
          FROM {local_meetinghouse_hub_availability} a
          JOIN {user} u ON u.id = a.userid
         WHERE $staffsql
      ORDER BY u.lastname, u.firstname";
$allavail = $DB->get_records_sql($sql, $staffparams);

$availbyslotday = [];
foreach ($allavail as $a) {
    $key = $a->timeslotid . '_' . $a->dayofweek;
    $availbyslotday[$key][] = $a;
}

$slotsbyshift = [];
foreach ($allslots as $slot) {
    $slotsbyshift[$slot->shiftid][] = $slot;
}

foreach ($shifts as $shift) {
    $slots = $slotsbyshift[$shift->id] ?? [];
    if (empty($slots)) {
        continue;
    }

    echo '<h4>' . format_string($shift->name) . '</h4>';
    echo '<div class="table-responsive">';
    echo '<table class="table table-bordered table-sm">';
    echo '<thead class="table-light"><tr><th>' . get_string('timeslot', 'local_meetinghouse_hub') . '</th>';
    foreach ($days as $d => $dname) {
        echo '<th class="text-center">' . s($dname) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($slots as $slot) {
        echo '<tr>';
        echo '<td><strong>' . format_string($slot->name) . '</strong><br>';
        echo '<small>' . s($slot->starttime) . '-' . s($slot->endtime) . '</small></td>';

        foreach ($days as $d => $dname) {
            $key = $slot->id . '_' . $d;
            $entries = $availbyslotday[$key] ?? [];
            $avail = $ot = 0;
            foreach ($entries as $e) {
                if ($e->status === 'available') {
                    $avail++;
                } else if ($e->status === 'overtime_only') {
                    $ot++;
                }
            }
            echo '<td class="text-center">';
            if ($avail > 0) {
                echo '<span class="badge bg-success">' . get_string('hr_navail', 'local_meetinghouse_hub', $avail) . '</span> ';
            }
            if ($ot > 0) {
                echo '<span class="badge bg-warning text-dark">' . get_string('hr_not', 'local_meetinghouse_hub', $ot) . '</span> ';
            }
            if ($avail == 0 && $ot == 0) {
                echo '<span class="text-muted">-</span>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

echo $OUTPUT->footer();
