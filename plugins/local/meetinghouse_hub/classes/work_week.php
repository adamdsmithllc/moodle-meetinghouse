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
 * The days of the week classes are taught on.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The days of the week classes are taught on, as the hub's pages lay them out.
 *
 * The days themselves are the suite's one teaching week setting, read through
 * \local_meetinghouse_core\teaching_week; this class only names and orders
 * them for the hub's grids. Days are numbered as PHP's date('w') numbers them,
 * 0 for Sunday to 6 for Saturday, which is also how the schedule, availability
 * and register tables store them.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class work_week {
    /** @var string[] Core calendar string keys by day number. */
    private const DAY_KEYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];

    /** @var string[] Core calendar short-name string keys by day number. */
    private const SHORT_KEYS = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];

    /**
     * The teaching days as day numbers, in week order.
     *
     * Week order starts at the teaching week's first day, so a Saturday to
     * Wednesday week reads Saturday first; a week that starts on Sunday is in
     * plain number order.
     *
     * @return int[]
     */
    public static function day_numbers(): array {
        $first = \local_meetinghouse_core\teaching_week::first_day();
        $days = \local_meetinghouse_core\teaching_week::days();
        usort($days, fn(int $a, int $b): int => (($a - $first + 7) % 7) <=> (($b - $first + 7) % 7));
        return $days;
    }

    /**
     * Every day of the week by number, in week order from the teaching week's
     * first day, for grids that show the whole week.
     *
     * @return int[]
     */
    public static function all_day_numbers(): array {
        $first = \local_meetinghouse_core\teaching_week::first_day();
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[] = ($first + $i) % 7;
        }
        return $days;
    }

    /**
     * The teaching days as the comma-separated list a register stores.
     *
     * @return string
     */
    public static function csv(): string {
        return \local_meetinghouse_core\teaching_week::csv();
    }

    /**
     * Every day of the week by number.
     *
     * @return string[] day number => name
     */
    public static function all_days(): array {
        $names = [];
        foreach (self::DAY_KEYS as $day => $key) {
            $names[$day] = get_string($key, 'calendar');
        }
        return $names;
    }

    /**
     * The teaching days with their full names, in week order.
     *
     * @return string[] day number => name
     */
    public static function days(): array {
        $names = [];
        foreach (self::day_numbers() as $day) {
            $names[$day] = get_string(self::DAY_KEYS[$day], 'calendar');
        }
        return $names;
    }

    /**
     * The teaching days with their short names, in week order.
     *
     * @return string[] day number => short name
     */
    public static function short_days(): array {
        $names = [];
        foreach (self::day_numbers() as $day) {
            $names[$day] = get_string(self::SHORT_KEYS[$day], 'calendar');
        }
        return $names;
    }

    /**
     * Midnight of the first teaching day of the week that holds this midnight.
     *
     * @param int $midnight a usergetmidnight() value
     * @return int
     */
    public static function week_start(int $midnight): int {
        $back = ((int) date('w', $midnight) - \local_meetinghouse_core\teaching_week::first_day() + 7) % 7;
        return $midnight - ($back * DAYSECS);
    }
}
