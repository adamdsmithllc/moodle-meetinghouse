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
 * AJAX endpoint for the hub pages: groups for a course and cohort, and related lookups.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manageschedule', context_system::instance());

$action = required_param('action', PARAM_ALPHA);

header('Content-Type: application/json');

// Schools are kept apart here as on the pages that call this script: a
// cohort id from another school answers like one that does not exist, and
// without a cohort a school member only gets groups that hold a student of
// their own school.
$scope = \local_meetinghouse_hub\school_scope::for_user();

if ($action === 'getgroups') {
    $courseid = required_param('courseid', PARAM_INT);
    $cohortid = optional_param('cohortid', 0, PARAM_INT);

    if ($cohortid && !$scope->can_see_cohort($cohortid)) {
        $groups = [];
    } else if ($cohortid) {
        // Groups holding this cohort's students, plus groups no student has
        // joined yet in a course that takes this cohort: a class is usually
        // created before its students arrive (the same rule classes.php applies
        // when the class is saved).
        $sql = "SELECT g.id, g.name
                  FROM {groups} g
                 WHERE g.courseid = :courseid
                   AND (EXISTS (SELECT 1
                                  FROM {groups_members} gm
                                  JOIN {cohort_members} cm ON cm.userid = gm.userid AND cm.cohortid = :cohortid
                                 WHERE gm.groupid = g.id)
                        OR (NOT EXISTS (SELECT 1
                                          FROM {groups_members} gm2
                                          JOIN {cohort_members} cm2 ON cm2.userid = gm2.userid
                                          JOIN {cohort} c2 ON c2.id = cm2.cohortid AND c2.name <> :staffcohort
                                         WHERE gm2.groupid = g.id)
                            AND (EXISTS (SELECT 1
                                           FROM {enrol} en
                                          WHERE en.courseid = g.courseid AND en.enrol = 'cohort'
                                                AND en.customint1 = :cohortid2)
                                 OR EXISTS (SELECT 1
                                              FROM {user_enrolments} ue
                                              JOIN {enrol} en2 ON en2.id = ue.enrolid
                                              JOIN {cohort_members} cm3 ON cm3.userid = ue.userid
                                                                       AND cm3.cohortid = :cohortid3
                                             WHERE en2.courseid = g.courseid))))
              ORDER BY g.name ASC";
        $groups = $DB->get_records_sql($sql, ['courseid' => $courseid, 'cohortid' => $cohortid,
            'cohortid2' => $cohortid, 'cohortid3' => $cohortid,
            'staffcohort' => \local_meetinghouse_core\staff_cohort::name()]);
    } else if ($scope->sees_all()) {
        $groups = groups_get_all_groups($courseid, 0, 0, 'g.id, g.name');
    } else {
        [$scopesql, $scopeparams] = $scope->class_sql('g.id');
        $groups = $DB->get_records_sql(
            "SELECT g.id, g.name FROM {groups} g WHERE g.courseid = :courseid AND $scopesql ORDER BY g.name ASC",
            ['courseid' => $courseid] + $scopeparams
        );
    }

    $result = [];
    foreach ($groups as $g) {
        $result[] = ['id' => $g->id, 'name' => $g->name];
    }
    echo json_encode($result);
    die();
}

