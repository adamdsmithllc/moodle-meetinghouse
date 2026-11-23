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

/**
 * Placement results beside the same student's earlier outside exams (design 6.1, ruling X9).
 *
 * A gap of two CEFR levels or more, in either direction, is flagged for a
 * person to look at. Two, because owners' tables disagree by up to one
 * level and a CEFR band is wide. The flags sit beside the effort check
 * and never lower its confidence: the effort check judges the sitting,
 * and an earlier exam is a separate fact that can be stale or wrong.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class placement_check {
    /** A gap of this many CEFR levels or more is flagged. */
    public const GAP = 2;

    /** Results up to this many days after the sitting still count. */
    private const DAYS_AFTER = 30;

    /**
     * Months before a sitting an exam still counts (setting, default 24).
     */
    public static function window_months(): int {
        $months = (int)get_config('local_meetinghouse_transcript', 'extexam_windowmonths');
        return $months > 0 ? $months : 24;
    }

    /**
     * Whether a NELTCAT attempt is the entry sitting: labeled entry, or,
     * with no label, the student's first closed attempt on that test.
     * Same rule as mod/mhcat/report.php, so the admin pages agree with it.
     *
     * @param int $attemptid
     * @return bool
     */
    public static function is_entry_sitting(int $attemptid): bool {
        global $DB;
        $a = $DB->get_record(
            'mhcat_attempts',
            ['id' => $attemptid],
            'id, catquizid, userid, purpose, timefinished, timemodified'
        );
        if (!$a) {
            return false;
        }
        $purpose = (string)($a->purpose ?? '');
        if ($purpose !== '') {
            return $purpose === 'entry';
        }
        $closed = !empty($a->timefinished) ? (int)$a->timefinished : (int)$a->timemodified;
        return !$DB->record_exists_select(
            'mhcat_attempts',
            "userid = :u AND catquizid = :q AND id <> :id AND status IN ('completed', 'superseded')
             AND (CASE WHEN timefinished > 0 THEN timefinished ELSE timemodified END) < :t",
            ['u' => (int)$a->userid, 'q' => (int)$a->catquizid, 'id' => (int)$a->id, 't' => $closed]
        );
    }

    /**
     * Earlier results for one sitting.
     *
     * @param int $userid The student
     * @param int $sittingtime When the placement sitting finished
     * @param bool $entrysitting Whether it is the entry sitting (the first
     *                           completed, or the one labeled entry)
     * @return array ['used' => rows compared, 'info' => rows listed only]
     */
    public static function priors(int $userid, int $sittingtime, bool $entrysitting): array {
        return self::priors_for_users([$userid => [$sittingtime, $entrysitting]])[$userid];
    }

    /**
     * Earlier results for many sittings at once, in one query.
     *
     * @param array $sittings userid => [time, entry]
     * @return array userid => ['used' => rows, 'info' => rows]
     */
    public static function priors_for_users(array $sittings): array {
        global $DB;
        $out = [];
        foreach ($sittings as $uid => $s) {
            $out[(int)$uid] = ['used' => [], 'info' => []];
        }
        if (!$out || !register::is_staff()) {
            return $out;
        }
        [$vis, $params] = register::visible_sql('e');
        [$in, $inparams] = $DB->get_in_or_equal(array_keys($out), SQL_PARAMS_NAMED, 'pc');
        $rows = $DB->get_records_sql(
            "SELECT e.* FROM {" . register::TABLE . "} e
              WHERE e.userid {$in} AND e.status = 'taken' AND e.cefr IS NOT NULL
                    AND e.cefrbasis <> 'none' AND {$vis}
           ORDER BY e.testdate ASC, e.id ASC",
            $inparams + $params
        );
        $months = self::window_months();

        $best = [];
        foreach ($rows as $row) {
            $uid = (int)$row->userid;
            [$time, $entry] = array_values((array)$sittings[$uid]);
            $time = (int)$time;
            $row->state = verification::state($row);
            if (empty($row->testdate)) {
                // An undated result marked Before (the old entry profile
                // fields) can only speak to the entry sitting.
                if ($entry && $row->timing === 'before') {
                    $row->distance = PHP_INT_MAX;
                    $best[$uid][$row->examcode][] = $row;
                } else {
                    $out[$uid]['info'][] = $row;
                }
                continue;
            }
            $from = self::months_before($time, $months);
            $to = $time + self::DAYS_AFTER * DAYSECS;
            if ((int)$row->testdate < $from || (int)$row->testdate > $to) {
                $out[$uid]['info'][] = $row;
                continue;
            }
            $row->distance = abs($time - (int)$row->testdate);
            $best[$uid][$row->examcode][] = $row;
        }
        // One per exam, the nearest to the sitting; the rest are listed.
        foreach ($best as $uid => $byexam) {
            foreach ($byexam as $candidates) {
                usort($candidates, fn($a, $b) => $a->distance <=> $b->distance ?: (int)$b->id <=> (int)$a->id);
                $out[$uid]['used'][] = array_shift($candidates);
                foreach ($candidates as $c) {
                    $out[$uid]['info'][] = $c;
                }
            }
        }
        return $out;
    }

    /**
     * A time the given number of calendar months earlier.
     *
     * @param int $time
     * @param int $months
     * @return int
     */
    private static function months_before(int $time, int $months): int {
        $dt = new \DateTime('@' . $time);
        $dt->modify('-' . $months . ' months');
        return $dt->getTimestamp();
    }

    /**
     * Rank of a placement label, with the cap an "Above X" label sets.
     *
     * @param string $label
     *
     * @return array [rank, cap] or [null, null] for an unknown label;
     *               cap is null unless the label is "Above X"
     */
    public static function placement_rank(string $label): array {
        $label = trim($label);
        if (stripos($label, 'Above ') === 0) {
            $base = catalog::level_rank(self::band(substr($label, 6)));
            // NELTCAT reports everything over its ceiling this way: it counts
            // as the next level, and nothing earlier can be more than that.
            return $base === null ? [null, null] : [$base + 1, $base + 1];
        }
        return [catalog::level_rank(self::band($label)), null];
    }

    /**
     * The band of a level or sub-level label ("B1+" is B1).
     *
     * @param string $label
     * @return string|null
     */
    private static function band(string $label): ?string {
        $label = trim($label);
        if (in_array($label, catalog::LEVELS, true)) {
            return $label;
        }
        $stripped = preg_replace('/[-+]$/', '', $label);
        return in_array($stripped, catalog::LEVELS, true) ? $stripped : null;
    }

    /**
     * The lowest and highest level a result can stand for.
     *
     * @param \stdClass $row
     *
     * @return array [low, high] ranks
     */
    public static function result_range(\stdClass $row): array {
        $rank = catalog::level_rank($row->cefr);
        if ($row->cefrbasis === 'estimate' && $row->cefrlow && $row->cefrhigh) {
            return [catalog::level_rank($row->cefrlow), catalog::level_rank($row->cefrhigh)];
        }
        if ($row->cefrqual === 'below') {
            return [0, max(0, $rank - 1)];
        }
        if ($row->cefrqual === 'orabove') {
            return [$rank, count(catalog::LEVELS) - 1];
        }
        return [$rank, $rank];
    }

    /**
     * Flags for one sitting, in the integrity analyzer's shape.
     *
     * @param array $priors From priors()
     * @param string $placementlabel e.g. "B1+", "Above B2"
     * @return array[] type, severity, detail, examid
     */
    public static function flags(array $priors, string $placementlabel): array {
        [$p, $cap] = self::placement_rank($placementlabel);
        if ($p === null) {
            return [];
        }
        $flags = [];
        foreach ($priors['used'] ?? [] as $row) {
            [$low, $high] = self::result_range($row);
            if ($low === null || $high === null) {
                continue;
            }
            if ($cap !== null) {
                $low = min($low, $cap);
                $high = min($high, $cap);
            }
            $marked = verification::state($row) !== 'none';
            $estimate = $row->cefrbasis === 'estimate';
            if ($low - $p >= self::GAP) {
                $severity = $estimate ? ($marked ? 'medium' : 'low') : ($marked ? 'high' : 'medium');
                $flags[] = self::flag('extexam_higher', $severity, $row, $placementlabel, $low - $p);
            } else if ($p - $high >= self::GAP) {
                // Real progress since the exam also produces this, so it never rises above medium.
                $severity = (!$estimate && $marked) ? 'medium' : 'low';
                $flags[] = self::flag('extexam_lower', $severity, $row, $placementlabel, $p - $high);
            }
        }
        return $flags;
    }

    /**
     * One flag.
     *
     * @param string $type
     * @param string $severity
     * @param \stdClass $row
     * @param string $placement
     * @param int $gap
     * @return array
     */
    private static function flag(string $type, string $severity, \stdClass $row, string $placement, int $gap): array {
        $a = (object)[
            'placement' => $placement,
            'gap' => $gap,
            'exam' => self::exam_name($row),
            'score' => self::score($row),
            'cefr' => self::level_words($row),
            'date' => empty($row->testdate) ? get_string('extexam_nodate', 'local_meetinghouse_transcript')
                : register::date_from_store((int)$row->testdate),
            'source' => get_string(
                'extexam_state_' . verification::state($row),
                'local_meetinghouse_transcript',
                verification::verifier_name()
            ),
        ];
        $key = $type === 'extexam_higher' ? 'extexam_flag_higher' : 'extexam_flag_lower';
        return ['type' => $type, 'severity' => $severity, 'examid' => (int)$row->id,
            'detail' => get_string($key, 'local_meetinghouse_transcript', $a)];
    }

    /**
     * Exam name for a row, the typed name for "Other exam".
     *
     * @param \stdClass $row
     * @return string
     */
    private static function exam_name(\stdClass $row): string {
        if ($row->examcode === 'other' && !empty($row->examname)) {
            return $row->examname;
        }
        return catalog::row_label($row->examcode, $row->examvariant);
    }

    /**
     * The overall as the register prints it, so a half-band scale reads
     * "7.0" here as it does on the student page and the transcript.
     *
     * @param \stdClass $row
     * @return string
     */
    private static function score(\stdClass $row): string {
        $def = \local_meetinghouse_transcript\output\extexam_display::definition($row);
        return \local_meetinghouse_transcript\output\extexam_display::num($row->overall, $def['step'] ?? null);
    }

    /**
     * The level in words, with the estimate label for STEP and ALCPT.
     *
     * @param \stdClass $row
     * @return string
     */
    private static function level_words(\stdClass $row): string {
        $level = catalog::level_text($row->cefr, $row->cefrqual);
        if ($row->cefrbasis === 'estimate') {
            return $row->cefrlow && $row->cefrhigh
                ? get_string(
                    'extexam_estimate_range',
                    'local_meetinghouse_transcript',
                    (object)['cefr' => $level, 'low' => $row->cefrlow, 'high' => $row->cefrhigh]
                )
                : get_string('extexam_estimate', 'local_meetinghouse_transcript', $level);
        }
        return $level;
    }

    /**
     * One line per earlier result, the compared ones first.
     *
     * @param array $priors
     *
     * @return string[]
     */
    private static function lines(array $priors): array {
        $lines = [];
        foreach (['used', 'info'] as $kind) {
            foreach ($priors[$kind] ?? [] as $row) {
                $date = empty($row->testdate) ? get_string('extexam_nodate', 'local_meetinghouse_transcript')
                    : register::date_from_store((int)$row->testdate);
                $score = $row->overall === null ? '' : ' ' . self::score($row);
                $line = self::exam_name($row) . $score . ' (' . self::level_words($row) . '), ' . $date . ', '
                    . get_string(
                        'extexam_state_' . verification::state($row),
                        'local_meetinghouse_transcript',
                        verification::verifier_name()
                    );
                $lines[] = ['text' => $line, 'used' => $kind === 'used'];
            }
        }
        return $lines;
    }

    /**
     * A flag's severity code in words.
     *
     * @param string $severity
     * @return string
     */
    private static function severity_label(string $severity): string {
        return in_array($severity, ['high', 'medium', 'low'], true)
            ? get_string($severity, 'local_meetinghouse_transcript') : $severity;
    }

    /**
     * HTML for a table cell: each earlier result, then the flags.
     *
     * @param array $priors
     * @param array $flags
     * @return string
     */
    public static function cell(array $priors, array $flags): string {
        $lines = self::lines($priors);
        if (!$lines) {
            return '';
        }
        $html = '';
        foreach ($lines as $line) {
            $html .= \html_writer::div(s($line['text']), $line['used'] ? 'small' : 'small text-muted');
        }
        $classes = ['high' => 'badge bg-danger', 'medium' => 'badge bg-warning text-dark', 'low' => 'badge bg-secondary'];
        foreach ($flags as $flag) {
            $html .= \html_writer::div(
                \html_writer::span(
                    s(self::severity_label($flag['severity'])),
                    $classes[$flag['severity']] ?? 'badge bg-secondary'
                ) . ' '
                . s($flag['detail']),
                'small mt-1'
            );
        }
        return $html;
    }

    /**
     * Plain text for a CSV cell.
     *
     * @param array $priors
     * @param array $flags
     * @return string
     */
    public static function text(array $priors, array $flags): string {
        $parts = array_map(fn($l) => $l['text'], self::lines($priors));
        foreach ($flags as $flag) {
            $parts[] = \core_text::strtoupper(self::severity_label($flag['severity'])) . ': ' . $flag['detail'];
        }
        return implode('; ', $parts);
    }
}
