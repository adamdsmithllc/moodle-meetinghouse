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
 * The roster's On Leave status as approved leave sets it.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The roster's On Leave status as approved leave sets it.
 *
 * An approval or the daily task puts a teacher On Leave for a leave that
 * covers the day, and remembers that it was the leave that did so; the task
 * turns the status back to Active only for teachers it remembers, once no
 * approved leave covers the day. A status set by hand on the roster is never
 * remembered here, so it stays until someone changes it by hand. The memory
 * is one plugin setting holding the user ids, which needs no table.
 */
class leave_status {
    /** Plugin setting that holds the ids of the teachers whose On Leave came from a leave. */
    const SETTING = 'onleave_from_leave';

    /**
     * Put an active teacher On Leave for an approved leave.
     *
     * @param int $userid
     * @return bool True when the status changed.
     */
    public static function set_onleave(int $userid): bool {
        global $DB;
        $roster = $DB->get_record('local_meetinghouse_hub_roster', ['userid' => $userid]);
        if (!$roster || $roster->status !== 'active') {
            return false;
        }
        $DB->update_record(
            'local_meetinghouse_hub_roster',
            (object) ['id' => $roster->id, 'status' => 'onleave', 'timemodified' => time()]
        );
        self::save(self::tracked() + [$userid => true]);
        return true;
    }

    /**
     * Back to Active once the leave is over, for a teacher put On Leave by a leave.
     *
     * @param int $userid
     * @return bool True when the status changed.
     */
    public static function set_active(int $userid): bool {
        global $DB;
        if (!self::set_by_leave($userid)) {
            return false;
        }
        $roster = $DB->get_record('local_meetinghouse_hub_roster', ['userid' => $userid]);
        if ($roster && $roster->status === 'onleave') {
            $DB->update_record(
                'local_meetinghouse_hub_roster',
                (object) ['id' => $roster->id, 'status' => 'active', 'timemodified' => time()]
            );
        }
        self::forget($userid);
        return (bool) $roster;
    }

    /**
     * Whether this teacher's current On Leave came from a leave, not a hand.
     *
     * @param int $userid
     * @return bool
     */
    public static function set_by_leave(int $userid): bool {
        return isset(self::tracked()[$userid]);
    }

    /**
     * Drop the memory of a teacher, after a hand changed their status.
     *
     * @param int $userid
     */
    public static function forget(int $userid): void {
        $ids = self::tracked();
        unset($ids[$userid]);
        self::save($ids);
    }

    /**
     * Teachers whose On Leave status came from a leave.
     *
     * @return array<int,bool> userid => true
     */
    private static function tracked(): array {
        $raw = (string) get_config('local_meetinghouse_hub', self::SETTING);
        return array_fill_keys(array_filter(array_map('intval', explode(',', $raw))), true);
    }

    /**
     * Store the teachers whose On Leave status came from a leave.
     *
     * @param bool[] $ids userid => true
     * @return void
     */
    private static function save(array $ids): void {
        set_config(self::SETTING, implode(',', array_keys($ids)), 'local_meetinghouse_hub');
    }
}
