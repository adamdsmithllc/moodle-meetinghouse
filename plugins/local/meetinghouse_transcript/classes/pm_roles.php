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
 * The six pm_ roles: one definition, read by the install and by the re-sync.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * The six pm_ roles: one definition, read by the install and by the re-sync.
 *
 * create_role() copies nothing from the archetype, while Moodle adds every
 * later capability to all roles of that archetype. So a role installed once
 * goes its own way: a fresh site holds only what is listed here, and an older
 * site holds whatever arrived since, prohibit lists or not. drift() names the
 * difference and sync() closes it, so the two kinds of site can be made equal.
 */
class pm_roles {
    /**
     * Rights a school role no longer holds at the system context. Each one
     * reached every school's students through stock pages (grade overview by
     * user id), and no suite page reads them.
     */
    private const RETIRED_SYSTEM_RIGHTS = ['moodle/grade:viewall', 'moodle/site:viewreports'];

    /**
     * Role setup's former-student role, the default for the Transcript setting
     * that names one. No archetype: a count of a class must never take it for
     * a student's role, and later student rights must not reach it.
     */
    public const FORMER_STUDENT = 'pm_formerstudent';

    /**
     * Role definitions keyed by short name.
     *
     * Names and descriptions come from the language pack in the language of
     * whoever installs the roles, since create_role() stores them as text.
     *
     * @return array
     */
    public static function definitions(): array {
        return [
            'pm_student' => [
                'name' => get_string('role_pm_student_name', 'local_meetinghouse_transcript'),
                'shortname' => 'pm_student',
                'description' => get_string('role_pm_student_desc', 'local_meetinghouse_transcript'),
                'archetype' => 'student',
                'assignable' => [CONTEXT_COURSE, CONTEXT_COURSECAT, CONTEXT_SYSTEM],
                'allow' => [
                    'mod/mhattendance:view',
                    'local/meetinghouse_transcript:viewown',
                    'local/meetinghouse_transcript:reportownextexam',
                    'local/meetinghouse_transcript:reportabsence',
                    'local/meetinghouse_transcript:requestinfochange',
                    'local/meetinghouse_transcript:viewexamreview_student',
                    'mod/mhcat:view',
                    'mod/mhcat:attempt',
                    'mod/mhgradebook:view',
                ],
                'prohibit' => [
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:logbehavior',
                    'mod/mhattendance:managetypes',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:viewall',
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/user:viewalldetails',
                ],
            ],
            'pm_teacher' => [
                'name' => get_string('role_pm_teacher_name', 'local_meetinghouse_transcript'),
                'shortname' => 'pm_teacher',
                'description' => get_string('role_pm_teacher_desc', 'local_meetinghouse_transcript'),
                'archetype' => 'teacher',
                'assignable' => [CONTEXT_COURSE, CONTEXT_COURSECAT],
                'allow' => [
                    'mod/mhattendance:view',
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:logbehavior',
                    'mod/mhattendance:viewall',
                    'mod/mhcat:view',
                    'mod/mhcat:viewallresults',
                    'mod/mhgradebook:view',
                    'mod/mhgradebook:viewgrades',
                    'local/meetinghouse_transcript:enterexamgrades',
                    'local/meetinghouse_transcript:giveclassratings',
                    'local/meetinghouse_transcript:schedulemakeups',
                    'local/meetinghouse_transcript:viewexamgrades',
                    'local/meetinghouse_transcript:viewexamreview_teacher',
                    'local/meetinghouse_hub:viewclasses',
                    'local/meetinghouse_hub:viewown',
                    'local/meetinghouse_hub:editavailability',
                    'local/meetinghouse_hub:submitpd',
                    'local/meetinghouse_core:viewdivisions',
                    'block/meetinghouse_teacher:myaddinstance',
                    'moodle/grade:viewall',
                    'moodle/user:viewdetails',
                    'moodle/course:viewparticipants',
                ],
                'prohibit' => [
                    'mod/mhattendance:managetypes',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:viewall',
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/role:assign',
                    'enrol/manual:enrol',
                    'enrol/manual:unenrol',
                ],
            ],
            'pm_coordinator' => [
                'name' => get_string('role_pm_coordinator_name', 'local_meetinghouse_transcript'),
                'shortname' => 'pm_coordinator',
                'description' => get_string('role_pm_coordinator_desc', 'local_meetinghouse_transcript'),
                'archetype' => 'teacher',
                'assignable' => [CONTEXT_COURSE, CONTEXT_COURSECAT, CONTEXT_SYSTEM],
                'retired' => self::RETIRED_SYSTEM_RIGHTS,
                'allow' => [
                    'block/meetinghouse_coordinator:myaddinstance',
                    'mod/mhattendance:view',
                    'mod/mhgradebook:view',
                    'mod/mhgradebook:viewgrades',
                    'mod/mhgradebook:viewallgroups',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:viewall',
                    'local/meetinghouse_transcript:viewown',
                    'local/meetinghouse_transcript:manageabsences',
                    'local/meetinghouse_transcript:enterexamgrades',
                    'local/meetinghouse_transcript:schedulemakeups',
                    'local/meetinghouse_transcript:unlockexamgrades',
                    'local/meetinghouse_transcript:releaseexamgrades',
                    'local/meetinghouse_transcript:viewexamgrades',
                    'local/meetinghouse_transcript:viewexamreview_teacher',
                    'local/meetinghouse_transcript:viewexamreview_coordinator',
                    'local/meetinghouse_transcript:viewcohortreports',
                    'moodle/user:viewdetails',
                    'moodle/user:viewalldetails',
                    'moodle/course:view',
                    'moodle/course:viewparticipants',
                    'local/meetinghouse_transcript:viewextexams',
                    'local/meetinghouse_transcript:manageextexams',
                    'local/meetinghouse_transcript:verifyextexamcenter',
                ],
                'prohibit' => [
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:logbehavior',
                    'mod/mhattendance:managetypes',
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:manageexamschemes',
                    'local/meetinghouse_transcript:viewexamreview_admin',
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/grade:import',
                    'moodle/user:create',
                    'moodle/user:update',
                    'moodle/user:delete',
                    'moodle/role:assign',
                    'moodle/backup:backupcourse',
                    'moodle/restore:restorecourse',
                    'enrol/manual:enrol',
                    'enrol/manual:unenrol',
                ],
            ],
            'pm_client' => [
                'name' => get_string('role_pm_client_name', 'local_meetinghouse_transcript'),
                'shortname' => 'pm_client',
                'description' => get_string('role_pm_client_desc', 'local_meetinghouse_transcript'),
                'archetype' => 'teacher',
                'assignable' => [CONTEXT_SYSTEM],
                'retired' => self::RETIRED_SYSTEM_RIGHTS,
                'allow' => [
                    'block/meetinghouse_coordinator:myaddinstance',
                    'mod/mhattendance:view',
                    'mod/mhgradebook:view',
                    'mod/mhgradebook:viewgrades',
                    'mod/mhgradebook:viewallgroups',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:viewclientreport',
                    'local/meetinghouse_transcript:viewall',
                    'local/meetinghouse_transcript:viewown',
                    'local/meetinghouse_transcript:viewexamgrades',
                    'local/meetinghouse_transcript:viewexamreview_teacher',
                    'local/meetinghouse_transcript:viewexamreview_coordinator',
                    'local/meetinghouse_transcript:viewcohortreports',
                    'moodle/user:viewdetails',
                    'moodle/user:viewalldetails',
                    'moodle/course:view',
                    'moodle/course:viewparticipants',
                    'local/meetinghouse_transcript:viewextexams',
                ],
                'prohibit' => [
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:logbehavior',
                    'mod/mhattendance:managetypes',
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:manageabsences',
                    'local/meetinghouse_transcript:enterexamgrades',
                    'local/meetinghouse_transcript:unlockexamgrades',
                    'local/meetinghouse_transcript:releaseexamgrades',
                    'local/meetinghouse_transcript:manageexamschemes',
                    'local/meetinghouse_transcript:viewexamreview_admin',
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/user:create',
                    'moodle/user:update',
                    'moodle/user:delete',
                    'moodle/role:assign',
                    'enrol/manual:enrol',
                    'enrol/manual:unenrol',
                ],
            ],
            'pm_leadteacher' => [
                'name' => get_string('role_pm_leadteacher_name', 'local_meetinghouse_transcript'),
                'shortname' => 'pm_leadteacher',
                'description' => get_string('role_pm_leadteacher_desc', 'local_meetinghouse_transcript'),
                'archetype' => 'teacher',
                'assignable' => [CONTEXT_SYSTEM],
                'retired' => self::RETIRED_SYSTEM_RIGHTS,
                'allow' => [
                    'block/meetinghouse_leadteacher:myaddinstance',
                    'mod/mhattendance:view',
                    'mod/mhattendance:viewall',
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:markexcused',
                    'mod/mhattendance:audit',
                    'mod/mhattendance:logbehavior',
                    'mod/mhgradebook:view',
                    'mod/mhgradebook:viewgrades',
                    'mod/mhgradebook:viewallgroups',
                    'local/meetinghouse_hub:reviewattendancerequests',
                    'local/meetinghouse_hub:viewclasses',
                    'local/meetinghouse_hub:viewown',
                    'local/meetinghouse_hub:editavailability',
                    'local/meetinghouse_hub:submitpd',
                    'local/meetinghouse_transcript:viewown',
                    'local/meetinghouse_transcript:viewall',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:manageabsences',
                    'local/meetinghouse_transcript:reviewinfochange',
                    'local/meetinghouse_transcript:resetstudentpassword',
                    'local/meetinghouse_transcript:enterexamgrades',
                    'local/meetinghouse_transcript:schedulemakeups',
                    'local/meetinghouse_transcript:unlockexamgrades',
                    'local/meetinghouse_transcript:releaseexamgrades',
                    'local/meetinghouse_transcript:viewexamgrades',
                    'local/meetinghouse_transcript:manageexamschedule',
                    'local/meetinghouse_transcript:manageexamsettings',
                    'local/meetinghouse_transcript:viewexamreview_teacher',
                    'local/meetinghouse_transcript:viewexamreview_coordinator',
                    'local/meetinghouse_transcript:viewcohortreports',
                    // The lead teacher arranges the exams, so they can look at a paper the exam preview
                    // lock closes to other teachers.
                    'mod/quiz:preview',
                    'moodle/user:viewdetails',
                    'moodle/user:viewalldetails',
                    'moodle/site:accessallgroups',
                    'moodle/course:view',
                    'moodle/course:viewparticipants',
                    'moodle/course:ignoreavailabilityrestrictions',
                    'local/meetinghouse_transcript:viewextexams',
                ],
                'prohibit' => [
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:manageexamschemes',
                    'local/meetinghouse_transcript:viewexamreview_admin',
                    'local/meetinghouse_transcript:dismissstudent',
                    'local/meetinghouse_hub:manage',
                    'local/meetinghouse_hub:manageschedule',
                    'local/meetinghouse_hub:reviewpd',
                    'mod/mhattendance:managetypes',
                    'moodle/course:delete',
                    'moodle/user:create',
                    'moodle/user:update',
                    'moodle/user:delete',
                    'moodle/site:config',
                ],
                // PREVENT, not PROHIBIT: a lead teacher also holds editingteacher
                // in their own courses. PROHIBIT is absolute and would strip those
                // course-level rights; PREVENT denies them everywhere this role
                // reaches while letting the course-context editingteacher allow win
                // in the lead teacher's own classes.
                'prevent' => [
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/grade:import',
                    'moodle/role:assign',
                    'moodle/backup:backupcourse',
                    'moodle/restore:restorecourse',
                    'enrol/manual:enrol',
                    'enrol/manual:unenrol',
                ],
            ],
            self::FORMER_STUDENT => [
                'name' => get_string('role_pm_formerstudent_name', 'local_meetinghouse_transcript'),
                'shortname' => self::FORMER_STUDENT,
                'description' => get_string('role_pm_formerstudent_desc', 'local_meetinghouse_transcript'),
                'archetype' => '',
                'assignable' => [CONTEXT_COURSE],
                'allow' => [
                    'mod/mhattendance:view',
                    'local/meetinghouse_transcript:viewown',
                    'local/meetinghouse_transcript:viewexamreview_student',
                    'mod/mhcat:view',
                    'mod/mhgradebook:view',
                ],
                'prohibit' => [
                    'mod/mhattendance:takeattendance',
                    'mod/mhattendance:logbehavior',
                    'mod/mhattendance:managetypes',
                    'local/meetinghouse_transcript:generate',
                    'local/meetinghouse_transcript:manage',
                    'local/meetinghouse_transcript:viewall',
                    'moodle/course:update',
                    'moodle/course:manageactivities',
                    'moodle/grade:edit',
                    'moodle/grade:manage',
                    'moodle/user:viewalldetails',
                ],
            ],
        ];
    }

