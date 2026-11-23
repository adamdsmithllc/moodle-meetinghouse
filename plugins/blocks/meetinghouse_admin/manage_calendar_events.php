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
 * Manage cohort vacations, holidays, and canceled classes.
 *
 * Creates calendar events for the chosen cohort's classes, on every course
 * where it has an mhattendance instance. Events are name-prefixed (Holiday:,
 * Vacation:, Canceled:) which is what mod_mhattendance recognises
 * when it skips days from the attendance audit and denominator.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/calendar/lib.php');

require_login();
require_capability('moodle/site:config', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$cohortfilter = optional_param('cohortid', 0, PARAM_INT);

$baseurl = new moodle_url('/blocks/meetinghouse_admin/manage_calendar_events.php');
$PAGE->set_url($baseurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('manage_calendar_events', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('manage_calendar_events', 'block_meetinghouse_admin'));

$messages = [];

// Process actions.

if ($action === 'add' && confirm_sesskey()) {
    $cohortid = required_param('newcohortid', PARAM_INT);
    $type     = required_param('type', PARAM_ALPHA);
    $name     = trim(optional_param('name', '', PARAM_TEXT));
    // The picked days arrive as dates and become midnights here, in the
    // admin's Moodle timezone. A timestamp built by the browser is midnight
    // in the browser's zone, which falls on the day before for a browser to
    // the east of that timezone, and the attendance audit then skips the
    // wrong day.
    $startts  = block_meetinghouse_admin_holidays_day(required_param('startdate', PARAM_ALPHANUMEXT));
    $endts    = block_meetinghouse_admin_holidays_day(required_param('enddate', PARAM_ALPHANUMEXT));

    if ($startts === null || $endts === null) {
        $messages = [['type' => 'error', 'text' => get_string('cal_err_baddate', 'block_meetinghouse_admin')]];
    } else {
        $messages = block_meetinghouse_admin_holidays_add($cohortid, $type, $name, $startts, $endts);
    }

    // Carry the filter forward so the user lands on the same cohort.
    redirect(
        new moodle_url($baseurl, ['cohortid' => $cohortid]),
        $messages[0]['text'] ?? '',
        null,
        ($messages[0]['type'] ?? 'info') === 'error'
            ? \core\output\notification::NOTIFY_ERROR
        : \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && confirm_sesskey()) {
    $batchid = required_param('batchid', PARAM_INT);
    block_meetinghouse_admin_holidays_delete($batchid);
    redirect(
        new moodle_url($baseurl, ['cohortid' => $cohortfilter]),
        get_string('cal_deleted', 'block_meetinghouse_admin'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Render.

echo $OUTPUT->header();

echo html_writer::tag(
    'p',
    get_string('cal_intro', 'block_meetinghouse_admin'),
    ['class' => 'text-muted']
);

$cohorts = block_meetinghouse_admin_holidays_get_cohorts();

if (empty($cohorts)) {
    echo $OUTPUT->notification(
        get_string('cal_no_cohorts', 'block_meetinghouse_admin'),
        \core\output\notification::NOTIFY_INFO
    );
    echo $OUTPUT->footer();
    exit;
}

// Add form.

echo html_writer::start_tag('div', ['class' => 'card mb-4']);
echo html_writer::tag(
    'div',
    html_writer::tag(
        'h3',
        get_string('cal_add_heading', 'block_meetinghouse_admin'),
        ['class' => 'h5 mb-0']
    ),
    ['class' => 'card-header']
);
echo html_writer::start_tag('div', ['class' => 'card-body']);

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => $baseurl->out(false),
    'class'  => 'pm-cal-form',
]);
echo html_writer::empty_tag(
    'input',
    ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]
);
echo html_writer::empty_tag(
    'input',
    ['type' => 'hidden', 'name' => 'action', 'value' => 'add']
);

echo html_writer::start_div('row g-3');

// Cohort selector.
echo html_writer::start_div('col-md-6');
echo html_writer::tag(
    'label',
    get_string('cal_cohort', 'block_meetinghouse_admin'),
    ['for' => 'newcohortid', 'class' => 'form-label']
);
$cohortopts = ['' => get_string('choosedots')];
foreach ($cohorts as $c) {
    $cohortopts[$c->id] = format_string($c->name);
}
echo html_writer::select(
    $cohortopts,
    'newcohortid',
    $cohortfilter ?: '',
    false,
    ['id' => 'newcohortid', 'class' => 'form-select', 'required' => 'required']
);
echo html_writer::end_div();

// Type selector.
echo html_writer::start_div('col-md-6');
echo html_writer::tag(
    'label',
    get_string('cal_type', 'block_meetinghouse_admin'),
    ['for' => 'type', 'class' => 'form-label']
);
$typeopts = [
    'holiday'  => get_string('cal_type_holiday', 'block_meetinghouse_admin'),
    'vacation' => get_string('cal_type_vacation', 'block_meetinghouse_admin'),
    'canceled' => get_string('cal_type_canceled', 'block_meetinghouse_admin'),
];
echo html_writer::select(
    $typeopts,
    'type',
    'holiday',
    false,
    ['id' => 'type', 'class' => 'form-select', 'required' => 'required']
);
echo html_writer::end_div();

// Name field.
echo html_writer::start_div('col-12');
echo html_writer::tag(
    'label',
    get_string('cal_name', 'block_meetinghouse_admin'),
    ['for' => 'name', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type'        => 'text',
    'name'        => 'name',
    'id'          => 'name',
    'class'       => 'form-control',
    'maxlength'   => 200,
    'placeholder' => get_string('cal_name_placeholder', 'block_meetinghouse_admin'),
]);
echo html_writer::tag(
    'small',
    get_string('cal_name_help', 'block_meetinghouse_admin'),
    ['class' => 'form-text text-muted']
);
echo html_writer::end_div();

// Date range.
// Today in the user's Moodle timezone, the zone the server reads the picked
// dates in.
$today = (new DateTime('now', core_date::get_user_timezone_object()))->format('Y-m-d');
echo html_writer::start_div('col-md-6');
echo html_writer::tag(
    'label',
    get_string('cal_start_date', 'block_meetinghouse_admin'),
    ['for' => 'startdate', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type'     => 'date',
    'name'     => 'startdate',
    'id'       => 'startdate',
    'class'    => 'form-control',
    'value'    => $today,
    'required' => 'required',
]);
echo html_writer::end_div();

echo html_writer::start_div('col-md-6');
echo html_writer::tag(
    'label',
    get_string('cal_end_date', 'block_meetinghouse_admin'),
    ['for' => 'enddate', 'class' => 'form-label']
);
echo html_writer::empty_tag('input', [
    'type'     => 'date',
    'name'     => 'enddate',
    'id'       => 'enddate',
    'class'    => 'form-control',
    'value'    => $today,
    'required' => 'required',
]);
echo html_writer::tag(
    'small',
    get_string('cal_end_help', 'block_meetinghouse_admin'),
    ['class' => 'form-text text-muted']
);
echo html_writer::end_div();

echo html_writer::end_div(); // Row.

echo html_writer::start_div('mt-3');
echo html_writer::tag(
    'button',
    get_string('cal_save', 'block_meetinghouse_admin'),
    ['type' => 'submit', 'class' => 'btn btn-primary']
);
echo html_writer::end_div();

echo html_writer::end_tag('form');
echo html_writer::end_tag('div'); // Card-body.
echo html_writer::end_tag('div'); // Card.

// Catch an end before the start without a round trip. The server checks
// the same and builds the timestamps itself.
$PAGE->requires->js_call_amd('block_meetinghouse_admin/calendar_events', 'init');

// List for the chosen cohort.

echo html_writer::start_tag('div', ['class' => 'card']);
echo html_writer::tag(
    'div',
    html_writer::tag(
        'h3',
        get_string('cal_list_heading', 'block_meetinghouse_admin'),
        ['class' => 'h5 mb-0']
    ),
    ['class' => 'card-header']
);
echo html_writer::start_tag('div', ['class' => 'card-body']);

// Filter.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $baseurl->out(false),
    'class'  => 'mb-3 d-flex align-items-end gap-2',
]);
echo html_writer::start_div();
echo html_writer::tag(
    'label',
    get_string('cal_filter_cohort', 'block_meetinghouse_admin'),
    ['for' => 'cohortid', 'class' => 'form-label me-2 mb-0']
);
$filteropts = ['' => get_string('cal_filter_all', 'block_meetinghouse_admin')];
foreach ($cohorts as $c) {
    $filteropts[$c->id] = format_string($c->name);
}
echo html_writer::select(
    $filteropts,
    'cohortid',
    $cohortfilter ?: '',
    false,
    ['id' => 'cohortid', 'class' => 'form-select d-inline-block', 'style' => 'width:auto']
);
echo html_writer::end_div();
echo html_writer::tag(
    'button',
    get_string('cal_filter', 'block_meetinghouse_admin'),
    ['type' => 'submit', 'class' => 'btn btn-outline-secondary']
);
echo html_writer::end_tag('form');

$batches = block_meetinghouse_admin_holidays_list($cohortfilter);

if (empty($batches)) {
    echo html_writer::tag(
        'p',
        get_string('cal_none_yet', 'block_meetinghouse_admin'),
        ['class' => 'text-muted mb-0']
    );
} else {
    echo html_writer::start_tag(
        'table',
        ['class' => 'generaltable w-100']
    );
    echo html_writer::start_tag('thead');
    echo html_writer::start_tag('tr');
    echo html_writer::tag('th', get_string('cal_col_cohort', 'block_meetinghouse_admin'));
    echo html_writer::tag('th', get_string('cal_col_type', 'block_meetinghouse_admin'));
    echo html_writer::tag('th', get_string('cal_col_name', 'block_meetinghouse_admin'));
    echo html_writer::tag('th', get_string('cal_col_dates', 'block_meetinghouse_admin'));
    echo html_writer::tag('th', get_string('cal_col_courses', 'block_meetinghouse_admin'));
    echo html_writer::tag(
        'th',
        get_string('cal_col_actions', 'block_meetinghouse_admin'),
        ['style' => 'width:1%']
    );
    echo html_writer::end_tag('tr');
    echo html_writer::end_tag('thead');
    echo html_writer::start_tag('tbody');

    foreach ($batches as $b) {
        $startday = userdate($b->timestart, get_string('strftimedate', 'langconfig'));
        $endday   = userdate(
            $b->timestart + max(0, $b->timeduration),
            get_string('strftimedate', 'langconfig')
        );
        $daterange = ($startday === $endday)
            ? $startday
            : ($startday . ' - ' . $endday);

        $typebadge = block_meetinghouse_admin_holidays_type_badge($b->type);
        $coursecount = (int) $b->coursecount;

        $deleteurl = new moodle_url($baseurl, [
            'action'   => 'delete',
            'batchid'  => $b->id,
            'cohortid' => $cohortfilter,
            'sesskey'  => sesskey(),
        ]);
        $deletebtn = html_writer::link(
            $deleteurl,
            get_string('delete'),
            [
                'class' => 'btn btn-sm btn-outline-danger',
            ] + \local_meetinghouse_core\confirm_modal::attributes(
                get_string('cal_confirm_delete', 'block_meetinghouse_admin')
            )
        );

        echo html_writer::start_tag('tr');
        echo html_writer::tag('td', format_string($b->cohortname));
        echo html_writer::tag('td', $typebadge);
        echo html_writer::tag('td', s($b->name) ?: html_writer::tag(
            'em',
            get_string('cal_no_name', 'block_meetinghouse_admin'),
            ['class' => 'text-muted']
        ));
        echo html_writer::tag('td', $daterange);
        echo html_writer::tag(
            'td',
            $coursecount,
            ['class' => 'text-end',
            'title' => get_string(
                'cal_courses_help',
                'block_meetinghouse_admin'
            )]
        );
        echo html_writer::tag('td', $deletebtn);
        echo html_writer::end_tag('tr');
    }

    echo html_writer::end_tag('tbody');
    echo html_writer::end_tag('table');
}

echo html_writer::end_tag('div'); // Card-body.
echo html_writer::end_tag('div'); // Card.

echo $OUTPUT->footer();

// Helpers.

/**
 * Cohorts that have at least one mhattendance instance.
 *
 * @return \stdClass[] each with id and name, alphabetised by name.
 */
function block_meetinghouse_admin_holidays_get_cohorts(): array {
    global $DB;
    $dbman = $DB->get_manager();
    if (!$dbman->table_exists('mhattendance')) {
        return [];
    }
    return $DB->get_records_sql(
        "SELECT DISTINCT c.id, c.name
           FROM {cohort} c
           JOIN {cohort_members} cm ON cm.cohortid = c.id
           JOIN {user_enrolments} ue ON ue.userid = cm.userid
           JOIN {enrol} e ON e.id = ue.enrolid
           JOIN {mhattendance} ca ON ca.course = e.courseid
       ORDER BY c.name ASC"
    );
}

/**
 * Distinct courses where the cohort has mhattendance instances and
 * has members enrolled. These are the courses we attach calendar events
 * to so the audit on each one skips the date.
 *
 * @param int $cohortid
 * @return int[] List of course ids.
 */
function block_meetinghouse_admin_holidays_courses_for_cohort(int $cohortid): array {
    global $DB;
    return $DB->get_fieldset_sql(
        "SELECT DISTINCT ca.course
           FROM {mhattendance} ca
           JOIN {enrol} e ON e.courseid = ca.course
           JOIN {user_enrolments} ue ON ue.enrolid = e.id
           JOIN {cohort_members} cm ON cm.userid = ue.userid
          WHERE cm.cohortid = :cid",
        ['cid' => $cohortid]
    );
}

/**
 * The classes in one course that a cohort's holiday belongs to. Another cohort's class on a shared
 * course keeps its day, so the event goes on the group, not the course. Beyond the register's named
 * cohort, a class counts only when most of it sits in the cohort: Promote keeps a student in the old
 * cohort, and one such student must not cancel a day for the next level's class.
 *
 * @param int $courseid
 * @param int $cohortid
 * @return int[] Group ids; a single 0 when a whole-course register means the course itself is the class.
 */
function block_meetinghouse_admin_holidays_groups_for_course(int $courseid, int $cohortid): array {
    global $DB;
    $groupids = array_map('intval', $DB->get_fieldset_sql(
        "SELECT DISTINCT ca.groupid
           FROM {mhattendance} ca
          WHERE ca.course = :course
            AND (ca.cohortid = :cid
                 OR 2 * (SELECT COUNT(1)
                           FROM {groups_members} gm
                           JOIN {cohort_members} cm ON cm.userid = gm.userid
                          WHERE gm.groupid = ca.groupid AND cm.cohortid = :cid2)
                    > (SELECT COUNT(1) FROM {groups_members} gm2 WHERE gm2.groupid = ca.groupid))",
        ['course' => $courseid, 'cid' => $cohortid, 'cid2' => $cohortid]
    ));
    return in_array(0, $groupids, true) ? [0] : $groupids;
}

/**
 * Bring the gradebook in line after a holiday changes which days count.
 *
 * @param int[] $courseids
 */
function block_meetinghouse_admin_holidays_regrade(array $courseids): void {
    global $DB, $CFG;
    require_once($CFG->dirroot . '/mod/mhattendance/lib.php');
    foreach (array_unique($courseids) as $courseid) {
        foreach ($DB->get_records('mhattendance', ['course' => $courseid]) as $instance) {
            mhattendance_update_grades($instance);
        }
    }
}

/**
 * Midnight that starts a day picked on the form, in the user's Moodle timezone.
 *
 * @param string $date the date input's value, YYYY-MM-DD
 * @return int|null null when the text is not a real date
 */
function block_meetinghouse_admin_holidays_day(string $date): ?int {
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return null;
    }
    return make_timestamp((int) $m[1], (int) $m[2], (int) $m[3]);
}

