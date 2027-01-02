# Transcripts (local_meetinghouse_transcript)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

Transcripts, certificates, exam schemes and schedules, cohort dashboards, client reports, early warnings and the guided wizards for cohort-based language programs.

## Features
- **Transcripts**: PDF, on-screen and CSV, with configurable fields and branding
- **Certificates**: single-page landscape PDF with key metrics
- **Exam schemes**: weighted exams per cohort, grade entry with cell locks, release to students
- **Academic integrity**: a flag on an exam score, with a note and evidence files; the score earned stays on record and counts as 0 everywhere until the flag is lifted
- **Exam preview lock**: keeps exam papers closed to non-editing teachers; off until a site admin turns it on
- **Makeup exams**: one student's own sitting of a missed exam, on the same quiz, a different quiz, on paper or oral; the class's quiz settings are not touched
- **Bring a student back**: into the same program or a later one, where they left off, by a new placement test or by a verified outside score; every return is kept on record
- **Student feedback**: what students said about a teacher in Moodle Feedback surveys, as figures only, never on fewer than three students
- **Exam schedule**: sittings, rooms and invigilators built from the program schedule
- **Rating scales**: the speaking and writing scales the school marks by, for every student and teacher to read before an exam; a ready-made set from Pre-A1 to B2, each school's own copies and scales, and every published version kept
- **English exams register**: results from outside exams, with two-step verification
- **Cohort dashboard**: attendance trend, grade distribution and placement results
- **Client report**: per client, formative and summative, as an Excel workbook or as a PDF with one class a page
- **Issued documents**: every transcript and certificate that was issued; one can be given again as it was, or replaced by one with today's figures
- **Class ratings and notes**: teachers rate the students of their classes in the school's own words and colors, the office asks for it by a date, and both print in the client report with the office's own notes
- **Early warnings**: students at risk by attendance, grades and behavior
- **Institutional analytics**: year-over-year figures and cohort comparison
- **Wizards**: first-time setup, new intake, end-of-program closeout
- **Transcript course**: one course that holds what is on record for a program, with a group, a section and an exam gradebook for each class, one attendance register, and a place for surveys about teachers; it follows moves, promotions, returns and changes of teacher by itself
- **Group management**: move and promote students between classes, with grades carried over
- **Schools**: each school sees its own cohorts only; site admins see every school
- **Auto-generation**: scheduled task that issues transcripts when a program ends
- **Verification**: public page that checks a transcript's code

## Optional

Teacher Hub (`local_meetinghouse_hub`) is optional. Where it is installed, the exam schedule reads its classes, rooms and rosters and the client report reads its clients.

## Outside services

The plugin contacts no outside service as installed.

Exam review commentary is optional and off by default. It uses the Anthropic API (api.anthropic.com), a paid service of Anthropic, not of New England Language Training; the school holds its own account and pays Anthropic for what it uses. Without it, every exam review page works as usual and only the written commentary is missing.

To use it:

1. Open an account at console.anthropic.com and create an API key there.
2. In Site administration > Plugins > Local plugins > Transcripts, tick "Turn on AI commentary" and paste the key into "Anthropic API key". The key is stored as a password setting.

When someone then generates commentary for an exam review view, the data of that view is sent to the Anthropic API and the reply is stored on the site: the exam name, item names and statistics, answer option text, section and sub-skill averages, cohort and class names and, on the outliers view, each listed student as an anonymous per-exam code with a score. Student names are not sent. The plugin's privacy provider declares what is sent.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`), Class attendance (`mod_mhattendance`), CAT Quiz (`mod_mhcat`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Run the first-time setup wizard, then the Role setup page, which creates the Meetinghouse roles.
4. Create each school under Manage schools and list its staff. A site with one school still needs that one school.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
