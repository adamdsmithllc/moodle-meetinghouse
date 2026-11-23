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

namespace local_meetinghouse_core;

/**
 * The name of the site cohort that holds the program's staff.
 *
 * Every plugin reads the staff cohort's name from here, so a site whose staff
 * cohort is not called Faculty changes one setting instead of the code.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class staff_cohort {
    /** @var string Name used when the setting is empty. */
    public const DEFAULT_NAME = 'Faculty';

    /**
     * The staff cohort's name, from the core setting staffcohortname.
     *
     * @return string the trimmed setting, or 'Faculty' when it is empty
     */
    public static function name(): string {
        $name = trim((string) get_config('local_meetinghouse_core', 'staffcohortname'));
        return $name === '' ? self::DEFAULT_NAME : $name;
    }
}