/**
 * Add a holiday/vacation/canceled batch.
 *
 * @param int $cohortid Cohort id
 * @param string $type holiday, vacation or canceled
 * @param string $name Event name
 * @param int $startts First day
 * @param int $endts Last day
 * @return array messages
 */
function block_meetinghouse_admin_holidays_add(
    int $cohortid,
    string $type,
    string $name,
    int $startts,
    int $endts
): array {
    global $DB, $USER, $CFG;
    require_once($CFG->dirroot . '/calendar/lib.php');

    $type = strtolower(trim($type));
    if (!in_array($type, ['holiday', 'vacation', 'canceled'], true)) {
        return [['type' => 'error', 'text' => get_string('cal_err_type', 'block_meetinghouse_admin')]];
    }

    if (!$DB->record_exists('cohort', ['id' => $cohortid])) {
        return [['type' => 'error', 'text' => get_string('cal_err_cohort', 'block_meetinghouse_admin')]];
    }

    $startts = usergetmidnight($startts);
    $endts   = usergetmidnight($endts);
    // An end before the start is a mistyped range; saving a guess at it
    // would cancel a day nobody chose.
    if ($endts < $startts) {
        return [['type' => 'error', 'text' => get_string('cal_err_dates', 'block_meetinghouse_admin')]];
    }
    // Duration covers from startts midnight to endts midnight + ~24h - 1s,
    // so a single-day event has duration 86399.
    $duration = ($endts - $startts) + DAYSECS - 1;

    $courses = block_meetinghouse_admin_holidays_courses_for_cohort($cohortid);
    if (empty($courses)) {
        return [['type' => 'error',
                 'text' => get_string('cal_no_courses', 'block_meetinghouse_admin')]];
    }

    $cohort = $DB->get_record('cohort', ['id' => $cohortid], 'id, name', MUST_EXIST);

    // The mod_mhattendance plugin finds these days by the English prefix, so it is a marker, not a translatable label.
    $prefix = ucfirst($type) . ': ';
    $eventname = $name !== ''
        ? $prefix . $name
        : rtrim($prefix, ': '); // For example just "Holiday".

    // Append cohort label so calendar viewers know which cohort it covers.
    $shownname = s($eventname) . ' (' . format_string($cohort->name) . ')';
    $eventname .= ' (' . format_string($cohort->name) . ')';

    // Insert batch row first.
    $batch = new stdClass();
    $batch->cohortid    = $cohortid;
    $batch->type        = $type;
    $batch->name        = $name;
    $batch->timestart   = $startts;
    $batch->timeduration = $duration;
    $batch->createdby   = $USER->id;
    $batch->timecreated = time();
    $batchid = $DB->insert_record('block_meetinghouse_admin_holidays', $batch);

    // One event per class the cohort has on each course.
    $eventids = [];
    $coursesdone = [];
    foreach ($courses as $cid) {
        foreach (block_meetinghouse_admin_holidays_groups_for_course((int) $cid, $cohortid) as $groupid) {
            $ev = new stdClass();
            $ev->name         = $eventname;
            $ev->description  = get_string(
                'cal_event_description',
                'block_meetinghouse_admin',
                (object) ['cohort' => format_string($cohort->name), 'batchid' => $batchid]
            );
            $ev->format       = FORMAT_HTML;
            $ev->courseid     = (int) $cid;
            $ev->groupid      = $groupid;
            $ev->userid       = $USER->id;
            $ev->modulename   = 0;
            $ev->instance     = 0;
            $ev->eventtype    = $groupid ? 'group' : 'course';
            $ev->type         = CALENDAR_EVENT_TYPE_STANDARD;
            $ev->timestart    = $startts;
            $ev->timeduration = $duration;
            $ev->visible      = 1;

            $created = calendar_event::create($ev, false);
            if ($created && !empty($created->id)) {
                $link = new stdClass();
                $link->batchid  = $batchid;
                $link->eventid  = $created->id;
                $link->courseid = (int) $cid;
                $DB->insert_record('block_meetinghouse_admin_holiday_events', $link);
                $eventids[] = $created->id;
                $coursesdone[(int) $cid] = true;
            }
        }
    }

    block_meetinghouse_admin_holidays_regrade(array_keys($coursesdone));

    return [[
        'type' => 'info',
        'text' => get_string(
            'cal_added',
            'block_meetinghouse_admin',
            (object) ['count' => count($coursesdone), 'name' => $shownname]
        ),
    ]];
}

