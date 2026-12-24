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
 * Class progress: each class's students from placement to exam results.
 *
 * The class list; one class, with where each student was recommended and
 * placed, the levels since and the exam results, set against earlier cohorts
 * and students who started at the same level; one student of a class; and the
 * class as a download.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\class_progress_engine;
use block_meetinghouse_admin\local\school;
use block_meetinghouse_admin\output\class_progress_page;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewall', $context);
// A client contact holds viewall too, and the page names every student of the
// school with their exam results. The right to release exam grades is staff's.
require_capability('local/meetinghouse_transcript:releaseexamgrades', $context);

$groupid = optional_param('groupid', 0, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$scope = optional_param('scope', 'current', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);

$baseurl = new moodle_url(class_progress_page::URL);
$title = get_string('classprogress', 'block_meetinghouse_admin');
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url($baseurl, array_filter([
    'groupid' => $groupid,
    'cohortid' => $cohortid,
    'userid' => $userid,
    'scope' => $scope === 'all' ? 'all' : '',
])));
$PAGE->set_pagelayout('report');
$PAGE->set_title($title);
$PAGE->set_heading($title);

school::stop_if_empty();

// The comparisons read every class of the school at once.
raise_memory_limit(MEMORY_EXTRA);

$engine = new class_progress_engine();
$report = null;
$student = null;
if ($groupid) {
    // A class or student of another school is answered like one that does not exist.
    $report = $engine->class_report($groupid, $cohortid);
    if (!$report) {
        throw new moodle_exception('cprog_notfound', 'block_meetinghouse_admin', $baseurl);
    }
    if ($userid) {
        $student = $report->students[$userid] ?? null;
        if (!$student) {
            throw new moodle_exception('cprog_notinclass', 'block_meetinghouse_admin', $baseurl);
        }
    }
}

$page = new class_progress_page($engine, $report, $student, $scope === 'all');
if ($report && $download === 'csv') {
    $page->send_csv();
}

$PAGE->navbar->add($title, $baseurl);
if ($report) {
    $PAGE->navbar->add(format_string($report->class->name), class_progress_page::class_url($report->class));
    if ($student) {
        $PAGE->navbar->add(fullname($student->user));
    }
} else {
    $PAGE->requires->js_call_amd('block_meetinghouse_admin/row_filter', 'init', ['mh-cp-filter', '.mh-cp-row', '']);
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template($page->template(), $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
