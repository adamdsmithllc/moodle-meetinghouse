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
 * AJAX endpoint that lists a client's portfolios for the program pages.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');
require_login();
// Portfolio names are client data; the only caller is a management page.
require_capability('local/meetinghouse_hub:manage', context_system::instance());

$action = required_param('action', PARAM_ALPHA);

header('Content-Type: application/json');

if ($action === 'getportfolios') {
    $clientid = required_param('clientid', PARAM_INT);
    // A client of another school answers like one with no portfolios.
    $scope = \local_meetinghouse_hub\school_scope::for_user();
    $portfolios = $scope->can_see_client($clientid)
        ? $DB->get_records('local_meetinghouse_hub_portfolios', ['clientid' => $clientid], 'sortorder ASC') : [];
    $result = [];
    foreach ($portfolios as $p) {
        $label = $p->name;
        if ($p->shortname) {
            $label .= ' (' . $p->shortname . ')';
        }
        $result[] = ['id' => $p->id, 'name' => $label];
    }
    echo json_encode($result);
    die();
}

echo json_encode(['error' => get_string('ajax_unknownaction', 'local_meetinghouse_hub')]);
