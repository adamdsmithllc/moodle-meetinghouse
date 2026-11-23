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
 * Redirects a gradebook link to the mod_mhcat activity.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

// The gradebook sends the course module id, not the instance id.
$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
require_login($cm->course, false, $cm);

// Staff go to the results report; a student goes to their own page.
if (has_capability('mod/mhcat:viewallresults', context_module::instance($cm->id))) {
    redirect(new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id]));
}
redirect(new moodle_url('/mod/mhcat/view.php', ['id' => $cm->id]));
