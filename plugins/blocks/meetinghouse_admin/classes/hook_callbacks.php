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
 * Core hook callbacks for block_meetinghouse_admin, registered in db/hooks.php.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_meetinghouse_admin;

/**
 * Core hook callbacks, registered in db/hooks.php.
 *
 * core\hook\output\before_http_headers exists from Moodle 4.4, the oldest
 * release the suite supports, so the legacy lib.php callback it replaces
 * is gone rather than kept alongside it.
 */
class hook_callbacks {
    /**
     * Seed the login-capture device cookie before the page headers go out.
     *
     * @param \core\hook\output\before_http_headers $hook
     */
    public static function before_http_headers(\core\hook\output\before_http_headers $hook): void {
        if (get_config('block_meetinghouse_admin', 'enablelogincapture')) {
            observer::ensure_device_cookie();
        }
    }
}
