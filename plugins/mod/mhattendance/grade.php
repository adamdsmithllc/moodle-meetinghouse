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
 * Redirects a gradebook link to the mod_mhattendance activity.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

// Redirects from gradebook to the activity view page.
require_once(__DIR__ . '/../../config.php');

// The gradebook sends the course module id, not the instance id.
$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mhattendance', $id, 0, false, MUST_EXIST);
require_login($cm->course, false, $cm);

redirect(new moodle_url('/mod/mhattendance/view.php', ['id' => $cm->id]));
