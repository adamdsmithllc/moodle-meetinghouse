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
 * The old IELTS results page.
 *
 * IELTS entry now lives in the class grid of
 * the English exams register; this keeps bookmarks working.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();

$params = ['exam' => 'ielts'];
foreach (['cohortid', 'groupid'] as $key) {
    $value = optional_param($key, 0, PARAM_INT);
    if ($value) {
        $params[$key] = $value;
    }
}
header('Location: ' . (new moodle_url('/local/meetinghouse_transcript/extexam_bulk.php', $params))->out(false), true, 303);
exit;
