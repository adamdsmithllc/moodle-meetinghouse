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
 * Custom profile field parameter defaults.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * Fills numeric params that core passes unguarded into mb_substr() and getdate().
 */
class profile_field_params {
    /** Default visible character width for text and textarea fields. */
    const DEFAULT_SIZE = 30;

    /** Default maximum length for text fields, matching core. */
    const DEFAULT_TEXT_MAXLENGTH = 2048;

    /** Default row count for textarea fields, matching core. */
    const DEFAULT_TEXTAREA_ROWS = 10;

    /** Earliest selectable year for datetime fields. */
    const DEFAULT_START_YEAR = 1940;

    /**
     * Populate blank params on a user_info_field record before insert.
     *
     * @param \stdClass $record Field record, modified in place.
     * @return \stdClass The same record.
     */
    public static function apply(\stdClass $record) {
        $datatype = isset($record->datatype) ? $record->datatype : '';

        switch ($datatype) {
            case 'text':
                self::fill($record, 'param1', self::DEFAULT_SIZE);
                self::fill($record, 'param2', self::DEFAULT_TEXT_MAXLENGTH);
                break;

            case 'textarea':
                self::fill($record, 'param1', self::DEFAULT_SIZE);
                self::fill($record, 'param2', self::DEFAULT_TEXTAREA_ROWS);
                break;

            case 'datetime':
                self::fill($record, 'param1', self::DEFAULT_START_YEAR);
                self::fill($record, 'param2', (int) date('Y'));
                self::fill($record, 'param3', 0);
                self::fill($record, 'defaultdata', '0');
                break;

            case 'checkbox':
                self::fill($record, 'defaultdata', '0');
                break;
        }

        return $record;
    }

    /**
     * Set a property only when it is absent, null, or an empty or whitespace string.
     *
     * @param \stdClass $record
     * @param string $property
     * @param mixed $value
     */
    protected static function fill(\stdClass $record, string $property, $value) {
        if (!property_exists($record, $property) || $record->$property === null) {
            $record->$property = $value;
            return;
        }
        if (is_string($record->$property) && trim($record->$property) === '') {
            $record->$property = $value;
        }
    }
}
