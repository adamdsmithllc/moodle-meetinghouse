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
 * Class Observation - structured form matching the Faculty Observation Form.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();

access::require_can(access::OBSERVE);

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/observation.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('obs_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('obs_title', 'block_meetinghouse_admin'));

school::stop_if_no_school();

$periodid = optional_param('periodid', 0, PARAM_INT);
$teacherid = optional_param('teacherid', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$obsid = optional_param('obsid', 0, PARAM_INT);

$checklist = \block_meetinghouse_admin\observation_checklist::get_structure();
$notesections = \block_meetinghouse_admin\observation_checklist::get_note_sections();
$ratinglabels = \block_meetinghouse_admin\observation_checklist::rating_labels();
$datefmt = get_string('strftimedatemonthabbr', 'langconfig');

// Handle save.
if ($action === 'save' && confirm_sesskey()) {
    $record = new stdClass();
    $record->periodid = required_param('periodid', PARAM_INT);
    $record->teacherid = required_param('teacherid', PARAM_INT);
    $record->observation_date = strtotime(required_param('observation_date', PARAM_TEXT));
    $record->observation_time = optional_param('observation_time', '', PARAM_TEXT);
    $record->courseid = optional_param('courseid', 0, PARAM_INT);
    $record->group_name = optional_param('group_name', '', PARAM_TEXT);
    $record->book = optional_param('book', '', PARAM_TEXT);
    $record->unit = optional_param('unit', '', PARAM_TEXT);
    $record->lesson_topic = optional_param('lesson_topic', '', PARAM_TEXT);
    $record->overall_rating = optional_param('overall_rating', 0, PARAM_INT);
    $record->timemodified = time();

    // Build structured checklist data.
    $data = [];
    foreach ($checklist as $secid => $sec) {
        foreach ($sec['items'] as $itemid => $item) {
            $key = $secid . '_' . $itemid;
            if ($item['type'] === 'yesno') {
                $data[$key] = [
                    'answer' => optional_param('check_' . $key, '', PARAM_TEXT),
                    'comment' => optional_param('comment_' . $key, '', PARAM_RAW),
                ];
            } else {
                $data[$key] = [
                    'comment' => optional_param('comment_' . $key, '', PARAM_RAW),
                ];
            }
        }
    }
    // Note sections.
    foreach ($notesections as $nkey => $nlabel) {
        $data[$nkey] = optional_param('note_' . $nkey, '', PARAM_RAW);
    }

    $record->observation_data = json_encode($data, JSON_UNESCAPED_UNICODE);

    // Keep legacy fields populated for backward compat.
    $record->strengths = $data['teacher_targets'] ?? '';
    $record->areas_for_improvement = '';
    $record->action_items = '';
    $record->notes = $data['overall_notes'] ?? '';

    $editid = optional_param('editid', 0, PARAM_INT);
    if (school::is_scoped()) {
        // Every id on the form is checked again here. The period, the teacher,
        // the observation being edited and the course must all be the school's
        // own; anything else is refused as if it did not exist.
        $okperiod = school::can_read_period(
            $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $record->periodid])
        );
        $okteacher = school::can_see_person((int) $record->teacherid);
        $okedit = true;
        if ($editid) {
            $current = $DB->get_record('block_meetinghouse_admin_observations', ['id' => $editid]);
            $okedit = school::can_see_observation($current);
        }
        $okcourse = !$record->courseid || $DB->record_exists_sql(
            "SELECT 1 FROM {enrol} e JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE e.courseid = :courseid AND ue.userid = :uid AND e.courseid <> :siteid",
            ['courseid' => $record->courseid, 'uid' => $record->teacherid, 'siteid' => SITEID]
        );
        if (!$okperiod || !$okteacher || !$okedit || !$okcourse) {
            \core\notification::error(get_string('obs_invalid_selection', 'block_meetinghouse_admin'));
            redirect(new moodle_url('/blocks/meetinghouse_admin/observation.php'));
        }
    }
    if ($editid) {
        // The observer is whoever sat in the class; an edit does not change that.
        $record->id = $editid;
        $DB->update_record('block_meetinghouse_admin_observations', $record);
        \core\notification::success(get_string('obs_updated', 'block_meetinghouse_admin'));
    } else {
        $record->observerid = $USER->id;
        $record->timecreated = time();
        $DB->insert_record('block_meetinghouse_admin_observations', $record);
        \core\notification::success(get_string('obs_recorded', 'block_meetinghouse_admin'));
    }

    redirect(new moodle_url('/blocks/meetinghouse_admin/observation.php', [
        'periodid' => $record->periodid,
        'teacherid' => $record->teacherid,
    ]));
}

