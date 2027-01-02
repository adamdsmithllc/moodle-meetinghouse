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
 * Library of interface functions and constants for mod_mhattendance.
 *
 * @package    mod_mhattendance
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

// Feature support.

/**
 * Declare supported features.
 *
 * @param string $feature
 */
function mhattendance_supports(string $feature): bool|string|null {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
            return true;
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_SHOW_DESCRIPTION:
            return true;
        case FEATURE_GROUPS:
            return true;
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ADMINISTRATION;
        default:
            return null;
    }
}

/**
 * Return course module info for display in course listings.
 *
 * Required by core blocks like 'Recently accessed items' which
 * validate module metadata via web services.
 *
 * @param stdClass $coursemodule
 * @return cached_cm_info
 */
function mhattendance_get_coursemodule_info(stdClass $coursemodule): cached_cm_info {
    global $DB;

    $info = new cached_cm_info();

    $instance = $DB->get_record(
        'mhattendance',
        ['id' => $coursemodule->instance],
        'id, name, intro, introformat'
    );

    if ($instance) {
        if ($coursemodule->showdescription) {
            $info->content = format_module_intro('mhattendance', $instance, $coursemodule->id, false);
        }
        $info->name = $instance->name;
    }

    return $info;
}

// Instance lifecycle.

/**
 * Add a new instance.
 *
 * @param stdClass $data Form data.
 * @param mod_mhattendance_mod_form $mform
 * @return int New instance ID.
 */
function mhattendance_add_instance(stdClass $data, $mform = null): int {
    global $DB;

    $data->timecreated = time();
    $data->timemodified = time();

    // Encode days_of_week from checkboxes to comma string.
    if (isset($data->days) && is_array($data->days)) {
        $data->days_of_week = implode(',', array_keys(array_filter($data->days)));
    }

    $data->id = $DB->insert_record('mhattendance', $data);

    // Create session definitions from form data.
    mhattendance_save_sessions($data);

    // Set up gradebook item.
    mhattendance_grade_item_update($data);

    return $data->id;
}

/**
 * Update an existing instance.
 *
 * @param stdClass $data Form data.
 * @param mod_mhattendance_mod_form $mform
 * @return bool
 */
function mhattendance_update_instance(stdClass $data, $mform = null): bool {
    global $DB;

    $data->timemodified = time();
    $data->id = $data->instance;

    if (isset($data->days) && is_array($data->days)) {
        $data->days_of_week = implode(',', array_keys(array_filter($data->days)));
    }

    $DB->update_record('mhattendance', $data);

    // On a shared register the classes carry the dates and the times; only their teaching days are set here.
    if (\mod_mhattendance\shared_register::is_shared((int) $data->id)) {
        foreach (\mod_mhattendance\shared_register::rows((int) $data->id) as $row) {
            $days = $data->{'classdays_' . $row->id} ?? null;
            if (is_array($days) && array_filter($days)) {
                \mod_mhattendance\shared_register::save((object) [
                    'id' => $row->id,
                    'instanceid' => $row->instanceid,
                    'days_of_week' => implode(',', array_keys(array_filter($days))),
                ]);
            }
        }
    } else {
        // Recreate session definitions.
        $DB->delete_records('mhattendance_sessions', ['instanceid' => $data->id, 'regclassid' => 0]);
        mhattendance_save_sessions($data);
    }

    // New dates, days or sessions change what was possible, so every stored attendance grade changes.
    \mod_mhattendance\api::forget_instance((int) $data->id);
    mhattendance_update_grades($DB->get_record('mhattendance', ['id' => $data->id], '*', MUST_EXIST));

    return true;
}

/**
 * Delete an instance and all related data.
 *
 * @param int $id Instance ID.
 * @return bool
 */
