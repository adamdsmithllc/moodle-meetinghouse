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
 * Exam session report.
 *
 * One row for each exam attempt in a window: when the student signed in, on
 * which machine, how many machines they used, what the attempt was sat as,
 * and when it began and ended. The roster-wide view that goes before Exam
 * login forensics, which compares two named accounts. Reads only.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\exam_calendar;
use block_meetinghouse_admin\local\exam_sessions;
use block_meetinghouse_admin\local\forensics_engine;
use block_meetinghouse_admin\local\school;

require_login();
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/exam_sessions.php');
$PAGE->set_title(get_string('link_exam_sessions', $component));
$PAGE->set_heading(get_string('link_exam_sessions', $component));
$PAGE->set_pagelayout('admin');

school::stop_if_no_school();

$dayobj = exam_calendar::day(optional_param('date', '', PARAM_RAW));
$starttime = optional_param('starttime', '00:00', PARAM_RAW);
$endtime = optional_param('endtime', '23:59', PARAM_RAW);
$courseid = optional_param('courseid', 0, PARAM_INT);
$show = optional_param('show', 'exam', PARAM_ALPHA) === 'all' ? 'all' : 'exam';
$download = optional_param('download', '', PARAM_ALPHA);

$clock = '/^([01]?\d|2[0-3]):([0-5]\d)$/';
if (!preg_match($clock, $starttime, $start)) {
    $starttime = '00:00';
    $start = [1 => 0, 2 => 0];
}
if (!preg_match($clock, $endtime, $end)) {
    $endtime = '23:59';
    $end = [1 => 23, 2 => 59];
}
$date = $dayobj->format('Y-m-d');
$from = (clone $dayobj)->setTime((int) $start[1], (int) $start[2])->getTimestamp();
// The whole of the last minute is inside the window.
$to = (clone $dayobj)->setTime((int) $end[1], (int) $end[2], 59)->getTimestamp();
if ($to < $from) {
    $to = $from + HOURSECS;
    $endtime = exam_calendar::format($to, '%H:%M');
}

$report = exam_sessions::build($from, $to, $show === 'exam', $courseid);
// A course with nothing in the window stays selected when the viewer may use it.
if ($courseid && !isset($report->courses[$courseid])) {
    $report->courses[$courseid] = exam_calendar::course_name($courseid);
}

$params = ['date' => $date, 'starttime' => $starttime, 'endtime' => $endtime, 'courseid' => $courseid];
// Seconds matter here: two sign-ins on one machine can be moments apart.
$clocktime = fn(int $time): string => exam_calendar::format(
    $time,
    $time >= $from && $time <= $to ? '%H:%M:%S' : '%Y-%m-%d %H:%M:%S'
);
$signin = fn(stdClass $r, callable $format): string => $r->late
    ? get_string('examsessions_signin_late', $component, $format($r->login)) : $format($r->login);

if ($download === 'csv') {
    require_once($CFG->libdir . '/csvlib.class.php');
    $export = new \csv_export_writer();
    $export->set_filename('exam_sessions_' . $date);
    $head = [get_string('examsessions_student', $component), get_string('username'), get_string('course'),
        get_string('modulename', 'quiz')];
    foreach (
        ['sitting', 'signin', 'machine', 'machines', 'machinecount', 'logins', 'started', 'finished', 'duration', 'flags'] as $key
    ) {
        $head[] = get_string('examsessions_col_' . $key, $component);
    }
    $export->add_data($head);
    $na = get_string('loginaudit_na', $component);
    $stamp = fn(int $time): string => exam_calendar::format($time, '%Y-%m-%d %H:%M:%S');
    foreach ($report->rows as $r) {
        $export->add_data([
            $r->name,
            $r->username,
            $r->course,
            $r->quiz,
            $r->sitting,
            $r->login ? $signin($r, $stamp) : $na,
            $r->machine !== '' ? $r->machine : $na,
            implode('; ', $r->machines),
            count($r->machines),
            $r->logins,
            $stamp($r->start),
            $r->finish ? $stamp($r->finish) : $r->state,
            $r->minutes === null ? $na : get_string('exampreviews_minutes', $component, $r->minutes),
            implode('; ', $r->flags),
        ]);
    }
    $export->download_file();
    exit;
}

$rows = [];
foreach ($report->rows as $r) {
    $url = new moodle_url('/blocks/meetinghouse_admin/exam_forensics.php', ['acct1' => $r->userid] + $params);
    $rows[] = [
        'name' => $r->name,
        'username' => $r->username,
        'url' => $url->out(false),
        'quiz' => $r->quiz,
        'course' => $r->course,
        'sitting' => $r->sitting,
        'login' => $r->login ? $signin($r, $clocktime) : '',
        'machine' => $r->machine,
        'machines' => count($r->machines) > 1
            ? get_string('examsessions_machines_all', $component, implode(', ', $r->machines)) : '',
        'machinecount' => count($r->machines),
        'start' => $clocktime($r->start),
        'finish' => $r->finish ? $clocktime($r->finish) : $r->state,
        'duration' => $r->minutes === null ? '' : get_string('exampreviews_minutes', $component, $r->minutes),
        'flags' => $r->flags,
    ];
}
$shared = [];
foreach ($report->shared as $machine => $names) {
    $shared[] = ['machine' => $machine, 'names' => implode('; ', $names), 'count' => count($names)];
}
$options = fn(array $list, $selected): array => array_map(
    fn($value, $label) => ['value' => $value, 'label' => $label, 'selected' => (string) $value === (string) $selected],
    array_keys($list),
    $list
);
$classify = has_capability('local/meetinghouse_transcript:viewexamreview_admin', context_system::instance());

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_exam_sessions', $component));
echo $OUTPUT->render_from_template('block_meetinghouse_admin/exam_sessions', [
    'intro' => get_string('examsessions_intro', $component, (object) [
        'zone' => forensics_engine::zone(), 'hours' => exam_sessions::LOOKBACK / HOURSECS]),
    'actionurl' => $PAGE->url->out(false),
    'date' => $date,
    'starttime' => $starttime,
    'endtime' => $endtime,
    'courses' => $options([0 => get_string('examsessions_allcourses', $component)] + $report->courses, $courseid),
    'shows' => $options(['exam' => get_string('examsessions_examsonly', $component),
        'all' => get_string('exampreviews_allquizzes', $component)], $show),
    'captureoff' => !$report->capture,
    'totals' => get_string('examsessions_totals', $component, (object) [
        'students' => $report->students, 'attempts' => count($rows)]),
    'left' => $report->left ? get_string('examsessions_left', $component, $report->left) : '',
    'classifyurl' => $classify ? (new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php'))->out(false) : '',
    'hasrows' => (bool) $rows,
    'rows' => $rows,
    'filter' => count($rows) > 10,
    'hasshared' => (bool) $shared,
    'shared' => $shared,
    'csvurl' => (new moodle_url($PAGE->url, $params + ['show' => $show, 'download' => 'csv']))->out(false),
]);
if (count($rows) > 10) {
    $PAGE->requires->js_call_amd(
        'block_meetinghouse_admin/row_filter',
        'init',
        ['examsessions-filter', '#examsessions-table tbody tr', 'examsessions-count']
    );
}
echo $OUTPUT->footer();
