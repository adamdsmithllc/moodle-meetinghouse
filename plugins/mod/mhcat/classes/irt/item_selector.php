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
 * Item selection: eligibility, maximum Fisher information, randomesque pick.
 *
 * Eligible items are active, in the due strand, inside the pool limit, not
 * served in this attempt, from a passage not yet used in this attempt, and not
 * answered by the user in an earlier attempt (that last filter is dropped for
 * the current pick when it would leave fewer than k items). Among them the top
 * k by information at the current estimate are kept and one is drawn at random
 * so candidates do not all see the same questions.
 *
 * Pure computation: no database access.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class item_selector {
    /**
     * The GSE an item stands for: its tag when present, else from b.
     *
     * @param object $item
     * @return float
     */
    public static function item_gse(object $item): float {
        if (isset($item->gse) && $item->gse !== null && $item->gse !== '') {
            return (float) $item->gse;
        }
        return 50.0 + 10.0 * (float) $item->difficulty;
    }

    /**
     * Items a sitting may take next.
     *
     * @param object[] $items Item rows (id, questionid, status, strand, passagekey, gse, difficulty...).
     * @param array $opts strand (?string, null for one pool), served (id => true),
     *     passages (key => true), earlier (questionid => true), poolmaxgse (?float), k (int).
     * @return object[] Eligible items keyed as given.
     */
    public static function eligible(array $items, array $opts): array {
        $strand = $opts['strand'] ?? null;
        $served = $opts['served'] ?? [];
        $passages = $opts['passages'] ?? [];
        $earlier = $opts['earlier'] ?? [];
        $poolmax = $opts['poolmaxgse'] ?? null;
        $k = max(1, (int) ($opts['k'] ?? 5));

        $fresh = [];
        $seen = [];
        foreach ($items as $key => $item) {
            if ((int) $item->status !== 1 || isset($served[$item->id])) {
                continue;
            }
            if ($strand !== null && (string) $item->strand !== $strand) {
                continue;
            }
            if (!empty($item->passagekey) && isset($passages[$item->passagekey])) {
                continue;
            }
            if ($poolmax !== null && self::item_gse($item) > $poolmax + 1e-9) {
                continue;
            }
            if (isset($earlier[$item->questionid])) {
                $seen[$key] = $item;
            } else {
                $fresh[$key] = $item;
            }
        }
        if (count($fresh) >= $k || empty($seen)) {
            return $fresh;
        }
        return $fresh + $seen;
    }

    /**
     * Pick one item from the top k by information at theta.
     *
     * @param float $theta Current estimate.
     * @param object[] $eligible Output of eligible().
     * @param int $k Randomization pool size.
     * @param callable|null $rng fn(int $n): int in 0..n-1; random_int when null.
     * @return object|null A copy of the item with info_at_selection set.
     */
    public function select(float $theta, array $eligible, int $k = 5, ?callable $rng = null): ?object {
        if (empty($eligible)) {
            return null;
        }
        $info = [];
        $byid = [];
        foreach ($eligible as $item) {
            $info[$item->id] = model_3pl::information(
                $theta,
                (float) $item->discrimination,
                (float) $item->difficulty,
                (float) $item->guessing
            );
            $byid[$item->id] = $item;
        }
        // Ties broken by id so the same seed gives the same sitting.
        uksort($info, function ($x, $y) use ($info) {
            return ($info[$y] <=> $info[$x]) ?: ($x <=> $y);
        });
        $pool = array_slice(array_keys($info), 0, max(1, $k));
        $n = count($pool);
        $pick = $rng ? (int) $rng($n) : random_int(0, $n - 1);
        $id = $pool[max(0, min($n - 1, $pick))];
        $chosen = clone $byid[$id];
        $chosen->info_at_selection = $info[$id];
        return $chosen;
    }
}
