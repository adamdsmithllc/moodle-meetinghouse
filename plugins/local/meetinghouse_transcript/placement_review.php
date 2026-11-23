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
 * Old placement review address; redirects to the admin block's placement page.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

// Redirect to unified placement page in block_meetinghouse_admin.
require_once(__DIR__ . '/../../config.php'); // phpcs:ignore moodle.Files.RequireLogin.Missing -- redirect; targets require login
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$params = [];
if ($cohortid) {
    $params['cohortid'] = $cohortid;
}
// The admin block is not a dependency; without it the plugin's own results page answers.
if (\core_component::get_component_directory('block_meetinghouse_admin') === null) {
    redirect(new moodle_url('/local/meetinghouse_transcript/placement_results.php', $params));
}
redirect(new moodle_url('/blocks/meetinghouse_admin/placement.php', $params));
