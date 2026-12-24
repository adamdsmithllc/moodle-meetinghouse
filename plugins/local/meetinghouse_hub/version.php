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
 * Plugin version and other metadata for local_meetinghouse_hub.
 *
 * Faculty management plugin. Teacher roster, shift and timeslot config,
 * class creation and assignment, teacher scheduling, professional
 * development tracking, leave management, location management (campuses,
 * buildings, rooms), hours and deficit tracking, coverage requests.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_meetinghouse_hub';
$plugin->version   = 2026120900;
$plugin->release   = '1.1.0';
$plugin->requires  = 2026100500; // Moodle 5.3.
$plugin->supported = [503, 503];
$plugin->maturity  = MATURITY_STABLE;

$plugin->dependencies = [
    'local_meetinghouse_core' => 2026120900,
];
