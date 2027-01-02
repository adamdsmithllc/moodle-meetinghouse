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
 * Lay out the transcript course of a program: what would be made, then one button.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use core\output\notification;
use local_meetinghouse_transcript\form\setup_form;
use local_meetinghouse_transcript\output\transcript_course_plan;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\transcript_course_builder;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$cohortid = optional_param('cohortid', 0, PARAM_INT);
if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/transcript_course.php');
$url = new moodle_url($baseurl, $cohortid ? ['cohortid' => $cohortid] : []);
$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_title(get_string('tcourse_title', $component));
$PAGE->set_heading(get_string('tcourse_title', $component));
$PAGE->set_pagelayout('admin');

$data = ['baseurl' => $baseurl->out(false), 'url' => $url->out(false), 'sesskey' => sesskey(), 'cohorts' => [], 'plan' => false];
foreach (school_scope::cohorts('id, name') as $cohort) {
    if ($cohort->name === \local_meetinghouse_core\staff_cohort::name()) {
        continue;
    }
    $data['cohorts'][] = ['value' => (int) $cohort->id, 'label' => format_string($cohort->name),
        'selected' => (int) $cohort->id === $cohortid];
}
$form = null;
if ($cohortid) {
    $plan = transcript_course_builder::plan($cohortid);
    $form = $plan->courseid ? null : new setup_form($url, ['settings' => $plan->settings, 'state' => $plan->state]);
    $settings = $form ? $form->get_data() : null;
    if ($settings || (!$form && data_submitted() && confirm_sesskey())) {
        if (($form ? $settings->state : required_param('state', PARAM_ALPHANUM)) !== $plan->state) {
            redirect($url, get_string('tcourse_changed', $component), null, notification::NOTIFY_WARNING);
        }
        if (!$form) {
            // Only what the page offered: these classes are the program's own, whose school was checked above.
            $settings = (object) ['switch' => []];
            $days = optional_param_array('day', [], PARAM_ALPHANUMEXT);
            foreach (array_keys(optional_param_array('switch', [], PARAM_INT)) as $classgroupid) {
                $day = DateTimeImmutable::createFromFormat(
                    '!Y-m-d',
                    $days[$classgroupid] ?? '',
                    core_date::get_server_timezone_object()
                );
                if (!$day) {
                    redirect($url, get_string('tcourse_switch_badday', $component), null, notification::NOTIFY_ERROR);
                }
                $settings->switch[(int) $classgroupid] = $day->getTimestamp();
            }
            if (!$plan->changes && !$settings->switch) {
                redirect($url, get_string('tcourse_switch_none', $component), null, notification::NOTIFY_INFO);
            }
        }
        $done = transcript_course_builder::build($cohortid, $settings);
        redirect(
            $url,
            $done->errors ? implode(' ', $done->errors) : get_string('tcourse_done', $component),
            null,
            $done->errors ? notification::NOTIFY_ERROR : notification::NOTIFY_SUCCESS
        );
    }
    $shown = new transcript_course_plan($plan);
    $data['plan'] = $shown->export_for_template($PAGE->get_renderer('core'));
    $data['switches'] = $shown->switches();
    $data['hasswitches'] = (bool) $data['switches'];
    $data['state'] = $plan->state;
    $data['changes'] = (bool) $plan->changes;
    $data['button'] = $plan->courseid && ($plan->changes || $data['switches']);
}

echo $OUTPUT->header();
if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/transcript_course', $data);
if ($form) {
    $form->display();
}
echo $OUTPUT->footer();
