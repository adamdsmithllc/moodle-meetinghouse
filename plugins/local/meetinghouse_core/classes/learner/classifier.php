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
 * Sub-classification engine for learner types.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\learner;

/**
 * Applies sub-classification rules defined on a learner type to derive
 * categorical attributes from raw profile field values.
 *
 * Categories such as officer or enlisted come from the learner type's rules
 * rather than from rank names hardcoded in the plugin.
 */
class classifier {
    /**
     * Apply sub-classification rules to a set of profile field values.
     *
     * @param array|null $rules Rules in the format stored in
     *                          sub_classification_rules_json, or null
     * @param array $profilevalues Associative array of profile field shortname => value
     * @return array Updates to apply: [derived_field_shortname => category_name, ...]
     */
    public static function classify(?array $rules, array $profilevalues): array {
        if (empty($rules)) {
            return [];
        }

        // Support a single rule (associative) or multiple rules (indexed list).
        $rulelist = isset($rules['derived_field']) ? [$rules] : $rules;

        $updates = [];
        foreach ($rulelist as $rule) {
            if (!isset($rule['derived_field'], $rule['source_field'], $rule['method'])) {
                continue;
            }
            $sourcevalue = $profilevalues[$rule['source_field']] ?? null;
            $category = self::apply_rule($rule, $sourcevalue);
            $updates[$rule['derived_field']] = $category;
        }

        return $updates;
    }

    /**
     * Apply a single rule to a source value.
     *
     * @param array $rule
     * @param mixed $sourcevalue
     * @return string|null Matched category name or default
     */
    private static function apply_rule(array $rule, $sourcevalue): ?string {
        if ($sourcevalue === null || $sourcevalue === '') {
            return $rule['default'] ?? null;
        }

        $method = $rule['method'];
        $categories = $rule['categories'] ?? [];

        switch ($method) {
            case 'regex_match':
                return self::match_regex(
                    $categories,
                    (string) $sourcevalue,
                    !empty($rule['case_insensitive']),
                    $rule['default'] ?? null
                );

            case 'exact_match':
                return self::match_exact(
                    $categories,
                    (string) $sourcevalue,
                    !empty($rule['case_insensitive']),
                    $rule['default'] ?? null
                );

            case 'prefix_match':
                return self::match_prefix(
                    $categories,
                    (string) $sourcevalue,
                    !empty($rule['case_insensitive']),
                    $rule['default'] ?? null
                );

            default:
                return $rule['default'] ?? null;
        }
    }

    /**
     * Match value against regex patterns per category.
     *
     * @param array $categories [categoryname => [pattern, pattern, ...]]
     * @param string $value
     * @param bool $caseinsensitive
     * @param string|null $default
     * @return string|null
     */
    private static function match_regex(
        array $categories,
        string $value,
        bool $caseinsensitive,
        ?string $default
    ): ?string {
        $modifier = $caseinsensitive ? 'i' : '';
        foreach ($categories as $catname => $patterns) {
            foreach ((array) $patterns as $pattern) {
                // Wrap pattern in delimiters if not already delimited.
                $delimited = self::ensure_delimiters($pattern) . $modifier;
                if (@preg_match($delimited, $value) === 1) {
                    return $catname;
                }
            }
        }
        return $default;
    }

    /**
     * Match value against exact strings per category.
     *
     * @param array $categories [categoryname => [string, string, ...]]
     * @param string $value
     * @param bool $caseinsensitive
     * @param string|null $default
     * @return string|null
     */
    private static function match_exact(
        array $categories,
        string $value,
        bool $caseinsensitive,
        ?string $default
    ): ?string {
        $compare = $caseinsensitive ? strtolower($value) : $value;
        foreach ($categories as $catname => $candidates) {
            foreach ((array) $candidates as $candidate) {
                $ccompare = $caseinsensitive ? strtolower($candidate) : $candidate;
                if ($compare === $ccompare) {
                    return $catname;
                }
            }
        }
        return $default;
    }

    /**
     * Match value against prefixes per category.
     *
     * @param array $categories [categoryname => [prefix, prefix, ...]]
     * @param string $value
     * @param bool $caseinsensitive
     * @param string|null $default
     * @return string|null
     */
    private static function match_prefix(
        array $categories,
        string $value,
        bool $caseinsensitive,
        ?string $default
    ): ?string {
        $compare = $caseinsensitive ? strtolower($value) : $value;
        foreach ($categories as $catname => $prefixes) {
            foreach ((array) $prefixes as $prefix) {
                $pcompare = $caseinsensitive ? strtolower($prefix) : $prefix;
                if ($pcompare !== '' && strpos($compare, $pcompare) === 0) {
                    return $catname;
                }
            }
        }
        return $default;
    }

    /**
     * Wrap a regex pattern in PCRE delimiters if it isn't already.
     *
     * @param string $pattern
     * @return string
     */
    private static function ensure_delimiters(string $pattern): string {
        if ($pattern === '') {
            return '//';
        }
        // If already delimited (common delimiters), return as-is.
        $first = $pattern[0];
        $last = substr($pattern, -1);
        if (in_array($first, ['/', '#', '~', '@'], true) && $first === $last) {
            return $pattern;
        }
        // Escape any existing forward slashes and wrap.
        return '/' . str_replace('/', '\\/', $pattern) . '/';
    }
}
