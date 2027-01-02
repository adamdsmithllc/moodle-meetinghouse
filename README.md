# Meetinghouse

Meetinghouse turns Moodle into the working system of a language school or an intensive language program: intake and placement, cohorts and classes, attendance, exams, transcripts, staff scheduling and a dashboard for each role. It works for a program that teaches any language.

Made by **New England Language Training**. Published by Adam D. Smith LLC.

## The thirteen plugins

| Component | Name in Moodle | What it does |
|---|---|---|
| `local_meetinghouse_core` | Meetinghouse Core | Setup wizard, school structure, clients, learner types, the level scale mapped to CEFR, the teaching week. Every other plugin requires it. |
| `local_meetinghouse_transcript` | Transcripts | Transcripts, cohort and program reports, exam scheduling and review, absence handling, schools on a multi-school site, the Meetinghouse roles. |
| `local_meetinghouse_hub` | Teacher Hub | Staff roster, shifts, class assignments, weekly schedule, leave, cover, professional development, locations. |
| `mod_mhattendance` | Class attendance | The class register: sessions, present, late, absent and excused marks, conduct notes. |
| `mod_mhgradebook` | Exam gradebook | The exam results of one class: exams in parts, marks from quizzes and assignments, each student's own released results. |
| `mod_mhcat` | CAT Quiz | Computer adaptive placement test driven by your own calibrated item bank. |
| `local_meetinghouse_register` | Meetinghouse public registration | Registration links for an intake, a client or a partner. |
| `local_meetinghouse_mobile` | Meetinghouse app | The web service behind the Meetinghouse app for Android. |
| `block_meetinghouse_admin` | Program Manager | Office dashboard: intake upload, placement, enrollments, appraisals, observations, exam integrity reports. |
| `block_meetinghouse_coordinator` | Coordinator portal | Dashboard for program coordinators. |
| `block_meetinghouse_leadteacher` | Lead teacher panel | Dashboard for lead teachers. |
| `block_meetinghouse_teacher` | Teacher panel | Dashboard for teachers. |
| `block_meetinghouse_student` | My progress | Dashboard for students. |

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- No Composer step and no command line work

## Install

1. Install Meetinghouse Core first, then Class attendance and CAT Quiz, then Transcripts, then Exam gradebook and Teacher Hub, then the rest in any order. Moodle checks the order from each plugin's `version.php` and names any plugin that is missing.
2. Go to Site administration > Notifications and let Moodle finish.
3. Open Site administration > Meetinghouse > Setup wizard.
4. Open Transcripts > Role setup to create the Meetinghouse roles.
5. Create each school under Transcripts > Manage schools and list every staff member in it. A site with one school still needs that one school: a person who is not a site administrator and is in no school sees nothing on the report, office and staff pages. Each school then sees only its own students, staff and records; only a site administrator sees every school.
6. Add the dashboard blocks to the Dashboard page.

## Placement test items

Meetinghouse ships no test questions. CAT Quiz needs a calibrated item bank that you supply. The format is in `mod/mhcat/docs/item-bank-format.md`. Check a bank before you import it:

```bash
php mod/mhcat/cli/validate_item_bank.php path/to/bank.xml
```

`mod/mhcat/samples/smoke-test-bank.xml` is a ten-item sample for checking that the activity works. It is not a placement test.

## Privacy and outside services

Meetinghouse stores its data in your Moodle database and implements the Moodle privacy API in every plugin. It sends nothing to New England Language Training. Two features contact an outside service, and both are off until you turn them on:

- **Exam commentary** (Transcripts) can send exam statistics, with student names replaced by pseudonyms, to the Anthropic API under your own API key.
- **Online classes** (Meetinghouse app) sign join links for a Jitsi Meet server that you choose.

The Meetinghouse app signs in through the official Moodle mobile web service on your site.

## Documentation

Each plugin has its own `README.md` in its folder under `plugins/`, with what it does, what it requires and how to set it up. The item bank format is in `plugins/mod/mhcat/docs/item-bank-format.md`.

The thirteen plugins sit under `plugins/blocks`, `plugins/local` and `plugins/mod`; the Marketplace ZIP files are built from those folders.

## Building the JavaScript

Sources are in each plugin's `amd/src`; the built files in `amd/build` are committed. To rebuild, place the plugin in a Moodle 5.3 checkout that has Moodle's own build packages installed (`npm ci` on Node 22) and run `npx grunt amd` from the plugin's `amd` folder.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See `LICENSE` and `COPYING`. You receive the full source and may copy, change and share it under the same license.
