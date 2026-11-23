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
 * Institution type registry.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core;

/**
 * Registry of institution types with their default division-type vocabularies
 * and default learner types.
 *
 * This is static data. Per-institution overrides are stored in the DB tables
 * local_meetinghouse_core_division_types and local_meetinghouse_core_learner_types.
 */
class institution_type {
    /** @var string University or college institution type */
    const TYPE_UNIVERSITY = 'university';

    /** @var string Training center institution type */
    const TYPE_TRAININGCENTER = 'trainingcenter';

    /** @var string Company or business institution type */
    const TYPE_COMPANY = 'company';

    /** @var string Government or military institution type */
    const TYPE_GOVERNMENT = 'government';

    /** @var string Mixed institution type - all vocabularies available */
    const TYPE_MIXED = 'mixed';

    /**
     * Get the list of all institution type keys.
     *
     * @return string[]
     */
    public static function all_keys(): array {
        return [
            self::TYPE_UNIVERSITY,
            self::TYPE_TRAININGCENTER,
            self::TYPE_COMPANY,
            self::TYPE_GOVERNMENT,
            self::TYPE_MIXED,
        ];
    }

    /**
     * Get the display label for an institution type.
     *
     * @param string $key
     * @return string Localized label
     */
    public static function get_label(string $key): string {
        return get_string('institutiontype_' . $key, 'local_meetinghouse_core');
    }

    /**
     * Get the default division-type vocabulary for an institution type.
     *
     * Returned as a list of associative arrays with keys: typekey, label,
     * label_plural, sortorder.
     *
     * @param string $institutiontypekey One of the TYPE_* constants
     * @return array[]
     */
    public static function default_division_vocabulary(string $institutiontypekey): array {
        // Type keys per institution type, in display order. The labels come
        // from the language pack at seeding time, in the site's language.
        $keys = [
            self::TYPE_UNIVERSITY => ['college', 'school', 'department', 'center', 'institute', 'campus'],
            self::TYPE_TRAININGCENTER => ['branch', 'location', 'program_area', 'client_account'],
            self::TYPE_COMPANY => ['business_unit', 'region', 'office', 'team', 'client_engagement'],
            self::TYPE_GOVERNMENT => ['agency', 'bureau', 'division_gov', 'office', 'program'],
        ];

        switch ($institutiontypekey) {
            case self::TYPE_UNIVERSITY:
            case self::TYPE_TRAININGCENTER:
            case self::TYPE_COMPANY:
            case self::TYPE_GOVERNMENT:
                $vocabulary = [];
                foreach ($keys[$institutiontypekey] as $i => $typekey) {
                    $vocabulary[] = [
                        'typekey' => $typekey,
                        'label' => get_string('divisiontype_' . $typekey, 'local_meetinghouse_core'),
                        'label_plural' => get_string('divisiontype_' . $typekey . '_plural', 'local_meetinghouse_core'),
                        'sortorder' => ($i + 1) * 10,
                    ];
                }
                return $vocabulary;

            case self::TYPE_MIXED:
                // Union of all vocabularies, deduplicated.
                $all = [];
                $seen = [];
                foreach (
                    [self::TYPE_UNIVERSITY, self::TYPE_TRAININGCENTER,
                          self::TYPE_COMPANY, self::TYPE_GOVERNMENT] as $it
                ) {
                    foreach (self::default_division_vocabulary($it) as $entry) {
                        if (isset($seen[$entry['typekey']])) {
                            continue;
                        }
                        $seen[$entry['typekey']] = true;
                        $all[] = $entry;
                    }
                }
                // Renumber sortorder for readable ordering.
                $i = 10;
                foreach ($all as &$entry) {
                    $entry['sortorder'] = $i;
                    $i += 10;
                }
                return $all;

            default:
                return [];
        }
    }

    /**
     * Suggested default learner type for a given institution type.
     *
     * @param string $institutiontypekey
     * @return string Learner type key
     */
    public static function default_learner_type(string $institutiontypekey): string {
        return match ($institutiontypekey) {
            self::TYPE_UNIVERSITY => 'academic',
            self::TYPE_TRAININGCENTER => 'general',
            self::TYPE_COMPANY => 'corporate',
            self::TYPE_GOVERNMENT => 'government',
            default => 'general',
        };
    }

    /**
     * Validate that a given key is a known institution type.
     *
     * @param string $key
     * @return bool
     */
    public static function is_valid(string $key): bool {
        return in_array($key, self::all_keys(), true);
    }
}