if ($action === 'delete' && confirm_sesskey() && $obsid) {
    $obs = $DB->get_record('block_meetinghouse_admin_observations', ['id' => $obsid]);
    if (!school::can_see_observation($obs)) {
        $obs = false;
    }
    if ($obs) {
        $DB->delete_records('block_meetinghouse_admin_observations', ['id' => $obsid]);
        \core\notification::success(get_string('obs_deleted', 'block_meetinghouse_admin'));
        redirect(new moodle_url('/blocks/meetinghouse_admin/observation.php', [
            'periodid' => $obs->periodid,
            'teacherid' => $obs->teacherid,
        ]));
    }
}

echo $OUTPUT->header();

// Period + teacher selectors.
[$periodsql, $periodparams] = school::period_sql('cohortid');
$periods = $DB->get_records_select(
    'block_meetinghouse_admin_appraisal_periods',
    $periodsql,
    $periodparams,
    'academic_year DESC, period_start DESC'
);

echo '<div class="card mb-4"><div class="card-body">';
echo '<form method="get" class="row g-3 align-items-end">';
echo '<div class="col-md-4">';
echo '<label class="form-label fw-bold" for="mh-obs-period">' . get_string('appraisal_period', 'block_meetinghouse_admin')
    . '</label>';
echo '<select name="periodid" id="mh-obs-period" class="form-select">';
echo '<option value="">' . get_string('obs_select', 'block_meetinghouse_admin') . '</option>';
foreach ($periods as $p) {
    $sel = ($periodid == $p->id) ? ' selected' : '';
    $optionlabel = empty($p->academic_year) ? s($p->name) : get_string(
        'appraisal_period_option',
        'block_meetinghouse_admin',
        ['name' => s($p->name), 'year' => s($p->academic_year)]
    );
    echo '<option value="' . $p->id . '"' . $sel . '>' . $optionlabel . '</option>';
}
echo '</select></div>';

// Teacher dropdown from period's cohort.
if ($periodid) {
    $period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
    if (!school::can_read_period($period)) {
        $period = false;
    }
    if ($period && !empty($period->cohortid)) {
        $teachers = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname
               FROM {user} u
               JOIN {cohort_members} cm ON cm.userid = u.id
              WHERE cm.cohortid = :cid AND u.deleted = 0 AND u.suspended = 0
           ORDER BY u.lastname, u.firstname",
            ['cid' => $period->cohortid]
        );
    } else {
        [$teachersql, $teacherparams] = school::and_person('u.id', 'obt');
        $teachers = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.firstname, u.lastname
               FROM {user} u JOIN {role_assignments} ra ON ra.userid = u.id
               JOIN {role} r ON r.id = ra.roleid
              WHERE r.shortname IN ('teacher','editingteacher','pm_teacher')
                AND u.deleted = 0 AND u.suspended = 0{$teachersql}
           ORDER BY u.lastname, u.firstname",
            $teacherparams
        );
    }

    echo '<div class="col-md-4">';
    echo '<label class="form-label fw-bold" for="mh-obs-teacher">' . get_string('appraisal_teacher', 'block_meetinghouse_admin')
        . '</label>';
    echo '<select name="teacherid" id="mh-obs-teacher" class="form-select">';
    echo '<option value="">' . get_string('obs_select', 'block_meetinghouse_admin') . '</option>';
    foreach ($teachers as $t) {
        $sel = ($teacherid == $t->id) ? ' selected' : '';
        echo '<option value="' . $t->id . '"' . $sel . '>' . s($t->lastname . ', ' . $t->firstname) . '</option>';
    }
    echo '</select></div>';
}

