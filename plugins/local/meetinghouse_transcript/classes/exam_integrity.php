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
 * What an academic integrity flag on an exam score carries with it.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * Evidence files, the lists of flags, and how a flagged score is shown.
 *
 * The flag itself is a part of the score's row, and exam_scheme_engine puts it
 * on and takes it off. Evidence is filed under the id of that row.
 */
class exam_integrity {
    /** File area of the evidence, in the system context. */
    public const FILEAREA = 'integrity_evidence';

    /** Limits of the evidence file manager. */
    public const FILE_OPTIONS = ['subdirs' => 0, 'maxfiles' => 20];

    /**
     * May this person flag scores, and open the evidence?
     *
     * @return bool
     */
    public static function can_flag(): bool {
        return has_capability('local/meetinghouse_transcript:flagintegrity', \context_system::instance());
    }

    /**
     * The page of one score, or of all flags.
     *
     * @param int $examid
     * @param int $userid
     * @return \moodle_url
     */
    public static function url(int $examid = 0, int $userid = 0): \moodle_url {
        return new \moodle_url(
            '/local/meetinghouse_transcript/exam_integrity.php',
            $examid ? ['examid' => $examid, 'userid' => $userid] : []
        );
    }

    /**
     * A score for a page: under a flag the one earned is struck through, with what it counts as.
     *
     * @param stdClass $row A grade row with score and flagged
     * @return string HTML
     */
    public static function score_html(stdClass $row): string {
        $score = format_float((float) $row->score, 2, true, true);
        if ((int) $row->flagged !== 1) {
            return $score;
        }
        return \html_writer::tag('s', $score, ['class' => 'text-muted']) . ' '
            . \html_writer::span(get_string('es_int_countszero', 'local_meetinghouse_transcript'), 'badge text-bg-danger');
    }

    /**
     * The flagged scores of one student in one scheme, in the order of its exams.
     *
     * @param int $schemeid
     * @param int $userid
     * @return stdClass[] examname, level, maxscore, score, flagnote, timeflagged
     */
    public static function of_student(int $schemeid, int $userid): array {
        global $DB;
        return array_values($DB->get_records_sql(
            "SELECT eg.id, eg.score, eg.flagnote, eg.timeflagged, e.name AS examname, e.level, e.maxscore
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
              WHERE e.schemeid = :schemeid AND eg.userid = :userid AND eg.flagged = 1
           ORDER BY e.sortorder, e.id",
            ['schemeid' => $schemeid, 'userid' => $userid]
        ));
    }

    /**
     * The flags in force that the viewer's school covers, newest first.
     *
     * @return stdClass[] grade rows with exam, cohort, the student's and the flagger's names, and the number of files
     */
    public static function in_force(): array {
        global $DB;

        [$scope, $params] = self::scope_sql();
        $rows = $DB->get_records_sql(
            "SELECT eg.*, e.name AS examname, e.level, e.maxscore, c.name AS cohortname, " . self::names_sql() . "
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
               JOIN {cohort} c ON c.id = s.cohortid
               JOIN {user} u ON u.id = eg.userid AND u.deleted = 0
          LEFT JOIN {user} b ON b.id = eg.flaggedby
              WHERE eg.flagged = 1 $scope
           ORDER BY eg.timeflagged DESC, eg.id DESC",
            $params
        );
        $files = self::evidence_counts(array_keys($rows));
        foreach ($rows as $row) {
            $row->files = $files[(int) $row->id] ?? 0;
        }
        return array_values($rows);
    }

    /**
     * The flags that were lifted, from the history of the scores, newest first. A score flagged again
     * after a lift is in both lists.
     *
     * @return stdClass[] history rows (note is why it was lifted) with finding, exam, cohort and names
     */
    public static function lifted(): array {
        global $DB;

        [$scope, $params] = self::scope_sql();
        $rows = $DB->get_records_sql(
            "SELECT h.id, h.examid, h.userid, h.newscore AS score, h.note, h.timechanged, e.name AS examname, e.level,
                    e.maxscore, c.name AS cohortname, " . self::names_sql() . ",
                    (SELECT MAX(f.id)
                       FROM {local_meetinghouse_transcript_exam_grade_history} f
                      WHERE f.examid = h.examid AND f.userid = h.userid AND f.action = 'integrity_flag'
                            AND f.id < h.id) AS flagid
               FROM {local_meetinghouse_transcript_exam_grade_history} h
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = h.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
               JOIN {cohort} c ON c.id = s.cohortid
               JOIN {user} u ON u.id = h.userid AND u.deleted = 0
          LEFT JOIN {user} b ON b.id = h.changedby
              WHERE h.action = 'integrity_lift' $scope
           ORDER BY h.timechanged DESC, h.id DESC",
            $params
        );
        $flagids = array_filter(array_column($rows, 'flagid'));
        $findings = $flagids ? $DB->get_records_list(
            'local_meetinghouse_transcript_exam_grade_history',
            'id',
            $flagids,
            '',
            'id, note'
        ) : [];
        foreach ($rows as $row) {
            $row->finding = (string) ($findings[$row->flagid]->note ?? '');
        }
        return array_values($rows);
    }

