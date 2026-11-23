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
 * A hub class and the attendance register it runs on.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * A hub class and the attendance register it runs on.
 *
 * The register carries its own dates, cohort and sessions, so every change to
 * the class has to reach it: attendance totals, audits and the nightly
 * transcript all read the register, not the class.
 */
class class_register {
    /**
     * The register of a class group, created when the group has none and
     * brought up to date with the class when it does.
     *
     * @param \stdClass $class The class being created: courseid, groupid, shiftid, startdate, enddate, status
     * @return int|null Register id, or null when it could not be made
     */
    public static function ensure(\stdClass $class): ?int {
        global $DB, $CFG;

        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return null;
        }
        // One register per (course, group), not per course.
        $existing = $DB->get_record_select(
            'mhattendance',
            'course = :course AND groupid = :groupid',
            ['course' => $class->courseid, 'groupid' => $class->groupid],
            '*',
            IGNORE_MULTIPLE
        );
        if ($existing) {
            self::sync($class, (int) $existing->id, true);
            return (int) $existing->id;
        }

        try {
            require_once($CFG->dirroot . '/course/lib.php');
            require_once($CFG->dirroot . '/course/modlib.php');
            $module = $DB->get_record('modules', ['name' => 'mhattendance']);
            if (!$module) {
                return null;
            }
            $group = $DB->get_record('groups', ['id' => $class->groupid], '*', MUST_EXIST);
            $timeslots = $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $class->shiftid], 'sortorder ASC');
            $now = time();

            // New registers start with the suite's teaching week; the
            // activity's own settings change it for one class.
            $att = new \stdClass();
            $att->course = $class->courseid;
            $att->name = get_string(
                'register_name',
                'local_meetinghouse_hub',
                format_string($group->name, true, ['context' => \context_course::instance($class->courseid)])
            );
            $att->intro = '';
            $att->introformat = FORMAT_HTML;
            $att->cohortid = self::cohort_for_group((int) $class->groupid);
            $att->groupid = $class->groupid;
            $att->startdate = $class->startdate;
            $att->enddate = (int) $class->enddate;
            $att->sessions_per_day = max(1, count($timeslots));
            $att->days_of_week = \local_meetinghouse_core\teaching_week::csv();
            $att->grade = 100;
            $att->timecreated = $now;
            $att->timemodified = $now;
            $att->id = $DB->insert_record('mhattendance', $att);
            self::write_sessions((int) $att->id, $timeslots);

            // The course_modules.section field holds a course_sections id, not a section
            // number. Moodle's own two steps write the id and the section
            // sequence together, so modinfo never finds the register pointing
            // at a section that does not exist.
            $cm = new \stdClass();
            $cm->course = $class->courseid;
            $cm->module = $module->id;
            $cm->instance = $att->id;
            $cm->section = 0;
            $cm->visible = 1;
            $cm->groupmode = 1;
            $cmid = add_course_module($cm);
            course_add_cm_to_section($class->courseid, $cmid, 0);
            \context_module::instance($cmid);

            return (int) $att->id;
        } catch (\Throwable $e) {
            debugging('Failed to create attendance: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * Bring a register in line with its class. An ended class closes the
     * register on the day it really stopped; one with no end date stays open.
     *
     * @param \stdClass $class
     * @param int $registerid
     * @param bool $resetshift The class moved to this shift: its sessions become the register's
     */
    public static function sync(\stdClass $class, int $registerid, bool $resetshift = false): void {
        global $DB, $CFG;

        // The hub does not depend on the attendance module, so a site without it has no register to sync.
        $lib = $CFG->dirroot . '/mod/mhattendance/lib.php';
        if (!$DB->get_manager()->table_exists('mhattendance') || !is_readable($lib)) {
            return;
        }
        $att = $DB->get_record('mhattendance', ['id' => $registerid]);
        if (!$att || self::shared_with_other_class($registerid, (int) ($class->id ?? 0))) {
            return;
        }
        $end = (int) $class->enddate;
        if (($class->status ?? 'active') === 'ended') {
            $end = $end > 0 ? min($end, time()) : time();
        }
        $att->startdate = (int) $class->startdate;
        $att->enddate = $end;
        if ($resetshift) {
            $timeslots = $DB->get_records('local_meetinghouse_hub_timeslots', ['shiftid' => $class->shiftid], 'sortorder ASC');
            $att->sessions_per_day = max(1, count($timeslots));
            self::write_sessions($registerid, $timeslots);
            $att->cohortid = self::cohort_for_group((int) $class->groupid) ?: $att->cohortid;
        }
        $att->timemodified = time();
        $DB->update_record('mhattendance', $att);

        // Possible sessions changed, so every stored attendance grade did.
        require_once($lib);
        mhattendance_update_grades($att);
    }

    /**
     * After a class is deleted: a register with no marks goes with it; one with
     * marks stays as the record and stops running.
     *
     * @param \stdClass $class The deleted class row
     */
    public static function class_deleted(\stdClass $class): void {
        global $DB, $CFG;

        $registerid = (int) $class->attendanceid;
        if (
            !$registerid || !$DB->get_manager()->table_exists('mhattendance_records')
                || self::shared_with_other_class($registerid, (int) $class->id)
        ) {
            return;
        }
        if ($DB->record_exists('mhattendance_records', ['instanceid' => $registerid])) {
            $class->status = 'ended';
            self::sync($class, $registerid);
            return;
        }
        $cm = get_coursemodule_from_instance('mhattendance', $registerid);
        if ($cm) {
            require_once($CFG->dirroot . '/course/lib.php');
            course_delete_module((int) $cm->id);
        }
    }

    /**
     * What a group still lacks to run as a class, as a line for the page that
     * just put students in it. Empty when it lacks nothing.
     *
     * @param int $groupid
     * @return string HTML
     */
    public static function missing_notice(int $groupid): string {
        global $DB;

        $group = $DB->get_record('groups', ['id' => $groupid]);
        if (!$group) {
            return '';
        }
        $a = (object) ['group' => format_string($group->name, true, ['context' => \context_system::instance()])];
        $lines = [];
        if (!$DB->record_exists('local_meetinghouse_hub_classes', ['groupid' => $groupid, 'status' => 'active'])) {
            $a->url = (new \moodle_url(
                '/local/meetinghouse_hub/classes.php',
                ['prefillcourse' => $group->courseid, 'prefillgroup' => $groupid]
            ))->out(false);
            $lines[] = get_string('group_notaclass', 'local_meetinghouse_hub', $a);
        }
        $dbman = $DB->get_manager();
        if (
            $dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')
                && !$DB->record_exists('local_meetinghouse_transcript_exam_scheme_groups', ['groupid' => $groupid])
        ) {
            $params = [];
            $cohortid = self::cohort_for_group($groupid);
            if ($cohortid) {
                $params['cohortid'] = $cohortid;
            }
            $a->url = (new \moodle_url('/local/meetinghouse_transcript/exam_schemes.php', $params))->out(false);
            $lines[] = get_string('group_noscheme', 'local_meetinghouse_hub', $a);
        }
        return implode(' ', $lines);
    }

    /**
     * The cohort most of a group's members belong to; the newest wins a tie, so
     * one student's membership of last year's cohort does not name the class.
     *
     * @param int $groupid
     * @return int|null
     */
    public static function cohort_for_group(int $groupid): ?int {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT c.id, COUNT(cm.id) AS members
               FROM {cohort_members} cm
               JOIN {cohort} c ON c.id = cm.cohortid AND c.name <> :staffcohort
               JOIN {groups_members} gm ON gm.userid = cm.userid
              WHERE gm.groupid = :gid
           GROUP BY c.id
           ORDER BY COUNT(cm.id) DESC, c.id DESC",
            ['gid' => $groupid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()],
            0,
            1
        );
        return $rows ? (int) reset($rows)->id : null;
    }

    /**
     * Two shifts of one group share a register; neither may rewrite it for the other.
     *
     * @param int $registerid
     * @param int $classid
     * @return bool
     */
    private static function shared_with_other_class(int $registerid, int $classid): bool {
        global $DB;
        return $DB->record_exists_select(
            'local_meetinghouse_hub_classes',
            "attendanceid = :att AND id <> :id AND status = 'active'",
            ['att' => $registerid, 'id' => $classid]
        );
    }

    /**
     * The register's sessions become the shift's timeslots.
     *
     * @param int $registerid
     * @param array $timeslots
     */
    private static function write_sessions(int $registerid, array $timeslots): void {
        global $DB;
        $DB->delete_records('mhattendance_sessions', ['instanceid' => $registerid]);
        $number = 1;
        foreach ($timeslots as $slot) {
            $DB->insert_record('mhattendance_sessions', (object) ['instanceid' => $registerid,
                'sessionnumber' => $number++, 'starttime' => $slot->starttime, 'endtime' => $slot->endtime]);
        }
    }
}
