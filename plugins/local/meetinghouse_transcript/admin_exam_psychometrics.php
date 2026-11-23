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
 * Admin-tier exam psychometrics report.
 *
 * The privileged tier - shows everything the lower three tiers withhold.
 * Split into a dashboard plus eight focused subpages:
 *
 *   landing      Test-level summary, score histogram, section overview
 *   items        Per-item facility / discrimination / timing / flags
 *   distractors  Per-option selection, dead/reverse distractor flags
 *   timing       Per-item time, position facility, rushers/strugglers
 *   subscales    Per-section reliability and inter-section correlations
 *   bank         Classical vs IRT difficulty (mod_catquiz integration)
 *   cohorts      Cross-administration drift across cohorts
 *   cutscore     Pass rate + borderline pool at a configurable cut
 *   aberrant     Person-fit (Guttman-error) outlier students
 *
 * Surfaced under Site admin -> Reports. Restricted to manager archetype
 * via local/transcript:viewexamreview_admin.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\report_renderer;
use local_meetinghouse_transcript\examreview\commentary;
use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:viewexamreview_admin', $syscontext);

$quizid = optional_param('quizid', 0, PARAM_INT);
$view = optional_param('view', 'landing', PARAM_ALPHA);
$cutpct = optional_param('cutpct', 60, PARAM_INT);
$gencommentary = optional_param('gencommentary', 0, PARAM_INT);

if ($quizid > 0 && !school_scope::owns_course((int) $DB->get_field('quiz', 'course', ['id' => $quizid]))) {
    throw new moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_view_exam_report', 'local_meetinghouse_transcript')
    );
}

$validviews = ['landing', 'items', 'distractors', 'timing', 'subscales',
    'bank', 'cohorts', 'cutscore', 'aberrant'];
if (!in_array($view, $validviews, true)) {
    $view = 'landing';
}

$baseurl = new moodle_url('/local/meetinghouse_transcript/admin_exam_psychometrics.php');
$pageurl = new moodle_url($baseurl, $quizid > 0
    ? ['quizid' => $quizid, 'view' => $view]
    : []);
