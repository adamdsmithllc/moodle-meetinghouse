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
 * Fired when an admin exports an exam psychometric report.
 *
 * The identified copy carries student names outside the system, so
 * exports are logged with the copy type for audit.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\event;

/**
 * Event fired when an admin exports an exam psychometric report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class examreview_exported extends \core\event\base {
    /**
     * Set the CRUD type, education level and object table.
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'quiz';
    }

    /**
     * Return the event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('event_examreview_exported', 'local_meetinghouse_transcript');
    }

    /**
     * Return the event description for the logs.
     *
     * @return string
     */
    public function get_description() {
        $copy = $this->other['copy'] ?? 'unknown';
        $format = $this->other['format'] ?? 'unknown';
        return "The user with id '{$this->userid}' exported the "
            . "psychometric report for quiz with id '{$this->objectid}' "
            . "as a {$copy} copy in {$format} format.";
    }

    /**
     * Return the psychometrics page of the exported quiz.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url(
            '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
            ['quizid' => $this->objectid]
        );
    }

    /**
     * Map the object id for backup and restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'quiz', 'restore' => 'quiz'];
    }
}
