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

/**
 * Exam scheme engine.
 *
 * Single class that owns every read and write against the four
 * exam tables listed below. UI pages call this; future external
 * functions (external WS clients) call the same methods. Keeps the lock logic,
 * weight validation, audit trail, and capability checks in one place
 * so they can't drift across call sites.
 *
 * Tables:
 *   local_meetinghouse_transcript_exam_schemes        (cohort, group)
 *   local_meetinghouse_transcript_exams               (definitions inside a scheme)
 *   local_meetinghouse_transcript_exam_grades         (one cell per student per exam)
 *   local_meetinghouse_transcript_exam_grade_history  (audit trail)
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;
use moodle_exception;

/**
 * Exam scheme engine: schemes, their exams and grades, and the audit trail.
 */
class exam_scheme_engine {
    /** Window during which a teacher can still edit their own
     *  just-saved cell without coordinator unlock. */
    public const GRACE_SECONDS = 30 * 60;

    /**
     * Valid level codes for the level dropdown: the CEFR levels plus IELTS.
     * An exam already saved with some other label keeps it (update_exam()).
     */
    public const LEVELS = ['Pre-A1', 'A1', 'A2', 'B1', 'B2', 'C1', 'C2', 'IELTS'];

    /** A score somebody typed for the whole exam. It stands whatever the exam's parts say. */
    public const SOURCE_TYPED = 'typed';
    /** A score worked out from the parts of the exam, and worked out again when a part changes. */
    public const SOURCE_PARTS = 'parts';
    /** A score that came along from the student's earlier class. It stands like a typed one. */
    public const SOURCE_CARRIED = 'carried';

    /** Tolerance for the "weights sum to 100" check. */
    public const WEIGHT_TOLERANCE = 0.01;

    // Scheme CRUD.

    /**
     * Create a new scheme for a cohort, optionally seeded with a list
     * of groups. The groups can be empty at creation time and added
     * later via set_scheme_groups(). Caller must hold
     * local/meetinghouse_transcript:manageexamschemes.
     *
     * Overlap check: if any of the supplied groupids are already
     * covered by another scheme on the same cohort, the create is
     * rejected. This keeps populations disjoint so a student cannot
     * appear in two schemes for the same cohort.
     *
     * @param int   $cohortid
     * @param int[] $groupids Course-level group IDs covered by the scheme
     * @return int New scheme id
     */
    public static function create_scheme(int $cohortid, array $groupids = []): int {
        global $DB, $USER;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        if (!$DB->record_exists('cohort', ['id' => $cohortid])) {
            throw new moodle_exception('es_err_cohort_missing', 'local_meetinghouse_transcript');
        }
        $groupids = array_values(array_unique(array_map('intval', $groupids)));
        foreach ($groupids as $gid) {
            if ($gid <= 0 || !$DB->record_exists('groups', ['id' => $gid])) {
                throw new moodle_exception('es_err_group_missing', 'local_meetinghouse_transcript');
            }
        }

        // Overlap check before insert: any groupid already in another
        // scheme for this cohort blocks the create.
        if (!empty($groupids)) {
            self::reject_overlap($cohortid, $groupids, 0);
        }

        $now = time();
        $scheme = (object) [
            'cohortid'     => $cohortid,
            'state'        => 'draft',
            'releasedby'   => null,
            'releasedat'   => null,
            'createdby'    => (int) $USER->id,
            'timecreated'  => $now,
            'timemodified' => $now,
        ];
        $id = (int) $DB->insert_record('local_meetinghouse_transcript_exam_schemes', $scheme);

        // Seed junction.
        foreach ($groupids as $gid) {
            $DB->insert_record('local_meetinghouse_transcript_exam_scheme_groups', (object) [
                'schemeid'    => $id,
                'groupid'     => $gid,
                'timecreated' => $now,
            ]);
        }

        self::log($id, null, null, 'scheme_create', null, null, null);
        return $id;
    }

    /**
     * Replace the set of groups covered by a scheme. Same overlap
     * rules as create_scheme apply (excluding the scheme being edited).
     *
     * A group taken off the scheme takes its sittings with it. The grades its
     * members hold stay stored, out of sight until a group of theirs is back
     * on the scheme; the count returned lets the page say so.
     *
     * @param int   $schemeid
     * @param int[] $groupids
     * @return int Stored grades no remaining group shows
     */
    public static function set_scheme_groups(int $schemeid, array $groupids): int {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        $scheme = self::require_scheme_for_edit($schemeid);

        $groupids = array_values(array_unique(array_map('intval', $groupids)));
        foreach ($groupids as $gid) {
            if ($gid <= 0 || !$DB->record_exists('groups', ['id' => $gid])) {
                throw new moodle_exception('es_err_group_missing', 'local_meetinghouse_transcript');
            }
        }
        if (!empty($groupids)) {
            self::reject_overlap((int) $scheme->cohortid, $groupids, $schemeid);
        }

        // Rows for groups that stay are kept, so the program schedule
        // track set on the exam schedule page survives a group edit.
        $tx = $DB->start_delegated_transaction();
        $existing = $DB->get_records_menu(
            'local_meetinghouse_transcript_exam_scheme_groups',
            ['schemeid' => $schemeid],
            '',
            'id, groupid'
        );
        $now = time();
        foreach ($existing as $rowid => $gid) {
            if (!in_array((int) $gid, $groupids, true)) {
                $DB->delete_records('local_meetinghouse_transcript_exam_scheme_groups', ['id' => $rowid]);
            }
        }
        $kept = array_map('intval', array_values($existing));
        foreach ($groupids as $gid) {
            if (in_array($gid, $kept, true)) {
                continue;
            }
            $DB->insert_record('local_meetinghouse_transcript_exam_scheme_groups', (object) [
                'schemeid'    => $schemeid,
                'groupid'     => $gid,
                'timecreated' => $now,
            ]);
        }
        $DB->set_field(
            'local_meetinghouse_transcript_exam_schemes',
            'timemodified',
            $now,
            ['id' => $schemeid]
        );

        $hidden = 0;
        $dropped = array_values(array_diff($kept, $groupids));
        $examids = array_column(self::get_exams($schemeid), 'id');
        if ($dropped && $examids) {
            [$ein, $eparams] = $DB->get_in_or_equal($examids, SQL_PARAMS_NAMED, 'e');
            [$din, $dparams] = $DB->get_in_or_equal($dropped, SQL_PARAMS_NAMED, 'd');
            $sittingids = $DB->get_fieldset_select(
                'local_meetinghouse_transcript_exam_sittings',
                'id',
                "examid $ein AND groupid $din",
                $eparams + $dparams
            );
            exam_makeup_manager::drop("examid $ein AND groupid $din", $eparams + $dparams);
            if ($sittingids) {
                [$sin, $sparams] = $DB->get_in_or_equal($sittingids);
                $DB->delete_records_select('local_meetinghouse_transcript_exam_invigilators', "sittingid $sin", $sparams);
                $DB->delete_records_list('local_meetinghouse_transcript_exam_sittings', 'id', $sittingids);
            }
            $sql = "SELECT COUNT(DISTINCT g.id)
                      FROM {local_meetinghouse_transcript_exam_grades} g
                      JOIN {groups_members} gm ON gm.userid = g.userid AND gm.groupid $din
                     WHERE g.examid $ein";
            $params = $eparams + $dparams;
            if ($groupids) {
                [$kin, $kparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'k');
                $sql .= " AND NOT EXISTS (SELECT 1 FROM {groups_members} k WHERE k.userid = g.userid AND k.groupid $kin)";
                $params += $kparams;
            }
            $hidden = (int) $DB->count_records_sql($sql, $params);
        }
        $tx->allow_commit();
        return $hidden;
    }

