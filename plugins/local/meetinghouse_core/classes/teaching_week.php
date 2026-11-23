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
 * The days of the week on which classes are taught.
 *
 * Every plugin reads the teaching week from here: the hub's schedule and hours,
 * the days a new attendance register is given, and the transcript plugin's
 * wizard, weekly digest and program schedule. A site sets it once in the core
 * setting teachingweek; left empty, it follows the site calendar's weekend.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class teaching_week {
    /** @var string What every site taught before the setting existed: Sunday to Thursday. */
    public const LEGACY = '0,1,2,3,4';

    /**
     * Teaching days as PHP weekday numbers (0 = Sunday to 6 = Saturday), ascending.
     *
     * @return int[] never empty
     */
    public static function days(): array {
        global $CFG;
        $days = [];
        foreach (explode(',', (string) get_config('local_meetinghouse_core', 'teachingweek')) as $d) {
            $d = trim($d);
            if ($d !== '' && ctype_digit($d) && (int) $d <= 6) {
                $days[(int) $d] = (int) $d;
            }
        }
        if (!$days) {
            // No choice made: teach on the days the site calendar does not count as weekend.
            $weekend = isset($CFG->calendar_weekend) ? (int) $CFG->calendar_weekend : 65;
            for ($d = 0; $d <= 6; $d++) {
                if (!($weekend & (1 << $d))) {
                    $days[$d] = $d;
                }
            }
        }
        if (!$days) {
            $days = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5];
        }
        ksort($days);
        return array_values($days);
    }

    /**
     * Teaching days as the comma list an attendance register stores in days_of_week.
     *
     * @return string for example '0,1,2,3,4'
     */
    public static function csv(): string {
        return implode(',', self::days());
    }

    /**
     * Whether classes are taught on this weekday.
     *
     * @param int $dow 0 = Sunday to 6 = Saturday
     * @return bool
     */
    public static function includes(int $dow): bool {
        return in_array($dow, self::days(), true);
    }

    /**
     * The first teaching day of the week. A week may wrap past Saturday
     * (Saturday to Wednesday), so it is the day that follows the longest break.
     *
     * @return int 0 = Sunday to 6 = Saturday
     */
    public static function first_day(): int {
        $days = self::days();
        $first = $days[0];
        $longest = -1;
        foreach ($days as $i => $d) {
            $prev = $days[($i - 1 + count($days)) % count($days)];
            $gap = ($d - $prev + 7) % 7;
            if (count($days) === 1) {
                $gap = 7;
            }
            if ($gap > $longest) {
                $longest = $gap;
                $first = $d;
            }
        }
        return $first;
    }

    /**
     * The last teaching day of the week, counted from first_day().
     *
     * @return int 0 = Sunday to 6 = Saturday
     */
    public static function last_day(): int {
        $days = self::days();
        $first = self::first_day();
        $last = $first;
        $far = -1;
        foreach ($days as $d) {
            $offset = ($d - $first + 7) % 7;
            if ($offset > $far) {
                $far = $offset;
                $last = $d;
            }
        }
        return $last;
    }
}
