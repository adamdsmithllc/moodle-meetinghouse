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

/**
 * The response export for calibration: one row per response.
 *
 * The response export for calibration: one row per response, keyed by
 * question name (the bank's stable item ID, the join key across copies of the
 * bank), with no names, e-mail addresses or user ids.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class calibration_export {
    /**
     * Column headers.
     *
     * @param string[] $profilefields short names of extra profile fields
     * @return string[]
     */
    public static function headers(array $profilefields = []): array {
        $cols = ['course', 'activity', 'attempt', 'attempt_status', 'label', 'stop_reason',
            'effort_level', 'effort_flags', 'final_theta', 'final_se', 'sequence', 'question_id',
            'question_name', 'strand', 'gse', 'bucket', 'calibration_status', 'a', 'b', 'c',
            'correct', 'chosen_option', 'key_option', 'display_position', 'option_order',
            'seconds', 'page_ms', 'rapid', 'scored', 'theta_before', 'se_before', 'info'];
        foreach ($profilefields as $f) {
            $cols[] = 'profile_' . $f;
        }
        return $cols;
    }

    /**
     * Profile field short names named in the plugin setting that exist.
     *
     * @return string[] shortname => fieldid
     */
    public static function profile_fields(): array {
        global $DB;
        $raw = (string) get_config('mod_mhcat', 'exportprofilefields');
        $names = array_filter(array_map('trim', explode(',', $raw)));
        if (!$names) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($names);
        return $DB->get_records_select_menu('user_info_field', "shortname $in", $params, 'id', 'shortname, id');
    }

    /**
     * Rows of the export, in attempt and sequence order.
     *
     * @param \stdClass $mhcat
     * @param array $scope [sql, params] from viewer_scope::sql() on a.userid
     * @return \Generator of string[] rows (headers first)
     */
    public static function rows(\stdClass $mhcat, array $scope): \Generator {
        global $DB;
        $fields = self::profile_fields();
        yield self::headers(array_keys($fields));

        $course = $DB->get_field('course', 'shortname', ['id' => $mhcat->course]);
        $keys = [];
        $answerorder = [];
        $rs = $DB->get_recordset_sql(
            "SELECT r.*, a.status AS astatus, a.purpose, a.stopreason, a.effortlevel, a.effortflags,
                    a.currenttheta AS ftheta, a.currentse AS fse, a.userid,
                    q.name AS qname, i.gse, i.bucket, i.calibstatus, i.strand AS itemstrand
               FROM {mhcat_responses} r
               JOIN {mhcat_attempts} a ON a.id = r.attemptid
          LEFT JOIN {question} q ON q.id = r.questionid
          LEFT JOIN {mhcat_items} i ON i.id = r.itemid
              WHERE a.catquizid = :catquizid AND {$scope[0]}
           ORDER BY a.id, r.sequencenumber",
            ['catquizid' => $mhcat->id] + $scope[1]
        );
        $profilecache = [];
        foreach ($rs as $r) {
            $qid = (int) $r->questionid;
            if (!isset($answerorder[$qid])) {
                $ans = $DB->get_records('question_answers', ['question' => $qid], 'id', 'id, fraction');
                $answerorder[$qid] = array_map('intval', array_keys($ans));
                $keys[$qid] = 0;
                foreach (array_values($ans) as $pos => $a) {
                    if ((float) $a->fraction > 0.999) {
                        $keys[$qid] = $pos + 1;
                    }
                }
            }
            $chosen = array_search((int) $r->answerid, $answerorder[$qid], true);
            $seconds = integrity_analyzer::seconds($r);
            $row = [
                $course, $mhcat->id, $r->attemptid, $r->astatus, (string) $r->purpose, (string) $r->stopreason,
                (string) $r->effortlevel, (string) $r->effortflags, round((float) $r->ftheta, 4), round((float) $r->fse, 4),
                $r->sequencenumber, $qid, (string) $r->qname, (string) ($r->strand ?? $r->itemstrand),
                $r->gse, (string) $r->bucket, (string) $r->calibstatus,
                $r->param_a, $r->param_b, $r->param_c, $r->correct,
                $chosen === false ? '' : $chosen + 1, $keys[$qid] ?: '',
                (int) $r->answerposition >= 0 ? (int) $r->answerposition + 1 : '',
                (string) $r->optionorder, $seconds === null ? '' : $seconds, $r->responsetime,
                $r->rapid, $r->scored, $r->theta_before, $r->se_before, round((float) $r->info_value, 4),
            ];
            if ($fields) {
                $uid = (int) $r->userid;
                if (!isset($profilecache[$uid])) {
                    [$in, $params] = $DB->get_in_or_equal(array_values($fields));
                    $params[] = $uid;
                    $profilecache[$uid] = $DB->get_records_select_menu(
                        'user_info_data',
                        "fieldid $in AND userid = ?",
                        $params,
                        '',
                        'fieldid, data'
                    );
                }
                foreach ($fields as $fieldid) {
                    $row[] = (string) ($profilecache[$uid][$fieldid] ?? '');
                }
            }
            yield $row;
        }
        $rs->close();
    }

    /**
     * Stream the CSV and exit.
     *
     * @param \stdClass $mhcat
     * @param array $scope [sql, params] from viewer_scope::sql() on a.userid
     */
    public static function send(\stdClass $mhcat, array $scope): void {
        // Not csv_export_writer: it puts an apostrophe before every value starting with '-',
        // which turns each negative difficulty and theta into text the calibration script cannot read.
        $filename = clean_filename('mhcat_responses_' . $mhcat->id . '_' . date('Ymd') . '.csv');
        \core\session\manager::write_close();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, must-revalidate, pre-check=0, post-check=0, max-age=0');
        header('Pragma: no-cache');
        header('Expires: ' . gmdate('D, d M Y H:i:s', 0) . ' GMT');
        $out = fopen('php://output', 'w');
        foreach (self::rows($mhcat, $scope) as $row) {
            fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /**
     * One cell: numbers stay raw; text that a spreadsheet would run as a formula keeps the guard.
     *
     * @param mixed $value
     * @return string
     */
    protected static function cell($value): string {
        $value = (string) $value;
        if ($value !== '' && !is_numeric($value) && strpbrk($value[0], "=+-@\t\r") !== false) {
            return "'" . $value;
        }
        return $value;
    }
}
