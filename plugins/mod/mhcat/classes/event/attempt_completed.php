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

namespace mod_mhcat\event;

/**
 * Event: a placement attempt closed, by the candidate, the clock or the close task.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class attempt_completed extends \core\event\base {
    /**
     * Build the event from an attempt row.
     *
     * @param \stdClass $attempt mhcat_attempts row
     * @param \context_module $context
     * @return self
     */
    public static function create_from_attempt(\stdClass $attempt, \context_module $context): self {
        $event = self::create([
            'objectid'      => (int) $attempt->id,
            'context'       => $context,
            'relateduserid' => (int) $attempt->userid,
            'other'         => [
                'catquizid'  => (int) $attempt->catquizid,
                'status'     => (string) ($attempt->status ?? ''),
                'stopreason' => (string) ($attempt->stopreason ?? ''),
            ],
        ]);
        $event->add_record_snapshot('mhcat_attempts', $attempt);
        return $event;
    }

    /**
     * Init.
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'mhcat_attempts';
    }

    /**
     * Name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventattemptcompleted', 'mhcat');
    }

    /**
     * Description.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' closed the placement attempt with id '$this->objectid' "
            . "of the user with id '$this->relateduserid' in the CAT Quiz with course module id '$this->contextinstanceid'.";
    }

    /**
     * URL.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/mod/mhcat/view.php', ['id' => $this->contextinstanceid]);
    }

    /**
     * Mapping for restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'mhcat_attempts', 'restore' => 'mhcat_attempt'];
    }

    /**
     * Mapping of other fields for restore.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['catquizid' => ['db' => 'mhcat', 'restore' => 'mhcat']];
    }
}
