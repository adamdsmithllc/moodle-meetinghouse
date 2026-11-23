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
 * School partition for the site-wide attendance pages.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhattendance;

/**
 * The one school check every site-wide attendance page uses.
 *
 * Schools belong to local_meetinghouse_transcript and are read through the hub's scope where the hub
 * is installed. This module depends on neither (the transcript plugin depends on this one), so the
 * check reads whichever is there. It never fails open: where schools can exist but no scope class can
 * be read, a viewer who is not a site admin sees nothing. Only on a site with no transcript plugin,
 * where no school can exist, is everyone unscoped.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class school_guard {
    /** @var string The hub's per-user scope. */
    private const HUB = '\\local_meetinghouse_hub\\school_scope';

    /** @var string The transcript plugin's scope for the current user. */
    private const TRANSCRIPT = '\\local_meetinghouse_transcript\\school_scope';

    /** @var string Its presence means schools can exist on this site. */
    private const SCHOOLS = '\\local_meetinghouse_transcript\\tenant_context';

    /**
     * The hub's scope for the current user, or null when the hub is not installed.
     *
     * @return object|null
     */
    private static function hub(): ?object {
        global $USER;
        static $scope = null;
        static $userid = 0;
        if (!class_exists(self::HUB)) {
            return null;
        }
        if ($scope === null || $userid !== (int) $USER->id) {
            $scope = (self::HUB)::for_user();
            $userid = (int) $USER->id;
        }
        return $scope;
    }

    /**
     * Whether the current user sees every school: a site admin, or anyone on a site that cannot hold schools.
     *
     * @return bool
     */
    public static function sees_all(): bool {
        if (is_siteadmin()) {
            return true;
        }
        if ($hub = self::hub()) {
            return $hub->sees_all();
        }
        if (class_exists(self::TRANSCRIPT)) {
            return !(self::TRANSCRIPT)::is_scoped();
        }
        return !class_exists(self::SCHOOLS);
    }

    /**
     * Whether the current user is partitioned down to no cohort at all.
     *
     * @return bool
     */
    public static function sees_nothing(): bool {
        if (self::sees_all()) {
            return false;
        }
        if ($hub = self::hub()) {
            return $hub->sees_nothing();
        }
        if (class_exists(self::TRANSCRIPT)) {
            return (self::TRANSCRIPT)::is_empty();
        }
        return true;
    }

    /**
     * May the current user see this cohort? A cohort of another school behaves like one that does not exist.
     *
     * @param int $cohortid
     * @return bool
     */
    public static function can_see_cohort(int $cohortid): bool {
        if ($cohortid <= 0) {
            return false;
        }
        if (self::sees_all()) {
            return true;
        }
        if ($hub = self::hub()) {
            return $hub->can_see_cohort($cohortid);
        }
        if (class_exists(self::TRANSCRIPT)) {
            return (self::TRANSCRIPT)::can_see_cohort($cohortid);
        }
        return false;
    }

    /**
     * Cohorts the current user may pick from, by name.
     *
     * @return array id => record with id and name
     */
    public static function cohorts(): array {
        global $DB;
        if (self::sees_all()) {
            return $DB->get_records('cohort', null, 'name ASC', 'id, name');
        }
        if ($hub = self::hub()) {
            return $hub->cohorts();
        }
        if (class_exists(self::TRANSCRIPT)) {
            return (self::TRANSCRIPT)::cohorts('id, name');
        }
        return [];
    }

    /**
     * The notice for a viewer who sees nothing.
     *
     * @return string
     */
    public static function empty_message(): string {
        if ($hub = self::hub()) {
            return $hub->empty_message();
        }
        if (class_exists(self::TRANSCRIPT)) {
            return (self::TRANSCRIPT)::empty_notice();
        }
        return get_string('school_none', 'mhattendance');
    }
}
