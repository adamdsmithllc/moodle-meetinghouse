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
 * Enters a holiday, a break or a canceled day for a school, a program or one
 * class. \block_meetinghouse_admin\local\holidays keeps a calendar event on
 * every class it is for, and mod_mhattendance leaves those days out of its
 * audits and figures.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

use block_meetinghouse_admin\local\holidays;

require_once(__DIR__ . '/../../config.php');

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

// Process actions.

if ($action === 'add' && data_submitted()) {
    require_sesskey();
    $type = required_param('type', PARAM_ALPHA);
    $name = trim(optional_param('name', '', PARAM_TEXT));
    // The picked days arrive as dates and become midnights here, in the
    // admin's Moodle timezone. A timestamp built by the browser is midnight
    // in the browser's zone, which falls on the day before for a browser to
    // the east of that timezone, and the attendance audit then skips the
    // wrong day.
    $startts = block_meetinghouse_admin_holidays_day(required_param('startdate', PARAM_ALPHANUMEXT));
    $endts   = block_meetinghouse_admin_holidays_day(required_param('enddate', PARAM_ALPHANUMEXT));

    if ($startts === null || $endts === null) {
        $result = (object) ['error' => get_string('cal_err_baddate', 'block_meetinghouse_admin')];
    } else {
        $result = holidays::add(required_param('target', PARAM_ALPHANUMEXT), $type, $name, $startts, $endts);
    }

    // Carry the filter forward so the user lands on the same list.
    redirect(
        new moodle_url($baseurl, $cohortfilter ? ['cohortid' => $cohortfilter] : []),
        $result->error !== '' ? $result->error : get_string(
            'cal_added',
            'block_meetinghouse_admin',
            (object) ['count' => $result->courses, 'name' => s($result->label)]
        ),
        null,
        $result->error !== '' ? \core\output\notification::NOTIFY_ERROR : \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && data_submitted()) {
    require_sesskey();
    holidays::delete(required_param('batchid', PARAM_INT));
    redirect(
        new moodle_url($baseurl, $cohortfilter ? ['cohortid' => $cohortfilter] : []),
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

$cohorts = holidays::programs();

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

if ($cohortfilter) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cohortid', 'value' => $cohortfilter]);
}

// Whom it is for: a school, a program or one class, in one list that can be searched.
echo html_writer::start_div('col-md-6');
echo html_writer::tag(
    'label',
    get_string('cal_for', 'block_meetinghouse_admin'),
    ['for' => 'caltarget', 'class' => 'form-label']
);
$targets = holidays::targets();
$preset = 'program-' . $cohortfilter;
echo html_writer::select(
    ['' => get_string('choosedots')] + $targets,
    'target',
    isset($targets[$preset]) ? $preset : '',
    false,
    ['id' => 'caltarget', 'class' => 'form-select', 'required' => 'required']
);
$PAGE->requires->js_call_amd('core/form-autocomplete', 'enhance', [
    '#caltarget', false, '', get_string('cal_for_search', 'block_meetinghouse_admin'),
]);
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

$batches = holidays::entries($cohortfilter);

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
    echo html_writer::tag('th', get_string('cal_for', 'block_meetinghouse_admin'));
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

        $deletebtn = html_writer::tag(
            'form',
            html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'delete'])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'batchid', 'value' => $b->id])
            . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'cohortid', 'value' => $cohortfilter])
            . html_writer::tag('button', get_string('delete'), [
                'type' => 'submit',
                'class' => 'btn btn-sm btn-outline-danger',
            ] + \local_meetinghouse_core\confirm_modal::attributes(
                get_string('cal_confirm_delete', 'block_meetinghouse_admin')
            )),
            ['method' => 'post', 'action' => $baseurl->out(false)]
        );

        echo html_writer::start_tag('tr');
        echo html_writer::tag('td', $b->label);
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
