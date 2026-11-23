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
 * Admin settings for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Core builds $settings as 'modsettingmhattendance' and adds it to the tree
// itself. Creating a second page here registered a duplicate admin node.
if ($hassiteconfig && !empty($settings)) {
    // Edit window: teachers can still edit a finalized session until this
    // many hours have elapsed from the time they first submitted it.
    $settings->add(new admin_setting_configtext(
        'mod_mhattendance/edit_window_hours',
        get_string('edit_window_hours', 'mhattendance'),
        get_string('edit_window_hours_desc', 'mhattendance'),
        24,
        PARAM_INT
    ));

    $settings->add(new admin_setting_heading(
        'mod_mhattendance/thresholds_heading',
        get_string('thresholds_heading', 'mhattendance'),
        get_string('thresholds_heading_desc', 'mhattendance')
    ));

    $settings->add(new admin_setting_configtext(
        'mod_mhattendance/absence_limit',
        get_string('absence_limit', 'mhattendance'),
        get_string('absence_limit_desc', 'mhattendance'),
        10,
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_configtext(
        'mod_mhattendance/attendance_warning',
        get_string('attendance_warning', 'mhattendance'),
        get_string('attendance_warning_desc', 'mhattendance'),
        80,
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_configtext(
        'mod_mhattendance/behavior_warning',
        get_string('behavior_warning', 'mhattendance'),
        get_string('behavior_warning_desc', 'mhattendance'),
        90,
        PARAM_FLOAT
    ));

    $settings->add(new admin_setting_heading(
        'mod_mhattendance/beh_heading',
        get_string('behavior_types', 'mhattendance'),
        get_string('behavior_types_desc', 'mhattendance')
    ));

    // Link to behavior types management page.
    $settings->add(new admin_setting_description(
        'mod_mhattendance/beh_link',
        '',
        html_writer::link(
            new moodle_url('/mod/mhattendance/behaviortypes.php'),
            get_string('manage_behavior_types', 'mhattendance'),
            ['class' => 'btn btn-outline-primary']
        )
    ));
}
