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
use local_meetinghouse_transcript\tenant_manager;

/**
 * The two verification marks on a result (rulings X1, X2, X6).
 *
 * Entering a score never verifies it. The student's own center and NELT
 * each vouch for a result separately, after checking an uploaded score
 * report; one mark makes the result verified and both is the goal. The
 * person who placed one mark may never place the other, which is what
 * keeps the marks independent.
 *
 * The state shown to people is computed from the time columns, never
 * stored. The time, not the person, decides whether a mark is there,
 * because the privacy API blanks the person and keeps the mark.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class verification {
    /** Marks, as used in parameters and column prefixes. */
    public const KINDS = ['center', 'net'];

    /** How a mark was checked. */
    public const METHODS = ['ownerservice', 'original', 'issuer'];

    /**
     * The name of whoever places the second ('net') mark, as the strings show it.
     *
     * Strings about the second mark take it as {$a}; the code keeps 'net'.
     * An empty setting means the site itself is the second verifier.
     *
     * @return string plain text, not escaped
     */
    public static function verifier_name(): string {
        $name = trim((string) get_config('local_meetinghouse_transcript', 'extexam_verifiername'));
        return $name !== '' ? $name : self::site_name('shortname');
    }

    /**
     * The second verifier's full name, for the line on the transcript. Labels use
     * the short name; a transcript is a formal document and spells it out.
     *
     * @return string plain text, not escaped
     */
    public static function verifier_fullname(): string {
        $name = trim((string) get_config('local_meetinghouse_transcript', 'extexam_verifierfullname'));
        return $name !== '' ? $name : self::site_name('fullname');
    }

    /**
     * The site's short or full name as plain text.
     *
     * Multilang filters apply, then tags go, because callers pass the name
     * into strings and the PDF, which expect plain text.
     *
     * @param string $field 'shortname' or 'fullname'
     * @return string plain text, not escaped
     */
    private static function site_name(string $field): string {
        $name = format_string(get_site()->$field, true, ['context' => \context_system::instance(), 'escape' => false]);
        return trim(strip_tags($name));
    }

    /**
     * Whether a row carries a mark of this kind.
     *
     * @param \stdClass $row
     * @param string $kind
     * @return bool
     */
    public static function has_mark(\stdClass $row, string $kind): bool {
        $field = $kind . 'verifiedtime';
        return !empty($row->$field);
    }

    /**
     * The verification state: none, center, net or both.
     *
     * @param \stdClass $row
     * @return string
     */
    public static function state(\stdClass $row): string {
        $center = self::has_mark($row, 'center');
        $net = self::has_mark($row, 'net');
        if ($center && $net) {
            return 'both';
        }
        return $center ? 'center' : ($net ? 'net' : 'none');
    }

    /**
     * Whether a person is a member of the school that owns the cohort.
     * No site admin pass: the center mark means the student's own center
     * vouches, and a site admin outside that school is not the center.
     *
     * @param int $cohortid
     * @param int|null $userid
     * @return bool
     */
    public static function is_center_member(int $cohortid, ?int $userid = null): bool {
        global $USER, $DB;
        if ($cohortid <= 0) {
            return false;
        }
        $userid = $userid ?? (int)$USER->id;
        if (!$DB->get_manager()->table_exists('local_meetinghouse_transcript_tenant_users')) {
            return false;
        }
        foreach (tenant_manager::get_user_tenants($userid) as $tenant) {
            if (in_array($cohortid, array_map('intval', tenant_manager::get_tenant_cohort_ids((int)$tenant->id)), true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the current user holds the right to place or remove this
     * kind of mark on this row, before evidence and the two-person rule.
     *
     * @param \stdClass $row
     * @param string $kind
     * @return string|null
     */
    private static function may_handle(\stdClass $row, string $kind): ?string {
        $context = \context_system::instance();
        if ($kind === 'center') {
            if ((int)$row->cohortid <= 0) {
                return 'extexam_err_centernocohort';
            }
            if (
                !has_capability('local/meetinghouse_transcript:verifyextexamcenter', $context, null, false)
                    || !self::is_center_member((int)$row->cohortid)
            ) {
                return 'extexam_err_notcenter';
            }
            return null;
        }
        if (is_siteadmin()) {
            return null;
        }
        // Under the partition rule a NELT verifier who is not a site admin
        // still works only inside the schools they belong to.
        if (
            !has_capability('local/meetinghouse_transcript:verifyextexamnet', $context)
                || !school_scope::can_see_cohort((int)$row->cohortid)
        ) {
            return 'extexam_err_notnet';
        }
        return null;
    }

    /**
     * Whether the current user may place this mark now.
     *
     * @param \stdClass $row The result
     * @param string $kind 'center' or 'net'
     * @return string|null null when allowed, else the error string key
     */
    public static function can_mark(\stdClass $row, string $kind): ?string {
        global $USER;
        if (!in_array($kind, self::KINDS, true)) {
            return 'extexam_err_kind';
        }
        if ($error = self::may_handle($row, $kind)) {
            return $error;
        }
        // A mark is someone else vouching for the result, so a verifier who
        // also sat an exam cannot vouch for their own.
        if ((int)$row->userid === (int)$USER->id) {
            return 'extexam_err_ownrow';
        }
        if (($row->status ?? 'taken') !== 'taken') {
            return 'extexam_err_nottaken';
        }
        if (self::has_mark($row, $kind)) {
            return 'extexam_err_marked';
        }
        if (register::file_count((int)$row->id) === 0) {
            return 'extexam_err_nofile';
        }
        $other = ($kind === 'center' ? 'net' : 'center') . 'verifiedby';
        if (self::has_mark($row, $kind === 'center' ? 'net' : 'center') && (int)$row->$other === (int)$USER->id) {
            return 'extexam_err_samemarker';
        }
        return null;
    }

    /**
     * Whether the current user may remove this mark.
     *
     * @param \stdClass $row
     * @param string $kind
     *
     * @return string|null null when allowed, else the error string key
     */
    public static function can_unmark(\stdClass $row, string $kind): ?string {
        if (!in_array($kind, self::KINDS, true)) {
            return 'extexam_err_kind';
        }
        if ($error = self::may_handle($row, $kind)) {
            return $error;
        }
        return self::has_mark($row, $kind) ? null : 'extexam_err_notmarked';
    }

    /**
     * Place a mark.
     *
     * @param int $id Result id
     * @param string $kind 'center' or 'net'
     * @param string $method ownerservice, original or issuer
     * @param string|null $note Optional note
     */
    public static function mark(int $id, string $kind, string $method, ?string $note): void {
        global $DB, $USER;
        $row = register::get_visible($id);
        if ($error = self::can_mark($row, $kind)) {
            throw new \moodle_exception($error, 'local_meetinghouse_transcript', '', self::verifier_name());
        }
        if (!in_array($method, self::METHODS, true)) {
            throw new \moodle_exception('extexam_err_method', 'local_meetinghouse_transcript');
        }
        if ($method === 'ownerservice' && trim((string)$row->reportref) === '') {
            throw new \moodle_exception('extexam_err_verifyref', 'local_meetinghouse_transcript');
        }
        $note = trim((string)$note);
        $note = $note === '' ? null : \core_text::substr($note, 0, 255);
        $now = time();
        $update = (object)[
            'id' => $id,
            $kind . 'verifiedby' => (int)$USER->id,
            $kind . 'verifiedtime' => $now,
            $kind . 'verifymethod' => $method,
            $kind . 'verifynote' => $note,
        ];
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('local_meetinghouse_transcript_extexam', $update);
        register::log($id, (int)$row->userid, 'verify' . $kind, ['method' => $method, 'note' => $note]);
        $transaction->allow_commit();
    }

    /**
     * Remove a mark, with a reason.
     *
     * @param int $id Result id
     * @param string $kind 'center' or 'net'
     * @param string $reason Why; required
     */
    public static function unmark(int $id, string $kind, string $reason): void {
        global $DB;
        $row = register::get_visible($id);
        if ($error = self::can_unmark($row, $kind)) {
            throw new \moodle_exception($error, 'local_meetinghouse_transcript', '', self::verifier_name());
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new \moodle_exception('extexam_err_unmarkreason', 'local_meetinghouse_transcript');
        }
        $transaction = $DB->start_delegated_transaction();
        self::clear($row, $kind, $reason);
        $DB->update_record('local_meetinghouse_transcript_extexam', (object)array_intersect_key(
            (array)$row,
            array_flip(['id', $kind . 'verifiedby', $kind . 'verifiedtime', $kind . 'verifymethod', $kind . 'verifynote'])
        ));
        $transaction->allow_commit();
    }

    /**
     * Clear one mark on the row object and log it. The caller writes the
     * row; register::save() uses this inside its own transaction.
     *
     * @param \stdClass $row
     * @param string $kind
     * @param string $reason
     */
    public static function clear(\stdClass $row, string $kind, string $reason): void {
        if (!self::has_mark($row, $kind)) {
            return;
        }
        $detail = [
            'reason' => $reason,
            'by' => (int)$row->{$kind . 'verifiedby'},
            'time' => (int)$row->{$kind . 'verifiedtime'},
            'method' => $row->{$kind . 'verifymethod'},
        ];
        foreach (['verifiedby', 'verifiedtime', 'verifymethod', 'verifynote'] as $suffix) {
            $row->{$kind . $suffix} = null;
        }
        register::log((int)$row->id, (int)$row->userid, 'unverify' . $kind, $detail);
    }

    /**
     * Clear both marks, logging each, because the score they vouched for
     * changed. Notes, timing and cohort changes never come here.
     *
     * @param \stdClass $row
     * @param string $reason
     */
    public static function clear_all(\stdClass $row, string $reason = 'scorechanged'): void {
        foreach (self::KINDS as $kind) {
            self::clear($row, $kind, $reason);
        }
    }
}
