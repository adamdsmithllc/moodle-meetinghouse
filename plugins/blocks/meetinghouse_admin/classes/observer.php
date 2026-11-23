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

namespace block_meetinghouse_admin;

/**
 * Login capture: the device cookie and the record of each login.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class observer {
    /**
     * Set a persistent random device cookie if the browser has none. The
     * value identifies a browser profile (in practice one lab machine),
     * letting us tell whether two accounts used the same machine without
     * any per-machine setup.
     */
    public static function ensure_device_cookie(): void {
        if (!get_config('block_meetinghouse_admin', 'enablelogincapture')) {
            return;
        }
        if (CLI_SCRIPT || (defined('AJAX_SCRIPT') && AJAX_SCRIPT)) {
            return;
        }
        if (headers_sent() || !empty($_COOKIE['MDL_PM_DEVICE'])) {
            return;
        }
        try {
            $id = bin2hex(random_bytes(16));
        } catch (\Throwable $e) {
            return;
        }
        setcookie('MDL_PM_DEVICE', $id, [
            'expires'  => time() + (2 * YEARSECS),
            'path'     => '/',
            'secure'   => is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE['MDL_PM_DEVICE'] = $id;
    }

    /**
     * Record the device and IP of a login when login capture is on.
     *
     * @param \core\event\user_loggedin $event
     * @return void
     */
    public static function user_loggedin(\core\event\user_loggedin $event): void {
        global $DB;

        if (!get_config('block_meetinghouse_admin', 'enablelogincapture')) {
            return;
        }

        // Fallback seeding in case the header hook did not run this request.
        self::ensure_device_cookie();

        if (!isset($_SERVER['REMOTE_ADDR'])) {
            return;
        }

        // What the client sent is kept as evidence, so it is stored as plain
        // text, cut to the column, and escaped wherever it is shown.
        $header = function (string $key): ?string {
            if (!isset($_SERVER[$key]) || $_SERVER[$key] === '') {
                return null;
            }
            $value = clean_param((string) $_SERVER[$key], PARAM_NOTAGS);
            return $value === '' ? null : \core_text::substr($value, 0, 255);
        };

        // A lab PC carries its seat stamp in a cookie, or on the login link.
        // The stamp is free text the lab chose ("Lab 2.14"), so its spaces
        // and punctuation stay: a stricter clean would merge different seats
        // and break the match with rows captured earlier.
        $seat = isset($_COOKIE['MDL_PM_SEAT']) ? clean_param((string) $_COOKIE['MDL_PM_SEAT'], PARAM_NOTAGS) : '';
        if ($seat === '') {
            $seat = optional_param('seat', '', PARAM_NOTAGS);
        }
        $seat = $seat === '' ? null : \core_text::substr($seat, 0, 100);

        $device = isset($_COOKIE['MDL_PM_DEVICE']) ? clean_param((string) $_COOKIE['MDL_PM_DEVICE'], PARAM_ALPHANUM) : '';
        $device = $device === '' ? null : \core_text::substr($device, 0, 64);

        $useragent = clean_param((string) \core_useragent::get_user_agent_string(), PARAM_NOTAGS);

        $record = (object) [
            'userid'      => (int) $event->userid,
            'remoteaddr'  => \core_text::substr(getremoteaddr(), 0, 45),
            'rawremote'   => \core_text::substr(clean_param((string) $_SERVER['REMOTE_ADDR'], PARAM_NOTAGS), 0, 45),
            'xff'         => $header('HTTP_X_FORWARDED_FOR'),
            'useragent'   => $useragent === '' ? null : $useragent,
            'seat'        => $seat,
            'device'      => $device,
            'timecreated' => time(),
        ];

        try {
            $DB->insert_record('block_meetinghouse_admin_login_env', $record);
        } catch (\Throwable $e) {
            // Never let audit logging block a login.
            debugging(
                'block_meetinghouse_admin_login_env insert failed: ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }
}
