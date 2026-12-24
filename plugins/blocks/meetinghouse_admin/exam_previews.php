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
 * Exam preview report.
 *
 * One row for each preview a member of staff opened on an exam quiz: who,
 * when, for how long, how far they went, what became of the attempt, and
 * whether it fell before, during or after the exam of their own class. The
 * staff side of the question the exam session report asks about students.
 * Reads only.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\exam_calendar;
use block_meetinghouse_admin\local\exam_previews;
use block_meetinghouse_admin\local\forensics_engine;
use block_meetinghouse_admin\local\school;
use local_meetinghouse_transcript\exam_quiz_manager;

require_login();
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/exam_previews.php');
$PAGE->set_title(get_string('link_exam_previews', $component));
$PAGE->set_heading(get_string('link_exam_previews', $component));
$PAGE->set_pagelayout('admin');

school::stop_if_no_school();

$fromobj = exam_calendar::day(optional_param('from', '', PARAM_RAW), 'today -180 days');
$toobj = exam_calendar::day(optional_param('to', '', PARAM_RAW));
$show = optional_param('show', 'exam', PARAM_ALPHA) === 'all' ? 'all' : 'exam';
$courseid = optional_param('courseid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

if ($toobj < $fromobj) {
    $toobj = clone $fromobj;
}
$from = $fromobj->format('Y-m-d');
$to = $toobj->format('Y-m-d');

$report = exam_previews::build(
    $fromobj->getTimestamp(),
    (clone $toobj)->modify('+1 day')->getTimestamp() - 1,
    $show === 'exam',
    $courseid,
    $userid
);
// A course or person with nothing in the range stays selected when the viewer may see it.
if ($courseid && !isset($report->courses[$courseid])) {
    $report->courses[$courseid] = exam_calendar::course_name($courseid);
}
if ($userid && !isset($report->people[$userid])) {
    $user = school::can_see_person($userid) ? core_user::get_user($userid) : false;
    if (!$user) {
        throw new moodle_exception('invaliduserid');
    }
    $report->people[$userid] = fullname($user);
}

if ($download === 'csv') {
    require_once($CFG->libdir . '/csvlib.class.php');
    $export = new \csv_export_writer();
    $export->set_filename('exam_previews_' . $from . '_' . $to);
    $head = [get_string('exampreviews_col_person', $component), get_string('username'),
        get_string('exampreviews_col_roles', $component), get_string('course'), get_string('modulename', 'quiz')];
    foreach (['previewed', 'open', 'pages', 'finished', 'attempt', 'sittings', 'when'] as $key) {
        $head[] = get_string('exampreviews_col_' . $key, $component);
    }
    $export->add_data($head);
    $own = get_string('exampreviews_own', $component);
    foreach ($report->rows as $r) {
        $export->add_data([
            $r->name,
            $r->username,
            $r->roles,
            $r->course,
            $r->quiz,
            exam_calendar::format($r->start),
            $r->open,
            $r->pages,
            $r->finished,
            $r->fate,
            implode('; ', array_map(fn($s) => $s->text . ($s->own ? ' (' . $own . ')' : ''), $r->sittings)),
            $r->when,
        ]);
    }
    $export->download_file();
    exit;
}

$rows = array_map(fn($r) => [
    'name' => $r->name,
    'roles' => $r->roles,
    'quiz' => $r->quiz,
    'course' => $r->course,
    'start' => exam_calendar::format($r->start),
    'open' => $r->open,
    'pages' => $r->pages,
    'finished' => $r->finished,
    'fate' => $r->fate,
    'sittings' => $r->sittings,
    // A paper used term after term gathers more dates than a row can hold open.
    'many' => count($r->sittings) > 2 ? get_string('exampreviews_sittingscount', $component, count($r->sittings)) : '',
    'when' => $r->when,
    'during' => $r->bucket === 'during',
], $report->rows);
$summary = array_map(fn($p) => ['first' => exam_calendar::format($p->first), 'last' => exam_calendar::format($p->last)]
    + (array) $p, $report->summary);
$options = fn(array $list, $selected): array => array_map(
    fn($value, $label) => ['value' => $value, 'label' => $label, 'selected' => (string) $value === (string) $selected],
    array_keys($list),
    $list
);
$since = exam_previews::log_since();
$classify = has_capability('local/meetinghouse_transcript:viewexamreview_admin', context_system::instance());

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_exam_previews', $component));
echo $OUTPUT->render_from_template('block_meetinghouse_admin/exam_previews', [
    'intro' => get_string('exampreviews_intro', $component, forensics_engine::zone()),
    'logoff' => $since === null,
    'actionurl' => $PAGE->url->out(false),
    'from' => $from,
    'to' => $to,
    'shows' => $options(['exam' => get_string('examsessions_examsonly', $component),
        'all' => get_string('exampreviews_allquizzes', $component)], $show),
    'courses' => $options([0 => get_string('examsessions_allcourses', $component)] + $report->courses, $courseid),
    'people' => $options([0 => get_string('exampreviews_everyone', $component)] + $report->people, $userid),
    'totals' => get_string('exampreviews_totals', $component, (object) [
        'previews' => count($rows), 'people' => count($summary)]),
    'since' => $since ? get_string('exampreviews_logsince', $component, exam_calendar::format($since))
        : ($since === 0 ? get_string('exampreviews_logempty', $component) : ''),
    'left' => $report->left ? get_string('exampreviews_left', $component, $report->left) : '',
    'classifyurl' => $classify ? (new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php'))->out(false) : '',
    'hasrows' => (bool) $rows,
    'summary' => $summary,
    'rows' => $rows,
    'filter' => count($rows) > 10,
    'csvurl' => (new moodle_url($PAGE->url, ['from' => $from, 'to' => $to, 'show' => $show, 'courseid' => $courseid,
        'userid' => $userid, 'download' => 'csv']))->out(false),
    'note' => get_string('exampreviews_note', $component, (object) [
        'lead' => exam_quiz_manager::DEFAULT_OPEN_LEAD, 'lag' => exam_quiz_manager::DEFAULT_CLOSE_LAG]),
    'scoped' => school::is_scoped(),
]);
if (count($rows) > 10) {
    $PAGE->requires->js_call_amd(
        'block_meetinghouse_admin/row_filter',
        'init',
        ['exampreviews-filter', '#exampreviews-table tbody tr', 'exampreviews-count']
    );
}
echo $OUTPUT->footer();
