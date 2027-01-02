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
 * English language strings for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// Module identity.
$string['absence_limit'] = 'Absence limit (%)';
$string['absence_limit_desc'] = 'The share of sessions a student may miss. The absent figure is shown in bold at or above this value, and the class list is tinted in rising bands as a student approaches and passes it. Default: 10.';
$string['absences'] = 'Absences';
$string['absent_pct'] = 'Absent %';
$string['absent_pct_label'] = 'Absent';
$string['absent_short'] = 'A';
$string['action'] = 'Action';
$string['activate'] = 'Activate';
$string['active'] = 'Active';
$string['add_type'] = 'Add type';
$string['all_classes_count'] = '{$a} class(es).';
$string['all_classes_empty'] = 'No current classes found. Switch Status to All to include classes that have ended.';
$string['all_classes_heading'] = 'Class attendance - all classes';
$string['all_sessions'] = 'All sessions';
$string['allcohorts'] = 'All cohorts';
$string['allgroups'] = 'All groups';
$string['any'] = 'Any';
$string['apply'] = 'Apply';
$string['approved_absence_badge'] = 'Absence approved';
$string['approved_absence_tooltip'] = 'This student has a coordinator-approved absence request for this date. Defaulted to Excused.';
$string['att_breakdown'] = 'P: {$a->present}, A: {$a->absent}, L: {$a->late}, Total: {$a->total}';
$string['attendance_already_taken'] = 'Attendance for this session has been submitted and the edit window has closed. Records can no longer be changed.';
$string['attendance_draft_saved'] = 'Draft saved ({$a} records). You can keep editing.';
$string['attendance_pct'] = 'Attendance %';
$string['attendance_saved'] = '{$a} attendance records saved.';
$string['attendance_submitted'] = 'Attendance submitted and locked ({$a} records).';
$string['attendance_warning'] = 'Low attendance warning (%)';
$string['attendance_warning_desc'] = 'An attendance percentage below this value is shown in red. Default: 80.';
$string['audit_all_clear'] = 'All attendance is up to date for every running class. Nothing to chase.';
$string['audit_all_overdue'] = 'Overdue attendance - all running classes';
$string['audit_all_summary'] = '{$a->count} overdue session(s). Oldest is {$a->oldest} day(s) behind.';
$string['audit_overdue'] = 'Overdue attendance audit';
$string['audit_summary_mixed'] = '{$a->past} overdue session(s) (oldest {$a->oldest} day(s) behind) and {$a->today} pending today.';
$string['audit_summary_today_only'] = '{$a} session(s) still to be taken today. Nothing overdue from past days.';
$string['back_to_activity'] = 'Back to activity';
$string['beh_breakdown'] = '{$a->incidents} incidents (-{$a->deduction}%)';
$string['behavior'] = 'Behavior';
$string['behavior_incidents'] = 'Incidents';
$string['behavior_logged'] = 'Behavior incident logged.';
$string['behavior_score'] = 'Behavior';
$string['behavior_types'] = 'Behavior types';
$string['behavior_types_desc'] = 'Define the types of behavior infractions and their deduction values.';
$string['behavior_warning'] = 'Low behavior score warning (%)';
$string['behavior_warning_desc'] = 'A behavior score below this value is highlighted. Default: 90.';
$string['cal_draft'] = 'Draft';
$string['cal_edit_session'] = 'Edit this session';
$string['cal_holiday'] = 'Holiday';
$string['cal_missed'] = 'Missed';
$string['cal_next'] = 'Next';
$string['cal_notrecorded'] = 'Not recorded';
$string['cal_pickday'] = 'Select a day above to see its sessions and roster.';
$string['cal_prev'] = 'Previous';
$string['cal_scheduled'] = 'Scheduled';
$string['cal_taken'] = 'Taken';
$string['calendar_heading'] = 'Attendance calendar';
$string['choose_class'] = 'Choose a class below to take its attendance. Each class on this register has its own days and times.';
$string['class'] = 'Class';
$string['class_notonday'] = 'This class has no sessions on this register on that day.';
$string['class_notonregister'] = 'This class does not keep its attendance on this register. It has a register of its own.';
$string['class_offlist'] = 'In this class, and not on this register: {$a}. They are not on the cohort\'s list of this program. Once they are, they can be marked here.';
$string['class_summary'] = 'Class summary';
$string['cohort'] = 'Cohort';
$string['cohort_help'] = 'Optionally restrict this attendance activity to students in a specific Moodle cohort.';
$string['cohort_no_groups'] = 'No groups in this cohort have a currently-running attendance activity.';
$string['cohort_notyours'] = 'That cohort belongs to another school.';
$string['cohort_overview_heading'] = 'Attendance: {$a}';
$string['compound'] = 'Compounds';
$string['compound_desc'] = 'Doubles with each repeat';
$string['date'] = 'Date';
$string['day'] = 'Day';
$string['days_of_week'] = 'Active days';
$string['days_old'] = '{$a} days late';
$string['deactivate'] = 'Deactivate';
$string['deduction'] = 'Deduction';
$string['deduction_pct'] = 'Deduction %';
$string['deduction_value'] = '-{$a}%';
$string['deduction_value_compound'] = '-{$a}%, doubles with each repeat';
$string['draft'] = 'draft';
$string['draft_in_progress'] = 'You have a draft in progress for this session. Edit the values below, then either save another draft or submit the final version.';
$string['edit_window_hours'] = 'Edit window (hours)';
$string['edit_window_hours_desc'] = 'After a teacher submits attendance, they can still edit the records for this many hours before the session is permanently locked. Default: 24.';
$string['editable_short'] = 'editable';
$string['enddate'] = 'End date';
$string['enrollment_scope'] = 'Enrollment scope';
$string['error_endbeforestart'] = 'End date must be after start date.';
$string['error_invalid_time'] = 'Invalid time format. Use HH:MM.';
$string['error_no_days'] = 'Select at least one active day.';
$string['excused_short'] = 'E';
$string['expected_records'] = 'Expected records';
$string['export_csv'] = 'Export CSV';
$string['figures_program'] = 'The figures count everything on record for the program, the earlier registers of its classes included.';
$string['fri'] = 'Fri';
$string['from_date'] = 'From';
$string['group'] = 'Group';
$string['group_help'] = 'Optionally restrict to a group within this course.';
$string['holiday_nosessions'] = 'Holiday or break: no sessions.';
$string['inactive'] = 'Inactive';
$string['infraction_type'] = 'Infraction type';
$string['late_short'] = 'L';
$string['latest'] = 'Latest';
$string['latest_tooltip'] = '{$a->date}, session {$a->num}';
$string['log_behavior'] = 'Log behavior incident';
$string['log_incident'] = 'Log incident';
$string['manage_behavior_types'] = 'Manage behavior types';
$string['mark_all_absent'] = 'All absent';
$string['mark_all_present'] = 'All present';
$string['marked_otherclass'] = 'Marked in {$a}';
$string['mhattendance:addinstance'] = 'Add a new class attendance activity';
$string['mhattendance:audit'] = 'View overdue attendance audit';
$string['mhattendance:logbehavior'] = 'Log behavior incidents';
$string['mhattendance:managetypes'] = 'Manage behavior types';
$string['mhattendance:markexcused'] = 'Mark a student as excused';
$string['mhattendance:takeattendance'] = 'Take attendance';
$string['mhattendance:view'] = 'View class attendance';
$string['mhattendance:viewall'] = 'View all students\' attendance';
$string['missed_short'] = 'missed';
$string['missing_records'] = 'Missing';
$string['modulename'] = 'Class attendance';
$string['modulenameplural'] = 'Class attendance activities';
$string['mon'] = 'Mon';
$string['month_stats'] = 'Month statistics';
$string['no_behavior_types'] = 'No behavior types defined. Ask an administrator to configure them in the plugin settings.';
$string['no_groups_assigned'] = 'You are not assigned to any group in this course. Ask a coordinator to add you to your teaching group.';
$string['no_incidents'] = 'No behavior incidents recorded.';
$string['no_instances'] = 'No class attendance activities in this course.';
$string['no_overdue'] = 'All attendance is up to date.';
$string['no_session_records'] = 'No attendance has been recorded yet for this period.';
$string['no_sessions_configured'] = 'This attendance activity has no class sessions configured yet. A coordinator needs to edit the activity and define the session times (e.g. Class 1 08:00-09:30) before attendance can be taken.';
$string['no_students'] = 'No students found for this activity. Check that students are enrolled in the course and match the cohort/group settings.';
$string['no_teacher_assigned'] = 'No teacher assigned to this group';
$string['nocohort'] = 'No cohort';
$string['notes'] = 'Notes';
$string['notes_placeholder'] = 'Describe the incident...';
$string['open_calendar'] = 'Attendance calendar';
$string['overdue_count'] = '{$a} overdue sessions found.';
$string['pluginadministration'] = 'Class attendance administration';
$string['pluginname'] = 'Class attendance';

