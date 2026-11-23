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
 * Library functions and Moodle callbacks for local_meetinghouse_hub.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Add navigation nodes.
 *
 * @param global_navigation $navigation
 * @return void
 */
function local_meetinghouse_hub_extend_navigation(global_navigation $navigation) {
    // Navigation nodes will be added contextually by the block.
}

/**
 * File serving for PD certificates.
 *
 * @param \stdClass $course
 * @param \stdClass|null $cm
 * @param \context $context
 * @param string $filearea
 * @param array $args
 * @param bool $forcedownload
 * @param array $options
 * @return bool|void False when the file is not served
 */
function local_meetinghouse_hub_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    if ($context->contextlevel != CONTEXT_SYSTEM) {
        return false;
    }

    if ($filearea !== 'pd_certificate') {
        return false;
    }

    require_login();

    $itemid = array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_meetinghouse_hub', $filearea, $itemid, $filepath, $filename);

    if (!$file) {
        return false;
    }

    // Check access - user can view own, or has viewall capability and the
    // teacher is on the staff of their school.
    global $DB, $USER;
    $pd = $DB->get_record('local_meetinghouse_hub_pd', ['id' => $itemid]);
    if (!$pd) {
        return false;
    }

    if (
        $pd->userid != $USER->id && (!has_capability('local/meetinghouse_hub:viewall', $context)
            || !\local_meetinghouse_hub\school_scope::for_user()->can_see_staff((int) $pd->userid))
    ) {
        return false;
    }

    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Download link for a stored PD certificate, or null when the file is gone.
 *
 * @param int $fileid files.id, as local_meetinghouse_hub_pd.certfileid holds it
 * @return moodle_url|null
 */
function local_meetinghouse_hub_certificate_url(int $fileid): ?moodle_url {
    $file = get_file_storage()->get_file_by_id($fileid);
    if (!$file || $file->is_directory()) {
        return null;
    }
    return moodle_url::make_pluginfile_url(
        $file->get_contextid(),
        $file->get_component(),
        $file->get_filearea(),
        $file->get_itemid(),
        $file->get_filepath(),
        $file->get_filename(),
        true
    );
}
