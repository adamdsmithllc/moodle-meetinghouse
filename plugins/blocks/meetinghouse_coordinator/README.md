# Coordinator portal (block_meetinghouse_coordinator)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

The Coordinator portal is a dashboard block. It shows a coordinator the cohorts they are responsible for and what is waiting on them: absence excuses to review, students at risk, warnings, grades to release, and the cohort, attendance and exam reports. Each item links to the page where the work is done.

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
