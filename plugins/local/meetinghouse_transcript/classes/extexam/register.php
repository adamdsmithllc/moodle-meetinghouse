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
 * The English exams register: every write to its results table.
 *
 * The English exams register: every write to local_meetinghouse_transcript_extexam, its
 * log and its score report files goes through here, and so does every
 * decision about who may see a row. Pages call this and never touch the
 * tables or the file area themselves.
 *
 * Scope (design 5.2, partition rule of 2026-10-01): site admins see every
 * row; staff see rows anchored to cohorts of their own schools; a row with
 * no cohort is for site admins only; a student sees only their own rows.
 * A row the viewer may not see fails exactly like a row that does not
 * exist, so an id from another school reveals nothing.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class register {
    /** Table names. */
    public const TABLE = 'local_meetinghouse_transcript_extexam';
    /** Table of the register's change log. */
    public const LOGTABLE = 'local_meetinghouse_transcript_extexam_log';

    /** File area for score reports. */
    public const FILEAREA = 'extexam_report';

    /** How a row may come in. */
    public const VIAS = ['staff', 'student', 'grid', 'intake', 'registration'];

    /** Editing any of these on a marked row clears both marks. */
    private const SCORE_FIELDS = ['examcode', 'examvariant', 'examname', 'status', 'testdate', 'overall', 'scores',
        'cefrprinted', 'reportref'];

    /** Fields a save may set from the caller's data. */
    private const INPUT_FIELDS = ['cohortid', 'examcode', 'examvariant', 'examname', 'edition', 'status', 'reason',
        'testdate', 'delivery', 'center', 'overall', 'scores', 'cefrprinted', 'reportref', 'timing', 'timingnote',
        'notes'];

    /** Fields students never see on their own rows. */
    private const STAFF_ONLY = ['notes', 'centerverifiedby', 'centerverifymethod', 'centerverifynote',
        'netverifiedby', 'netverifymethod', 'netverifynote', 'enteredby', 'modifiedby', 'cefrlow', 'cefrhigh',
        'estimatever', 'gse', 'legacyid'];

    /** Component name for strings, config and files. */
    private const COMPONENT = 'local_meetinghouse_transcript';

    /**
     * Score report upload limits (ruling X2): front, back and certificate.
     *
     * @return array
     */
    public static function file_options(): array {
        return [
            'subdirs' => 0,
            'maxfiles' => 3,
            'maxbytes' => 10 * 1024 * 1024,
            'accepted_types' => ['.pdf', '.jpg', '.jpeg', '.png'],
        ];
    }

    // Dates.

    /**
     * The day a user picked, stored as 12:00 UTC of that calendar day, so
     * every reader in every time zone sees the same day.
     *
     * @param int $userday Timestamp from a date picker (midnight in $usertz)
     * @param string $usertz The entering user's time zone
     */
    public static function date_to_store(int $userday, string $usertz): int {
        $tz = \core_date::get_user_timezone_object($usertz);
        $dt = new \DateTime('@' . $userday);
        $dt->setTimezone($tz);
        $noon = new \DateTime($dt->format('Y-m-d') . ' 12:00:00', new \DateTimeZone('UTC'));
        return $noon->getTimestamp();
    }

    /**
     * A stored test day as Y-m-d.
     *
     * @param int $stored
     * @return string
     */
    public static function date_from_store(int $stored): string {
        return gmdate('Y-m-d', $stored);
    }

    /**
     * A test date as given by a caller: already stored (12:00 UTC) or a
     * picker value in the current user's zone.
     *
     * @param int|string|null $value
     * @return int|null
     */
    private static function store_day($value): ?int {
        global $USER;
        if ($value === null || $value === '' || (int)$value === 0) {
            return null;
        }
        $value = (int)$value;
        if ($value % DAYSECS === 12 * HOURSECS) {
            return $value;
        }
        return self::date_to_store($value, \core_date::get_user_timezone($USER));
    }

    // Capabilities and scope.

    /**
     * The system context the register lives in.
     *
     * @return \context_system
     */
    private static function ctx(): \context_system {
        return \context_system::instance();
    }

    /**
     * Whether the current user holds one of this plugin's capabilities.
     *
     * @param string $cap
     * @return bool
     */
    private static function can(string $cap): bool {
        return has_capability('local/meetinghouse_transcript:' . $cap, self::ctx());
    }

    /**
     * Whether the current user holds any staff capability on the register.
     */
    public static function is_staff(): bool {
        return is_siteadmin() || self::can('viewextexams') || self::can('manageextexams')
            || self::can('verifyextexamcenter') || self::can('verifyextexamnet');
    }

    /**
     * Whether a cohort id is inside the viewer's scope; 0 only for site admins.
     *
     * @param int $cohortid
     * @return bool
     */
    private static function cohort_visible(int $cohortid): bool {
        if (is_siteadmin()) {
            return true;
        }
        return $cohortid > 0 && school_scope::can_see_cohort($cohortid);
    }

    /**
     * SQL restricting a register alias to the rows the current user may
     * see as staff (design 5.2).
     *
     * @param string $alias Table alias, e.g. "e"
     * @return array [sql, params]; never empty, "1=1" for a site admin
     */
    public static function visible_sql(string $alias): array {
        if (is_siteadmin()) {
            return ['1=1', []];
        }
        if (!self::is_staff()) {
            return ['1=0', []];
        }
        [$sql, $params] = school_scope::cohort_in_sql("{$alias}.cohortid", 'xe');
        if ($sql === '') {
            return ['1=1', []];
        }
        return ["({$alias}.cohortid > 0 AND {$sql})", $params];
    }

    /**
     * The row if the current user may see it, else the same exception as
     * a row that does not exist.
     *
     * @param int $id
     * @return \stdClass
     */
    public static function get_visible(int $id): \stdClass {
        global $DB, $USER;
        $row = $DB->get_record(self::TABLE, ['id' => $id]);
        if ($row && ((int)$row->userid === (int)$USER->id || (self::is_staff() && self::cohort_visible((int)$row->cohortid)))) {
            return $row;
        }
        throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
    }

    /**
     * Whether the current user may open the score report files of a row
     * (design 3.7): the student, managers and center verifiers of the
     * student's school, NELT verifiers within their scope, site admins.
     * View-only staff see the file count only.
     *
     * @param \stdClass $row
     * @return bool
     */
    public static function can_open_files(\stdClass $row): bool {
        global $USER;
        if (is_siteadmin()) {
            return true;
        }
        if ((int)$row->userid === (int)$USER->id) {
            return true;
        }
        if (!self::cohort_visible((int)$row->cohortid)) {
            return false;
        }
        return self::can('manageextexams') || self::can('verifyextexamcenter') || self::can('verifyextexamnet');
    }

    /**
     * Whether the current user may manage (add, edit, delete) a row of
     * this student in this cohort as staff.
     *
     * @param int $userid
     * @param int $cohortid
     * @return bool
     */
    private static function may_manage(int $userid, int $cohortid): bool {
        if (is_siteadmin()) {
            return true;
        }
        return self::can('manageextexams') && school_scope::can_see_user($userid) && self::cohort_visible($cohortid);
    }

    /**
     * Whether a student may still edit or delete their own row: no mark,
     * entered by them, and no staff member has changed it since.
     *
     * @param \stdClass $row
     * @return bool
     */
    public static function can_student_edit(\stdClass $row): bool {
        global $USER;
        $uid = (int)$USER->id;
        if ((int)$row->userid !== $uid || verification::state($row) !== 'none') {
            return false;
        }
        return (int)$row->enteredby === $uid && in_array((int)$row->modifiedby, [0, $uid], true);
    }

    /**
     * Whether student self-report is switched on; on unless set off.
     */
    public static function selfreport_on(): bool {
        $value = get_config(self::COMPONENT, 'extexam_selfreport');
        return $value === false || $value === null || (bool)$value;
    }

    /**
     * The student's most recent cohort, or 0.
     *
     * @param int $userid
     * @return int
     */
    public static function latest_cohort(int $userid): int {
        global $DB;
        return (int)$DB->get_field_sql(
            "SELECT cohortid FROM {cohort_members} WHERE userid = :uid ORDER BY timeadded DESC, id DESC",
            ['uid' => $userid],
            IGNORE_MULTIPLE
        );
    }

    // Logging and files.

    /**
     * Write one log entry.
     *
     * @param int $examid Result id (kept after the result is deleted)
     * @param int $userid The student
     * @param string $action create, update, verifycenter, verifynet,
     *                       unverifycenter, unverifynet, timing, delete,
     *                       migrate, fileadd, fileremove, recompute
     * @param array $detail Stored as JSON
     * @param int|null $actorid Defaults to the current user; 0 for the system
     */
    public static function log(int $examid, int $userid, string $action, array $detail = [], ?int $actorid = null): void {
        global $DB, $USER;
        $DB->insert_record(self::LOGTABLE, (object)[
            'examid' => $examid,
            'userid' => $userid,
            'action' => $action,
            'detail' => $detail ? json_encode($detail) : null,
            'actorid' => $actorid ?? (int)($USER->id ?? 0),
            'timecreated' => time(),
        ]);
    }

    /**
     * Score report files of a row, filename => stored_file.
     *
     * @param int $id
     *
     * @return \stored_file[]
     */
    public static function files(int $id): array {
        $fs = get_file_storage();
        $out = [];
        foreach ($fs->get_area_files(self::ctx()->id, self::COMPONENT, self::FILEAREA, $id, 'filename', false) as $f) {
            $out[$f->get_filename()] = $f;
        }
        return $out;
    }

    /**
     * Number of score report files on a row.
     *
     * @param int $id
     * @return int
     */
    public static function file_count(int $id): int {
        return count(self::files($id));
    }

    /**
     * File counts for many rows in one query.
     *
     * @param int[] $ids
     * @return array id => count
     */
    public static function file_counts(array $ids): array {
        global $DB;
        $out = array_fill_keys(array_map('intval', $ids), 0);
        if (!$ids) {
            return $out;
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($out), SQL_PARAMS_NAMED, 'fc');
        $params += ['ctx' => self::ctx()->id, 'comp' => self::COMPONENT, 'area' => self::FILEAREA];
        $rows = $DB->get_records_sql(
            "SELECT itemid, COUNT(1) AS n
               FROM {files}
              WHERE contextid = :ctx AND component = :comp AND filearea = :area
                    AND filename <> '.' AND itemid {$in}
           GROUP BY itemid",
            $params
        );
        foreach ($rows as $r) {
            $out[(int)$r->itemid] = (int)$r->n;
        }
        return $out;
    }

    /**
     * Prepare a draft area holding the row's current files, for a form.
     *
     * @param int|null $id
     *
     * @return int Draft item id
     */
    public static function prepare_draft(?int $id): int {
        $draftitemid = 0;
        file_prepare_draft_area(
            $draftitemid,
            self::ctx()->id,
            self::COMPONENT,
            self::FILEAREA,
            $id ?: null,
            self::file_options()
        );
        return (int)$draftitemid;
    }

    /**
     * Save a draft area into a row's score reports. Logs each file added
     * or removed; removing or replacing a file clears both marks, because
     * the marks vouched for the files that were there. A student on a row
     * that is locked for them may only add files, never remove one.
     *
     * @param int $id
     * @param int $draftitemid
     *
     * @return bool Whether any file was added, removed or replaced
     */
    public static function attach_files(int $id, int $draftitemid): bool {
        global $DB, $USER;
        $row = self::get_visible($id);
        $own = (int)$row->userid === (int)$USER->id;
        $staff = self::can_open_files($row) && !$own;
        if ($own && !is_siteadmin() && !self::can('reportownextexam')) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        if (!$own && !$staff) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        $changed = self::write_files($row, $draftitemid, $own && !$staff && !self::can_student_edit($row));
        // A staff file on a student's row locks it, as a staff edit does;
        // otherwise the student could delete the row with the staff file.
        if ($changed && $staff && (int)$row->modifiedby !== (int)$USER->id) {
            $DB->update_record(self::TABLE, (object)['id' => (int)$row->id, 'modifiedby' => (int)$USER->id,
                'timemodified' => time()]);
        }
        return $changed;
    }

    /**
     * The file part of attach_files(), without the permission check, so
     * save() can call it inside its own checks.
     *
     * @param \stdClass $row
     * @param int $draftitemid
     * @param bool $addonly
     * @return bool
     */
    private static function write_files(\stdClass $row, int $draftitemid, bool $addonly): bool {
        global $DB, $USER;
        $id = (int)$row->id;
        $before = self::files($id);
        $options = self::file_options();
        // The file picker enforces the types, but a crafted post does not
        // pass through it, and the save below only enforces count and size.
        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        foreach ($fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false) as $file) {
            if (!self::accepted($file->get_filename()) || $file->get_filesize() > $options['maxbytes']) {
                $file->delete();
            }
        }
        if ($addonly) {
            $draft = $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
            $count = count($before);
            foreach ($draft as $file) {
                if ($count >= $options['maxfiles'] || isset($before[$file->get_filename()])) {
                    continue;
                }
                if (
                    $file->get_filesize() > $options['maxbytes']
                        || !self::accepted($file->get_filename())
                ) {
                    continue;
                }
                $fs->create_file_from_storedfile(['contextid' => self::ctx()->id, 'component' => self::COMPONENT,
                    'filearea' => self::FILEAREA, 'itemid' => $id, 'filepath' => '/'], $file);
                $count++;
            }
        } else {
            file_save_draft_area_files($draftitemid, self::ctx()->id, self::COMPONENT, self::FILEAREA, $id, $options);
        }
        $after = self::files($id);
        foreach (array_diff_key($after, $before) as $name => $f) {
            self::log($id, (int)$row->userid, 'fileadd', ['file' => $name, 'size' => $f->get_filesize()]);
        }
        foreach (array_diff_key($before, $after) as $name => $f) {
            self::log($id, (int)$row->userid, 'fileremove', ['file' => $name]);
        }
        $hashes = fn(array $files): array => array_map(fn($f) => $f->get_contenthash(), $files);
        $removed = array_diff_assoc($hashes($before), $hashes($after));
        // A mark vouches for the files that were checked, so removing or
        // replacing any of them clears both marks; adding a file alone
        // (a certificate after the report) leaves them.
        if ($removed && verification::state($row) !== 'none') {
            verification::clear_all($row, 'filechanged');
            $row->modifiedby = (int)$USER->id;
            $row->timemodified = time();
            $DB->update_record(self::TABLE, $row);
        }
        return $hashes($before) !== $hashes($after);
    }

    /**
     * Whether a file name has an accepted extension.
     *
     * @param string $filename
     * @return bool
     */
    private static function accepted(string $filename): bool {
        $ext = '.' . strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, self::file_options()['accepted_types'], true);
    }

    /**
     * Whether a draft area holds at least one file.
     *
     * @param int|null $draftitemid
     * @return bool
     */
    private static function draft_has_files(?int $draftitemid): bool {
        global $USER;
        if (empty($draftitemid)) {
            return false;
        }
        $fs = get_file_storage();
        return !$fs->is_area_empty(\context_user::instance($USER->id)->id, 'user', 'draft', $draftitemid);
    }

    // Saving.

    /**
     * Normalize incoming parts to an array of clean values.
     *
     * @param string|array|object|null $scores
     * @return array
     */
    private static function clean_scores($scores): array {
        if (is_string($scores)) {
            $scores = json_decode($scores, true);
        }
        $scores = (array)($scores ?? []);
        $out = [];
        foreach ($scores as $key => $value) {
            if ($value === null || (is_string($value) && trim($value) === '')) {
                continue;
            }
            $key = clean_param((string)$key, PARAM_ALPHANUMEXT);
            if ($key === '') {
                continue;
            }
            if (in_array($key, ['grade', 'result', 'scale'], true) || !is_numeric($value)) {
                $out[$key] = \core_text::substr(trim((string)$value), 0, 100);
            } else {
                $out[$key] = (float)$value;
            }
        }
        return $out;
    }

    /**
     * The record a save would write, before scope checks, with the
     * computed overall, CEFR and GSE.
     *
     * @param \stdClass $data
     * @param \stdClass|null $existing
     * @return \stdClass
     */
    private static function build(\stdClass $data, ?\stdClass $existing): \stdClass {
        $row = $existing ? clone $existing : new \stdClass();
        foreach (self::INPUT_FIELDS as $field) {
            if (property_exists($data, $field)) {
                $row->$field = $data->$field;
            }
        }
        $row->userid = (int)($existing->userid ?? $data->userid ?? 0);
        $row->cohortid = (int)($row->cohortid ?? 0);
        $row->examcode = (string)($row->examcode ?? '');
        $row->examvariant = ($row->examvariant ?? '') === '' ? null : (string)$row->examvariant;
        $row->status = ($row->status ?? '') === '' ? 'taken' : (string)$row->status;
        if (property_exists($data, 'testdate')) {
            $row->testdate = self::store_day($data->testdate);
        }
        $row->testdate = $row->testdate ?? null;
        $row->scores = self::clean_scores($row->scores ?? []);
        foreach (
            ['examname', 'edition', 'reason', 'delivery', 'center', 'cefrprinted', 'reportref', 'timing',
                'timingnote', 'notes'] as $field
        ) {
            $value = isset($row->$field) ? trim((string)$row->$field) : '';
            $row->$field = $value === '' ? null : $value;
        }
        if ($row->examcode !== 'other') {
            $row->examname = null;
        }
        if ($row->status !== 'not_taken') {
            $row->reason = null;
        }
        if ($row->timing === null) {
            $row->timingnote = null;
        }
        if ($row->status !== 'taken') {
            // A result that is not out has no score to keep.
            $row->overall = null;
            $row->scores = [];
        }
        return $row;
    }

    /**
     * Errors and warnings for a save, without writing anything: the
     * catalog's checks plus the date rule and duplicates. Forms call this
     * from validation().
     *
     * @param \stdClass $data
     * @param string $via
     *
     * @return array ['errors' => [field => string], 'warnings' => [string]]
     */
    public static function check(\stdClass $data, string $via = 'staff'): array {
        global $DB;
        $existing = !empty($data->id) ? $DB->get_record(self::TABLE, ['id' => (int)$data->id]) : null;
        $row = self::build($data, $existing ?: null);
        $result = catalog::validate((array)$row);
        if (in_array($via, ['staff', 'student'], true) && $row->status !== 'not_taken' && empty($row->testdate)) {
            $result['errors']['testdate'] = get_string('extexam_err_nodate', self::COMPONENT);
        }
        if ($row->delivery !== null && !in_array($row->delivery, catalog::DELIVERIES, true)) {
            $result['errors']['delivery'] = get_string('extexam_err_delivery', self::COMPONENT);
        }
        if (!$result['errors'] && self::find_duplicate($row)) {
            $result['errors']['examcode'] = get_string('extexam_err_duplicate', self::COMPONENT);
        }
        return $result;
    }

    /**
     * Id of another row with the same student, exam, variant, date and
     * overall, or null.
     *
     * @param \stdClass $row
     * @return int|null
     */
    private static function find_duplicate(\stdClass $row): ?int {
        global $DB;
        $overall = catalog::overall((array)$row);
        $where = ['userid = :userid', 'examcode = :examcode', 'status = :status'];
        $params = ['userid' => $row->userid, 'examcode' => $row->examcode, 'status' => $row->status];
        if ($row->examvariant === null) {
            $where[] = 'examvariant IS NULL';
        } else {
            $where[] = 'examvariant = :variant';
            $params['variant'] = $row->examvariant;
        }
        if (empty($row->testdate)) {
            $where[] = 'testdate IS NULL';
        } else {
            $where[] = 'testdate = :testdate';
            $params['testdate'] = $row->testdate;
        }
        if ($overall === null) {
            $where[] = 'overall IS NULL';
        } else {
            // Stored with two decimals.
            $where[] = 'ABS(overall - :overall) < 0.005';
            $params['overall'] = $overall;
        }
        if ($row->examcode === 'other') {
            $where[] = $DB->sql_equal('examname', ':examname', false);
            $params['examname'] = (string)$row->examname;
        }
        if (!empty($row->id)) {
            $where[] = 'id <> :id';
            $params['id'] = $row->id;
        }
        $id = $DB->get_field_select(self::TABLE, 'id', implode(' AND ', $where), $params, IGNORE_MULTIPLE);
        return $id ? (int)$id : null;
    }

    /**
     * Add or update a result.
     *
     * @param \stdClass $data Row fields (id to update; userid to add);
     *                        reportfiles holds a score report draft item id
     * @param string $via staff, student, grid, intake (registration rows
     *                    come through save_from_registration())
     * @param int|null $groupid Class group, from the class grid
     * @return array ['id' => int, 'warnings' => [string]], plus
     *               'duplicate' => true when an intake row was already there
     * @throws \moodle_exception extexam_err_invalid with the errors joined
     */
    public static function save(\stdClass $data, string $via, ?int $groupid = null): array {
        global $DB, $USER;
        if (!in_array($via, ['staff', 'student', 'grid', 'intake'], true)) {
            throw new \coding_exception('Unknown entry route: ' . $via);
        }
        $existing = null;
        if (!empty($data->id)) {
            $existing = self::get_visible((int)$data->id);
        }
        $userid = (int)($existing->userid ?? $data->userid ?? 0);
        if ($userid <= 0 || !$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        $data = clone $data;
        $data->userid = $userid;

        if ($via === 'student') {
            if ($userid !== (int)$USER->id || !self::can('reportownextexam') || !self::selfreport_on()) {
                throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
            }
            if ($existing && !self::can_student_edit($existing)) {
                throw new \moodle_exception('extexam_err_locked', self::COMPONENT);
            }
            // Students cannot move a row between programs or set timing by hand.
            $data->cohortid = $existing ? (int)$existing->cohortid : self::latest_cohort($userid);
            unset($data->timing, $data->timingnote);
            // Notes and center are staff fields the student never sees, so
            // the copy the page holds is stripped; keep the stored values,
            // such as the score typed at registration.
            if ($existing) {
                unset($data->notes, $data->center);
            } else {
                $data->notes = null;
                $data->center = null;
            }
        } else {
            $cohortid = (int)($data->cohortid ?? ($existing->cohortid ?? 0));
            if (!self::may_manage($userid, $cohortid)) {
                throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
            }
            // The anchor must be one of the student's own cohorts.
            if ($cohortid > 0 && !$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
                throw new \moodle_exception('extexam_err_cohort', self::COMPONENT);
            }
            $data->cohortid = $cohortid;
        }

        $row = self::build($data, $existing);
        $result = self::check($row, $via);
        if ($result['errors']) {
            if (
                $via === 'intake' && isset($result['errors']['examcode']) && count($result['errors']) === 1
                    && ($dup = self::find_duplicate($row))
            ) {
                return ['id' => $dup, 'warnings' => [], 'duplicate' => true];
            }
            throw new \moodle_exception(
                'extexam_err_invalid',
                self::COMPONENT,
                '',
                implode(' ', array_values($result['errors']))
            );
        }
        if (
            $via === 'student' && !$existing && $row->status === 'taken'
                && !self::draft_has_files(isset($data->reportfiles) ? (int)$data->reportfiles : null)
        ) {
            throw new \moodle_exception('extexam_err_needfile', self::COMPONENT);
        }

        $row->overall = catalog::overall((array)$row);
        foreach (catalog::cefr((array)$row) as $field => $value) {
            $row->$field = $value;
        }
        $row->gse = catalog::gse((array)$row);
        $row->scores = $row->scores ? json_encode($row->scores) : null;
        if ($groupid) {
            $row->groupid = $groupid;
        }
        $now = time();
        $row->modifiedby = (int)$USER->id;
        $row->timemodified = $now;

        $transaction = $DB->start_delegated_transaction();
        if ($existing) {
            $changes = self::diff($existing, $row);
            $scorechanged = (bool)array_intersect(array_keys($changes), self::SCORE_FIELDS);
            if ($scorechanged && verification::state($existing) !== 'none') {
                $row->id = (int)$existing->id;
                verification::clear_all($row, 'scorechanged');
            }
            if ($changes) {
                $DB->update_record(self::TABLE, $row);
                self::log((int)$row->id, $userid, 'update', $changes);
            }
            $id = (int)$existing->id;
        } else {
            unset($row->id);
            $row->enteredvia = $via;
            $row->enteredby = (int)$USER->id;
            $row->timecreated = $now;
            $id = (int)$DB->insert_record(self::TABLE, $row);
            $row->id = $id;
            self::log($id, $userid, 'create', ['via' => $via] + self::snapshot($row));
        }
        if (!empty($data->reportfiles)) {
            self::write_files(
                $DB->get_record(self::TABLE, ['id' => $id]),
                (int)$data->reportfiles,
                $via === 'student' && $existing && !self::can_student_edit($existing)
            );
        }
        $transaction->allow_commit();
        return ['id' => $id, 'warnings' => $result['warnings']];
    }

    /**
     * Fields that differ between two versions of a row, old and new.
     *
     * @param \stdClass $old
     * @param \stdClass $new
     * @return array
     */
    private static function diff(\stdClass $old, \stdClass $new): array {
        $changes = [];
        foreach (
            array_merge(self::INPUT_FIELDS, ['cefr', 'cefrqual', 'cefrbasis', 'cefrlow', 'cefrhigh', 'gse',
                'groupid']) as $field
        ) {
            $a = $old->$field ?? null;
            $b = $new->$field ?? null;
            if ($field === 'overall' || $field === 'gse') {
                $same = ($a === null && $b === null)
                    || ($a !== null && $b !== null && abs((float)$a - (float)$b) < 0.005);
            } else if ($field === 'scores') {
                $same = json_decode((string)$a, true) == json_decode((string)$b, true);
            } else {
                $same = (string)$a === (string)$b && ($a === null) === ($b === null);
            }
            if (!$same) {
                $changes[$field] = ['old' => $a, 'new' => $b];
            }
        }
        return $changes;
    }

    /**
     * The row as a plain array for the log.
     *
     * @param \stdClass $row
     * @return array
     */
    private static function snapshot(\stdClass $row): array {
        $out = (array)$row;
        unset($out['reportfiles']);
        return $out;
    }

    /**
     * Delete a result, its files and log a full snapshot. The log entries
     * stay, so the audit trail outlives the result.
     *
     * @param int $id
     */
    public static function delete(int $id): void {
        global $DB;
        $row = self::get_visible($id);
        $own = !self::may_manage((int)$row->userid, (int)$row->cohortid);
        if ($own && !(self::can('reportownextexam') && self::can_student_edit($row))) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        $files = array_keys(self::files($id));
        $transaction = $DB->start_delegated_transaction();
        self::log($id, (int)$row->userid, 'delete', ['row' => (array)$row, 'files' => $files]);
        get_file_storage()->delete_area_files(self::ctx()->id, self::COMPONENT, self::FILEAREA, $id);
        $DB->delete_records(self::TABLE, ['id' => $id]);
        $transaction->allow_commit();
    }

    /**
     * Set Before, During or After by hand with a note, or back to
     * automatic with null. Marks are kept: the score did not change.
     *
     * @param int $id
     * @param string|null $timing
     * @param string $note
     */
    public static function set_timing(int $id, ?string $timing, string $note): void {
        global $DB, $USER;
        $row = self::get_visible($id);
        if (!self::may_manage((int)$row->userid, (int)$row->cohortid)) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        $timing = ($timing === '' ? null : $timing);
        $note = trim($note);
        if ($timing !== null && !in_array($timing, catalog::TIMINGS, true)) {
            throw new \moodle_exception('extexam_err_timing', self::COMPONENT);
        }
        if ($timing !== null && $note === '') {
            throw new \moodle_exception('extexam_err_timingnote', self::COMPONENT);
        }
        $new = (object)['id' => $id, 'timing' => $timing,
            'timingnote' => $timing === null ? null : \core_text::substr($note, 0, 255),
            'modifiedby' => (int)$USER->id, 'timemodified' => time()];
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record(self::TABLE, $new);
        self::log($id, (int)$row->userid, 'timing', ['old' => $row->timing, 'oldnote' => $row->timingnote,
            'new' => $timing, 'note' => $new->timingnote]);
        $transaction->allow_commit();
    }

    // Reading.

    /**
     * Add state, timing, files and display flags to rows, and strip what
     * the reader may not see.
     *
     * @param \stdClass[] $rows
     * @param string $mode staff or student
     * @param array|null $windows "userid:cohortid" => window, to avoid lookups
     * @return \stdClass[]
     */
    private static function decorate(array $rows, string $mode, ?array $windows = null): array {
        if (!$rows) {
            return [];
        }
        $counts = self::file_counts(array_keys($rows));
        // One window lookup per cohort, for every student of it at once.
        if ($windows === null) {
            $windows = [];
            $bycohort = [];
            foreach ($rows as $row) {
                $bycohort[(int)$row->cohortid][(int)$row->userid] = true;
            }
            foreach ($bycohort as $cohortid => $users) {
                foreach (timing::windows(array_keys($users), $cohortid) as $uid => $w) {
                    $windows[$uid . ':' . $cohortid] = $w;
                }
            }
        }
        $seereports = is_siteadmin() || self::can('manageextexams') || self::can('verifyextexamcenter')
            || self::can('verifyextexamnet');
        foreach ($rows as $row) {
            $row->state = verification::state($row);
            $row->files = $counts[(int)$row->id] ?? 0;
            $t = timing::classify($row, $windows[$row->userid . ':' . $row->cohortid] ?? null);
            $row->when = $t['when'];
            $row->whenauto = $t['auto'];
            $row->byhand = $t['byhand'];
            $row->whenreason = $t['reason'];
            $row->window = $t['window'];
            $row->scoresarray = json_decode((string)$row->scores, true) ?: [];
            if ($mode === 'student') {
                $row->canopen = true;
                $row->canedit = self::can_student_edit($row);
                foreach (self::STAFF_ONLY as $field) {
                    unset($row->$field);
                }
            } else {
                $row->canopen = self::can_open_files($row);
                $row->canedit = self::may_manage((int)$row->userid, (int)$row->cohortid);
                if (!$seereports) {
                    // Report numbers identify the candidate with the exam owner.
                    $row->reportref = null;
                }
            }
        }
        return $rows;
    }

    /**
     * One student's results, newest first.
     *
     * @param int $userid The student
     * @param string $mode 'staff' (rows the viewer may see) or 'student'
     *                     (the current user's own rows, stripped)
     * @return \stdClass[]
     */
    public static function rows_for_user(int $userid, string $mode): array {
        global $DB, $USER;
        if ($mode === 'student') {
            if ($userid !== (int)$USER->id) {
                throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
            }
            $rows = $DB->get_records(self::TABLE, ['userid' => $userid], 'testdate DESC, id DESC');
            return self::decorate($rows, 'student');
        }
        if (!self::is_staff() || (!is_siteadmin() && !school_scope::can_see_user($userid))) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        [$vis, $params] = self::visible_sql('e');
        $rows = $DB->get_records_sql(
            "SELECT e.* FROM {" . self::TABLE . "} e
              WHERE e.userid = :userid AND {$vis}
           ORDER BY e.testdate DESC, e.id DESC",
            ['userid' => $userid] + $params
        );
        return self::decorate($rows, 'staff');
    }

    /**
     * Results anchored to one cohort, with the student's name fields.
     *
     * @param int $cohortid
     * @param array $filters examcode, examvariant, state (none, center,
     *                       net, both, centermissing, netmissing,
     *                       notverified, verified), userid, status
     * @return \stdClass[]
     */
    public static function rows_for_cohort(int $cohortid, array $filters = []): array {
        global $DB;
        if (!self::is_staff() || !self::cohort_visible($cohortid)) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        [$vis, $params] = self::visible_sql('e');
        $where = ["e.cohortid = :cohortid", $vis];
        $params['cohortid'] = $cohortid;
        foreach (['examcode', 'examvariant', 'status'] as $f) {
            if (!empty($filters[$f])) {
                $where[] = "e.{$f} = :f{$f}";
                $params['f' . $f] = $filters[$f];
            }
        }
        if (!empty($filters['userid'])) {
            $where[] = 'e.userid = :fuserid';
            $params['fuserid'] = (int)$filters['userid'];
        }
        $states = [
            'none' => 'e.centerverifiedtime IS NULL AND e.netverifiedtime IS NULL',
            'notverified' => 'e.centerverifiedtime IS NULL AND e.netverifiedtime IS NULL',
            'center' => 'e.centerverifiedtime IS NOT NULL AND e.netverifiedtime IS NULL',
            'netmissing' => 'e.centerverifiedtime IS NOT NULL AND e.netverifiedtime IS NULL',
            'net' => 'e.netverifiedtime IS NOT NULL AND e.centerverifiedtime IS NULL',
            'centermissing' => 'e.netverifiedtime IS NOT NULL AND e.centerverifiedtime IS NULL',
            'both' => 'e.centerverifiedtime IS NOT NULL AND e.netverifiedtime IS NOT NULL',
            'verified' => '(e.centerverifiedtime IS NOT NULL OR e.netverifiedtime IS NOT NULL)',
        ];
        if (!empty($filters['state']) && isset($states[$filters['state']])) {
            $where[] = '(' . $states[$filters['state']] . ')';
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql(
            "SELECT e.*, u.idnumber AS useridnumber, {$namefields}
               FROM {" . self::TABLE . "} e
               JOIN {user} u ON u.id = e.userid AND u.deleted = 0
              WHERE " . implode(' AND ', $where) . "
           ORDER BY u.lastname, u.firstname, e.testdate DESC, e.id DESC",
            $params
        );
        return self::decorate($rows, 'staff');
    }

    /**
     * Results for the transcript PDF and the client report (ruling X5):
     * taken, carrying the NELT mark, visible to the current user.
     *
     * @param int[] $userids
     * @return array userid => rows, oldest first
     */
    public static function rows_for_transcript(array $userids): array {
        global $DB;
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (!$userids || !self::is_staff()) {
            return [];
        }
        [$vis, $params] = self::visible_sql('e');
        [$in, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'tr');
        $rows = $DB->get_records_sql(
            "SELECT e.* FROM {" . self::TABLE . "} e
              WHERE e.userid {$in} AND e.status = 'taken' AND e.netverifiedtime IS NOT NULL AND {$vis}
           ORDER BY e.userid, e.testdate ASC, e.id ASC",
            $inparams + $params
        );
        $out = [];
        foreach (self::decorate($rows, 'staff') as $row) {
            $out[(int)$row->userid][] = $row;
        }
        return $out;
    }

    /**
     * Log entries for a student's rows the viewer may see, newest first.
     *
     * @param int $userid
     *
     * @return \stdClass[]
     */
    public static function history(int $userid): array {
        global $DB;
        if (!is_siteadmin() && (!self::can('manageextexams') || !school_scope::can_see_user($userid))) {
            throw new \moodle_exception('extexam_err_notfound', self::COMPONENT);
        }
        // Entries of deleted rows stay readable through the delete snapshot's cohort.
        $logs = $DB->get_records_sql(
            "SELECT l.*, e.cohortid
               FROM {" . self::LOGTABLE . "} l
          LEFT JOIN {" . self::TABLE . "} e ON e.id = l.examid
              WHERE l.userid = :userid
           ORDER BY l.timecreated DESC, l.id DESC",
            ['userid' => $userid]
        );
        $out = [];
        foreach ($logs as $log) {
            $cohortid = $log->cohortid;
            if ($cohortid === null) {
                $detail = json_decode((string)$log->detail, true);
                $cohortid = $detail['row']['cohortid'] ?? 0;
            }
            if (self::cohort_visible((int)$cohortid)) {
                $out[$log->id] = $log;
            }
        }
        return $out;
    }

    // Registration form.

    /**
     * Save the answer to the registration form's exam question (ruling
     * X11) for an account just created. No capability check: the caller
     * is the registration code running for an anonymous visitor, and the
     * row only ever starts unverified. Never throws; a failure returns null
     * so the account is still made.
     *
     * @param int $userid The new user
     * @param int $cohortid The registration cohort
     * @param \stdClass $answer examcode, examname, testdate (int|null,
     *                          any time in the month), nodate (bool),
     *                          score (string|null), reportref
     * @return int|null The row id
     */
    public static function save_from_registration(int $userid, int $cohortid, \stdClass $answer): ?int {
        global $DB;
        try {
            $code = (string)($answer->examcode ?? '');
            if (catalog::exam($code) === null || !$DB->record_exists('user', ['id' => $userid, 'deleted' => 0])) {
                return null;
            }
            $notes = [];
            $testdate = null;
            if (empty($answer->nodate) && !empty($answer->testdate)) {
                // The form asks for a month; the row keeps its first day.
                $day = new \DateTime('@' . (int)$answer->testdate);
                $day->setTimezone(\core_date::get_server_timezone_object());
                $testdate = (new \DateTime($day->format('Y-m-01') . ' 12:00:00', new \DateTimeZone('UTC')))->getTimestamp();
            } else {
                $notes[] = get_string('extexam_regnote_nomonth', self::COMPONENT);
            }
            $scoretext = trim((string)($answer->score ?? ''));
            $score = ($scoretext !== '' && is_numeric($scoretext)) ? (float)$scoretext : null;
            if ($scoretext === '') {
                $notes[] = get_string('extexam_regnote_noscore', self::COMPONENT);
            }
            $row = (object)[
                'userid' => $userid,
                'cohortid' => $cohortid > 0 && $DB->record_exists(
                    'cohort_members',
                    ['cohortid' => $cohortid, 'userid' => $userid]
                ) ? $cohortid : 0,
                'examcode' => $code,
                'examvariant' => catalog::guess_variant($code, $score),
                'examname' => $code === 'other' ? \core_text::substr(trim((string)($answer->examname ?? '')), 0, 255) : null,
                'status' => 'taken',
                'testdate' => $testdate,
                'overall' => $score,
                'scores' => [],
                'reportref' => trim((string)($answer->reportref ?? '')) ?: null,
            ];
            $check = catalog::validate((array)$row);
            if (isset($check['errors']['overall']) || ($scoretext !== '' && $score === null)) {
                // Never lose what the visitor typed; staff fix it later.
                $notes[] = get_string('extexam_regnote_typed', self::COMPONENT, $scoretext);
                $row->overall = null;
            }
            foreach (catalog::cefr((array)$row) as $field => $value) {
                $row->$field = $value;
            }
            $row->gse = catalog::gse((array)$row);
            $row->overall = catalog::overall((array)$row);
            $row->scores = null;
            $row->notes = $notes ? implode('. ', $notes) . '.' : null;
            $row->enteredvia = 'registration';
            $row->enteredby = $userid;
            $row->modifiedby = $userid;
            $row->timecreated = $row->timemodified = time();
            $id = (int)$DB->insert_record(self::TABLE, $row);
            self::log($id, $userid, 'create', ['via' => 'registration'], $userid);
            return $id;
        } catch (\Throwable $e) {
            debugging('extexam registration answer not saved: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }
}
