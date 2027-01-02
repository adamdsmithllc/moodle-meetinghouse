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
 * Class rating requests: the office asks teachers to rate their classes, for
 * single classes, a program or several, and sees who has finished.
 *
 * The classes are those the client report prints.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\class_rating_request;
use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\client_report_data;
use local_meetinghouse_transcript\program_classes;
use local_meetinghouse_transcript\school_scope;

require_login(null, false);
$context = context_system::instance();
require_capability(class_ratings::MANAGE, $context);

$cohortids = optional_param_array('cohortids', [], PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/class_rating_requests.php');
$ratingsurl = new moodle_url('/local/meetinghouse_transcript/class_ratings.php');
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('crate_requests', $component));
$PAGE->set_heading(get_string('crate_requests', $component));

$notice = school_scope::is_empty() ? school_scope::empty_notice() : '';
foreach (['clients', 'programs', 'portfolios'] as $table) {
    if (!$DB->get_manager()->table_exists('local_meetinghouse_hub_' . $table)) {
        $notice = get_string('cp_schema_missing', $component);
    }
}
if ($notice !== '') {
    echo $OUTPUT->header();
    echo $OUTPUT->notification($notice, 'info');
    echo $OUTPUT->footer();
    die();
}

// The programs the viewer can make a client report of.
$where = 'COALESCE(cl.ismock, 0) = 0';
[$clientsql, $clientparams] = school_scope::client_in_sql('cl.id', 'crqc');
[$cohortsql, $cohortparams] = school_scope::cohort_in_sql('c.id', 'crqo');
foreach (array_filter([$clientsql, $cohortsql]) as $sql) {
    $where .= " AND $sql";
}
$cohorts = [];
$records = $DB->get_recordset_sql(
    "SELECT c.id, c.name, pr.status, po.name AS portfolio, cl.name AS client
       FROM {cohort} c
       JOIN {local_meetinghouse_hub_programs} pr ON pr.cohortid = c.id
       JOIN {local_meetinghouse_hub_portfolios} po ON po.id = pr.portfolioid
       JOIN {local_meetinghouse_hub_clients} cl ON cl.id = po.clientid
      WHERE $where
   ORDER BY c.name, cl.name, po.name, c.id",
    $clientparams + $cohortparams
);
foreach ($records as $record) {
    $cohorts[(int) $record->id] ??= (object) ['name' => format_string($record->name), 'running' => false,
        'under' => format_string($record->client) . ' - ' . format_string($record->portfolio)];
    $cohorts[(int) $record->id]->running = $cohorts[(int) $record->id]->running || ($record->status ?: 'active') === 'active';
}
$records->close();
$cohortids = array_values(array_intersect(array_map('intval', array_keys($cohorts)), $cohortids));
$classes = $cohortids ? client_report_data::classes($cohortids) : [];
$open = class_rating_request::open();

$error = '';
$due = optional_param('due', '', PARAM_RAW_TRIMMED);
$note = optional_param('note', '', PARAM_RAW_TRIMMED);
$picked = optional_param_array('groupids', [], PARAM_INT);
if ($action !== '' && data_submitted()) {
    require_sesskey();
    if ($action === 'close' || $action === 'remind') {
        $id = required_param('id', PARAM_INT);
        if (!isset($open[$id])) {
            throw new moodle_exception('crate_err_norequest', $component, $baseurl);
        }
        if ($action === 'close') {
            class_rating_request::close($id);
            $message = get_string('crate_closed', $component);
        } else {
            $message = get_string('crate_reminded', $component, class_rating_request::notify([$id]));
        }
        redirect($baseurl, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    }
    // Only classes the page offered: any other id is dropped.
    $asked = array_intersect_key($classes, array_flip($picked));
    $day = $due === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $due, core_date::get_server_timezone_object());
    if (!$asked) {
        $error = get_string('crate_err_none', $component);
    } else if ($due !== '' && (!$day || $day->format('Y-m-d') !== $due || $day->getTimestamp() < schedule_day::today())) {
        $error = get_string('crate_err_date', $component);
    } else {
        $done = class_rating_request::create($asked, $day ? $day->getTimestamp() : 0, $note);
        redirect(
            $baseurl,
            get_string('crate_sent', $component, $done),
            null,
            $done->classes ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
        );
    }
}

