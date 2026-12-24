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
 * Teacher Dashboard page of the faculty hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown');

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/dashboard.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('dashboard', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('dashboard', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
$now = time();
$year = date('Y');

// Roster info. A shift belongs to the classes a teacher is scheduled on,
// not to the roster row (local_meetinghouse_hub_roster.shiftid was dropped in 2026041004),
// so the shift shown here comes from the live assignments.
$roster = $DB->get_record('local_meetinghouse_hub_roster', ['userid' => $userid, 'status' => 'active']);
$shiftnames = [];
foreach (\local_meetinghouse_hub\roster::get_classes($userid, true) as $cl) {
    if (!empty($cl->shiftname)) {
        $shiftnames[$cl->shiftname] = true;
    }
}

// Scheduled hours this week.
$scheduledhours = 0;
$sql = "SELECT sc.id, ts.starttime, ts.endtime
          FROM {local_meetinghouse_hub_schedule} sc
          JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
         WHERE sc.userid = :userid
           AND sc.effectivefrom <= :now
           AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now2)";
// A row runs through its last day, so its end is compared with today's midnight.
$slots = $DB->get_records_sql(
    $sql,
    ['userid' => $userid, 'now' => $now, 'now2' => \local_meetinghouse_core\schedule_day::today()]
);
foreach ($slots as $slot) {
    $start = strtotime("2026-01-01 " . $slot->starttime);
    $end = strtotime("2026-01-01 " . $slot->endtime);
    if ($end > $start) {
        $scheduledhours += ($end - $start) / 3600;
    }
}

// PD progress.
$yearstart = strtotime("$year-01-01");
$yearend = strtotime("$year-12-31");
$approvedpd = $DB->get_field_sql(
    "SELECT COALESCE(SUM(hours), 0) FROM {local_meetinghouse_hub_pd}
      WHERE userid = :userid AND status = 'approved'
        AND startdate >= :start AND startdate <= :end",
    ['userid' => $userid, 'start' => $yearstart, 'end' => $yearend]
);
$pendingpd = $DB->get_field_sql(
    "SELECT COALESCE(SUM(hours), 0) FROM {local_meetinghouse_hub_pd}
      WHERE userid = :userid AND status = 'pending'
        AND startdate >= :start AND startdate <= :end",
    ['userid' => $userid, 'start' => $yearstart, 'end' => $yearend]
);
$pdtarget = (float) get_config('local_meetinghouse_hub', 'pdtargethours');

// My courses (same logic as old teacherpanel).
$courses = enrol_get_users_courses($userid, true, 'id, fullname, shortname, visible', 'fullname ASC');

echo $OUTPUT->header();

// Quick links.
echo '<div class="row g-3 mb-4">';

$links = [
    ['url' => '/local/meetinghouse_hub/myschedule.php', 'label' => get_string('myschedule', 'local_meetinghouse_hub')],
    ['url' => '/local/meetinghouse_hub/availability.php', 'label' => get_string('myavailability', 'local_meetinghouse_hub')],
    ['url' => '/local/meetinghouse_hub/pd.php', 'label' => get_string('pd', 'local_meetinghouse_hub')],
    ['url' => '/local/meetinghouse_hub/leave.php', 'label' => get_string('leaverequests', 'local_meetinghouse_hub')],
];
// The two staffing screens, for those who may open them.
$syscontext = context_system::instance();
if (has_capability('local/meetinghouse_hub:manageschedule', $syscontext)) {
    $links[] = ['url' => '/local/meetinghouse_hub/weekboard.php', 'label' => get_string('weekboard', 'local_meetinghouse_hub')];
}
if (has_capability('local/meetinghouse_hub:manage', $syscontext)) {
    $links[] = ['url' => '/local/meetinghouse_hub/absences.php', 'label' => get_string('absences', 'local_meetinghouse_hub')];
}

foreach ($links as $link) {
    echo '<div class="col-md-4">';
    echo '<a href="' . (new moodle_url($link['url']))->out() . '" class="card text-decoration-none h-100">';
    echo '<div class="card-body text-center">';
    echo '<h5 class="card-title">' . s($link['label']) . '</h5>';
    echo '</div></a></div>';
}
echo '</div>';

// Contract & schedule summary.
echo '<div class="row g-3 mb-4">';

echo '<div class="col-md-6">';
echo '<div class="card h-100">';
echo '<div class="card-header"><h5 class="mb-0">' . get_string('dash_schedulesummary', 'local_meetinghouse_hub') . '</h5></div>';
echo '<div class="card-body">';
$contracthours = \local_meetinghouse_hub\hours::contract_hours();
$diff = $scheduledhours - $contracthours;
// A bold label with the language's own separator after it.
$label = function (string $key): string {
    return '<strong>' . get_string($key, 'local_meetinghouse_hub') . get_string('labelsep', 'langconfig') . '</strong>';
};

if ($roster) {
    echo '<p>' . $label('department')
        . s($roster->department ?: get_string('notset', 'local_meetinghouse_hub')) . '</p>';
    echo '<p>' . $label('shift')
        . (empty($shiftnames) ? get_string('notassigned', 'local_meetinghouse_hub')
            : s(implode(', ', array_keys($shiftnames)))) . '</p>';
}
echo '<p>' . $label('contract') . get_string('dash_hoursperweek', 'local_meetinghouse_hub', $contracthours) . '</p>';
echo '<p>' . $label('scheduled')
    . get_string('dash_hoursperweek', 'local_meetinghouse_hub', number_format($scheduledhours, 1));
if ($diff < 0) {
    echo ' <span class="badge bg-danger">'
        . get_string('dash_hrdeficit', 'local_meetinghouse_hub', number_format(abs($diff), 1)) . '</span>';
} else if ($diff > 0) {
    echo ' <span class="badge bg-warning text-dark">'
        . get_string('dash_hrovertime', 'local_meetinghouse_hub', number_format($diff, 1)) . '</span>';
} else {
    echo ' <span class="badge bg-success">' . get_string('ontarget', 'local_meetinghouse_hub') . '</span>';
}
echo '</p>';
echo '</div></div></div>';

// PD progress card.
echo '<div class="col-md-6">';
echo '<div class="card h-100">';
echo '<div class="card-header"><h5 class="mb-0">' . get_string('dash_pdyear', 'local_meetinghouse_hub', $year) . '</h5></div>';
echo '<div class="card-body">';
$pdtargetval = $pdtarget ? (float)$pdtarget : 0;
if ($pdtargetval > 0) {
    $pct = min(100, round(($approvedpd / $pdtargetval) * 100));
    echo '<div class="progress mb-2" style="height: 25px;">';
    $barclass = $pct >= 100 ? 'bg-success' : ($pct >= 50 ? 'bg-primary' : 'bg-warning');
    echo '<div class="progress-bar ' . $barclass . '" style="width: ' . $pct . '%">';
    echo get_string(
        'pdhoursprogress',
        'local_meetinghouse_hub',
        (object) ['completed' => (float) $approvedpd, 'target' => $pdtargetval]
    ) . '</div></div>';
} else {
    echo '<p>' . $label('approved') . get_string('hoursfull', 'local_meetinghouse_hub', (float) $approvedpd) . '</p>';
}
if ($pendingpd > 0) {
    echo '<p class="text-muted">' . get_string('dash_hourspending', 'local_meetinghouse_hub', (float) $pendingpd) . '</p>';
}
echo '</div></div></div>';

echo '</div>';

// My courses.
if (!empty($courses)) {
    echo '<div class="card">';
    echo '<div class="card-header"><h5 class="mb-0">' . get_string('mycourses') . '</h5></div>';
    echo '<div class="card-body">';
    echo '<div class="list-group list-group-flush">';
    foreach ($courses as $course) {
        $url = new moodle_url('/course/view.php', ['id' => $course->id]);
        echo '<a href="' . $url->out() . '" class="list-group-item list-group-item-action">';
        echo format_string($course->fullname);
        echo '</a>';
    }
    echo '</div></div></div>';
}

echo $OUTPUT->footer();