$string['present_short'] = 'P';
$string['print'] = 'Print';
$string['privacy:metadata:attendance'] = 'Attendance records for students.';
$string['privacy:metadata:attendance:finalized'] = 'Whether the mark is final or still a draft.';
$string['privacy:metadata:attendance:groupid'] = 'On a register several classes share, the class the mark was taken in.';
$string['privacy:metadata:attendance:remarks'] = 'Remarks the teacher wrote about the student for the session.';
$string['privacy:metadata:attendance:sessdate'] = 'The date of the session.';
$string['privacy:metadata:attendance:sessionnumber'] = 'The session of the day the mark belongs to.';
$string['privacy:metadata:attendance:status'] = 'Attendance status (present, absent, late, excused).';
$string['privacy:metadata:attendance:takenby'] = 'The teacher who recorded the attendance.';
$string['privacy:metadata:attendance:timecreated'] = 'The time the mark was first recorded.';
$string['privacy:metadata:attendance:timefinalized'] = 'The time the mark was submitted as final.';
$string['privacy:metadata:attendance:userid'] = 'The student whose attendance is recorded.';
$string['privacy:metadata:behaviors'] = 'Behavior incident records.';
$string['privacy:metadata:behaviors:createdby'] = 'The teacher who logged the incident.';
$string['privacy:metadata:behaviors:notes'] = 'Description of the incident.';
$string['privacy:metadata:behaviors:sessdate'] = 'The date of the incident.';
$string['privacy:metadata:behaviors:sessionnumber'] = 'The session of the day in which the incident happened.';
$string['privacy:metadata:behaviors:timecreated'] = 'The time the incident was logged.';
$string['privacy:metadata:behaviors:typeid'] = 'The type of behavior incident.';
$string['privacy:metadata:behaviors:userid'] = 'The student involved in the incident.';
$string['privacy:metadata:core_grades'] = 'The attendance percentage of each student is sent to the gradebook as the grade for the activity.';
$string['privacy:path:attendance'] = 'Attendance marks';
$string['privacy:path:attendance_recorded'] = 'Attendance marks you recorded';
$string['privacy:path:behaviors'] = 'Behavior incidents';
$string['privacy:path:behaviors_recorded'] = 'Behavior incidents you logged';
$string['recent_incidents'] = 'Recent incidents';
$string['recent_sessions'] = 'Recent sessions';
$string['records_count'] = '{$a} recorded sessions.';
$string['records_taken'] = 'Records taken';
$string['reedit_hint'] = 'Updates overwrite the submitted record. The edit deadline does not reset.';
$string['reedit_window_notice'] = 'This session has been submitted but is still editable until {$a->deadline}. Make any needed changes and click Update.';
$string['register_class_info'] = '{$a->start} to {$a->end}. Sessions: {$a->times}';
$string['register_class_open'] = 'no end date';
$string['register_classes'] = 'Classes on this register';
$string['register_classes_intro'] = 'Each class has its own first and last day and its own session times, which follow the class in Class Management. Set its teaching days here.';
$string['register_wholecourse'] = 'Whole course';
$string['remarks'] = 'Remarks';
$string['sat'] = 'Sat';
$string['save_attendance'] = 'Save attendance';
$string['save_draft'] = 'Save draft';
$string['save_draft_hint'] = '  -  drafts stay editable until you submit';
$string['schedule'] = 'Schedule';
$string['school_none'] = 'You are not a member of a school on this site, so there is nothing to show. A site admin can add you to one.';
$string['session'] = 'Session';
$string['session_info'] = '{$a->date}  -  Session {$a->num} ({$a->start}-{$a->end})';
$string['session_n'] = 'Session {$a}';
$string['session_n_end'] = 'Session {$a} end';
$string['session_n_start'] = 'Session {$a} start';
$string['session_number'] = 'Session';
$string['session_range'] = '{$a->start}-{$a->end}';
$string['session_short'] = 'S{$a}';
$string['session_times'] = 'Session times';
$string['sessions_detail'] = 'Session details';
$string['sessions_per_day'] = 'Sessions per day';
$string['startdate'] = 'Start date';
$string['status'] = 'Status';
$string['status_a'] = 'Absent';
$string['status_all'] = 'All';
$string['status_current'] = 'Current';
$string['status_e'] = 'Excused';
$string['status_ended'] = 'Ended';
$string['status_l'] = 'Late';
$string['status_p'] = 'Present';
$string['status_running'] = 'Running';
$string['student'] = 'Student';
$string['student_name'] = 'Student';
$string['students'] = 'Students';
$string['submit_final'] = 'Submit final';
$string['submit_final_confirm'] = 'Once submitted, these records cannot be edited without a coordinator\'s approval. Continue?';
$string['sun'] = 'Sun';
$string['take_attendance'] = 'Take attendance';
$string['take_now'] = 'Take now';
$string['take_onholiday'] = 'This day is a holiday or break for the class. Marks are kept, and count for nobody.';
$string['take_session'] = 'Session {$a->num} ({$a->start}-{$a->end})';
$string['taken_by'] = 'Taken by';
$string['task_submit_drafts'] = 'Submit the day\'s attendance drafts';
$string['teacher'] = 'Teacher';
$string['thresholds_heading'] = 'Warning thresholds';
$string['thresholds_heading_desc'] = 'The values at which the attendance pages highlight a student.';
$string['thu'] = 'Thu';
$string['time'] = 'Time';
$string['time_placeholder'] = 'HH:MM';
$string['to_date'] = 'To';
$string['today_overdue'] = 'Overdue today';
$string['today_pending'] = 'Due today';
$string['today_sessions'] = 'Today';
$string['total_absences'] = 'Total absences';
$string['total_lates'] = 'Total lates';
$string['tue'] = 'Tue';
$string['type_added'] = 'Behavior type added.';
$string['type_name'] = 'Infraction name';
$string['type_name_placeholder'] = 'e.g. Using phone in class';
$string['type_option'] = '{$a->name} (-{$a->deduction}%)';
$string['type_option_compound'] = '{$a->name} (-{$a->deduction}%, doubles with each repeat)';
$string['update_attendance'] = 'Update attendance';
$string['view_session'] = 'Viewing session';
$string['view_session_details'] = 'View session details';
$string['viewcohort'] = 'Viewing cohort';
$string['viewgroup'] = 'Viewing group';



$string['wed'] = 'Wed';




$string['your_attendance'] = 'Your attendance';
$string['your_behavior'] = 'Your behavior score';