if ($action === 'getcohortcourses') {
    $cohortid = required_param('cohortid', PARAM_INT);
    $cohort = $scope->can_see_cohort($cohortid) ? $DB->get_record('cohort', ['id' => $cohortid]) : null;

    $courses = [];
    if ($cohort) {
        // 1. Courses with cohort enrolment for this cohort.
        $sql = "SELECT DISTINCT c.id, c.fullname, c.shortname
                  FROM {course} c
                  JOIN {enrol} e ON e.courseid = c.id AND e.enrol = 'cohort' AND e.customint1 = :cohortid
                 WHERE c.visible = 1
              ORDER BY c.shortname ASC";
        $courses = $DB->get_records_sql($sql, ['cohortid' => $cohortid]);

        // 2. Also find courses matching cohort name or idnumber in shortname or fullname.
        $searchterms = [$cohort->name];
        if (!empty($cohort->idnumber)) {
            $searchterms[] = $cohort->idnumber;
        }

        foreach ($searchterms as $term) {
            $escaped = $DB->sql_like_escape($term);
            $like1 = $DB->sql_like('c.shortname', ':s1');
            $like2 = $DB->sql_like('c.fullname', ':s2');
            $sql = "SELECT c.id, c.fullname, c.shortname
                      FROM {course} c
                     WHERE ($like1 OR $like2) AND c.visible = 1 AND c.id != :siteid
                  ORDER BY c.shortname ASC";
            $extra = $DB->get_records_sql($sql, [
                's1' => '%' . $escaped . '%',
                's2' => '%' . $escaped . '%',
                'siteid' => SITEID,
            ]);
            foreach ($extra as $c) {
                $courses[$c->id] = $c;
            }
        }

        // 3. Courses where cohort members are enrolled (most reliable).
        if (empty($courses)) {
            $sql = "SELECT DISTINCT c.id, c.fullname, c.shortname
                      FROM {course} c
                      JOIN {enrol} e ON e.courseid = c.id
                      JOIN {user_enrolments} ue ON ue.enrolid = e.id
                      JOIN {cohort_members} cm ON cm.userid = ue.userid AND cm.cohortid = :cohortid
                     WHERE c.visible = 1 AND c.id != :siteid
                  GROUP BY c.id, c.fullname, c.shortname
                    HAVING COUNT(DISTINCT ue.userid) >= 3
                  ORDER BY c.shortname ASC";
            $courses = $DB->get_records_sql($sql, ['cohortid' => $cohortid, 'siteid' => SITEID]);
        }
    }

    $result = [];
    foreach ($courses as $c) {
        if (\local_meetinghouse_hub\transcript_link::is_transcript_course((int) $c->id)) {
            continue;
        }
        $result[] = ['id' => $c->id, 'name' => $c->shortname . ' - ' . $c->fullname];
    }
    echo json_encode($result);
    die();
}

if ($action === 'getbuildings') {
    $campusid = required_param('campusid', PARAM_INT);
    // A campus of another school answers like one with no buildings.
    $buildings = $scope->can_see_location('campus', $campusid)
        ? $DB->get_records('local_meetinghouse_hub_buildings', ['campusid' => $campusid], 'sortorder ASC') : [];
    $result = [];
    foreach ($buildings as $b) {
        $result[] = ['id' => $b->id, 'name' => $b->name];
    }
    echo json_encode($result);
    die();
}

if ($action === 'getrooms') {
    $buildingid = required_param('buildingid', PARAM_INT);
    $rooms = $scope->can_see_location('building', $buildingid)
        ? $DB->get_records('local_meetinghouse_hub_rooms', ['buildingid' => $buildingid], 'sortorder ASC') : [];
    $result = [];
    foreach ($rooms as $r) {
        $label = $r->name;
        if ($r->floor) {
            $label = get_string('room_withfloor', 'local_meetinghouse_hub', (object) ['room' => $label, 'floor' => $r->floor]);
        }
        if ($r->roomtype && $r->roomtype !== 'classroom') {
            $typekey = 'roomtype_' . $r->roomtype;
            $type = get_string_manager()->string_exists($typekey, 'local_meetinghouse_hub')
                ? get_string($typekey, 'local_meetinghouse_hub') : ucfirst($r->roomtype);
            $label = get_string('room_withtype', 'local_meetinghouse_hub', (object) ['room' => $label, 'type' => $type]);
        }
        $result[] = ['id' => $r->id, 'name' => $label];
    }
    echo json_encode($result);
    die();
}

echo json_encode(['error' => get_string('ajax_unknownaction', 'local_meetinghouse_hub')]);
