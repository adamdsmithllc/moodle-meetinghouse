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
 * Content balancing across strands by a deficit rule.
 *
 * Before each item every strand still below its quota and still holding an
 * eligible item gets deficit = quota * (n + 1) / Q - answered, and the largest
 * deficit is due; ties go to the strand typed first. A deficit rule rather than
 * a weighted information score guarantees the content mix exactly, so any stop
 * (clock, guard, abandonment) leaves the strands within one item of their share.
 *
 * Pure computation: no database access.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class strand_balancer {
    /** @var int[] Strand code => quota, in typed order. */
    private array $quotas;

    /**
     * Constructor.
     *
     * @param int[] $quotas Strand code => quota, in typed order.
     */
    public function __construct(array $quotas) {
        $this->quotas = $quotas;
    }

    /**
     * Quotas with every exhausted strand capped at what it has answered.
     *
     * @param int[] $answered Strand code => answered so far.
     * @param bool[] $available Strand code => whether an eligible item remains.
     * @return int[]
     */
    public function effective_quotas(array $answered, array $available): array {
        $out = [];
        foreach ($this->quotas as $code => $quota) {
            $done = (int) ($answered[$code] ?? 0);
            $out[$code] = empty($available[$code]) ? min($quota, $done) : $quota;
        }
        return $out;
    }

    /**
     * The strand due next, or null when nothing is due.
     *
     * @param int[] $answered Strand code => answered so far.
     * @param bool[] $available Strand code => whether an eligible item remains.
     * @return string|null
     */
    public function due(array $answered, array $available): ?string {
        $quotas = $this->effective_quotas($answered, $available);
        $total = array_sum($quotas);
        if ($total <= 0) {
            return null;
        }
        $n = 0;
        foreach ($this->quotas as $code => $q) {
            $n += (int) ($answered[$code] ?? 0);
        }
        $best = null;
        $bestdeficit = -INF;
        foreach ($quotas as $code => $quota) {
            $done = (int) ($answered[$code] ?? 0);
            if ($done >= $quota || empty($available[$code])) {
                continue;
            }
            $deficit = $quota * ($n + 1) / $total - $done;
            // Strictly greater keeps the first typed strand on a tie.
            if ($deficit > $bestdeficit + 1e-9) {
                $best = $code;
                $bestdeficit = $deficit;
            }
        }
        return $best;
    }

    /**
     * Whether every strand has reached its quota.
     *
     * @param int[] $answered
     * @return bool
     */
    public function quotas_met(array $answered): bool {
        foreach ($this->quotas as $code => $quota) {
            if ((int) ($answered[$code] ?? 0) < $quota) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether every strand holds at least its share of $n answers, for the
     * standard error stop (a strand counts once it is at its share rounded down).
     *
     * @param int[] $answered
     * @return bool
     */
    public function shares_met(array $answered): bool {
        $total = array_sum($this->quotas);
        if ($total <= 0) {
            return true;
        }
        $n = 0;
        foreach ($this->quotas as $code => $q) {
            $n += (int) ($answered[$code] ?? 0);
        }
        foreach ($this->quotas as $code => $quota) {
            if ((int) ($answered[$code] ?? 0) < floor($quota * $n / $total)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Sum of the quotas.
     *
     * @return int
     */
    public function total(): int {
        return (int) array_sum($this->quotas);
    }
}
