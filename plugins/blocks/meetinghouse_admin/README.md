# Program Manager (block_meetinghouse_admin)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

Program Manager is the dashboard block office staff work from. Its content follows the viewer's role.

## Sections
- **Program Management**: Wizards, group management, analytics (admins)
- **Cohort Dashboards**: Per-cohort dashboard links (admins/managers)
- **Cohort psychometrics**: whether the placement test predicted exam results in a cohort, students out of line with their placement, and each student's direction over the exams; figures on fewer than 20 students are withheld (admins)
- **Class progress**: Each class's students from placement to exam results, against earlier cohorts and students who started at the same level (managers)
- **Transcripts & Certificates**: Generate, view recent, verify (teachers/admins)
- **Attendance & Behavior**: Direct links to attendance activities and heatmaps (teachers)
- **Integrity & Security**: Login forensics, exam session and exam preview reports, incidents, login audit (admins, and holders of the right for their own school)
- **Current courses**: Every class being taught now with its teachers and students, and moving, promoting or messaging students from one page (staff)
- **My Progress**: Personal attendance and grades (students)
- **Moodle Admin**: Quick links to user management, cohorts, courses (super admin)

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`), Transcripts (`local_meetinghouse_transcript`), Class attendance (`mod_mhattendance`), CAT Quiz (`mod_mhcat`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Add the block to the Dashboard page: turn editing on, then Add a block.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
