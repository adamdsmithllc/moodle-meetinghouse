# Class Attendance (mod_mhattendance)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

Class attendance is an activity module for period-based attendance tracking with behavior management, gradebook integration and a month calendar of every session.

## Features
- Period-based attendance (configurable sessions per day with times)
- Immutable attendance records (audit-safe)
- Behavior tracking with flat and compounding deductions
- Attendance calendar (each session of each day, color-coded by state)
- Overdue attendance audit
- One register for several classes: each class has its own first and last day, teaching days, session times, drafts and edit window
- Attendance saved as a draft is submitted at 11:59 p.m. of the class day
- Holidays and breaks are left out of every figure, and marks already taken on them are kept
- Gradebook integration (attendance % pushed automatically)
- Backup/restore support
- GDPR privacy provider

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Set the behavior types in the plugin settings, then add a Class attendance activity to a course.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
