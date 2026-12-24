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
 * Admin settings for local_meetinghouse_hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $ADMIN->add('localplugins', new admin_category(
        'mh_hub_cat',
        get_string('pluginname', 'local_meetinghouse_hub')
    ));

    $settings = new admin_settingpage(
        'local_meetinghouse_hub_settings',
        get_string('hubsettings', 'local_meetinghouse_hub')
    );
    if ($ADMIN->fulltree) {
        $roleoptions = [0 => get_string(
            'teachingrole_default',
            'local_meetinghouse_hub',
            \local_meetinghouse_hub\teaching_role::DEFAULT_SHORTNAME
        )];
        foreach (role_get_names(null, ROLENAME_ORIGINALANDSHORT) as $r) {
            if (!in_array($r->archetype, \local_meetinghouse_hub\teaching_role::ARCHETYPES, true)) {
                continue;
            }
            $roleoptions[$r->id] = $r->localname;
        }
        $settings->add(new admin_setting_configselect(
            'local_meetinghouse_hub/teachingroleid',
            get_string('teachingroleid', 'local_meetinghouse_hub'),
            get_string('teachingroleid_desc', 'local_meetinghouse_hub'),
            0,
            $roleoptions
        ));

        // The defaults are the hours the suite ran on before these were settings.
        // The teaching week is the core plugin's teachingweek setting.
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_hub/contracthours',
            get_string('contracthours', 'local_meetinghouse_hub'),
            get_string('contracthours_desc', 'local_meetinghouse_hub'),
            \local_meetinghouse_hub\hours::CONTRACT_HOURS,
            PARAM_FLOAT,
            5
        ));
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_hub/teachinghourminutes',
            get_string('teachinghourminutes', 'local_meetinghouse_hub'),
            get_string('teachinghourminutes_desc', 'local_meetinghouse_hub'),
            \local_meetinghouse_hub\hours::HOUR_MINUTES,
            PARAM_INT,
            5
        ));

        // Zero shows no target, which is what a site with no target row showed before.
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_hub/pdtargethours',
            get_string('pdtargethours', 'local_meetinghouse_hub'),
            get_string('pdtargethours_desc', 'local_meetinghouse_hub'),
            0,
            PARAM_FLOAT,
            5
        ));

        // Profile fields differ from site to site, so the class lists print only
        // the ones named here, under each field's own name.
        $fieldnames = $DB->get_fieldset_sql('SELECT shortname FROM {user_info_field} ORDER BY shortname');
        $available = $fieldnames ? implode(', ', $fieldnames) : get_string('none');
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_hub/clientlistfields',
            get_string('clientlistfields', 'local_meetinghouse_hub'),
            get_string('clientlistfields_desc', 'local_meetinghouse_hub', s($available)),
            '',
            PARAM_TEXT,
            60
        ));
        $settings->add(new admin_setting_configtext(
            'local_meetinghouse_hub/classlistfields',
            get_string('classlistfields', 'local_meetinghouse_hub'),
            get_string('classlistfields_desc', 'local_meetinghouse_hub', s($available)),
            '',
            PARAM_TEXT,
            60
        ));
    }
    $ADMIN->add('mh_hub_cat', $settings);

    // Shifts and timeslots management.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'local_meetinghouse_hub_shifts',
        get_string('manageshifts', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/shifts.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Campus and building management.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_locations',
        get_string('locations_title', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/locations.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Client and program management.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'local_meetinghouse_hub_programs',
        get_string('programs_title', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/programs.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Faculty roster.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'local_meetinghouse_hub_roster',
        get_string('roster_title', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/roster.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Schedule management.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'local_meetinghouse_hub_schedule',
        get_string('manageschedule', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/schedule.php'),
        'local/meetinghouse_hub:manageschedule'
    ));

    // Week board: every class's teacher on each teaching day, set from one screen.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_weekboard',
        get_string('weekboard', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/weekboard.php'),
        'local/meetinghouse_hub:manageschedule'
    ));

    // Class assignments (viewable by coordinators/clients).
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_class_assignments',
        get_string('classassignments', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/class_assignments.php'),
        'local/meetinghouse_hub:viewclasses'
    ));

    // Class management.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'local_meetinghouse_hub_classes',
        get_string('classmanagement', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/classes.php'),
        'local/meetinghouse_hub:manageschedule'
    ));

    // PD management / review.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_pd_review',
        get_string('pd', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/pd_review.php'),
        'local/meetinghouse_hub:reviewpd'
    ));

    // Leave review.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_leave_review',
        get_string('leavereview', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/leave_review.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Teacher absences: approved absences with a cover teacher per teaching day.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_absences',
        get_string('absences', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/absences.php'),
        'local/meetinghouse_hub:manage'
    ));

    // Hours report.
    $ADMIN->add('mh_hub_cat', new admin_externalpage(
        'mh_hub_hours_report',
        get_string('hoursreport', 'local_meetinghouse_hub'),
        new moodle_url('/local/meetinghouse_hub/hours_report.php'),
        'local/meetinghouse_hub:viewall'
    ));
}
