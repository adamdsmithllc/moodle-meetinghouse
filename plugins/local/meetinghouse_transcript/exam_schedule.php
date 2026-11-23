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
 * Exam schedule: every sitting the program schedule implies, on one table.
 *
 * Builders see and edit every row in place (date, time, room, grade entry,
 * grade check, invigilators, state). Everyone else sees confirmed rows
 * only, once the schedule is published: staff the sittings they work,
 * students the sittings of their own classes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\notify;
use local_meetinghouse_transcript\tenant_context;

require_login();
$syscontext = context_system::instance();

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$groupid  = optional_param('groupid', 0, PARAM_INT);
$window   = optional_param('window', 'upcoming', PARAM_ALPHA);
$action   = optional_param('action', '', PARAM_ALPHANUMEXT);
$preview  = optional_param('preview', 0, PARAM_INT);

if (!in_array($window, ['upcoming', 'past', 'all'], true)) {
    $window = 'upcoming';
}

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_schedule.php');
$viewparams = array_filter([
    'cohortid' => $cohortid,
    'groupid'  => $groupid,
    'window'   => $window !== 'upcoming' ? $window : null,
    'preview'  => $preview ? 1 : null,
]);
$PAGE->set_url($baseurl, $viewparams);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examschedule', $component));
$PAGE->set_heading(get_string('examschedule', $component));
$PAGE->set_pagelayout('admin');

if (!exam_schedule_engine::can_view()) {
    throw new moodle_exception('sched_notpublished', $component, new moodle_url('/my/'));
}

// Preview shows the builder the read-only, confirmed-only view without
// changing what they may do: every write still checks the capability.
$hasmanage = has_capability('local/meetinghouse_transcript:manageexamschedule', $syscontext);
$canedit = $hasmanage && !$preview;
$canviewall = $hasmanage
    || has_capability('local/meetinghouse_transcript:viewall', $syscontext)
    || has_capability('local/meetinghouse_transcript:viewexamgrades', $syscontext);

/**
 * Cohorts the viewer may pick: visible to them and carrying an exam scheme,
 * because a cohort without one can never be scheduled.
 *
 * @param bool $ownschool Only the viewer's school's cohorts; false for
 *                        staff and students, whose own sittings decide
 * @return array id => cohort
 */
function local_meetinghouse_transcript_exam_schedule_cohorts(bool $ownschool = true): array {
    global $DB;

    $withscheme = array_flip(array_map(
        'intval',
        $DB->get_fieldset_sql('SELECT DISTINCT cohortid FROM {local_meetinghouse_transcript_exam_schemes}')
    ));
    $out = [];
    $pool = $ownschool ? exam_schedule_engine::visible_cohorts() : $DB->get_records('cohort', null, 'name ASC');
    foreach ($pool as $c) {
        if (isset($withscheme[(int)$c->id])) {
            $out[(int)$c->id] = $c;
        }
    }
    return $out;
}

/**
 * Cohorts holding a confirmed sitting the viewer works or sits.
 *
 * @param int $userid
 * @return int[]
 */
function local_meetinghouse_transcript_exam_schedule_viewer_cohorts(int $userid): array {
    global $DB;

    $sql = "SELECT DISTINCT s.cohortid
              FROM {local_meetinghouse_transcript_exam_sittings} st
              JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
             WHERE st.status = :confirmed
               AND (st.gradeentryid = :u1 OR st.gradecheckid = :u2
                    OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_invigilators} i
                                WHERE i.sittingid = st.id AND i.userid = :u3)
                    OR EXISTS (SELECT 1 FROM {groups_members} gm
                                WHERE gm.groupid = st.groupid AND gm.userid = :u4))";
    return array_map('intval', $DB->get_fieldset_sql($sql, ['confirmed' => 'confirmed',
        'u1' => $userid, 'u2' => $userid, 'u3' => $userid, 'u4' => $userid]));
}

/**
 * Apply one row's posted values, pinning every field actually changed.
 *
 * @param int   $sittingid
 * @param array $values
 * @param bool  $write False only compares, to tell whether the row already holds the values
 * @return bool Whether anything changed, or would change
 */
function local_meetinghouse_transcript_exam_schedule_save_sitting(
    int $sittingid,
    array $values,
    bool $write = true
): bool {
    global $DB;

    $sitting = $DB->get_record('local_meetinghouse_transcript_exam_sittings', ['id' => $sittingid]);
    if (!$sitting) {
        return false;
    }
    $dirty = false;

    // An impossible date such as 2026-10-32 would roll over into the next
    // month, so it is ignored like any other unreadable value.
    if (
        $values['sittingdate'] !== ''
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $values['sittingdate'], $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
    ) {
        $date = new DateTime('now', core_date::get_server_timezone_object());
        $date->setDate((int)$m[1], (int)$m[2], (int)$m[3]);
        $date->setTime(0, 0, 0);
        $ts = $date->getTimestamp();
        if ($ts != $sitting->sittingdate) {
            $sitting->sittingdate = $ts;
            exam_schedule_engine::mark_manual($sitting, 'sittingdate');
            $dirty = true;
        }
    }
    if ($values['starttime'] !== '') {
        $minutes = exam_schedule_engine::parse_clock($values['starttime']);
        if ($minutes !== null && $minutes != $sitting->starttime) {
            $sitting->starttime = $minutes;
            exam_schedule_engine::mark_manual($sitting, 'starttime');
            $dirty = true;
        }
    }
    if ($values['duration'] !== null && (int)$values['duration'] !== (int)$sitting->duration) {
        $sitting->duration = max(0, (int)$values['duration']);
        exam_schedule_engine::mark_manual($sitting, 'duration');
        $dirty = true;
    }
    if (
        $values['mode'] !== '' && in_array($values['mode'], exam_schedule_engine::MODES, true)
            && $values['mode'] !== $sitting->mode
    ) {
        $sitting->mode = $values['mode'];
        exam_schedule_engine::mark_manual($sitting, 'mode');
        $dirty = true;
    }
    if ($values['roomid'] !== null && (int)$values['roomid'] !== (int)$sitting->roomid) {
        $sitting->roomid = $values['roomid'] ?: null;
        exam_schedule_engine::mark_manual($sitting, 'roomid');
        $dirty = true;
    }
    if ($values['roomname'] !== null && (string)$values['roomname'] !== (string)$sitting->roomname) {
        $sitting->roomname = $values['roomname'] !== '' ? core_text::substr($values['roomname'], 0, 100) : null;
        exam_schedule_engine::mark_manual($sitting, 'roomname');
        $dirty = true;
    }
    foreach (['gradeentryid', 'gradecheckid'] as $field) {
        if ($values[$field] !== null && (int)$values[$field] !== (int)$sitting->$field) {
            $sitting->$field = $values[$field] ?: null;
            exam_schedule_engine::mark_manual($sitting, $field);
            $dirty = true;
        }
    }
    $status = in_array($values['status'], ['draft', 'confirmed'], true) ? $values['status'] : null;
    if ($status !== null && $sitting->status !== 'orphaned' && $status !== $sitting->status) {
        $sitting->status = $status;
        $dirty = true;
    }

    if ($dirty && $write) {
        $sitting->timemodified = time();
        $DB->update_record('local_meetinghouse_transcript_exam_sittings', $sitting);
    }
    return $dirty;
}

/**
 * The posted sitting ids that belong to cohorts the editor may see.
 *
 * The ids come from the browser, so a tenant editor could otherwise post
 * another tenant's sittings.
 *
 * @param int[] $ids
 * @param int[] $cohortids
 * @return int[]
 */
function local_meetinghouse_transcript_exam_schedule_scope(array $ids, array $cohortids): array {
    global $DB;

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids || !$cohortids) {
        return [];
    }
    [$idsql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, 'st');
    [$cohortsql, $cohortparams] = $DB->get_in_or_equal(array_map('intval', $cohortids), SQL_PARAMS_NAMED, 'co');
    $sql = "SELECT st.id
              FROM {local_meetinghouse_transcript_exam_sittings} st
              JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
             WHERE st.id $idsql AND s.cohortid $cohortsql";
    return array_map('intval', $DB->get_fieldset_sql($sql, $params + $cohortparams));
}

