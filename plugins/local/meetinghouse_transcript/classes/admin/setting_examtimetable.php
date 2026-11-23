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
 * Exam timetable admin setting.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\admin;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Textarea that refuses a timetable the schedule engine cannot read.
 *
 * The page also skips bad lines at run time, but catching them here means
 * a typo never silently drops a sitting from every exam.
 */
class setting_examtimetable extends \admin_setting_configtextarea {
    /**
     * Validate every line through the same parser the engine uses.
     *
     * @param string $data
     * @return true|string
     */
    public function validate($data) {
        [$lines, $errors] = \local_meetinghouse_transcript\exam_schedule_engine::parse_timetable((string)$data);
        if ($errors) {
            return implode(' ', $errors);
        }
        if (!$lines) {
            return get_string('sched_err_timetable_empty', 'local_meetinghouse_transcript');
        }
        return true;
    }
}
