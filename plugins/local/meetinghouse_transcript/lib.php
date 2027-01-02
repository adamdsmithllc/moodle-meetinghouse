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
 * Library functions and Moodle callbacks for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Extend the main navigation with transcript link.
 *
 * This runs on EVERY page load including AJAX, so it must be
 * extremely defensive and never throw or output anything unexpected.
 *
 * @param global_navigation $nav Main navigation
 * @return void
 */
function local_meetinghouse_transcript_extend_navigation(\global_navigation $nav): void {
    global $DB;

    try {
        if (!isloggedin() || isguestuser()) {
            return;
        }

        // Quick bail-out during AJAX if possible.
        if (defined('AJAX_SCRIPT') && AJAX_SCRIPT) {
            return;
        }

        $context = context_system::instance();

        // Students report their own English exams (ruling X1). With
        // self-report off the page has nothing for them to do, so no link.
        if (
            has_capability('local/meetinghouse_transcript:reportownextexam', $context, null, false)
                && \local_meetinghouse_transcript\extexam\register::selfreport_on()
        ) {
            $nav->add(
                get_string('extexam_my', 'local_meetinghouse_transcript'),
                new moodle_url('/local/meetinghouse_transcript/my_extexams.php'),
                navigation_node::TYPE_CUSTOM,
                null,
                'local_meetinghouse_transcript_extexams',
                new pix_icon('i/grades', '')
            );
        }

        if (
            !has_capability('local/meetinghouse_transcript:generate', $context, null, false) &&
            !has_capability('local/meetinghouse_transcript:viewown', $context, null, false)
        ) {
            return;
        }

        $nav->add(
            get_string('pluginname', 'local_meetinghouse_transcript'),
            new moodle_url('/local/meetinghouse_transcript/index.php'),
            navigation_node::TYPE_CUSTOM,
            null,
            'local_meetinghouse_transcript',
            new pix_icon('i/report', '')
        );
    } catch (\Throwable $e) {
        // Never break the page. Catch everything including Error, not just Exception.
        debugging('local_meetinghouse_transcript nav: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * Core calls this at the end of every require_login: the one place a stock Moodle page can be held to a school.
 *
 * @param int|stdClass|null $courseorid Course or course id
 * @param bool|null $autologinguest Whether to log in as guest automatically
 * @param stdClass|cm_info|null $cm Course module
 * @param bool|null $setwantsurltome Whether to set the wantsurl
 * @param bool|null $preventredirect Whether to prevent a redirect
 * @return void
 */
function local_meetinghouse_transcript_after_require_login(
    $courseorid = null,
    $autologinguest = null,
    $cm = null,
    $setwantsurltome = null,
    $preventredirect = null
): void {
    \local_meetinghouse_transcript\course_scope::enforce($courseorid);
}

/**
 * Add transcript link to settings navigation.
 *
 * @param settings_navigation $settingsnav Settings navigation
 * @param context $context Page context
 * @return void
 */
function local_meetinghouse_transcript_extend_settings_navigation(settings_navigation $settingsnav, context $context): void {
    try {
        if (defined('AJAX_SCRIPT') && AJAX_SCRIPT) {
            return;
        }

        if ($context->contextlevel !== CONTEXT_SYSTEM) {
            return;
        }
        if (!has_capability('local/meetinghouse_transcript:manage', $context, null, false)) {
            return;
        }

        $reportsnode = $settingsnav->find('reports', navigation_node::TYPE_SETTING);
        if ($reportsnode) {
            $reportsnode->add(
                get_string('pluginname', 'local_meetinghouse_transcript'),
                new moodle_url('/local/meetinghouse_transcript/index.php'),
                navigation_node::TYPE_SETTING,
                null,
                'mh_transcript_nav',
                new pix_icon('i/report', '')
            );
        }
    } catch (\Throwable $e) {
        debugging('local_meetinghouse_transcript settings nav: ' . $e->getMessage(), DEBUG_DEVELOPER);
    }
}

/**
 * Serve plugin files.
 *
 * Every file here except the logo belongs to one student, so every area
 * except the logo is partitioned by school (ruling X12): a person who is
 * not a site admin gets a file only for a student they can see under
 * school_scope, and a file of another school fails exactly like a
 * missing one.
 *
 * @param stdClass $course Course record
 * @param stdClass|null $cm Course module
 * @param context $context File context
 * @param string $filearea File area
 * @param array $args Remaining path arguments
 * @param bool $forcedownload Whether to force a download
 * @param array $options Send options
 * @return bool False when the file is not served
 */
function local_meetinghouse_transcript_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, $options) {
    global $DB, $USER;

    if ($context->contextlevel != CONTEXT_SYSTEM) {
        return false;
    }
    $areas = ['logo', 'certlogo', 'generated', 'certificates', 'absence_documentation', 'extexam_report', 'integrity_evidence'];
    if (!in_array($filearea, $areas, true)) {
        return false;
    }

    $itemid = (int)($args[0] ?? 0);
    $scope = '\local_meetinghouse_transcript\school_scope';

    // Generated transcripts and certificates are filed under the student's
    // user id (v1.20.0 hardening, now also by school). The logo is public by design.
    if ($filearea === 'generated' || $filearea === 'certificates') {
        require_login();
        // A student fetches their own documents under view-own; anyone else needs
        // view-all and the student's school.
        $own = $itemid === (int) $USER->id
            && has_capability('local/meetinghouse_transcript:viewown', $context);
        $staffreader = !$own;
        if (
            !$own && (!has_capability('local/meetinghouse_transcript:viewall', $context)
                || !$scope::can_see_user($itemid))
        ) {
            return false;
        }
    }

    // Absence documents: the student who filed it, or absence staff of
    // the student's school.
    if ($filearea === 'absence_documentation') {
        require_login();
        $absence = $DB->get_record('local_meetinghouse_transcript_absences', ['id' => $itemid], 'id, userid');
        if (!$absence) {
            return false;
        }
        if (
            (int)$absence->userid !== (int)$USER->id
                && (!has_capability('local/meetinghouse_transcript:manageabsences', $context)
                    || !$scope::can_see_user((int)$absence->userid))
        ) {
            return false;
        }
    }

    // Score reports carry passport numbers, dates of birth and photos, so
    // view-only staff never open them and nothing is cached (design 3.7).
    if ($filearea === 'extexam_report') {
        require_login();
        $row = $DB->get_record('local_meetinghouse_transcript_extexam', ['id' => $itemid]);
        if (!$row || !\local_meetinghouse_transcript\extexam\register::can_open_files($row)) {
            return false;
        }
    }

    // Statements and screenshots name other people too: the student sees the finding, never these files.
    if ($filearea === 'integrity_evidence') {
        require_login();
        if (!\local_meetinghouse_transcript\exam_integrity::can_open_evidence($itemid)) {
            return false;
        }
    }

    array_shift($args);
    $filename = array_pop($args);
    $filepath = $args ? '/' . implode('/', $args) . '/' : '/';

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'local_meetinghouse_transcript', $filearea, $itemid, $filepath, $filename);

    if (!$file) {
        return false;
    }

    // A student who was at two schools has documents of both, and each school's staff open their own.
    if (!empty($staffreader) && !\local_meetinghouse_transcript\issued_documents::can_reach_file($file)) {
        return false;
    }

    if ($filearea === 'extexam_report' || $filearea === 'integrity_evidence') {
        send_stored_file($file, 0, 0, true);
    }
    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * "My English exams" on the user's own profile. Boost does not render the
 * root navigation node above, and the profile is a page every student has.
 *
 * @param \core_user\output\myprofile\tree $tree
 * @param stdClass $user Profile owner
 * @param bool $iscurrentuser
 * @param stdClass|null $course
 */
function local_meetinghouse_transcript_myprofile_navigation(
    \core_user\output\myprofile\tree $tree,
    $user,
    $iscurrentuser,
    $course
) {
    if (
        !$iscurrentuser || isguestuser()
            || !has_capability('local/meetinghouse_transcript:reportownextexam', context_system::instance(), null, false)
            || !\local_meetinghouse_transcript\extexam\register::selfreport_on()
    ) {
        return;
    }
    $tree->add_node(new \core_user\output\myprofile\node(
        'miscellaneous',
        'local_meetinghouse_transcript_extexams',
        get_string('extexam_my', 'local_meetinghouse_transcript'),
        null,
        new moodle_url('/local/meetinghouse_transcript/my_extexams.php')
    ));
}
