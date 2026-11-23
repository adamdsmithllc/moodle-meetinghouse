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
 * Admin settings for local_meetinghouse_mobile: the meeting server online classes run on.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_meetinghouse_mobile',
        get_string('pluginname', 'local_meetinghouse_mobile')
    );

    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_heading(
            'local_meetinghouse_mobile/meetingheading',
            get_string('meetingheading', 'local_meetinghouse_mobile'),
            get_string('meetingheading_desc', 'local_meetinghouse_mobile')
        ));
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_mobile/meetingbaseurl',
            get_string('meetingbaseurl', 'local_meetinghouse_mobile'),
            get_string('meetingbaseurl_desc', 'local_meetinghouse_mobile'),
            '',
            PARAM_URL
        ));
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_mobile/meetingappid',
            get_string('meetingappid', 'local_meetinghouse_mobile'),
            get_string('meetingappid_desc', 'local_meetinghouse_mobile'),
            '',
            PARAM_ALPHANUMEXT
        ));
        $settings->add(new admin_setting_configpasswordunmask(
            'local_meetinghouse_mobile/meetingsecret',
            get_string('meetingsecret', 'local_meetinghouse_mobile'),
            get_string('meetingsecret_desc', 'local_meetinghouse_mobile'),
            ''
        ));
    }

    $ADMIN->add('localplugins', $settings);
}
