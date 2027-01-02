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
 * The office's own notes in the client report: one about attendance for each
 * program, one for each class.
 *
 * Opened from the client report page, whose form names the programs.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\client_report_data;
use local_meetinghouse_transcript\report_notes;
use local_meetinghouse_transcript\school_scope;

require_login(null, false);
$context = context_system::instance();
require_capability(class_ratings::MANAGE, $context);
require_capability('local/meetinghouse_transcript:viewclientreport', $context);

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/client_report_notes.php');
$reporturl = new moodle_url('/local/meetinghouse_transcript/client_report.php');
$cohortids = array_values(array_unique(array_filter(
    optional_param_array('cohortids', [], PARAM_INT),
    static fn($id) => school_scope::can_see_cohort((int) $id)
)));
$cohorts = $DB->get_records_list('cohort', 'id', $cohortids, 'name, id', 'id, name');
if (!$cohorts) {
    redirect(
        $reporturl,
        get_string('cr_no_cohorts_selected', $component),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}
$params = [];
foreach (array_keys($cohorts) as $i => $id) {
    $params["cohortids[$i]"] = $id;
}
$url = new moodle_url($baseurl, $params);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('crnote_title', $component));
$PAGE->set_heading(get_string('crnote_title', $component));

$classes = client_report_data::classes(array_keys($cohorts));
$refused = (object) ['attendance' => [], 'classes' => []];
if (optional_param('save', 0, PARAM_BOOL) && data_submitted()) {
    require_sesskey();
    // Raw, because PARAM_TEXT cuts a note at a bare less than sign. Whatever prints a note escapes it.
    $attendance = optional_param_array('attendance', [], PARAM_RAW_TRIMMED);
    $notes = optional_param_array('classnote', [], PARAM_RAW_TRIMMED);
    $attendancewas = optional_param_array('attendancewas', [], PARAM_ALPHANUM);
    $notewas = optional_param_array('classnotewas', [], PARAM_ALPHANUM);
    $empty = report_notes::stamp('');
    foreach (array_intersect_key($attendance, $cohorts) as $cohortid => $note) {
        if (!report_notes::save((int) $cohortid, 0, $note, $attendancewas[$cohortid] ?? $empty)) {
            $refused->attendance[$cohortid] = $note;
        }
    }
    foreach (array_intersect_key($notes, $classes) as $groupid => $note) {
        if (!report_notes::save((int) $classes[$groupid]->cohortid, (int) $groupid, $note, $notewas[$groupid] ?? $empty)) {
            $refused->classes[$groupid] = $note;
        }
    }
    if (!$refused->attendance && !$refused->classes) {
        redirect($url, get_string('crnote_saved', $component), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

$notes = report_notes::get(array_keys($cohorts));
// A note that was refused stays in its field, beside the one that stands, so that its writer can put the two together.
$field = static fn(?string $stands, ?string $refused): array => ['text' => $refused ?? (string) $stands,
    'was' => report_notes::stamp((string) $stands), 'refused' => $refused !== null, 'stands' => (string) $stands];
$programs = [];
foreach ($cohorts as $cohortid => $cohort) {
    $mine = array_filter($classes, static fn($class) => (int) $class->cohortid === (int) $cohortid);
    $programs[] = [
        'id' => (int) $cohortid,
        'name' => format_string($cohort->name),
        'attendance' => $field($notes->attendance[$cohortid] ?? null, $refused->attendance[$cohortid] ?? null),
        'classes' => array_values(array_map(static fn($class) => ['id' => (int) $class->id, 'name' => format_string($class->name),
            'course' => format_string($class->shortname),
            'note' => $field($notes->classes[(int) $class->id] ?? null, $refused->classes[(int) $class->id] ?? null)], $mine)),
    ];
}

$PAGE->navbar->add(get_string('cr_client_report', $component), $reporturl);
$PAGE->navbar->add(get_string('crnote_title', $component));
echo $OUTPUT->header();
if ($refused->attendance || $refused->classes) {
    echo $OUTPUT->notification(
        get_string('crnote_meanwhile', $component, count($refused->attendance) + count($refused->classes)),
        \core\output\notification::NOTIFY_WARNING
    );
}
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/client_report_notes', [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'reporturl' => $reporturl->out(false),
    'programs' => $programs,
]);
echo $OUTPUT->footer();
