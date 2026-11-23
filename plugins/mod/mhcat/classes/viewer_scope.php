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

namespace mod_mhcat;

/**
 * Who the viewer may see in an activity's results.
 *
 * The report, progress, attempt detail, effort list, dashboard and calibration
 * export all answer from here so they cannot drift apart.
 *
 * A site admin sees everyone. Anyone else sees people enrolled in the course,
 * only their own groups under separate groups, and only their school's
 * students. A viewer in no school sees nobody, unless separate groups already
 * hold them to their own group: that is how a language center's coordinator,
 * who belongs to no school, sees their own candidates on the shared placement
 * course and nobody else's.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class viewer_scope {
    /**
     * SQL restricting a user id column to the people the viewer may see.
     *
     * @param \stdClass $cm Course module
     * @param \context_module $context
     * @param string $usercol Column holding the user id, e.g. "a.userid"
     * @return array [string $sql, array $params]
     */
    public static function sql(\stdClass $cm, \context_module $context, string $usercol): array {
        global $DB, $USER;
        if (is_siteadmin()) {
            return ['1=1', []];
        }
        [$esql, $params] = get_enrolled_sql($context, '', 0, false);
        $sql = "$usercol IN ($esql)";
        $bygroup = groups_get_activity_groupmode($cm) == SEPARATEGROUPS
            && !has_capability('moodle/site:accessallgroups', $context);
        if ($bygroup) {
            $groups = groups_get_all_groups($cm->course, $USER->id, $cm->groupingid);
            if (!$groups) {
                return ['1=0', []];
            }
            [$gin, $gparams] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'vsg');
            $sql .= " AND EXISTS (SELECT 1 FROM {groups_members} vsgm
                                   WHERE vsgm.userid = $usercol AND vsgm.groupid $gin)";
            $params += $gparams;
        }
        $scope = '\\local_meetinghouse_transcript\\school_scope';
        if (class_exists($scope) && $scope::is_scoped() && ($scope::context()->has_tenant() || !$bygroup)) {
            [$ssql, $sparams] = $scope::user_in_sql($usercol, 'vss');
            // An empty fragment means no school filter applies; appending it would leave a dangling AND.
            if ($ssql !== '') {
                $sql .= " AND $ssql";
                $params += $sparams;
            }
        }
        return [$sql, $params];
    }
}