$PAGE->set_url($pageurl);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examrev_admin_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_admin_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// Handle commentary generation before rendering. The commentscope
// parameter tells us which view's summary is being generated; that
// scope is also the cache key. Default to scope='admin' (the Items
// view) when not supplied for backward compatibility.
if ($quizid > 0 && $gencommentary && confirm_sesskey()) {
    $commentscope = optional_param('commentscope', 'admin', PARAM_ALPHAEXT);
    $commentid    = optional_param('commentid', 0, PARAM_INT);

    $allowed = ['admin', 'admin_landing', 'admin_distractors',
        'admin_timing', 'admin_subscales', 'admin_bank',
        'admin_cohorts', 'admin_cutscore', 'admin_aberrant'];
    if (!in_array($commentscope, $allowed, true)) {
        $commentscope = 'admin';
    }

    // Map the scope back to the corresponding view for the redirect.
    $scopetoview = [
        'admin'             => 'items',
        'admin_landing'     => 'landing',
        'admin_distractors' => 'distractors',
        'admin_timing'      => 'timing',
        'admin_subscales'   => 'subscales',
        'admin_bank'        => 'bank',
        'admin_cohorts'     => 'cohorts',
        'admin_cutscore'    => 'cutscore',
        'admin_aberrant'    => 'aberrant',
    ];
    $redirectview = $scopetoview[$commentscope] ?? 'items';

    $body = commentary::generate(
        $quizid,
        $commentscope,
        $commentid,
        commentary::TIER_ADMIN
    );
    $redirectparams = ['quizid' => $quizid, 'view' => $redirectview];
    if ($redirectview === 'cutscore' && $commentid > 0) {
        $redirectparams['cutpct'] = $commentid;
    }
    $redirect = new moodle_url($baseurl, $redirectparams);
    if ($body !== null) {
        redirect(
            $redirect,
            get_string('examrev_admin_gen_ok', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        $reason = commentary::get_last_error();
        $msg = get_string('examrev_admin_gen_fail', 'local_meetinghouse_transcript');
        if (!empty($reason)) {
            $msg .= ' ' . get_string('examrev_admin_gen_reason', 'local_meetinghouse_transcript', s($reason));
        }
        redirect(
            $redirect,
            $msg,
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

echo $OUTPUT->header();

if ($quizid > 0) {
    $quiz = $DB->get_record('quiz', ['id' => $quizid], 'id, name', MUST_EXIST);
    echo $OUTPUT->heading(format_string($quiz->name, true, ['context' => $syscontext]), 3);

    // Tab navigation strip - rendered above every subpage.
    $nav = report_renderer::admin_nav_payload($quizid, $view);
    echo $OUTPUT->render_from_template(
        'local_meetinghouse_transcript/examreview/admin_nav',
        $nav
    );

    // Route to the correct payload + template based on the view param.
    $template = null;
    $payload = null;

    switch ($view) {
        case 'landing':
            $payload = report_renderer::admin_landing_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_landing';
            break;
        case 'distractors':
            $payload = report_renderer::admin_distractors_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_distractors';
            break;
        case 'timing':
            $payload = report_renderer::admin_timing_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_timing';
            break;
        case 'subscales':
            $payload = report_renderer::admin_subscales_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_subscales';
            break;
        case 'bank':
            $payload = report_renderer::admin_bank_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_bank';
            break;
        case 'cohorts':
            $payload = report_renderer::admin_cohorts_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_cohorts';
            break;
        case 'cutscore':
            $payload = report_renderer::admin_cutscore_payload(
                $quizid,
                (float) $cutpct
            );
            $payload['cut_form_url'] = $baseurl->out(false);
            $payload['cut_form_quizid'] = $quizid;
            $template = 'local_meetinghouse_transcript/examreview/admin_cutscore';
            break;
        case 'aberrant':
            $payload = report_renderer::admin_aberrant_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin_aberrant';
            break;
        case 'items':
        default:
            $payload = report_renderer::admin_items_payload($quizid);
            $template = 'local_meetinghouse_transcript/examreview/admin';
            break;
    }

    if (empty($payload['ready'])) {
        echo $OUTPUT->notification(
            get_string('examrev_admin_notready', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
    } else {
        echo $OUTPUT->render_from_template($template, $payload);
    }

    echo '<div class="mt-4"><a href="' . $baseurl->out(false) . '">'
        . get_string('examrev_admin_back', 'local_meetinghouse_transcript') . '</a></div>';
} else {
    // Index: list the flagged exams of the viewer's school, with attempts.
    [$coursesql, $courseparams] = school_scope::course_in_sql('q.course', 'psyc');
    $coursewhere = $coursesql === '' ? '' : "WHERE $coursesql";
    $rows = $DB->get_records_sql("
        SELECT q.id, q.name, c.fullname AS coursename,
               (SELECT COUNT(*) FROM {local_meetinghouse_transcript_examrev_attempt} a
                 WHERE a.quizid = q.id) AS n_attempts
          FROM {quiz} q
          JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
          JOIN {course} c ON c.id = q.course
          $coursewhere
      ORDER BY c.fullname ASC, q.name ASC", $courseparams);

    if (empty($rows)) {
        echo '<p class="text-muted">'
            . get_string('examrev_admin_noflagged', 'local_meetinghouse_transcript')
            . ' <a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/examrev_flag_quizzes.php'
            ))->out(false)
            . '">' . get_string('examrev_admin_flagcta', 'local_meetinghouse_transcript')
            . '</a></p>';
    } else {
        echo '<p class="text-muted">'
            . get_string('examrev_admin_intro', 'local_meetinghouse_transcript')
            . '</p>';
        echo '<table class="table table-sm table-hover">';
        echo '<thead><tr>';
        echo '<th>' . get_string('modulename', 'quiz') . '</th>';
        echo '<th>' . get_string('course') . '</th>';
        echo '<th class="text-end">' . get_string(
            'examrev_admin_attempts',
            'local_meetinghouse_transcript'
        ) . '</th>';
        echo '<th></th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $url = new moodle_url(
                $baseurl,
                ['quizid' => $r->id, 'view' => 'landing']
            );
            echo '<tr>';
            echo '<td>' . s($r->name) . '</td>';
            echo '<td class="text-muted small">' . s($r->coursename) . '</td>';
            echo '<td class="text-end">' . (int) $r->n_attempts . '</td>';
            echo '<td><a class="btn btn-sm btn-outline-primary" href="'
                . $url->out(false) . '">'
                . get_string('examrev_admin_view', 'local_meetinghouse_transcript')
                . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }
}

echo $OUTPUT->footer();
