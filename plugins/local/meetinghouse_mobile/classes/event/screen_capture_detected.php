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

namespace local_meetinghouse_mobile\event;

/**
 * The app reported a screenshot, or a screen recording that shows the app.
 *
 * The phone tells the app and the app tells the site, so the record is only as
 * complete as the phone allows: Android 14 and later for screenshots, Android 15
 * and later for recordings.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class screen_capture_detected extends \core\event\base {
    /**
     * Set the basic event properties.
     */
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * The event's name in the log.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventscreencapture', 'local_meetinghouse_mobile');
    }

    /**
     * What happened, for the log's description column.
     *
     * @return string
     */
    public function get_description() {
        $what = $this->other['kind'] === 'recording'
            ? 'had the app on screen during a screen recording'
            : 'took a screenshot in the app';
        $where = $this->other['url'] === '' ? '' : " on the page '{$this->other['url']}'";
        return "The user with id '{$this->userid}' {$what}{$where}.";
    }

    /**
     * Refuse an event that does not say what was captured.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['kind']) || !isset($this->other['url'])) {
            throw new \coding_exception('The kind and url values must be set in other.');
        }
    }

    /**
     * Nothing in other names a record that a restore would renumber.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
