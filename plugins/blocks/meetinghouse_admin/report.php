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
 * Activity and Reports page: site activity overview, engagement and log browser.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\report\engine;
use block_meetinghouse_admin\report\renderer;

require_login();

$view = optional_param('view', 'overview', PARAM_ALPHA);
$range = optional_param('range', 'week', PARAM_ALPHA);
$export = optional_param('export', '', PARAM_ALPHA);
$pagenum = optional_param('page', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
$eventname = optional_param('eventname', '', PARAM_RAW_TRIMMED);

$syscontext = context_system::instance();

$canview = has_capability('local/meetinghouse_transcript:viewall', $syscontext);
if (!$canview) {
    $courses = get_user_capability_course(
        'local/meetinghouse_transcript:viewall',
        $USER->id,
        true,
        '',
        'shortname'
    );
    $canview = !empty($courses);
}
if (!$canview) {
    throw new required_capability_exception(
        $syscontext,
        'local/meetinghouse_transcript:viewall',
        'nopermissions',
        ''
    );
}

// A viewer bounded by a school with no cohorts has nothing to report on;
// the notice replaces a page of zeros.
if (
    class_exists('\\local_meetinghouse_transcript\\school_scope')
        && \local_meetinghouse_transcript\school_scope::is_empty()
) {
    $PAGE->set_context($syscontext);
    $PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/report.php'));
    $PAGE->set_pagelayout('admin');
    $PAGE->set_title(get_string('report_heading', 'block_meetinghouse_admin'));
    $PAGE->set_heading(get_string('report_heading', 'block_meetinghouse_admin'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(\local_meetinghouse_transcript\school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

$now = time();
switch ($range) {
    case 'today':
        $from = usergetmidnight($now);
        break;
    case 'month':
        $from = $now - (30 * DAYSECS);
        break;
    case 'week':
    default:
        $from = $now - (7 * DAYSECS);
        $range = 'week';
        break;
}
$to = $now;

$pageurl = new moodle_url('/blocks/meetinghouse_admin/report.php', ['view' => $view]);

if ($export === 'csv' && $view === 'browse') {
    require_once($CFG->libdir . '/csvlib.class.php');
    $filters = ['from' => $from, 'to' => $to, 'userid' => $userid,
                'courseid' => $courseid, 'eventname' => $eventname];
    $rows = engine::browse_all($filters);
    $csv = new csv_export_writer();
    $csv->set_filename('programmanager_events_' . date('Ymd_His'));
    $csv->add_data([
        get_string('time'),
        get_string('user'),
        get_string('course'),
        get_string('report_event', 'block_meetinghouse_admin'),
        get_string('report_action', 'block_meetinghouse_admin'),
        get_string('report_crud_short', 'block_meetinghouse_admin'),
    ]);
    foreach ($rows as $r) {
        $csv->add_data([
            userdate($r->timecreated),
            $r->username,
            $r->coursename,
            $r->friendlyname,
            $r->action,
            $r->crud,
        ]);
    }
    $csv->download_file();
    exit;
}

$PAGE->set_context($syscontext);
$PAGE->set_url($pageurl);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('pluginname', 'block_meetinghouse_admin') . ': '
    . get_string('report_heading', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('report_heading', 'block_meetinghouse_admin'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('report_heading', 'block_meetinghouse_admin'));
echo renderer::tabs($view);

if ($view === 'engagement') {
    echo renderer::range_form($view, $range);
    echo renderer::engagement(
        engine::engagement_by_cohort($from, $to),
        engine::engagement_by_class($from, $to)
    );
} else if ($view === 'browse') {
    $filters = ['from' => $from, 'to' => $to, 'userid' => $userid,
                'courseid' => $courseid, 'eventname' => $eventname];
    [$rows, $total] = engine::browse($filters, $pagenum, 50);
    echo renderer::browse_filters($courseid, $eventname, $from, $to);
    echo renderer::browse_table(
        $rows,
        $total,
        $pagenum,
        50,
        ['courseid' => $courseid, 'eventname' => $eventname]
    );
} else {
    echo renderer::range_form('overview', $range);
    echo renderer::overview(engine::overview($from, $to));
}

echo $OUTPUT->footer();
