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

namespace block_meetinghouse_admin\local;

/**
 * Who may use each delegable feature of the admin block.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class access {
    /** Appraisal periods, scores and teacher profiles of the viewer's school's teachers. */
    const MANAGEAPPRAISALS = 'manageappraisals';

    /** Classroom observations of the viewer's school's teachers. */
    const OBSERVE = 'observe';

    /** Intake upload, its template and placement. */
    const INTAKE = 'intake';

    /** Exam forensics, sessions and previews, incidents, login audit, integrity report and the lab diagnostic. */
    const VIEWFORENSICS = 'viewforensics';

    /**
     * The test each feature's pages used before the capabilities existed.
     * It still admits, so an upgrade takes no page away from anyone.
     */
    private const LEGACY = [
        self::MANAGEAPPRAISALS => 'siteadmin',
        self::OBSERVE => 'siteadmin',
        self::INTAKE => 'moodle/site:config',
        self::VIEWFORENSICS => 'moodle/site:config',
    ];

    /**
     * Features whose pages hold a school member to their own school, so their
     * capabilities may be delegated. Only a site admin sees every school; any
     * other holder, including one let in by moodle/site:config, reads and
     * changes only their school's students, staff and cohorts (see
     * \block_meetinghouse_admin\local\school), and a holder in no school gets
     * the notice that a site admin can add them to one. A feature left out
     * of this list would admit nobody beyond the earlier test.
     */
    private const SCHOOL_SCOPED = [
        self::MANAGEAPPRAISALS,
        self::OBSERVE,
        self::INTAKE,
        self::VIEWFORENSICS,
    ];

    /**
     * Whether the current user may use a feature.
     *
     * @param string $feature one of the class constants
     * @return bool
     */
    public static function can(string $feature): bool {
        if (!isset(self::LEGACY[$feature])) {
            throw new \coding_exception('Unknown block_meetinghouse_admin feature: ' . $feature);
        }
        $context = \context_system::instance();
        $legacy = self::LEGACY[$feature];
        if ($legacy === 'siteadmin' ? is_siteadmin() : has_capability($legacy, $context)) {
            return true;
        }
        return in_array($feature, self::SCHOOL_SCOPED, true)
            && has_capability('block/meetinghouse_admin:' . $feature, $context);
    }

    /**
     * Stops the page unless the current user may use the feature. The refusal
     * names the plugin capability, which is the one a school would grant.
     *
     * @param string $feature one of the class constants
     */
    public static function require_can(string $feature): void {
        if (!self::can($feature)) {
            require_capability('block/meetinghouse_admin:' . $feature, \context_system::instance());
        }
    }
}
