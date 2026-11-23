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
 * Serve the intake template CSV for download.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();
access::require_can(access::INTAKE);

$component = 'block_meetinghouse_admin';

// The sheet carries no school data, but a viewer in no school gets the
// notice in its place, as on every page of the feature.
$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/intake_template.php');
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('intake_title', $component));
$PAGE->set_heading(get_string('intake_title', $component));
school::stop_if_no_school();

// The profile fields the admin chose as extra intake columns.
$intakefields = [];
$chosen = array_filter(explode(',', (string) get_config($component, 'intakefields')));
if ($chosen) {
    $intakefields = $DB->get_records_list('user_info_field', 'shortname', $chosen, 'sortorder ASC', 'id, shortname, name');
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="intake_template.csv"');
header('Cache-Control: no-cache, no-store, must-revalidate');

$fp = fopen('php://output', 'w');

// UTF-8 BOM so Excel opens it correctly without encoding issues.
fputs($fp, "\xEF\xBB\xBF");

$headers = [
    get_string('intake_col_firstname', $component),
    get_string('intake_col_lastname', $component),
    get_string('intake_col_email', $component),
    get_string('intake_col_phone', $component),
];
foreach ($intakefields as $field) {
    $headers[] = format_string($field->name, true, ['context' => context_system::instance()]);
}
fputcsv($fp, $headers, ',', '"', '\\');

// Two example rows, on the reserved example.com domain and 555 numbers.
$blank = array_fill(0, count($intakefields), '');
fputcsv($fp, array_merge(['Alex', 'Rivera', 'alex.rivera@example.com', '0555 0100'], $blank), ',', '"', '\\');
fputcsv($fp, array_merge(['Sam', 'Chen', 'sam.chen@example.com', '0555 0101'], $blank), ',', '"', '\\');

fclose($fp);
exit;
