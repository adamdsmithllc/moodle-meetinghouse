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
 * Cohort psychometrics: did the placement test predict the exam results?
 *
 * Tests placement against the exam results of one cohort, marks students whose
 * results are out of line with their placement, and draws each student's
 * direction over the exams. The page writes nothing.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\psychometrics_engine;
use block_meetinghouse_admin\local\school;
use block_meetinghouse_admin\output\cohort_psychometrics;
use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:viewexamreview_admin', $context);

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);

$component = 'block_meetinghouse_admin';
$baseurl = new moodle_url('/blocks/meetinghouse_admin/cohort_psychometrics.php');
$PAGE->set_url($baseurl, $cohortid ? ['cohortid' => $cohortid] : []);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('link_cohort_psychometrics', $component));
$PAGE->set_heading(get_string('link_cohort_psychometrics', $component));

school::stop_if_empty();

// A cohort of another school is refused in the same words as one that does not exist.
$cohorts = school_scope::cohorts('id, name');
if ($cohortid && !isset($cohorts[$cohortid])) {
    throw new moodle_exception('invalidcohort', $component, $baseurl);
}

$report = null;
if ($cohortid) {
    $report = new cohort_psychometrics(psychometrics_engine::analyze($cohortid));
}

if ($report && $download === 'csv') {
    $report->send_csv('psychometrics_' . $cohorts[$cohortid]->name . '_' . userdate(time(), '%Y%m%d', 99, false));
    exit;
}

$options = [];
foreach ($cohorts as $cohort) {
    $options[] = ['id' => $cohort->id, 'name' => format_string($cohort->name, true, ['escape' => false]),
        'selected' => (int) $cohort->id === $cohortid];
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();
echo $OUTPUT->render_from_template($component . '/cohort_psychometrics', [
    'actionurl' => $baseurl->out(false),
    'cohorts' => $options,
    'csvurl' => $report ? (new moodle_url($baseurl, ['cohortid' => $cohortid, 'download' => 'csv']))->out(false) : '',
    'report' => $report ? $report->export_for_template($OUTPUT) : false,
]);
echo $OUTPUT->footer();