echo '<div class="col-md-4"><button type="submit" class="btn btn-primary">' . get_string('obs_load', 'block_meetinghouse_admin')
    . '</button></div>';
echo '</form>';
echo '</div></div>';

if (!$periodid || !$teacherid) {
    echo '<p class="text-muted">' . get_string('obs_select_prompt', 'block_meetinghouse_admin') . '</p>';
    echo $OUTPUT->footer();
    exit;
}

$teacher = $DB->get_record('user', ['id' => $teacherid]);
$period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
if (!school::can_read_period($period) || ($teacher && !school::can_see_person((int) $teacher->id))) {
    $period = false;
}
if (!$teacher || !$period) {
    echo '<div class="alert alert-danger">' . get_string('obs_invalid_selection', 'block_meetinghouse_admin') . '</div>';
    echo $OUTPUT->footer();
    exit;
}

echo '<h4>' . get_string('obs_heading_for', 'block_meetinghouse_admin', s(fullname($teacher))) . '</h4>';
$periodlabel = empty($period->academic_year) ? s($period->name) : get_string(
    'appraisal_period_option',
    'block_meetinghouse_admin',
    ['name' => s($period->name), 'year' => s($period->academic_year)]
);
echo '<p class="text-muted">' . get_string('obs_period_line', 'block_meetinghouse_admin', $periodlabel) . '</p>';

// Load existing for edit.
$editobs = null;
$editdata = [];
$editid = optional_param('edit', 0, PARAM_INT);
if ($editid) {
    $editobs = $DB->get_record('block_meetinghouse_admin_observations', ['id' => $editid]);
    if (!school::can_see_observation($editobs)) {
        $editobs = false;
    }
    if ($editobs && !empty($editobs->observation_data)) {
        $editdata = json_decode($editobs->observation_data, true) ?: [];
    }
}

// Courses the teacher is in.
$teachercourses = $DB->get_records_sql(
    "SELECT DISTINCT c.id, c.shortname, c.fullname
       FROM {course} c JOIN {enrol} e ON e.courseid = c.id
       JOIN {user_enrolments} ue ON ue.enrolid = e.id
      WHERE ue.userid = :uid AND c.id != 1 ORDER BY c.shortname",
    ['uid' => $teacherid]
);

// Observation Form.
echo '<div class="card mb-4"><div class="card-body">';
echo '<h5>' . get_string($editobs ? 'obs_edit' : 'obs_new', 'block_meetinghouse_admin') . '</h5>';
echo '<form method="post" action="">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="save">';
echo '<input type="hidden" name="periodid" value="' . $periodid . '">';
echo '<input type="hidden" name="teacherid" value="' . $teacherid . '">';
if ($editobs) {
    echo '<input type="hidden" name="editid" value="' . $editobs->id . '">';
}

// Header fields.
echo '<div class="row mb-3">';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-date">' . get_string('date') . '</label>';
$dateval = $editobs ? date('Y-m-d', $editobs->observation_date) : date('Y-m-d');
echo '<input type="date" name="observation_date" id="mh-obs-date" class="form-control" required value="' . $dateval . '">';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-time">' . get_string('time') . '</label>';
echo '<input type="time" name="observation_time" id="mh-obs-time" class="form-control" value="'
    . s($editobs->observation_time ?? '') . '">';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-group">' . get_string('group') . '</label>';