/**
 * Delete a holiday batch and its underlying calendar events.
 *
 * @param int $batchid Batch id
 * @return void
 */
function block_meetinghouse_admin_holidays_delete(int $batchid): void {
    global $DB, $CFG;
    require_once($CFG->dirroot . '/calendar/lib.php');

    $links = $DB->get_records('block_meetinghouse_admin_holiday_events', ['batchid' => $batchid]);
    foreach ($links as $link) {
        $eventrec = $DB->get_record('event', ['id' => $link->eventid]);
        if ($eventrec) {
            $cev = calendar_event::load($eventrec);
            $cev->delete(false);
        }
    }
    $DB->delete_records('block_meetinghouse_admin_holiday_events', ['batchid' => $batchid]);
    $DB->delete_records('block_meetinghouse_admin_holidays', ['id' => $batchid]);

    block_meetinghouse_admin_holidays_regrade(array_column($links, 'courseid'));
}

/**
 * List holiday batches, optionally filtered to one cohort.
 *
 * @param int $cohortid 0 for all.
 * @return \stdClass[]
 */
function block_meetinghouse_admin_holidays_list(int $cohortid): array {
    global $DB;

    $where = $cohortid ? 'WHERE h.cohortid = :cid' : '';
    $params = $cohortid ? ['cid' => $cohortid] : [];

    return $DB->get_records_sql(
        "SELECT h.id, h.cohortid, c.name AS cohortname, h.type, h.name,
                h.timestart, h.timeduration, h.timecreated, h.createdby,
                (SELECT COUNT(DISTINCT e.courseid) FROM {block_meetinghouse_admin_holiday_events} e
                  WHERE e.batchid = h.id) AS coursecount
           FROM {block_meetinghouse_admin_holidays} h
           JOIN {cohort} c ON c.id = h.cohortid
        {$where}
       ORDER BY h.timestart DESC, c.name ASC",
        $params
    );
}

/**
 * Coloured badge for the type column.
 *
 * @param string $type holiday, vacation or canceled
 * @return string HTML
 */
function block_meetinghouse_admin_holidays_type_badge(string $type): string {
    $map = [
        'holiday'  => ['bg-success', 'cal_type_holiday'],
        'vacation' => ['bg-primary', 'cal_type_vacation'],
        'canceled' => ['bg-warning text-dark', 'cal_type_canceled'],
    ];
    $row = $map[$type] ?? ['bg-secondary', 'cal_type_holiday'];
    return html_writer::tag(
        'span',
        get_string($row[1], 'block_meetinghouse_admin'),
        ['class' => 'badge ' . $row[0]]
    );
}
