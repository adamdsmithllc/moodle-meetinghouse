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

/**
 * The speaking and writing scales a school marks by, and their versions.
 *
 * A scale is one skill at one level for one school; school 0 holds the
 * ready-made set that ships with the plugin. Its text lives in versions. A
 * version is a draft until it is published and is never changed after that: a
 * correction is a new version, and the old one stays readable at its own
 * address, because a mark was given by the words of that day.
 *
 * A school's own scale stands in for the ready-made one of the same skill and
 * level. Where it has none, the ready-made one is used, unless the school has
 * turned the ready-made set off.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class rating_scales {
    /** @var string The scales, one row per school, skill and level. */
    private const SCALES = 'local_meetinghouse_transcript_scales';

    /** @var string The versions of each scale. */
    private const VERSIONS = 'local_meetinghouse_transcript_scale_versions';

    /** @var string The schools. */
    private const TENANTS = 'local_meetinghouse_transcript_tenants';

    /** @var string The right to write a school's scales: the one that shapes its exams. */
    public const CAPABILITY = 'local/meetinghouse_transcript:manageexamschemes';

    // Who may do what.

    /**
     * The schools whose scales a person may read: every active school for a
     * site admin, else the ones they work for and the one they study at.
     *
     * @param int $userid
     * @return array id => name, unformatted
     */
    public static function reader_schools(int $userid): array {
        if (is_siteadmin($userid)) {
            $schools = tenant_manager::get_active_tenants();
        } else {
            $schools = tenant_manager::get_user_tenants($userid);
            if ($own = tenant_manager::get_user_school($userid)) {
                $schools += [$own->id => $own];
            }
        }
        return array_map(static fn($school) => $school->name, $schools);
    }

    /**
     * The schools whose scales the current user may write.
     *
     * @return array id => name, unformatted
     */
    public static function manager_schools(): array {
        global $USER;
        if (!has_capability(self::CAPABILITY, \context_system::instance())) {
            return [];
        }
        $schools = is_siteadmin() ? tenant_manager::get_active_tenants() : tenant_manager::get_user_tenants((int) $USER->id);
        return array_map(static fn($school) => $school->name, $schools);
    }

    /**
     * Whether the current user may read a version. The ready-made set is
     * public to every signed-in user; a draft is its writers' alone.
     *
     * @param \stdClass $version As get_version() gives it
     * @return bool
     */
    public static function can_read(\stdClass $version): bool {
        global $USER;
        if (!$version->timepublished) {
            return isset(self::manager_schools()[$version->tenantid]);
        }
        return !$version->tenantid || is_siteadmin() || isset(self::reader_schools((int) $USER->id)[$version->tenantid]);
    }

    /**
     * Address of the reading page, opened at the school of a cohort and at a
     * level where these are known.
     *
     * @param int $cohortid 0 for none
     * @param string $level
     * @return \moodle_url
     */
    public static function reading_url(int $cohortid = 0, string $level = ''): \moodle_url {
        global $USER;
        $params = $level === '' ? [] : ['level' => $level];
        $school = $cohortid ? tenant_manager::get_cohort_tenant($cohortid) : null;
        if ($school && isset(self::reader_schools((int) $USER->id)[$school->id])) {
            $params['school'] = $school->id;
        }
        return new \moodle_url('/local/meetinghouse_transcript/scales.php', $params);
    }

    // Reading.

    /**
     * One version with its scale's school, skill and level, and its text read.
     *
     * @param int $versionid
     * @return \stdClass|null
     */
    public static function get_version(int $versionid): ?\stdClass {
        global $DB;
        $row = $DB->get_record_sql(self::version_sql() . ' WHERE v.id = ?', [$versionid]);
        return $row ? self::hydrate($row) : null;
    }

    /**
     * The versions in use at a school: its own, and the ready-made ones for
     * what it has not written itself. School 0 gives the ready-made set.
     *
     * @param int $tenantid
     * @return \stdClass[] By level, then skill
     */
    public static function in_use(int $tenantid): array {
        global $DB;
        $sql = self::version_sql() . ' WHERE s.tenantid = ? AND v.timepublished > 0 AND v.timeended = 0';
        $rows = self::keyed($DB->get_records_sql($sql, [$tenantid]));
        if ($tenantid && self::uses_ready_made($tenantid)) {
            $rows += self::keyed($DB->get_records_sql($sql, [0]));
        }
        return self::sorted(array_map(self::hydrate(...), $rows));
    }

    /**
     * The drafts a school has open.
     *
     * @param int $tenantid
     * @return \stdClass[] By level, then skill
     */
    public static function drafts(int $tenantid): array {
        global $DB;
        $sql = self::version_sql() . ' WHERE s.tenantid = ? AND v.timepublished = 0';
        return self::sorted(array_map(self::hydrate(...), self::keyed($DB->get_records_sql($sql, [$tenantid]))));
    }

    /**
     * The last version of each scale a school has taken out of use.
     *
     * @param int $tenantid
     * @return \stdClass[] By level, then skill
     */
    public static function out_of_use(int $tenantid): array {
        global $DB;
        // In order of version, so the last one of a scale is the one that stays.
        $rows = self::keyed($DB->get_records_sql(
            self::version_sql() . ' WHERE s.tenantid = ? AND v.timepublished > 0 AND NOT EXISTS (
                SELECT 1 FROM {' . self::VERSIONS . '} n
                 WHERE n.scaleid = v.scaleid AND n.timepublished > 0 AND n.timeended = 0)
              ORDER BY v.version',
            [$tenantid]
        ));
        return self::sorted(array_map(self::hydrate(...), $rows));
    }

    /**
     * The published versions of one scale, newest first, without their text.
     *
     * @param int $scaleid
     * @return \stdClass[]
     */
    public static function history(int $scaleid): array {
        global $DB;
        return array_values($DB->get_records_select(
            self::VERSIONS,
            'scaleid = ? AND timepublished > 0',
            [$scaleid],
            'version DESC',
            'id, version, timepublished, timeended'
        ));
    }

    /**
     * Whether a school uses the ready-made set for what it has not written.
     *
     * @param int $tenantid
     * @return bool
     */
    public static function uses_ready_made(int $tenantid): bool {
        global $DB;
        return (bool) $DB->get_field(self::TENANTS, 'readyscales', ['id' => $tenantid]);
    }

    /**
     * Turn the ready-made set on or off for a school.
     *
     * @param int $tenantid
     * @param bool $on
     */
    public static function set_ready_made(int $tenantid, bool $on): void {
        global $DB;
        $DB->set_field(self::TENANTS, 'readyscales', $on ? 1 : 0, ['id' => $tenantid]);
    }

    // Writing.

    /**
     * Open a draft for a school's scale.
     *
     * @param int $tenantid
     * @param string $skill
     * @param string $level
     * @param array $content
     * @param bool $replace Put the text over a draft that is open already
     * @return array [version id, whether the draft holds the text given]
     */
    public static function open_draft(int $tenantid, string $skill, string $level, array $content, bool $replace = false): array {
        global $DB, $USER;
        $transaction = $DB->start_delegated_transaction();
        $scaleid = self::scale_id($tenantid, $skill, $level);
        $draft = $DB->get_record(self::VERSIONS, ['scaleid' => $scaleid, 'timepublished' => 0], 'id', IGNORE_MULTIPLE);
        if ($draft && $replace) {
            self::save_draft((int) $draft->id, $content);
        }
        $id = $draft ? (int) $draft->id : $DB->insert_record(self::VERSIONS, (object) [
            'scaleid' => $scaleid,
            'version' => 0,
            'content' => self::encode($content),
            'createdby' => $USER->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
        $transaction->allow_commit();
        return [$id, !$draft || $replace];
    }

    /**
     * Save the text of a draft. A published version is refused.
     *
     * @param int $versionid
     * @param array $content
     */
    public static function save_draft(int $versionid, array $content): void {
        global $DB;
        self::require_draft($versionid);
        $DB->update_record(self::VERSIONS, (object) [
            'id' => $versionid,
            'content' => self::encode($content),
            'timemodified' => time(),
        ]);
    }

    /**
     * Publish a draft: it takes the next number and the version before it ends.
     *
     * @param int $versionid
     * @return string[] What keeps it from being published; empty when it is published
     */
    public static function publish(int $versionid): array {
        global $DB, $USER;
        $draft = self::require_draft($versionid);
        $problems = rating_scale_format::problems(self::decode($draft->content));
        if ($problems) {
            return $problems;
        }
        self::put_in_use($draft, (int) $USER->id);
        return [];
    }

    /**
     * Delete a draft, and its scale when nothing of it was ever published.
     *
     * @param int $versionid
     */
    public static function delete_draft(int $versionid): void {
        global $DB;
        $draft = self::require_draft($versionid);
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records(self::VERSIONS, ['id' => $draft->id]);
        if (!$DB->record_exists(self::VERSIONS, ['scaleid' => $draft->scaleid])) {
            $DB->delete_records(self::SCALES, ['id' => $draft->scaleid]);
        }
        $transaction->allow_commit();
    }

    /**
     * Take a scale out of use. Its versions stay readable.
     *
     * @param int $scaleid
     */
    public static function withdraw(int $scaleid): void {
        global $DB;
        $DB->set_field_select(
            self::VERSIONS,
            'timeended',
            time(),
            'scaleid = ? AND timepublished > 0 AND timeended = 0',
            [$scaleid]
        );
    }

    /**
     * Put the scales of an import file into drafts. Nothing is written when
     * the file has a problem or would run over an open draft.
     *
     * @param int $tenantid
     * @param string $json
     * @param bool $replace Put the file's text over drafts that are open
     * @return array [drafts made, scales left alone because the school uses the same text, problems]
     */
    public static function import(int $tenantid, string $json, bool $replace): array {
        global $DB;
        [$scales, $problems] = rating_scale_format::read_file($json);
        if ($problems) {
            return [0, 0, $problems];
        }
        $drafts = self::keyed(self::drafts($tenantid));
        $current = self::keyed(array_filter(self::in_use($tenantid), static fn($row) => $row->tenantid === $tenantid));
        $same = 0;
        $write = [];
        foreach ($scales as [$skill, $level, $content]) {
            $key = self::key($skill, $level);
            if (isset($drafts[$key]) && !$replace) {
                $problems[] = get_string('rscale_err_draftopen', 'local_meetinghouse_transcript', self::label($skill, $level));
            } else if (!isset($drafts[$key]) && isset($current[$key]) && $current[$key]->content === $content) {
                $same++;
            } else {
                $write[] = [$skill, $level, $content];
            }
        }
        if ($problems) {
            return [0, 0, $problems];
        }
        $transaction = $DB->start_delegated_transaction();
        foreach ($write as [$skill, $level, $content]) {
            self::open_draft($tenantid, $skill, $level, $content, $replace);
        }
        $transaction->allow_commit();
        return [count($write), $same, []];
    }

    /**
     * Load the ready-made set from the plugin's own file. A scale that reads as
     * before is left alone; a changed one becomes a new version; one the file
     * no longer has goes out of use.
     */
    public static function load_ready_made(): void {
        global $DB;
        [$scales, $problems] = rating_scale_format::read_file(file_get_contents(__DIR__ . '/../scales/ready_made.json'));
        if ($problems) {
            throw new \coding_exception('ready_made.json: ' . implode(' ', $problems));
        }
        $transaction = $DB->start_delegated_transaction();
        $current = self::keyed(self::in_use(0));
        foreach ($scales as [$skill, $level, $content]) {
            $key = self::key($skill, $level);
            $before = $current[$key] ?? null;
            unset($current[$key]);
            if ($before && $before->content === $content) {
                continue;
            }
            $draft = (object) ['scaleid' => self::scale_id(0, $skill, $level), 'version' => 0,
                'content' => self::encode($content), 'timecreated' => time(), 'timemodified' => time()];
            $draft->id = $DB->insert_record(self::VERSIONS, $draft);
            self::put_in_use($draft, 0);
        }
        foreach ($current as $gone) {
            self::withdraw((int) $gone->scaleid);
        }
        $transaction->allow_commit();
    }

    // Names.

    /**
     * The name of a scale: its skill and its level.
     *
     * @param string $skill
     * @param string $level
     * @return string Plain text
     */
    public static function label(string $skill, string $level): string {
        return get_string('rscale_label', 'local_meetinghouse_transcript', (object) [
            'skill' => get_string('rscale_skill_' . $skill, 'local_meetinghouse_transcript'),
            'level' => $level,
        ]);
    }

    /**
     * What a scale is found by. Two spellings of one level are one level.
     *
     * @param string $skill
     * @param string $level
     * @return string
     */
    public static function key(string $skill, string $level): string {
        return $skill . ' ' . \core_text::strtolower($level);
    }

    // Helpers.

    /**
     * The select shared by every reader.
     *
     * @return string
     */
    private static function version_sql(): string {
        return 'SELECT v.*, s.tenantid, s.skill, s.scalelevel
                  FROM {' . self::VERSIONS . '} v
                  JOIN {' . self::SCALES . '} s ON s.id = v.scaleid';
    }

    /**
     * Give a row its numbers as numbers and its text as an array.
     *
     * @param \stdClass $row
     * @return \stdClass
     */
    private static function hydrate(\stdClass $row): \stdClass {
        foreach (['id', 'scaleid', 'tenantid', 'version', 'timepublished', 'timeended'] as $field) {
            $row->$field = (int) $row->$field;
        }
        $row->content = self::decode($row->content);
        return $row;
    }

    /**
     * Key rows by skill and level.
     *
     * @param \stdClass[] $rows
     * @return \stdClass[]
     */
    private static function keyed(array $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $out[self::key($row->skill, $row->scalelevel)] = $row;
        }
        return $out;
    }

    /**
     * Order rows by level, then skill: the CEFR levels from the bottom up, then
     * a school's own levels by name, with Level 2 before Level 10.
     *
     * @param \stdClass[] $rows
     * @return \stdClass[]
     */
    private static function sorted(array $rows): array {
        $ranks = array_flip(array_map(\core_text::strtolower(...), exam_scheme_engine::LEVELS));
        $rank = static fn($row) => $ranks[\core_text::strtolower($row->scalelevel)] ?? count($ranks);
        usort($rows, static fn($a, $b) => $rank($a) <=> $rank($b)
            ?: strnatcasecmp($a->scalelevel, $b->scalelevel) ?: strcmp($a->skill, $b->skill));
        return $rows;
    }

    /**
     * The id of a school's scale, made when it is new.
     *
     * @param int $tenantid
     * @param string $skill
     * @param string $level
     * @return int
     */
    private static function scale_id(int $tenantid, string $skill, string $level): int {
        global $DB;
        // Compared here and not in SQL: databases differ on whether b1 is B1.
        foreach ($DB->get_records(self::SCALES, ['tenantid' => $tenantid, 'skill' => $skill]) as $scale) {
            if (self::key($skill, $scale->scalelevel) === self::key($skill, $level)) {
                return (int) $scale->id;
            }
        }
        return $DB->insert_record(self::SCALES, (object) [
            'tenantid' => $tenantid,
            'skill' => $skill,
            'scalelevel' => $level,
            'timecreated' => time(),
        ]);
    }

    /**
     * A version that may still be changed. This is the one gate that keeps a
     * published version as it is.
     *
     * @param int $versionid
     * @return \stdClass
     */
    private static function require_draft(int $versionid): \stdClass {
        global $DB;
        $row = $DB->get_record(self::VERSIONS, ['id' => $versionid], '*', MUST_EXIST);
        if ($row->timepublished) {
            throw new \moodle_exception('rscale_err_published', 'local_meetinghouse_transcript');
        }
        return $row;
    }

    /**
     * End the version in use and put a draft in its place.
     *
     * @param \stdClass $draft
     * @param int $userid 0 for the plugin itself
     */
    private static function put_in_use(\stdClass $draft, int $userid): void {
        global $DB;
        $now = time();
        $transaction = $DB->start_delegated_transaction();
        $last = (int) $DB->get_field(self::VERSIONS, 'MAX(version)', ['scaleid' => $draft->scaleid]);
        self::withdraw((int) $draft->scaleid);
        $DB->update_record(self::VERSIONS, (object) [
            'id' => $draft->id,
            'version' => $last + 1,
            'timepublished' => $now,
            'publishedby' => $userid,
        ]);
        $transaction->allow_commit();
    }

    /**
     * A scale's text as it is stored.
     *
     * @param array $content
     * @return string
     */
    private static function encode(array $content): string {
        return json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * A scale's text read back.
     *
     * @param string $json
     * @return array
     */
    private static function decode(string $json): array {
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR) + rating_scale_format::blank();
    }
}
