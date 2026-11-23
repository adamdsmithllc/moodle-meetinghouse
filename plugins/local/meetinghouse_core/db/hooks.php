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
 * Hook callbacks for local_meetinghouse_core.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// The core\hook\after_config hook exists from Moodle 4.5. On 4.4 this entry names a
// hook that is never dispatched and lib.php's after_config callback runs
// instead; on 4.5 and later core skips that callback because this one is
// registered.
$callbacks = [
    [
        'hook' => 'core\\hook\\after_config',
        'callback' => [\local_meetinghouse_core\hook_callbacks::class, 'after_config'],
    ],
];
