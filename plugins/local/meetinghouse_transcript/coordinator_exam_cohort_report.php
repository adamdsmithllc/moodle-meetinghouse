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
 * Coordinator-tier cohort exam review report.
 *
 * Index view (no params): lists every cohort the logged-in user is
 * entitled to see (admins see all cohorts that have at least one
 * flagged-exam attempt; coordinators see only the cohorts they're
 * assigned to via local_meetinghouse_transcript_cohort_coords).
 *
 * Per-cohort view (?cohortid=N): renders the cohort triage report -
 * one row per class within the cohort, with drill-down links to the
 * teacher-tier class report, plus a cross-class weak-pattern table.
 *
 * Permission model:
 *   - Site admins and viewexamreview_admin holders see all cohorts.
 *   - Anyone else needs viewexamreview_coordinator, and then sees only
 *     the cohorts they're assigned to via
 *     local_meetinghouse_transcript_cohort_coords.
 *
 * No item-level data, psychometric stats, or test-quality critique
 * appears at this tier - those are admin-only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\report_renderer;
use local_meetinghouse_transcript\school_scope;

require_login();

$cohortid = optional_param('cohortid', 0, PARAM_INT);

$baseurl = new moodle_url('/local/meetinghouse_transcript/coordinator_exam_cohort_report.php');
$PAGE->set_url($baseurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('examrev_coordinator_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_coordinator_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

$isadmin = is_siteadmin() || has_capability(
    'local/meetinghouse_transcript:viewexamreview_admin',
    context_system::instance()
);
// A coordinator needs the coordinator-tier capability as well as a mapping
// row, so a mapping left behind after a role was taken away opens nothing.
if (!$isadmin) {
    \local_meetinghouse_transcript\report_access::require_can('local/meetinghouse_transcript:viewexamreview_coordinator');
}

echo $OUTPUT->header();

if ($cohortid > 0) {
    $cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);

    // School first: a cohort outside the viewer's school is off limits to
    // admins and coordinators alike, whatever mapping rows say.
    if (!school_scope::can_see_cohort($cohortid)) {
        throw new \moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_view_cohort', 'local_meetinghouse_transcript')
        );
    }

    // Ownership check: admins pass; otherwise the user must be in
    // local_meetinghouse_transcript_cohort_coords for this cohort.
    if (!$isadmin) {
        $assigned = $DB->record_exists(
            'local_meetinghouse_transcript_cohort_coords',
            ['userid' => $USER->id, 'cohortid' => $cohortid]
        );
        if (!$assigned) {
            throw new \moodle_exception(
                'nopermissions',
                'error',
                '',
                get_string('nopermission_view_cohort', 'local_meetinghouse_transcript')
            );
        }
    }

    echo $OUTPUT->heading(format_string($cohort->name), 3);

    $payload = report_renderer::coordinator_cohort_payload($cohortid);
    if (empty($payload['ready'])) {
        echo $OUTPUT->notification(
            get_string('examrev_c_notready', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
    } else {
        echo $OUTPUT->render_from_template(
            'local_meetinghouse_transcript/examreview/coordinator_cohort',
            $payload
        );
    }

    echo '<div class="mt-4"><a href="' . $baseurl->out(false) . '">'
        . get_string('examrev_c_back', 'local_meetinghouse_transcript') . '</a></div>';
} else {
    // Index view: list every cohort the user can access that has
    // at least one flagged-exam attempt, most-recently-active first.
    [$scopesql, $scopeparams] = school_scope::cohort_in_sql('c.id');
    if ($isadmin) {
        $cohorts = $DB->get_records_sql("
            SELECT c.id, c.name, MAX(a.timecomputed) AS lastactivity
              FROM {cohort} c
              JOIN {cohort_members} cm ON cm.cohortid = c.id
              JOIN {local_meetinghouse_transcript_examrev_attempt} a ON a.userid = cm.userid
             " . ($scopesql ? "WHERE {$scopesql}" : '') . "
          GROUP BY c.id, c.name
          ORDER BY MAX(a.timecomputed) DESC, c.name ASC", $scopeparams);
    } else {
        $cohorts = $DB->get_records_sql("
            SELECT c.id, c.name, MAX(a.timecomputed) AS lastactivity
              FROM {cohort} c
              JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
              JOIN {cohort_members} cm ON cm.cohortid = c.id
              JOIN {local_meetinghouse_transcript_examrev_attempt} a ON a.userid = cm.userid
             WHERE cc.userid = :uid" . ($scopesql ? " AND {$scopesql}" : '') . "
          GROUP BY c.id, c.name
          ORDER BY MAX(a.timecomputed) DESC, c.name ASC", ['uid' => $USER->id] + $scopeparams);
    }

    if (school_scope::is_empty()) {
        echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    } else if (empty($cohorts)) {
        echo '<p class="text-muted">'
            . get_string('examrev_c_none', 'local_meetinghouse_transcript') . '</p>';
    } else {
        echo '<p class="text-muted">'
            . get_string('examrev_c_index_intro', 'local_meetinghouse_transcript')
            . '</p>';
        echo '<ul class="list-unstyled">';
        foreach ($cohorts as $c) {
            $url = new moodle_url($baseurl, ['cohortid' => $c->id]);
            echo '<li class="mb-2"><a href="' . $url->out(false) . '">'
                . s($c->name) . '</a></li>';
        }
        echo '</ul>';
    }
}

echo $OUTPUT->footer();