function mhattendance_delete_instance(int $id): bool {
    global $CFG, $DB;

    $instance = $DB->get_record('mhattendance', ['id' => $id], 'id, course');
    if (!$instance) {
        return false;
    }

    // Without this the course keeps an orphan grade column for a register that no longer exists.
    require_once($CFG->libdir . '/gradelib.php');
    grade_update('mod/mhattendance', $instance->course, 'mod', 'mhattendance', $id, 0, null, ['deleted' => 1]);

    $DB->delete_records('mhattendance_records', ['instanceid' => $id]);
    $DB->delete_records('mhattendance_behaviors', ['instanceid' => $id]);
    $DB->delete_records('mhattendance_sessions', ['instanceid' => $id]);
    $DB->delete_records('mhattendance', ['id' => $id]);
    \mod_mhattendance\shared_register::instance_deleted($id);

    // A hub class pointing at this register would otherwise keep a dead id. The class then has no
    // register until one is made for it again.
    if ($DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
        $DB->set_field('local_meetinghouse_hub_classes', 'attendanceid', null, ['attendanceid' => $id]);
    }

    return true;
}

// Session helpers.

/**
 * Save session/period definitions from form data.
 *
 * @param stdClass $data
 */
function mhattendance_save_sessions(stdClass $data): void {
    global $DB;

    $numperiods = (int) ($data->sessions_per_day ?? 3);

    for ($i = 1; $i <= $numperiods; $i++) {
        $startfield = "session_{$i}_start";
        $endfield = "session_{$i}_end";

        $session = new stdClass();
        $session->instanceid = $data->id;
        $session->regclassid = 0;
        $session->sessionnumber = $i;
        $session->starttime = $data->$startfield ?? sprintf('%02d:00', 7 + $i);
        $session->endtime = $data->$endfield ?? sprintf('%02d:00', 8 + $i);

        $DB->insert_record('mhattendance_sessions', $session);
    }
}

// Gradebook integration.

/**
 * Create or update the grade item for this activity.
 *
 * Pushes attendance percentage to the gradebook.
 *
 * @param stdClass $instance Activity instance.
 * @param mixed $grades Optional grades to push.
 * @return int GRADE_UPDATE_OK or error.
 */
function mhattendance_grade_item_update(stdClass $instance, $grades = null): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $item = [
        'itemname' => clean_param($instance->name, PARAM_NOTAGS),
        'gradetype' => GRADE_TYPE_VALUE,
        'grademax' => 100,
        'grademin' => 0,
    ];

    if ($grades === 'reset') {
        $item['reset'] = true;
        $grades = null;
    }

    return grade_update(
        'mod/mhattendance',
        $instance->course,
        'mod',
        'mhattendance',
        $instance->id,
        0,
        $grades,
        $item
    );
}

/**
 * Update grades in the gradebook for one or all users. The grade of a program's shared register counts the
 * marks its classes have on registers of their own, so it follows a change on one of those.
 *
 * @param stdClass $instance
 * @param int $userid 0 = all users.
 */
function mhattendance_update_grades(stdClass $instance, int $userid = 0): void {
    global $DB;

    $users = [];
    if ($userid) {
        $users = [$userid];
    } else {
        // Get all users who have attendance records.
        $users = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {mhattendance_records} WHERE instanceid = :iid",
            ['iid' => $instance->id]
        );
    }

    if (\mod_mhattendance\shared_register::$carrygrades) {
        foreach (\mod_mhattendance\shared_register::counting($instance) as $sharedid) {
            $ids = array_filter($users, static fn($uid): bool => $DB->record_exists(
                'mhattendance_records',
                ['instanceid' => $sharedid, 'userid' => $uid]
            ));
            $shared = $ids ? $DB->get_record('mhattendance', ['id' => $sharedid]) : null;
            foreach ($shared ? $ids : [] as $uid) {
                mhattendance_update_grades($shared, (int) $uid);
            }
        }
    }

    if (empty($users)) {
        mhattendance_grade_item_update($instance);
        return;
    }

    $grades = [];
    foreach ($users as $uid) {
        $summary = \mod_mhattendance\api::get_attendance_summary($instance->id, $uid);
        $grade = new stdClass();
        $grade->userid = $uid;
        $grade->rawgrade = $summary->attendance_pct;
        $grade->dategraded = time();
        $grade->datesubmitted = time();
        $grades[$uid] = $grade;
    }

    mhattendance_grade_item_update($instance, $grades);
}

