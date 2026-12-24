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
 * Student feedback: what students said about a teacher in Feedback surveys, as figures only.
 *
 * A teacher sees their own. A site administrator picks any teacher or, picking
 * none, reads the overview by client, program and class. Nobody else sees
 * another person's: a survey in a course two schools share answers for both.
 *
 * URL: /local/meetinghouse_transcript/student_feedback.php[?teacherid=N | ?client=N | ?cohort=N[&group=N]]
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\student_feedback;

require_login(null, false);
if (isguestuser()) {
    throw new moodle_exception('noguest');
}

$overseer = is_siteadmin();
$teacherid = $overseer ? optional_param('teacherid', 0, PARAM_INT) : (int) $USER->id;
$clientid = $overseer ? optional_param('client', -1, PARAM_INT) : -1;
$cohortid = $overseer ? optional_param('cohort', 0, PARAM_INT) : 0;
$groupid = $overseer ? optional_param('group', 0, PARAM_INT) : 0;

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/student_feedback.php');
$PAGE->set_url($baseurl, !$overseer ? [] : array_filter([
    'teacherid' => $teacherid ?: null,
    'client' => $clientid >= 0 ? $clientid : null,
    'cohort' => $cohortid ?: null,
    'group' => $groupid ?: null,
], static fn($value) => $value !== null));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
$title = get_string($overseer ? 'stfb_title' : 'stfb_mytitle', $component);
$PAGE->set_title($title);
$PAGE->set_heading($title);

$data = ['overseer' => $overseer, 'action' => $baseurl->out(false),
    'minimum' => student_feedback::minimum()];
if ($overseer) {
    $data += student_feedback::picker($teacherid);
}
if ($teacherid) {
    if ($overseer) {
        $data['teacher'] = fullname(core_user::get_user($teacherid, '*', MUST_EXIST));
    }
    $data['sections'] = student_feedback::teacher_page($teacherid, $overseer);
} else {
    $data += student_feedback::overview($baseurl, $clientid, $cohortid, $groupid);
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/student_feedback', $data);
echo $OUTPUT->footer();