    /**
     * The evidence files of a score.
     *
     * @param int $gradeid
     * @return \stored_file[]
     */
    public static function evidence(int $gradeid): array {
        return get_file_storage()->get_area_files(
            \context_system::instance()->id,
            'local_meetinghouse_transcript',
            self::FILEAREA,
            $gradeid,
            'filename',
            false
        );
    }

    /**
     * May this person open the evidence of a score: the flag right, and the school of the score's program.
     *
     * @param int $gradeid
     * @return bool
     */
    public static function can_open_evidence(int $gradeid): bool {
        global $DB;

        if (!self::can_flag()) {
            return false;
        }
        $cohortid = (int) $DB->get_field_sql(
            "SELECT s.cohortid
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              WHERE eg.id = ?",
            [$gradeid]
        );
        return $cohortid && school_scope::can_see_cohort($cohortid);
    }

    /**
     * Give a carried score the evidence of the score it was copied from. A file it already has is not added again.
     *
     * @param int $fromgradeid
     * @param int $togradeid
     */
    public static function copy_evidence(int $fromgradeid, int $togradeid): void {
        $fs = get_file_storage();
        $have = [];
        foreach (self::evidence($togradeid) as $file) {
            $have[$file->get_contenthash()] = true;
        }
        foreach (self::evidence($fromgradeid) as $file) {
            if (isset($have[$file->get_contenthash()])) {
                continue;
            }
            $name = $fs->get_unused_filename(
                $file->get_contextid(),
                $file->get_component(),
                self::FILEAREA,
                $togradeid,
                $file->get_filepath(),
                $file->get_filename()
            );
            $fs->create_file_from_storedfile(['itemid' => $togradeid, 'filename' => $name], $file);
        }
    }

    /**
     * Delete the evidence of scores that are about to be deleted.
     *
     * @param string $select WHERE clause on the exam grades table
     * @param array $params
     */
    public static function delete_evidence(string $select, array $params): void {
        global $DB;

        $contextid = \context_system::instance()->id;
        $fs = get_file_storage();
        $held = array_flip($DB->get_fieldset_sql(
            "SELECT DISTINCT itemid
               FROM {files}
              WHERE contextid = ? AND component = 'local_meetinghouse_transcript' AND filearea = ?",
            [$contextid, self::FILEAREA]
        ));
        if (!$held) {
            return;
        }
        foreach ($DB->get_fieldset_select('local_meetinghouse_transcript_exam_grades', 'id', $select, $params) as $id) {
            if (isset($held[(int) $id])) {
                $fs->delete_area_files($contextid, 'local_meetinghouse_transcript', self::FILEAREA, (int) $id);
            }
        }
    }

    /**
     * How many evidence files each score has.
     *
     * @param int[] $gradeids
     * @return int[] grade id => files
     */
    private static function evidence_counts(array $gradeids): array {
        global $DB;

        if (!$gradeids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($gradeids, SQL_PARAMS_NAMED, 'g');
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT itemid, COUNT(1)
               FROM {files}
              WHERE contextid = :contextid AND component = 'local_meetinghouse_transcript' AND filearea = :area
                    AND filename <> '.' AND itemid $in
           GROUP BY itemid",
            $params + ['contextid' => \context_system::instance()->id, 'area' => self::FILEAREA]
        ));
    }

    /**
     * The condition that keeps a list to the viewer's school.
     *
     * @return array [SQL starting with AND or empty, params]
     */
    private static function scope_sql(): array {
        [$sql, $params] = school_scope::cohort_in_sql('s.cohortid', 'intg');
        return [$sql === '' ? '' : "AND $sql", $params];
    }

    /**
     * Name columns of the student (u_) and of the staff member (b_).
     *
     * @return string
     */
    private static function names_sql(): string {
        $fields = \core_user\fields::for_name();
        return $fields->get_sql('u', false, 'u_', '', false)->selects . ', '
            . $fields->get_sql('b', false, 'b_', '', false)->selects;
    }

    /**
     * A name from the columns of names_sql().
     *
     * @param stdClass $row
     * @param string $prefix u_ or b_
     * @return string Empty when there is no such person
     */
    public static function name(stdClass $row, string $prefix): string {
        $person = new stdClass();
        foreach (\core_user\fields::get_name_fields() as $field) {
            $person->$field = $row->{$prefix . $field} ?? '';
        }
        return trim(fullname($person));
    }
}
