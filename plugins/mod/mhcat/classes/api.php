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
 * Public API for CAT Quiz.
 *
 * Other plugins (e.g. local_meetinghouse_transcript) should use these methods
 * instead of querying mhcat tables directly. This isolates
 * them from internal schema changes.
 *
 * All methods are static and return plain objects or arrays.
 * They do not enforce capabilities  -  callers are responsible
 * for access checks.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class api {
    // Quiz instances.

    /**
     * Get a mhcat instance by ID.
     *
     * @param int $catquizid
     * @return \stdClass|null
     */
    public static function get_quiz(int $catquizid): ?\stdClass {
        global $DB;
        return $DB->get_record('mhcat', ['id' => $catquizid]) ?: null;
    }

    /**
     * Get all mhcat instances in a course.
     *
     * @param int $courseid
     * @return \stdClass[]
     */
    public static function get_quizzes_in_course(int $courseid): array {
        global $DB;
        return $DB->get_records('mhcat', ['course' => $courseid], 'name ASC');
    }

    // Attempts.

    /**
     * Get a single attempt by ID.
     *
     * @param int $attemptid
     * @return \stdClass|null
     */
    public static function get_attempt(int $attemptid): ?\stdClass {
        global $DB;
        $attempt = $DB->get_record('mhcat_attempts', ['id' => $attemptid]);
        if ($attempt) {
            $attempt = self::enrich_attempt($attempt);
        }
        return $attempt ?: null;
    }

    /**
     * Get all completed attempts for a user across all quizzes.
     *
     * @param int $userid Moodle user ID.
     * @return \stdClass[] Sorted by timecreated ascending (earliest first).
     *                     Each object includes quizname and enriched CEFR/GSE data.
     */
    public static function get_completed_attempts(int $userid): array {
        global $DB;

        $attempts = $DB->get_records_sql(
            "SELECT a.*, cq.name AS quizname, cq.course AS courseid
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.userid = :userid AND a.status = 'completed'
           ORDER BY a.timecreated ASC",
            ['userid' => $userid]
        );

        foreach ($attempts as $attempt) {
            self::enrich_attempt($attempt);
        }

        return array_values($attempts);
    }

    /**
     * Get all attempts (any status) for a user on a specific quiz.
     *
     * @param int $userid
     * @param int $catquizid
     * @return \stdClass[] Sorted by timecreated ascending.
     */
    public static function get_user_attempts(int $userid, int $catquizid): array {
        global $DB;

        $attempts = $DB->get_records_sql(
            "SELECT a.*, cq.name AS quizname, cq.course AS courseid
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.userid = :userid AND a.catquizid = :catquizid
           ORDER BY a.timecreated ASC",
            ['userid' => $userid, 'catquizid' => $catquizid]
        );

        foreach ($attempts as $attempt) {
            self::enrich_attempt($attempt);
        }

        return array_values($attempts);
    }

    /**
     * Get a user's initial placement: the sitting staff labeled Entry, else the first completed one.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_initial_placement(int $userid): ?\stdClass {
        $attempts = self::get_completed_attempts($userid);
        foreach ($attempts as $attempt) {
            if ($attempt->purpose === 'entry') {
                return $attempt;
            }
        }
        return !empty($attempts) ? reset($attempts) : null;
    }

    /**
     * Get a user's end level: the latest sitting staff labeled Exit, else the most recent completed one.
     * A re-sit granted after the exit test must not become the level on their documents.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public static function get_current_placement(int $userid): ?\stdClass {
        $attempts = self::get_completed_attempts($userid);
        foreach (array_reverse($attempts) as $attempt) {
            if ($attempt->purpose === 'exit') {
                return $attempt;
            }
        }
        return !empty($attempts) ? end($attempts) : null;
    }

    /**
     * Get the full placement result for a specific attempt.
     *
     * Returns the full placement data including CEFR level and sub-level,
     * GSE score, confidence range, and IELTS and TOEFL iBT equivalents.
     *
     * @param int $attemptid
     * @return array|null Placement array from cefr_mapper::get_placement(), or null.
     */
    public static function get_placement_result(int $attemptid): ?array {
        global $DB;

        $attempt = $DB->get_record('mhcat_attempts', ['id' => $attemptid]);
        if (!$attempt || $attempt->status !== 'completed') {
            return null;
        }

        $mhcat = $DB->get_record('mhcat', ['id' => $attempt->catquizid]);
        if (!$mhcat) {
            return null;
        }

        $mapper = new cefr_mapper($mhcat);
        return $mapper->get_placement((float) $attempt->currenttheta, (float) $attempt->currentse);
    }

    // Responses.

    /**
     * Get all responses for an attempt.
     *
     * @param int $attemptid
     * @return \stdClass[] Sorted by sequence number.
     */
    public static function get_attempt_responses(int $attemptid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT r.*, i.difficulty, i.discrimination, i.guessing
               FROM {mhcat_responses} r
          LEFT JOIN {mhcat_items} i ON i.id = r.itemid
              WHERE r.attemptid = :attemptid
           ORDER BY r.sequencenumber ASC",
            ['attemptid' => $attemptid]
        );
    }

    // Items.

    /**
     * Get all active items for a quiz.
     *
     * @param int $catquizid
     * @return \stdClass[]
     */
    public static function get_active_items(int $catquizid): array {
        global $DB;
        return $DB->get_records(
            'mhcat_items',
            ['catquizid' => $catquizid, 'status' => 1],
            'difficulty ASC'
        );
    }

    /**
     * Get item pool statistics for a quiz.
     *
     * @param int $catquizid
     * @return \stdClass Object with total, active, calibrating, avg_difficulty, avg_discrimination.
     */
    public static function get_item_stats(int $catquizid): \stdClass {
        global $DB;

        $stats = new \stdClass();
        $stats->total = $DB->count_records_select(
            'mhcat_items',
            'catquizid = ? AND status <> ?',
            [$catquizid, item_bank::STATUS_REMOVED]
        );
        $stats->active = $DB->count_records('mhcat_items', ['catquizid' => $catquizid, 'status' => 1]);
        $stats->calibrating = $DB->count_records('mhcat_items', ['catquizid' => $catquizid, 'status' => 2]);

        $agg = $DB->get_record_sql(
            "SELECT AVG(difficulty) AS avg_difficulty, AVG(discrimination) AS avg_discrimination
               FROM {mhcat_items}
              WHERE catquizid = :cid AND status = 1",
            ['cid' => $catquizid]
        );

        $stats->avg_difficulty = $agg ? round((float) $agg->avg_difficulty, 4) : null;
        $stats->avg_discrimination = $agg ? round((float) $agg->avg_discrimination, 4) : null;

        return $stats;
    }

    // Aggregate statistics.

    /**
     * Get summary statistics for all completed attempts on a quiz.
     *
     * @param int $catquizid
     * @return \stdClass Object with attempt_count, avg_theta, avg_se,
     *                   avg_items, avg_accuracy, cefr_distribution.
     */
    public static function get_quiz_stats(int $catquizid): \stdClass {
        global $DB;

        $stats = new \stdClass();

        $agg = $DB->get_record_sql(
            "SELECT COUNT(*) AS cnt, AVG(currenttheta) AS avg_theta,
                    AVG(currentse) AS avg_se, AVG(itemsadministered) AS avg_items
               FROM {mhcat_attempts}
              WHERE catquizid = :cid AND status = 'completed'",
            ['cid' => $catquizid]
        );

        $stats->attempt_count = (int) ($agg->cnt ?? 0);
        $stats->avg_theta = $agg->avg_theta !== null ? round((float) $agg->avg_theta, 4) : null;
        $stats->avg_se = $agg->avg_se !== null ? round((float) $agg->avg_se, 4) : null;
        $stats->avg_items = $agg->avg_items !== null ? round((float) $agg->avg_items, 1) : null;

        // Accuracy.
        $acc = $DB->get_record_sql(
            "SELECT SUM(itemscorrect) AS total_correct, SUM(itemsadministered) AS total_items
               FROM {mhcat_attempts}
              WHERE catquizid = :cid AND status = 'completed'",
            ['cid' => $catquizid]
        );
        $stats->avg_accuracy = ($acc && $acc->total_items > 0)
            ? round(($acc->total_correct / $acc->total_items) * 100, 1) : null;

        // CEFR level distribution, read from the stored GSE so attempts
        // finished under an earlier table count under today's levels.
        $gses = $DB->get_fieldset_sql(
            "SELECT gselevel
               FROM {mhcat_attempts}
              WHERE catquizid = :cid AND status = 'completed' AND gselevel IS NOT NULL",
            ['cid' => $catquizid]
        );
        $ceiling = $DB->get_field('mhcat', 'reportceiling', ['id' => $catquizid]) ?: null;
        $stats->cefr_distribution = [];
        foreach ($gses as $gse) {
            $band = \local_meetinghouse_core\cefr_mapper::gse_to_band($gse, $ceiling);
            $stats->cefr_distribution[$band] = ($stats->cefr_distribution[$band] ?? 0) + 1;
        }
        uksort($stats->cefr_distribution, fn($a, $b) =>
            \local_meetinghouse_core\cefr_mapper::rank($a) <=> \local_meetinghouse_core\cefr_mapper::rank($b));

        return $stats;
    }

    // CEFR / GSE utilities.

    /**
     * Map a theta value to CEFR level using a specific quiz's boundaries.
     *
     * @param int $catquizid Quiz whose boundaries to use.
     * @param float $theta Ability estimate.
     * @return string|null CEFR level string, or null if quiz not found.
     */
    public static function theta_to_cefr(int $catquizid, float $theta): ?string {
        global $DB;
        $mhcat = $DB->get_record('mhcat', ['id' => $catquizid]);
        if (!$mhcat) {
            return null;
        }
        $mapper = new cefr_mapper($mhcat);
        return $mapper->theta_to_cefr($theta);
    }

    /**
     * Map a theta value to GSE score.
     *
     * @param float $theta Ability estimate.
     * @return float GSE score (10-90 scale).
     */
    public static function theta_to_gse(float $theta): float {
        // GSE mapping is quiz-independent (linear transform).
        $gse = 50.0 + ($theta * 10.0);
        return max(10.0, min(90.0, round($gse, 1)));
    }

    // Internal helpers.

    /**
     * Enrich an attempt object with computed CEFR/GSE data and its status.
     *
     * Adds resultstatus, answered, effortlevel, effortflags, calibrated,
     * purpose, confidence and integrity_flags to every attempt, and for a
     * completed one cefr_computed, cefr_sub, gse_computed, raw_gse, above,
     * gse_display, range_display, cefr_range, ielts, toefl and toefl_legacy,
     * all through the activity's ceiling.
     *
     * @param \stdClass $attempt The attempt to enrich (modified in place).
     * @return \stdClass The enriched attempt.
     */
    public static function enrich_attempt(\stdClass $attempt): \stdClass {
        global $DB;

        $attempt->resultstatus = self::result_status($attempt);
        $attempt->answered = (int) ($attempt->itemsadministered ?? 0);
        $attempt->effortlevel = $attempt->effortlevel ?? null;
        $attempt->effortflags = $attempt->effortflags ?? null;
        $attempt->calibrated = (int) ($attempt->calibrated ?? 0);
        $attempt->purpose = $attempt->purpose ?? null;
        $attempt->confidence = isset($attempt->confidence) ? $attempt->confidence : null;
        $attempt->integrity_flags = !empty($attempt->integrityflags)
            ? (json_decode($attempt->integrityflags, true) ?: []) : null;

        if ($attempt->status !== 'completed' && $attempt->status !== 'superseded') {
            return $attempt;
        }

        $mhcat = $DB->get_record('mhcat', ['id' => $attempt->catquizid]);
        if (!$mhcat) {
            return $attempt;
        }

        $mapper = new cefr_mapper($mhcat);
        $placement = $mapper->get_placement(
            (float) $attempt->currenttheta,
            (float) $attempt->currentse
        );

        $attempt->cefr_computed = $placement['cefr'];
        $attempt->cefr_sub = $placement['cefr_sub'];
        $attempt->gse_computed = $placement['gse'];
        $attempt->raw_gse = $placement['raw_gse'];
        $attempt->above = $placement['above'];
        $attempt->gse_display = $placement['gse_display'];
        $attempt->range_display = $placement['range_display'];
        $attempt->cefr_range = $placement['cefr_range'];
        $attempt->ielts = $placement['ielts'];
        $attempt->toefl = $placement['toefl'];
        $attempt->toefl_legacy = $placement['toefl_legacy'];

        return $attempt;
    }

    /**
     * Status of an attempt: inprogress, completed, abandoned or superseded.
     *
     * @param \stdClass $attempt
     * @return string
     */
    public static function result_status(\stdClass $attempt): string {
        $status = (string) ($attempt->status ?? '');
        return in_array($status, ['inprogress', 'completed', 'abandoned', 'superseded'], true) ? $status : 'completed';
    }

    /**
     * The only result a student may see of their own attempt: the sub-level
     * label (for example B1+ or Above B2), never a GSE, range or strand.
     *
     * @param \stdClass $attempt
     * @return string '' unless the attempt is completed
     */
    public static function student_level(\stdClass $attempt): string {
        global $DB;
        if (($attempt->status ?? '') !== 'completed' || $attempt->gselevel === null) {
            return '';
        }
        $ceiling = $DB->get_field('mhcat', 'reportceiling', ['id' => $attempt->catquizid]) ?: null;
        $level = \local_meetinghouse_core\cefr_mapper::gse_to_level((float) $attempt->gselevel, $ceiling);
        return $level ? (string) $level['label'] : '';
    }

    // Strands, progress and staff actions.

    /**
     * Strand rows of an attempt in quota order, with a display label and the
     * strand-only GSE and 95% range.
     *
     * @param int $attemptid
     * @return \stdClass[] strand, label, answered, correct, expected, variance, zscore,
     *     checkflag, theta, se, gse, gse_lower, gse_upper
     */
    public static function get_attempt_strands(int $attemptid): array {
        global $DB;
        $attempt = $DB->get_record('mhcat_attempts', ['id' => $attemptid], 'id, catquizid, quotas');
        if (!$attempt) {
            return [];
        }
        $rows = $DB->get_records('mhcat_attempt_strands', ['attemptid' => $attemptid], 'id ASC');
        $labels = item_bank::strand_labels((int) $attempt->catquizid);
        $order = array_keys(item_bank::quotas_or_empty($attempt->quotas ?? ''));
        $out = [];
        foreach ($rows as $r) {
            $r->label = $labels[$r->strand] ?? $r->strand;
            if ($r->theta !== null) {
                $t = (float) $r->theta;
                $se = (float) $r->se;
                $r->gse = round(max(10.0, min(90.0, 50.0 + 10.0 * $t)), 1);
                $r->gse_lower = round(max(10.0, 50.0 + 10.0 * ($t - 1.96 * $se)), 1);
                $r->gse_upper = round(min(90.0, 50.0 + 10.0 * ($t + 1.96 * $se)), 1);
            } else {
                $r->gse = $r->gse_lower = $r->gse_upper = null;
            }
            $out[$r->strand] = $r;
        }
        $sorted = [];
        foreach ($order as $code) {
            if (isset($out[$code])) {
                $sorted[] = $out[$code];
                unset($out[$code]);
            }
        }
        return array_merge($sorted, array_values($out));
    }

    /**
     * Progress of one student across every CAT Quiz of a course.
     *
     * @param int $userid
     * @param int $courseid
     * @return \stdClass[] see progress::user_rows()
     */
    public static function get_progress(int $userid, int $courseid): array {
        return progress::user_rows($userid, $courseid);
    }

    /**
     * Progress of a cohort (0 for the whole course).
     *
     * @param int $cohortid
     * @param int $courseid
     * @return array rows and summary, see progress::cohort_rows()
     */
    public static function get_cohort_progress(int $cohortid, int $courseid): array {
        return progress::cohort_rows($cohortid, $courseid);
    }

    /**
     * Let a candidate start one new attempt at once, whatever the retake gap,
     * optionally setting an attempt aside. Records who, when and why.
     *
     * @param int $catquizid
     * @param int $userid
     * @param string $reason
     * @param int $setasideattemptid completed attempt of this user to set aside, or 0
     * @return int grant id
     */
    public static function grant_new_sitting(
        int $catquizid,
        int $userid,
        string $reason,
        int $setasideattemptid = 0
    ): int {
        global $DB, $USER, $CFG;
        $setaside = 0;
        if ($setasideattemptid) {
            $attempt = $DB->get_record('mhcat_attempts', ['id' => $setasideattemptid,
                'catquizid' => $catquizid, 'userid' => $userid], '*', MUST_EXIST);
            if ($attempt->status === 'completed') {
                $DB->update_record('mhcat_attempts', (object) ['id' => $attempt->id, 'status' => 'superseded',
                    'timemodified' => time()]);
                $setaside = (int) $attempt->id;
            }
        }
        $id = $DB->insert_record('mhcat_grants', (object) [
            'catquizid'   => $catquizid,
            'userid'      => $userid,
            'grantedby'   => (int) $USER->id,
            'reason'      => \core_text::substr(trim($reason), 0, 255),
            'setaside'    => $setaside,
            'attemptid'   => 0,
            'timecreated' => time(),
        ]);
        if ($setaside) {
            require_once($CFG->dirroot . '/mod/mhcat/lib.php');
            $mhcat = $DB->get_record('mhcat', ['id' => $catquizid], '*', MUST_EXIST);
            mhcat_update_grades($mhcat, $userid);
        }
        return (int) $id;
    }

    /**
     * Set the entry or exit label of an attempt.
     *
     * @param int $attemptid
     * @param string $label entry, exit or ''
     */
    public static function set_attempt_label(int $attemptid, string $label): void {
        global $DB;
        if (!in_array($label, ['entry', 'exit', ''], true)) {
            throw new \moodle_exception('invalidparameter', 'debug');
        }
        $DB->update_record('mhcat_attempts', (object) ['id' => $attemptid, 'purpose' => $label === '' ? null : $label,
            'timemodified' => time()]);
    }

    /**
     * Did the student's results change after this time: a sitting finished, set aside or relabeled, or one deleted?
     * The nightly transcript run asks before it lets a stored transcript stand. A deletion leaves no row to date,
     * so it is kept as a user preference. A change in the same second as the document counts as later: the run
     * dates its documents from its start, and generating them takes time.
     *
     * @param int $userid
     * @param int $since
     * @param int[] $except attempts that do not count, such as a sitting that opened a later program
     * @return bool
     */
    public static function results_changed_since(int $userid, int $since, array $except = []): bool {
        global $DB;
        [$notin, $params] = $DB->get_in_or_equal($except ?: [0], SQL_PARAMS_NAMED, 'exc', false);
        if (
            $DB->record_exists_select(
                'mhcat_attempts',
                "userid = :uid AND status IN ('completed', 'superseded') AND timemodified >= :since AND id $notin",
                ['uid' => $userid, 'since' => $since] + $params
            )
        ) {
            return true;
        }
        return (int) get_user_preferences('mod_mhcat_results_changed', 0, $userid) >= $since;
    }

    /**
     * Delete an attempt with its responses and strand rows, fire the event and
     * refresh the grade.
     *
     * @param int $attemptid
     * @param \context_module $context
     */
    public static function delete_attempt(int $attemptid, \context_module $context): void {
        global $DB, $CFG;
        $attempt = $DB->get_record('mhcat_attempts', ['id' => $attemptid]);
        if (!$attempt) {
            return;
        }
        event\attempt_deleted::create_from_attempt($attempt, $context)->trigger();
        $DB->delete_records('mhcat_responses', ['attemptid' => $attemptid]);
        $DB->delete_records('mhcat_attempt_strands', ['attemptid' => $attemptid]);
        $DB->set_field('mhcat_grants', 'attemptid', 0, ['attemptid' => $attemptid]);
        $DB->delete_records('mhcat_attempts', ['id' => $attemptid]);
        set_user_preference('mod_mhcat_results_changed', time(), (int) $attempt->userid);
        require_once($CFG->dirroot . '/mod/mhcat/lib.php');
        $mhcat = $DB->get_record('mhcat', ['id' => $attempt->catquizid]);
        if ($mhcat) {
            mhcat_update_grades($mhcat, (int) $attempt->userid);
        }
    }
}
