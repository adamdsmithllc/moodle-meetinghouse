# My progress (block_meetinghouse_student)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

My progress is a dashboard block for students. It shows a student their attendance in each class, their classes with the teacher, time and room, exam grades, course grades and language level. From it a student can open their grades, exam results, the program schedule and their transcripts, report an absence with a supporting document, or ask the office to correct their details. A student sees only their own record.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`), Transcripts (`local_meetinghouse_transcript`), Teacher Hub (`local_meetinghouse_hub`), Class attendance (`mod_mhattendance`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Add the block to the Dashboard page.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
