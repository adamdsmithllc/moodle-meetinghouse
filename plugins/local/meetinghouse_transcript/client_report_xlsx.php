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
 * Client report download.
 *
 * POSTs from client_report.php hit here;
 * the dataset is collected and streamed as a multi-sheet Excel workbook
 * (dashboard + one sheet per class), or as a PDF (dashboard + one page per class).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
$PAGE->set_context($context);
require_capability('local/meetinghouse_transcript:viewclientreport', $context);
require_sesskey();

$clientid   = required_param('clientid', PARAM_INT);
$cohortids  = optional_param_array('cohortids', [], PARAM_INT);
$reporttype = optional_param('reporttype', 'formative', PARAM_ALPHA);
$extexams   = optional_param('extexams', false, PARAM_BOOL);
$pdf        = optional_param('fileformat', 'xlsx', PARAM_ALPHA) === 'pdf';

if (!in_array($reporttype, ['formative', 'summative'], true)) {
    $reporttype = 'formative';
}

// Cohorts outside the viewer's school are dropped before collection, so
// a crafted id adds nothing to the workbook. The client itself reaches a
// school through its branch and through its programs' cohorts; a scoped
// viewer may only report on a client under their own or a shared branch
// with a program on one of their cohorts.
$cohortids = array_values(array_filter(
    array_map('intval', $cohortids),
    fn($id) => school_scope::can_see_cohort($id)
));
if ($cohortids && school_scope::is_scoped()) {
    if (!school_scope::can_see_client($clientid)) {
        throw new moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_report_client', 'local_meetinghouse_transcript')
        );
    }
    [$schoolsql, $schoolparams] = school_scope::cohort_in_sql('cohortid', 'crx');
    if (
        !$DB->record_exists_select(
            'local_meetinghouse_hub_programs',
            "clientid = :cid AND {$schoolsql}",
            ['cid' => $clientid] + $schoolparams
        )
    ) {
        throw new moodle_exception(
            'nopermissions',
            'error',
            '',
            get_string('nopermission_report_client', 'local_meetinghouse_transcript')
        );
    }
}

if (empty($cohortids)) {
    redirect(
        new moodle_url('/local/meetinghouse_transcript/client_report.php'),
        get_string('cr_no_cohorts_selected', 'local_meetinghouse_transcript'),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

$data = \local_meetinghouse_transcript\client_report_data::collect($clientid, $cohortids);
$report = $pdf
    ? new \local_meetinghouse_transcript\output\client_report_pdf($data, $reporttype, (bool) $extexams)
    : new \local_meetinghouse_transcript\output\client_report_xlsx($data, $reporttype, (bool) $extexams);
$report->generate_and_stream();