/**
 * Called by Moodle gradebook to get user grades.
 *
 * @param stdClass $instance
 * @param int $userid
 */
function mhattendance_get_user_grades(stdClass $instance, int $userid = 0): array {
    global $DB;

    $params = ['iid' => $instance->id];
    $userwhere = '';
    if ($userid) {
        $userwhere = ' AND userid = :uid';
        $params['uid'] = $userid;
    }

    $userids = $DB->get_fieldset_sql(
        "SELECT DISTINCT userid FROM {mhattendance_records}
          WHERE instanceid = :iid{$userwhere}",
        $params
    );

    $grades = [];
    foreach ($userids as $uid) {
        $summary = \mod_mhattendance\api::get_attendance_summary($instance->id, $uid);
        $grade = new stdClass();
        $grade->userid = $uid;
        $grade->rawgrade = $summary->attendance_pct;
        $grade->dategraded = time();
        $grades[$uid] = $grade;
    }

    return $grades;
}

// Calendar and Moodle hooks.

/**
 * Check if a date is a holiday for a course.
 *
 * Only the holidays, vacations and cancellations the suite's own calendar page made count: a site
 * event or an event somebody named "Holiday:" by hand used to cancel a day too.
 *
 * @param int $date Unix timestamp.
 * @param int $courseid
 * @return bool
 */
function mhattendance_is_holiday(int $date, int $courseid): bool {
    return isset(mhattendance_get_holiday_set($date, $date, $courseid)[usergetmidnight($date)]);
}

/**
 * Return a flip-set of midnight timestamps that count as holidays for
 * a course in [startdate, enddate]. Use this before any day-by-day loop
 * over a date range so the holiday lookup is one DB call instead of N.
 *
 * Each event in the range is exploded into per-day midnight stamps so
 * the caller can do `isset($holidays[$daystart])` in O(1) without
 * thinking about timeduration math.
 *
 * @param int $startdate Inclusive, any time of day.
 * @param int $enddate   Inclusive, any time of day.
 * @param int $courseid  Course context for the events; site events
 *                       (courseid = 0) are always included.
 * @param int $groupid   The register's group. A group holiday belongs to that class alone, so another
 *                       class sharing the course keeps its day. 0 = course-wide events only.
 * @return array<int,bool> Map of daystart timestamp => true.
 */
function mhattendance_get_holiday_set(int $startdate, int $enddate, int $courseid, int $groupid = 0): array {
    global $DB;

    if ($startdate <= 0 || $enddate <= 0 || $enddate < $startdate) {
        return [];
    }
    // Only the events the suite's calendar page made are holidays. It records each one in its own
    // table; without that table nothing on the site can have made one.
    if (!$DB->get_manager()->table_exists('block_meetinghouse_admin_holiday_events')) {
        return [];
    }

    $rangestart = usergetmidnight($startdate);
    $rangeend   = usergetmidnight($enddate) + DAYSECS - 1;

    $events = $DB->get_records_sql(
        "SELECT e.id, e.timestart, e.timeduration
           FROM {event} e
           JOIN {block_meetinghouse_admin_holiday_events} he ON he.eventid = e.id
          WHERE e.courseid = :courseid
            AND e.groupid IN (0, :groupid)
            AND e.timestart <= :rangeend
            AND (e.timestart + e.timeduration) >= :rangestart",
        [
            'courseid'   => $courseid,
            'groupid'    => $groupid,
            'rangestart' => $rangestart,
            'rangeend'   => $rangeend,
        ]
    );

    $set = [];
    foreach ($events as $e) {
        $estart = usergetmidnight((int) $e->timestart);
        $eend   = (int) $e->timestart + (int) $e->timeduration;
        if ($eend < $estart) {
            $eend = $estart; // Defensive: never walk backwards.
        }
        // Clip to the requested window so we don't loop over a year-long
        // event when the caller only cares about three months.
        $from = max($estart, $rangestart);
        $to   = min($eend, $rangeend);
        // Midnight to midnight, as the register's day walk does, so a vacation across a clock change still matches.
        for ($d = $from; $d <= $to; $d = usergetmidnight($d + DAYSECS + 3 * HOURSECS)) {
            $set[$d] = true;
        }
    }
    return $set;
}