/**
 * Whether a posted user id names a real, active account.
 *
 * @param int $userid
 * @return bool
 */
function local_meetinghouse_transcript_exam_schedule_valid_user(int $userid): bool {
    global $DB;
    static $seen = [];

    if ($userid <= 0 || isguestuser($userid)) {
        return false;
    }
    if (!isset($seen[$userid])) {
        $seen[$userid] = $DB->record_exists('user', ['id' => $userid, 'deleted' => 0]);
    }
    return $seen[$userid];
}

/**
 * Who the staff pickers offer: the whole active roster for a site admin;
 * for a school's lead, the school's own people (members through the tenant
 * list) who hold a teaching or staff role anywhere, or sit on the roster.
 *
 * The save path checks a post against the same list, so the school rule
 * does not live in the select markup alone.
 *
 * @param bool $scoped Limit to the editor's schools
 * @return array id => user record with name fields
 */
function local_meetinghouse_transcript_exam_schedule_faculty(bool $scoped): array {
    global $DB;
    static $cache = [];

    if (isset($cache[(int)$scoped])) {
        return $cache[(int)$scoped];
    }
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $rostertable = $DB->get_manager()->table_exists('local_meetinghouse_hub_roster');
    $faculty = [];
    if ($scoped) {
        $schoolids = tenant_context::current()->get_tenant_ids();
        if ($schoolids) {
            [$insql, $params] = $DB->get_in_or_equal($schoolids, SQL_PARAMS_NAMED, 'sch');
            $staffroles = ['editingteacher', 'teacher', 'manager', 'coursecreator'];
            [$rolesql, $roleparams] = $DB->get_in_or_equal($staffroles, SQL_PARAMS_NAMED, 'arch');
            $onroster = $rostertable
                ? "OR EXISTS (SELECT 1 FROM {local_meetinghouse_hub_roster} r WHERE r.userid = u.id AND r.status = 'active')" : '';
            $sql = "SELECT u.id, $namefields
                      FROM {user} u
                     WHERE u.deleted = 0
                       AND EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_tenant_users} tu
                                    WHERE tu.userid = u.id AND tu.tenantid $insql)
                       AND (EXISTS (SELECT 1 FROM {role_assignments} ra
                                      JOIN {role} ro ON ro.id = ra.roleid
                                     WHERE ra.userid = u.id AND ro.archetype $rolesql) $onroster)
                  ORDER BY u.firstname, u.lastname";
            $faculty = $DB->get_records_sql($sql, $params + $roleparams);
        }
    } else if ($rostertable) {
        $sql = "SELECT u.id, $namefields
                  FROM {local_meetinghouse_hub_roster} r
                  JOIN {user} u ON u.id = r.userid
                 WHERE r.status = :status AND u.deleted = 0
              ORDER BY u.firstname, u.lastname";
        $faculty = $DB->get_records_sql($sql, ['status' => 'active']);
    }
    $cache[(int)$scoped] = $faculty;
    return $faculty;
}

/**
 * Whether the editor may put this person on a row they do not already sit
 * on. A site admin may name anyone; a school's lead only who the picker
 * offers, whatever the browser posts.
 *
 * @param int $userid
 * @return bool
 */
function local_meetinghouse_transcript_exam_schedule_pickable(int $userid): bool {
    if (is_siteadmin()) {
        return true;
    }
    return isset(local_meetinghouse_transcript_exam_schedule_faculty(true)[$userid]);
}

/**
 * Fingerprint of a saved row as the table shows it.
 *
 * Posted back with the table, so a save can tell a row was changed by
 * someone else after the page was drawn: every row is posted whether or
 * not it was touched, and an older page would otherwise put its values back
 * and pin them as set by hand.
 *
 * @param stdClass $sitting
 * @param int[]    $invigilatorids
 * @return string
 */
function local_meetinghouse_transcript_exam_schedule_rowsig(stdClass $sitting, array $invigilatorids): string {
    $invigilatorids = array_map('intval', $invigilatorids);
    sort($invigilatorids);
    return sha1(json_encode([
        (int)$sitting->sittingdate, (int)$sitting->starttime,
        $sitting->duration === null ? null : (int)$sitting->duration,
        (string)$sitting->mode, (int)$sitting->roomid, (string)$sitting->roomname,
        (int)$sitting->gradeentryid, (int)$sitting->gradecheckid, (string)$sitting->status,
        $invigilatorids,
    ]));
}

/**
 * Save every row the table posted.
 *
 * @param int[] $cohortids Cohorts the editor may change
 * @param bool  $confirming Saving ahead of Confirm all, which leaves rows confirmed
 * @return array [rows changed, ids of rows changed elsewhere since the page was drawn,
 *               count of posted people outside the editor's school that were dropped]
 */
