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
 * Library functions for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Returns the information on whether the module supports a feature.
 *
 * @param string $feature FEATURE_xx constant for requested feature.
 * @return mixed True if supported, null if unknown.
 */
function mhcat_supports(string $feature): bool|string|null {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        // Separate groups is what keeps a center's coordinator to their own candidates on every staff page.
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_COMPLETION_TRACKS_VIEWS:
            return true;
        // No custom completion rule exists: completion is by view or by grade.
        case FEATURE_COMPLETION_HAS_RULES:
            return false;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Return course module info for display in course listings.
 *
 * Required by core blocks like 'Recently accessed items'.
 *
 * @param stdClass $coursemodule
 * @return cached_cm_info
 */
function mhcat_get_coursemodule_info(stdClass $coursemodule): cached_cm_info {
    global $DB;

    $info = new cached_cm_info();

    $instance = $DB->get_record(
        'mhcat',
        ['id' => $coursemodule->instance],
        'id, name, intro, introformat'
    );

    if ($instance) {
        if ($coursemodule->showdescription) {
            $info->content = format_module_intro('mhcat', $instance, $coursemodule->id, false);
        }
        $info->name = $instance->name;
    }

    return $info;
}

/**
 * Normalize the strand settings before they are stored: quotas in canonical
 * form, and maxitems as their sum so every reader of maxitems sees the real
 * length of a balanced sitting.
 *
 * @param stdClass $data Form data, changed in place.
 */
function mhcat_normalize_settings(stdClass $data): void {
    if (property_exists($data, 'strandquotas')) {
        $quotas = \mod_mhcat\item_bank::quotas_or_empty((string) $data->strandquotas);
        $data->strandquotas = $quotas ? \mod_mhcat\item_bank::normalize_quotas($quotas) : '';
        if ($quotas) {
            $data->maxitems = array_sum($quotas);
        }
    }
    if (isset($data->reportceiling)) {
        $data->reportceiling = (string) \local_meetinghouse_core\cefr_mapper::normalize_ceiling($data->reportceiling);
    }
    if (isset($data->attemptlabel) && !in_array($data->attemptlabel, ['entry', 'exit'], true)) {
        $data->attemptlabel = '';
    }
}

/**
 * Add a new mhcat instance.
 *
 * @param stdClass $data Form data.
 * @param mod_mhcat_mod_form|null $mform The form.
 * @return int New instance ID.
 */
function mhcat_add_instance(stdClass $data, ?mod_mhcat_mod_form $mform = null): int {
    global $DB;

    $data->timecreated  = time();
    $data->timemodified = time();
    mhcat_normalize_settings($data);

    $data->id = $DB->insert_record('mhcat', $data);

    mhcat_grade_item_update($data);

    // Items import on save so teachers never need a manual step.
    \mod_mhcat\item_bank::sync($DB->get_record('mhcat', ['id' => $data->id]), false);

    return $data->id;
}

/**
 * Update an existing mhcat instance.
 *
 * @param stdClass $data Form data.
 * @param mod_mhcat_mod_form|null $mform The form.
 * @return bool Success.
 */
function mhcat_update_instance(stdClass $data, ?mod_mhcat_mod_form $mform = null): bool {
    global $DB;

    $data->timemodified = time();
    $data->id           = $data->instance;
    mhcat_normalize_settings($data);

    $result = $DB->update_record('mhcat', $data);

    mhcat_grade_item_update($data);

    // Re-sync on every save: picks up category changes and new questions, and
    // refreshes metadata without touching a, b or c of existing rows.
    \mod_mhcat\item_bank::sync($DB->get_record('mhcat', ['id' => $data->id]), false);

    return $result;
}

/**
 * Delete a mhcat instance.
 *
 * @param int $id Instance ID.
 * @return bool Success.
 */
function mhcat_delete_instance(int $id): bool {
    global $DB;

    if (!$mhcat = $DB->get_record('mhcat', ['id' => $id])) {
        return false;
    }

    // Finished sittings outlive the activity: every transcript, certificate and report reads a student's
    // placement from them. Core gives an activity no way to refuse deletion, so the rows stay, on an
    // instance row with course 0 that no course or page reaches. Everything else goes.
    $keep = $DB->record_exists('mhcat_attempts', ['catquizid' => $id, 'status' => 'completed']);

    $attempts = $DB->get_records('mhcat_attempts', ['catquizid' => $id], '', 'id, status');
    foreach ($attempts as $attempt) {
        $DB->delete_records('mhcat_responses', ['attemptid' => $attempt->id]);
        if (!$keep || $attempt->status !== 'completed') {
            $DB->delete_records('mhcat_attempt_strands', ['attemptid' => $attempt->id]);
            $DB->delete_records('mhcat_attempts', ['id' => $attempt->id]);
        }
    }
    $DB->delete_records('mhcat_grants', ['catquizid' => $id]);
    $DB->delete_records('mhcat_items', ['catquizid' => $id]);
    if ($keep) {
        $DB->set_field('mhcat', 'course', 0, ['id' => $id]);
    } else {
        $DB->delete_records('mhcat', ['id' => $id]);
    }

    mhcat_grade_item_delete($mhcat);

    return true;
}

/**
 * Import new questions and refresh item metadata for an activity.
 *
 * Kept for older callers; the work is \mod_mhcat\item_bank::sync().
 *
 * @param stdClass $mhcat The mhcat instance record (must have ->id set).
 * @return int Number of new items imported.
 */
function mhcat_auto_import_items(stdClass $mhcat): int {
    global $DB;
    // Upgrade steps older than 2026100500 call this before the new columns exist.
    if (!$DB->get_manager()->field_exists('mhcat_items', 'strand')) {
        return 0;
    }
    $full = $DB->get_record('mhcat', ['id' => $mhcat->id]) ?: $mhcat;
    return (int) \mod_mhcat\item_bank::sync($full, false)->added;
}

/**
 * Create or update the grade item for this mhcat.
 *
 * @param stdClass $mhcat The mhcat instance.
 * @param mixed $grades Optional grades array.
 * @return int GRADE_UPDATE_OK etc.
 */
function mhcat_grade_item_update(stdClass $mhcat, mixed $grades = null): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $item = [
        'itemname' => clean_param($mhcat->name, PARAM_NOTAGS),
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax'  => 90, // GSE max score.
        'grademin'  => 10, // GSE min score.
    ];
    // Students never see their GSE in Grades; hidden only on creation so
    // staff can still change it per course.
    $exists = grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'mhcat',
        'iteminstance' => $mhcat->id, 'itemnumber' => 0, 'courseid' => $mhcat->course]);
    if (!$exists) {
        $item['hidden'] = 1;
    }

    if ($grades === 'reset') {
        $item['reset'] = true;
        $grades = null;
    }

    return grade_update(
        'mod/mhcat',
        $mhcat->course,
        'mod',
        'mhcat',
        $mhcat->id,
        0,
        $grades,
        $item
    );
}

