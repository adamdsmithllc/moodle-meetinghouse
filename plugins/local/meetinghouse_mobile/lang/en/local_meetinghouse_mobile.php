<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English strings for local_meetinghouse_mobile.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['attendance_counts'] = 'Present {$a->present}, absent {$a->absent}, late {$a->late}, excused {$a->excused}';
$string['being_covered'] = 'Your classes are being covered today by: {$a}';
$string['building_short'] = 'Bldg {$a}';
$string['class_assignments'] = 'Class assignments';
$string['course_fallback'] = 'Course {$a}';
$string['coverage'] = 'Coverage';
$string['covered'] = 'covered';
$string['covering_today'] = 'You are covering classes today for: {$a}';
$string['done'] = 'done';
$string['eventscreencapture'] = 'Screen capture in the app';
$string['links'] = 'Links';
$string['meetingappid'] = 'Meeting app ID';
$string['meetingappid_desc'] = 'App ID the meeting server expects in join tokens. With the secret below set too, every join link carries a signed token.';
$string['meetingbaseurl'] = 'Meeting server address';
$string['meetingbaseurl_desc'] = 'Base address of the meeting server, for example https://meet.example.com. Each class gets its own room under it.';
$string['meetingheading'] = 'Online classes';
$string['meetingheading_desc'] = 'The meeting server the app opens online classes on. Leave the address empty to turn online classes off in the app.';
$string['meetingsecret'] = 'Meeting app secret';
$string['meetingsecret_desc'] = 'Shared secret the meeting server checks join tokens with.';
$string['members'] = 'Members';
$string['mock'] = 'Mock';
$string['no_register_yet'] = 'no attendance instance yet';
$string['notclassteacher'] = 'Only a teacher of this class can send it to a page.';
$string['nothing_to_cover'] = 'No scheduled sessions to cover today.';
$string['notinclass'] = 'You are not a teacher or student of this class.';
$string['notsiteurl'] = 'The page must be on this site.';
$string['overtime'] = 'OT';
$string['pending'] = 'Pending';
$string['pending_requests'] = 'Pending requests awaiting review';
$string['pluginname'] = 'Meetinghouse app';


$string['privacy:metadata:classpage'] = 'The page on this site an online class follows, set by its teacher from the app.';
$string['privacy:metadata:classpage:changed'] = 'When the teacher last set the page.';
$string['privacy:metadata:classpage:changedby'] = 'The teacher who last set the page.';
$string['privacy:metadata:classpage:classid'] = 'The class the page belongs to.';
$string['privacy:metadata:classpage:url'] = 'The address of the page.';
$string['privacy:metadata:meetingserver'] = 'Online classes run on an outside meeting server. The app opens a room there with a join token.';
$string['privacy:metadata:meetingserver:fullname'] = 'Your full name, shown to the others in the meeting.';
$string['privacy:path'] = 'Meetinghouse app class pages';
$string['schedule'] = 'Schedule';
$string['session_label'] = '{$a->class} - S{$a->number} ({$a->start} - {$a->end})';
$string['sessions_to_cover'] = 'Sessions to cover today';
$string['sessiontitle'] = 'Session {$a}';
$string['starts_on'] = 'starts {$a}';
$string['stat_atrisk'] = '{$a} at-risk';
$string['stat_attendance'] = 'Att: {$a}%';
$string['stat_grade'] = 'Grade: {$a}%';
$string['teacher_names'] = 'Teacher: {$a}';
