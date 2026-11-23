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
 * Weekly digest page for a coordinator's cohorts.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();
$syscontext = context_system::instance();

// Same gate as the other cohort reports. weekly_digest::build() still narrows
// a coordinator to the cohorts they are mapped to and keeps clients out.
if (
    !is_siteadmin()
        && !has_capability('local/meetinghouse_transcript:manage', $syscontext)
        && !has_capability('local/meetinghouse_transcript:viewall', $syscontext)
) {
    \local_meetinghouse_transcript\report_access::require_can('local/meetinghouse_transcript:viewcohortreports');
}

$PAGE->set_url('/local/meetinghouse_transcript/weekly_digest.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('weekly_digest', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('weekly_digest', 'local_meetinghouse_transcript'));

$payload = \local_meetinghouse_transcript\weekly_digest::build($USER->id);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('weekly_digest', 'local_meetinghouse_transcript'));

if ($payload === null) {
    echo $OUTPUT->notification(
        \local_meetinghouse_transcript\school_scope::is_empty()
            ? \local_meetinghouse_transcript\school_scope::empty_notice()
            : get_string('at_risk_no_cohorts_assigned', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::tag(
    'p',
    get_string(
        'wd_generated',
        'local_meetinghouse_transcript',
        userdate($payload->generated_at)
    ),
    ['class' => 'small text-muted']
);

echo \local_meetinghouse_transcript\weekly_digest::render_html($payload);

echo $OUTPUT->footer();
