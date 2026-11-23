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
 * Admin tool: flag quizzes as exams for the exam review report system.
 *
 * Lists the quizzes of the viewer's school (site admins: every quiz) with
 * course, attempt count, and latest-attempt date, with a tickbox column.
 * Submitting the form
 * upserts/deletes rows in local_meetinghouse_transcript_examrev_flagged. Quizzes
 * with attempts go to the top so legacy bulk-tagging is fast.
 *
 * Filters:
 *   - text search on quiz or course name
 *   - "with finished attempts only" toggle (default on)
 *   - course category dropdown
 *
 * Restricted to admins. Coordinators are not given write access -
 * deciding what counts as an exam is an admin/program-design decision.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:viewexamreview_admin', $syscontext);

$search       = optional_param('q', '', PARAM_TEXT);
$withattempts = optional_param('attempted', 1, PARAM_INT);
$catid        = optional_param('catid', 0, PARAM_INT);

$baseurl = new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php', [
    'q'         => $search,
    'attempted' => $withattempts,
    'catid'     => $catid,
]);

$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examrev_flag_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_flag_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// Save action.
if (data_submitted() && confirm_sesskey()) {
    $flagged = optional_param_array('flag', [], PARAM_INT);
    $allquizids = optional_param_array('quizids', [], PARAM_INT);
    $now = time();
    $added = 0;
    $removed = 0;

    foreach ($allquizids as $quizid) {
        $quizid = (int) $quizid;
        if (!school_scope::owns_course((int) $DB->get_field('quiz', 'course', ['id' => $quizid]))) {
            continue;
        }
        $iflagged = !empty($flagged[$quizid]);
        $exists = $DB->record_exists(
            'local_meetinghouse_transcript_examrev_flagged',
            ['quizid' => $quizid]
        );
        if ($iflagged && !$exists) {
            $DB->insert_record('local_meetinghouse_transcript_examrev_flagged', (object) [
                'quizid'      => $quizid,
                'flaggedby'   => $USER->id,
                'timeflagged' => $now,
            ]);
            $added++;
        } else if (!$iflagged && $exists) {
            $DB->delete_records(
                'local_meetinghouse_transcript_examrev_flagged',
                ['quizid' => $quizid]
            );
            \local_meetinghouse_transcript\examreview\aggregator::purge_quiz($quizid);
            $removed++;
        }
    }

    redirect(
        $baseurl,
        get_string(
            'examrev_flag_saved',
            'local_meetinghouse_transcript',
            (object) ['added' => $added, 'removed' => $removed]
        ),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('examrev_flag_title', 'local_meetinghouse_transcript'));

echo '<p class="text-muted">'
    . get_string('examrev_flag_intro', 'local_meetinghouse_transcript') . '</p>';

// Filter form.
echo '<form method="get" class="row g-2 align-items-end mb-3">';
echo '<div class="col-md-4"><label class="form-label">'
    . get_string('search') . '</label>';
echo '<input type="text" name="q" value="' . s($search)
    . '" class="form-control" placeholder="'
    . s(get_string('examrev_flag_search_ph', 'local_meetinghouse_transcript'))
    . '"></div>';

// Course category dropdown.
$cats = [0 => get_string('examrev_flag_allcats', 'local_meetinghouse_transcript')]
    + school_scope::course_categories();
echo '<div class="col-md-3"><label class="form-label">'
    . get_string('category') . '</label>';
echo html_writer::select(
    $cats,
    'catid',
    $catid,
    false,
    ['class' => 'form-select']
);
echo '</div>';

echo '<div class="col-md-3 form-check mt-3">';
echo '<input type="hidden" name="attempted" value="0">';
echo '<input type="checkbox"'
    . ' class="form-check-input" name="attempted" value="1" id="id_attempted"'
    . ($withattempts ? ' checked' : '') . '>';
echo '<label class="form-check-label" for="id_attempted">'
    . s(get_string('examrev_flag_with_attempts', 'local_meetinghouse_transcript'))
    . '</label></div>';

echo '<div class="col-md-2"><button type="submit" class="btn btn-primary">'
    . get_string('search') . '</button></div>';
echo '</form>';

// Build the quiz list.
$where = ['1=1'];
$params = [];
[$coursesql, $courseparams] = school_scope::course_in_sql('q.course', 'flagc');
if ($coursesql !== '') {
    $where[] = $coursesql;
    $params += $courseparams;
}
if ($search !== '') {
    $where[] = '(' . $DB->sql_like('q.name', ':qsearch', false) . ' OR '
        . $DB->sql_like('c.fullname', ':csearch', false) . ')';
    $params['qsearch'] = '%' . $DB->sql_like_escape($search) . '%';
    $params['csearch'] = '%' . $DB->sql_like_escape($search) . '%';
}
if ($catid > 0) {
    $where[] = 'c.category = :catid';
    $params['catid'] = $catid;
}
$wheresql = implode(' AND ', $where);

$having = '';
if ($withattempts) {
    // PostgreSQL does not accept a SELECT alias in HAVING.
    $having = ' HAVING COUNT(qa.id) > 0';
}

$sql = "SELECT q.id, q.name AS quizname, c.id AS courseid, c.fullname AS coursename,
               c.shortname AS courseshort,
               COUNT(qa.id) AS attempts,
               MAX(qa.timefinish) AS lastfinish,
               CASE WHEN f.id IS NOT NULL THEN 1 ELSE 0 END AS flagged
          FROM {quiz} q
          JOIN {course} c ON c.id = q.course
     LEFT JOIN {quiz_attempts} qa ON qa.quiz = q.id AND qa.state = 'finished'
     LEFT JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
         WHERE $wheresql
      GROUP BY q.id, q.name, c.id, c.fullname, c.shortname, f.id
        $having
      ORDER BY (CASE WHEN f.id IS NOT NULL THEN 0 ELSE 1 END),
               COUNT(qa.id) DESC, c.fullname ASC, q.name ASC";

$rows = $DB->get_records_sql($sql, $params);

if (empty($rows)) {
    echo '<p class="text-muted">'
        . get_string('examrev_flag_none', 'local_meetinghouse_transcript') . '</p>';
} else {
    echo '<form method="post">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';

    $flaggedcount = 0;
    foreach ($rows as $r) {
        if ($r->flagged) {
            $flaggedcount++;
        }
    }
    echo '<div class="alert alert-info mb-2">'
        . get_string('examrev_flag_summary', 'local_meetinghouse_transcript', (object) [
            'flagged' => $flaggedcount,
            'total'   => count($rows),
        ]) . '</div>';

    echo '<table class="table table-sm table-hover">';
    echo '<thead><tr>';
    echo '<th style="width: 60px;">'
        . get_string('examrev_flag_col_isexam', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('modulename', 'quiz') . '</th>';
    echo '<th>' . get_string('course') . '</th>';
    echo '<th class="text-end">'
        . get_string('examrev_flag_col_attempts', 'local_meetinghouse_transcript') . '</th>';
    echo '<th>' . get_string('examrev_flag_col_lastfinish', 'local_meetinghouse_transcript')
        . '</th>';
    echo '</tr></thead><tbody>';

    foreach ($rows as $r) {
        echo '<input type="hidden" name="quizids[]" value="' . (int) $r->id . '">';
        echo '<tr' . ($r->flagged ? ' class="table-success"' : '') . '>';
        echo '<td><input type="checkbox" class="form-check-input" name="flag['
            . (int) $r->id . ']" value="1"' . ($r->flagged ? ' checked' : '')
            . '></td>';
        echo '<td>' . s($r->quizname) . '</td>';
        echo '<td><a href="' . (new moodle_url(
            '/course/view.php',
            ['id' => $r->courseid]
        ))->out(false) . '">'
            . s($r->coursename) . '</a> '
            . '<span class="text-muted">(' . s($r->courseshort) . ')</span></td>';
        echo '<td class="text-end">' . (int) $r->attempts . '</td>';
        echo '<td>' . ($r->lastfinish
            ? userdate($r->lastfinish, get_string('strftimedate', 'core_langconfig'))
            : '<span class="text-muted">-</span>') . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';

    echo '<button type="submit" class="btn btn-primary">'
        . get_string('savechanges') . '</button>';
    echo '</form>';
}

echo $OUTPUT->footer();