echo '<input type="text" name="group_name" id="mh-obs-group" class="form-control" value="' . s($editobs->group_name ?? '') . '">';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-book">' . get_string('obs_book', 'block_meetinghouse_admin') . '</label>';
echo '<input type="text" name="book" id="mh-obs-book" class="form-control" placeholder="'
    . s(get_string('obs_book_placeholder', 'block_meetinghouse_admin')) . '" value="' . s($editobs->book ?? '') . '">';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-unit">' . get_string('obs_unit', 'block_meetinghouse_admin') . '</label>';
echo '<input type="text" name="unit" id="mh-obs-unit" class="form-control" value="' . s($editobs->unit ?? '') . '">';
echo '</div>';
echo '<div class="col-md-2">';
echo '<label class="form-label fw-bold" for="mh-obs-course">' . get_string('course') . '</label>';
echo '<select name="courseid" id="mh-obs-course" class="form-select">';
echo '<option value="0">--</option>';
foreach ($teachercourses as $tc) {
    $sel = ($editobs && $editobs->courseid == $tc->id) ? ' selected' : '';
    echo '<option value="' . $tc->id . '"' . $sel . '>' . s($tc->shortname) . '</option>';
}
echo '</select></div>';
echo '</div>';

// Checklist sections.
foreach ($checklist as $secid => $sec) {
    echo '<div class="card mb-3">';
    echo '<div class="card-header"><strong>' . s($sec['label']) . '</strong></div>';
    echo '<div class="card-body">';

    foreach ($sec['items'] as $itemid => $item) {
        $key = $secid . '_' . $itemid;
        $saved = $editdata[$key] ?? [];

        echo '<div class="mb-3 pb-2 border-bottom">';
        echo '<label class="form-label"><strong>' . s($item['label']) . '</strong></label>';

        if ($item['type'] === 'yesno') {
            $ans = $saved['answer'] ?? '';
            echo '<div class="row">';
            echo '<div class="col-md-3">';
            echo '<div class="form-check form-check-inline">';
            echo '<input class="form-check-input" type="radio" name="check_' . $key . '" value="yes"'
                . ($ans === 'yes' ? ' checked' : '') . '>';
            echo '<label class="form-check-label">' . get_string('yes') . '</label></div>';
            echo '<div class="form-check form-check-inline">';
            echo '<input class="form-check-input" type="radio" name="check_' . $key . '" value="no"'
                . ($ans === 'no' ? ' checked' : '') . '>';
            echo '<label class="form-check-label">' . get_string('no') . '</label></div>';
            echo '<div class="form-check form-check-inline">';
            echo '<input class="form-check-input" type="radio" name="check_' . $key . '" value="na"'
                . ($ans === 'na' ? ' checked' : '') . '>';
            echo '<label class="form-check-label">' . get_string('obs_answer_na', 'block_meetinghouse_admin') . '</label></div>';
            echo '</div>';
            echo '<div class="col-md-9">';
            echo '<input type="text" name="comment_' . $key . '" class="form-control form-control-sm" placeholder="'
                . s(get_string('obs_notes_placeholder', 'block_meetinghouse_admin')) . '" value="' . s($saved['comment'] ?? '')
                . '">';
            echo '</div>';
            echo '</div>';
        } else {
            // Free text observation.
            echo '<textarea name="comment_' . $key . '" class="form-control" rows="3">' . s($saved['comment'] ?? '')
                . '</textarea>';
        }

        echo '</div>';
    }

    echo '</div></div>';
}

// Note sections.
echo '<div class="card mb-3">';
echo '<div class="card-header"><strong>' . get_string('obs_class_notes', 'block_meetinghouse_admin') . '</strong></div>';
echo '<div class="card-body">';
foreach ($notesections as $nkey => $nlabel) {
    $nval = $editdata[$nkey] ?? '';
    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold">' . s($nlabel) . '</label>';
    echo '<textarea name="note_' . $nkey . '" class="form-control" rows="3">' . s($nval) . '</textarea>';
    echo '</div>';
}
echo '</div></div>';