/**
 * Render a labelled drop-down that reloads the page when its value changes.
 *
 * Core's single select carries the auto-submit and its own fallback button, so the pages need no
 * script of their own for it.
 *
 * @param moodle_url $url Page to reload, with every parameter to keep; the drop-down's own is dropped.
 * @param string $name Parameter the drop-down sets.
 * @param array $options value => label, labels already formatted.
 * @param mixed $selected Current value.
 * @param string $label
 * @param bool $disabled True shows the single choice without letting it change.
 * @return string HTML
 */
function mhattendance_auto_select(
    moodle_url $url,
    string $name,
    array $options,
    $selected,
    string $label,
    bool $disabled = false
): string {
    global $OUTPUT;

    $url = new moodle_url($url);
    $url->remove_params($name);

    $select = new single_select($url, $name, $options, $selected, null);
    $select->method = 'get';
    $select->set_label($label, ['class' => 'mb-0 me-2 fw-semibold']);
    $select->disabled = $disabled;
    $select->class = 'singleselect mhattendance-autoselect';

    return $OUTPUT->render($select);
}

/**
 * Render a group selector dropdown for teacher-facing pages.
 *
 * Outputs drop-downs that reload the current page via GET, preserving
 * extra URL parameters. Returns the groupid to use for filtering students.
 *
 * Behaviour:
 *   - If the teacher has only one available group (and cannot see all), the
 *     dropdown is rendered disabled and that group is returned.
 *   - If the teacher has no available groups in a course that has some, a
 *     notification is shown and api::NO_GROUP is returned, which
 *     get_students() reads as nobody. The cohort filter gets the same
 *     treatment when it leaves the teacher no group.
 *   - If the course has no groups at all, 0 is returned with no UI: the
 *     course is the class.
 *   - If the instance is locked to a specific group, the dropdown is skipped
 *     and that group is returned.
 *
 * @param int $instanceid mhattendance instance ID
 * @param moodle_url $baseurl current page URL (used for form action and to
 *                            preserve other params)
 * @param int $requestedgroupid groupid from the URL (0 = all)
 * @param array $extraparams extra hidden form fields to preserve
 * @return int the resolved groupid (0 = no group filter, api::NO_GROUP = nobody)
 */
