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
 * Library functions for local_meetinghouse_core.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Extend the global navigation with NELT Meetinghouse entries.
 *
 * @param global_navigation $navigation
 */
function local_meetinghouse_core_extend_navigation(global_navigation $navigation): void {
    // Intentionally lean: navigation is primarily handled by the block plugins.
    // Core only surfaces a setup wizard nudge for admins if setup is incomplete.
    if (!has_capability('local/meetinghouse_core:manageinstitution', context_system::instance())) {
        return;
    }

    if (!\local_meetinghouse_core\institution::setup_completed()) {
        $url = new moodle_url('/local/meetinghouse_core/wizard/index.php');
        $navigation->add(
            get_string('setupwizard', 'local_meetinghouse_core'),
            $url,
            navigation_node::TYPE_SYSTEM,
            null,
            'meetinghousewizard',
            new pix_icon('i/settings', '')
        );
    }
}

/**
 * Extend the admin tree with the NELT Meetinghouse settings category.
 *
 * This is called by Moodle when building Site Admin. The actual category
 * and pages are defined in settings.php; this hook is a placeholder for
 * future dynamic behavior (e.g., conditionally showing pages based on
 * installed sister plugins).
 *
 * @param admin_root $adminroot
 */
function local_meetinghouse_core_admin_tree_extend(admin_root $adminroot): void {
    // Placeholder. Real menu construction is in settings.php.
}

/**
 * Legacy after_config callback: redirect admins to the setup wizard if it
 * hasn't been completed yet.
 *
 * Kept because core\hook\after_config, which replaces this callback, only
 * exists from Moodle 4.5 and the suite supports 4.4. On 4.5 and later core
 * skips this function, since db/hooks.php registers the hook callback, so
 * the logic runs once either way.
 *
 * @return void
 */
function local_meetinghouse_core_after_config(): void {
    \local_meetinghouse_core\hook_callbacks::after_config();
}
