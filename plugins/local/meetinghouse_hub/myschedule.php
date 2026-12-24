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
 * Dated week view of the teacher's schedule.
 *
 * The base is the recurring
 * weekly pattern from local_meetinghouse_hub_schedule; on top of that we overlay
 * one-off class coverage rows, so a day the teacher is being covered for
 * shows the covered-away markers and a day they're covering someone else
 * shows the extra classes.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:viewown');

$weekoffset = optional_param('w', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/myschedule.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('myschedule', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('myschedule', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
$now = time();
// The server's day: the schedule's rows and the cover dates are kept in it.
$today = \local_meetinghouse_core\schedule_day::today();
$daynames = [
    0 => get_string('sunday', 'local_meetinghouse_hub'),
    1 => get_string('monday', 'local_meetinghouse_hub'),
    2 => get_string('tuesday', 'local_meetinghouse_hub'),
    3 => get_string('wednesday', 'local_meetinghouse_hub'),
    4 => get_string('thursday', 'local_meetinghouse_hub'),
    5 => get_string('friday', 'local_meetinghouse_hub'),
    6 => get_string('saturday', 'local_meetinghouse_hub'),
];
// The displayed week runs from the teaching week's first day, so a Saturday to
// Wednesday week is not cut in two by a Sunday start.
$days = [];
foreach (\local_meetinghouse_hub\work_week::all_day_numbers() as $d) {
    $days[$d] = $daynames[$d];
}
// Days outside the site's working week. Used to dim the card when there's
// no activity so the view still renders cleanly but working days visually
// dominate. Schedule or coverage entries on these days still render normally.
$weekenddays = array_values(array_diff(range(0, 6), \local_meetinghouse_hub\work_week::day_numbers()));

// The week offset shifts by whole weeks from the week that holds today.
$weekstart = \local_meetinghouse_core\schedule_day::plus_days(
    \local_meetinghouse_hub\work_week::week_start($today),
    $weekoffset * 7
);
$firstday = \local_meetinghouse_core\teaching_week::first_day();

// Pull the recurring schedule entries effective for this week.
// An entry is active if its effectivefrom <= end-of-this-week AND its
// effectiveto is NULL OR >= start-of-this-week.
$weekend = \local_meetinghouse_core\schedule_day::plus_days($weekstart, 7) - 1;
$sql = "SELECT sc.*, ts.name AS slotname, ts.starttime, ts.endtime, ts.shiftid,
               sh.name AS shiftname, c.fullname AS coursename,
               c.shortname AS courseshort, g.name AS groupname
          FROM {local_meetinghouse_hub_schedule} sc
          JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
          JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = ts.shiftid
     LEFT JOIN {course} c ON c.id = sc.courseid
     LEFT JOIN {groups} g ON g.id = sc.groupid
         WHERE sc.userid = :userid
           AND sc.effectivefrom <= :weekend
           AND (sc.effectiveto IS NULL OR sc.effectiveto >= :weekstart)
      ORDER BY ts.shiftid, sc.dayofweek, ts.sortorder";
$schedules = $DB->get_records_sql($sql, [
    'userid' => $userid,
    'weekend' => $weekend,
    'weekstart' => $weekstart,
]);

// Organize the base pattern by dayofweek.
$basebyday = [];
foreach ($schedules as $sc) {
    $basebyday[(int) $sc->dayofweek][] = $sc;
}

// Pull coverage overlays for this week.
// Two flavors: rows where we ARE the covered-for (so our normal
// classes disappear for that day) and rows where we're the cover
// (so someone else's classes appear on our schedule for that day).
$coveragebydate = [
    'away' => [], // By date: the coverer, for days we're covered.
    'extra' => [], // By date: the covered user and the extra classes.
];
if ($DB->get_manager()->table_exists('local_meetinghouse_hub_coverage')) {
    $weekdates = [];
    for ($i = 0; $i < 7; $i++) {
        $weekdates[] = \local_meetinghouse_core\schedule_day::plus_days($weekstart, $i);
    }
    [$dinsql, $dparams] = $DB->get_in_or_equal($weekdates, SQL_PARAMS_NAMED, 'd');

    // Days I'm being covered for.
    $dparams['uid'] = $userid;
    $awayrows = $DB->get_records_sql(
        "SELECT c.coveragedate, u.firstname, u.lastname
           FROM {local_meetinghouse_hub_coverage} c
           JOIN {user} u ON u.id = c.coveredby
          WHERE c.requesterid = :uid AND c.coveragedate {$dinsql}",
        $dparams
    );
    foreach ($awayrows as $row) {
        $coveragebydate['away'][(int) $row->coveragedate] =
            trim($row->firstname . ' ' . $row->lastname);
    }

    // Days I'm covering someone else.
    $dparams2 = array_merge($dparams, ['uid' => $userid]);
    $extrarows = $DB->get_records_sql(
        "SELECT c.id, c.coveragedate, c.requesterid,
                u.firstname, u.lastname
           FROM {local_meetinghouse_hub_coverage} c
           JOIN {user} u ON u.id = c.requesterid
          WHERE c.coveredby = :uid AND c.coveragedate {$dinsql}",
        $dparams2
    );
    foreach ($extrarows as $row) {
        $covdate = (int) $row->coveragedate;
        // Fetch what that requester is scheduled to teach on that
        // day's dayofweek, so we know what we're actually taking on.
        $dow = (int) date('w', $covdate);
        $extraclasses = $DB->get_records_sql(
            "SELECT sc.*, ts.name AS slotname, ts.starttime, ts.endtime,
                    c.fullname AS coursename, c.shortname AS courseshort,
                    g.name AS groupname
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
          LEFT JOIN {course} c ON c.id = sc.courseid
          LEFT JOIN {groups} g ON g.id = sc.groupid
              WHERE sc.userid = :rid
                AND sc.dayofweek = :dow
                AND sc.effectivefrom <= :covdate
                AND (sc.effectiveto IS NULL OR sc.effectiveto >= :covdate2)
           ORDER BY ts.sortorder",
            ['rid' => $row->requesterid, 'dow' => $dow,
             'covdate' => $covdate, 'covdate2' => $covdate]
        );
        $coveragebydate['extra'][$covdate] = [
            'for' => trim($row->firstname . ' ' . $row->lastname),
            'classes' => $extraclasses,
        ];
    }
}

echo $OUTPUT->header();

// Week nav.
$prevurl = new moodle_url($PAGE->url, ['w' => $weekoffset - 1]);
$nexturl = new moodle_url($PAGE->url, ['w' => $weekoffset + 1]);
$shortdate = get_string('strftimedateshort', 'langconfig');
$weeklabel = get_string('daterange', 'local_meetinghouse_hub', (object) [
    'from' => \local_meetinghouse_core\schedule_day::format($weekstart, $shortdate),
    'to' => \local_meetinghouse_core\schedule_day::format(
        \local_meetinghouse_core\schedule_day::plus_days($weekstart, 6),
        get_string('strftimedate', 'langconfig')
    ),
]);
echo '<div class="d-flex justify-content-between align-items-center mb-3">';
echo html_writer::link(
    $prevurl,
    '&larr; ' . get_string('mysched_prevweek', 'local_meetinghouse_hub'),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo '<h5 class="mb-0">' . s($weeklabel) . '</h5>';
echo html_writer::link(
    $nexturl,
    get_string('mysched_nextweek', 'local_meetinghouse_hub') . ' &rarr;',
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo '</div>';

if ($weekoffset !== 0) {
    $todayurl = new moodle_url($PAGE->url);
    echo '<div class="mb-2">' . html_writer::link(
        $todayurl,
        get_string('mysched_thisweek', 'local_meetinghouse_hub'),
        ['class' => 'btn btn-sm btn-link']
    ) . '</div>';
}

echo '<div class="row g-2">';
foreach ($days as $d => $dname) {
    $dayts = \local_meetinghouse_core\schedule_day::plus_days($weekstart, ($d - $firstday + 7) % 7);
    $ispast = $dayts < $today;
    $istoday = $dayts === $today;
    $isweekend = in_array($d, $weekenddays, true);
    $iscovered = isset($coveragebydate['away'][$dayts]);
    $extraforday = $coveragebydate['extra'][$dayts] ?? null;

    // A row shows only on the days it is in force: a teacher taken off a class
    // mid-week shows it up to the day before, the teacher taking over from the day.
    $baseslots = array_filter($basebyday[$d] ?? [], fn($sc) => (int) $sc->effectivefrom <= $dayts
        && \local_meetinghouse_core\schedule_day::in_force(empty($sc->effectiveto) ? null : (int) $sc->effectiveto, $dayts));
    $hasactivity = !empty($baseslots) || !empty($extraforday) || $iscovered;

    $cardclass = 'card h-100';
    if ($istoday) {
        $cardclass .= ' border-primary border-2';
    }
    if ($ispast) {
        $cardclass .= ' opacity-75';
    }
    // Weekend days with nothing scheduled get dimmed so the workweek
    // dominates visually, but they still render in case there's
    // legitimate activity (coverage, off-cycle client schedule, etc.).
    if ($isweekend && !$hasactivity && !$istoday) {
        $cardclass .= ' opacity-50';
    }

    echo '<div class="col">';
    echo '<div class="' . $cardclass . '">';
    echo '<div class="card-header text-center py-2"><h6 class="mb-0">' . s($dname) . '</h6>'
        . '<small class="text-muted">' . \local_meetinghouse_core\schedule_day::format($dayts, $shortdate) . '</small>'
        . ($istoday ? ' <span class="badge bg-primary">' . get_string('today', 'local_meetinghouse_hub') . '</span>' : '')
        . '</div>';
    echo '<div class="card-body p-2">';

    // Banner when covered.
    if ($iscovered) {
        echo '<div class="alert alert-warning py-1 px-2 small mb-2">'
            . get_string(
                'mysched_coveredby',
                'local_meetinghouse_hub',
                html_writer::tag('strong', s($coveragebydate['away'][$dayts]))
            )
            . '</div>';
    }

    if (empty($baseslots) && !$extraforday) {
        echo html_writer::tag(
            'p',
            get_string('mysched_noclasses', 'local_meetinghouse_hub'),
            ['class' => 'text-muted text-center mb-0 small']
        );
    } else {
        // Base recurring schedule. If the teacher is covered on this
        // date, render the cells struck-through so it's clear the
        // class is still there but NOT their responsibility that day.
        foreach ($baseslots as $sc) {
            $ismock = \local_meetinghouse_hub\hours::is_schedule_mock($sc);
            $classes = 'border rounded p-2 mb-2';
            $style = '';
            if ($iscovered) {
                $style = 'text-decoration: line-through; opacity: 0.6;';
            }
            if ($ismock) {
                // Dashed grey border + striped bg so mock cells read as
                // "not a real teaching load" at a glance.
                $classes .= ' border-dashed bg-light';
                $style .= ' opacity: 0.75;';
            }
            echo '<div class="' . $classes . '" style="' . $style . '">';
            if ($ismock) {
                echo '<div class="mb-1"><span class="badge bg-dark">'
                    . get_string('mock', 'local_meetinghouse_hub') . '</span></div>';
            }
            echo '<div class="fw-bold">' . s($sc->starttime . ' - ' . $sc->endtime) . '</div>';
            if (!empty($sc->slotname)) {
                echo '<div class="small">' . format_string($sc->slotname) . '</div>';
            }
            if (!empty($sc->courseshort)) {
                echo '<div class="small text-primary">'
                    . format_string($sc->courseshort) . '</div>';
            }
            if (!empty($sc->groupname)) {
                echo '<div class="small text-muted">'
                    . get_string('grouplabel', 'local_meetinghouse_hub', format_string($sc->groupname)) . '</div>';
            }
            echo '</div>';
        }

        // Coverage pickups  -  classes this user is covering on this
        // specific date, rendered with an info-styled border and a
        // "Covering for X" label.
        if ($extraforday && !empty($extraforday['classes'])) {
            foreach ($extraforday['classes'] as $ec) {
                $ecmock = \local_meetinghouse_hub\hours::is_schedule_mock($ec);
                $ecclasses = $ecmock
                    ? 'border border-dashed rounded p-2 mb-2 bg-light'
                    : 'border border-info rounded p-2 mb-2 bg-info-subtle';
                echo '<div class="' . $ecclasses . '">';
                if ($ecmock) {
                    echo '<div class="mb-1"><span class="badge bg-dark">'
                        . get_string('mock', 'local_meetinghouse_hub') . '</span></div>';
                }
                echo '<div class="fw-bold">' . s($ec->starttime . ' - ' . $ec->endtime)
                    . '</div>';
                if (!empty($ec->courseshort)) {
                    echo '<div class="small text-primary">'
                        . format_string($ec->courseshort) . '</div>';
                }
                if (!empty($ec->groupname)) {
                    echo '<div class="small text-muted">'
                        . get_string('grouplabel', 'local_meetinghouse_hub', format_string($ec->groupname)) . '</div>';
                }
                echo '<div class="small text-info-emphasis">'
                    . get_string('mysched_coveringfor', 'local_meetinghouse_hub', s($extraforday['for'])) . '</div>';
                echo '</div>';
            }
        }
    }

    echo '</div></div></div>';
}
echo '</div>';

// Teaching-hour totals from the shared helper. Core vs OT depend on the
// iscore flag on each schedule row; mock entries are filtered out.
if (!empty($schedules)) {
    $bd = \local_meetinghouse_hub\hours::breakdown($schedules);

    // Coverage delta for the displayed week only.
    $coveragedelta = 0.0;
    foreach ($coveragebydate['away'] as $covdate => $coverer) {
        $dow = (int) date('w', $covdate);
        foreach ($basebyday[$dow] ?? [] as $sc) {
            if (\local_meetinghouse_hub\hours::is_schedule_mock($sc)) {
                continue;
            }
            $coveragedelta -= \local_meetinghouse_hub\hours::slot_to_hours(
                $sc->starttime,
                $sc->endtime
            );
        }
    }
    foreach ($coveragebydate['extra'] as $covdate2 => $payload) {
        foreach ($payload['classes'] ?? [] as $ec) {
            if (\local_meetinghouse_hub\hours::is_schedule_mock($ec)) {
                continue;
            }
            $coveragedelta += \local_meetinghouse_hub\hours::slot_to_hours(
                $ec->starttime,
                $ec->endtime
            );
        }
    }

    $adjusted = $bd['total'] + $coveragedelta;

    echo '<div class="mt-3 p-3 border rounded">';
    echo '<div class="row g-2 small">';
    echo '<div class="col-sm-3"><div class="text-muted">' . get_string('mysched_core', 'local_meetinghouse_hub') . '</div>'
        . '<div class="h4 mb-0">' . number_format($bd['core'], 1) . '</div></div>';
    echo '<div class="col-sm-3"><div class="text-muted">' . get_string('sched_ot', 'local_meetinghouse_hub') . '</div>'
        . '<div class="h4 mb-0">' . number_format($bd['ot_gross'], 1) . '</div></div>';
    if ($bd['deficit'] > 0.001) {
        echo '<div class="col-sm-3"><div class="text-muted">' . get_string('deficit', 'local_meetinghouse_hub') . '</div>'
            . '<div class="h4 mb-0 text-danger">'
            . number_format($bd['deficit'], 1) . '</div></div>';
    }
    if ($bd['ot_payable'] > 0.001) {
        echo '<div class="col-sm-3"><div class="text-muted">'
            . get_string('mysched_payableot', 'local_meetinghouse_hub') . '</div>'
            . '<div class="h4 mb-0 text-warning">+'
            . number_format($bd['ot_payable'], 1) . '</div></div>';
    }
    if ($bd['mock'] > 0.001) {
        echo '<div class="col-sm-3"><div class="text-muted">'
            . get_string('mysched_mockexcluded', 'local_meetinghouse_hub') . '</div>'
            . '<div class="h4 mb-0 text-muted">'
            . number_format($bd['mock'], 1) . '</div></div>';
    }
    echo '</div>';

    if (abs($coveragedelta) > 0.001) {
        $sign = $coveragedelta > 0 ? '+' : '';
        $dcls = $coveragedelta > 0 ? 'text-info' : 'text-warning';
        echo '<div class="mt-2 small">' . get_string('mysched_aftercoverage', 'local_meetinghouse_hub', (object) [
            'hours' => html_writer::tag(
                'strong',
                get_string('hourscount', 'local_meetinghouse_hub', number_format($adjusted, 1))
            ),
            'delta' => html_writer::span(get_string(
                'mysched_coveragedelta',
                'local_meetinghouse_hub',
                $sign . number_format($coveragedelta, 1)
            ), $dcls),
        ]) . '</div>';
    }
    echo '</div>';
}

echo $OUTPUT->footer();
