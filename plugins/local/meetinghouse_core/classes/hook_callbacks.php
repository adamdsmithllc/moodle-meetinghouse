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
 * Core hook callbacks for local_meetinghouse_core, registered in db/hooks.php.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * Core hook callbacks, registered in db/hooks.php.
 */
class hook_callbacks {
    /**
     * Point a site admin at the setup wizard until it has been completed.
     *
     * Runs from the core\hook\after_config hook on Moodle 4.5 and later, and
     * from local_meetinghouse_core_after_config() in lib.php on 4.4, where
     * that hook does not exist yet.
     *
     * @param object|null $hook core\hook\after_config, or null from the 4.4 callback.
     */
    public static function after_config(?object $hook = null): void {
        global $CFG, $USER, $SCRIPT;

        if (CLI_SCRIPT || AJAX_SCRIPT || empty($USER->id) || isguestuser()) {
            return;
        }

        // From 4.5 core loads db/hooks.php for every plugin on disk, installed
        // or not, and does not catch what a callback throws. Before this
        // plugin is installed, or after it is uninstalled and before its code
        // is removed, local_meetinghouse_core_institution does not exist.
        if (!get_config('local_meetinghouse_core', 'version')) {
            return;
        }

        // Only redirect on main pages, not on the wizard itself or during install/upgrade.
        if (during_initial_install() || isset($CFG->upgraderunning)) {
            return;
        }

        $currentscript = $SCRIPT ?? '';
        if (strpos($currentscript, '/local/meetinghouse_core/wizard/') !== false) {
            return;
        }
        if (strpos($currentscript, '/admin/') !== false) {
            return;
        }
        if (strpos($currentscript, '/login/') !== false) {
            return;
        }

        if (is_siteadmin() && !institution::setup_completed()) {
            // Gentle nudge via admin notification rather than hard redirect.
            // Hard redirect can be enabled via a setting if desired.
            $enforce = get_config('local_meetinghouse_core', 'enforce_wizard_redirect');
            if ($enforce) {
                redirect(new \moodle_url('/local/meetinghouse_core/wizard/index.php'));
            }
        }
    }
}