function mhattendance_render_group_selector(
    int $instanceid,
    moodle_url $baseurl,
    int $requestedgroupid,
    array $extraparams = []
): int {
    global $USER, $OUTPUT;

    $instance = \mod_mhattendance\api::get_instance($instanceid);
    if (!$instance) {
        return 0;
    }

    // If the activity is locked to a single group, just use that  -  no UI.
    if (!empty($instance->groupid)) {
        return (int) $instance->groupid;
    }

    $available = \mod_mhattendance\api::get_available_groups($instanceid, $USER->id);
    $resolved  = \mod_mhattendance\api::resolve_group_selection(
        $instanceid,
        $USER->id,
        $requestedgroupid
    );
    // Decided the resolver's way, so the "All groups" option, the early
    // return below and the cohort filter cannot disagree with it.
    $canseeall = \mod_mhattendance\api::can_see_all_groups($instanceid, $USER->id);

    if (empty($available) && !$canseeall) {
        // A course with no groups at all is one class: nothing to pick, and
        // "not assigned to any group" would be wrong, so no UI and the whole
        // course, as the resolver also decides.
        if (!groups_get_all_groups((int) $instance->course)) {
            return 0;
        }
        // No group of their own in a course that has some, and no access-all:
        // tell the teacher clearly, and hand back nobody rather than 0, which
        // the roster readers take as every group in the course.
        echo $OUTPUT->notification(
            get_string('no_groups_assigned', 'mhattendance'),
            \core\output\notification::NOTIFY_WARNING
        );
        return \mod_mhattendance\api::NO_GROUP;
    }

    // Cohort filter: if there's more than one cohort with groups in this
    // course, show a cohort dropdown that narrows the group list.
    $cohortfilter = optional_param('cohort', 0, PARAM_INT);
    $cohorts = \mod_mhattendance\api::get_course_cohorts($instance->course);
    $groupcohorts = \mod_mhattendance\api::get_groups_by_cohort($instance->course);
    $showcohortdd = (count($cohorts) >= 2);

    // Apply cohort filter to the available groups list.
    if ($showcohortdd && $cohortfilter > 0) {
        $available = array_filter(
            $available,
            fn($unused, $gid) => ($groupcohorts[$gid] ?? 0) === $cohortfilter,
            ARRAY_FILTER_USE_BOTH
        );
        // The filter can drop the resolved group, or every group. Only a user
        // who may see all groups falls back to 0; anyone else gets the first
        // group left, or nobody, because 0 here put the whole shell in front
        // of a teacher who picked a cohort none of their groups belong to.
        // The form still renders so they can pick the cohort back.
        if ($resolved > 0 && !isset($available[$resolved])) {
            if (!empty($available)) {
                $resolved = (int) array_key_first($available);
            } else if ($canseeall) {
                $resolved = 0;
            } else {
                echo $OUTPUT->notification(
                    get_string('no_groups_assigned', 'mhattendance'),
                    \core\output\notification::NOTIFY_WARNING
                );
                $resolved = \mod_mhattendance\api::NO_GROUP;
            }
        }
    }

    // Build group options.
    $options = [];
    if ($canseeall) {
        $options[0] = get_string('allgroups', 'mhattendance');
    }
    $coursecontext = context_course::instance($instance->course);
    foreach ($available as $gid => $gname) {
        $options[$gid] = format_string($gname, true, ['context' => $coursecontext]);
    }

    // If only one real option and no access-all, show disabled dropdown.
    $onlyone = (count($options) === 1);

    // Each drop-down reloads the page with every other current choice kept.
    $url = new moodle_url($baseurl, $extraparams);
    $url->remove_params('groupid', 'cohort');

    echo html_writer::start_div('d-flex align-items-center gap-3 mb-3 flex-wrap');

    // Cohort dropdown (only when there are 2+ cohorts).
    if ($showcohortdd) {
        $cohortoptions = [0 => get_string('allcohorts', 'mhattendance')];
        foreach ($cohorts as $c) {
            $cohortoptions[(int) $c->id] = format_string($c->name, true, ['context' => $coursecontext]);
        }
        echo mhattendance_auto_select(
            new moodle_url($url, ['groupid' => $resolved]),
            'cohort',
            $cohortoptions,
            $cohortfilter,
            get_string('viewcohort', 'mhattendance')
        );
    }

    $groupurl = new moodle_url($url);
    if ($showcohortdd && $cohortfilter > 0) {
        $groupurl->param('cohort', $cohortfilter);
    }
    echo mhattendance_auto_select(
        $groupurl,
        'groupid',
        $options,
        $resolved,
        get_string('viewgroup', 'mhattendance'),
        $onlyone
    );

    echo html_writer::end_div();

    return $resolved;
}

/**
 * Get chronological per-session attendance records for one student, enriched
 * with session start/end times and the name of the teacher who took
 * attendance.
 *
 * @param int $instanceid Class attendance instance ID.
 * @param int $userid Student user ID.
 * @param int $from Optional start date (Unix timestamp, 0 = no lower bound).
 * @param int $to Optional end date (Unix timestamp, 0 = no upper bound).
 * @return array of row objects ordered by sessdate, sessionnumber.
 */
