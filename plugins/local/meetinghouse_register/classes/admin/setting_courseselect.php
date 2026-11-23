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

namespace local_meetinghouse_register\admin;

/**
 * Admin setting: pick one course of the site, or none.
 *
 * The course list is read only when the setting is shown or saved, so the
 * admin tree does not load every course on each page.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class setting_courseselect extends \admin_setting_configselect {
    /**
     * Constructor. The default is no course.
     *
     * @param string $name setting name, as component/name
     * @param string $visiblename label
     * @param string $description help text
     */
    public function __construct($name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, 0, null);
    }

    /**
     * Load "no course" followed by every course of the site, by name.
     *
     * @return bool true once the choices are loaded
     */
    public function load_choices() {
        global $DB;

        if (is_array($this->choices)) {
            return true;
        }
        $this->choices = [0 => get_string('setting_defaultcourse_none', 'local_meetinghouse_register')];
        $courses = $DB->get_records_select(
            'course',
            'id <> :siteid',
            ['siteid' => SITEID],
            'fullname ASC, id ASC',
            'id, fullname, shortname'
        );
        foreach ($courses as $course) {
            $context = \context_course::instance($course->id, IGNORE_MISSING) ?: \context_system::instance();
            $this->choices[$course->id] = format_string($course->fullname, true, ['context' => $context])
                . ' (' . s($course->shortname) . ')';
        }
        return true;
    }
}
