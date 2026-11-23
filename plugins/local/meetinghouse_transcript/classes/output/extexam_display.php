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

namespace local_meetinghouse_transcript\output;

use html_writer;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\extexam\verification;

/**
 * Shared text and HTML for English exam results.
 *
 * Shared text and HTML for English exam results, so the register, the
 * student page, the class grid and the downloads word a result the same way.
 *
 * Reads rows as the register classes return them; never queries for
 * results or decides who may see them.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class extexam_display {
    /** @var string[] userid => full name, so a long register looks each marker up once. */
    private static array $names = [];

    /**
     * A string from this plugin; the verifier's name fills {$a} when none is given.
     *
     * @param string $key
     * @param string|object|array|int|null $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        // Strings about the second mark name its verifier through {$a}.
        return get_string(
            $key,
            'local_meetinghouse_transcript',
            $a ?? \local_meetinghouse_transcript\extexam\verification::verifier_name()
        );
    }

    /**
     * Exam name with variant and edition: "TOEFL iBT (1 to 6), Home Edition".
     *
     * @param \stdClass $row
     * @return string
     */
    public static function exam_label(\stdClass $row): string {
        if ($row->examcode === 'other') {
            $label = trim((string) ($row->examname ?? '')) !== ''
                ? format_string($row->examname) : self::str('extexam_name_other');
        } else {
            $label = catalog::row_label($row->examcode, $row->examvariant ?? null);
        }
        if (trim((string) ($row->edition ?? '')) !== '') {
            $label .= ', ' . format_string($row->edition);
        }
        return $label;
    }

    /**
     * The test day as stored (12:00 UTC), read back the same for every viewer.
     *
     * @param \stdClass $row
     * @param string $format A date() format; empty for the day in the reader's language
     */
    public static function date(\stdClass $row, string $format = ''): string {
        if (empty($row->testdate)) {
            return self::str('extexam_date_none');
        }
        if ($format === '') {
            // Read in UTC whatever the reader's zone, so the stored day never shifts.
            return userdate((int) $row->testdate, get_string('strftimedate', 'langconfig'), 'UTC');
        }
        return gmdate($format, (int) $row->testdate);
    }

    /**
     * The test date as Y-m-d, or an empty string when there is none.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function date_iso(\stdClass $row): string {
        return empty($row->testdate) ? '' : register::date_from_store((int) $row->testdate);
    }

    /**
     * A number without trailing zeros: 6.50 to "6.5", 95.00 to "95".
     *
     * @param float|int|string|null $value
     * @param float|null $step
     * @return string
     */
    public static function num($value, ?float $step = null): string {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_numeric($value)) {
            return (string) $value;
        }
        $text = rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
        // Half-band scales read "7.0", not "7", so a whole band never looks like a typo.
        if ($step !== null && $step > 0 && $step < 1 && strpos($text, '.') === false) {
            $text .= '.0';
        }
        return $text;
    }

    /**
     * The definition of the row's variant (or the exam itself when it has none).
     *
     * @param \stdClass $row
     * @return array|null
     */
    public static function definition(\stdClass $row): ?array {
        return catalog::variant($row->examcode, $row->examvariant ?? null);
    }

    /**
     * The record's part scores as an array.
     *
     * @param \stdClass $row
     * @return array
     */
    public static function scores(\stdClass $row): array {
        if (isset($row->scoresarray) && is_array($row->scoresarray)) {
            return $row->scoresarray;
        }
        if (empty($row->scores)) {
            return [];
        }
        $decoded = is_array($row->scores) ? $row->scores : json_decode((string) $row->scores, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Overall with its scale ("6.5 of 9"), or the status when there is no score.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function score(\stdClass $row): string {
        $status = $row->status ?? 'taken';
        if ($status === 'not_taken') {
            $reason = trim((string) ($row->reason ?? ''));
            return $reason === '' ? self::str('extexam_status_not_taken')
                : self::str('extexam_didnotsit', format_string($reason));
        }
        if ($status === 'awaiting') {
            return self::str('extexam_status_awaiting');
        }
        $scores = self::scores($row);
        if ($row->overall === null || $row->overall === '') {
            if (!empty($scores['grade'])) {
                return s($scores['grade']);
            }
            return '';
        }
        $def = self::definition($row);
        $overall = self::num($row->overall, $def['step'] ?? null);
        if ($row->examcode === 'other') {
            $scale = trim((string) ($scores['scale'] ?? ''));
            return $scale === '' ? $overall : $overall . ' (' . s($scale) . ')';
        }
        if ($def && isset($def['max']) && is_numeric($def['max'])) {
            $text = self::str('extexam_scoreof', (object) ['score' => $overall, 'max' => self::num($def['max'])]);
        } else {
            $text = $overall;
        }
        if (!empty($scores['grade'])) {
            $text .= ', ' . s($scores['grade']);
        }
        return $text;
    }

    /**
     * Part scores in one line: "L 7.0, R 6.5, W 6.0, S 6.5".
     *
     * @param \stdClass $row
     * @param bool $long
     * @return string
     */
    public static function parts(\stdClass $row, bool $long = false): string {
        $scores = self::scores($row);
        $def = self::definition($row);
        $order = $def && !empty($def['parts']) ? array_keys($def['parts']) : array_keys($scores);
        $out = [];
        foreach ($order as $part) {
            if (!array_key_exists($part, $scores) || $scores[$part] === null || $scores[$part] === '') {
                continue;
            }
            $key = ($long ? 'extexam_part_' : 'extexam_partshort_') . $part;
            $name = get_string_manager()->string_exists($key, 'local_meetinghouse_transcript')
                ? self::str($key) : $part;
            $partstep = $def['parts'][$part][2] ?? null;
            $out[] = $name . ' ' . s(self::num($scores[$part], is_numeric($partstep) ? (float) $partstep : null));
        }
        if (!empty($scores['result'])) {
            $out[] = self::str('extexam_partshort_result') . ' ' . s($scores['result']);
        }
        return implode(', ', $out);
    }

    /**
     * The level as a phrase: "B2", "Below B1", "C1 or above".
     *
     * @param \stdClass $row
     * @return string
     */
    public static function level_text(\stdClass $row): string {
        if (empty($row->cefr)) {
            return '';
        }
        $qual = $row->cefrqual ?? '';
        if ($qual === 'below') {
            return self::str('extexam_below', $row->cefr);
        }
        if ($qual === 'orabove') {
            return self::str('extexam_orabove', $row->cefr);
        }
        return $row->cefr;
    }

    /**
     * Whether an ALCPT score is below the scale and so has no CEFR level.
     *
     * @param \stdClass $row
     * @return bool
     */
    public static function is_alcpt_invalid(\stdClass $row): bool {
        return $row->examcode === 'alcpt' && empty($row->cefr)
            && $row->overall !== null && $row->overall !== '' && (float) $row->overall < 30;
    }

    /**
     * GSE span of a CEFR band from the suite's core table, for estimates only.
     *
     * @param string $band
     * @return array|null
     */
    public static function band_gse_range(string $band): ?array {
        if (!class_exists('\local_meetinghouse_core\cefr_mapper')) {
            return null;
        }
        $low = null;
        $high = null;
        foreach (\local_meetinghouse_core\cefr_mapper::get_table() as $sub) {
            if ($sub['band'] !== $band) {
                continue;
            }
            $low = $low === null ? $sub['gse_min'] : min($low, $sub['gse_min']);
            $high = $high === null ? $sub['gse_max'] : max($high, $sub['gse_max']);
        }
        return $low === null ? null : ['low' => $low, 'high' => $high];
    }

    /**
     * The note EmSAT rows need between 500 and 850 (ruling X8, design 2.4):
     * the specification prints A1 over a descriptor that reads as A2, and
     * the register keeps the printed label, so readers must be told.
     *
     * @param \stdClass $row
     * @return string|null
     */
    public static function emsat_note(\stdClass $row): ?string {
        if (
            ($row->examcode ?? '') !== 'emsat' || ($row->cefr ?? '') !== 'A1'
                || $row->overall === null || $row->overall === ''
        ) {
            return null;
        }
        $overall = (float) $row->overall;
        return $overall >= 500 && $overall < 875 ? self::str('extexam_note_emsat') : null;
    }

    /**
     * The CEFR level as plain text for downloads and short lists.
     * Students get the estimate label without range or GSE.
     *
     * @param \stdClass $row
     * @param bool $staff
     * @return string
     */
    public static function cefr_text(\stdClass $row, bool $staff = true): string {
        if (self::is_alcpt_invalid($row)) {
            return self::str('extexam_alcpt_invalid');
        }
        $level = self::level_text($row);
        $basis = $row->cefrbasis ?? 'none';
        if ($level === '') {
            return ($row->status ?? 'taken') === 'taken' && $basis === 'none' && $staff
                ? self::str('extexam_basis_none') : '';
        }
        if ($basis === 'estimate') {
            if ($staff && !empty($row->cefrlow) && !empty($row->cefrhigh)) {
                return self::str(
                    'extexam_estimate_range',
                    (object) ['cefr' => $level, 'low' => $row->cefrlow, 'high' => $row->cefrhigh]
                );
            }
            return self::str('extexam_estimate', $level);
        }
        $note = self::emsat_note($row);
        return $note === null ? $level : $level . ' (' . $note . ')';
    }

    /**
     * Badge in the suite's colors, with the basis as a quiet note. Estimates
     * get a hatched badge so they never pass for an official level at a glance.
     *
     * @param \stdClass $row
     * @param bool $staff
     * @return string
     */
    public static function cefr_html(\stdClass $row, bool $staff = true): string {
        if (self::is_alcpt_invalid($row)) {
            return html_writer::span(self::str('extexam_alcpt_invalid'), 'small text-muted');
        }
        $level = self::level_text($row);
        $basis = $row->cefrbasis ?? 'none';
        if ($level === '') {
            if (($row->status ?? 'taken') !== 'taken') {
                return '';
            }
            return html_writer::span(self::str('extexam_basis_none'), 'small text-muted');
        }
        $style = class_exists('\local_meetinghouse_core\cefr_mapper')
            ? \local_meetinghouse_core\cefr_mapper::band_style($row->cefr) : '';
        if ($basis === 'estimate') {
            $style .= 'background-image:repeating-linear-gradient(45deg,rgba(255,255,255,.35) 0 4px,transparent 4px 8px);';
            $badge = html_writer::span(s($level), 'badge', ['style' => $style,
                'title' => self::str('extexam_estimate_help')]);
            if ($staff && !empty($row->cefrlow) && !empty($row->cefrhigh)) {
                $line = self::str(
                    'extexam_estimate_range',
                    (object) ['cefr' => $level, 'low' => $row->cefrlow, 'high' => $row->cefrhigh]
                );
            } else {
                $line = self::str('extexam_estimate', $level);
            }
            $out = $badge . html_writer::div(s($line), 'small text-muted');
            if ($staff) {
                $gse = self::band_gse_range($row->cefr);
                if ($gse) {
                    $out .= html_writer::div(
                        s(self::str('extexam_estimate_gse', (object) $gse)),
                        'small text-muted'
                    );
                }
            }
            return $out;
        }
        $out = html_writer::span(s($level), 'badge', ['style' => $style]);
        if ($basis === 'printed') {
            $out .= ' ' . html_writer::span(self::str('extexam_basis_printed'), 'small text-muted');
        }
        if ($note = self::emsat_note($row)) {
            $out .= html_writer::div(s($note), 'small text-muted');
        }
        return $out;
    }

    /**
     * Verification state code; computed by the register classes, never stored.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function state(\stdClass $row): string {
        if (!empty($row->state)) {
            return $row->state;
        }
        return verification::state($row);
    }

    /**
     * The record's verification state as a label.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function state_label(\stdClass $row): string {
        return self::str('extexam_state_' . self::state($row));
    }

    /**
     * A user's full name, cached for the request.
     *
     * @param int $userid
     * @return string
     */
    private static function name(int $userid): string {
        if ($userid <= 0) {
            return self::str('extexam_log_system');
        }
        if (!isset(self::$names[$userid])) {
            global $DB;
            $user = $DB->get_record(
                'user',
                ['id' => $userid],
                'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename'
            );
            self::$names[$userid] = $user ? fullname($user) : '#' . $userid;
        }
        return self::$names[$userid];
    }

    /**
     * The full name of the user who placed a mark, or an empty string.
     *
     * @param int|null $userid
     * @return string
     */
    public static function marker_name(?int $userid): string {
        return $userid === null ? '' : self::name($userid);
    }

    /**
     * The state label; staff also see who placed each mark and which is missing.
     * Students never see verifier names.
     *
     * @param \stdClass $row
     * @param bool $staff
     * @return string
     */
    public static function state_html(\stdClass $row, bool $staff = true): string {
        $state = self::state($row);
        $class = $state === 'none' ? 'badge bg-light text-dark border' : 'badge bg-success';
        $out = html_writer::span(s(self::state_label($row)), $class);
        if (!$staff) {
            return $out;
        }
        foreach (['center', 'net'] as $kind) {
            $by = $row->{$kind . 'verifiedby'} ?? null;
            if ($by === null || $by === '') {
                continue;
            }
            $out .= html_writer::div(s(self::str('extexam_mark_by', (object) [
                'kind' => self::str('extexam_mark_' . $kind),
                'name' => self::name((int) $by),
                'date' => userdate((int) ($row->{$kind . 'verifiedtime'} ?? 0), get_string('strftimedate', 'langconfig')),
            ])), 'small text-muted');
        }
        if ($state === 'center') {
            $out .= html_writer::div(self::str('extexam_mark_netmissing'), 'small text-warning');
        } else if ($state === 'net') {
            $out .= html_writer::div(self::str('extexam_mark_centermissing'), 'small text-warning');
        }
        return $out;
    }

    /**
     * Which of Before, During, After applies, from the register's computed
     * fields; falls back to the stored hand-set value.
     *
     * @param \stdClass $row
     *
     * @return array ['code' => before|during|after|unknown, 'byhand' => bool, 'auto' => ?string, 'reason' => ?string]
     */
    public static function when(\stdClass $row): array {
        $byhand = isset($row->byhand) ? (bool) $row->byhand : !empty($row->timing);
        $code = $row->when ?? ($byhand ? $row->timing : 'unknown');
        return [
            'code' => $code ?: 'unknown',
            'byhand' => $byhand,
            'auto' => $row->whenauto ?? null,
            'reason' => $row->whenreason ?? null,
        ];
    }

    /**
     * When the exam was taken relative to the program, as text.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function when_text(\stdClass $row): string {
        $w = self::when($row);
        return self::str('extexam_when_' . $w['code']);
    }

    /**
     * When the exam was taken relative to the program, as HTML.
     *
     * @param \stdClass $row
     * @param bool $staff
     * @return string
     */
    public static function when_html(\stdClass $row, bool $staff = true): string {
        $w = self::when($row);
        $out = s(self::str('extexam_when_' . $w['code']));
        if (
            $w['code'] === 'unknown' && $w['reason']
                && get_string_manager()->string_exists('extexam_when_' . $w['reason'], 'local_meetinghouse_transcript')
        ) {
            $out .= html_writer::div(self::str('extexam_when_' . $w['reason']), 'small text-muted');
        }
        if ($staff && $w['byhand']) {
            $out .= ' ' . html_writer::span(
                self::str('extexam_when_byhand'),
                'small text-muted',
                ['title' => (string) ($row->timingnote ?? '')]
            );
            if ($w['auto'] && $w['auto'] !== $w['code']) {
                $out .= html_writer::div(s(self::str(
                    'extexam_when_autowas',
                    self::str('extexam_when_' . $w['auto'])
                )), 'small text-muted');
            }
        }
        return $out;
    }

    /**
     * Short chip for the cohort view: "IELTS Academic 6.5, B2, NELT and center".
     *
     * @param \stdClass $row
     * @return string
     */
    public static function chip(\stdClass $row): string {
        $bits = [self::exam_label($row)];
        $status = $row->status ?? 'taken';
        if ($status !== 'taken') {
            $bits[0] .= ' ' . self::str('extexam_status_' . $status);
        } else if ($row->overall !== null && $row->overall !== '') {
            $bits[0] .= ' ' . self::num($row->overall);
        }
        $level = self::level_text($row);
        if ($level !== '') {
            $bits[] = ($row->cefrbasis ?? '') === 'estimate'
                ? self::str('extexam_estimate_short', $level) : $level;
        } else if (self::is_alcpt_invalid($row)) {
            $bits[] = self::str('extexam_alcpt_invalid');
        }
        $bits[] = self::str('extexam_state_short_' . self::state($row));
        return implode(', ', $bits);
    }

    /**
     * The number of evidence files on the record.
     *
     * @param \stdClass $row
     * @return int
     */
    public static function filecount(\stdClass $row): int {
        if (isset($row->files) && is_numeric($row->files)) {
            return (int) $row->files;
        }
        return register::file_count((int) $row->id);
    }

    /**
     * Whether the viewer may open score report files at all; pluginfile
     * still checks each file against the row's school.
     *
     * @param \stdClass $row
     * @return bool
     */
    public static function can_open_files(\stdClass $row): bool {
        return isset($row->canopen) ? (bool) $row->canopen : register::can_open_files($row);
    }

    /**
     * Paperclip and file count; links when the viewer may open the files.
     *
     * @param \stdClass $row
     * @param bool $links
     * @return string
     */
    public static function files_html(\stdClass $row, bool $links): string {
        $count = self::filecount($row);
        if ($count === 0) {
            return html_writer::span(self::str('extexam_nofiles'), 'small text-muted');
        }
        $out = html_writer::span('&#128206; ' . s(self::str('extexam_filecount', $count)), 'small');
        if ($links) {
            $items = [];
            foreach (self::files($row) as $file) {
                $url = \moodle_url::make_pluginfile_url(
                    $file->get_contextid(),
                    'local_meetinghouse_transcript',
                    'extexam_report',
                    $file->get_itemid(),
                    $file->get_filepath(),
                    $file->get_filename(),
                    true
                );
                $items[] = html_writer::link($url, s($file->get_filename()));
            }
            $out .= html_writer::div(implode('<br>', $items), 'small');
        }
        return $out;
    }

    /**
     * The stored files of a row, for links only.
     *
     * @param \stdClass $row
     *
     * @return \stored_file[]
     */
    public static function files(\stdClass $row): array {
        return array_values(register::files((int) $row->id));
    }

    /**
     * One-line summary for confirmations and the verify form.
     *
     * @param \stdClass $row
     * @param string $studentname
     * @return string
     */
    public static function oneline(\stdClass $row, string $studentname = ''): string {
        $bits = array_filter([$studentname, self::exam_label($row), self::date($row),
            self::score($row), self::cefr_text($row)]);
        return implode(', ', $bits);
    }
}
