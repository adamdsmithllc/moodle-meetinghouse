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

namespace local_meetinghouse_core;

/**
 * The day a teacher's schedule row is read on.
 *
 * A row of the hub's weekly schedule (local_meetinghouse_hub_schedule) runs from
 * effectivefrom to effectiveto, both the midnight of a day: effectiveto is the
 * midnight of the row's LAST day, and the row is in force through all of that
 * day. Null or 0 means open-ended. Every plugin that asks whether a row is in
 * force today asks here, so a row reads the same on every page on its last day.
 *
 * The days are the site's: a date field read with strtotime() lands on the
 * server timezone's midnight, so that is the midnight every reader compares
 * with, whatever timezone the person reading has set.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
final class schedule_day {
    /**
     * Midnight, in the server timezone, of the day holding this time.
     *
     * @param int $time
     * @return int
     */
    public static function midnight(int $time): int {
        return usergetmidnight($time, \core_date::get_server_timezone());
    }

    /**
     * Midnight of today in the server timezone.
     *
     * @return int
     */
    public static function today(): int {
        return self::midnight(time());
    }

    /**
     * Midnight of the day before the given day.
     *
     * @param int $day a midnight
     * @return int
     */
    public static function day_before(int $day): int {
        return self::midnight($day - (DAYSECS / 2));
    }

    /**
     * Midnight of the day a number of days from a day, whatever clock change lies between.
     *
     * @param int $day a midnight
     * @param int $days days to move, negative for earlier
     * @return int
     */
    public static function plus_days(int $day, int $days): int {
        return self::midnight($day + $days * DAYSECS + (DAYSECS / 2));
    }

    /**
     * A stored day as text, in the server timezone it is kept in, so it names
     * the same day to everyone whatever timezone they have set. For schedule
     * entry dates, cover dates, leave dates and class dates.
     *
     * @param int $time a day's midnight (or any time on it)
     * @param string $format a strftime format; '' for the site's default date and time
     * @param bool $fixday false keeps the leading zero of days 1 to 9 (a date field needs it)
     * @return string
     */
    public static function format(int $time, string $format = '', bool $fixday = true): string {
        return userdate($time, $format, \core_date::get_server_timezone(), $fixday);
    }

    /**
     * SQL that is true when a row is in force on a day, by its effectiveto
     * column alone (the caller tests effectivefrom where it needs to).
     *
     * @param string $column the effectiveto column, with its table alias
     * @param int|null $day midnight of the day; null means today
     * @param string $param parameter name, unique within the query
     * @return array [sql, params]
     */
    public static function live_sql(string $column, ?int $day = null, string $param = 'mhlivetoday'): array {
        $sql = "($column IS NULL OR $column = 0 OR $column >= :$param)";
        return [$sql, [$param => $day ?? self::today()]];
    }

    /**
     * Whether a row with this effectiveto is in force on a day.
     *
     * @param int|null $effectiveto
     * @param int|null $day midnight of the day; null means today
     * @return bool
     */
    public static function in_force(?int $effectiveto, ?int $day = null): bool {
        return empty($effectiveto) || $effectiveto >= ($day ?? self::today());
    }
}