// Overall rating.
echo '<div class="row mb-3">';
echo '<div class="col-md-4">';
echo '<label class="form-label fw-bold" for="mh-obs-rating">' . get_string('obs_overall_rating', 'block_meetinghouse_admin')
    . '</label>';
echo '<select name="overall_rating" id="mh-obs-rating" class="form-select">';
echo '<option value="0">' . get_string('obs_not_rated_option', 'block_meetinghouse_admin') . '</option>';
foreach ($ratinglabels as $val => $label) {
    $sel = ($editobs && $editobs->overall_rating == $val) ? ' selected' : '';
    echo '<option value="' . $val . '"' . $sel . '>'
        . get_string('obs_rating_option', 'block_meetinghouse_admin', ['value' => $val, 'label' => $label]) . '</option>';
}
echo '</select></div>';
echo '</div>';

echo '<button type="submit" class="btn btn-primary btn-lg">'
    . get_string($editobs ? 'obs_update_btn' : 'obs_save_btn', 'block_meetinghouse_admin') . '</button>';
if ($editobs) {
    echo ' <a href="' . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
            'periodid' => $periodid, 'teacherid' => $teacherid,
        ]))->out(false) . '" class="btn btn-secondary">' . get_string('cancel') . '</a>';
}
echo '</form>';
echo '</div></div>';

// Observation History.
$observations = $DB->get_records('block_meetinghouse_admin_observations', [
    'periodid' => $periodid,
    'teacherid' => $teacherid,
], 'observation_date DESC');

if ($observations) {
    echo '<h5>' . get_string('obs_history', 'block_meetinghouse_admin', count($observations)) . '</h5>';
    foreach ($observations as $obs) {
        $observer = $DB->get_record('user', ['id' => $obs->observerid]);
        $ratlabel = $ratinglabels[$obs->overall_rating] ?? get_string('obs_not_rated', 'block_meetinghouse_admin');

        echo '<div class="card mb-2">';
        echo '<div class="card-body py-2">';
        echo '<div class="d-flex justify-content-between">';
        echo '<div>';
        $obsdate = html_writer::tag('strong', userdate($obs->observation_date, $datefmt));
        echo empty($obs->observation_time) ? $obsdate
            : get_string('obs_date_time', 'block_meetinghouse_admin', ['date' => $obsdate, 'time' => s($obs->observation_time)]);
        if (!empty($obs->group_name)) {
            echo ' - ' . get_string('obs_group_label', 'block_meetinghouse_admin', s($obs->group_name));
        }
        if (!empty($obs->book)) {
            echo ' - ' . s($obs->book);
            if (!empty($obs->unit)) {
                echo ' ' . s($obs->unit);
            }
        }
        echo '<br><small class="text-muted">' . get_string('obs_observer_rating_line', 'block_meetinghouse_admin', [
            'observer' => $observer ? s(fullname($observer)) : '?',
            'rating' => $obs->overall_rating ?: '-',
            'label' => $ratlabel,
        ]) . '</small>';
        echo '</div>';
        echo '<div>';
        echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
                'periodid' => $periodid, 'teacherid' => $teacherid, 'edit' => $obs->id,
            ]))->out(false) . '" class="btn btn-sm btn-outline-primary me-1">' . get_string('edit') . '</a>';
        echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
                'action' => 'delete', 'obsid' => $obs->id, 'sesskey' => sesskey(),
            ]))->out(false) . '" class="btn btn-sm btn-outline-danger"'
            . \local_meetinghouse_core\confirm_modal::html(get_string('obs_confirm_delete', 'block_meetinghouse_admin'))
            . '>' . get_string('delete') . '</a>';
        echo '</div>';
        echo '</div>';
        echo '</div></div>';
    }
}

// Back link.
echo '<div class="mt-3">';
echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
        'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $teacherid,
    ]))->out(false) . '" class="btn btn-outline-secondary">' . get_string('obs_back_scorecard', 'block_meetinghouse_admin')
        . '</a>';
echo '</div>';

echo $OUTPUT->footer();
