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

use local_meetinghouse_core\cefr_mapper as gse_scale;

/**
 * Progress across sittings: per student and per cohort, with change verdicts.
 *
 * A change counts only when it reaches 1.96 times the combined standard error
 * of the two results (about 10 GSE points with 51 items each); anything
 * smaller is within measurement error. The verdict code is pure so the
 * simulation harness checks the same rule.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class progress {
    /**
     * Verdict between two results. Pure.
     *
     * Callers pass the actual estimates (raw_gse), past the reporting ceiling
     * too: the ceiling caps what candidates are shown, and staff need a gain
     * into Above B2 to read as a gain.
     *
     * @param float $gse1 earlier GSE
     * @param float $se1 earlier standard error in GSE points
     * @param float $gse2 later GSE
     * @param float $se2 later standard error in GSE points
     * @return array change, limit, verdict (gain, drop, within)
     */
    public static function verdict(float $gse1, float $se1, float $gse2, float $se2): array {
        $change = round($gse2 - $gse1, 1);
        $limit = round(1.96 * sqrt($se1 * $se1 + $se2 * $se2), 1);
        if ($change >= $limit) {
            $verdict = 'gain';
        } else if ($change <= -$limit) {
            $verdict = 'drop';
        } else {
            $verdict = 'within';
        }
        return ['change' => $change, 'limit' => $limit, 'verdict' => $verdict];
    }

    /**
     * Completed attempts of a user in every CAT Quiz of a course, oldest first,
     * each with its level and the change from the previous one.
     *
     * @param int $userid
     * @param int $courseid
     * @return \stdClass[]
     */
    public static function user_rows(int $userid, int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT a.*, cq.name AS quizname, cq.reportceiling, cq.course AS courseid
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.userid = :userid AND cq.course = :courseid AND a.status = 'completed'
           ORDER BY a.timefinished ASC, a.id ASC",
            ['userid' => $userid, 'courseid' => $courseid]
        );
        $out = [];
        $prev = null;
        foreach ($rows as $a) {
            $r = self::row($a);
            if ($prev) {
                $v = self::verdict($prev->raw_gse, $prev->segse, $r->raw_gse, $r->segse);
                $r->change = $v['change'];
                $r->limit = $v['limit'];
                $r->verdict = $v['verdict'];
            } else {
                $r->change = null;
                $r->limit = null;
                $r->verdict = null;
            }
            $out[] = $r;
            $prev = $r;
        }
        return $out;
    }

    /**
     * One progress row from an attempt joined to its activity.
     *
     * @param \stdClass $a
     * @return \stdClass
     */
    protected static function row(\stdClass $a): \stdClass {
        $theta = (float) $a->currenttheta;
        $se = (float) $a->currentse;
        $level = gse_scale::gse_to_level((float) $a->gselevel, $a->reportceiling ?? null);
        $raw = 50.0 + 10.0 * $theta;
        $rawgse = !empty($level['above']) ? round(max(10.0, min(90.0, $raw)), 1) : (float) $a->gselevel;
        $est = gse_scale::gse_to_level($rawgse);
        return (object) [
            'attemptid'   => (int) $a->id,
            'userid'      => (int) $a->userid,
            'catquizid'   => (int) $a->catquizid,
            'quizname'    => (string) ($a->quizname ?? ''),
            'timefinished' => (int) ($a->timefinished ?: $a->timemodified),
            'purpose'     => (string) ($a->purpose ?? ''),
            'gse'         => (float) $a->gselevel,
            // Below the ceiling the stored GSE is the estimate itself, from the unrounded theta;
            // rebuilding it from the four-decimal theta in the table can differ by 0.1.
            'raw_gse'     => $rawgse,
            'gse_lower'   => round(max(10.0, $raw - 19.6 * $se), 1),
            'gse_upper'   => round(min(90.0, $raw + 19.6 * $se), 1),
            'segse'       => round(10.0 * $se, 2),
            'cefr'        => $level['band'] ?? null,
            'cefr_sub'    => $level['label'] ?? null,
            'above'       => !empty($level['above']),
            'rank'        => gse_scale::rank($level['label'] ?? null),
            // Staff pages read the estimate's own level past the ceiling (ruling N1).
            'est_cefr'    => $est['band'] ?? null,
            'est_sub'     => $est['label'] ?? null,
            'est_rank'    => gse_scale::rank($est['label'] ?? null),
            'answered'    => (int) $a->itemsadministered,
            'effortlevel' => (string) ($a->effortlevel ?? ''),
            'effortflags' => (string) ($a->effortflags ?? ''),
            'calibrated'  => (int) ($a->calibrated ?? 0),
        ];
    }

    /**
     * One row per student of a cohort (or of the whole course when the cohort
     * is 0): entry (first labeled entry, else first), latest (last labeled
     * exit, else latest), change and verdict.
     *
     * @param int $cohortid 0 for every student with an attempt in the course
     * @param int $courseid
     * @return array rows (\stdClass[]), summary (gains, within, drops, median)
     */
    public static function cohort_rows(int $cohortid, int $courseid): array {
        global $DB;
        $params = ['courseid' => $courseid];
        $join = '';
        if ($cohortid > 0) {
            $join = 'JOIN {cohort_members} cm ON cm.userid = a.userid AND cm.cohortid = :cohortid';
            $params['cohortid'] = $cohortid;
        }
        $attempts = $DB->get_records_sql(
            "SELECT a.*, cq.name AS quizname, cq.reportceiling
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
               $join
              WHERE cq.course = :courseid AND a.status = 'completed'
           ORDER BY a.userid, a.timefinished ASC, a.id ASC",
            $params
        );
        $byuser = [];
        foreach ($attempts as $a) {
            $byuser[(int) $a->userid][] = self::row($a);
        }
        $rows = [];
        $summary = ['gains' => 0, 'within' => 0, 'drops' => 0, 'median' => null];
        $changes = [];
        foreach ($byuser as $userid => $list) {
            $entry = $list[0];
            foreach ($list as $r) {
                if ($r->purpose === 'entry') {
                    $entry = $r;
                    break;
                }
            }
            $latest = end($list);
            for ($i = count($list) - 1; $i >= 0; $i--) {
                if ($list[$i]->purpose === 'exit') {
                    $latest = $list[$i];
                    break;
                }
            }
            $row = (object) ['userid' => $userid, 'entry' => $entry, 'latest' => $latest,
                'sittings' => count($list), 'change' => null, 'levelchange' => null,
                'verdict' => null, 'days' => null];
            if ($latest->attemptid !== $entry->attemptid) {
                $v = self::verdict($entry->raw_gse, $entry->segse, $latest->raw_gse, $latest->segse);
                $row->change = $v['change'];
                $row->limit = $v['limit'];
                $row->verdict = $v['verdict'];
                $row->levelchange = $latest->est_rank - $entry->est_rank;
                $row->days = (int) round(($latest->timefinished - $entry->timefinished) / DAYSECS);
                $changes[] = $v['change'];
                $key = ['gain' => 'gains', 'drop' => 'drops', 'within' => 'within'][$v['verdict']];
                $summary[$key]++;
            }
            $rows[] = $row;
        }
        $summary['median'] = irt\stopping_rule::median($changes);
        return ['rows' => $rows, 'summary' => $summary];
    }
}
