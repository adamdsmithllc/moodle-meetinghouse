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

namespace block_meetinghouse_admin\local;

use local_meetinghouse_transcript\promotion_engine;
use stdClass;
use moodle_exception;

/**
 * Bulk enrolment engine: enrols every member of a cohort into a course.
 *
 * Bulk enrolment engine: enrol every member of a cohort into a course
 * via the manual enrolment plugin, optionally adding them to a course
 * group at the same time.
 *
 * Has a preview/execute split so the UI can show what would happen
 * before committing, and so a future WS endpoint can call either side
 * without duplicating logic.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class bulk_enrol_engine {
    /** Marker value for "no group". */
    public const GROUP_NONE = 0;

    /** Marker value for "create a new group with the supplied name". */
    public const GROUP_NEW = -1;

    /**
     * Inspect what would happen without writing anything. Returns a
     * structured report the UI can render and the user can confirm.
     *
     * @param int      $cohortid       Source cohort.
     * @param int      $courseid       Destination course.
     * @param int      $roleid         Role to assign on enrolment.
     * @param int      $groupid        GROUP_NONE, GROUP_NEW, or an
     *                                 existing group ID in $courseid.
     * @param string   $newgroupname   Required if $groupid === GROUP_NEW.
     * @return stdClass With:
     *   - ok               (bool)
     *   - errors           (string[])
     *   - warnings         (string[])
     *   - cohort           (stdClass)
     *   - course           (stdClass)
     *   - role             (stdClass)
     *   - group_action     ('none'|'use_existing'|'create')
     *   - group_target     (stdClass|null)  Existing group, or null.
     *   - members          (int)            Total cohort members.
     *   - will_enrol       (int)            Members not yet enrolled.
     *   - already_enrolled (int)            Members already enrolled.
     *   - will_add_to_group(int)            Will be added to group.
     *   - already_in_group (int)            Already in target group.
     *   - users            (array of stdClass with id, fullname, status)
     */
    public static function preview(
        int $cohortid,
        int $courseid,
        int $roleid,
        int $groupid = self::GROUP_NONE,
        string $newgroupname = ''
    ): stdClass {
        global $DB;

        $r = self::base_result();

        // Resolve and validate inputs.
        $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
        if (!$cohort) {
            $r->errors[] = get_string('be_err_cohort_missing', 'block_meetinghouse_admin');
            return $r;
        }
        $r->cohort = $cohort;

        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || (int) $course->id === SITEID) {
            $r->errors[] = get_string('be_err_course_missing', 'block_meetinghouse_admin');
            return $r;
        }
        $r->course = $course;

        $role = $DB->get_record('role', ['id' => $roleid]);
        if (!$role) {
            $r->errors[] = get_string('be_err_role_missing', 'block_meetinghouse_admin');
            return $r;
        }
        $r->role = $role;

        // Group plan.
        $newgroupname = trim($newgroupname);
        if ($groupid === self::GROUP_NEW) {
            if ($newgroupname === '') {
                $r->errors[] = get_string('be_err_group_name_required', 'block_meetinghouse_admin');
                return $r;
            }
            // Conflict with existing group of the same name? Treat
            // that as "use the existing one" rather than blocking, but
            // warn so the user can change their mind.
            $existing = $DB->get_record(
                'groups',
                ['courseid' => $courseid, 'name' => $newgroupname]
            );
            if ($existing) {
                $r->group_action = 'use_existing';
                $r->group_target = $existing;
                $r->warnings[] = get_string(
                    'be_warn_group_name_conflict',
                    'block_meetinghouse_admin',
                    s($newgroupname)
                );
            } else {
                $r->group_action = 'create';
                $r->group_target = (object) [
                    'id'   => 0,
                    'name' => $newgroupname,
                ];
            }
        } else if ($groupid > 0) {
            $existing = $DB->get_record(
                'groups',
                ['id' => $groupid, 'courseid' => $courseid]
            );
            if (!$existing) {
                $r->errors[] = get_string('be_err_group_missing', 'block_meetinghouse_admin');
                return $r;
            }
            $r->group_action = 'use_existing';
            $r->group_target = $existing;
        } else {
            $r->group_action = 'none';
            $r->group_target = null;
        }

        // Membership analysis.
        $members = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.email, u.suspended
               FROM {cohort_members} cm
               JOIN {user} u ON u.id = cm.userid
              WHERE cm.cohortid = :cid
                AND u.deleted = 0
           ORDER BY u.firstname ASC, u.lastname ASC",
            ['cid' => $cohortid]
        );
        $r->members = count($members);

        if ($r->members === 0) {
            $r->warnings[] = get_string('be_warn_cohort_empty', 'block_meetinghouse_admin');
            $r->ok = empty($r->errors);
            return $r;
        }

        // Manual enrolment instance must exist on the course. If it
        // doesn't, execute() will create it; flag it so the user knows
        // a new enrolment method will be added.
        $manual = $DB->get_record(
            'enrol',
            ['courseid' => $courseid, 'enrol' => 'manual']
        );
        if (!$manual) {
            $r->warnings[] = get_string(
                'be_warn_will_create_manual_enrol',
                'block_meetinghouse_admin'
            );
        }

        // Per-member enrolment + group membership status.
        $coursectx = \context_course::instance($courseid);
        $closed = [];
        foreach ($members as $u) {
            $alreadyenrolled = is_enrolled($coursectx, $u, '', false);
            $alreadyingroup  = false;
            if (
                $r->group_action === 'use_existing'
                && $r->group_target && (int) $r->group_target->id > 0
            ) {
                $alreadyingroup = (bool) groups_is_member(
                    (int) $r->group_target->id,
                    (int) $u->id
                );
            }

            if ($alreadyenrolled) {
                $r->already_enrolled++;
            } else {
                $r->will_enrol++;
            }
            if ($r->group_action !== 'none') {
                if ($alreadyingroup) {
                    $r->already_in_group++;
                } else {
                    $r->will_add_to_group++;
                }
            }

            $row = new stdClass();
            $row->id        = (int) $u->id;
            $row->firstname = $u->firstname;
            $row->lastname  = $u->lastname;
            $row->fullname  = trim($u->firstname . ' ' . $u->lastname);
            $row->email     = $u->email;
            $row->suspended = (bool) $u->suspended;
            $row->already_enrolled = $alreadyenrolled;
            $row->already_in_group = $alreadyingroup;
            $r->users[] = $row;

            if ($alreadyenrolled && promotion_engine::is_suspended((int) $u->id, $courseid)) {
                $closed[] = s($row->fullname);
            }

            if ($u->suspended) {
                $r->warnings[] = get_string(
                    'be_warn_user_suspended',
                    'block_meetinghouse_admin',
                    s($row->fullname)
                );
            }
        }

        // The page takes the whole cohort, and a suspended enrollment may be a
        // student somebody set to Former: they are named, not let back in.
        if ($closed) {
            $r->warnings[] = get_string(
                'be_warn_enrolment_suspended',
                'block_meetinghouse_admin',
                implode(', ', $closed)
            );
        }

        $r->ok = empty($r->errors);
        return $r;
    }

    /**
     * Commit the enrolment + group assignment. Wraps the work in a
     * delegated transaction so partial failure rolls back cleanly.
     *
     * Same parameters as preview(). Returns the same shape, with the
     * counts reflecting what was actually written.
     *
     * @param int    $cohortid
     * @param int    $courseid
     * @param int    $roleid
     * @param int    $groupid
     * @param string $newgroupname
     * @return stdClass
     */
    public static function execute(
        int $cohortid,
        int $courseid,
        int $roleid,
        int $groupid = self::GROUP_NONE,
        string $newgroupname = ''
    ): stdClass {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->libdir  . '/enrollib.php');

        // Run the preview first - identical validation, plus we
        // consult the same data for per-member status.
        $plan = self::preview($cohortid, $courseid, $roleid, $groupid, $newgroupname);
        if (!$plan->ok) {
            return $plan;
        }
        if ($plan->members === 0) {
            // Nothing to do; preview already added the warning.
            return $plan;
        }

        // Reset the action counters - we'll recount based on what
        // the writes actually accomplish.
        $plan->will_enrol         = 0;
        $plan->already_enrolled   = 0;
        $plan->will_add_to_group  = 0;
        $plan->already_in_group   = 0;

        try {
            $tx = $DB->start_delegated_transaction();

            // Resolve / create the manual enrolment instance.
            $manual = $DB->get_record(
                'enrol',
                ['courseid' => $courseid, 'enrol' => 'manual']
            );
            $plugin = enrol_get_plugin('manual');
            if (!$plugin) {
                throw new moodle_exception(
                    'manualenrolunavailable',
                    'block_meetinghouse_admin'
                );
            }
            if (!$manual) {
                $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
                $plugin->add_default_instance($course);
                $manual = $DB->get_record(
                    'enrol',
                    ['courseid' => $courseid, 'enrol' => 'manual'],
                    '*',
                    MUST_EXIST
                );
            }
            // Manual enrolment instance must be enabled, otherwise
            // enrol_user() silently no-ops.
            if ((int) $manual->status !== ENROL_INSTANCE_ENABLED) {
                $plugin->update_status($manual, ENROL_INSTANCE_ENABLED);
                $manual = $DB->get_record('enrol', ['id' => $manual->id], '*', MUST_EXIST);
            }

            // Resolve / create the destination group.
            $targetgroupid = 0;
            if ($plan->group_action === 'create') {
                $gdata = (object) [
                    'courseid'          => $courseid,
                    'name'              => $plan->group_target->name,
                    'description'       => '',
                    'descriptionformat' => FORMAT_PLAIN,
                ];
                $newid = groups_create_group($gdata);
                if (!$newid) {
                    throw new moodle_exception(
                        'be_err_group_create_failed',
                        'block_meetinghouse_admin'
                    );
                }
                $targetgroupid = (int) $newid;
                $plan->group_target = $DB->get_record(
                    'groups',
                    ['id' => $targetgroupid],
                    '*',
                    MUST_EXIST
                );
                $plan->group_action = 'use_existing';   // From this point on it exists.
            } else if ($plan->group_action === 'use_existing') {
                $targetgroupid = (int) $plan->group_target->id;
            }

            // Per-member enrol + group add.
            $coursectx = \context_course::instance($courseid);
            foreach ($plan->users as $u) {
                $userrec = $DB->get_record(
                    'user',
                    ['id' => $u->id, 'deleted' => 0],
                    'id, firstname, lastname'
                );
                if (!$userrec) {
                    $plan->errors[] = get_string(
                        'be_err_user_vanished',
                        'block_meetinghouse_admin',
                        s($u->fullname)
                    );
                    continue;
                }

                if (is_enrolled($coursectx, $userrec, '', false)) {
                    $plan->already_enrolled++;
                } else {
                    $plugin->enrol_user(
                        $manual,
                        (int) $userrec->id,
                        (int) $roleid,
                        0,
                        0,
                        ENROL_USER_ACTIVE
                    );
                    $plan->will_enrol++;
                }

                if ($targetgroupid > 0) {
                    if (groups_is_member($targetgroupid, (int) $userrec->id)) {
                        $plan->already_in_group++;
                    } else {
                        if (groups_add_member($targetgroupid, (int) $userrec->id)) {
                            $plan->will_add_to_group++;
                        } else {
                            $plan->errors[] = get_string(
                                'be_err_group_add_failed',
                                'block_meetinghouse_admin',
                                s(trim($userrec->firstname . ' ' . $userrec->lastname))
                            );
                        }
                    }
                }
            }

            $tx->allow_commit();
        } catch (\Throwable $e) {
            $plan->ok = false;
            // The page prints errors as HTML, and an exception message can carry stored text.
            $plan->errors[] = s($e->getMessage());
            return $plan;
        }

        $plan->ok = empty($plan->errors);
        return $plan;
    }

    /**
     * Initialise an empty result object so every code path returns
     * the same shape.
     */
    private static function base_result(): stdClass {
        $r = new stdClass();
        $r->ok                = false;
        $r->errors            = [];
        $r->warnings          = [];
        $r->cohort            = null;
        $r->course            = null;
        $r->role              = null;
        $r->group_action      = 'none';
        $r->group_target      = null;
        $r->members           = 0;
        $r->will_enrol        = 0;
        $r->already_enrolled  = 0;
        $r->will_add_to_group = 0;
        $r->already_in_group  = 0;
        $r->users             = [];
        return $r;
    }
}
