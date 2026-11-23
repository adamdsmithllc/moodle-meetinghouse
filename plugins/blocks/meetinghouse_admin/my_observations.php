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
 * Teacher view of their own classroom observations.
 *
 * Read-only  -  teachers can see results, not edit.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/my_observations.php'));
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('myobs_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('myobs_heading', 'block_meetinghouse_admin'));

$userid = $USER->id;
$obsid = optional_param('obsid', 0, PARAM_INT);

$ratinglabels = \block_meetinghouse_admin\observation_checklist::rating_labels();

echo $OUTPUT->header();

// Show single observation detail if obsid is set.
if ($obsid) {
    $obs = $DB->get_record_sql(
        "SELECT o.*, u.firstname AS observerfn, u.lastname AS observerln,
                c.shortname AS courseshortname
           FROM {block_meetinghouse_admin_observations} o
      LEFT JOIN {user} u ON u.id = o.observerid
      LEFT JOIN {course} c ON c.id = o.courseid
          WHERE o.id = :id AND o.teacherid = :tid",
        ['id' => $obsid, 'tid' => $userid]
    );
    if (!$obs) {
        echo $OUTPUT->notification(
            get_string('myobs_notfound', 'block_meetinghouse_admin'),
            \core\output\notification::NOTIFY_ERROR
        );
        echo '<a href="' . $PAGE->url->out(false) . '" class="btn btn-secondary">' . get_string('back') . '</a>';
        echo $OUTPUT->footer();
        exit;
    }

    echo '<a href="' . $PAGE->url->out(false) . '" class="btn btn-sm btn-link mb-2">&larr; '
        . get_string('myobs_back_list', 'block_meetinghouse_admin') . '</a>';

    echo '<div class="card mb-3"><div class="card-body">';
    echo '<dl class="row mb-0">';
    echo '<dt class="col-sm-3">' . get_string('date') . '</dt><dd class="col-sm-9">'
        . userdate($obs->observation_date, '%Y-%m-%d') . '</dd>';
    echo '<dt class="col-sm-3">' . get_string('obs_observer', 'block_meetinghouse_admin') . '</dt><dd class="col-sm-9">'
        . s(trim(($obs->observerfn ?? '') . ' ' . ($obs->observerln ?? ''))) . '</dd>';
    if ($obs->courseshortname) {
        echo '<dt class="col-sm-3">' . get_string('course') . '</dt><dd class="col-sm-9">'
            . s($obs->courseshortname) . '</dd>';
    }
    if ($obs->group_name) {
        echo '<dt class="col-sm-3">' . get_string('group') . '</dt><dd class="col-sm-9">' . s($obs->group_name) . '</dd>';
    }
    if ($obs->book || $obs->unit) {
        echo '<dt class="col-sm-3">' . get_string('obs_book_unit', 'block_meetinghouse_admin') . '</dt><dd class="col-sm-9">'
            . s(trim($obs->book . ' ' . $obs->unit)) . '</dd>';
    }
    if ($obs->lesson_topic) {
        echo '<dt class="col-sm-3">' . get_string('obs_lesson_topic', 'block_meetinghouse_admin') . '</dt><dd class="col-sm-9">'
            . s($obs->lesson_topic) . '</dd>';
    }
    if ($obs->overall_rating) {
        $rl = $ratinglabels[$obs->overall_rating] ?? '-';
        echo '<dt class="col-sm-3">' . get_string('obs_overall_rating', 'block_meetinghouse_admin')
            . '</dt><dd class="col-sm-9"><strong>'
            . get_string(
                'obs_rating_with_label',
                'block_meetinghouse_admin',
                ['rating' => (int) $obs->overall_rating, 'label' => s($rl)]
            )
            . '</strong></dd>';
    }
    echo '</dl>';
    echo '</div></div>';

    if ($obs->strengths) {
        echo '<h4>' . get_string('obs_strengths', 'block_meetinghouse_admin') . '</h4><div class="mb-3">'
            . format_text($obs->strengths, FORMAT_PLAIN) . '</div>';
    }
    if ($obs->areas_for_improvement) {
        echo '<h4>' . get_string('obs_areas', 'block_meetinghouse_admin') . '</h4><div class="mb-3">'
            . format_text($obs->areas_for_improvement, FORMAT_PLAIN) . '</div>';
    }
    if ($obs->action_items) {
        echo '<h4>' . get_string('obs_action_items', 'block_meetinghouse_admin') . '</h4><div class="mb-3">'
            . format_text($obs->action_items, FORMAT_PLAIN) . '</div>';
    }

    echo $OUTPUT->footer();
    exit;
}

// List all observations for this teacher.
$observations = $DB->get_records_sql(
    "SELECT o.id, o.observation_date, o.overall_rating, o.lesson_topic, o.group_name,
            u.firstname AS observerfn, u.lastname AS observerln,
            c.shortname AS courseshortname
       FROM {block_meetinghouse_admin_observations} o
  LEFT JOIN {user} u ON u.id = o.observerid
  LEFT JOIN {course} c ON c.id = o.courseid
      WHERE o.teacherid = :tid
   ORDER BY o.observation_date DESC",
    ['tid' => $userid]
);

if (empty($observations)) {
    echo $OUTPUT->notification(
        get_string('myobs_none', 'block_meetinghouse_admin'),
        \core\output\notification::NOTIFY_INFO
    );
} else {
    echo '<table class="table table-sm table-striped">';
    echo '<thead><tr><th>' . get_string('date') . '</th><th>' . get_string('obs_observer', 'block_meetinghouse_admin') . '</th>'
        . '<th>' . get_string('course') . '</th><th>' . get_string('group') . '</th>'
        . '<th>' . get_string('obs_lesson_topic', 'block_meetinghouse_admin') . '</th><th>'
        . get_string('obs_rating', 'block_meetinghouse_admin') . '</th>'
        . '<th></th></tr></thead><tbody>';
    foreach ($observations as $o) {
        $detailurl = new moodle_url($PAGE->url, ['obsid' => $o->id]);
        $rl = $o->overall_rating ? get_string('obs_rating_of5', 'block_meetinghouse_admin', (int) $o->overall_rating) : '-';
        echo '<tr>';
        echo '<td>' . userdate($o->observation_date, '%Y-%m-%d') . '</td>';
        echo '<td>' . s(trim(($o->observerfn ?? '') . ' ' . ($o->observerln ?? ''))) . '</td>';
        echo '<td>' . s($o->courseshortname ?? '-') . '</td>';
        echo '<td>' . s($o->group_name ?? '-') . '</td>';
        echo '<td>' . s($o->lesson_topic ?? '-') . '</td>';
        echo '<td>' . $rl . '</td>';
        echo '<td><a href="' . $detailurl->out(false) . '" class="btn btn-sm btn-outline-primary">' . get_string('view')
            . '</a></td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
