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
 * The marks on the parts of an exam, as far as this plugin needs them.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Tells the Exam gradebook activity what happens to exams and students here.
 *
 * The activity depends on this plugin and not the other way round, so it is called by name and every answer without it
 * is the one for an exam that has no parts.
 */
class exam_parts {
    /** The activity's side of it. */
    private const GRADEBOOK = '\\mod_mhgradebook\\carry';

    /**
     * Is the activity there, with its tables? Its files alone can be, in the middle of an upgrade.
     *
     * @return bool
     */
    private static function available(): bool {
        return get_config('mod_mhgradebook', 'version') && class_exists(self::GRADEBOOK);
    }

    /**
     * Exams a student has marks on some parts of, but not on all.
     *
     * @param int $userid
     * @return int[] exam id => when the latest of these marks was given, flagged or cleared
     */
    public static function half_marked(int $userid): array {
        return self::available() ? (self::GRADEBOOK)::half_marked($userid) : [];
    }

    /**
     * Which of some students have a mark on a part of any exam of a scheme.
     *
     * @param int $schemeid
     * @param int[] $userids
     * @return int[] user ids
     */
    public static function with_marks(int $schemeid, array $userids): array {
        return self::available() ? (self::GRADEBOOK)::with_marks($schemeid, $userids) : [];
    }

    /**
     * Has a student a mark on a part of an exam?
     *
     * @param int $examid
     * @param int $userid
     * @param bool $flagged Only one under an integrity flag
     * @return bool
     */
    public static function has_marks(int $examid, int $userid, bool $flagged = false): bool {
        return self::available() && (self::GRADEBOOK)::has_marks($examid, $userid, $flagged);
    }

    /**
     * Can another exam take all the marks a student has on the parts of one?
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @param bool $whole Whether these marks must also leave no part of the other exam empty
     * @return bool
     */
    public static function fits(int $fromexamid, int $toexamid, int $userid, bool $whole = false): bool {
        return self::available() && (self::GRADEBOOK)::fits($fromexamid, $toexamid, $userid, $whole);
    }

    /**
     * Copy a student's marks on the parts of one exam to another, where the newer of two marks on a part stands, and
     * bring a score worked out from the parts there in line.
     *
     * @param int $fromexamid
     * @param int $toexamid
     * @param int $userid
     * @param int $actorid
     * @param bool $flagsonly Only what is newer about a flag: the marks were never released and that scheme is
     */
    public static function copy(int $fromexamid, int $toexamid, int $userid, int $actorid, bool $flagsonly = false): void {
        if (self::available()) {
            (self::GRADEBOOK)::copy($fromexamid, $toexamid, $userid, $actorid, $flagsonly);
        }
    }

    /**
     * Where the exams with parts are typed part by part.
     *
     * @param int[] $groupids Classes
     * @param int[] $examids
     * @return array class group id => exam id => \moodle_url, for what the current user may open
     */
    public static function entry_urls(array $groupids, array $examids): array {
        return self::available() ? (self::GRADEBOOK)::entry_urls($groupids, $examids) : [];
    }

    /**
     * The flag on an exam's score was lifted: its parts are read again, and a score worked out from them follows.
     *
     * @param int $examid
     * @param int $userid
     */
    public static function flag_lifted(int $examid, int $userid): void {
        if (self::available()) {
            (self::GRADEBOOK)::flag_lifted($examid, $userid);
        }
    }

    /**
     * Remove the parts and marks of exams that are being deleted. Call it while the exams are still there.
     *
     * @param int[] $examids
     */
    public static function forget_exams(array $examids): void {
        if ($examids && self::available()) {
            (self::GRADEBOOK)::forget_exams($examids);
        }
    }
}
