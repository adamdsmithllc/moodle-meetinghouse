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
 * Student-tier exam review page.
 *
 * Lists the logged-in user's finished attempts on quizzes flagged as
 * exams, with a link to the per-exam student-tier report. The report
 * shows the user's own section and sub-skill performance plus generic
 * focus areas; it never shows correct answers, specific item references,
 * peer comparisons, class averages, rank, or psychometric commentary.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\report_renderer;
use local_meetinghouse_transcript\exam_quiz_manager;

require_login();

// No require_capability here. Students have the 'student' role at course
// context, not system context, so a system-context cap check would 403
// every legitimate user. Instead this page is gated by ownership: the
// data layer only ever returns rows where userid = $USER->id, so a
// student cannot see another student's data even if they tried to.
// The viewexamreview_student capability is still declared in db/access.php
// so a future deployment that wanted to restrict by category, tenant, or
// custom role could prohibit it, but the default flow does not require it.

$quizid = optional_param('quizid', 0, PARAM_INT);

$baseurl = new moodle_url('/local/meetinghouse_transcript/student_exam_reviews.php');
$PAGE->set_url($baseurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('examrev_student_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_student_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

echo $OUTPUT->header();

if ($quizid > 0) {
    // Ownership check: only the student's own attempts on flagged exams.
    $hasattempt = $DB->record_exists_sql(
        "SELECT 1
           FROM {local_meetinghouse_transcript_examrev_flagged} f
           JOIN {local_meetinghouse_transcript_examrev_attempt} a
                ON a.quizid = f.quizid AND a.userid = :userid
          WHERE f.quizid = :quizid",
        ['quizid' => $quizid, 'userid' => $USER->id]
    );

    if ($hasattempt && !exam_quiz_manager::released_to_student($quizid, (int) $USER->id)) {
        echo $OUTPUT->notification(
            get_string('examrev_s_notreleased', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
        echo '<a href="' . $baseurl->out(false) . '">'
            . get_string('examrev_s_back', 'local_meetinghouse_transcript') . '</a>';
        echo $OUTPUT->footer();
        exit;
    }

    if (!$hasattempt) {
        echo $OUTPUT->notification(
            get_string('examrev_s_noattempt', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
        echo '<a href="' . $baseurl->out(false) . '">'
            . get_string('examrev_s_back', 'local_meetinghouse_transcript') . '</a>';
        echo $OUTPUT->footer();
        exit;
    }

    $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name', MUST_EXIST);
    echo $OUTPUT->heading(format_string($quiz->name), 3);

    $payload = report_renderer::student_payload($quizid, (int) $USER->id);
    if (empty($payload['ready'])) {
        echo $OUTPUT->notification(
            get_string('examrev_s_notready', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
    } else {
        echo $OUTPUT->render_from_template(
            'local_meetinghouse_transcript/examreview/student',
            $payload
        );
    }

    echo '<div class="mt-4"><a href="' . $baseurl->out(false) . '">'
        . get_string('examrev_s_back', 'local_meetinghouse_transcript') . '</a></div>';
} else {
    // List the user's finished attempts on flagged exams, by course.
    $sql = "SELECT a.id AS aid, a.quizid, a.totalscore, a.totalmax,
                   a.timecomputed,
                   q.name AS quizname,
                   c.id AS courseid, c.fullname AS coursename, c.shortname
              FROM {local_meetinghouse_transcript_examrev_attempt} a
              JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = a.quizid
              JOIN {quiz}   q ON q.id = a.quizid
              JOIN {course} c ON c.id = q.course
             WHERE a.userid = :userid
          ORDER BY c.fullname ASC, q.name ASC";
    $rows = $DB->get_records_sql($sql, ['userid' => $USER->id]);
    // An exam the student sat under a scheme not yet released is not theirs to review yet.
    $rows = array_filter($rows, fn($r) => exam_quiz_manager::released_to_student((int) $r->quizid, (int) $USER->id));

    if (empty($rows)) {
        echo '<p class="text-muted">'
            . get_string('examrev_s_none', 'local_meetinghouse_transcript') . '</p>';
    } else {
        $bycourse = [];
        foreach ($rows as $r) {
            $bycourse[$r->courseid] ??= ['name' => $r->coursename, 'rows' => []];
            $bycourse[$r->courseid]['rows'][] = $r;
        }
        foreach ($bycourse as $courseid => $info) {
            echo '<h4 class="mt-3">' . s($info['name']) . '</h4>';
            echo '<table class="table table-sm table-hover">';
            echo '<thead><tr>';
            echo '<th>' . get_string('modulename', 'quiz') . '</th>';
            echo '<th class="text-end">' . get_string(
                'examrev_s_yourscore',
                'local_meetinghouse_transcript'
            ) . '</th>';
            echo '<th></th>';
            echo '</tr></thead><tbody>';
            foreach ($info['rows'] as $r) {
                $url = new moodle_url($baseurl, ['quizid' => $r->quizid]);
                $pct = $r->totalmax > 0
                    ? round($r->totalscore / $r->totalmax * 100, 1) : 0;
                echo '<tr>';
                echo '<td>' . s($r->quizname) . '</td>';
                echo '<td class="text-end small">'
                    . number_format((float) $r->totalscore, 2) . ' / '
                    . number_format((float) $r->totalmax, 2)
                    . ' &nbsp; <span class="text-muted">'
                    . number_format($pct, 1) . '%</span></td>';
                echo '<td><a class="btn btn-sm btn-outline-primary" href="'
                    . $url->out(false) . '">'
                    . get_string('examrev_s_viewreport', 'local_meetinghouse_transcript')
                    . '</a></td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
    }
}

echo $OUTPUT->footer();
