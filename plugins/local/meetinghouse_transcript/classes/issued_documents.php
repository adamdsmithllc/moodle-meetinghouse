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

namespace local_meetinghouse_transcript;

use moodle_exception;
use stdClass;
use stored_file;

/**
 * Issued transcripts and certificates: the record, the copy that is kept, whose they are, and giving one again.
 *
 * A document that has been issued never changes. Each one is kept as a file of its own, so it can be given again
 * exactly as it was. When its figures are out of date, a new document with a code of its own takes its place: the
 * old record and its file stay, and the page that checks codes says that the old one was replaced. Nothing here
 * happens by itself.
 *
 * A document belongs to the school that issued it, which is kept with it. A student who goes from one school to
 * another does not take the first school's documents along.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class issued_documents {
    /** @var string Table of the issued documents. */
    private const ISSUES = 'local_meetinghouse_transcript_issues';

    /** @var string Table of who gave a document again, when, and why. */
    private const LOG = 'local_meetinghouse_transcript_reissues';

    /** @var string Name under which the files are stored. */
    private const COMPONENT = 'local_meetinghouse_transcript';

    /** @var int How many students the search lists. */
    public const MOST_STUDENTS = 50;

    /** @var string[] Where the student finds a document, by format. Only these two kinds are documents on paper. */
    public const STUDENT_AREAS = ['pdf' => 'generated', 'certificate' => 'certificates'];

    /** @var string The office's own copy of each document: filed under the student, one folder for each issue. */
    private const KEPT_AREA = 'issued';

    /**
     * Put a document that was just made on record, with the copy that is kept.
     *
     * @param int $userid Student
     * @param string $code Verification code
     * @param string $format pdf, certificate, screen or csv
     * @param array $fields Active field keys
     * @param string $content The PDF, empty for a format that is no file
     * @param array $more Any of: courseids (the courses it was limited to), schoolid (the school whose name is on it,
     *        from issuing_school()), cohortid (the program it was made for, when there is no schoolid), time,
     *        generatedby, reissueof
     * @return int The issue id
     */
    public static function record(
        int $userid,
        string $code,
        string $format,
        array $fields,
        string $content = '',
        array $more = []
    ): int {
        global $DB, $USER;

        $time = (int) ($more['time'] ?? time());
        $by = (int) ($more['generatedby'] ?? $USER->id);
        $schoolid = (int) ($more['schoolid'] ?? self::issuing_school($userid, (int) ($more['cohortid'] ?? 0), $by));
        $issueid = $DB->insert_record(self::ISSUES, (object) ([
            'studentid'   => $userid,
            'userid'      => $userid,
            'groupid'     => null,
            'verifycode'  => $code,
            'format'      => $format,
            'fieldsjson'  => json_encode(array_values($fields)),
            'coursesjson' => json_encode(array_map('intval', array_values($more['courseids'] ?? []))),
            'generatedby' => $by,
            'timecreated' => $time,
            'tenantid'    => $schoolid,
            'reissueof'   => $more['reissueof'] ?? null,
        ] + transcript_pdf::issue_details($userid, $format, $fields, $schoolid)));

        if ($content !== '' && isset(self::STUDENT_AREAS[$format])) {
            self::keep($userid, $issueid, self::filename($userid, $format, $time), $content);
        }
        return $issueid;
    }

    /**
     * File a document where its student finds it. One with the same name makes way, and is kept first.
     *
     * @param int $userid
     * @param string $format pdf or certificate
     * @param string $filename
     * @param string $content
     */
    public static function file_for_student(int $userid, string $format, string $filename, string $content): void {
        $fs = get_file_storage();
        $record = [
            'contextid' => \context_system::instance()->id,
            'component' => self::COMPONENT,
            'filearea'  => self::STUDENT_AREAS[$format],
            'itemid'    => $userid,
            'filepath'  => '/',
            'filename'  => clean_filename($filename),
        ];
        $existing = $fs->get_file(...array_values($record));
        if ($existing) {
            self::keep_older($existing);
            $existing->delete();
        }
        $fs->create_file_from_string($record, $content);
    }

    /**
     * The kept copy of a document, or the student's own file of it when it is older than the copies are.
     *
     * @param stdClass $issue
     * @return stored_file|null Null when there is none, as for one made by hand before copies were kept
     */
    public static function file(stdClass $issue): ?stored_file {
        $userid = (int) $issue->userid;
        if (!$userid || !isset(self::STUDENT_AREAS[$issue->format])) {
            return null;
        }
        $kept = self::kept_files($userid)[(int) $issue->id] ?? null;
        if ($kept) {
            return $kept;
        }
        foreach (self::student_files($userid, $issue->format) as $file) {
            if (self::code_in($file->get_content(), [$issue->verifycode]) !== null) {
                return $file;
            }
        }
        return null;
    }

    /**
     * The issue that a file in the student's own list was recorded with.
     *
     * @param stored_file $file
     * @return stdClass|null
     */
    public static function issue_of_file(stored_file $file): ?stdClass {
        global $DB;

        $userid = (int) $file->get_itemid();
        $issues = $DB->get_records(
            self::ISSUES,
            ['userid' => $userid, 'format' => array_search($file->get_filearea(), self::STUDENT_AREAS, true)],
            'id DESC'
        );
        if (!$issues) {
            return null;
        }
        foreach (self::kept_files($userid) as $issueid => $kept) {
            if ($kept->get_contenthash() === $file->get_contenthash() && isset($issues[$issueid])) {
                return $issues[$issueid];
            }
        }
        $code = self::code_in($file->get_content(), array_column($issues, 'verifycode'));
        foreach ($issues as $issue) {
            if ($code !== null && $issue->verifycode === $code) {
                return $issue;
            }
        }
        return null;
    }

    // Whose a document is.

    /**
     * The school that issues a new document: the one of the program it is made for, else the one school_at() names.
     * It goes on record with the document, so the document has to carry its name.
     *
     * @param int $userid Student
     * @param int $cohortid The program it is made for, 0 when it is for none in particular
     * @param int|null $by Who makes it, 0 for the nightly run, null for the person logged in
     * @return int 0 for none, which gives it the site's own name
     */
    public static function issuing_school(int $userid, int $cohortid = 0, ?int $by = null): int {
        global $USER;
        $school = $cohortid ? tenant_manager::get_cohort_tenant($cohortid) : null;
        return $school ? (int) $school->id : self::school_at($userid, time(), $by ?? (int) $USER->id, true);
    }

    /**
     * The school a document belongs to. One issued before the school was kept is given it by school_at().
     *
     * @param stdClass $issue
     * @return int 0 for none, which leaves it to a site administrator
     */
    public static function school_of(stdClass $issue): int {
        return $issue->tenantid !== null ? (int) $issue->tenantid
            : self::school_at((int) $issue->userid, (int) $issue->timecreated, (int) $issue->generatedby);
    }

    /**
     * The school that issued a document to a student: the one of the person who made it, when that is one of the
     * student's, else the school the student had joined last by then.
     *
     * @param int $userid
     * @param int $time
     * @param int $by Who made it, 0 for the nightly run
     * @param bool $activeonly Leave out schools that are closed now, which issue nothing new
     * @return int 0 when the student was in no school
     */
    private static function school_at(int $userid, int $time, int $by, bool $activeonly = false): int {
        global $DB;

        $theirs = $DB->get_fieldset_sql(
            "SELECT tc.tenantid
               FROM {cohort_members} cm
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
               JOIN {local_meetinghouse_transcript_tenants} t ON t.id = tc.tenantid
              WHERE cm.userid = :uid AND cm.timeadded <= :t" . ($activeonly ? ' AND t.active = 1' : '') . "
           ORDER BY cm.timeadded DESC, cm.id DESC",
            ['uid' => $userid, 't' => $time]
        );
        if ($by && !is_siteadmin($by)) {
            $staff = $DB->get_fieldset('local_meetinghouse_transcript_tenant_users', 'tenantid', ['userid' => $by]);
            $theirs = array_values(array_intersect($theirs, $staff)) ?: $theirs;
        }
        return (int) ($theirs[0] ?? 0);
    }

    /**
     * Write down the school of the documents that were issued before it was kept.
     */
    public static function record_missing_schools(): void {
        global $DB;

        $rows = $DB->get_recordset_select(self::ISSUES, 'tenantid IS NULL AND userid > 0', null, 'id');
        foreach ($rows as $row) {
            $DB->set_field(self::ISSUES, 'tenantid', self::school_of($row), ['id' => $row->id]);
        }
        $rows->close();
    }

    /**
     * May the viewer see this document: a site administrator, or staff of its own school while the student is there.
     *
     * @param stdClass $issue
     * @return bool
     */
    public static function can_reach(stdClass $issue): bool {
        if (!school_scope::is_scoped()) {
            return true;
        }
        return $issue->userid && school_scope::can_see_user((int) $issue->userid)
            && in_array(self::school_of($issue), array_map('intval', school_scope::context()->get_tenant_ids()), true);
    }

    /**
     * can_reach() for a file in a student's own list. A file with no record belongs to the school of its day.
     *
     * @param stored_file $file
     * @return bool
     */
    public static function can_reach_file(stored_file $file): bool {
        return self::can_reach(self::issue_of_file($file) ?? (object) [
            'userid'      => $file->get_itemid(),
            'tenantid'    => null,
            'timecreated' => $file->get_timecreated(),
            'generatedby' => 0,
        ]);
    }

    /**
     * can_reach() for a query on the issues table.
     *
     * @param string $alias
     * @param string $prefix Of the parameters and the inner table, unique within the query
     * @return array [string $sql, array $params], with 1=1 for a site administrator
     */
    public static function reach_sql(string $alias, string $prefix = 'id'): array {
        global $DB;

        if (!school_scope::is_scoped()) {
            return ['1=1', []];
        }
        $schools = array_map('intval', school_scope::context()->get_tenant_ids());
        if (!$schools) {
            return ['1=0', []];
        }
        [$usersql, $params] = school_scope::user_in_sql("{$alias}.userid", "{$prefix}u");
        [$insql, $inparams] = $DB->get_in_or_equal($schools, SQL_PARAMS_NAMED, "{$prefix}t");
        return ["{$usersql} AND {$alias}.tenantid {$insql}", $params + $inparams];
    }

    // Giving a document again.

    /**
     * Why a new document cannot take the place of this one.
     *
     * @param stdClass $issue
     * @return string A string key, empty when it can
     */
    public static function refusal(stdClass $issue): string {
        if (!isset(self::STUDENT_AREAS[$issue->format])) {
            return 'docs_err_format';
        }
        if ($issue->supersededat) {
            return 'docs_err_replaced';
        }
        $student = $issue->userid ? \core_user::get_user((int) $issue->userid) : null;
        return !$student || $student->deleted ? 'docs_err_nostudent' : '';
    }

    /**
     * The same document once more, exactly as it was issued.
     *
     * @param stdClass $issue
     * @param string $reason Why; required
     * @return stored_file
     */
    public static function give_again(stdClass $issue, string $reason): stored_file {
        self::require_reach($issue, 'local/meetinghouse_transcript:generate');
        $reason = self::require_reason($reason);
        $file = self::file($issue);
        if (!$file) {
            throw new moodle_exception('docs_err_nofile', 'local_meetinghouse_transcript');
        }
        self::log($issue, null, $reason);
        return $file;
    }

    /**
     * Make a new document from today's record in the place of this one.
     *
     * It has the same fields and courses, today's figures, names and date, and a code of its own. The student's
     * list then has the new one, when it had the old one.
     *
     * @param stdClass $issue
     * @param string $reason Why; required
     * @return stored_file The new document
     */
    public static function replace(stdClass $issue, string $reason): stored_file {
        global $DB;

        self::require_reach($issue, 'local/meetinghouse_transcript:manage');
        $reason = self::require_reason($reason);

        // Two people at once, or a button pressed twice, must not leave two new documents for one old one.
        $lock = \core\lock\lock_config::get_lock_factory('local_meetinghouse_transcript_reissue')
            ->get_lock('issue' . $issue->id, 10);
        if (!$lock) {
            throw new moodle_exception('docs_err_busy', 'local_meetinghouse_transcript');
        }
        try {
            $issue = $DB->get_record(self::ISSUES, ['id' => $issue->id], '*', MUST_EXIST);
            if ($refusal = self::refusal($issue)) {
                throw new moodle_exception($refusal, 'local_meetinghouse_transcript');
            }
            $userid = (int) $issue->userid;
            $fields = json_decode((string) $issue->fieldsjson, true);
            if (!is_array($fields)) {
                $fields = $issue->format === 'pdf' ? field_manager::get_default_fields() : [];
            }
            $courseids = json_decode((string) $issue->coursesjson, true) ?: [];
            $code = transcript_pdf::generate_verify_code();
            $data = data_collector::collect_student_data($userid, $courseids, $fields);
            // The new document stays with the school of the one it replaces, whoever makes it and wherever the student is now.
            $schoolid = self::school_of($issue);
            $pdf = $issue->format === 'pdf' ? new transcript_pdf($data, $fields, $code, $schoolid)
                : new certificate_pdf($data, $code, $schoolid);
            $content = $pdf->render();
            $now = time();

            $tx = $DB->start_delegated_transaction();
            $newid = self::record($userid, $code, $issue->format, $fields, $content, [
                'courseids' => $courseids, 'schoolid' => $schoolid, 'time' => $now, 'reissueof' => (int) $issue->id,
            ]);
            $DB->set_field(self::ISSUES, 'supersededat', $now, ['id' => $issue->id]);
            self::log($issue, $newid, $reason);

            foreach (self::student_files($userid, $issue->format) as $file) {
                if ((int) (self::issue_of_file($file)->id ?? 0) === (int) $issue->id) {
                    self::keep_older($file);
                    $file->delete();
                    self::file_for_student($userid, $issue->format, self::filename($userid, $issue->format, $now), $content);
                }
            }
            $tx->allow_commit();
            return self::file($DB->get_record(self::ISSUES, ['id' => $newid], '*', MUST_EXIST));
        } finally {
            $lock->release();
        }
    }

    // Lists for the office.

    /**
     * A student's documents that the viewer may see, newest first.
     *
     * @param int $userid
     * @return stdClass[] Issue rows, by id
     */
    public static function for_student(int $userid): array {
        global $DB;

        [$sql, $params] = self::reach_sql('i');
        return $DB->get_records_sql(
            "SELECT i.* FROM {" . self::ISSUES . "} i WHERE i.userid = :uid AND {$sql} ORDER BY i.timecreated DESC, i.id DESC",
            ['uid' => $userid] + $params
        );
    }

    /**
     * What was done with these documents after they were issued, newest first.
     *
     * @param stdClass[] $issues Rows of for_student(), by id
     * @return stdClass[]
     */
    public static function history(array $issues): array {
        global $DB;

        if (!$issues) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($issues), SQL_PARAMS_NAMED, 'his');
        return $DB->get_records_select(self::LOG, "issueid {$insql}", $params, 'timecreated DESC, id DESC');
    }

    /**
     * Students with an issued document that the viewer may see.
     *
     * @param string $search Part of a name, an ID number, or a code
     * @param int $limit
     * @return stdClass[] id and the name fields of each, with documents (how many) and lastissued
     */
    public static function students(string $search, int $limit = self::MOST_STUDENTS): array {
        global $DB;

        [$sql, $params] = self::reach_sql('i');
        // A code or a name on a document of another school must find nobody, or the search would say whose it is.
        [$codesql, $codeparams] = self::reach_sql('c', 'ic');
        $params += $codeparams;
        $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $like = fn(string $column, string $param) => $DB->sql_like($column, ':' . $param, false, false);
        $part = '%' . $DB->sql_like_escape($search) . '%';
        $params += ['n1' => $part, 'n2' => $part, 'n3' => $part, 'n4' => $part, 'code' => \core_text::strtoupper($search)];
        $matching = $DB->sql_concat('u.firstname', "' '", 'u.lastname');
        return $DB->get_records_sql(
            "SELECT u.id, {$names}, d.documents, d.lastissued
               FROM (SELECT i.userid, COUNT(*) AS documents, MAX(i.timecreated) AS lastissued
                       FROM {" . self::ISSUES . "} i
                      WHERE i.userid > 0 AND {$sql}
                   GROUP BY i.userid) d
               JOIN {user} u ON u.id = d.userid AND u.deleted = 0
              WHERE {$like($matching, 'n1')}
                    OR {$like('u.idnumber', 'n2')}
                    OR EXISTS (SELECT 1 FROM {user_info_data} ud
                                 JOIN {user_info_field} uf ON uf.id = ud.fieldid
                                WHERE ud.userid = u.id AND uf.shortname IN ('id_number', 'native_name')
                                      AND {$like('ud.data', 'n3')})
                    OR EXISTS (SELECT 1 FROM {" . self::ISSUES . "} c
                                WHERE c.userid = u.id AND {$codesql} AND (c.verifycode = :code OR {$like('c.docname', 'n4')}))
           ORDER BY u.lastname, u.firstname, u.id",
            $params,
            0,
            $limit
        );
    }

    // The parts the above are made of.

    /**
     * Stop a viewer who may not do this with this document.
     *
     * @param stdClass $issue
     * @param string $capability
     */
    private static function require_reach(stdClass $issue, string $capability): void {
        require_capability($capability, \context_system::instance());
        if (!self::can_reach($issue)) {
            throw new moodle_exception('docs_err_none', 'local_meetinghouse_transcript');
        }
    }

    /**
     * The reason as it is stored. Nothing is given again without one.
     *
     * @param string $reason
     * @return string
     */
    private static function require_reason(string $reason): string {
        $reason = trim($reason);
        if ($reason === '') {
            throw new moodle_exception('docs_err_reason', 'local_meetinghouse_transcript');
        }
        return $reason;
    }

    /**
     * Write down that a document was given again or replaced.
     *
     * @param stdClass $issue
     * @param int|null $newissueid The document that took its place, null for the same one once more
     * @param string $reason
     */
    private static function log(stdClass $issue, ?int $newissueid, string $reason): void {
        global $DB, $USER;

        $DB->insert_record(self::LOG, (object) [
            'issueid'     => (int) $issue->id,
            'newissueid'  => $newissueid,
            'userid'      => (int) $issue->userid,
            'reason'      => $reason,
            'doneby'      => (int) $USER->id,
            'timecreated' => time(),
        ]);
    }

    /**
     * The name of a document's file.
     *
     * @param int $userid
     * @param string $format
     * @param int $time
     * @return string
     */
    private static function filename(int $userid, string $format, int $time): string {
        $student = \core_user::get_user($userid);
        $kind = $format === 'certificate' ? 'certificate' : 'transcript';
        $when = userdate($time, '%Y-%m-%d_%H%M%S', 99, false);
        return clean_filename(($student ? fullname($student) : 'student') . "_{$kind}_{$when}.pdf");
    }

    /**
     * Keep a copy of a document for the office.
     *
     * @param int $userid
     * @param int $issueid
     * @param string $filename
     * @param string $content
     */
    private static function keep(int $userid, int $issueid, string $filename, string $content): void {
        get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id,
            'component' => self::COMPONENT,
            'filearea'  => self::KEPT_AREA,
            'itemid'    => $userid,
            'filepath'  => "/{$issueid}/",
            'filename'  => $filename,
        ], $content);
    }

    /**
     * Keep a copy of a student's file that is about to go, when it is older than the copies are.
     *
     * @param stored_file $file
     */
    private static function keep_older(stored_file $file): void {
        $issue = self::issue_of_file($file);
        if ($issue && !isset(self::kept_files((int) $issue->userid)[(int) $issue->id])) {
            self::keep((int) $issue->userid, (int) $issue->id, $file->get_filename(), $file->get_content());
        }
    }

    /**
     * The office's copies of a student's documents.
     *
     * @param int $userid
     * @return stored_file[] By issue id
     */
    private static function kept_files(int $userid): array {
        $files = [];
        $context = \context_system::instance();
        foreach (
            get_file_storage()->get_area_files($context->id, self::COMPONENT, self::KEPT_AREA, $userid, 'id', false) as $file
        ) {
            $files[(int) trim($file->get_filepath(), '/')] = $file;
        }
        return $files;
    }

    /**
     * A student's own files of one kind.
     *
     * @param int $userid
     * @param string $format
     * @return stored_file[]
     */
    private static function student_files(int $userid, string $format): array {
        $context = \context_system::instance();
        return get_file_storage()->get_area_files(
            $context->id,
            self::COMPONENT,
            self::STUDENT_AREAS[$format],
            $userid,
            'id',
            false
        );
    }

    /**
     * Which of these codes a PDF has printed on it. The record of an older document does not name its file, and the
     * code on the paper is the only sure link between the two.
     *
     * @param string $pdf
     * @param string[] $codes
     * @return string|null
     */
    private static function code_in(string $pdf, array $codes): ?string {
        $from = 0;
        while (($start = strpos($pdf, "stream\n", $from)) !== false) {
            $start += 7;
            $end = strpos($pdf, "\nendstream", $start);
            if ($end === false) {
                break;
            }
            // Fonts and pictures are streams as well, and some of them are not compressed this way.
            $text = @gzuncompress(substr($pdf, $start, $end - $start));
            foreach ($text === false ? [] : $codes as $code) {
                if (str_contains($text, $code)) {
                    return $code;
                }
            }
            $from = $end + 10;
        }
        return null;
    }
}
