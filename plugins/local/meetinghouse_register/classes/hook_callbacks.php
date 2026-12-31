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

namespace local_meetinghouse_register;

use local_meetinghouse_register\local\registrar;

/**
 * Hook callbacks of local_meetinghouse_register.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class hook_callbacks {
    /**
     * Take a registrant who opens core's confirmation link to this plugin's page.
     *
     * Core mails its own link again from the login page and from the page for a lost
     * password, and login/confirm.php refuses it while self-registration is off.
     *
     * @param \core\hook\after_config $hook
     * @return void
     */
    public static function after_config(\core\hook\after_config $hook): void {
        global $CFG, $DB, $SCRIPT;

        if ($SCRIPT !== '/login/confirm.php' || during_initial_install() || !empty($CFG->upgraderunning)) {
            return;
        }
        [$secret, $username] = explode('/', optional_param('data', '', PARAM_RAW), 2) + ['', ''];
        $userid = $DB->get_field('user', 'id', [
            'username' => $username,
            'mnethostid' => $CFG->mnet_localhost_id,
            'auth' => 'manual',
        ]);
        if ($userid && registrar::user_by_secret((int) $userid, $secret)) {
            redirect(new \moodle_url('/local/meetinghouse_register/confirm.php', ['u' => $userid, 's' => $secret]));
        }
    }
}