    /**
     * What differs between a role on this site and its definition.
     *
     * Rights outside the suite are the site's own business, so an unlisted one
     * is reported only if it is retired; an unlisted suite right is inherited
     * drift and goes.
     *
     * @param string $shortname
     * @return array capability => [held, wanted], where 0 means not set
     */
    public static function drift(string $shortname): array {
        global $DB;

        $def = self::definitions()[$shortname] ?? null;
        $roleid = $DB->get_field('role', 'id', ['shortname' => $shortname]);
        if (!$def || !$roleid) {
            return [];
        }

        $wanted = [];
        foreach (['allow' => CAP_ALLOW, 'prevent' => CAP_PREVENT, 'prohibit' => CAP_PROHIBIT] as $key => $permission) {
            foreach (($def[$key] ?? []) as $cap) {
                if ($DB->record_exists('capabilities', ['name' => $cap])) {
                    $wanted[$cap] = $permission;
                }
            }
        }
        $held = $DB->get_records_menu(
            'role_capabilities',
            ['roleid' => $roleid, 'contextid' => \context_system::instance()->id],
            '',
            'capability, permission'
        );

        $drift = [];
        foreach ($wanted as $cap => $permission) {
            if ((int) ($held[$cap] ?? 0) !== $permission) {
                $drift[$cap] = [(int) ($held[$cap] ?? 0), $permission];
            }
        }
        foreach ($held as $cap => $permission) {
            $issuite = preg_match('#^(local/meetinghouse_|block/meetinghouse_|mod/mh)#', $cap);
            if (!isset($wanted[$cap]) && ($issuite || in_array($cap, $def['retired'] ?? [], true))) {
                $drift[$cap] = [(int) $permission, 0];
            }
        }
        return $drift;
    }

    /**
     * Bring an installed role back to its definition.
     *
     * @param string $shortname
     * @return int Number of rights changed.
     */
    public static function sync(string $shortname): int {
        global $DB;

        $drift = self::drift($shortname);
        if (!$drift) {
            return 0;
        }
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => $shortname], MUST_EXIST);
        $contextid = \context_system::instance()->id;
        foreach ($drift as $cap => [, $wanted]) {
            if ($wanted === 0) {
                unassign_capability($cap, $roleid, $contextid);
            } else {
                assign_capability($cap, $wanted, $roleid, $contextid, true);
            }
        }
        accesslib_clear_role_cache($roleid);
        return count($drift);
    }
}
