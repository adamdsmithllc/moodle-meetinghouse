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
 * Former cohort dashboards.
 *
 * Lists cohorts that have been closed out (cohort.visible = 0), each
 * linking to its dashboard, so the main Cohort Dashboards column can
 * show current cohorts only.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();
require_capability('moodle/site:config', context_system::instance());

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/former_cohorts.php');
$PAGE->set_title(get_string('fc_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('fc_title', 'block_meetinghouse_admin'));
$PAGE->set_pagelayout('admin');

$cohorts = $DB->get_records(
    'cohort',
    ['visible' => 0],
    'name ASC',
    'id, name, idnumber'
);

// Bulk member counts, one query, no per-cohort loop.
$counts = [];
if ($cohorts) {
    $rows = $DB->get_records_sql(
        "SELECT cohortid, COUNT(*) AS n
           FROM {cohort_members}
       GROUP BY cohortid"
    );
    foreach ($rows as $r) {
        $counts[(int) $r->cohortid] = (int) $r->n;
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('fc_title', 'block_meetinghouse_admin'));

echo '<p><a href="' . (new moodle_url('/my/'))->out()
    . '">&larr; ' . get_string('fc_back', 'block_meetinghouse_admin') . '</a></p>';
echo '<p class="text-muted">' . get_string('fc_intro', 'block_meetinghouse_admin') . '</p>';

if (!$cohorts) {
    echo $OUTPUT->notification(get_string('fc_none', 'block_meetinghouse_admin'), 'info');
    echo $OUTPUT->footer();
    exit;
}

echo '<input type="text" id="fc-filter" class="form-control form-control-sm mb-3" '
    . 'style="max-width:280px" placeholder="' . s(get_string('fc_filter_placeholder', 'block_meetinghouse_admin'))
    . '" aria-label="' . s(get_string('fc_filter_placeholder', 'block_meetinghouse_admin')) . '">';

$table = new html_table();
$table->id = 'former-cohorts-table';
$table->head = [
    get_string('cohort', 'cohort'),
    get_string('cohort_suspend_col_idnumber', 'block_meetinghouse_admin'),
    get_string('fc_members', 'block_meetinghouse_admin'),
    get_string('fc_dashboard', 'block_meetinghouse_admin'),
];
$table->attributes['class'] = 'generaltable';
foreach ($cohorts as $c) {
    $dash = new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $c->id]);
    $table->data[] = [
        format_string($c->name, true, ['context' => context_system::instance()]),
        s($c->idnumber ?? ''),
        $counts[(int) $c->id] ?? 0,
        html_writer::link($dash, get_string('fc_open_dashboard', 'block_meetinghouse_admin')),
    ];
}
echo html_writer::table($table);

$PAGE->requires->js_call_amd(
    'block_meetinghouse_admin/row_filter',
    'init',
    ['fc-filter', '#former-cohorts-table tbody tr', '']
);

echo $OUTPUT->footer();