function local_meetinghouse_transcript_exam_schedule_save_all(array $cohortids, bool $confirming = false): array {
    global $DB;

    $dates     = optional_param_array('sittingdate', [], PARAM_RAW_TRIMMED);
    $starts    = optional_param_array('starttime', [], PARAM_RAW_TRIMMED);
    $durations = optional_param_array('duration', [], PARAM_INT);
    $modes     = optional_param_array('mode', [], PARAM_ALPHA);
    $roomids   = optional_param_array('roomid', [], PARAM_INT);
    $roomnames = optional_param_array('roomname', [], PARAM_TEXT);
    $entries   = optional_param_array('gradeentryid', [], PARAM_INT);
    $checks    = optional_param_array('gradecheckid', [], PARAM_INT);
    $statuses  = optional_param_array('status', [], PARAM_ALPHA);
    $rowsigs   = optional_param_array('rowsig', [], PARAM_ALPHANUM);

    // A row whose only change was its invigilators, or whose last
    // invigilator was removed, posts nothing else, so the ids come from
    // what the table rendered.
    $ids = local_meetinghouse_transcript_exam_schedule_scope(
        optional_param_array('rendered', [], PARAM_INT),
        $cohortids
    );
    $rooms = exam_schedule_engine::pickable_rooms();

    $changed = 0;
    $stale = [];
    $refused = 0;
    foreach ($ids as $sittingid) {
        $current = $DB->get_record('local_meetinghouse_transcript_exam_sittings', ['id' => $sittingid]);
        if (!$current) {
            continue;
        }
        $values = [
            'sittingdate'  => (string)($dates[$sittingid] ?? ''),
            'starttime'    => (string)($starts[$sittingid] ?? ''),
            'duration'     => $durations[$sittingid] ?? null,
            'mode'         => (string)($modes[$sittingid] ?? ''),
            'roomid'       => $roomids[$sittingid] ?? null,
            'roomname'     => $roomnames[$sittingid] ?? null,
            'gradeentryid' => $entries[$sittingid] ?? null,
            'gradecheckid' => $checks[$sittingid] ?? null,
            'status'       => (string)($statuses[$sittingid] ?? ''),
        ];
        // An unknown id would store a room or person that renders blank;
        // leaving the field unposted keeps what the row had.
        if ($values['roomid'] && !isset($rooms[(int)$values['roomid']])) {
            $values['roomid'] = null;
        }
        // Someone the row already names stays even when the picker would
        // not offer them now; anyone else must be on the editor's list.
        foreach (['gradeentryid', 'gradecheckid'] as $field) {
            $userid = (int)$values[$field];
            if (!$userid || $userid === (int)$current->$field) {
                continue;
            }
            if (!local_meetinghouse_transcript_exam_schedule_valid_user($userid)) {
                $values[$field] = null;
            } else if (!local_meetinghouse_transcript_exam_schedule_pickable($userid)) {
                $values[$field] = null;
                $refused++;
            }
        }
        // Ticked boxes are the people kept; the add list appends.
        $picked = optional_param_array('invig_' . $sittingid, [], PARAM_INT);
        foreach (optional_param_array('invigadd_' . $sittingid, [], PARAM_INT) as $add) {
            if ($add) {
                $picked[] = $add;
            }
        }
        $before = array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_invigilators',
            'userid',
            'sittingid = :sid',
            ['sid' => $sittingid]
        ));
        sort($before);
        // Someone already on the list stays while still ticked, even once
        // their account is deleted, so an untouched row is not a change and
        // unticking still takes them off.
        $after = [];
        foreach (array_unique(array_map('intval', $picked)) as $userid) {
            if (in_array($userid, $before, true)) {
                $after[] = $userid;
            } else if (local_meetinghouse_transcript_exam_schedule_valid_user($userid)) {
                if (local_meetinghouse_transcript_exam_schedule_pickable($userid)) {
                    $after[] = $userid;
                } else {
                    $refused++;
                }
            }
        }
        sort($after);
        if ((string)($rowsigs[$sittingid] ?? '') !== local_meetinghouse_transcript_exam_schedule_rowsig($current, $before)) {
            // Changed since the page was drawn, and left alone. The same form
            // sent twice finds the row already holding what it posted, which
            // is not reported.
            $probe = $values;
            if ($confirming && $probe['status'] === 'draft') {
                $probe['status'] = 'confirmed';
            }
            if ($before !== $after || local_meetinghouse_transcript_exam_schedule_save_sitting($sittingid, $probe, false)) {
                $stale[] = (int)$sittingid;
            }
            continue;
        }
        $old = $current;
        $rowchanged = local_meetinghouse_transcript_exam_schedule_save_sitting($sittingid, $values);

        $sitting = $DB->get_record('local_meetinghouse_transcript_exam_sittings', ['id' => $sittingid]);
        if (!$sitting) {
            continue;
        }
        $moved = (int)$old->sittingdate !== (int)$sitting->sittingdate
            || (string)$old->mode !== (string)$sitting->mode;
        // Who enters and checks the grades depends on the day, like the
        // invigilators, and one person is never both, so a moved sitting or
        // a hand-set entry or check settles the other now rather than at
        // the next regeneration. Anyone set by hand stays.
        if (
            (int)$old->sittingdate !== (int)$sitting->sittingdate
                || (int)$old->gradeentryid !== (int)$sitting->gradeentryid
                || (int)$old->gradecheckid !== (int)$sitting->gradecheckid
        ) {
            [$entry, $check] = exam_schedule_engine::staff_for($sitting);
            foreach (['gradeentryid' => $entry, 'gradecheckid' => $check] as $field => $value) {
                if ((int)$sitting->$field !== (int)$value) {
                    $sitting->$field = $value ?: null;
                    $DB->set_field('local_meetinghouse_transcript_exam_sittings', $field, $sitting->$field, ['id' => $sittingid]);
                    $rowchanged = true;
                }
            }
        }
        // Only an oral sitting runs in the class room, so a mode change or a
        // place typed or cleared settles the room now, as regeneration
        // would: a room picked by hand stays, and a typed place keeps the
        // class room off.
        $placechanged = (trim((string)$old->roomname) === '') !== (trim((string)$sitting->roomname) === '');
        if (
            ((string)$old->mode !== (string)$sitting->mode || $placechanged)
                && !in_array('roomid', exam_schedule_engine::manual_list($sitting), true)
        ) {
            $room = ($sitting->mode === exam_schedule_engine::MODE_ORAL && trim((string)$sitting->roomname) === '')
                ? exam_schedule_engine::class_roomid((int)$sitting->groupid) : null;
            if ((int)$sitting->roomid !== (int)$room) {
                $sitting->roomid = $room;
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'roomid', $room, ['id' => $sittingid]);
                $rowchanged = true;
            }
        }
        // The quiz follows the mode: a sitting that leaves computer drops
        // its quiz, and one that comes back takes the map's current binding,
        // never the quiz it had before it left.
        if ((string)$old->mode !== (string)$sitting->mode) {
            if (!empty($sitting->cmid)) {
                $DB->set_field('local_meetinghouse_transcript_exam_sittings', 'cmid', null, ['id' => $sittingid]);
                $sitting->cmid = null;
            }
            exam_quiz_manager::bind_sitting($sitting);
        }
        $pinned = in_array('invigilators', exam_schedule_engine::manual_list($sitting), true);
        $role = exam_schedule_engine::role_for_mode((string)$sitting->mode);
        if ($moved && !$pinned) {
            // Who is on duty depends on the day and the mode, so an unpinned
            // list was the old day's rota: it follows the moved sitting now,
            // keeping only what the editor changed on it by hand.
            $removed = array_diff($before, $after);
            $added = array_diff($after, $before);
            if (!$removed && !$added) {
                exam_schedule_engine::apply_default_invigilators($sitting);
            } else {
                // A sitting with no date has no rota, so its list starts
                // from the people it had.
                $base = $sitting->sittingdate
                    ? exam_schedule_engine::rostered_on((int)$sitting->groupid, (int)$sitting->sittingdate)
                    : $before;
                $list = array_values(array_unique(array_merge(array_diff($base, $removed), $added)));
                exam_schedule_engine::set_invigilators($sittingid, $list, $role);
                exam_schedule_engine::mark_manual($sitting, 'invigilators');
                $DB->set_field(
                    'local_meetinghouse_transcript_exam_sittings',
                    'manualfields',
                    $sitting->manualfields,
                    ['id' => $sittingid]
                );
                $rowchanged = true;
            }
        } else if ($before !== $after) {
            exam_schedule_engine::set_invigilators($sittingid, $after, $role);
            // Pinned so the next regeneration does not put back a teacher
            // who was taken off on purpose.
            exam_schedule_engine::mark_manual($sitting, 'invigilators');
            $DB->set_field(
                'local_meetinghouse_transcript_exam_sittings',
                'manualfields',
                $sitting->manualfields,
                ['id' => $sittingid]
            );
            $rowchanged = true;
        } else if ($moved) {
            // A list set by hand keeps its people; a mode change to or from
            // oral still changes the duty they hold.
            exam_schedule_engine::apply_default_invigilators($sitting);
        }
        if ($rowchanged) {
            notify::sitting_safe(notify::sitting_state($old), (int)$sittingid);
            $changed++;
        }
    }
    return [$changed, $stale, $refused];
}

/**
 * Confirm exactly the rows that were on screen.
 *
 * @param int[] $cohortids Cohorts the editor may change
 * @param int[] $stale Rows changed elsewhere since the page was drawn, which
 *                     are not confirmed: nobody looked at their values
 * @return int Rows changed
 */
