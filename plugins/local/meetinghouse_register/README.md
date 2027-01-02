# Meetinghouse public registration (local_meetinghouse_register)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

Public registration lets the office create a registration link for an intake, a client or a partner. A person who follows the link fills in a short form, and their account is created in the right cohort.

The plugin obeys the site's own self-registration setting: when self-registration is off on the site, the links are closed, unless you open them alone in the plugin's settings. New accounts confirm their email address first, which is a setting too.

## Privacy

The plugin stores the registration links, each with the staff member who created it, and a log of completed registrations. Its privacy provider declares, exports and deletes them. It contacts no outside service.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Turn on self-registration for the site (Site administration > Plugins > Authentication > Manage authentication) if the links are to be open.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
