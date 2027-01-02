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
 * Handles the actual creation of a cohort hub course.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Handles the actual creation of a cohort hub course.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class setup_helper {
    /** Start and end of each session of a day where nothing else says. */
    public const SESSION_TIMES = [
        1 => ['08:00', '09:30'], 2 => ['09:45', '11:15'], 3 => ['11:30', '13:00'],
        4 => ['13:30', '15:00'], 5 => ['15:15', '16:45'], 6 => ['17:00', '18:30'],
    ];

    /**
     * Create a transcript hub course for a cohort.
     *
     * @param object $data Form data from setup_form.
     * @return object Result with success, courseid, coursename, enrolled, error.
     */
    public static function create_cohort_hub(object $data): object {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/lib/enrollib.php');
        require_once($CFG->dirroot . '/cohort/lib.php');

        $result = new \stdClass();
        $result->success = false;
        $result->courseid = 0;
        $result->coursename = '';
        $result->enrolled = 0;
        $result->error = '';

        // Get cohort.
        $cohort = $DB->get_record('cohort', ['id' => $data->cohortid]);
        if (!$cohort) {
            $result->error = get_string('setup_err_cohort_missing', 'local_meetinghouse_transcript');
            return $result;
        }

        // A second course and register would both count toward every student's
        // attendance, and the transcript reads only the first it finds.
        $existinghub = wizard_helper::cohort_has_hub_course((int) $cohort->id);
        if ($existinghub) {
            $result->error = get_string(
                'hub_already_exists',
                'local_meetinghouse_transcript',
                format_string($existinghub->fullname)
            );
            return $result;
        }

        // Generate course name if not provided.
        $coursename = !empty($data->coursename)
            ? $data->coursename
            : get_string('setup_hub_course_name', 'local_meetinghouse_transcript', $cohort->name);

        // Generate short name  -  include cohort name, avoid duplicates.
        $baseshort = clean_param(strtolower(str_replace(' ', '-', $cohort->name)) . '-transcript', PARAM_ALPHANUMEXT);
        $shortname = $baseshort;
        $suffix = 1;
        while ($DB->record_exists('course', ['shortname' => $shortname])) {
            $shortname = $baseshort . '-' . $suffix;
            $suffix++;
        }

        // 1. Create the course.
        $coursedata = new \stdClass();
        $coursedata->fullname = $coursename;
        $coursedata->shortname = $shortname;
        $coursedata->category = $data->categoryid;
        $coursedata->startdate = $data->startdate;
        $coursedata->enddate = $data->enddate;
        $coursedata->format = 'topics';
        $coursedata->numsections = 0;
        // Students of one class are not listed to another.
        $coursedata->groupmode = SEPARATEGROUPS;
        $coursedata->visible = 1;
        $coursedata->summary = get_string('setup_course_summary', 'local_meetinghouse_transcript', $cohort->name);
        $coursedata->summaryformat = FORMAT_HTML;

        try {
            $course = create_course($coursedata);
        } catch (\Exception $e) {
            $result->error = get_string('setup_err_course_create', 'local_meetinghouse_transcript', $e->getMessage());
            return $result;
        }

        $result->courseid = $course->id;
        $result->coursename = $coursename;

        // 1b. Enrol current user as manager.
        try {
            $manualenrol = enrol_get_plugin('manual');
            $manualinstance = $DB->get_record('enrol', [
                'courseid' => $course->id, 'enrol' => 'manual',
            ]);
            if (!$manualinstance) {
                $manualenrol->add_default_instance($course);
                $manualinstance = $DB->get_record('enrol', [
                    'courseid' => $course->id, 'enrol' => 'manual',
                ]);
            }
            $managerroleid = $DB->get_field('role', 'id', ['shortname' => 'manager']);
            if (!$managerroleid) {
                // Fallback to editingteacher if manager role doesn't exist.
                $managerroleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
            }
            if ($manualinstance && $managerroleid) {
                global $USER;
                $manualenrol->enrol_user($manualinstance, $USER->id, $managerroleid);
            }
        } catch (\Exception $e) {
            // Non-fatal  -  course was created, just note it.
            debugging('Could not enrol creator as manager: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        // 2. Enable cohort enrolment and enrol members.
        $enrolplugin = enrol_get_plugin('cohort');
        if ($enrolplugin) {
            // Add cohort enrol instance.
            $studentroleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
            $enrolplugin->add_instance($course, [
                'customint1' => $cohort->id,
                'roleid' => $studentroleid,
            ]);

            // Sync  -  enrol all current cohort members immediately.
            // The cohort enrol plugin will handle future additions via cron,
            // but we need current members enrolled now.
            // Use the locallib sync function if available, otherwise enrol manually.
            $synced = false;
            $cohortlocallib = $CFG->dirroot . '/enrol/cohort/locallib.php';
            if (file_exists($cohortlocallib)) {
                require_once($cohortlocallib);
                if (function_exists('enrol_cohort_sync')) {
                    $trace = new \null_progress_trace();
                    enrol_cohort_sync($trace, $course->id);
                    $trace->finished();
                    $synced = true;
                }
            }

            if (!$synced) {
                // Manual fallback: enrol each cohort member directly.
                $enrolmanual = enrol_get_plugin('manual');
                $manualinstance = $DB->get_record(
                    'enrol',
                    ['courseid' => $course->id, 'enrol' => 'manual']
                );
                if (!$manualinstance) {
                    $enrolmanual->add_default_instance($course);
                    $manualinstance = $DB->get_record(
                        'enrol',
                        ['courseid' => $course->id, 'enrol' => 'manual']
                    );
                }
                $members = $DB->get_records('cohort_members', ['cohortid' => $cohort->id]);
                foreach ($members as $member) {
                    $enrolmanual->enrol_user($manualinstance, $member->userid, $studentroleid);
                }
            }
        } else {
            // Fallback: manual enrolment.
            $enrolmanual = enrol_get_plugin('manual');
            $instance = $DB->get_record(
                'enrol',
                ['courseid' => $course->id, 'enrol' => 'manual'],
                '*',
                MUST_EXIST
            );
            $studentroleid = $DB->get_field('role', 'id', ['shortname' => 'student']);

            $members = $DB->get_records('cohort_members', ['cohortid' => $cohort->id]);
            foreach ($members as $member) {
                $enrolmanual->enrol_user($instance, $member->userid, $studentroleid);
            }
        }

        $result->enrolled = $DB->count_records('user_enrolments', [
            'enrolid' => $DB->get_field('enrol', 'id', [
                'courseid' => $course->id,
                'enrol' => $enrolplugin ? 'cohort' : 'manual',
            ]),
        ]);

        // 3. Add the Class Attendance activity.
        try {
            self::add_attendance_activity($course, $data, $cohort);
        } catch (\Exception $e) {
            // Course was created, just note the error.
            $result->error = get_string(
                'setup_err_attendance_create',
                'local_meetinghouse_transcript',
                $e->getMessage()
            );
            $result->success = true; // Partial success.
            return $result;
        }

        $result->success = true;
        return $result;
    }

    /**
     * Add a mhattendance activity to the course.
     *
     * Goes through add_moduleinfo(), so the module's own add_instance writes the
     * register, its sessions and its grade item, and the course module is made
     * with its context, section placement and created event.
     *
     * @param object $course
     * @param object $data
     * @param object $cohort
     */
    public static function add_attendance_activity(object $course, object $data, object $cohort): void {
        global $DB;

        $module = $DB->get_record('modules', ['name' => 'mhattendance'], '*', MUST_EXIST);

        $activedays = [];
        if (!empty($data->days) && is_array($data->days)) {
            $activedays = array_keys(array_filter($data->days));
        }
        $daysofweek = !empty($activedays) ? implode(',', $activedays) : \local_meetinghouse_core\teaching_week::csv();

        $moduleinfo = new \stdClass();
        $moduleinfo->modulename = 'mhattendance';
        $moduleinfo->module = $module->id;
        $moduleinfo->course = $course->id;
        $moduleinfo->section = 0;
        $moduleinfo->visible = 1;
        $moduleinfo->cmidnumber = '';
        $moduleinfo->name = get_string('setup_attendance_name', 'local_meetinghouse_transcript', $cohort->name);
        $moduleinfo->intro = get_string('setup_attendance_intro', 'local_meetinghouse_transcript', $cohort->name);
        $moduleinfo->introformat = FORMAT_HTML;
        $moduleinfo->cohortid = $cohort->id;
        $moduleinfo->groupid = 0;
        $moduleinfo->startdate = $data->startdate;
        $moduleinfo->enddate = $data->enddate;
        $moduleinfo->sessions_per_day = (int) ($data->sessions_per_day ?? 3);
        // Set as the stored string, not as the form's day checkboxes, so add_instance keeps it.
        $moduleinfo->days_of_week = $daysofweek;
        $moduleinfo->grade = 100;

        $defaults = self::SESSION_TIMES;
        for ($i = 1; $i <= $moduleinfo->sessions_per_day; $i++) {
            // The wizard form asks for three sessions' times and posts the rest blank; a blank time is a
            // session that ends at midnight and reads as overdue all day, so it takes the default.
            $start = trim((string) ($data->{"session_{$i}_start"} ?? ''));
            $end = trim((string) ($data->{"session_{$i}_end"} ?? ''));
            $moduleinfo->{"session_{$i}_start"} = $start !== '' ? $start : ($defaults[$i][0] ?? sprintf('%02d:00', 7 + $i));
            $moduleinfo->{"session_{$i}_end"} = $end !== '' ? $end : ($defaults[$i][1] ?? sprintf('%02d:00', 8 + $i));
        }

        self::add_activity($moduleinfo, $course);
    }

    /**
     * Add an activity to a course, all of it or nothing.
     *
     * @param object $moduleinfo as add_moduleinfo() takes it
     * @param object $course
     * @return int course module id
     */
    public static function add_activity(object $moduleinfo, object $course): int {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/modlib.php');

        $outertransaction = $DB->is_transaction_started();
        try {
            return (int) add_moduleinfo($moduleinfo, $course)->coursemodule;
        } catch (\Throwable $e) {
            // Moodle's add_moduleinfo() leaves its transaction open when it throws, and the caller reports a
            // failed activity as a course without one and carries on. So the half-made activity is
            // undone here, unless a caller's transaction is open: that one is the caller's to undo.
            if (!$outertransaction) {
                $DB->force_transaction_rollback();
            }
            throw $e;
        }
    }
}
