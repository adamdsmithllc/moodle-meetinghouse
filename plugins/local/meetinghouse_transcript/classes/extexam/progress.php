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

namespace local_meetinghouse_transcript\extexam;

use local_meetinghouse_transcript\school_scope;

/**
 * Progress across the program from outside exams taken before, during and after it.
 *
 * Progress across the program: outside exams before, during and after,
 * beside the NELTCAT entry and exit sittings (design 6.2). Staff only;
 * students see their own placement as the sub-level label elsewhere.
 *
 * Above a NELTCAT reporting ceiling staff see the estimate itself as well
 * as the reported label (ruling N1), so changes are counted on the
 * estimate's own level.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class progress {
    /**
     * Completed NELTCAT sittings of one student, oldest first, each with
     * time, purpose (entry, exit, null), label, estimate label, GSE,
     * range and whether it is the entry sitting.
     *
     * @param int $userid
     *
     * @return array[]
     */
    public static function sittings(int $userid): array {
        if (!class_exists('\mod_mhcat\api')) {
            return [];
        }
        $attempts = \mod_mhcat\api::get_completed_attempts($userid);
        $out = [];
        $hasentry = false;
        foreach ($attempts as $a) {
            if (($a->purpose ?? null) === 'entry') {
                $hasentry = true;
            }
        }
        foreach ($attempts as $i => $a) {
            $label = (string)($a->cefr_sub ?? $a->cefrlevel ?? '');
            $estimate = $label;
            if (!empty($a->above) && isset($a->raw_gse) && class_exists('\local_meetinghouse_core\cefr_mapper')) {
                $level = \local_meetinghouse_core\cefr_mapper::gse_to_level($a->raw_gse);
                $estimate = $level['label'] ?? $label;
            }
            $out[] = [
                'id' => (int)$a->id,
                'time' => (int)($a->timefinished ?: $a->timemodified ?: $a->timecreated),
                'purpose' => $a->purpose ?? null,
                'entry' => $hasentry ? (($a->purpose ?? null) === 'entry') : ($i === 0),
                'label' => $label,
                'estimate' => $estimate,
                'gse' => isset($a->raw_gse) ? round((float)$a->raw_gse) : ($a->gse_computed ?? null),
                'range' => $a->range_display ?? null,
                'quizname' => $a->quizname ?? '',
                'courseid' => (int)($a->courseid ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Rank of a placement or sub-level label on the CEFR scale.
     *
     * @param string|null $label
     * @return int|null
     */
    private static function rank(?string $label): ?int {
        if ($label === null || $label === '') {
            return null;
        }
        [$rank] = placement_check::placement_rank($label);
        return $rank;
    }

    /**
     * One student's timeline.
     *
     * @param int $userid
     *
     * @return array[] date (Y-m-d or null), kind (exam, sitting, start,
     *                 end, running), label, score, level, when or purpose,
     *                 flags, id, cohortid
     */
    public static function timeline(int $userid): array {
        if (!register::is_staff() || (!is_siteadmin() && !school_scope::can_see_user($userid))) {
            throw new \moodle_exception('extexam_err_notfound', 'local_meetinghouse_transcript');
        }
        $items = [];
        foreach (register::rows_for_user($userid, 'staff') as $row) {
            $items[] = [
                'date' => empty($row->testdate) ? null : register::date_from_store((int)$row->testdate),
                'kind' => 'exam',
                'label' => $row->examcode === 'other' && $row->examname ? $row->examname
                    : catalog::row_label($row->examcode, $row->examvariant),
                'score' => $row->overall === null ? null : catalog::fmt((float)$row->overall),
                'level' => catalog::level_text($row->cefr, $row->cefrqual),
                'basis' => $row->cefrbasis,
                'low' => $row->cefrlow,
                'high' => $row->cefrhigh,
                'when' => $row->when,
                'byhand' => $row->byhand,
                'state' => $row->state,
                'flags' => [],
                'id' => (int)$row->id,
                'cohortid' => (int)$row->cohortid,
            ];
        }

        $sittings = self::sittings($userid);
        foreach ($sittings as $s) {
            $priors = placement_check::priors($userid, $s['time'], $s['entry']);
            $items[] = [
                'date' => timing::site_day($s['time']),
                'kind' => 'sitting',
                'label' => $s['quizname'],
                'score' => $s['gse'],
                'level' => $s['label'],
                'estimate' => $s['estimate'],
                'range' => $s['range'],
                'when' => $s['purpose'] ?? ($s['entry'] ? 'entry' : null),
                'flags' => placement_check::flags($priors, $s['label']),
                'id' => $s['id'],
                'cohortid' => 0,
            ];
        }

        // The program window of each of the student's cohorts the viewer sees.
        global $DB;
        $cohortids = $DB->get_fieldset_select('cohort_members', 'cohortid', 'userid = :uid', ['uid' => $userid]);
        foreach ($cohortids as $cohortid) {
            if (!is_siteadmin() && !school_scope::can_see_cohort((int)$cohortid)) {
                continue;
            }
            $w = timing::window($userid, (int)$cohortid);
            if ($w === null) {
                continue;
            }
            $name = format_string($DB->get_field('cohort', 'name', ['id' => $cohortid]));
            $items[] = ['date' => $w['start'], 'kind' => 'start', 'label' => $name, 'basis' => $w['basis'],
                'flags' => [], 'cohortid' => (int)$cohortid];
            $items[] = ['date' => $w['end'], 'kind' => $w['end'] === null ? 'running' : 'end', 'label' => $name,
                'basis' => $w['basis'], 'dismissed' => $w['dismissed'], 'flags' => [], 'cohortid' => (int)$cohortid];
        }

        // Undated exams first; then by day; a running program sorts last.
        $order = ['start' => 0, 'exam' => 1, 'sitting' => 2, 'end' => 3, 'running' => 4];
        usort($items, function ($a, $b) use ($order) {
            $ka = $a['date'] === null ? ($a['kind'] === 'running' ? '9999' : '0000') : $a['date'];
            $kb = $b['date'] === null ? ($b['kind'] === 'running' ? '9999' : '0000') : $b['date'];
            return [$ka, $order[$a['kind']]] <=> [$kb, $order[$b['kind']]];
        });
        return $items;
    }

    /**
     * The cohort Progress tab: one row per student and a summary.
     *
     * @param int $cohortid
     *
     * @return array ['rows' => [userid => row], 'summary' => counts]
     */
    public static function cohort(int $cohortid): array {
        global $DB;
        if (!register::is_staff() || (!is_siteadmin() && !school_scope::can_see_cohort($cohortid))) {
            throw new \moodle_exception('extexam_err_notfound', 'local_meetinghouse_transcript');
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $students = $DB->get_records_sql(
            "SELECT u.id, u.idnumber, {$namefields}
               FROM {cohort_members} cm
               JOIN {user} u ON u.id = cm.userid AND u.deleted = 0
              WHERE cm.cohortid = :cid
           ORDER BY u.lastname, u.firstname",
            ['cid' => $cohortid]
        );

        $results = [];
        foreach (register::rows_for_cohort($cohortid) as $row) {
            $results[(int)$row->userid][] = $row;
        }

        $summary = ['students' => count($students), 'withearlier' => 0, 'withlater' => 0, 'withboth' => 0,
            'verified' => 0, 'verifiedboth' => 0,
            'sitting' => ['up' => 0, 'same' => 0, 'down' => 0], 'exam' => ['up' => 0, 'same' => 0, 'down' => 0]];
        $rows = [];
        foreach ($students as $u) {
            $earlier = null;
            $later = null;
            // Newest first from the register, so the first match is the latest.
            foreach ($results[(int)$u->id] ?? [] as $r) {
                if ($r->state !== 'none') {
                    $summary['verified']++;
                    if ($r->state === 'both') {
                        $summary['verifiedboth']++;
                    }
                }
                if ($r->cefr === null || $r->status !== 'taken') {
                    continue;
                }
                if ($r->when === 'before' && $earlier === null) {
                    $earlier = $r;
                }
                if (in_array($r->when, ['during', 'after'], true) && $later === null) {
                    $later = $r;
                }
            }
            $sittings = self::sittings((int)$u->id);
            $entry = null;
            foreach ($sittings as $s) {
                if ($s['entry']) {
                    $entry = $s;
                    break;
                }
            }
            $exit = null;
            foreach (array_reverse($sittings) as $s) {
                if ($s['purpose'] === 'exit') {
                    $exit = $s;
                    break;
                }
            }
            if ($exit === null && count($sittings) > 1) {
                $exit = end($sittings);
            }
            if ($exit !== null && $entry !== null && $exit['id'] === $entry['id']) {
                $exit = null;
            }

            $sittingchange = null;
            if ($entry && $exit) {
                $a = self::rank($entry['estimate']);
                $b = self::rank($exit['estimate']);
                $sittingchange = ($a === null || $b === null) ? null : $b - $a;
            }
            $examchange = null;
            if ($earlier && $later) {
                $a = catalog::level_rank($earlier->cefr);
                $b = catalog::level_rank($later->cefr);
                $examchange = ($a === null || $b === null) ? null : $b - $a;
            }
            foreach (['sitting' => $sittingchange, 'exam' => $examchange] as $measure => $change) {
                if ($change !== null) {
                    $summary[$measure][$change > 0 ? 'up' : ($change < 0 ? 'down' : 'same')]++;
                }
            }
            $summary['withearlier'] += $earlier ? 1 : 0;
            $summary['withlater'] += $later ? 1 : 0;
            $summary['withboth'] += ($earlier && $later) ? 1 : 0;

            $rows[(int)$u->id] = (object)[
                'user' => $u,
                'earlier' => $earlier,
                'entry' => $entry,
                'exit' => $exit,
                'later' => $later,
                'sittingchange' => $sittingchange,
                'examchange' => $examchange,
            ];
        }
        return ['rows' => $rows, 'summary' => $summary];
    }
}
