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
 * Admin settings and management links for local_meetinghouse_register.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_meetinghouse_register',
        get_string('pluginname', 'local_meetinghouse_register')
    );
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/enabled',
        get_string('setting_enabled', 'local_meetinghouse_register'),
        get_string('setting_enabled_desc', 'local_meetinghouse_register'),
        0
    ));

    // Off unless chosen: a site that closed self-registration meant it for these links too.
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/linksonly',
        get_string('setting_linksonly', 'local_meetinghouse_register'),
        get_string('setting_linksonly_desc', 'local_meetinghouse_register'),
        0
    ));

    $settings->add(new \local_meetinghouse_register\admin\setting_courseselect(
        'local_meetinghouse_register/defaultcourseid',
        get_string('setting_defaultcourse', 'local_meetinghouse_register'),
        get_string('setting_defaultcourse_desc', 'local_meetinghouse_register')
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_register/minage',
        get_string('setting_minage', 'local_meetinghouse_register'),
        get_string('setting_minage_desc', 'local_meetinghouse_register'),
        16,
        PARAM_INT
    ));

    // On for a new install, so an anonymous visitor gets no usable account
    // before the email address is proven; a site that already stored its
    // choice keeps it.
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/requireconfirmation',
        get_string('setting_requireconfirmation', 'local_meetinghouse_register'),
        get_string('setting_confirmbyemail_desc', 'local_meetinghouse_register'),
        1
    ));

    $settings->add(new admin_setting_configcolourpicker(
        'local_meetinghouse_register/mailcolor',
        get_string('setting_mailcolor', 'local_meetinghouse_register'),
        get_string('setting_mailcolor_desc', 'local_meetinghouse_register'),
        '#0f6cbf'
    ));

    // Off unless chosen: many logos are drawn for a white page and disappear on the colored band.
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/maillogo',
        get_string('setting_maillogo', 'local_meetinghouse_register'),
        get_string('setting_maillogo_desc', 'local_meetinghouse_register'),
        0
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/askexams',
        get_string('setting_askexams', 'local_meetinghouse_register'),
        get_string('setting_askexams_desc', 'local_meetinghouse_register'),
        1
    ));

    // Off for a new install: a public page should not hand out a site-wide
    // role. The upgrade turns it on where the plugin already ran, so those
    // sites keep registering people as before.
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_register/assignsystemrole',
        get_string('setting_assignsystemrole', 'local_meetinghouse_register'),
        get_string('setting_assignsystemrole_desc', 'local_meetinghouse_register'),
        0
    ));

    // Convenience links.
    $picker = (new moodle_url('/local/meetinghouse_register/index.php'))->out(false);
    $manage = (new moodle_url('/local/meetinghouse_register/manage_links.php'))->out(false);
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_register/links',
        get_string('setting_links', 'local_meetinghouse_register'),
        get_string('setting_links_desc', 'local_meetinghouse_register', (object) [
            'picker' => $picker, 'manage' => $manage,
        ])
    ));
}