function local_meetinghouse_transcript_exam_schedule_confirm_shown(array $cohortids, array $stale = []): int {
    global $DB;

    // Only rows drawn with a state control: a row shown as no longer in the
    // schedule has none, and is not confirmed behind the editor's back.
    $withstate = array_map('intval', array_keys(optional_param_array('status', [], PARAM_ALPHA)));
    $rendered = array_values(array_diff(array_intersect(local_meetinghouse_transcript_exam_schedule_scope(
        optional_param_array('rendered', [], PARAM_INT),
        $cohortids
    ), $withstate), $stale));
    if (!$rendered) {
        return 0;
    }
    [$insql, $params] = $DB->get_in_or_equal($rendered, SQL_PARAMS_NAMED);
    $params['draft'] = 'draft';
    $changed = $DB->count_records_select(
        'local_meetinghouse_transcript_exam_sittings',
        "id $insql AND status = :draft",
        $params
    );
    $drafts = $DB->get_records_select('local_meetinghouse_transcript_exam_sittings', "id $insql AND status = :draft", $params);
    $params['now'] = time();
    $params['confirmed'] = 'confirmed';
    $DB->execute("UPDATE {local_meetinghouse_transcript_exam_sittings}
                     SET status = :confirmed, timemodified = :now
                   WHERE id $insql AND status = :draft", $params);
    foreach ($drafts as $draft) {
        notify::sitting_safe(notify::sitting_state($draft), (int)$draft->id);
    }
    return $changed;
}

/**
 * Every row the page shows for a cohort: saved sittings merged with the
 * ones the schedule implies but that are not saved yet, plus saved rows
 * the schedule no longer implies.
 *
 * @param int   $cohortid
 * @param array $plan From exam_schedule_engine::plan_cohort()
 * @return stdClass[]
 */
function local_meetinghouse_transcript_exam_schedule_rows(int $cohortid, array $plan): array {
    [$planned, , $groups, $exams] = $plan;
    $saved = exam_schedule_engine::saved_sittings($cohortid);

    $examinfo = [];
    foreach ($exams as $schemeexams) {
        foreach (array_values($schemeexams) as $i => $exam) {
            $examinfo[(int)$exam->id] = (object)['number' => $i + 1, 'name' => $exam->name,
                'weight' => $exam->weight];
        }
    }
    $label = static function (stdClass $s) use ($examinfo): array {
        $info = $examinfo[(int)$s->examid] ?? null;
        $text = $info ? get_string(
            'sched_examname',
            'local_meetinghouse_transcript',
            (object)['number' => $info->number, 'part' => strtoupper((string)$s->part)]
        ) : '';
        return [$text, $info ? format_string($info->name) : '', $info ? $info->weight : null];
    };

    $rows = [];
    $fields = ['sittingdate', 'starttime', 'duration', 'perstudent', 'mode', 'roomid', 'roomname',
        'gradeentryid', 'gradecheckid'];
    foreach ($planned as $key => $plan) {
        [$examlabel, $examname, $weight] = $label($plan);
        $row = (object)[
            'sittingid' => 0,
            'groupid' => (int)$plan->groupid,
            'groupname' => $groups[(int)$plan->groupid]->groupname ?? '',
            'examlabel' => $examlabel,
            'examname' => $examname,
            'component' => $plan->component,
            'content' => $plan->content,
            'weight' => $weight,
            'status' => 'unsaved',
            'manualfields' => '',
        ];
        foreach ($fields as $field) {
            $row->$field = $plan->$field;
        }
        if (isset($saved[$key])) {
            $s = $saved[$key];
            unset($saved[$key]);
            $row->sittingid = (int)$s->id;
            foreach ($fields as $field) {
                $row->$field = $s->$field;
            }
            $row->status = $s->status;
            $row->dbstatus = $s->status;
            $row->manualfields = (string)$s->manualfields;
        }
        $rows[] = $row;
    }

    foreach ($saved as $s) {
        [$examlabel, $examname, $weight] = $label($s);
        $row = (object)[
            'sittingid' => (int)$s->id,
            'groupid' => (int)$s->groupid,
            'groupname' => $s->groupname,
            'examlabel' => $examlabel,
            'examname' => $examname,
            'component' => $s->component,
            'content' => '',
            'weight' => $weight,
            'status' => 'orphaned',
            'dbstatus' => $s->status,
            'manualfields' => (string)$s->manualfields,
        ];
        foreach ($fields as $field) {
            $row->$field = $s->$field;
        }
        $rows[] = $row;
    }
    return $rows;
}

// Staff and students see only rows they sit or work, whatever school they
// are listed in, so their view is not cut to school membership; anyone who
// sees whole cohorts is.
$cohorts = local_meetinghouse_transcript_exam_schedule_cohorts($canviewall);
$activeids = [];
foreach ($cohorts as $c) {
    if (!empty($c->visible)) {
        $activeids[] = (int)$c->id;
    }
}

// Staff and students never pick a cohort: they get the active ones they
// have a confirmed sitting in, so the schedule is planned only for those
// rather than for every cohort on the site, and the filter below cuts it
// to their own rows.
if (!$canviewall) {
    $cohortid = -1;
    $activeids = array_values(array_intersect(
        $activeids,
        local_meetinghouse_transcript_exam_schedule_viewer_cohorts((int)$USER->id)
    ));
}
if ($cohortid > 0 && !isset($cohorts[$cohortid])) {
    $cohortid = 0;
}

// A table cut short by the server's input limit would read its missing
// ticks as people taken off, so it is refused whole. Checked before the
// action test: posted from the bottom buttons, a cut table loses the
// action along with the sentinel, and must not reload as if nothing was
// sent.
if (
    data_submitted() && optional_param_array('rendered', [], PARAM_INT)
        && !optional_param('formcomplete', 0, PARAM_INT)
) {
    redirect(
        new moodle_url($baseurl, $viewparams),
        get_string('sched_msg_truncated', $component),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

// POST actions. Every write goes through the same capability.
if ($action !== '' && confirm_sesskey()) {
    require_capability('local/meetinghouse_transcript:manageexamschedule', $syscontext);
    // A table already saved once (a double click, a resubmitted page) is
    // not saved again, nor read as rows changed by someone else. The
    // session lock makes a second click wait for the first.
    $formtoken = optional_param('formtoken', '', PARAM_ALPHANUM);
    $savedtokens = $SESSION->local_meetinghouse_transcript_schedtokens ?? [];
    if (
        in_array($action, ['saveall', 'confirmall'], true) && $formtoken !== ''
            && in_array($formtoken, $savedtokens, true)
    ) {
        redirect(
            new moodle_url($baseurl, $viewparams),
            get_string('sched_msg_already', $component),
            null,
            \core\output\notification::NOTIFY_INFO
        );
    }
    try {
        switch ($action) {
            case 'regenerate':
                $targets = $cohortid === -1 ? $activeids : ($cohortid > 0 ? [$cohortid] : []);
                $counts = [0, 0, 0, 0, 0, 0];
                foreach ($targets as $one) {
                    $result = exam_schedule_engine::generate_for_cohort((int)$one);
                    foreach ([0, 1, 2, 3, 4, 5] as $i) {
                        $counts[$i] += $result[$i] ?? 0;
                    }
                }
                redirect(
                    new moodle_url($baseurl, $viewparams),
                    get_string('sched_msg_regenerated', $component, (object)[
                        'created' => $counts[0], 'updated' => $counts[1], 'preserved' => $counts[2],
                    ]) . ($counts[3] ? ' ' . get_string('sched_msg_unconfirmed', $component, (object)[
                        'sittings' => $counts[3], 'windows' => $counts[4], 'kept' => $counts[5],
                    ]) : ''),
                    null,
                    $counts[3] ? \core\output\notification::NOTIFY_WARNING
                    : \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'createmissing':
                $targets = $cohortid === -1 ? $activeids : ($cohortid > 0 ? [$cohortid] : []);
                $made = 0;
                foreach ($targets as $one) {
                    $made += exam_schedule_engine::generate_for_cohort((int)$one)[0];
                }
                redirect(
                    new moodle_url($baseurl, $viewparams),
                    get_string('sched_msg_firstrun', $component, $made),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'saveall':
                [$saved, $stale, $refused] = local_meetinghouse_transcript_exam_schedule_save_all(array_keys($cohorts));
                $SESSION->local_meetinghouse_transcript_schedtokens = array_slice(
                    array_merge($savedtokens, [$formtoken]),
                    -20
                );
                $message = get_string('sched_msg_savedall', $component, $saved);
                if ($stale) {
                    $message .= ' ' . get_string('sched_msg_stale', $component, count($stale));
                }
                if ($refused) {
                    $message .= ' ' . get_string('sched_msg_unscoped', $component, $refused);
                }
                redirect(
                    new moodle_url($baseurl, $viewparams),
                    $message,
                    null,
                    ($stale || $refused) ? \core\output\notification::NOTIFY_WARNING
                    : \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'confirmall':
                // Save first so a value typed in the same pass is kept.
                [, $stale, $refused] = local_meetinghouse_transcript_exam_schedule_save_all(array_keys($cohorts), true);
                $confirmed = local_meetinghouse_transcript_exam_schedule_confirm_shown(array_keys($cohorts), $stale);
                $SESSION->local_meetinghouse_transcript_schedtokens = array_slice(
                    array_merge($savedtokens, [$formtoken]),
                    -20
                );
                $message = get_string('sched_msg_confirmed', $component, $confirmed);
                if ($stale) {
                    $message .= ' ' . get_string('sched_msg_stale', $component, count($stale));
                }
                if ($refused) {
                    $message .= ' ' . get_string('sched_msg_unscoped', $component, $refused);
                }
                redirect(
                    new moodle_url($baseurl, $viewparams),
                    $message,
                    null,
                    ($stale || $refused) ? \core\output\notification::NOTIFY_WARNING
                    : \core\output\notification::NOTIFY_SUCCESS
                );
                break;

            case 'settracks':
                $tracks = optional_param_array('track', [], PARAM_INT);
                $schemeofgroup = optional_param_array('trackscheme', [], PARAM_INT);
                // A posted scheme id is only trusted when it belongs to a cohort this page covers.
                $ownschemes = [];
                if ($cohorts) {
                    [$insql, $inparams] = $DB->get_in_or_equal(array_keys($cohorts));
                    $ownschemes = array_flip(array_map('intval', $DB->get_fieldset_select(
                        'local_meetinghouse_transcript_exam_schemes',
                        'id',
                        "cohortid $insql",
                        $inparams
                    )));
                }
                foreach ($tracks as $gid => $track) {
                    $schemeid = (int)($schemeofgroup[$gid] ?? 0);
                    if ($schemeid <= 0 || !isset($ownschemes[$schemeid])) {
                        continue;
                    }
                    exam_scheme_engine::set_group_track(
                        $schemeid,
                        (int)$gid,
                        (int)$track >= 0 ? (int)$track : null
                    );
                }
                redirect(
                    new moodle_url($baseurl, $viewparams),
                    get_string('sched_msg_tracks', $component),
                    null,
                    \core\output\notification::NOTIFY_SUCCESS
                );
                break;
        }
    } catch (moodle_exception $e) {
        redirect(
            new moodle_url($baseurl, $viewparams),
            s($e->getMessage()),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

echo $OUTPUT->header();
// Printed inline rather than in styles.css: Moodle serves every plugin
// stylesheet on every page, and @page cannot be scoped by selector.
echo '<style>@media print { @page { size: landscape; margin: 1cm; } }</style>';

echo '<form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3 d-print-none">';
if ($canviewall) {
    echo '<label class="me-2" for="mh-sched-cohort">' . get_string('cohort', 'cohort') . '</label>';
    echo '<select id="mh-sched-cohort" name="cohortid" class="form-select w-auto me-3">';
    echo '<option value="0">' . get_string('choosedots') . '</option>';
    if ($activeids) {
        echo '<option value="-1"' . ($cohortid === -1 ? ' selected' : '') . '>'
            . get_string('sched_allactive', $component) . '</option>';
    }
    foreach ($cohorts as $c) {
        $sel = ((int)$c->id === $cohortid) ? ' selected' : '';
        $name = format_string($c->name) . (empty($c->visible) ? ' ' . s(get_string('sched_formersuffix', $component)) : '');
        echo '<option value="' . (int)$c->id . '"' . $sel . '>' . $name . '</option>';
    }
    echo '</select>';

    $pickercohorts = ($cohortid === -1) ? $activeids : ($cohortid > 0 ? [$cohortid] : []);
    if ($pickercohorts) {
        [$insql, $inparams] = $DB->get_in_or_equal($pickercohorts, SQL_PARAMS_NAMED);
        $sql = "SELECT DISTINCT g.id, g.name
                  FROM {groups} g
                  JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = g.id
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                 WHERE s.cohortid $insql
              ORDER BY g.name";
        $grouplist = $DB->get_records_sql($sql, $inparams);
        echo '<label class="me-2" for="mh-sched-group">' . get_string('sched_col_group', $component) . '</label>';
        echo '<select id="mh-sched-group" name="groupid" class="form-select w-auto me-3">';
        echo '<option value="0">' . get_string('sched_allgroups', $component) . '</option>';
        foreach ($grouplist as $g) {
            $sel = ((int)$g->id === $groupid) ? ' selected' : '';
            echo '<option value="' . (int)$g->id . '"' . $sel . '>' . format_string($g->name) . '</option>';
        }
        echo '</select>';
    }
}
if ($hasmanage) {
    $toggle = new moodle_url($baseurl, array_merge($viewparams, ['preview' => $preview ? 0 : 1]));
    echo '<a href="' . $toggle . '" class="btn btn-outline-secondary btn-sm me-3">'
        . get_string($preview ? 'sched_preview_exit' : 'sched_preview_enter', $component) . '</a>';
}
echo '<label class="me-2" for="mh-sched-window">' . get_string('sched_show', $component) . '</label>';
echo '<select id="mh-sched-window" name="window" class="form-select w-auto">';
foreach (['upcoming', 'past', 'all'] as $option) {
    $sel = ($window === $option) ? ' selected' : '';
    echo '<option value="' . $option . '"' . $sel . '>' . get_string('sched_window_' . $option, $component) . '</option>';
}
echo '</select>';
if ($preview) {
    echo '<input type="hidden" name="preview" value="1">';
}
// A plain submit button applies the pickers, so they need no script.
echo '<button type="submit" class="btn btn-primary btn-sm">' . get_string('apply', $component) . '</button>';
echo '</form>';

if ($preview && $hasmanage) {
    echo '<div class="alert alert-info d-print-none">' . get_string('sched_preview_banner', $component) . '</div>';
}

if ($canviewall && !is_siteadmin() && !exam_schedule_engine::visible_cohorts()) {
    echo $OUTPUT->notification(exam_schedule_engine::no_cohorts_message(), 'info');
    echo $OUTPUT->footer();
    die();
}
if (!$cohortid) {
    echo $OUTPUT->notification(get_string('sched_pickcohort', $component), 'info');
    echo $OUTPUT->footer();
    die();
}
if (!$canviewall && !$activeids) {
    echo $OUTPUT->notification(get_string('sched_none_confirmed', $component), 'info');
    echo $OUTPUT->footer();
    die();
}

$targetids = ($cohortid === -1) ? $activeids : [$cohortid];
$rows = [];
$plans = [];
$noschedule = [];
foreach ($targetids as $target) {
    $plan = exam_schedule_engine::plan_cohort($target);
    if ($plan === null) {
        $noschedule[] = format_string($cohorts[$target]->name ?? (string)$target);
        continue;
    }
    $plans[$target] = $plan;
    foreach (local_meetinghouse_transcript_exam_schedule_rows($target, $plan) as $row) {
        $row->cohortid = $target;
        $row->cohortname = format_string($cohorts[$target]->name ?? '');
        $rows[] = $row;
    }
}

if (!$plans) {
    echo $OUTPUT->notification(get_string('sched_err_noschedule', $component), 'warning');
    if ($canedit) {
        echo '<a class="btn btn-primary" href="'
            . new moodle_url('/local/meetinghouse_transcript/program_schedule_upload.php')
            . '">' . get_string('sched_link_programschedule', $component) . '</a>';
    }
    echo $OUTPUT->footer();
    die();
}
if ($noschedule && $canedit) {
    echo '<div class="alert alert-warning d-print-none">'
        . get_string('sched_noschedule_for', $component, implode(', ', $noschedule)) . '</div>';
}

// An implied but unsaved row cannot be edited. Creating it is a write, so
// it waits for a posted button rather than happening on a plain view.
if ($canedit) {
    $pending = count(array_filter($rows, static fn($r) => $r->sittingid === 0));
    if ($pending) {
        echo '<div class="alert alert-warning d-print-none">'
            . get_string('sched_pending_create', $component, $pending)
            . '<form method="post" action="' . $baseurl . '" class="mt-2">'
            . '<input type="hidden" name="sesskey" value="' . sesskey() . '">'
            . '<input type="hidden" name="action" value="createmissing">';
        foreach ($viewparams as $name => $value) {
            echo '<input type="hidden" name="' . s($name) . '" value="' . s($value) . '">';
        }
        echo '<button class="btn btn-primary btn-sm">' . get_string('sched_createmissing', $component)
            . '</button></form></div>';
    }
}

// Editor warnings, drawn before any filtering so a filter cannot hide them.
if ($canedit) {
    [, $timetableerrors] = exam_schedule_engine::timetable();
    $issues = [];
    foreach ($timetableerrors as $error) {
        $issues[] = s(get_string('sched_issue_timetable', $component, $error));
    }
    $uncovered = [];
    foreach ($plans as $target => $plan) {
        [, $tracks, $groups, $exams] = $plan;
        foreach ($groups as $group) {
            if ($group->effectivetrack === null) {
                $uncovered[] = format_string($group->groupname);
            }
        }
        foreach ($tracks as $track) {
            $schemeids = [];
            foreach ($groups as $group) {
                if ($group->effectivetrack === $track->index) {
                    $schemeids[(int)$group->schemeid] = true;
                }
            }
            if (!$schemeids && count($exams) === 1) {
                $schemeids[(int)array_key_first($exams)] = true;
            }
            $checkexams = array_intersect_key($exams, $schemeids);
            foreach (exam_schedule_engine::validate_track($track, $checkexams) as $issue) {
                $prefix = (count($plans) > 1 ? format_string($cohorts[$target]->name) . ', ' : '') . s($track->name);
                $issues[] = $prefix . ': '
                    . ($issue['exam'] !== '' ? get_string('sched_examshort', $component, $issue['exam']) . ' ' : '')
                    . s($issue['message']);
            }
        }
        foreach (array_keys($exams) as $schemeid) {
            $sum = exam_scheme_engine::sum_weights((int)$schemeid);
            if (abs($sum - 100.0) > exam_schedule_engine::WEIGHT_TOLERANCE) {
                $issues[] = format_string($cohorts[$target]->name) . ': '
                    . get_string('sched_issue_weightsum', $component, format_float($sum, 2, true, true));
            }
        }
    }
    if ($uncovered) {
        echo '<div class="alert alert-warning d-print-none">'
            . get_string('sched_uncovered', $component, implode(', ', array_unique($uncovered))) . '</div>';
    }
    if ($issues) {
        echo '<div class="alert alert-warning d-print-none"><strong>' . get_string('sched_issues', $component)
            . '</strong><ul class="mb-0">';
        foreach ($issues as $issue) {
            echo '<li>' . $issue . '</li>';
        }
        echo '</ul></div>';
    } else {
        echo '<div class="alert alert-success d-print-none">' . get_string('sched_novalidationissues', $component) . '</div>';
    }

    // Track placement, only where a schedule has more than one track to
    // choose from.
    foreach ($plans as $target => $plan) {
        [, $tracks, $groups] = $plan;
        if (count($tracks) < 2 || !$groups) {
            continue;
        }
        echo '<details class="card p-3 mb-3 d-print-none"' . ($uncovered ? ' open' : '') . '>';
        echo '<summary><strong>' . get_string('sched_tracks_heading', $component) . ': '
            . format_string($cohorts[$target]->name) . '</strong></summary>';
        echo '<p class="small text-muted mt-2">' . get_string('sched_tracks_help', $component, (object)[
            'cohort' => format_string($cohorts[$target]->name), 'tracks' => count($tracks)]) . '</p>';
        echo '<form method="post" action="' . $baseurl . '">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="settracks">';
        foreach ($viewparams as $name => $value) {
            echo '<input type="hidden" name="' . s($name) . '" value="' . s($value) . '">';
        }
        echo '<table class="table table-sm w-auto"><thead><tr><th>' . get_string('sched_col_group', $component)
            . '</th><th>' . get_string('sched_col_track', $component) . '</th></tr></thead><tbody>';
        foreach ($groups as $gid => $group) {
            echo '<tr><td>' . format_string($group->groupname) . '</td><td>';
            echo '<input type="hidden" name="trackscheme[' . (int)$gid . ']" value="' . (int)$group->schemeid . '">';
            echo '<select name="track[' . (int)$gid . ']" class="form-select form-select-sm">';
            echo '<option value="-1">' . get_string('sched_track_none', $component) . '</option>';
            foreach ($tracks as $track) {
                $sel = ($group->track !== null && (int)$group->track === $track->index) ? ' selected' : '';
                echo '<option value="' . $track->index . '"' . $sel . '>' . s($track->name) . '</option>';
            }
            echo '</select></td></tr>';
        }
        echo '</tbody></table>';
        echo '<button class="btn btn-outline-primary btn-sm">' . get_string('sched_tracks_save', $component) . '</button>';
        echo '</form></details>';
    }
}

// Staff is anyone on the hub timetable, and anyone a lead has put on a
// sitting: the picker offers the whole roster, so a person with no
// timetable rows (every teacher on a site without hub data) would
// otherwise be read as a student and shown nothing.
$isstaff = false;
if (!$canviewall) {
    $myid = (int)$USER->id;
    $isstaff = exam_schedule_engine::is_rostered_staff($myid)
        || $DB->record_exists('local_meetinghouse_transcript_exam_invigilators', ['userid' => $myid])
        || $DB->record_exists_select(
            'local_meetinghouse_transcript_exam_sittings',
            'gradeentryid = ? OR gradecheckid = ?',
            [$myid, $myid]
        );
}

// Filters. The window runs from the start of today so a sitting this
// morning still counts as upcoming; undated rows always show.
$todaystart = usergetmidnight(time());
$rows = array_values(array_filter($rows, static function ($row) use ($groupid, $window, $todaystart) {
    if ($groupid && (int)$row->groupid !== $groupid) {
        return false;
    }
    if ($window === 'all' || !$row->sittingdate) {
        return true;
    }
    return $window === 'past'
        ? (int)$row->sittingdate < $todaystart
        : (int)$row->sittingdate >= $todaystart;
}));

// Only builders see work in progress, so a draft date or an unassigned
// room is never read as fact.
if (!$canedit) {
    $rows = array_values(array_filter($rows, static fn($row) => $row->sittingid > 0 && $row->status === 'confirmed'));
}

// Staff see the sittings they work; students the sittings of their own
// classes. Group membership alone would show a teacher every old class.
if (!$canviewall) {
    $myid = (int)$USER->id;
    if ($isstaff) {
        $mine = array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_invigilators',
            'sittingid',
            'userid = ?',
            [$myid]
        ));
        $rows = array_values(array_filter($rows, static function ($row) use ($myid, $mine) {
            return (int)$row->gradeentryid === $myid || (int)$row->gradecheckid === $myid
                || in_array((int)$row->sittingid, $mine, true);
        }));
    } else {
        $mygroups = array_map('intval', $DB->get_fieldset_select('groups_members', 'groupid', 'userid = ?', [$myid]));
        $rows = array_values(array_filter($rows, static fn($row) => in_array((int)$row->groupid, $mygroups, true)));
    }
}

if (!$rows) {
    if (!$canedit) {
        echo $OUTPUT->notification(get_string('sched_none_confirmed', $component), 'info');
    } else {
        $filtered = $groupid || $window !== 'all';
        echo $OUTPUT->notification(get_string($filtered ? 'sched_nonein_window' : 'sched_none', $component), 'info');
    }
    echo $OUTPUT->footer();
    die();
}

usort($rows, static function ($a, $b) {
    return [(int)$a->sittingdate, (int)$a->starttime, $a->groupname, $a->examlabel, $a->component]
        <=> [(int)$b->sittingdate, (int)$b->starttime, $b->groupname, $b->examlabel, $b->component];
});

// Bulk lookups so the render loop stays flat.
$rooms = exam_schedule_engine::rooms();
// The picker offers only the viewer's own and shared rooms; $rooms stays the
// full list because a sitting's room is printed whoever looks at it.
$pickrooms = $canedit ? exam_schedule_engine::pickable_rooms() : [];
$scopedpicker = $canedit && !is_siteadmin();
$faculty = $canedit ? local_meetinghouse_transcript_exam_schedule_faculty($scopedpicker) : [];
$userids = [];
foreach ($rows as $row) {
    foreach (['gradeentryid', 'gradecheckid'] as $field) {
        if ($row->$field) {
            $userids[(int)$row->$field] = true;
        }
    }
}
$users = $userids ? $DB->get_records_list(
    'user',
    'id',
    array_keys($userids),
    '',
    'id, deleted, ' . implode(', ', \core_user\fields::get_name_fields())
) : [];
// Someone set by hand but no longer on the roster still has to show in
// the select, or saving the row would silently clear them. A deleted
// account, or a person outside the lead's school, is shown only on their
// own row (the select's fallback option), never offered on the others.
foreach ($users as $u) {
    if ($canedit && !$scopedpicker && !isset($faculty[$u->id]) && empty($u->deleted)) {
        $faculty[$u->id] = $u;
    }
}
$headcounts = exam_schedule_engine::headcounts(array_map(static fn($row) => (int)$row->groupid, $rows));
$invigilators = exam_schedule_engine::invigilators_for(array_map(static fn($row) => (int)$row->sittingid, $rows));

// The whole table posts through this one form; every input carries
// form="schedform" so the form can sit outside the table.
$hidden = '<input type="hidden" name="sesskey" value="' . sesskey() . '">'
    . '<input type="hidden" name="formtoken" value="' . random_string(20) . '">';
foreach ($viewparams as $name => $value) {
    $hidden .= '<input type="hidden" name="' . s($name) . '" value="' . s($value) . '">';
}
if ($canedit) {
    echo '<form method="post" id="schedform" action="' . $baseurl . '" class="d-print-none">' . $hidden . '</form>';
    echo '<div class="mb-2 d-print-none d-flex flex-wrap gap-1">';
    echo '<button form="schedform" name="action" value="saveall" class="btn btn-primary btn-sm">'
        . get_string('sched_saveall', $component) . '</button>';
    echo '<button form="schedform" name="action" value="confirmall" class="btn btn-success btn-sm">'
        . get_string('sched_confirmall', $component) . '</button>';
    echo '<form method="post" action="' . $baseurl . '" class="d-inline">' . $hidden
        . '<input type="hidden" name="action" value="regenerate">'
        . '<button class="btn btn-outline-primary btn-sm">' . get_string('sched_regenerate', $component) . '</button></form>';
    echo '<button type="button" data-mh-print="1" class="btn btn-outline-secondary btn-sm">'
        . get_string('sched_print', $component) . '</button>';
    if (has_capability('local/meetinghouse_transcript:manageexamsettings', $syscontext)) {
        echo '<a href="' . new moodle_url(
            '/local/meetinghouse_transcript/exam_settings.php',
            array_filter(['cohortid' => $cohortid, 'groupid' => $groupid])
        )
            . '" class="btn btn-outline-secondary btn-sm">' . get_string('examsettings_title', $component) . '</a>';
    }
    echo '</div>';
} else {
    echo '<button type="button" data-mh-print="1" class="btn btn-outline-secondary btn-sm mb-2 d-print-none">'
        . get_string('sched_print', $component) . '</button>';
}
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');

$multicohort = count($plans) > 1;
// Who enters, checks and invigilates is internal staffing: students get
// the when and where only.
$showstaff = $canviewall || $isstaff;
echo '<div class="table-responsive"><table class="table table-sm table-bordered mh-sched-table">';
echo '<thead class="table-dark"><tr>';
if ($multicohort) {
    echo '<th>' . get_string('cohort', 'cohort') . '</th>';
}
$columns = ['sched_col_date', 'sched_col_group', 'sched_col_exam', 'sched_col_component', 'sched_col_mode',
    'sched_col_content', 'sched_col_time', 'sched_col_length', 'sched_col_location', 'sched_col_students',
    'sched_col_weight'];
if ($showstaff) {
    array_push($columns, 'sched_col_gradeentry', 'sched_col_gradecheck', 'sched_col_invigilators');
}
foreach ($columns as $key) {
    echo '<th>' . get_string($key, $component) . '</th>';
}
if ($canedit) {
    echo '<th class="d-print-none">' . get_string('sched_col_state', $component) . '</th>';
}
echo '</tr></thead><tbody>';

$tz = core_date::get_server_timezone();
$bandlastdate = null;
$band = 0;
foreach ($rows as $row) {
    $datekey = (int)$row->sittingdate;
    $daystart = ($datekey !== $bandlastdate);
    if ($daystart) {
        $band = 1 - $band;
        $bandlastdate = $datekey;
    }
    $classes = ['mh-sched-band-' . ($band ? 'b' : 'a')];
    if ($daystart) {
        $classes[] = 'mh-sched-daystart';
    }
    if ($row->status === 'orphaned') {
        $classes[] = 'mh-sched-orphaned';
    } else if ($row->status === 'unsaved') {
        $classes[] = 'mh-sched-unsaved';
    }

    $headcount = $headcounts[$row->groupid] ?? 0;
    $seatwarning = exam_schedule_engine::seat_warning($row->roomid ? (int)$row->roomid : null, $headcount);
    $time = $row->starttime === null ? ''
        : sprintf('%02d:%02d', intdiv((int)$row->starttime, 60), (int)$row->starttime % 60);
    $manual = exam_schedule_engine::manual_list($row);
    $pin = static function (string $field) use ($manual): string {
        return in_array($field, $manual, true)
            ? ' <span class="text-muted" title="' . s(get_string('sched_pinned', 'local_meetinghouse_transcript')) . '">*</span>'
            : '';
    };
    $editable = $canedit && $row->sittingid > 0;
    $n = (int)$row->sittingid;
    // The sittingdate is site-timezone midnight, so it is shown in that zone
    // rather than the viewer's, which could put it on the previous day.
    $weekday = $row->sittingdate
        ? '<span class="mh-sched-weekday">' . s(userdate((int)$row->sittingdate, '%a', $tz)) . '</span>' : '';

    echo '<tr class="' . implode(' ', $classes) . '">';
    if ($multicohort) {
        echo '<td>' . $row->cohortname . '</td>';
    }
    if ($editable) {
        echo '<td>' . $weekday . '<input form="schedform" type="date" name="sittingdate[' . $n . ']"'
            . ' class="form-control form-control-sm" value="'
            . ($row->sittingdate ? userdate((int)$row->sittingdate, '%Y-%m-%d', $tz, false) : '') . '">'
            . $pin('sittingdate') . '</td>';
    } else {
        echo '<td>' . $weekday . ($row->sittingdate
            ? userdate((int)$row->sittingdate, get_string('strftimedateshort'), $tz) : '') . '</td>';
    }
    echo '<td>' . format_string($row->groupname) . '</td>';
    echo '<td>' . s($row->examlabel)
        . ($row->examname !== '' ? '<div class="small text-muted">' . $row->examname . '</div>' : '') . '</td>';
    echo '<td>' . s($row->component) . '</td>';

    if ($editable) {
        echo '<td><select form="schedform" name="mode[' . $n . ']" class="form-select form-select-sm">';
        foreach (exam_schedule_engine::MODES as $mode) {
            $sel = ($row->mode === $mode) ? ' selected' : '';
            echo '<option value="' . $mode . '"' . $sel . '>' . get_string('sched_mode_' . $mode, $component) . '</option>';
        }
        echo '</select>' . $pin('mode') . '</td>';
    } else {
        $modekey = 'sched_mode_' . $row->mode;
        echo '<td>' . (get_string_manager()->string_exists($modekey, $component)
            ? get_string($modekey, $component) : s($row->mode)) . '</td>';
    }
    echo '<td>' . s((string)$row->content) . '</td>';

    if ($editable) {
        echo '<td><input form="schedform" type="time" name="starttime[' . $n . ']"'
            . ' class="form-control form-control-sm" value="' . s($time) . '">' . $pin('starttime') . '</td>';
        echo '<td><input form="schedform" type="number" name="duration[' . $n . ']" min="0" max="600"'
            . ' class="form-control form-control-sm" value="' . (int)$row->duration . '">'
            . ($row->perstudent ? ' ' . get_string('sched_each', $component) : '') . $pin('duration') . '</td>';
        echo '<td><select form="schedform" name="roomid[' . $n . ']" class="form-select form-select-sm">';
        echo '<option value="0">' . get_string('sched_room_none', $component) . '</option>';
        $openbuilding = null;
        foreach ($pickrooms as $room) {
            $building = trim((string)$room->building);
            if ($building !== $openbuilding) {
                if ($openbuilding !== null) {
                    echo '</optgroup>';
                }
                echo '<optgroup label="' . s($building !== '' ? $building : get_string('sched_nobuilding', $component)) . '">';
                $openbuilding = $building;
            }
            $label = exam_schedule_engine::room_label($room);
            if ($room->roomtype === 'lab') {
                $label .= ' ' . get_string('sched_roomtype_lab', $component);
            }
            if ($room->capacity) {
                $label .= ', ' . (int)$room->capacity . ' ' . get_string('sched_seats', $component);
            }
            $sel = ((int)$row->roomid === (int)$room->id) ? ' selected' : '';
            echo '<option value="' . (int)$room->id . '"' . $sel . '>' . s($label) . '</option>';
        }
        if ($openbuilding !== null) {
            echo '</optgroup>';
        }
        // A room the list leaves out (a mock building, a room marked other,
        // a room of another school that a site admin set) stays selected, so
        // saving the table does not clear it.
        if ($row->roomid && !isset($pickrooms[(int)$row->roomid])) {
            $stored = $DB->get_manager()->table_exists('local_meetinghouse_hub_rooms')
                ? $DB->get_field('local_meetinghouse_hub_rooms', 'name', ['id' => $row->roomid]) : false;
            echo '<option value="' . (int)$row->roomid . '" selected>'
                . s(get_string('sched_room_unlisted', $component, $stored !== false ? $stored : $row->roomid))
                . '</option>';
        }
        echo '</select>';
        echo '<input form="schedform" type="text" name="roomname[' . $n . ']" maxlength="100"'
            . ' class="form-control form-control-sm mt-1" placeholder="' . s(get_string('sched_room_other', $component))
            . '" value="' . s((string)$row->roomname) . '">';
        if ($seatwarning) {
            echo '<div class="small text-danger">' . s($seatwarning) . '</div>';
        }
        echo $pin('roomid') . $pin('roomname') . '</td>';
    } else {
        $length = $row->duration === null ? ''
            : get_string('sched_minutes', $component, (int)$row->duration)
                . ($row->perstudent ? ' ' . get_string('sched_each', $component) : '');
        $location = (string)$row->roomname;
        if ($row->roomid && isset($rooms[$row->roomid])) {
            $location = exam_schedule_engine::room_label($rooms[$row->roomid]);
        } else if ($row->roomid && $DB->get_manager()->table_exists('local_meetinghouse_hub_rooms')) {
            // A room the list leaves out is still where the sitting is.
            $location = (string)($DB->get_field('local_meetinghouse_hub_rooms', 'name', ['id' => $row->roomid]) ?: $location);
        }
        echo '<td>' . s($time) . '</td>';
        echo '<td>' . s($length) . '</td>';
        echo '<td>' . s($location) . ($seatwarning && $hasmanage
            ? '<div class="small text-danger d-print-none">' . s($seatwarning) . '</div>' : '') . '</td>';
    }

    echo '<td class="text-center">' . (int)$headcount . '</td>';
    echo '<td class="text-center">'
        . ($row->weight !== null ? format_float((float)$row->weight, 2, true, true) . '%' : '') . '</td>';

    if (!$showstaff) {
        echo '</tr>';
        continue;
    }
    foreach (['gradeentryid', 'gradecheckid'] as $field) {
        if ($editable) {
            echo '<td><select form="schedform" name="' . $field . '[' . $n . ']" class="form-select form-select-sm">';
            echo '<option value="0">' . get_string('choosedots') . '</option>';
            foreach ($faculty as $person) {
                $sel = ((int)$row->$field === (int)$person->id) ? ' selected' : '';
                echo '<option value="' . (int)$person->id . '"' . $sel . '>' . s(fullname($person)) . '</option>';
            }
            if ($row->$field && !isset($faculty[(int)$row->$field]) && isset($users[(int)$row->$field])) {
                echo '<option value="' . (int)$row->$field . '" selected>'
                    . s(fullname($users[(int)$row->$field])) . '</option>';
            }
            echo '</select>' . $pin($field) . '</td>';
        } else {
            echo '<td>' . ($row->$field && isset($users[$row->$field]) ? s(fullname($users[$row->$field])) : '') . '</td>';
        }
    }

    $assigned = [];
    foreach ($invigilators[$row->sittingid] ?? [] as $inv) {
        $assigned[(int)$inv->userid] = fullname($inv);
    }
    if ($editable) {
        echo '<td><input form="schedform" type="hidden" name="rendered[' . $n . ']" value="' . $n . '">';
        // Fingerprinted on the stored status: the table shows a row that left
        // the schedule as orphaned before the next regeneration stores it.
        $stored = clone $row;
        $stored->status = $row->dbstatus ?? $row->status;
        echo '<input form="schedform" type="hidden" name="rowsig[' . $n . ']" value="'
            . local_meetinghouse_transcript_exam_schedule_rowsig($stored, array_keys($assigned)) . '">';
        foreach ($assigned as $userid => $name) {
            echo '<div class="small text-nowrap"><label class="mb-0 fw-normal">'
                . '<input form="schedform" type="checkbox" class="form-check-input me-1 d-print-none"'
                . ' name="invig_' . $n . '[]" value="' . (int)$userid . '" checked>' . s($name) . '</label></div>';
        }
        echo $pin('invigilators');
        $available = [];
        foreach ($faculty as $person) {
            if (!isset($assigned[(int)$person->id])) {
                $available[(int)$person->id] = fullname($person);
            }
        }
        if ($available) {
            // Multi-pick, so several examiners for one oral session go on
            // in a single save.
            echo '<div class="d-print-none"><label class="small text-muted mb-0" for="invigadd' . $n . '">'
                . get_string('sched_add_invigilator', $component) . '</label>';
            echo '<select form="schedform" id="invigadd' . $n . '" name="invigadd_' . $n . '[]" multiple size="'
                . min(4, max(2, count($available))) . '" class="form-select form-select-sm">';
            foreach ($available as $userid => $name) {
                echo '<option value="' . $userid . '">' . s($name) . '</option>';
            }
            echo '</select></div>';
        }
        echo '</td>';
    } else {
        echo '<td class="small">' . s(implode(', ', $assigned)) . '</td>';
    }

    if ($canedit) {
        echo '<td class="d-print-none">';
        if ($editable && $row->status !== 'orphaned') {
            echo '<select form="schedform" name="status[' . $n . ']" class="form-select form-select-sm">';
            foreach (['draft', 'confirmed'] as $state) {
                $sel = ($row->status === $state) ? ' selected' : '';
                echo '<option value="' . $state . '"' . $sel . '>' . get_string('sched_status_' . $state, $component) . '</option>';
            }
            echo '</select>';
        } else {
            echo '<span class="badge text-bg-secondary">' . get_string('sched_status_' . $row->status, $component) . '</span>';
        }
        echo '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div>';

if ($canedit) {
    echo '<div class="mb-2 d-print-none d-flex gap-1">';
    echo '<button form="schedform" name="action" value="saveall" class="btn btn-primary btn-sm">'
        . get_string('sched_saveall', $component) . '</button>';
    echo '<button form="schedform" name="action" value="confirmall" class="btn btn-success btn-sm">'
        . get_string('sched_confirmall', $component) . '</button>';
    echo '</div>';
    // Last field of the table's form: PHP drops whatever comes after its
    // input limit, so a post without it was cut short and is not saved.
    echo '<input form="schedform" type="hidden" name="formcomplete" value="1">';
    echo '<p class="small text-muted d-print-none">' . get_string('sched_legend', $component) . '</p>';
    echo '<p class="small text-muted d-print-none">' . get_string('sched_pinnedlegend', $component) . '</p>';
}

echo $OUTPUT->footer();
