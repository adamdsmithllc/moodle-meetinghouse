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
 * The office's own notes in the client report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * The office's own notes in the client report.
 *
 * One about attendance for each program and one for each class. They are kept,
 * so the next report starts from the last text. They hang on the program, not
 * on the client: two schools can share a client, and must not read each other.
 */
class report_notes {
    /** The table the notes are kept in. */
    public const TABLE = 'local_meetinghouse_transcript_report_notes';

    /**
     * The notes of some programs.
     *
     * @param int[] $cohortids
     * @return stdClass {attendance: [cohort id => text], classes: [group id => text]}
     */
    public static function get(array $cohortids): stdClass {
        global $DB;
        $out = (object) ['attendance' => [], 'classes' => []];
        foreach ($DB->get_records_list(self::TABLE, 'cohortid', $cohortids, 'id') as $row) {
            if ((int) $row->groupid) {
                $out->classes[(int) $row->groupid] = $row->note;
            } else {
                $out->attendance[(int) $row->cohortid] = $row->note;
            }
        }
        return $out;
    }

    /**
     * What a page keeps of a note it shows, to tell afterwards who changed it.
     *
     * @param string $note
     * @return string
     */
    public static function stamp(string $note): string {
        // A browser sends its own line ends.
        return sha1(trim(str_replace("\r\n", "\n", $note)));
    }

    /**
     * Store one note. An empty one removes the row.
     *
     * @param int $cohortid
     * @param int $groupid The class, 0 for the attendance note
     * @param string $note
     * @param string|null $stamp Of the note the writer saw, null to write whatever stands there
     * @return bool False when somebody else has changed the note since: theirs stays
     */
    public static function save(int $cohortid, int $groupid, string $note, ?string $stamp = null): bool {
        global $DB, $USER;

        $note = trim($note);
        $key = ['cohortid' => $cohortid, 'groupid' => $groupid];
        $row = $DB->get_record(self::TABLE, $key);
        // The page posts every field, and one its writer left alone says nothing about what others wrote.
        if ($stamp !== null && self::stamp($note) === $stamp) {
            return true;
        }
        $now = self::stamp($row->note ?? '');
        if ($stamp !== null && $now !== $stamp && $now !== self::stamp($note)) {
            return false;
        }
        if ($note === '') {
            $DB->delete_records(self::TABLE, $key);
        } else if (!$row) {
            $DB->insert_record(self::TABLE, (object) ($key + ['note' => $note, 'usermodified' => (int) $USER->id,
                'timemodified' => time()]));
        } else if ($row->note !== $note) {
            // An unchanged note keeps the person who wrote it.
            $DB->update_record(self::TABLE, (object) ['id' => $row->id, 'note' => $note, 'usermodified' => (int) $USER->id,
                'timemodified' => time()]);
        }
        return true;
    }
}
