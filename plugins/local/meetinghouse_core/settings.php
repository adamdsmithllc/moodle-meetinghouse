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
 * Admin settings tree for local_meetinghouse_core.
 *
 * Registers a top-level "NELT Meetinghouse" category in Site Administration,
 * with the setup wizard and core configuration pages underneath.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    // Top-level category.
    $ADMIN->add('root', new admin_category(
        'meetinghouse',
        get_string('meetinghouse', 'local_meetinghouse_core')
    ));

    // Setup wizard (external link).
    $ADMIN->add('meetinghouse', new admin_externalpage(
        'meetinghouse_setupwizard',
        get_string('setupwizard', 'local_meetinghouse_core'),
        new moodle_url('/local/meetinghouse_core/wizard/index.php'),
        'local/meetinghouse_core:manageinstitution'
    ));

    // Division management.
    $ADMIN->add('meetinghouse', new admin_externalpage(
        'meetinghouse_divisions',
        get_string('managedivisions', 'local_meetinghouse_core'),
        new moodle_url('/local/meetinghouse_core/divisions.php'),
        'local/meetinghouse_core:managedivisions'
    ));

    // Client management.
    $ADMIN->add('meetinghouse', new admin_externalpage(
        'meetinghouse_clients',
        get_string('manageclients', 'local_meetinghouse_core'),
        new moodle_url('/local/meetinghouse_core/clients.php'),
        'local/meetinghouse_core:manageclients'
    ));

    // Learner type management.
    $ADMIN->add('meetinghouse', new admin_externalpage(
        'meetinghouse_learnertypes',
        get_string('managelearnertypes', 'local_meetinghouse_core'),
        new moodle_url('/local/meetinghouse_core/learnertypes.php'),
        'local/meetinghouse_core:managelearnertypes'
    ));

    // General settings (hardcoded toggles that are reasonable for admins to tweak
    // without re-running the wizard).
    $settings = new admin_settingpage(
        'meetinghouse_settings',
        get_string('generalsettings', 'local_meetinghouse_core')
    );

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_core/enforce_wizard_redirect',
        get_string('enforcewizardredirect', 'local_meetinghouse_core'),
        get_string('enforcewizardredirect_desc', 'local_meetinghouse_core'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_core/staffcohortname',
        get_string('staffcohortname', 'local_meetinghouse_core'),
        get_string('staffcohortname_desc', 'local_meetinghouse_core'),
        \local_meetinghouse_core\staff_cohort::DEFAULT_NAME,
        PARAM_TEXT
    ));

    // Stored as a comma list of PHP weekday numbers; nothing ticked means the site calendar decides.
    $weekdays = [];
    foreach (
        [0 => 'sunday', 1 => 'monday', 2 => 'tuesday', 3 => 'wednesday',
            4 => 'thursday', 5 => 'friday', 6 => 'saturday'] as $num => $day
    ) {
        $weekdays[$num] = get_string($day, 'calendar');
    }
    $settings->add(new admin_setting_configmulticheckbox(
        'local_meetinghouse_core/teachingweek',
        get_string('teachingweek', 'local_meetinghouse_core'),
        get_string('teachingweek_desc', 'local_meetinghouse_core'),
        [],
        $weekdays
    ));

    $ADMIN->add('meetinghouse', $settings);
}
