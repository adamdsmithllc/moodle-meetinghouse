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

namespace mod_mhcat\irt;

/**
 * Stopping rule: the six checks made before every item is served.
 *
 * Order: time expired, time guard, quotas met, standard error target, maximum
 * items (one-pool activities only), nothing left. The guard never serves a
 * question the candidate is unlikely to finish: it needs 1.25 times the
 * candidate's own median time on the strand that is due, plus ten seconds,
 * because the strand rule keeps the strands level and an early stop then
 * costs at most one item of any strand.
 *
 * Pure computation: no database access.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class stopping_rule {
    /** Assumed time on a question before two of the candidate's own exist. */
    public const GUARD_DEFAULT = 90.0;

    /**
     * Median of a list of numbers, or null when empty.
     *
     * @param float[] $values
     * @return float|null
     */
    public static function median(array $values): ?float {
        $n = count($values);
        if ($n === 0) {
            return null;
        }
        sort($values);
        $mid = intdiv($n, 2);
        return $n % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2.0;
    }

    /**
     * Seconds the guard needs left before serving an item.
     *
     * @param float[] $times Candidate's own seconds on the due strand.
     * @return float
     */
    public static function guard_seconds(array $times): float {
        $e = count($times) >= 2 ? self::median($times) : self::GUARD_DEFAULT;
        return 1.25 * $e + 10.0;
    }

    /**
     * Decide whether the sitting stops.
     *
     * @param array $s timelimit (s), deadline, now, guardtimes (float[]), single_pool,
     *     quotas_met, sethreshold, se, answered, minitems, shares_met, maxitems, nothing_left.
     * @return array ['stop' => bool, 'reason' => string|null]
     */
    public static function check(array $s): array {
        $timed = (int) ($s['timelimit'] ?? 0) > 0;
        $now = (int) ($s['now'] ?? time());
        $deadline = (int) ($s['deadline'] ?? 0);
        if ($timed && $now >= $deadline) {
            return ['stop' => true, 'reason' => 'time_expired'];
        }
        if (
            $timed && empty($s['nothing_left']) && empty($s['quotas_met'])
                && ($deadline - $now) < self::guard_seconds($s['guardtimes'] ?? [])
        ) {
            return ['stop' => true, 'reason' => 'time_guard'];
        }
        if (empty($s['single_pool']) && !empty($s['quotas_met'])) {
            return ['stop' => true, 'reason' => 'quota_met'];
        }
        $th = (float) ($s['sethreshold'] ?? 0);
        if (
            $th > 0 && (int) ($s['answered'] ?? 0) > 0 && (float) ($s['se'] ?? 99) <= $th
                && (int) ($s['answered'] ?? 0) >= (int) ($s['minitems'] ?? 0)
                && !empty($s['shares_met'])
        ) {
            return ['stop' => true, 'reason' => 'se_threshold'];
        }
        if (!empty($s['single_pool']) && (int) ($s['answered'] ?? 0) >= (int) ($s['maxitems'] ?? 0)) {
            return ['stop' => true, 'reason' => 'max_items'];
        }
        if (!empty($s['nothing_left'])) {
            return ['stop' => true, 'reason' => 'pool_exhausted'];
        }
        return ['stop' => false, 'reason' => null];
    }
}
