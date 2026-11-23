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
 * The one course role the hub grants a teacher assigned to a class.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The one course role the hub grants a teacher assigned to a class.
 *
 * Assignment (schedule.php) grants it and closeout withdraws it, so both
 * must read it from here: if they disagreed, closeout would either leave
 * the real grant behind or take away a role the hub never gave, such as a
 * coordinator's or a client's.
 *
 * The role is the local_meetinghouse_hub/teachingroleid setting. Left at
 * its default (0), it is the suite's own pm_teacher role, created by the
 * transcript plugin's roles setup page, looked up at the time of use so a
 * site that runs the roles setup after installing the hub needs no second
 * step. There is deliberately no numeric fallback: a stock role id means a
 * different role on every site, so when nothing resolves the hub refuses
 * to assign rather than guess.
 *
 * Only a role with the editingteacher or teacher archetype can be chosen.
 * The rest of the suite recognizes teachers by those archetypes, and
 * closeout treats anyone holding a student-archetype role as a learner, so
 * any other role would leave assigned teachers off their dashboards or
 * counted as students.
 */
class teaching_role {
    /** Short name of the suite role used while the setting is left at its default. */
    public const DEFAULT_SHORTNAME = 'pm_teacher';

    /** Archetypes a configured teaching role must carry. */
    public const ARCHETYPES = ['editingteacher', 'teacher'];

    /**
     * Role id the hub grants and withdraws, or null when none resolves.
     *
     * A configured role that has since been deleted, or whose archetype is
     * not one of ARCHETYPES, resolves to null rather than to the default,
     * so a broken setting is reported instead of silently replaced.
     *
     * @return int|null
     */
    public static function resolve(): ?int {
        global $DB;

        $configured = (int) get_config('local_meetinghouse_hub', 'teachingroleid');
        if ($configured > 0) {
            [$insql, $params] = $DB->get_in_or_equal(self::ARCHETYPES, SQL_PARAMS_NAMED);
            $params['id'] = $configured;
            return $DB->record_exists_select('role', "id = :id AND archetype $insql", $params)
                ? $configured : null;
        }

        $id = $DB->get_field('role', 'id', ['shortname' => self::DEFAULT_SHORTNAME]);
        return $id ? (int) $id : null;
    }

    /**
     * Is this user faculty: on the roster, or holding a teaching role anywhere?
     * staff_access builds the teacher pages' access rule on it.
     *
     * @param int $userid
     * @return bool
     */
    public static function is_teacher(int $userid): bool {
        global $DB;

        if ($DB->record_exists('local_meetinghouse_hub_roster', ['userid' => $userid])) {
            return true;
        }
        return (bool) self::teaching_context_ids($userid);
    }

    /**
     * The contexts in which this user holds a teaching role.
     *
     * @param int $userid
     * @return int[] context ids
     */
    public static function teaching_context_ids(int $userid): array {
        global $DB;

        // By name, not archetype: the coordinator and client roles carry the
        // teacher archetype too, and they are not faculty. The lead teacher
        // role is: its holder files leave and PD like any teacher.
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT ra.contextid
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
              WHERE ra.userid = :userid
                AND (r.shortname IN ('teacher', 'editingteacher', 'pm_leadteacher') OR r.id = :roleid)",
            ['userid' => $userid, 'roleid' => (int) self::resolve()]
        ));
    }
}
