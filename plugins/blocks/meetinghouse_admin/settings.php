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
 * Admin settings for block_meetinghouse_admin.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($ADMIN->fulltree) {
    $settings->add(new admin_setting_configcheckbox(
        'block_meetinghouse_admin/enablelogincapture',
        get_string('setting_enablelogincapture', 'block_meetinghouse_admin'),
        get_string('setting_enablelogincapture_desc', 'block_meetinghouse_admin'),
        0
    ));

    // Intake reads its extra columns into profile fields the site already
    // has, so each school decides what it collects beyond name, email and phone.
    $intakechoices = $DB->get_records_menu('user_info_field', ['datatype' => 'text'], 'sortorder ASC', 'shortname, name');
    if ($intakechoices) {
        $settings->add(new admin_setting_configmultiselect(
            'block_meetinghouse_admin/intakefields',
            get_string('setting_intakefields', 'block_meetinghouse_admin'),
            get_string('setting_intakefields_desc', 'block_meetinghouse_admin'),
            [],
            array_map(
                fn($name) => format_string($name, true, ['context' => context_system::instance()]),
                $intakechoices
            )
        ));
    } else {
        $settings->add(new admin_setting_description(
            'block_meetinghouse_admin/intakefields_none',
            get_string('setting_intakefields', 'block_meetinghouse_admin'),
            get_string('setting_intakefields_none', 'block_meetinghouse_admin')
        ));
    }

    $settings->add(new admin_setting_configtext(
        'block_meetinghouse_admin/placementquizname',
        get_string('setting_placementquizname', 'block_meetinghouse_admin'),
        get_string('setting_placementquizname_desc', 'block_meetinghouse_admin'),
        '',
        PARAM_TEXT
    ));
}
