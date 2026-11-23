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
 * Shared math for the teaching-hour system.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * Shared math for the teaching-hour system. Encapsulates:
 *   - Teaching hour conversion (50 wall-clock minutes = 1 teaching hour unless the setting says otherwise).
 *   - Mock-combo detection: which (courseid, groupid) pairs correspond to
 *     mock classes that should be excluded from hour calculations,
 *     cascading through class/building/client/cohort flags.
 *   - Per-teacher breakdown into core, OT, deficit given iscore labels.
 */
class hours {
    /** Contracted teaching hours a week while the contracthours setting is empty. */
    const CONTRACT_HOURS = 20;

    /** Minutes in a teaching hour while the teachinghourminutes setting is empty. */
    const HOUR_MINUTES = 50;

    /**
     * Teaching hours a week every teacher is contracted for, from the
     * contracthours setting.
     *
     * @return float
     */
    public static function contract_hours(): float {
        $value = get_config('local_meetinghouse_hub', 'contracthours');
        return ($value === false || (float) $value <= 0) ? (float) self::CONTRACT_HOURS : (float) $value;
    }

    /**
     * Wall-clock minutes that make one teaching hour, from the
     * teachinghourminutes setting.
     *
     * @return float
     */
    public static function hour_minutes(): float {
        $value = get_config('local_meetinghouse_hub', 'teachinghourminutes');
        return ($value === false || (float) $value <= 0) ? (float) self::HOUR_MINUTES : (float) $value;
    }

    /**
     * Convert an HH:MM start and HH:MM end into teaching hours at the
     * configured rate. Returns 0 if either string is unparseable or the
     * range is non-positive.
     *
     * @param string $starttime HH:MM
     * @param string $endtime HH:MM
     * @return float
     */
    public static function slot_to_hours(string $starttime, string $endtime): float {
        $start = strtotime('2026-01-01 ' . $starttime);
        $end   = strtotime('2026-01-01 ' . $endtime);
        if (!$start || !$end || $end <= $start) {
            return 0.0;
        }
        return ($end - $start) / 60.0 / self::hour_minutes();
    }

    /**
     * Set of "courseid-groupid" strings that should be treated as mock
     * and excluded from hour calculations.
     *
     * A combo is mock if any one of:
     *   - its matching class row has ismock=1
     *   - its matching class's building has ismock=1
     *   - its group's cohort is tagged in local_meetinghouse_hub_cohort_mock
     *   - its group's cohort is linked via local_meetinghouse_hub_programs to
     *     a client with ismock=1
     *
     * Computed once and cached in memory for the request.
     *
     * @return array<string,bool>  'courseid-groupid' => true
     */
    public static function mock_combos(): array {
        global $DB;
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $dbman = $DB->get_manager();
        $out = [];

        // Helper: iterate a recordset and add each row's combo key.
        // Using get_recordset_sql instead of get_records_sql because
        // we don't need a keyed array, and get_records_sql warns when
        // the first selected column has duplicate values (which is
        // expected here - many rows can share a courseid).
        $add = function (string $sql, array $params = []) use ($DB, &$out) {
            $rs = $DB->get_recordset_sql($sql, $params);
            foreach ($rs as $r) {
                $out[$r->courseid . '-' . $r->groupid] = true;
            }
            $rs->close();
        };

        // Direct class-level mock.
        if ($dbman->table_exists('local_meetinghouse_hub_classes')) {
            $add("SELECT courseid, groupid FROM {local_meetinghouse_hub_classes}
                  WHERE ismock = 1");
        }

        // Building-level mock cascades through any class that uses it.
        if ($dbman->table_exists('local_meetinghouse_hub_buildings')) {
            $add("SELECT cl.courseid, cl.groupid
                   FROM {local_meetinghouse_hub_classes} cl
                   JOIN {local_meetinghouse_hub_buildings} b ON b.id = cl.buildingid
                  WHERE b.ismock = 1");
        }

        // Cohort-level mock: any class whose group is in a cohort that's
        // tagged mock. Using a DISTINCT since a group can pull in many
        // cohort members.
        if ($dbman->table_exists('local_meetinghouse_hub_cohort_mock')) {
            $add("SELECT DISTINCT cl.courseid, cl.groupid
                   FROM {local_meetinghouse_hub_classes} cl
                   JOIN {groups_members} gm ON gm.groupid = cl.groupid
                   JOIN {cohort_members} cm ON cm.userid = gm.userid
                   JOIN {local_meetinghouse_hub_cohort_mock} cmock
                        ON cmock.cohortid = cm.cohortid");
        }

        // Client-level mock via programs.clientid -> programs.cohortid ->
        // cohort_members -> groups_members -> class.groupid.
        if (
            $dbman->table_exists('local_meetinghouse_hub_clients')
            && $dbman->table_exists('local_meetinghouse_hub_programs')
        ) {
            $add("SELECT DISTINCT cl.courseid, cl.groupid
                   FROM {local_meetinghouse_hub_classes} cl
                   JOIN {groups_members} gm ON gm.groupid = cl.groupid
                   JOIN {cohort_members} cm ON cm.userid = gm.userid
                   JOIN {local_meetinghouse_hub_programs} p
                        ON p.cohortid = cm.cohortid
                   JOIN {local_meetinghouse_hub_clients} cli ON cli.id = p.clientid
                  WHERE cli.ismock = 1");
        }

        $cache = $out;
        return $out;
    }

    /**
     * True if a schedule row is mock (excluded from hours).
     *
     * @param \stdClass $sc Schedule row
     * @return bool
     */
    public static function is_schedule_mock(\stdClass $sc): bool {
        if (empty($sc->courseid) || empty($sc->groupid)) {
            return false;
        }
        $combos = self::mock_combos();
        return isset($combos[$sc->courseid . '-' . $sc->groupid]);
    }

    /**
     * Break a teacher's recurring schedule into core / OT / deficit / total,
     * all in teaching hours at the configured rate.
     *
     * Input must be an array of stdClass rows with fields:
     *   courseid, groupid, iscore, starttime, endtime
     * (typically from a JOIN of local_meetinghouse_hub_schedule and
     * local_meetinghouse_hub_timeslots).
     *
     * Returns an associative array:
     *   total      float   total non-mock scheduled hours
     *   core       float   sum where iscore=1 (non-mock)
     *   ot_gross   float   total - core
     *   deficit    float   max(0, contract_hours() - core)
     *   ot_payable float   ot_gross - deficit (when deficit > 0, the first
     *                      'deficit' OT hours fill the contract gap before
     *                      any OT becomes payable)
     *   mock       float   hours filtered out by mock rules (surfaced for
     *                      display, not part of totals)
     *
     * @param \stdClass[] $rows Schedule rows
     * @return array
     */
    public static function breakdown(array $rows): array {
        $total = $core = $mock = 0.0;
        foreach ($rows as $sc) {
            $h = self::slot_to_hours($sc->starttime, $sc->endtime);
            if (self::is_schedule_mock($sc)) {
                $mock += $h;
                continue;
            }
            $total += $h;
            if (!empty($sc->iscore)) {
                $core += $h;
            }
        }
        $otgross = max(0.0, $total - $core);
        $deficit = max(0.0, self::contract_hours() - $core);
        $otpayable = max(0.0, $otgross - $deficit);
        return [
            'total' => $total,
            'core' => $core,
            'ot_gross' => $otgross,
            'deficit' => $deficit,
            'ot_payable' => $otpayable,
            'mock' => $mock,
        ];
    }
}
