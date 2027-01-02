# Teacher Hub (local_meetinghouse_hub)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

Teacher Hub is where a program manages its teaching staff: a roster, shifts and time slots, classes and their teachers, and a weekly schedule by teacher, class or room.

Teachers record their availability, ask for leave and request cover; coordinators review and approve. The hub reports teaching hours, tracks professional development hours against a target the school sets, and holds the campuses, buildings and rooms where classes meet.

When a teacher is assigned to a class, the hub gives them the teaching role in its course, and takes it away at closeout. A teacher's schedule entry runs through its last day, and a nightly task withdraws the access an ended entry held. That task cannot tell a course teaching role given by hand from one the hub gave, so a role given by hand within 7 days after a teacher's entry on that course ended is withdrawn too.

- **Week board** (`weekboard.php`): every active class as a row and every teaching day as a column, each cell naming the teacher who has the class that day. A scheduler changes any number of cells, picks the date the changes take effect and saves once.
- **Teacher absences** (`absences.php`): a manager records an approved absence for a teacher with a cover teacher for each teaching day, and later edits, extends, shortens or cancels it. Cancelling or shortening takes away the cover the absence made from today on, today's included; cover for days already past stays as the record of who covered.

## Upgrading to 1.1.0

From 1.1.0 a schedule entry's end date is the midnight of its last day, and taking a teacher off a class ends the entry yesterday. Entries ended before the upgrade at a time of day (by End, Former or a deleted group) read as in force until the midnight after that time, then as ended; nothing else changes for them. Cover dates are now kept as the server timezone's midnight: a cover assigned earlier by someone whose own timezone differs from the site's keeps its old date, which can fall on the evening before the day.

## Privacy

The plugin stores staff roster details, availability, leave and cover requests and professional development records. Its privacy provider declares, exports and deletes them. It contacts no outside service.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