// Each teacher of a class: how many of its students they have rated, and when they finished.
$groupids = array_merge(array_column($open, 'groupid'), array_keys($classes));
$teachers = class_ratings::teachers(array_column($open, 'groupid')) + class_ratings::teachers(array_keys($classes), true);
$ratings = class_ratings::for_groups($groupids);
$answers = class_rating_request::answers(array_keys($open));
$lines = static function (int $groupid, array $students, array $finished) use ($teachers, $ratings, $component): array {
    $out = [];
    foreach ($teachers[$groupid] ?? [] as $teacherid => $name) {
        $rated = array_filter(
            array_intersect_key($ratings[$groupid] ?? [], $students),
            static fn($entries) => !empty($entries[$teacherid]->labelid)
        );
        $out[] = [
            'name' => $name,
            'finished' => isset($finished[$teacherid]),
            'state' => isset($finished[$teacherid])
                ? get_string('crate_finishedon', $component, userdate(
                    $finished[$teacherid],
                    get_string('strftimedatetimeshort', 'langconfig')
                ))
                : get_string('crate_progress', $component, (object) ['rated' => count($rated), 'students' => count($students)]),
        ];
    }
    return $out;
};

$requests = [];
foreach ($open as $id => $request) {
    $groupid = (int) $request->groupid;
    $students = class_ratings::students((object) ['id' => $groupid, 'courseid' => (int) $request->courseid]);
    $requests[] = [
        'id' => (int) $id,
        'class' => format_string($request->groupname),
        'course' => format_string($request->course),
        'url' => (new moodle_url($ratingsurl, ['groupid' => $groupid]))->out(false),
        'teachers' => $lines($groupid, $students, $answers[$id] ?? []),
        'asked' => userdate((int) $request->timecreated, get_string('strftimedate', 'langconfig')),
        'due' => class_rating_request::day($request) ?: '-',
        'overdue' => class_rating_request::overdue($request),
    ];
}

$programlist = ['running' => [], 'ended' => []];
foreach ($cohorts as $id => $cohort) {
    $programlist[$cohort->running ? 'running' : 'ended'][] = ['id' => $id, 'name' => $cohort->name, 'under' => $cohort->under,
        'checked' => in_array($id, $cohortids, true)];
}

$offered = [];
$programs = $classes ? program_classes::of($cohortids) : [];
$asking = array_flip(array_column($open, 'groupid'));
foreach ($classes as $groupid => $class) {
    $students = class_ratings::students($class);
    $people = $lines((int) $groupid, $students, []);
    $over = $programs[(int) $class->cohortid][(int) $groupid]->over ?? false;
    $offered[] = [
        'id' => (int) $groupid,
        'name' => format_string($class->name),
        'course' => format_string($class->shortname),
        'program' => $cohorts[(int) $class->cohortid]->name,
        'teachers' => $people,
        'nostudents' => !$students,
        'disabled' => !$people || !$students,
        'checked' => $people && $students && ($error !== '' ? in_array((int) $groupid, $picked, true) : !$over),
        'over' => $over,
        'asking' => isset($asking[$groupid]),
    ];
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();
if ($error !== '') {
    echo $OUTPUT->notification($error, \core\output\notification::NOTIFY_ERROR);
}
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/class_rating_requests', [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'labelsurl' => (new moodle_url('/local/meetinghouse_transcript/class_rating_labels.php'))->out(false),
    'reporturl' => has_capability('local/meetinghouse_transcript:viewclientreport', $context)
        ? (new moodle_url('/local/meetinghouse_transcript/client_report.php'))->out(false) : '',
    'hasrequests' => (bool) $requests,
    'requests' => $requests,
    'hascohorts' => (bool) $cohorts,
    'hasrunning' => (bool) $programlist['running'],
    'running' => $programlist['running'],
    'hasended' => (bool) $programlist['ended'],
    'ended' => $programlist['ended'],
    'endedopen' => (bool) array_filter($cohortids, static fn($id) => !$cohorts[$id]->running),
    'chosen' => (bool) $cohortids,
    'cohortids' => $cohortids,
    'hasclasses' => (bool) $offered,
    'classes' => $offered,
    'due' => $due,
    'note' => $note,
    'filterrequests' => count($requests) > 10,
    'filterprograms' => count($cohorts) > 10,
    'filterclasses' => count($offered) > 10,
]);
echo $OUTPUT->footer();
