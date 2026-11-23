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
 * Institution record manager.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * Manages the institution record (singleton per install).
 */
class institution {
    /** @var string Short name the placement course has when the wizard was given none. */
    public const DEFAULT_PLACEMENT_SHORTNAME = 'GEN-ENG-PT';

    /** @var \stdClass|null Cached institution record */
    private static $cache = null;

    /**
     * Get the current institution record, or null if none exists yet
     * (setup wizard hasn't run).
     *
     * @return \stdClass|null
     */
    public static function get(): ?\stdClass {
        global $DB;

        if (self::$cache !== null) {
            return self::$cache;
        }

        $record = $DB->get_record('local_meetinghouse_core_institution', [], '*', IGNORE_MULTIPLE);
        if (!$record) {
            return null;
        }

        self::$cache = $record;
        return $record;
    }

    /**
     * Reset the cache. Call after any write.
     */
    public static function reset_cache(): void {
        self::$cache = null;
    }

    /**
     * Create the institution record. Only called by the setup wizard on first run.
     *
     * @param array $data Fields matching local_meetinghouse_core_institution schema
     * @return int New institution id
     * @throws \moodle_exception If an institution already exists
     */
    public static function create(array $data): int {
        global $DB;

        if (self::exists()) {
            throw new \moodle_exception('institutionexists', 'local_meetinghouse_core');
        }

        $now = time();
        $record = (object) $data;
        $record->timecreated = $now;
        $record->timemodified = $now;

        if (!isset($record->setup_completed)) {
            $record->setup_completed = 0;
        }
        if (!isset($record->show_native_name_field)) {
            $record->show_native_name_field = 1;
        }
        if (!isset($record->placement_course_shortname)) {
            $record->placement_course_shortname = self::DEFAULT_PLACEMENT_SHORTNAME;
        }

        $id = $DB->insert_record('local_meetinghouse_core_institution', $record);
        self::reset_cache();
        return $id;
    }

    /**
     * Update the institution record.
     *
     * @param array $data Fields to update (id must be present)
     */
    public static function update(array $data): void {
        global $DB;

        if (empty($data['id'])) {
            $current = self::get();
            if (!$current) {
                throw new \moodle_exception('institutionnotfound', 'local_meetinghouse_core');
            }
            $data['id'] = $current->id;
        }

        $data['timemodified'] = time();
        $DB->update_record('local_meetinghouse_core_institution', (object) $data);
        self::reset_cache();
    }

    /**
     * Whether the institution record exists (i.e., setup wizard has at least
     * been started).
     *
     * @return bool
     */
    public static function exists(): bool {
        return self::get() !== null;
    }

    /**
     * Short name of the placement test course, as the setup wizard recorded it.
     *
     * A site that has not run the wizard, or left the field empty, gets
     * DEFAULT_PLACEMENT_SHORTNAME.
     *
     * @return string
     */
    public static function placement_course_shortname(): string {
        $inst = self::get();
        $name = $inst ? trim((string) ($inst->placement_course_shortname ?? '')) : '';
        return $name !== '' ? $name : self::DEFAULT_PLACEMENT_SHORTNAME;
    }

    /**
     * Id of the placement test course, or 0 when no course carries that short name.
     *
     * @return int
     */
    public static function placement_course_id(): int {
        global $DB;
        return (int) ($DB->get_field('course', 'id', ['shortname' => self::placement_course_shortname()]) ?: 0);
    }

    /**
     * The name to put on generated documents: the institution's own name,
     * or the site's full name on an install where the setup wizard has not
     * created the institution yet. Plain text, for PDF metadata and headings.
     *
     * @return string
     */
    public static function display_name(): string {
        $inst = self::get();
        if ($inst && trim((string) $inst->name) !== '') {
            return trim((string) $inst->name);
        }
        return format_string(
            get_site()->fullname,
            true,
            ['context' => \context_system::instance(), 'escape' => false]
        );
    }

    /**
     * Whether the setup wizard has been completed.
     *
     * @return bool
     */
    public static function setup_completed(): bool {
        $inst = self::get();
        return $inst !== null && (int) $inst->setup_completed === 1;
    }

    /**
     * Mark the setup wizard as completed.
     */
    public static function mark_setup_completed(): void {
        $inst = self::get();
        if (!$inst) {
            throw new \moodle_exception('institutionnotfound', 'local_meetinghouse_core');
        }
        self::update(['id' => $inst->id, 'setup_completed' => 1]);
    }

    /**
     * Decode the settings_json field into an array, or empty array if null.
     *
     * @return array
     */
    public static function get_settings(): array {
        $inst = self::get();
        if (!$inst || empty($inst->settings_json)) {
            return [];
        }
        $decoded = json_decode($inst->settings_json, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Set the settings_json field from an associative array.
     *
     * @param array $settings
     */
    public static function set_settings(array $settings): void {
        $inst = self::get();
        if (!$inst) {
            throw new \moodle_exception('institutionnotfound', 'local_meetinghouse_core');
        }
        self::update([
            'id' => $inst->id,
            'settings_json' => json_encode($settings),
        ]);
    }

    /**
     * Get a single setting value with default fallback.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get_setting(string $key, $default = null) {
        $settings = self::get_settings();
        return $settings[$key] ?? $default;
    }

    /**
     * Set a single setting value, preserving other settings.
     *
     * @param string $key
     * @param mixed $value
     */
    public static function set_setting(string $key, $value): void {
        $settings = self::get_settings();
        $settings[$key] = $value;
        self::set_settings($settings);
    }
}
