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

namespace block_meetinghouse_coordinator\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\writer;

/**
 * Privacy provider for block_meetinghouse_coordinator.
 *
 * The block has no tables. Its one stored fact is a user preference: the
 * coordinator a site administrator last chose in the block's preview picker.
 *
 * @package    block_meetinghouse_coordinator
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var string The preference that holds the previewed user's id. */
    private const PREFERENCE = 'block_meetinghouse_coordinator_adminpreview';

    /**
     * Describe the stored preference.
     *
     * @param collection $collection the collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_user_preference(self::PREFERENCE, 'privacy:metadata:preference:adminpreview');
        return $collection;
    }

    /**
     * Export the preview preference of one user.
     *
     * @param int $userid the user whose preference is exported
     */
    public static function export_user_preferences(int $userid) {
        $value = get_user_preferences(self::PREFERENCE, null, $userid);
        if ($value === null) {
            return;
        }
        writer::export_user_preference(
            'block_meetinghouse_coordinator',
            self::PREFERENCE,
            $value,
            get_string('privacy:export:adminpreview', 'block_meetinghouse_coordinator', (int) $value)
        );
    }
}