    /**
     * Place a scheme group on a program schedule track, or take it off.
     *
     * Held apart from set_scheme_groups() because the track belongs to
     * the exam schedule, whose builders do not manage scheme structure.
     *
     * @param int      $schemeid
     * @param int      $groupid
     * @param int|null $track 0-based schedule column, null for not placed
     */
    public static function set_group_track(int $schemeid, int $groupid, ?int $track): void {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschedule',
            \context_system::instance()
        );

        $row = $DB->get_record(
            'local_meetinghouse_transcript_exam_scheme_groups',
            ['schemeid' => $schemeid, 'groupid' => $groupid],
            '*',
            MUST_EXIST
        );
        if ($track !== null && $track < 0) {
            $track = null;
        }
        if ($row->track === null ? $track !== null : (int) $row->track !== $track) {
            $DB->set_field(
                'local_meetinghouse_transcript_exam_scheme_groups',
                'track',
                $track,
                ['id' => $row->id]
            );
        }
    }

    /**
     * Remove the sittings of a set of exams with their invigilators, and
     * their makeups.
     *
     * @param int[] $examids
     */
    private static function delete_sittings_for(array $examids): void {
        global $DB;

        if (!$examids || !$DB->get_manager()->table_exists('local_meetinghouse_transcript_exam_sittings')) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($examids);
        $sittingids = $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_sittings',
            'id',
            "examid $insql",
            $inparams
        );
        if ($sittingids) {
            [$sinsql, $sinparams] = $DB->get_in_or_equal($sittingids);
            $DB->delete_records_select(
                'local_meetinghouse_transcript_exam_invigilators',
                "sittingid $sinsql",
                $sinparams
            );
        }
        $DB->delete_records_select('local_meetinghouse_transcript_exam_sittings', "examid $insql", $inparams);
        exam_makeup_manager::drop("examid $insql", $inparams);
    }

    /**
     * Return the group IDs covered by a scheme. Empty array if none.
     *
     * @param int $schemeid
     *
     * @return int[]
     */
    public static function get_scheme_groups(int $schemeid): array {
        global $DB;
        $rows = $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_scheme_groups',
            'groupid',
            'schemeid = ?',
            [$schemeid]
        );
        return array_map('intval', $rows);
    }

    /**
     * Return [groupid => groupname, ...] for a scheme, alphabetised.
     *
     * @param int $schemeid
     *
     * @return array<int,string>
     */
    public static function get_scheme_group_names(int $schemeid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT g.id, g.name
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {groups} g ON g.id = sg.groupid
              WHERE sg.schemeid = ?
           ORDER BY g.name ASC",
            [$schemeid]
        );
        $out = [];
        foreach ($rows as $g) {
            $out[(int) $g->id] = format_string($g->name);
        }
        return $out;
    }

    /**
     * Throw if any of the given groupids is already covered by another
     * scheme on the same cohort. $excludeschemeid is the scheme being
     * edited (use 0 for create).
     *
     * @param int   $cohortid
     * @param int[] $groupids
     * @param int   $excludeschemeid
     */
    private static function reject_overlap(
        int $cohortid,
        array $groupids,
        int $excludeschemeid
    ): void {
        global $DB;
        if (empty($groupids)) {
            return;
        }
        [$insql, $inparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
        $params = array_merge(
            ['cohortid' => $cohortid, 'exid' => $excludeschemeid],
            $inparams
        );
        // One clash is enough to refuse; the limit goes through the DML API so every database takes it.
        $clashes = $DB->get_records_sql(
            "SELECT sg.id AS linkid, s.id, sg.groupid, g.name AS groupname
               FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
               JOIN {groups} g ON g.id = sg.groupid
              WHERE s.cohortid = :cohortid
                AND s.id <> :exid
                AND sg.groupid $insql
           ORDER BY sg.id ASC",
            $params,
            0,
            1
        );
        $clash = $clashes ? reset($clashes) : null;
        if ($clash) {
            throw new moodle_exception(
                'es_err_overlap',
                'local_meetinghouse_transcript',
                '',
                (object) [
                    'group'    => format_string($clash->groupname),
                    'schemeid' => (int) $clash->id,
                ]
            );
        }
    }

    /**
     * Delete a scheme along with its exams, grades, and grade history.
     * Refuses if the scheme is released and has any grades visible to
     * students; an admin must un-release first to acknowledge the
     * impact. Caller must hold local/meetinghouse_transcript:manageexamschemes.
     *
     * @param int $schemeid
     */
    public static function delete_scheme(int $schemeid): void {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        $scheme = $DB->get_record(
            'local_meetinghouse_transcript_exam_schemes',
            ['id' => $schemeid],
            '*',
            MUST_EXIST
        );

        if ($scheme->state === 'released') {
            throw new moodle_exception('es_err_delete_released', 'local_meetinghouse_transcript');
        }

        $tx = $DB->start_delegated_transaction();
        $examids = $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exams',
            'id',
            'schemeid = ?',
            [$schemeid]
        );
        if (!empty($examids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($examids);
            exam_integrity::delete_evidence("examid $insql", $inparams);
            $DB->delete_records_select(
                'local_meetinghouse_transcript_exam_grades',
                "examid $insql",
                $inparams
            );
            self::delete_sittings_for($examids);
            exam_parts::forget_exams($examids);
        }
        $DB->delete_records('local_meetinghouse_transcript_exams', ['schemeid' => $schemeid]);
        $DB->delete_records(
            'local_meetinghouse_transcript_exam_scheme_groups',
            ['schemeid' => $schemeid]
        );
        $DB->delete_records('local_meetinghouse_transcript_exam_schemes', ['id' => $schemeid]);
        // Audit: keep history rows; null examid is allowed.
        self::log(null, null, $schemeid, 'scheme_delete', null, null, null);
        $tx->allow_commit();
    }

    /**
     * Look up a single scheme. Returns null if missing.
     *
     * @param int $schemeid
     * @return stdClass|null
     */
    public static function get_scheme(int $schemeid): ?stdClass {
        global $DB;
        $r = $DB->get_record('local_meetinghouse_transcript_exam_schemes', ['id' => $schemeid]);
        return $r ?: null;
    }

    /**
     * List all schemes, with cohort name and group_names array
     * hydrated. group_names is a comma-separated label suitable for
     * display, plus a group_ids array of ints.
     *
     * @param string $statefilter Optional 'draft' or 'released'; '' for all.
     * @return stdClass[]
     */
    public static function list_schemes(string $statefilter = ''): array {
        global $DB;

        $where = '1 = 1';
        $params = [];
        if ($statefilter !== '') {
            $where .= ' AND s.state = :state';
            $params['state'] = $statefilter;
        }

        $schemes = $DB->get_records_sql(
            "SELECT s.*,
                    c.name AS cohort_name,
                    (SELECT COUNT(1) FROM {local_meetinghouse_transcript_exams} e
                      WHERE e.schemeid = s.id) AS exam_count
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {cohort} c ON c.id = s.cohortid
              WHERE $where
           ORDER BY c.name ASC, s.id ASC",
            $params
        );

        // Hydrate group lists.
        foreach ($schemes as $s) {
            $names = self::get_scheme_group_names((int) $s->id);
            $s->group_ids = array_keys($names);
            $s->group_names = array_values($names);
            $s->group_label = empty($names)
                ? ''
                : implode(', ', $s->group_names);
        }

        return array_values($schemes);
    }

    // Exam CRUD.

    /**
     * Add an exam to a draft scheme. Fails if the scheme is released
     * (structure is locked once released; admin must un-release to edit).
     * Does NOT validate the weight-total at this point - the page is
     * responsible for the strict 100% check before calling save_scheme().
     *
     * @param int $schemeid
     * @param string $name
     * @param string|null $level
     * @param float $weight
     * @param float $maxscore
     *
     * @return int New exam id
     */
    public static function add_exam(
        int $schemeid,
        string $name,
        ?string $level,
        float $weight,
        float $maxscore
    ): int {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        $scheme = self::require_scheme_for_edit($schemeid);
        $name = trim($name);
        if ($name === '') {
            throw new moodle_exception('es_err_exam_name_required', 'local_meetinghouse_transcript');
        }
        if ($level !== null && $level !== '' && !in_array($level, self::LEVELS, true)) {
            throw new moodle_exception('es_err_invalid_level', 'local_meetinghouse_transcript');
        }
        if ($weight < 0 || $weight > 100) {
            throw new moodle_exception('es_err_invalid_weight', 'local_meetinghouse_transcript');
        }
        if ($maxscore <= 0) {
            throw new moodle_exception('es_err_invalid_maxscore', 'local_meetinghouse_transcript');
        }

        $next = (int) $DB->get_field_sql(
            "SELECT COALESCE(MAX(sortorder), 0) + 1
               FROM {local_meetinghouse_transcript_exams} WHERE schemeid = ?",
            [$schemeid]
        );
        $now = time();
        $exam = (object) [
            'schemeid'     => $schemeid,
            'name'         => $name,
            'level'        => ($level !== null && $level !== '') ? $level : null,
            'weight'       => $weight,
            'maxscore'     => $maxscore,
            'sortorder'    => $next,
            'timecreated'  => $now,
            'timemodified' => $now,
        ];
        $id = (int) $DB->insert_record('local_meetinghouse_transcript_exams', $exam);
        // Touch scheme.
        $DB->set_field(
            'local_meetinghouse_transcript_exam_schemes',
            'timemodified',
            $now,
            ['id' => $schemeid]
        );
        return $id;
    }

    /**
     * Update an existing exam's name/level/weight/maxscore. A new maximum carries the stored scores with
     * it, so a student's percent on the exam stays what it was.
     *
     * @param int $examid
     * @param string $name
     * @param string|null $level
     * @param float $weight
     * @param float $maxscore
     *
     * @return int How many stored scores were rescaled.
     */
    public static function update_exam(
        int $examid,
        string $name,
        ?string $level,
        float $weight,
        float $maxscore
    ): int {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        $exam = $DB->get_record(
            'local_meetinghouse_transcript_exams',
            ['id' => $examid],
            '*',
            MUST_EXIST
        );
        self::require_scheme_for_edit($exam->schemeid);

        $name = trim($name);
        if ($name === '') {
            throw new moodle_exception('es_err_exam_name_required', 'local_meetinghouse_transcript');
        }
        if (
            $level !== null && $level !== '' && !in_array($level, self::LEVELS, true)
                && $level !== (string) $exam->level
        ) {
            throw new moodle_exception('es_err_invalid_level', 'local_meetinghouse_transcript');
        }
        if ($weight < 0 || $weight > 100) {
            throw new moodle_exception('es_err_invalid_weight', 'local_meetinghouse_transcript');
        }
        if ($maxscore <= 0) {
            throw new moodle_exception('es_err_invalid_maxscore', 'local_meetinghouse_transcript');
        }

        $now = time();
        $DB->update_record('local_meetinghouse_transcript_exams', (object) [
            'id'           => $examid,
            'name'         => $name,
            'level'        => ($level !== null && $level !== '') ? $level : null,
            'weight'       => $weight,
            'maxscore'     => $maxscore,
            'timemodified' => $now,
        ]);
        $DB->set_field(
            'local_meetinghouse_transcript_exam_schemes',
            'timemodified',
            $now,
            ['id' => $exam->schemeid]
        );

        $rescaled = 0;
        $oldmax = (float) $exam->maxscore;
        if ($oldmax > 0 && $maxscore != $oldmax) {
            foreach ($DB->get_records('local_meetinghouse_transcript_exam_grades', ['examid' => $examid]) as $grade) {
                $newscore = round((float) $grade->score / $oldmax * $maxscore, 2);
                $DB->update_record('local_meetinghouse_transcript_exam_grades', (object) [
                    'id' => $grade->id, 'score' => $newscore, 'timemodified' => $now]);
                self::log(
                    $examid,
                    (int) $grade->userid,
                    (int) $exam->schemeid,
                    'grade_rescale',
                    (float) $grade->score,
                    $newscore,
                    "maxscore {$oldmax} to {$maxscore}"
                );
                $rescaled++;
            }
        }
        return $rescaled;
    }

    /**
     * Delete an exam (and its grades). Refuses on a released scheme.
     *
     * @param int $examid
     */
    public static function delete_exam(int $examid): void {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:manageexamschemes',
            \context_system::instance()
        );

        $exam = $DB->get_record(
            'local_meetinghouse_transcript_exams',
            ['id' => $examid],
            '*',
            MUST_EXIST
        );
        self::require_scheme_for_edit($exam->schemeid);

        $tx = $DB->start_delegated_transaction();
        exam_integrity::delete_evidence('examid = ?', [$examid]);
        $DB->delete_records('local_meetinghouse_transcript_exam_grades', ['examid' => $examid]);
        self::delete_sittings_for([$examid]);
        exam_parts::forget_exams([$examid]);
        $DB->delete_records('local_meetinghouse_transcript_exams', ['id' => $examid]);
        $DB->set_field(
            'local_meetinghouse_transcript_exam_schemes',
            'timemodified',
            time(),
            ['id' => $exam->schemeid]
        );
        $tx->allow_commit();
    }

    /**
     * Return all exams in a scheme, sorted.
     *
     * @param int $schemeid
     *
     * @return stdClass[]
     */
    public static function get_exams(int $schemeid): array {
        global $DB;
        return array_values($DB->get_records(
            'local_meetinghouse_transcript_exams',
            ['schemeid' => $schemeid],
            'sortorder ASC, id ASC'
        ));
    }

    /**
     * Sum of weights across all exams in a scheme. Used by the strict
     * 100%-on-save validation.
     *
     * @param int $schemeid
     * @return float
     */
    public static function sum_weights(int $schemeid): float {
        global $DB;
        $sum = $DB->get_field_sql(
            "SELECT COALESCE(SUM(weight), 0)
               FROM {local_meetinghouse_transcript_exams} WHERE schemeid = ?",
            [$schemeid]
        );
        return (float) $sum;
    }

    /**
     * Strict weight validation: must sum to exactly 100 within tolerance.
     * Throws on failure with the actual sum in the error.
     *
     * @param int $schemeid
     */
    public static function validate_weights(int $schemeid): void {
        $sum = self::sum_weights($schemeid);
        if (abs($sum - 100.0) > self::WEIGHT_TOLERANCE) {
            throw new moodle_exception(
                'es_err_weights_not_100',
                'local_meetinghouse_transcript',
                '',
                round($sum, 3)
            );
        }
    }

    // Grade entry, lock, and unlock.

    /**
     * Set a student's score for an exam. Cell-level lock with grace
     * window: a teacher's first save creates the row unlocked, a
     * subsequent save by the SAME teacher within GRACE_SECONDS is
     * still allowed; after that, only a coordinator/admin with
     * unlockexamgrades can change it (which they do via unlock_cell()
     * followed by another set_grade()).
     *
     * @param int   $examid
     * @param int   $userid Student id
     * @param float $score
     */
    public static function set_grade(int $examid, int $userid, float $score): void {
        global $DB, $USER;

        // Accept the cap in system context OR in any course the user
        // is in. Teachers hold the cap via course-context role
        // assignment, not at the system level, so a strict
        // require_capability('...', system_context) would lock them
        // out even though they legitimately teach the relevant course.
        $sys = \context_system::instance();
        if (
            !has_capability('local/meetinghouse_transcript:enterexamgrades', $sys)
                && !get_user_capability_course(
                    'local/meetinghouse_transcript:enterexamgrades',
                    null,
                    true,
                    '',
                    'visible',
                    0
                )
        ) {
            throw new \required_capability_exception(
                $sys,
                'local/meetinghouse_transcript:enterexamgrades',
                'nopermissions',
                ''
            );
        }

        $exam = $DB->get_record(
            'local_meetinghouse_transcript_exams',
            ['id' => $examid],
            '*',
            MUST_EXIST
        );
        $scheme = $DB->get_record(
            'local_meetinghouse_transcript_exam_schemes',
            ['id' => $exam->schemeid],
            '*',
            MUST_EXIST
        );

        // The capability above can be held in any one course, so it says nothing about this
        // scheme. The grade entry page asks the two questions below before it calls here; they
        // are asked again so a caller that is not that page cannot write across schools or classes.
        if (!school_scope::can_see_cohort((int) $scheme->cohortid)) {
            throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
        }

        if ($score < 0) {
            throw new moodle_exception('es_err_negative_score', 'local_meetinghouse_transcript');
        }
        if ($score > $exam->maxscore) {
            throw new moodle_exception(
                'es_err_score_over_max',
                'local_meetinghouse_transcript',
                '',
                (object) ['score' => $score, 'max' => $exam->maxscore]
            );
        }
        // Enforce that the student is actually a member of the scheme's
        // cohort/group - prevents stray entries - and sits in a class the
        // grader may enter grades for: every class of the scheme for a
        // viewall holder, their own classes for a teacher.
        $gradeable = false;
        foreach (self::get_population_by_visible_group($scheme, (int) $USER->id) as $members) {
            if (in_array($userid, $members, true)) {
                $gradeable = true;
                break;
            }
        }
        if (!$gradeable) {
            throw new moodle_exception('es_err_user_not_in_group', 'local_meetinghouse_transcript');
        }

        $now = time();
        $existing = $DB->get_record(
            'local_meetinghouse_transcript_exam_grades',
            ['examid' => $examid, 'userid' => $userid]
        );

        if ($existing) {
            // A flagged score is evidence: it stays as it was until the flag is lifted.
            if ((int) $existing->flagged === 1) {
                throw new moodle_exception('es_err_cell_flagged', 'local_meetinghouse_transcript');
            }
            // Lock check: if locked AND outside grace window AND not the
            // same teacher who set it, reject. The unlock pathway is
            // unlock_cell() (which logs the unlock) then set_grade()
            // again from the unlock UI.
            if ((int) $existing->locked === 1) {
                $samegrader = ((int) $existing->gradedby === (int) $USER->id);
                $withingrace = ($existing->lockedat
                    && ($now - (int) $existing->lockedat) < self::GRACE_SECONDS);
                if (!($samegrader && $withingrace)) {
                    throw new moodle_exception('es_err_cell_locked', 'local_meetinghouse_transcript');
                }
            }

            $oldscore = (float) $existing->score;
            $action = ($oldscore != $score) ? 'grade_change' : 'grade_set';

            // The grace window runs from the first save, not the latest: a
            // teacher re-saving inside it must not keep the cell open for ever.
            $ingrace = (int) $existing->locked === 1 && $existing->lockedat;
            $DB->update_record('local_meetinghouse_transcript_exam_grades', (object) [
                'id'           => $existing->id,
                'score'        => $score,
                'gradedby'     => (int) $USER->id,
                'timegraded'   => $now,
                'locked'       => 1,
                'lockedat'     => $ingrace ? (int) $existing->lockedat : $now,
                'source'       => self::SOURCE_TYPED,
                'timemodified' => $now,
            ]);
            self::log(
                $examid,
                $userid,
                $exam->schemeid,
                $action,
                $oldscore,
                $score,
                null
            );
        } else {
            // First write: lock immediately, grace window applies.
            try {
                $DB->insert_record('local_meetinghouse_transcript_exam_grades', (object) [
                    'examid'       => $examid,
                    'userid'       => $userid,
                    'score'        => $score,
                    'gradedby'     => (int) $USER->id,
                    'timegraded'   => $now,
                    'locked'       => 1,
                    'lockedat'     => $now,
                    'source'       => self::SOURCE_TYPED,
                    'timecreated'  => $now,
                    'timemodified' => $now,
                ]);
            } catch (\dml_write_exception $e) {
                // Somebody else filled the cell since it was read above, and what they wrote is locked.
                throw self::has_row($examid, $userid)
                    ? new moodle_exception('es_err_cell_locked', 'local_meetinghouse_transcript') : $e;
            }
            self::log(
                $examid,
                $userid,
                $exam->schemeid,
                'grade_set',
                null,
                $score,
                null
            );
        }
    }

    /**
     * Coordinator/admin breaks a cell lock. After this returns, the
     * next call to set_grade() for the same (examid, userid) will go
     * through, regardless of which teacher did the original entry.
     *
     * @param int $examid
     * @param int $userid
     * @param string $reason
     */
    public static function unlock_cell(int $examid, int $userid, string $reason = ''): void {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:unlockexamgrades',
            \context_system::instance()
        );

        $existing = $DB->get_record(
            'local_meetinghouse_transcript_exam_grades',
            ['examid' => $examid, 'userid' => $userid]
        );
        if (!$existing) {
            throw new moodle_exception('es_err_no_grade_to_unlock', 'local_meetinghouse_transcript');
        }
        $exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $examid]);
        $cohortid = $exam
            ? $DB->get_field('local_meetinghouse_transcript_exam_schemes', 'cohortid', ['id' => $exam->schemeid]) : 0;
        if (!$cohortid || !school_scope::can_see_cohort((int) $cohortid)) {
            throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
        }
        if ((int) $existing->flagged === 1) {
            throw new moodle_exception('es_err_cell_flagged', 'local_meetinghouse_transcript');
        }

        $now = time();
        $DB->update_record('local_meetinghouse_transcript_exam_grades', (object) [
            'id'           => $existing->id,
            'locked'       => 0,
            'lockedat'     => null,
            'timemodified' => $now,
        ]);
        self::log(
            $examid,
            $userid,
            (int) $exam->schemeid,
            'cell_unlock',
            (float) $existing->score,
            (float) $existing->score,
            $reason !== '' ? $reason : null
        );
    }

    // Scores worked out from the parts of an exam.

    /**
     * Write, change or take back the score an exam's parts add up to.
     *
     * For the exam gradebook, which checks the reader's rights and school before it calls, and for its
     * nightly run, which has no user. A typed or carried score and a flagged one are never touched. Once the scheme
     * is released the students have seen the score, so it changes only when a part that had no mark got one,
     * and it is never taken away.
     *
     * @param int $examid
     * @param int $userid
     * @param float|null $score Out of the exam's maximum; null when the parts give no score any more
     * @param bool $late A missing part was filled, which a released scheme lets through
     * @return bool Whether the stored score changed
     */
    public static function set_from_parts(int $examid, int $userid, ?float $score, bool $late = false): bool {
        global $DB;

        $exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $examid], '*', MUST_EXIST);
        $state = $DB->get_field(
            'local_meetinghouse_transcript_exam_schemes',
            'state',
            ['id' => $exam->schemeid],
            MUST_EXIST
        );
        if ($state === 'released' && (!$late || $score === null)) {
            return false;
        }
        if ($score !== null) {
            $score = round(min(max($score, 0), (float) $exam->maxscore), 2);
        }
        $row = $DB->get_record('local_meetinghouse_transcript_exam_grades', ['examid' => $examid, 'userid' => $userid]);
        if ($row && ($row->source !== self::SOURCE_PARTS || (int) $row->flagged === 1)) {
            return false;
        }
        $old = $row ? (float) $row->score : null;
        if ($old === $score) {
            return false;
        }

        $write = static function () use ($DB, $exam, $userid, $score, $row, $old): void {
            $now = time();
            if ($score === null) {
                exam_integrity::delete_evidence('id = ?', [$row->id]);
                $DB->delete_records('local_meetinghouse_transcript_exam_grades', ['id' => $row->id]);
            } else {
                // No lock time: the half hour in which a teacher may change a score is for the one who typed it.
                // No grader either: this runs on the student's own submission and in cron, where the user at
                // hand graded nothing. The history row says who set it off.
                $record = (object) [
                    'examid'       => (int) $exam->id,
                    'userid'       => $userid,
                    'score'        => $score,
                    'gradedby'     => 0,
                    'timegraded'   => $now,
                    'locked'       => 1,
                    'lockedat'     => null,
                    'source'       => self::SOURCE_PARTS,
                    'timemodified' => $now,
                ];
                if ($row) {
                    $record->id = $row->id;
                    $DB->update_record('local_meetinghouse_transcript_exam_grades', $record);
                } else {
                    $record->timecreated = $now;
                    $DB->insert_record('local_meetinghouse_transcript_exam_grades', $record);
                }
            }
            $action = $score === null ? 'parts_clear' : 'parts_set';
            self::log((int) $exam->id, $userid, (int) $exam->schemeid, $action, $old, $score, null);
        };
        try {
            self::together($write);
        } catch (\dml_write_exception $e) {
            if ($row || $DB->is_transaction_started() || !self::has_row($examid, $userid)) {
                throw $e;
            }
            // The student's first score was written since it was read above. Now there is a row to go by.
            return self::set_from_parts($examid, $userid, $score, $late);
        }
        return true;
    }

    /**
     * Do some writes as one. When one of them fails they are all taken back and the failure is thrown on.
     *
     * A caller that catches the failure and goes on would otherwise write into a transaction nobody ends, and lose
     * everything it writes after that.
     *
     * @param callable $write
     */
    public static function together(callable $write): void {
        global $DB;

        $tx = $DB->start_delegated_transaction();
        try {
            $write();
            $tx->allow_commit();
        } catch (\Throwable $e) {
            if (!$tx->is_disposed()) {
                $tx->rollback($e);
            }
            throw $e;
        }
    }

    /**
     * Does a student have a score on an exam?
     *
     * @param int $examid
     * @param int $userid
     * @return bool
     */
    private static function has_row(int $examid, int $userid): bool {
        global $DB;
        return $DB->record_exists('local_meetinghouse_transcript_exam_grades', ['examid' => $examid, 'userid' => $userid]);
    }

    /**
     * Take a typed or carried score away, so that the parts of the exam count again.
     *
     * @param int $examid
     * @param int $userid
     * @param string $reason Required: the score leaves the sheet, and the history keeps why
     */
    public static function drop_typed_score(int $examid, int $userid, string $reason): void {
        global $DB;

        require_capability('local/meetinghouse_transcript:unlockexamgrades', \context_system::instance());
        $reason = trim($reason);
        if ($reason === '') {
            throw new moodle_exception('es_err_flag_note', 'local_meetinghouse_transcript');
        }
        [$row, $exam, $scheme] = self::stored_grade($examid, $userid);
        if ($row->source === self::SOURCE_PARTS) {
            return;
        }
        if ($scheme->state === 'released') {
            throw new moodle_exception('es_err_scheme_released_locked', 'local_meetinghouse_transcript');
        }
        if ((int) $row->flagged === 1) {
            throw new moodle_exception('es_err_cell_flagged', 'local_meetinghouse_transcript');
        }
        $tx = $DB->start_delegated_transaction();
        exam_integrity::delete_evidence('id = ?', [$row->id]);
        $DB->delete_records('local_meetinghouse_transcript_exam_grades', ['id' => $row->id]);
        self::log($examid, $userid, (int) $exam->schemeid, 'typed_clear', (float) $row->score, null, $reason);
        $tx->allow_commit();
    }

    // Academic integrity.

    /**
     * Count an exam score as zero for an academic integrity breach. The score earned stays on the record.
     *
     * @param int $examid
     * @param int $userid
     * @param string $note What happened; required
     */
    public static function flag_integrity(int $examid, int $userid, string $note): void {
        global $USER;
        self::set_flag($examid, $userid, trim($note), [
            'flagged'     => 1,
            'flaggedby'   => (int) $USER->id,
            'timeflagged' => time(),
            'flagnote'    => trim($note),
        ], 'integrity_flag');
    }

    /**
     * Lift an integrity flag, so that the score earned counts again.
     *
     * @param int $examid
     * @param int $userid
     * @param string $note Why; required
     */
    public static function lift_integrity(int $examid, int $userid, string $note): void {
        self::set_flag($examid, $userid, trim($note), [
            'flagged'     => 0,
            'flaggedby'   => null,
            'timeflagged' => null,
            'flagnote'    => null,
        ], 'integrity_lift');
        // While the flag was on, the parts of the exam stood still too.
        exam_parts::flag_lifted($examid, $userid);
    }

    /**
     * Put an integrity flag on or off, with its line in the history.
     *
     * @param int $examid
     * @param int $userid
     * @param string $note
     * @param array $fields The flag's columns
     * @param string $action History action
     */
    private static function set_flag(int $examid, int $userid, string $note, array $fields, string $action): void {
        global $DB;

        require_capability('local/meetinghouse_transcript:flagintegrity', \context_system::instance());
        if ($note === '') {
            throw new moodle_exception('es_err_flag_note', 'local_meetinghouse_transcript');
        }
        [$row, $exam] = self::stored_grade($examid, $userid);
        if ((int) $row->flagged === $fields['flagged']) {
            return;
        }
        $tx = $DB->start_delegated_transaction();
        $DB->update_record(
            'local_meetinghouse_transcript_exam_grades',
            (object) ($fields + ['id' => $row->id, 'timemodified' => time()])
        );
        $score = (float) $row->score;
        self::log(
            $examid,
            $userid,
            (int) $exam->schemeid,
            $action,
            $fields['flagged'] ? $score : 0.0,
            $fields['flagged'] ? 0.0 : $score,
            $note
        );
        $tx->allow_commit();
    }

    /**
     * A stored score with its exam and scheme, for a viewer whose schools include the cohort.
     *
     * @param int $examid
     * @param int $userid
     * @return array [grade row, exam, scheme]
     */
    private static function stored_grade(int $examid, int $userid): array {
        global $DB;

        $exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $examid]);
        $scheme = $exam ? $DB->get_record('local_meetinghouse_transcript_exam_schemes', ['id' => $exam->schemeid]) : null;
        if (!$scheme || !school_scope::can_see_cohort((int) $scheme->cohortid)) {
            throw new moodle_exception('es_err_no_access', 'local_meetinghouse_transcript');
        }
        $row = $DB->get_record('local_meetinghouse_transcript_exam_grades', ['examid' => $examid, 'userid' => $userid]);
        if (!$row) {
            throw new moodle_exception('es_err_no_grade', 'local_meetinghouse_transcript');
        }
        return [$row, $exam, $scheme];
    }

    /**
     * The score that counts: the one earned, or zero under an integrity flag.
     *
     * @param stdClass $row A grade row with score and flagged
     * @return float
     */
    public static function counted(stdClass $row): float {
        return (int) $row->flagged === 1 ? 0.0 : (float) $row->score;
    }

    /**
     * counted() for a query.
     *
     * @param string $alias Alias of the exam grades table
     * @return string SQL expression
     */
    public static function counted_sql(string $alias): string {
        return "CASE WHEN {$alias}.flagged = 1 THEN 0 ELSE {$alias}.score END";
    }

    /**
     * Return all grades for a scheme as a [userid][examid] => stdClass
     * map. Each value carries score, locked, gradedby, timegraded, source
     * and the integrity flag; counted() gives the score that counts. Used by the teacher entry grid and the student my-grades view.
     *
     * @param int $schemeid
     * @return array
     */
    public static function get_grades_matrix(int $schemeid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT eg.id, eg.examid, eg.userid, eg.score, eg.locked,
                    eg.lockedat, eg.gradedby, eg.timegraded, eg.source,
                    eg.flagged, eg.flaggedby, eg.timeflagged, eg.flagnote
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
              WHERE e.schemeid = ?",
            [$schemeid]
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->userid][(int) $r->examid] = $r;
        }
        return $out;
    }

    // Release / un-release.

    /**
     * Flip a scheme draft -> released. Validates that weights sum to
     * 100 (strict) before allowing the flip - you cannot release a
     * scheme that doesn't add up.
     *
     * @param int $schemeid
     */
    public static function release_scheme(int $schemeid): void {
        global $DB, $USER;

        require_capability(
            'local/meetinghouse_transcript:releaseexamgrades',
            \context_system::instance()
        );

        $scheme = $DB->get_record(
            'local_meetinghouse_transcript_exam_schemes',
            ['id' => $schemeid],
            '*',
            MUST_EXIST
        );

        if ($scheme->state === 'released') {
            return; // Idempotent.
        }
        self::validate_weights($schemeid);
        if (
            self::sum_weights($schemeid) === 0.0
            || $DB->count_records(
                'local_meetinghouse_transcript_exams',
                ['schemeid' => $schemeid]
            ) === 0
        ) {
            throw new moodle_exception('es_err_no_exams', 'local_meetinghouse_transcript');
        }

        $now = time();
        $DB->update_record('local_meetinghouse_transcript_exam_schemes', (object) [
            'id'           => $schemeid,
            'state'        => 'released',
            'releasedby'   => (int) $USER->id,
            'releasedat'   => $now,
            'timemodified' => $now,
        ]);
        self::log(null, null, $schemeid, 'scheme_release', null, null, null);
        self::notify_students($schemeid, 'grades_released');
    }

    /**
     * Flip released -> draft. Confirmation dialog handled in the page;
     * the engine just records the change with an optional reason note.
     *
     * @param int $schemeid
     * @param string $reason
     */
    public static function unrelease_scheme(int $schemeid, string $reason = ''): void {
        global $DB;

        require_capability(
            'local/meetinghouse_transcript:releaseexamgrades',
            \context_system::instance()
        );

        $scheme = $DB->get_record(
            'local_meetinghouse_transcript_exam_schemes',
            ['id' => $schemeid],
            '*',
            MUST_EXIST
        );
        if ($scheme->state === 'draft') {
            return; // Idempotent.
        }

        $now = time();
        $DB->update_record('local_meetinghouse_transcript_exam_schemes', (object) [
            'id'           => $schemeid,
            'state'        => 'draft',
            'releasedby'   => null,
            'releasedat'   => null,
            'timemodified' => $now,
        ]);
        self::log(
            null,
            null,
            $schemeid,
            'scheme_unrelease',
            null,
            null,
            $reason !== '' ? $reason : null
        );
        self::notify_students($schemeid, 'grades_unreleased');
    }

    /**
     * Tell every student on the scheme that their grades went out, or were
     * taken back. The level is named by the courses the scheme's groups sit in.
     *
     * @param int    $schemeid
     * @param string $event grades_released or grades_unreleased, a message provider name
     * @return int Students told
     */
    private static function notify_students(int $schemeid, string $event): int {
        global $DB, $USER;

        $scheme = $DB->get_record('local_meetinghouse_transcript_exam_schemes', ['id' => $schemeid]);
        if (!$scheme) {
            return 0;
        }
        $population = self::get_population($scheme);
        if (!$population) {
            return 0;
        }
        $groupids = self::get_scheme_groups($schemeid);
        [$gin, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
        $levels = $DB->get_fieldset_sql(
            "SELECT DISTINCT c.shortname
               FROM {groups} g
               JOIN {course} c ON c.id = g.courseid
              WHERE g.id $gin
           ORDER BY c.shortname",
            $gparams
        );
        $a = (object) [
            'level' => format_string(implode(', ', $levels)),
            'cohort' => format_string((string) $DB->get_field('cohort', 'name', ['id' => $scheme->cohortid])),
        ];
        $url = new \moodle_url('/local/meetinghouse_transcript/my_grades.php');
        $sent = 0;
        foreach ($population as $userid) {
            $student = \core_user::get_user($userid);
            if (!$student || $student->deleted) {
                continue;
            }
            $message = new \core\message\message();
            $message->component         = 'local_meetinghouse_transcript';
            $message->name              = $event;
            $message->userfrom          = $USER;
            $message->userto            = $student;
            $message->subject           = get_string('notify_' . $event . '_subject', 'local_meetinghouse_transcript', $a);
            $message->fullmessage       = get_string('notify_' . $event . '_body', 'local_meetinghouse_transcript', $a);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml   = '';
            $message->smallmessage      = $message->subject;
            $message->notification      = 1;
            $message->contexturl        = $url;
            $message->contexturlname    = get_string('es_my_title', 'local_meetinghouse_transcript');
            try {
                message_send($message);
                $sent++;
            } catch (\Throwable $e) {
                debugging('exam_scheme_engine: notice to user ' . $userid . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        return $sent;
    }

    /**
     * Grade cells with nothing in them: students in the scheme times exams, less the scores entered.
     * A blank counts as zero in a released total, so whoever releases should know.
     *
     * @param int $schemeid
     * @return int
     */
    public static function count_blank_cells(int $schemeid): int {
        global $DB;

        $scheme = $DB->get_record('local_meetinghouse_transcript_exam_schemes', ['id' => $schemeid], '*', MUST_EXIST);
        $population = self::get_population($scheme);
        $examids = array_column(self::get_exams($schemeid), 'id');
        if (!$population || !$examids) {
            return 0;
        }
        [$uin, $uparams] = $DB->get_in_or_equal($population, SQL_PARAMS_NAMED, 'u');
        [$ein, $eparams] = $DB->get_in_or_equal($examids, SQL_PARAMS_NAMED, 'e');
        $entered = $DB->count_records_select(
            'local_meetinghouse_transcript_exam_grades',
            "userid $uin AND examid $ein",
            $uparams + $eparams
        );

        return count($population) * count($examids) - $entered;
    }

    // Compute weighted totals.

    /**
     * Compute a student's running weighted total for a scheme:
     *   sum over exams of (score / maxscore * weight)
     * Returns null if no grades have been entered yet.
     *
     * @param int $schemeid
     * @param int $userid
     * @return float|null Percentage 0-100, or null
     */
    public static function compute_total(int $schemeid, int $userid): ?float {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT e.id, e.weight, e.maxscore, " . self::counted_sql('eg') . " AS score
               FROM {local_meetinghouse_transcript_exams} e
          LEFT JOIN {local_meetinghouse_transcript_exam_grades} eg
                  ON eg.examid = e.id AND eg.userid = ?
              WHERE e.schemeid = ?",
            [$userid, $schemeid]
        );
        $total = 0.0;
        $hasany = false;
        foreach ($rows as $r) {
            if ($r->score === null) {
                continue;
            }
            $hasany = true;
            $max = (float) $r->maxscore;
            if ($max <= 0) {
                continue;
            }
            $pct = ((float) $r->score) / $max;
            $total += $pct * ((float) $r->weight);
        }
        return $hasany ? round($total, 2) : null;
    }

    /**
     * Bulk form of the figure the transcript prints: each student's weighted total on the most recently
     * released scheme they sit in. For readers that walk a whole cohort.
     *
     * @param int[] $userids
     * @param int $cohortid The program that asks: only results of its school count. 0 for every school
     * @return array<int,float> Userid to total; students with no released scheme or no grade on it are absent.
     */
    public static function latest_released_totals(array $userids, int $cohortid = 0): array {
        global $DB;

        $schemeof = array_map(fn($r) => $r['schemeid'], self::latest_released_schemes($userids, $cohortid));
        if (empty($schemeof)) {
            return [];
        }

        [$sin, $sparams] = $DB->get_in_or_equal(array_values(array_unique($schemeof)), SQL_PARAMS_NAMED, 's');
        [$uin, $uparams] = $DB->get_in_or_equal(array_keys($schemeof), SQL_PARAMS_NAMED, 'u');
        $grades = $DB->get_recordset_sql(
            "SELECT eg.id, eg.userid, " . self::counted_sql('eg') . " AS score, e.schemeid, e.weight, e.maxscore
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
              WHERE e.schemeid $sin
                AND eg.userid $uin",
            $sparams + $uparams
        );
        $totals = [];
        foreach ($grades as $g) {
            $uid = (int) $g->userid;
            if ($schemeof[$uid] === (int) $g->schemeid && (float) $g->maxscore > 0) {
                $totals[$uid] = ($totals[$uid] ?? 0.0) + (float) $g->score / (float) $g->maxscore * (float) $g->weight;
            }
        }
        $grades->close();

        return array_map(fn($t) => round($t, 2), $totals);
    }

    /**
     * The level each student's latest released total belongs to: the short name of the course whose
     * group the scheme reached them through. A warning names it, because during the next level that
     * total is still the released one.
     *
     * @param int[] $userids
     * @param int $cohortid As for latest_released_totals()
     * @return array userid => course short name
     */
    public static function latest_released_levels(array $userids, int $cohortid = 0): array {
        global $DB;

        $latest = self::latest_released_schemes($userids, $cohortid);
        if (empty($latest)) {
            return [];
        }
        $groupids = array_values(array_unique(array_column($latest, 'groupid')));
        [$gin, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'g');
        $names = $DB->get_records_sql_menu(
            "SELECT g.id, c.shortname
               FROM {groups} g
               JOIN {course} c ON c.id = g.courseid
              WHERE g.id $gin",
            $gparams
        );
        $levels = [];
        foreach ($latest as $uid => $r) {
            if (isset($names[$r['groupid']])) {
                $levels[$uid] = format_string($names[$r['groupid']]);
            }
        }
        return $levels;
    }

    /**
     * Each student's most recently released scheme and the group it reached them through.
     *
     * @param int[] $userids
     * @param int $cohortid As for latest_released_totals()
     * @return array userid => ['schemeid' => int, 'groupid' => int]
     */
    private static function latest_released_schemes(array $userids, int $cohortid): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT " . $DB->sql_concat('cm.userid', "'-'", 's.id', "'-'", 'gm.groupid') . " AS id,
                    cm.userid, s.id AS schemeid, s.cohortid, gm.groupid, s.releasedat
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {cohort_members} cm ON cm.cohortid = s.cohortid
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
               JOIN {groups_members} gm ON gm.groupid = sg.groupid AND gm.userid = cm.userid
              WHERE s.state = 'released'
                AND cm.userid $uin
           ORDER BY s.releasedat ASC, s.id ASC",
            $uparams
        );
        $school = $cohortid ? school_scope::of_same_school($cohortid, array_column($rows, 'cohortid')) : null;
        $latest = [];
        foreach ($rows as $row) {
            if ($school === null || in_array((int) $row->cohortid, $school, true)) {
                $latest[(int) $row->userid] = ['schemeid' => (int) $row->schemeid, 'groupid' => (int) $row->groupid];
            }
        }
        return $latest;
    }

    // Population helpers.

    /**
     * Member ids for a scheme: cohort members who are also in (the union of group members
     * across all junction-linked groups).
     *
     * If a scheme has no groups linked, returns an empty array (NOT
     * the whole cohort) - this is the new model. An admin who wants
     * everyone must tick every group's checkbox.
     *
     * @param stdClass $scheme
     *
     * @return int[]
     */
    public static function get_population(stdClass $scheme): array {
        global $DB;

        $cohortmembers = $DB->get_fieldset_select(
            'cohort_members',
            'userid',
            'cohortid = ?',
            [$scheme->cohortid]
        );
        if (empty($cohortmembers)) {
            return [];
        }

        $groupids = self::get_scheme_groups((int) $scheme->id);
        if (empty($groupids)) {
            return [];
        }

        [$insql, $inparams] = $DB->get_in_or_equal(
            $groupids,
            SQL_PARAMS_NAMED,
            'g'
        );
        $groupmembers = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {groups_members}
              WHERE groupid $insql",
            $inparams
        );
        if (empty($groupmembers)) {
            return [];
        }

        // Population = cohort_members AND groups_members, minus staff. A teacher
        // is sometimes added to a class group for messaging or scheduling,
        // and may also be a cohort member; either way they must not appear
        // in the gradebook roster.
        $staff = self::get_excluded_userids_for_scheme($scheme)
            + self::left_scheme_userids($scheme, array_map('intval', $groupmembers));

        $cohortset = array_flip(array_map('intval', $cohortmembers));
        $out = [];
        foreach ($groupmembers as $uid) {
            $uid = (int) $uid;
            if (isset($cohortset[$uid]) && !isset($staff[$uid])) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    /**
     * Cheap membership probe used by set_grade() guards.
     *
     * @param int $userid
     * @param stdClass $scheme
     * @return bool
     */
    public static function user_is_in_scheme_population(int $userid, stdClass $scheme): bool {
        $pop = self::get_population($scheme);
        return in_array((int) $userid, $pop, true);
    }

    /**
     * Subset of the scheme's groups that the calling user is permitted
     * to see, as [groupid => groupname] alphabetised by name. Used by
     * the entry page to auto-restrict each teacher's roster.
     *
     * Rule: viewall (managers, coordinators, admins) sees all the
     * scheme's groups. Plain teachers see only groups whose host
     * course is one they teach (editingteacher / teacher archetypes).
     *
     * @param stdClass $scheme
     * @param int $userid
     *
     * @return array<int,string>
     */
    public static function get_visible_groups_for_user(
        stdClass $scheme,
        int $userid
    ): array {
        global $DB;

        $allnames = self::get_scheme_group_names((int) $scheme->id);
        if (empty($allnames)) {
            return [];
        }

        $sys = \context_system::instance();
        if (has_capability('local/meetinghouse_transcript:viewall', $sys, $userid)) {
            return $allnames;
        }

        // The person a sitting names for grade entry sees that sitting's class,
        // whether or not they teach its course.
        $entrygroups = $DB->get_fieldset_sql(
            "SELECT DISTINCT st.groupid
               FROM {local_meetinghouse_transcript_exam_sittings} st
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              WHERE e.schemeid = :sid AND st.gradeentryid = :uid AND st.status <> 'orphaned'",
            ['sid' => (int) $scheme->id, 'uid' => $userid]
        );
        $entryset = array_flip(array_map('intval', $entrygroups));

        // Teacher path: keep only groups whose course this user teaches.
        $teacherroles = get_archetype_roles('editingteacher')
                      + get_archetype_roles('teacher');
        $roleids = array_map(static fn($r) => (int) $r->id, $teacherroles);
        if (empty($roleids)) {
            return array_filter($allnames, static fn($name, $gid) => isset($entryset[(int) $gid]), ARRAY_FILTER_USE_BOTH);
        }

        $groupids = array_keys($allnames);
        [$ginsql, $ginparams] = $DB->get_in_or_equal(
            $groupids,
            SQL_PARAMS_NAMED,
            'g'
        );
        [$rinsql, $rinparams] = $DB->get_in_or_equal(
            $roleids,
            SQL_PARAMS_NAMED,
            'r'
        );

        $allowedgids = $DB->get_fieldset_sql(
            "SELECT DISTINCT g.id
               FROM {groups} g
               JOIN {context} ctx ON ctx.instanceid = g.courseid
                                  AND ctx.contextlevel = 50
               JOIN {role_assignments} ra ON ra.contextid = ctx.id
                                          AND ra.userid = :uid
                                          AND ra.roleid $rinsql
              WHERE g.id $ginsql",
            array_merge(['uid' => $userid], $ginparams, $rinparams)
        );
        $allowedset = array_flip(array_map('intval', $allowedgids)) + $entryset;
        if (empty($allowedset)) {
            return [];
        }
        return array_filter(
            $allnames,
            static fn($name, $gid) => isset($allowedset[(int) $gid]),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Build a [groupid => [userid, ...]] map for the scheme, restricted
     * to the user-visible group set. A student in multiple visible
     * groups appears under each one (rare in practice but reflects
     * Moodle's data model honestly).
     *
     * Returns groupid keys ordered by group name ascending.
     *
     * @param stdClass $scheme
     * @param int $userid
     *
     * @return array<int,int[]>
     */
    public static function get_population_by_visible_group(
        stdClass $scheme,
        int $userid
    ): array {
        global $DB;

        $visible = self::get_visible_groups_for_user($scheme, $userid);
        if (empty($visible)) {
            return [];
        }

        $cohortmembers = $DB->get_fieldset_select(
            'cohort_members',
            'userid',
            'cohortid = ?',
            [$scheme->cohortid]
        );
        if (empty($cohortmembers)) {
            return [];
        }
        $cohortset = array_flip(array_map('intval', $cohortmembers));

        // Same staff-exclusion logic as get_population(). A user holding
        // editingteacher / teacher / manager / coursecreator in any of
        // the scheme's host courses is not a gradee, even if they are
        // also a cohort + group member.
        $staff = self::get_excluded_userids_for_scheme($scheme);
        if (!empty($visible)) {
            [$vin, $vparams] = $DB->get_in_or_equal(array_keys($visible), SQL_PARAMS_NAMED, 'vg');
            $staff += self::left_scheme_userids($scheme, array_map(
                'intval',
                $DB->get_fieldset_select('groups_members', 'userid', "groupid $vin", $vparams)
            ));
        }

        $out = [];
        foreach ($visible as $gid => $gname) {
            $members = $DB->get_fieldset_select(
                'groups_members',
                'userid',
                'groupid = ?',
                [$gid]
            );
            $intersect = [];
            foreach ($members as $uid) {
                $uid = (int) $uid;
                if (isset($cohortset[$uid]) && !isset($staff[$uid])) {
                    $intersect[] = $uid;
                }
            }
            $out[(int) $gid] = $intersect;
        }
        return $out;
    }

    /**
     * Group members who no longer belong on this scheme's grade sheet.
     *
     * A student dismissed from the scheme's cohort is gone from it. A student
     * who left the course stays only if they already hold a grade here, or a
     * mark on a part of an exam: nobody is asked to grade someone who left,
     * while a finished level's marks stay on the sheet. Dropping those would repeat what the Completed group did.
     *
     * @param stdClass $scheme
     * @param int[] $userids
     * @return array<int,bool> userid => true
     */
    private static function left_scheme_userids(stdClass $scheme, array $userids): array {
        global $DB;

        if (empty($userids)) {
            return [];
        }
        $out = student_status::dismissed($userids, (int) $scheme->cohortid);

        $groupids = self::get_scheme_groups((int) $scheme->id);
        if (empty($groupids)) {
            return $out;
        }
        [$gin, $gparams] = $DB->get_in_or_equal($groupids, SQL_PARAMS_NAMED, 'lg');
        $left = student_status::suspended($userids);
        foreach ($DB->get_fieldset_sql("SELECT DISTINCT courseid FROM {groups} WHERE id $gin", $gparams) as $courseid) {
            $left += student_status::former_in_course((int) $courseid, $userids);
        }
        if (empty($left)) {
            return $out;
        }

        [$uin, $uparams] = $DB->get_in_or_equal(array_keys($left), SQL_PARAMS_NAMED, 'lu');
        $uparams['lscheme'] = (int) $scheme->id;
        $graded = $DB->get_fieldset_sql(
            "SELECT DISTINCT g.userid
               FROM {local_meetinghouse_transcript_exam_grades} g
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = g.examid
              WHERE e.schemeid = :lscheme AND g.userid $uin AND g.score IS NOT NULL",
            $uparams
        );
        $graded = array_merge($graded, exam_parts::with_marks((int) $scheme->id, array_keys($left)));
        return $out + array_diff_key($left, array_flip(array_map('intval', $graded)));
    }

    /**
     * Userids to exclude from the scheme population because they hold a
     * staff-archetype role in any of the scheme's host courses. Returns
     * a [userid => true] flip-map for cheap isset() lookups.
     *
     * Excluded archetypes: editingteacher, teacher, manager, coursecreator.
     * Site-level admins and managers are not enumerated here - they are
     * handled by the cohort/group membership filter (an admin who isn't
     * a cohort member won't appear anyway).
     *
     * @param stdClass $scheme
     *
     * @return array<int,bool>
     */
    private static function get_excluded_userids_for_scheme(stdClass $scheme): array {
        global $DB;

        $groupids = self::get_scheme_groups((int) $scheme->id);
        if (empty($groupids)) {
            return [];
        }

        // Resolve host courses for these groups.
        [$ginsql, $ginparams] = $DB->get_in_or_equal(
            $groupids,
            SQL_PARAMS_NAMED,
            'g'
        );
        $courseids = $DB->get_fieldset_sql(
            "SELECT DISTINCT courseid FROM {groups} WHERE id $ginsql",
            $ginparams
        );
        if (empty($courseids)) {
            return [];
        }

        // Roles to exclude: anyone with staff archetypes at the host
        // course context.
        $staffroles = get_archetype_roles('editingteacher')
                    + get_archetype_roles('teacher')
                    + get_archetype_roles('manager')
                    + get_archetype_roles('coursecreator');
        $roleids = array_map(static fn($r) => (int) $r->id, $staffroles);
        if (empty($roleids)) {
            return [];
        }

        // Resolve course contexts and find role assignments at them.
        $ctxids = [];
        foreach ($courseids as $cid) {
            $ctx = \context_course::instance((int) $cid, IGNORE_MISSING);
            if ($ctx) {
                $ctxids[] = (int) $ctx->id;
            }
        }
        if (empty($ctxids)) {
            return [];
        }

        [$cinsql, $cinparams] = $DB->get_in_or_equal(
            $ctxids,
            SQL_PARAMS_NAMED,
            'c'
        );
        [$rinsql, $rinparams] = $DB->get_in_or_equal(
            $roleids,
            SQL_PARAMS_NAMED,
            'r'
        );
        $rows = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {role_assignments}
              WHERE contextid $cinsql
                AND roleid $rinsql",
            array_merge($cinparams, $rinparams)
        );
        return array_flip(array_map('intval', $rows));
    }

    // Internals.

    /**
     * Returns the scheme record, throwing if it's released (structure
     * is frozen until un-release). Used by exam-CRUD methods that
     * mutate scheme structure.
     *
     * @param int $schemeid
     * @return stdClass
     */
    private static function require_scheme_for_edit(int $schemeid): stdClass {
        global $DB;
        $scheme = $DB->get_record(
            'local_meetinghouse_transcript_exam_schemes',
            ['id' => $schemeid],
            '*',
            MUST_EXIST
        );
        if ($scheme->state === 'released') {
            throw new moodle_exception(
                'es_err_scheme_released_locked',
                'local_meetinghouse_transcript'
            );
        }
        return $scheme;
    }

    /**
     * Append a row to the audit log. Always silent on failure - the
     * audit trail must never block a user-facing write.
     *
     * @param int|null $examid
     * @param int|null $userid
     * @param int|null $schemeid
     * @param string $action
     * @param float|null $oldscore
     * @param float|null $newscore
     * @param string|null $note
     */
    private static function log(
        ?int $examid,
        ?int $userid,
        ?int $schemeid,
        string $action,
        ?float $oldscore,
        ?float $newscore,
        ?string $note
    ): void {
        global $DB, $USER;
        try {
            $DB->insert_record('local_meetinghouse_transcript_exam_grade_history', (object) [
                'examid'      => $examid,
                'userid'      => $userid,
                'schemeid'    => $schemeid,
                'action'      => $action,
                'oldscore'    => $oldscore,
                'newscore'    => $newscore,
                'changedby'   => (int) $USER->id,
                'note'        => $note,
                'timechanged' => time(),
            ]);
        } catch (\Throwable $e) {
            debugging('exam_scheme_engine: audit log write failed: '
                . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}
