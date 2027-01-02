# Meetinghouse Core (local_meetinghouse_core)

The foundation of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle. Every other Meetinghouse plugin requires this one.

## Responsibilities

- **Setup wizard**: runs on first install, configures institution, divisions, clients, learner types, and feature toggles
- **Institution hierarchy**: recursive n-level divisions tree with per-institution-type vocabulary
- **Clients**: contract/service entities that live at any node in the division tree, each with an assigned learner type
- **Learner types**: templates defining profile fields and sub-classification rules for different learner populations (academic, corporate, military, k12, government, general, custom)
- **Native language handling**: per-student native language field driving column rendering in reports, PDFs, and rosters
- **Grade category linking**: cohorts can link to specific gradebook categories for transcript and progress displays
- **Global settings**: feature toggles, placement course shortname, default branding

## Database tables

- `local_meetinghouse_core_institution`: one row per install (the hosting institution)
- `local_meetinghouse_core_division_types`: vocabulary of division types per institution
- `local_meetinghouse_core_divisions`: recursive tree of divisions, n levels deep
- `local_meetinghouse_core_division_users`: role assignments at division nodes (cascade down)
- `local_meetinghouse_core_clients`: contract/service entities attached to division nodes
- `local_meetinghouse_core_learner_types`: learner-type templates (seeded + custom)
- `local_meetinghouse_core_cohorts`: extends Moodle cohorts with client reference, program metadata, grade category link

## Entry points

- `local/meetinghouse_core/wizard/index.php`: setup wizard
- Site administration > NELT Meetinghouse: divisions, clients, learner types and general settings

## Seeded learner types

Installing the plugin seeds six learner types (academic, corporate, military, K-12, government, general) in the site's language. The military ranks and service branches, the academic years (Freshman to Graduate) and the clearance levels follow United States usage. They are examples: the rows are plain data that a site edits to match its own learners.

## Privacy

The plugin stores which role a user holds at a division (`local_meetinghouse_core_division_users`). Its privacy provider exports and deletes those rows.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- No other plugin. Every other Meetinghouse plugin requires this one.

## Install

1. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
2. Open the setup wizard from the Meetinghouse category of Site administration. It asks how the school is organized; every answer can be changed later.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
