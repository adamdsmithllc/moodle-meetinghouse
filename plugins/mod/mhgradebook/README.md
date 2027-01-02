# Exam gradebook (mod_mhgradebook)

Part of Meetinghouse, a suite of free plugins that runs a language school or an intensive language program inside Moodle.

An Exam gradebook is an activity that shows the exam results of one class: every exam of the class's exam schemes, with the parts of each exam and their marks. Teachers see the class, students see their own released results.

## Features

- Exams in parts, each with its own maximum and its share of the exam. The shares add up to 100; the school decides how many parts there are and what they are called.
- Marks read from quizzes and assignments, by themselves, also when the classes of one program sit different quizzes. A makeup on another quiz counts for the paper it makes up for.
- The score of an exam is a whole percent and is written to the exam scheme, where transcripts, reports and dashboards read it. An exam that is not fully marked has no score.
- A missed part counts zero only when the exam is over for the class and the student has no makeup to come.
- Typed marks with the same rights and lock as the exam schemes, an integrity flag on a single mark, and a history of every change.
- Marks go along when a student changes class.
- The page of the class shows every exam with its result so far and its total, opens the parts of an exam on demand, and downloads as CSV. Every mark says in words where it comes from.
- Marks are typed for the whole class at once. A column can be pasted from a spreadsheet. Only what was changed on the page is saved, and a mark somebody else has changed in the meantime is never written over: the page names the student and says what stands now.
- Parts and quizzes are proposed from the exam schedule and saved by a person.
- Every page works without JavaScript and on a phone.

## Where the marks are

Exams, their scores and their release belong to the exam schemes in Transcripts (`local_meetinghouse_transcript`). The parts and their marks hang on the exam, not on the activity, so all classes of a scheme share them and deleting an Exam gradebook deletes no mark. For the same reason **a course backup holds the settings of the activity and no marks.** Nothing is written to the Moodle gradebook.

## Requirements

- Moodle 5.3
- PHP 8.2 or later
- PostgreSQL or MariaDB
- These Meetinghouse plugins, which are free like this one: Meetinghouse Core (`local_meetinghouse_core`) and Transcripts (`local_meetinghouse_transcript`)

## Install

1. Install the plugins named under Requirements first. Moodle names any that is missing.
2. Install this plugin from its ZIP file at Site administration > Plugins > Install plugins. There is no Composer step and no command line work.
3. Add an Exam gradebook to the course and choose the class it is for. The class needs an exam scheme in Transcripts.

## Support and issues

Report a problem or ask for a feature at https://github.com/adamdsmithllc/moodle-meetinghouse/issues. Email: adam@adamdsmithllc.com.

## License

GNU GPL v3 or later. See the `LICENSE` file. Made by New England Language Training.
