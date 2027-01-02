# Meetinghouse app (local_meetinghouse_mobile)

Part of Meetinghouse, a suite of thirteen free plugins that runs a language school or an intensive language program inside Moodle.

This plugin is the web service behind the free Meetinghouse app for Android. The app signs in through the official Moodle mobile web service, the same one the Moodle app uses.

It gives the app each person's Meetinghouse dashboard, their courses and their online classes. Everything the app shows follows the same school and role rules as the website.

## Outside services

The plugin contacts no outside service as installed.

Online classes are optional and need a Jitsi Meet server that the school chooses and runs or rents. Jitsi Meet is free software from the Jitsi project, not a service of New England Language Training. Until a server is set, the app shows no online classes and everything else works.

To set it up, enter three values at Site administration > Plugins > Local plugins > Meetinghouse app: "Meeting server address", "Meeting app ID" and "Meeting app secret". The app ID and secret are the ones your Jitsi Meet server uses for token sign-in; whoever runs the server supplies them. For an online class the plugin signs a join link for that server, with the teacher as moderator. The token carries the person's full name, which the others in the meeting see. The plugin's privacy provider declares this.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`), Transcripts (`local_meetinghouse_transcript`), Teacher Hub (`local_meetinghouse_hub`), Class attendance (`mod_mhattendance`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Turn on the Moodle mobile web service (Site administration > Mobile app > Mobile settings) if students and staff will use the app.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
