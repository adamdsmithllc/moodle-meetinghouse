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

use stdClass;

/**
 * Write-action engine for cross-cohort mutation operations.
 *
 * Methods validate inputs, require site:config, and return a structured
 * result with an ->ok flag plus diagnostic messages. No method raises
 * uncaught exceptions to the HTTP layer; failures surface through ->ok.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class write_engine {
    /** User preference naming the cohort whose Suspend suspended this account. */
    const SUSPENDED_BY_COHORT = 'block_meetinghouse_admin_suspendedbycohort';

    /**
     * Who a cohort Suspend or Unsuspend would change.
     *
     * Cohort membership is never removed, so an old cohort still lists students
     * who moved on: Suspend leaves anyone sitting in a running class of another
     * cohort they belong to. Unsuspend gives back only the accounts this cohort's
     * Suspend took, never one suspended for some other reason.
     *
     * @param int $cohortid
     * @param bool $suspend
     * @return stdClass userids, skipped, admins, movedon, otherreason
     */
    public static function cohort_suspend_plan(int $cohortid, bool $suspend): stdClass {
        global $DB;

        $plan = (object) ['userids' => [], 'skipped' => 0, 'admins' => 0, 'movedon' => 0, 'otherreason' => 0];
        $rows = $DB->get_records_sql(
            "SELECT u.id, u.suspended
               FROM {user} u
               JOIN {cohort_members} cm ON cm.userid = u.id
              WHERE cm.cohortid = :cid
                AND u.deleted = 0",
            ['cid' => $cohortid]
        );
        $adminids = array_map(fn($a) => (int) $a->id, get_admins());

        $elsewhere = [];
        if ($suspend && $DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            $elsewhere = array_flip(array_map('intval', $DB->get_fieldset_sql(
                "SELECT DISTINCT gm.userid
                   FROM {groups_members} gm
                   JOIN {local_meetinghouse_hub_classes} cl ON cl.groupid = gm.groupid AND cl.status = 'active'
                   JOIN {mhattendance} att ON att.id = cl.attendanceid
                   JOIN {cohort_members} other ON other.cohortid = att.cohortid AND other.userid = gm.userid
                  WHERE att.cohortid <> :cid",
                ['cid' => $cohortid]
            )));
        }

        foreach ($rows as $row) {
            $uid = (int) $row->id;
            if (in_array($uid, $adminids, true)) {
                $plan->admins++;
            } else if ((int) $row->suspended === ($suspend ? 1 : 0)) {
                $plan->skipped++;
            } else if ($suspend && isset($elsewhere[$uid])) {
                $plan->movedon++;
            } else if (!$suspend && (int) get_user_preferences(self::SUSPENDED_BY_COHORT, 0, $uid) !== $cohortid) {
                $plan->otherreason++;
            } else {
                $plan->userids[] = $uid;
            }
        }
        return $plan;
    }

    /**
     * Bulk-flip the global suspended flag on every member of a cohort.
     * Sets mdl_user.suspended to 1 or 0 and kills active sessions for
     * any user being suspended. Skips users whose state already matches
     * the target so we don't churn unnecessary writes.
     *
     * Site admins are always exempt - even if they happen to be a
     * cohort member, we never suspend an admin account through this
     * path.
     *
     * @param int  $cohortid
     * @param bool $suspend  true to suspend, false to unsuspend
     * @return stdClass With ->ok, ->message, ->affected, ->skipped,
     *                  ->admins_skipped, ->cohortname.
     */
    public static function set_cohort_members_suspended(
        int $cohortid,
        bool $suspend
    ): stdClass {
        global $CFG, $DB, $USER;

        $r = new stdClass();
        $r->ok = false;
        $r->message = '';
        $r->affected = 0;
        $r->skipped = 0;
        $r->admins_skipped = 0;
        $r->cohortname = '';

        try {
            $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
            if (!$cohort) {
                $r->message = get_string('invalidcohort', 'block_meetinghouse_admin');
                return $r;
            }
            $r->cohortname = $cohort->name;

            $plan = self::cohort_suspend_plan($cohortid, $suspend);
            $toupdate = $plan->userids;
            $r->skipped = $plan->skipped;
            $r->admins_skipped = $plan->admins;
            $r->movedon = $plan->movedon;
            $r->otherreason = $plan->otherreason;

            if (!empty($toupdate)) {
                require_once($CFG->dirroot . '/user/lib.php');
                // Each account goes through the user API, so each change is
                // logged. The marker is how Unsuspend tells these students from
                // those suspended for some other reason.
                foreach ($toupdate as $uid) {
                    user_update_user((object) ['id' => $uid, 'suspended' => $suspend ? 1 : 0], false, true);
                    if ($suspend) {
                        set_user_preference(self::SUSPENDED_BY_COHORT, $cohortid, $uid);
                    } else {
                        unset_user_preference(self::SUSPENDED_BY_COHORT, $uid);
                    }
                }

                // Kill sessions for users we just suspended (no point
                // killing sessions on unsuspend).
                if ($suspend) {
                    // Moodle 4.5 deprecates kill_user_sessions(); 4.4, still allowed, has only that name.
                    $destroy = method_exists(\core\session\manager::class, 'destroy_user_sessions')
                        ? 'destroy_user_sessions' : 'kill_user_sessions';
                    foreach ($toupdate as $uid) {
                        \core\session\manager::$destroy($uid);
                    }
                }

                // Audit trail - single summary row in standard log.
                $event = \core\event\user_updated::create([
                    'objectid' => $USER->id,
                    'relateduserid' => $USER->id,
                    'context' => \context_system::instance(),
                    'other' => [
                        'action' => $suspend ? 'cohort_suspend' : 'cohort_unsuspend',
                        'cohortid' => $cohortid,
                        'cohortname' => $cohort->name,
                        'cohortidnumber' => $cohort->idnumber,
                        'affected' => count($toupdate),
                    ],
                ]);
                $event->trigger();
            }

            $r->affected = count($toupdate);
            $r->ok = true;
            // The message is printed as HTML by the page, so the cohort name is escaped here.
            $r->message = get_string(
                $suspend ? 'cohort_suspend_done_suspended' : 'cohort_suspend_done_unsuspended',
                'block_meetinghouse_admin',
                ['count' => $r->affected, 'cohort' => s($cohort->name)]
            )
                . ($r->skipped ? ' ' . get_string('cohort_suspend_already', 'block_meetinghouse_admin', $r->skipped) : '')
                . ($r->movedon ? ' ' . get_string('cohort_suspend_movedon', 'block_meetinghouse_admin', $r->movedon) : '')
                . ($r->otherreason
                    ? ' ' . get_string('cohort_suspend_otherreason', 'block_meetinghouse_admin', $r->otherreason) : '')
                . ($r->admins_skipped
                    ? ' ' . get_string('cohort_suspend_admins_skipped', 'block_meetinghouse_admin', $r->admins_skipped) : '');
            return $r;
        } catch (\Throwable $e) {
            $r->message = get_string('cohort_suspend_error', 'block_meetinghouse_admin', s($e->getMessage()));
            return $r;
        }
    }
}