function mhattendance_get_session_rows(
    int $instanceid,
    int $userid,
    int $from = 0,
    int $to = 0
): array {
    global $DB;

    // On a shared register the list holds what its figure counts: the earlier registers of the program too.
    $shared = \mod_mhattendance\shared_register::is_shared($instanceid);
    $registerids = $shared ? \mod_mhattendance\shared_register::registers_on_record($instanceid) : [$instanceid];
    [$in, $params] = $DB->get_in_or_equal($registerids, SQL_PARAMS_NAMED, 'reg');
    $where = "a.instanceid $in AND a.userid = :uid";
    $params['uid'] = $userid;

    if ($from) {
        $where .= ' AND a.sessdate >= :from';
        $params['from'] = usergetmidnight($from);
    }
    if ($to) {
        $where .= ' AND a.sessdate <= :to';
        // Inclusive: include the entire "to" day.
        $params['to'] = usergetmidnight($to) + DAYSECS - 1;
    }

    $sql = "SELECT a.id, a.sessdate, a.sessionnumber, a.status, a.remarks,
                   a.finalized, a.takenby,
                   s.starttime, s.endtime,
                   " . $DB->sql_fullname('u.firstname', 'u.lastname') . " AS takenbyname,
                   a.instanceid, a.groupid
              FROM {mhattendance_records} a
         LEFT JOIN {mhattendance_sessions} s
                ON s.instanceid = a.instanceid
               AND s.sessionnumber = a.sessionnumber
               AND s.regclassid = 0
         LEFT JOIN {user} u ON u.id = a.takenby
             WHERE {$where}
          ORDER BY a.sessdate ASC, a.sessionnumber ASC";

    $rows = array_values($DB->get_records_sql($sql, $params));
    foreach ($rows as $row) {
        if ((int) $row->groupid && \mod_mhattendance\shared_register::is_shared((int) $row->instanceid)) {
            // The times of the class the mark was taken in, as they were that day.
            $stay = \mod_mhattendance\shared_register::row_on_day(
                (int) $row->instanceid,
                (int) $row->groupid,
                \mod_mhattendance\shared_register::day((int) $row->sessdate, (int) $row->takenby)
            );
            $times = array_column(
                $stay ? \mod_mhattendance\shared_register::sessions($stay) : [],
                null,
                'sessionnumber'
            )[$row->sessionnumber] ?? null;
            $row->starttime = $times->starttime ?? null;
            $row->endtime = $times->endtime ?? null;
        }
        unset($row->instanceid, $row->groupid);
    }
    return $rows;
}

/**
 * Map an absent percentage to its escalation band.
 *
 * Returns the CSS class to apply to the row (or cell). The bands are shares
 * of the site's absence limit (the absence_limit setting), so they move with
 * it. With the default limit of 10%:
 *
 *   < 1.5%        no band (no special highlight)
 *   1.5 - 2.99%   cab-band-track       (light green - tracking)
 *   3 - 4.99%     cab-band-watch       (yellow-green - heads up)
 *   5 - 6.99%     cab-band-concern     (lavender - half-way)
 *   7 - 9.99%     cab-band-intervene   (orange - intervention)
 *   10 - 14.99%   cab-band-limit       (red - at the limit)
 *   15+%          cab-band-over        (grey - well past the limit)
 *
 * @param float|null $absentpct The absent percentage (0-100). Null
 *                               returns an empty class.
 * @return string CSS class name, or empty string for "no band".
 */
function mhattendance_absent_band_class(?float $absentpct): string {
    if ($absentpct === null) {
        return '';
    }
    $limit = \mod_mhattendance\api::absence_limit();
    // Each band starts at this many hundredths of the limit.
    $bands = [
        150 => 'cab-band-over',
        100 => 'cab-band-limit',
        70 => 'cab-band-intervene',
        50 => 'cab-band-concern',
        30 => 'cab-band-watch',
        15 => 'cab-band-track',
    ];
    foreach ($bands as $share => $class) {
        if ($absentpct >= $limit * $share / 100) {
            return $class;
        }
    }
    return '';
}