/**
 * Delete the grade item for a mhcat.
 *
 * @param stdClass $mhcat The mhcat instance.
 * @return int GRADE_UPDATE_OK etc.
 */
function mhcat_grade_item_delete(stdClass $mhcat): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    return grade_update(
        'mod/mhcat',
        $mhcat->course,
        'mod',
        'mhcat',
        $mhcat->id,
        0,
        null,
        ['deleted' => 1]
    );
}

/**
 * Update grades in the gradebook.
 *
 * @param stdClass $mhcat The mhcat instance.
 * @param int $userid Specific user ID (0 for all users).
 * @param bool $nullifnone If true, set null grades for users with no attempt.
 */
function mhcat_update_grades(stdClass $mhcat, int $userid = 0, bool $nullifnone = true): void {
    global $DB;

    if ($userid) {
        $userids = [$userid];
    } else {
        $userids = $DB->get_fieldset_select('mhcat_attempts', 'DISTINCT userid', 'catquizid = ?', [$mhcat->id]);
    }
    $grades = [];
    foreach ($userids as $uid) {
        // The latest completed attempt counts; abandoned and set-aside ones never do.
        $rows = $DB->get_records(
            'mhcat_attempts',
            ['catquizid' => $mhcat->id, 'userid' => $uid, 'status' => 'completed'],
            'timefinished DESC, timemodified DESC, id DESC',
            '*',
            0,
            1
        );
        $attempt = reset($rows);
        $grade = new stdClass();
        $grade->userid = (int) $uid;
        if ($attempt && $attempt->gselevel !== null) {
            $grade->rawgrade      = (float) $attempt->gselevel;
            $grade->dategraded    = (int) ($attempt->timefinished ?: $attempt->timemodified);
            $grade->datesubmitted = (int) $attempt->timecreated;
        } else if ($nullifnone) {
            $grade->rawgrade = null;
        } else {
            continue;
        }
        $grades[(int) $uid] = $grade;
    }
    if ($grades) {
        mhcat_grade_item_update($mhcat, $grades);
    }
}

/**
 * Return a list of page types used by the module.
 *
 * @param string $pagetype Current page type.
 * @param context|null $parentcontext Parent context.
 * @param context|null $currentcontext Current context.
 * @return array Page types.
 */
function mhcat_page_type_list(
    string $pagetype,
    ?context $parentcontext,
    ?context $currentcontext
): array {
    return [
        'mod-mhcat-*'       => get_string('page-mod-mhcat-x', 'mhcat'),
        'mod-mhcat-view'    => get_string('page-mod-mhcat-view', 'mhcat'),
        'mod-mhcat-attempt' => get_string('page-mod-mhcat-attempt', 'mhcat'),
    ];
}
