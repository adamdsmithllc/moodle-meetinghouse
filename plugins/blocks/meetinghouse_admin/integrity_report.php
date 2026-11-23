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
 * Placement test integrity report.
 *
 * Detailed analysis of a cohort's placement test attempts (the fixed-form
 * placement quiz and the CAT activities): timing per student and per
 * question, answer pattern detection, earlier exam mismatches, and
 * re-test recommendations.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;

require_login();
access::require_can(access::VIEWFORENSICS);

$component = 'block_meetinghouse_admin';

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/blocks/meetinghouse_admin/integrity_report.php');
$PAGE->set_title(get_string('link_integrity_report', $component));
$PAGE->set_heading(get_string('link_integrity_report', $component));
$PAGE->set_pagelayout('admin');

// The report reads one cohort at a time, so a school with no cohort has nothing here.
school::stop_if_empty();

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
// Another school's cohort reads like one that does not exist: no students, no name.
$cohortvisible = !school::is_scoped() || \local_meetinghouse_transcript\school_scope::can_see_cohort($cohortid);

// Utility functions.

/**
 * A duration in seconds as "12m 5s", or "45s" under a minute.
 *
 * @param int $seconds Duration
 * @return string
 */
function block_meetinghouse_admin_integrity_duration(int $seconds): string {
    if ($seconds < 60) {
        return get_string('integrity_duration_s', 'block_meetinghouse_admin', $seconds);
    }
    return get_string(
        'integrity_duration_ms',
        'block_meetinghouse_admin',
        (object) ['m' => floor($seconds / 60), 's' => $seconds % 60]
    );
}

/**
 * Get detailed per-question timing and answer data for a quiz attempt.
 *
 * @param int $userid Student user id
 * @param int $quizid Quiz id
 * @return object|null Null when there is no finished attempt
 */
function block_meetinghouse_admin_integrity_quiz_detail(int $userid, int $quizid): ?object {
    global $DB;
    $c = 'block_meetinghouse_admin';

    $attempt = $DB->get_record_sql(
        "SELECT qa.id, qa.uniqueid, qa.timestart, qa.timefinish, qa.sumgrades
           FROM {quiz_attempts} qa
          WHERE qa.quiz = :quizid AND qa.userid = :userid AND qa.state = :state
          ORDER BY qa.sumgrades DESC, qa.timestart DESC",
        ['quizid' => $quizid, 'userid' => $userid, 'state' => 'finished'],
        IGNORE_MULTIPLE
    );

    if (!$attempt || !$attempt->timefinish) {
        return null;
    }

    $detail = new stdClass();
    $detail->duration = (int) ($attempt->timefinish - $attempt->timestart);
    $detail->timestart = (int) $attempt->timestart;
    $detail->timefinish = (int) $attempt->timefinish;
    $detail->sumgrades = (float) $attempt->sumgrades;

    // Get per-question data: name, CEFR band, final state, answer choice,
    // timing. The final state is on the question's last step; the answer is
    // on the last step that carries one.
    $questions = $DB->get_records_sql(
        "SELECT qat.id AS qatid, qat.slot, q.name AS qname, qat.questionid,
                qasl.state AS final_state,
                qasd.value AS chosen_answer,
                (SELECT MIN(qas3.timecreated)
                   FROM {question_attempt_steps} qas3
                  WHERE qas3.questionattemptid = qat.id
                    AND qas3.sequencenumber > 0) AS first_action_time
           FROM {question_attempts} qat
           JOIN {question} q ON q.id = qat.questionid
      LEFT JOIN {question_attempt_steps} qasl ON qasl.questionattemptid = qat.id
                AND qasl.sequencenumber = (SELECT MAX(qas2.sequencenumber)
                                             FROM {question_attempt_steps} qas2
                                            WHERE qas2.questionattemptid = qat.id)
      LEFT JOIN {question_attempt_steps} qasa ON qasa.questionattemptid = qat.id
                AND qasa.sequencenumber = (SELECT MAX(qas4.sequencenumber)
                                             FROM {question_attempt_steps} qas4
                                             JOIN {question_attempt_step_data} qasd4 ON qasd4.attemptstepid = qas4.id
                                            WHERE qas4.questionattemptid = qat.id AND qasd4.name = 'answer')
      LEFT JOIN {question_attempt_step_data} qasd ON qasd.attemptstepid = qasa.id AND qasd.name = 'answer'
          WHERE qat.questionusageid = :qubaid
          ORDER BY qat.slot ASC",
        ['qubaid' => $attempt->uniqueid]
    );

    $detail->questions = [];
    $prevtime = $attempt->timestart;
    foreach ($questions as $q) {
        $qd = new stdClass();
        $qd->slot = (int) $q->slot;
        $qd->name = $q->qname;
        $qd->correct = ($q->final_state === 'gradedright');
        $qd->chosen = ($q->chosen_answer !== null) ? (int) $q->chosen_answer : null;

        // Extract CEFR band from name.
        $qd->band = null;
        if (preg_match('/CEFR-([A-Z]\d\+?)/i', $q->qname, $m)) {
            $qd->band = strtoupper($m[1]);
        }

        // Estimate time spent: time between this question's action and previous.
        $actiontime = $q->first_action_time ? (int) $q->first_action_time : 0;
        if ($actiontime > 0 && $prevtime > 0) {
            $qd->seconds = max(0, $actiontime - $prevtime);
            $prevtime = $actiontime;
        } else {
            $qd->seconds = null;
        }

        $detail->questions[] = $qd;
    }

    $detail->total_questions = count($detail->questions);
    $detail->avg_seconds = $detail->total_questions > 0
        ? $detail->duration / $detail->total_questions : 0;

    // Pattern analysis.
    $choices = array_filter(
        array_map(fn($q) => $q->chosen, $detail->questions),
        fn($c) => $c !== null
    );
    $detail->patterns = [];

    if (count($choices) >= 10) {
        // Single-answer dominance.
        $counts = array_count_values($choices);
        $maxcount = max($counts);
        $dominantanswer = array_search($maxcount, $counts);
        $dominance = $maxcount / count($choices);
        if ($dominance >= 0.60) {
            // Choices are shown as letters: A=0, B=1, C=2, D=3.
            $detail->patterns[] = get_string('integrity_flag_sameanswer', $c, (object) [
                'letter' => chr(65 + $dominantanswer), 'percent' => round($dominance * 100),
                'count' => $maxcount, 'total' => count($choices)]);
        }

        // Sequential run detection: longest streak of identical answers.
        $maxrun = 1;
        $currun = 1;
        $runanswer = null;
        $choicearr = array_values($choices);
        for ($i = 1; $i < count($choicearr); $i++) {
            if ($choicearr[$i] === $choicearr[$i - 1]) {
                $currun++;
                if ($currun > $maxrun) {
                    $maxrun = $currun;
                    $runanswer = $choicearr[$i];
                }
            } else {
                $currun = 1;
            }
        }
        if ($maxrun >= 8) {
            $detail->patterns[] = get_string(
                'integrity_flag_streak',
                $c,
                (object) ['count' => $maxrun, 'letter' => chr(65 + $runanswer)]
            );
        }

        // Alternating pattern detection (e.g. ABABAB).
        $alternating = 0;
        for ($i = 2; $i < count($choicearr); $i++) {
            if ($choicearr[$i] === $choicearr[$i - 2] && $choicearr[$i] !== $choicearr[$i - 1]) {
                $alternating++;
            }
        }
        $altratio = $alternating / max(1, count($choicearr) - 2);
        if ($altratio >= 0.70) {
            $detail->patterns[] = get_string('integrity_flag_alternating', $c, round($altratio * 100));
        }
    }

    // Speed flags.
    $detail->speed_flags = [];

    // Check if per-question timing is reliable.
    // If most questions have 0-second deltas, the quiz used batch submit
    // and per-question timing is meaningless.
    $measurable = 0;
    $zerodeltas = 0;
    foreach ($detail->questions as $q) {
        if ($q->seconds !== null) {
            if ($q->seconds > 0) {
                $measurable++;
            } else {
                $zerodeltas++;
            }
        }
    }
    $detail->timing_reliable = ($measurable > $zerodeltas);

    if ($detail->timing_reliable) {
        // Per-question timing available: flag genuinely fast answers.
        $fastcount = 0;
        foreach ($detail->questions as $q) {
            if ($q->seconds !== null && $q->seconds > 0 && $q->seconds < 3) {
                $fastcount++;
            }
        }
        if ($fastcount > 0) {
            $detail->speed_flags[] = get_string('integrity_flag_fastquestions', $c, $fastcount);
        }
    }

    // Overall duration flags (always apply, regardless of timing method).
    // For a 60-item placement test, 20+ seconds per question is normal.
    if ($detail->avg_seconds > 0 && $detail->avg_seconds < 10) {
        $detail->speed_flags[] = get_string('integrity_flag_extremerush', $c, round($detail->avg_seconds, 1));
    } else if ($detail->avg_seconds > 0 && $detail->avg_seconds < 20) {
        $detail->speed_flags[] = get_string('integrity_flag_rushed', $c, round($detail->avg_seconds, 1));
    }

    // Total duration flag.
    if ($detail->total_questions >= 30 && $detail->duration < 600) {
        $detail->speed_flags[] = get_string('integrity_flag_under10', $c, $detail->total_questions);
    }

    return $detail;
}

/**
 * Get detailed per-item timing for a CAT quiz attempt.
 * CAT delivers one item at a time, so per-item timing is reliable.
 *
 * @param int $userid Student user ID.
 * @param int $catquizid The mhcat instance ID.
 * @return object|null Detail object or null if no completed attempt.
 */
function block_meetinghouse_admin_integrity_cat_detail(int $userid, int $catquizid): ?object {
    global $DB;
    $c = 'block_meetinghouse_admin';

    $attempt = $DB->get_record_sql(
        "SELECT a.id, a.timestarted, a.timemodified, a.itemsadministered,
                a.itemscorrect, a.currenttheta, a.currentse, a.status, a.cefrlevel
           FROM {mhcat_attempts} a
          WHERE a.catquizid = :cid AND a.userid = :uid AND a.status = 'completed'
          ORDER BY a.timemodified DESC",
        ['cid' => $catquizid, 'uid' => $userid],
        IGNORE_MULTIPLE
    );

    if (!$attempt) {
        return null;
    }

    $detail = new stdClass();
    $detail->duration = ($attempt->timestarted && $attempt->timemodified > $attempt->timestarted)
        ? (int) ($attempt->timemodified - $attempt->timestarted) : 0;
    $detail->total_questions = (int) $attempt->itemsadministered;
    $detail->correct = (int) $attempt->itemscorrect;
    $detail->avg_seconds = $detail->total_questions > 0
        ? $detail->duration / $detail->total_questions : 0;
    $detail->timing_reliable = true; // CAT always delivers one at a time.
    // The reported label and finish time, for the earlier exams comparison.
    $detail->cefr = (string) ($attempt->cefrlevel ?? '');
    $detail->timefinished = (int) $attempt->timemodified;
    $detail->attemptid = (int) $attempt->id;

    // Get per-item responses with question names.
    $responses = $DB->get_records_sql(
        "SELECT r.id, r.sequencenumber, r.correct, r.timecreated, r.questionid,
                q.name AS qname
           FROM {mhcat_responses} r
           JOIN {question} q ON q.id = r.questionid
          WHERE r.attemptid = :aid
          ORDER BY r.sequencenumber ASC",
        ['aid' => $attempt->id]
    );

    $detail->questions = [];
    $prevtime = (int) $attempt->timestarted;
    foreach ($responses as $r) {
        $qd = new stdClass();
        $qd->slot = (int) $r->sequencenumber;
        $qd->name = $r->qname;
        $qd->correct = !empty($r->correct);
        $qd->chosen = null; // CAT doesn't store choice index.
        $qd->band = null;
        // Try to extract the CEFR band from the question name if present.
        if (preg_match('/CEFR[:\-_]?\s*([A-Z]\d[\+\-]?)/i', $r->qname, $m)) {
            $qd->band = strtoupper($m[1]);
        }

        $t = (int) $r->timecreated;
        if ($t > 0 && $prevtime > 0) {
            $qd->seconds = max(0, $t - $prevtime);
            $prevtime = $t;
        } else {
            $qd->seconds = null;
        }
        $detail->questions[] = $qd;
    }

    // Speed flags.
    $detail->speed_flags = [];
    $detail->patterns = []; // CAT items are adaptive, so answer patterns are less meaningful.

    $fastcount = 0;
    foreach ($detail->questions as $q) {
        if ($q->seconds !== null && $q->seconds > 0 && $q->seconds < 3) {
            $fastcount++;
        }
    }
    if ($fastcount > 0) {
        $detail->speed_flags[] = get_string('integrity_flag_fastitems', $c, $fastcount);
    }

    if ($detail->avg_seconds > 0 && $detail->avg_seconds < 10) {
        $detail->speed_flags[] = get_string('integrity_flag_extremerush_item', $c, round($detail->avg_seconds, 1));
    } else if ($detail->avg_seconds > 0 && $detail->avg_seconds < 20) {
        $detail->speed_flags[] = get_string('integrity_flag_rushed_item', $c, round($detail->avg_seconds, 1));
    }

    return $detail;
}

/**
 * A student's flags across the tests, each led by the test it came from,
 * with the count of tests taken and flagged that the recommendation uses.
 *
 * @param object $s The student row built below
 * @param array $labels Test labels keyed quiz, catgv, catreading
 * @return object flags (string[]), reasons (string[]), taken (int), flagged (int)
 */
function block_meetinghouse_admin_integrity_summary(object $s, array $labels): object {
    $c = 'block_meetinghouse_admin';
    $out = (object) ['flags' => [], 'reasons' => [], 'taken' => 0, 'flagged' => 0];
    foreach (['quiz' => $s->detail, 'catgv' => $s->cat_gv, 'catreading' => $s->cat_reading] as $key => $test) {
        if (!$test) {
            continue;
        }
        // Answer patterns are read on the fixed-form quiz only.
        $patterns = $key === 'quiz' ? $test->patterns : [];
        foreach (array_merge($test->speed_flags, $patterns) as $flag) {
            $out->flags[] = get_string('integrity_flag_prefixed', $c, (object) ['test' => $labels[$key], 'flag' => $flag]);
        }
        $out->taken++;
        $rushed = $test->avg_seconds > 0 && $test->avg_seconds < 20;
        if ($rushed || !empty($patterns)) {
            $out->flagged++;
            if ($rushed) {
                $out->reasons[] = get_string('integrity_reason_rushed', $c, $labels[$key]);
            }
            if (!empty($patterns)) {
                $out->reasons[] = get_string('integrity_reason_pattern', $c, $labels[$key]);
            }
        }
    }
    // Every test taken was flagged, some were, or none was.
    $out->rec = 'ok';
    if ($out->flagged > 0) {
        $out->rec = $out->flagged >= $out->taken ? 'donotenroll' : 'deceptive';
    }
    return $out;
}

// Auto-detect course and quiz.
if (!$courseid) {
    $ptcourse = $DB->get_record(
        'course',
        ['shortname' => \local_meetinghouse_core\institution::placement_course_shortname()],
        'id,fullname'
    );
    if ($ptcourse) {
        $courseid = (int) $ptcourse->id;
    }
}

// The words that mark the fixed-form placement quiz by its name: the
// school's own, from the block settings. With none set the report reads
// the CAT activities only.
// Keys are split on semicolons, not commas, because a quiz name may hold a
// comma ("Reading, grammar and vocabulary") and so may its key.
$quizkeys = array_filter(
    array_map(
        'trim',
        explode(';', core_text::strtolower((string) get_config($component, 'placementquizname')))
    ),
    fn($key) => $key !== ''
);
$isplacementquiz = function (string $name) use ($quizkeys): bool {
    foreach ($quizkeys as $key) {
        if (str_contains($name, $key)) {
            return true;
        }
    }
    return false;
};

$placementquizid = 0;
$catgvid = 0;
$catreadingid = 0;
$catgvname = '';
$catreadingname = '';
if ($courseid) {
    $gradeitems = $DB->get_records_sql(
        "SELECT gi.id, gi.itemname, gi.itemmodule, gi.iteminstance
           FROM {grade_items} gi
          WHERE gi.courseid = :cid AND gi.itemtype = 'mod'
          ORDER BY gi.sortorder ASC",
        ['cid' => $courseid]
    );
    foreach ($gradeitems as $gi) {
        if (($gi->itemmodule ?? '') === 'quiz' && $isplacementquiz(core_text::strtolower($gi->itemname ?? ''))) {
            $placementquizid = (int) $gi->iteminstance;
            break;
        }
    }
    // Fallback: search quiz names.
    if ($placementquizid === 0 && $quizkeys) {
        $quizzes = $DB->get_records_sql(
            "SELECT q.id, q.name FROM {quiz} q WHERE q.course = :cid",
            ['cid' => $courseid]
        );
        foreach ($quizzes as $q) {
            if ($isplacementquiz(core_text::strtolower($q->name))) {
                $placementquizid = (int) $q->id;
                break;
            }
        }
    }

    // Detect CAT quiz instances in the placement course, when the CAT
    // module is installed.
    $catquizzes = $DB->get_manager()->table_exists('mhcat')
        ? $DB->get_records('mhcat', ['course' => $courseid], '', 'id,name') : [];
    foreach ($catquizzes as $cq) {
        $cn = core_text::strtolower($cq->name);
        if (str_contains($cn, 'reading')) {
            $catreadingid = (int) $cq->id;
            $catreadingname = $cq->name;
        } else if ($catgvid === 0) {
            // Default: grammar and vocabulary, the first non-reading CAT found.
            $catgvid = (int) $cq->id;
            $catgvname = $cq->name;
        }
    }
}

// The profile fields the admin chose as extra intake columns are shown
// beside each name, so a reviewer can tell two students of one name apart.
$intakefields = [];
$chosen = array_filter(explode(',', (string) get_config($component, 'intakefields')));
if ($chosen) {
    $intakefields = $DB->get_records_list('user_info_field', 'shortname', $chosen, 'sortorder ASC', 'id, shortname, name');
}
$fieldnames = [];
foreach ($intakefields as $field) {
    $fieldnames[$field->id] = format_string($field->name, true, ['context' => context_system::instance()]);
}

$testlabels = [
    'quiz' => get_string('integrity_test_quiz', $component),
    'catgv' => get_string('integrity_test_catgv', $component),
    'catreading' => get_string('integrity_test_catreading', $component),
];
$testlonglabels = [
    'quiz' => get_string('integrity_test_quiz', $component),
    'catgv' => get_string('integrity_test_catgv_long', $component),
    'catreading' => get_string('integrity_test_catreading_long', $component),
];

// Fetch students.
$students = [];
$anytestfound = ($placementquizid > 0 || $catgvid > 0 || $catreadingid > 0);
// The admin block depends only on core, so the register is optional here.
$extexamon = class_exists('\\local_meetinghouse_transcript\\extexam\\placement_check')
    && has_capability('local/meetinghouse_transcript:viewextexams', context_system::instance());
if ($cohortid && $cohortvisible && $courseid && $anytestfound) {
    // The fullname() call wants every name field the site may be configured to show.
    $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $members = $DB->get_records_sql(
        "SELECT u.id, $namefields
           FROM {user} u
           JOIN {cohort_members} cm ON cm.userid = u.id
          WHERE cm.cohortid = :cohortid AND u.deleted = 0
            AND EXISTS (SELECT 1
                          FROM {user_enrolments} ue
                          JOIN {enrol} e ON e.id = ue.enrolid
                         WHERE ue.userid = u.id AND e.courseid = :courseid)
          ORDER BY u.firstname ASC, u.lastname ASC",
        ['cohortid' => $cohortid, 'courseid' => $courseid]
    );

    $fielddata = [];
    if ($intakefields && $members) {
        [$usql, $uparams] = $DB->get_in_or_equal(array_keys($members), SQL_PARAMS_NAMED, 'iu');
        [$fsql, $fparams] = $DB->get_in_or_equal(array_keys($intakefields), SQL_PARAMS_NAMED, 'if');
        $rs = $DB->get_recordset_select(
            'user_info_data',
            "userid $usql AND fieldid $fsql",
            $uparams + $fparams,
            '',
            'id, userid, fieldid, data'
        );
        foreach ($rs as $row) {
            $fielddata[$row->userid][$row->fieldid] = (string) $row->data;
        }
        $rs->close();
    }

    foreach ($members as $user) {
        $s = new stdClass();
        $s->id = $user->id;
        $s->name = fullname($user);
        $s->fields = [];
        foreach ($intakefields as $field) {
            $s->fields[$field->id] = $fielddata[$user->id][$field->id] ?? '';
        }
        $s->detail = ($placementquizid > 0)
            ? block_meetinghouse_admin_integrity_quiz_detail($user->id, $placementquizid) : null;
        $s->cat_gv = ($catgvid > 0) ? block_meetinghouse_admin_integrity_cat_detail($user->id, $catgvid) : null;
        $s->cat_reading = ($catreadingid > 0)
            ? block_meetinghouse_admin_integrity_cat_detail($user->id, $catreadingid) : null;
        $s->priors = [];
        $s->extexam_flags = [];
        if ($extexamon) {
            $cat = $s->cat_gv ?: $s->cat_reading;
            $s->priors = \local_meetinghouse_transcript\extexam\placement_check::priors(
                (int) $user->id,
                $cat ? $cat->timefinished : time(),
                !$cat || \local_meetinghouse_transcript\extexam\placement_check::is_entry_sitting($cat->attemptid)
            );
            if ($cat && $cat->cefr !== '') {
                $s->extexam_flags = \local_meetinghouse_transcript\extexam\placement_check::flags($s->priors, $cat->cefr);
            }
        }
        $s->summary = block_meetinghouse_admin_integrity_summary($s, $testlabels);
        $students[] = $s;
    }
}

$cohortname = ($cohortid && $cohortvisible) ? (string) $DB->get_field('cohort', 'name', ['id' => $cohortid]) : '';
$filecohort = preg_replace('/[^A-Za-z0-9_-]/', '_', $cohortname !== '' ? $cohortname : 'unknown');

// CSV export.
// Emits the measurements the table is built from, not the recommendation in
// its last column: that column applies display thresholds, and duplicating
// them here is how the two drift apart. Durations go out as whole seconds
// rather than a formatted string, which sorts correctly and keeps Excel from
// reading them as times.
if ($download === 'csv' && !empty($students)) {
    $filename = 'integrity_report_' . $filecohort . '_' . date('Ymd_His') . '.csv';

    // Anything already buffered (a debugging notice, a stray echo) would
    // land in the file ahead of the header row, so it is dropped here, as
    // core's send_file() does. A compression handler is flushed instead,
    // since it may already hold the start of the response. Output already
    // flushed cannot be recalled, which is why the notices are also fixed at
    // their source.
    while (ob_get_level() > 0) {
        $handlers = ob_list_handlers();
        $closed = (end($handlers) === 'default output handler') ? ob_end_clean() : ob_end_flush();
        if (!$closed) {
            break;
        }
    }
    \core\session\manager::write_close();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF"; // BOM so Excel reads names outside Latin script as UTF-8.

    $out = fopen('php://output', 'w');

    $testheads = fn(string $label): array => [
        get_string('integrity_csv_questions', 'block_meetinghouse_admin', $label),
        get_string('integrity_csv_duration', 'block_meetinghouse_admin', $label),
        get_string('integrity_csv_average', 'block_meetinghouse_admin', $label),
    ];
    $headers = [get_string('placement_col_name', $component)];
    foreach ($fieldnames as $name) {
        $headers[] = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    if ($placementquizid > 0) {
        $headers = array_merge($headers, $testheads($testlabels['quiz']));
    }
    if ($catgvid > 0) {
        $headers = array_merge($headers, $testheads($testlabels['catgv']));
    }
    if ($catreadingid > 0) {
        $headers = array_merge($headers, $testheads($testlabels['catreading']));
    }
    if ($extexamon) {
        $headers[] = get_string('extexam_col_earlier', 'local_meetinghouse_transcript');
    }
    $headers[] = get_string('placement_col_flags', $component);
    fputcsv($out, $headers, ',', '"', '\\');

    // A test that was never taken leaves its cells empty rather than zero,
    // so "sat it and rushed" and "never sat it" stay distinguishable.
    $testcols = function (?object $t): array {
        if ($t === null) {
            return ['', '', ''];
        }
        return [
            (int) ($t->total_questions ?? 0),
            (int) ($t->duration ?? 0),
            $t->avg_seconds > 0 ? round($t->avg_seconds, 1) : '',
        ];
    };

    foreach ($students as $s) {
        $row = array_merge([$s->name], array_values($s->fields));
        if ($placementquizid > 0) {
            $row = array_merge($row, $testcols($s->detail));
        }
        if ($catgvid > 0) {
            $row = array_merge($row, $testcols($s->cat_gv));
        }
        if ($catreadingid > 0) {
            $row = array_merge($row, $testcols($s->cat_reading));
        }
        if ($extexamon) {
            $row[] = \local_meetinghouse_transcript\extexam\placement_check::text($s->priors, $s->extexam_flags);
        }
        $row[] = implode('; ', $s->summary->flags);

        fputcsv($out, $row, ',', '"', '\\');
    }

    fclose($out);
    exit;
}

// PDF export.
if ($download === 'pdf' && !empty($students)) {
    require_once($CFG->libdir . '/pdflib.php');

    $pdf = new pdf('L', 'mm', 'A4', true, 'UTF-8');
    $pdf->SetCreator('Meetinghouse Suite');
    $pdf->SetAuthor(\local_meetinghouse_core\institution::display_name());
    $pdf->SetTitle(get_string('integrity_pdf_doctitle', $component, $cohortname));
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(true);
    $pdf->SetAutoPageBreak(true, 15);
    $pdf->SetFont('freeserif', '', 8);

    $pagew = 277; // Usable width in landscape A4 (297 - 10 margins each side).
    $badgew = 8;  // Width of each question badge cell.
    $badgeh = 5;  // Height of each badge cell.
    $badgesperrow = (int) floor($pagew / $badgew);

    // Badge colors: red under 3 s, orange under 5 s, green correct, blue
    // wrong, grey for a batch submit, dark when the time is unknown.
    $pdfbadgecolor = function (object $q) use ($pdf) {
        $pdf->SetTextColor(255);
        if ($q->seconds !== null && $q->seconds > 0) {
            if ($q->seconds < 3) {
                $pdf->SetFillColor(192, 57, 43);
            } else if ($q->seconds < 5) {
                $pdf->SetFillColor(230, 126, 34);
            } else if ($q->correct) {
                $pdf->SetFillColor(39, 174, 96);
            } else {
                $pdf->SetFillColor(36, 113, 163);
            }
        } else if ($q->seconds === 0) {
            $pdf->SetFillColor(149, 165, 166);
        } else {
            $pdf->SetFillColor(44, 62, 80);
        }
    };

    // Render horizontal question badges for a test.
    $pdfrenderbadges = function (
        object $test,
        string $label
    ) use (
        $pdf,
        $badgew,
        $badgeh,
        $badgesperrow,
        $pagew,
        $pdfbadgecolor
) {
        $pdf->SetFont('freeserif', 'B', 7);
        $pdf->SetTextColor(44, 62, 80);

        $summary = get_string('integrity_pdf_summary', 'block_meetinghouse_admin', (object) [
            'test' => $label,
            'duration' => block_meetinghouse_admin_integrity_duration($test->duration),
            'correct' => count(array_filter($test->questions, fn($q) => $q->correct)),
            'total' => $test->total_questions,
            'average' => round($test->avg_seconds, 1),
        ]);
        if (!empty($test->speed_flags)) {
            $pdf->SetTextColor(192, 57, 43);
            $summary .= '  |  ' . implode(', ', $test->speed_flags);
        }
        $pdf->Cell($pagew, 4, $summary, 0, 1, 'L');
        $pdf->SetTextColor(0);

        // Draw badge grid.
        $pdf->SetFont('freeserif', '', 5);
        $col = 0;
        foreach ($test->questions as $q) {
            if ($col >= $badgesperrow) {
                $pdf->Ln();
                $col = 0;
            }
            $pdfbadgecolor($q);
            $lbl = ($q->seconds !== null && $q->seconds > 0) ? $q->seconds : '-';
            $pdf->Cell($badgew, $badgeh, $q->slot . ':' . $lbl, 0, 0, 'C', true);
            $col++;
        }
        $pdf->SetFillColor(255);
        $pdf->SetTextColor(0);
        $pdf->Ln();
        $pdf->Ln(1);
    };

    // Title page.
    $pdf->AddPage('L');
    $pdf->SetFont('freeserif', 'B', 16);
    $pdf->Cell(0, 10, get_string('link_integrity_report', $component), 0, 1, 'C');
    $pdf->SetFont('freeserif', '', 10);
    $detected = [];
    if ($placementquizid > 0) {
        $detected[] = $testlonglabels['quiz'];
    }
    if ($catgvid > 0) {
        $detected[] = $testlonglabels['catgv'];
    }
    if ($catreadingid > 0) {
        $detected[] = $testlonglabels['catreading'];
    }
    $pdf->Cell(0, 6, get_string('integrity_pdf_subtitle', $component, (object) [
        'cohort' => $cohortname, 'tests' => implode(', ', $detected), 'time' => userdate(time())]), 0, 1, 'C');
    $pdf->Ln(2);

    // Legend.
    $pdf->SetFont('freeserif', '', 7);
    $pdf->Cell(30, 4, get_string('integrity_legend', $component), 0, 0, 'L');
    $legend = [
        [192, 57, 43, 'integrity_legend_fast'], [230, 126, 34, 'integrity_legend_mid'],
        [39, 174, 96, 'integrity_legend_correct'], [36, 113, 163, 'integrity_legend_wrong'],
        [149, 165, 166, 'integrity_legend_batch'], [44, 62, 80, 'integrity_legend_na'],
    ];
    foreach ($legend as [$r, $g, $b, $key]) {
        $pdf->SetFillColor($r, $g, $b);
        $pdf->SetTextColor(255);
        $pdf->Cell(24, 4, get_string($key, $component), 0, 0, 'C', true);
        $pdf->Cell(2, 4, '', 0, 0);
    }
    $pdf->SetTextColor(0);
    $pdf->SetFillColor(255);
    $pdf->Ln(6);

    // Per-student sections.
    foreach ($students as $s) {
        $d = $s->detail;
        $cgv = $s->cat_gv;
        $cr = $s->cat_reading;
        if ($d === null && $cgv === null && $cr === null) {
            continue;
        }

        // Estimate space needed: header(12) + per test(5 + badges).
        $needed = 14;
        foreach ([$d, $cgv, $cr] as $test) {
            if ($test === null) {
                continue;
            }
            $needed += 6 + (ceil(count($test->questions) / $badgesperrow) * ($badgeh + 1)) + 2;
        }
        // New page if not enough room.
        if ($pdf->GetY() + $needed > 190) {
            $pdf->AddPage('L');
        }

        // Student header bar.
        $pdf->SetFillColor(44, 62, 80);
        $pdf->SetTextColor(255);
        $pdf->SetFont('freeserif', 'B', 8);

        $headerparts = array_merge([$s->name], array_filter($s->fields, fn($v) => $v !== ''));

        $pdf->Cell($pagew - 30, 6, implode('   |   ', $headerparts), 0, 0, 'L', true);
        // Recommendation badge.
        if ($s->summary->rec === 'donotenroll') {
            $pdf->SetFillColor(26, 26, 26);
        } else if ($s->summary->rec === 'deceptive') {
            $pdf->SetFillColor(192, 57, 43);
        } else {
            $pdf->SetFillColor(39, 174, 96);
        }
        $pdf->Cell(
            30,
            6,
            core_text::strtoupper(get_string('integrity_rec_' . $s->summary->rec, $component)),
            0,
            1,
            'C',
            true
        );
        $pdf->SetTextColor(0);
        $pdf->SetFillColor(255);

        // Test detail sections.
        if ($d !== null) {
            $pdfrenderbadges($d, $testlonglabels['quiz']);
        }
        if ($cgv !== null) {
            $pdfrenderbadges($cgv, $testlonglabels['catgv']);
        }
        if ($cr !== null) {
            $pdfrenderbadges($cr, $testlonglabels['catreading']);
        }

        // Separator line.
        $pdf->SetDrawColor(200);
        $pdf->Line(10, $pdf->GetY(), 287, $pdf->GetY());
        $pdf->SetDrawColor(0);
        $pdf->Ln(3);
    }

    $pdf->Output('integrity_report_' . $filecohort . '_' . date('Ymd') . '.pdf', 'D');
    exit;
}

// Output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('link_integrity_report', $component));

$backurl = new moodle_url('/blocks/meetinghouse_admin/placement.php', [
    'cohortid' => $cohortid, 'courseid' => $courseid,
]);
echo html_writer::tag('p', html_writer::link($backurl, get_string('integrity_back', $component)));

// Cohort selector.
$allcohorts = \local_meetinghouse_transcript\school_scope::cohorts('id,name');
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out(false), 'class' => 'mb-4']);
echo html_writer::start_div('card p-3');
echo html_writer::tag('h5', html_writer::tag(
    'label',
    get_string('placement_selectcohort', $component),
    ['for' => 'integrity-cohortid']
));
echo html_writer::start_div('row g-3');
echo html_writer::start_div('col-md-4');
$cohortopt = [0 => get_string('placement_selectcohort', $component)];
foreach ($allcohorts as $c) {
    $cohortopt[$c->id] = format_string($c->name);
}
echo html_writer::select($cohortopt, 'cohortid', $cohortid, false, ['class' => 'form-select', 'id' => 'integrity-cohortid']);
echo html_writer::end_div();
echo html_writer::start_div('col-md-2 d-flex align-items-end');
if ($courseid) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
}
echo html_writer::tag('button', get_string('integrity_load', $component), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_tag('form');

if (empty($students)) {
    if ($cohortid) {
        echo $OUTPUT->notification(get_string('integrity_nostudents', $component), 'info');
    }
    echo $OUTPUT->footer();
    exit;
}

// Summary counts.
$hasattempt = array_filter($students, fn($s) => $s->summary->taken > 0);
$flagged = array_filter($hasattempt, fn($s) => !empty($s->summary->flags));
$rushed = array_filter($hasattempt, fn($s) =>
    ($s->detail && $s->detail->avg_seconds > 0 && $s->detail->avg_seconds < 20)
    || ($s->cat_gv && $s->cat_gv->avg_seconds > 0 && $s->cat_gv->avg_seconds < 20)
    || ($s->cat_reading && $s->cat_reading->avg_seconds > 0 && $s->cat_reading->avg_seconds < 20));
$noattempt = count($students) - count($hasattempt);

$dark = 'background:#2c3e50;color:#fff';
echo html_writer::start_div('d-flex gap-3 mb-3 flex-wrap');
foreach (
    [
    [get_string('integrity_stat_total', $component), count($students), $dark],
    [get_string('integrity_stat_attempted', $component), count($hasattempt), 'background:#2471a3;color:#fff'],
    [get_string('placement_noattempt', $component), $noattempt, $noattempt > 0 ? 'background:#e67e22;color:#fff' : $dark],
    [get_string('integrity_stat_flags', $component), count($flagged),
        count($flagged) > 0 ? 'background:#c0392b;color:#fff' : $dark],
    [get_string('integrity_stat_rushed', $component), count($rushed),
        count($rushed) > 0 ? 'background:#e67e22;color:#fff' : $dark],
    ] as [$label, $val, $style]
) {
    echo html_writer::div(
        html_writer::tag('span', $val, ['class' => 'badge fs-6', 'style' => $style])
        . html_writer::div($label, 'small text-muted'),
        'text-center'
    );
}
echo html_writer::end_div();

// Action bar.
$pdfurl = new moodle_url('/blocks/meetinghouse_admin/integrity_report.php', [
    'cohortid' => $cohortid, 'courseid' => $courseid, 'download' => 'pdf',
]);
$csvurl = new moodle_url('/blocks/meetinghouse_admin/integrity_report.php', [
    'cohortid' => $cohortid, 'courseid' => $courseid, 'download' => 'csv',
]);
echo html_writer::start_div('d-flex gap-2 mb-3 align-items-center flex-wrap');
echo html_writer::link(
    $pdfurl,
    get_string('integrity_exportpdf', $component),
    ['class' => 'btn btn-sm', 'style' => $dark]
);
echo html_writer::link(
    $csvurl,
    get_string('loginaudit_exportcsv', $component),
    ['class' => 'btn btn-sm btn-outline-secondary']
);
echo html_writer::empty_tag('input', ['type' => 'text', 'id' => 'integrity-filter',
    'class' => 'form-control form-control-sm', 'style' => 'max-width:250px',
    'placeholder' => get_string('integrity_filter', $component),
    'aria-label' => get_string('integrity_filter', $component)]);
// The integrity report module fills the count.
echo html_writer::tag('span', '', ['id' => 'integrity-filter-count', 'class' => 'small', 'style' => 'color:#2c3e50']);
echo html_writer::end_div();

// Detected tests info.
$dettests = [];
if ($placementquizid > 0) {
    $dettests[] = get_string('placement_det_quiz', $component, $placementquizid);
}
if ($catgvid > 0) {
    $dettests[] = get_string(
        'integrity_det_named',
        $component,
        (object) ['test' => $testlabels['catgv'], 'name' => format_string($catgvname)]
    );
}
if ($catreadingid > 0) {
    $dettests[] = get_string(
        'integrity_det_named',
        $component,
        (object) ['test' => $testlabels['catreading'], 'name' => format_string($catreadingname)]
    );
}
echo html_writer::div(
    get_string('integrity_testsdetected', $component, implode(' | ', $dettests)),
    'small mb-2',
    ['style' => 'color:#2c3e50']
);

// Student detail table.
$shown = array_filter([
    'quiz' => $placementquizid > 0,
    'catgv' => $catgvid > 0,
    'catreading' => $catreadingid > 0,
]);
$th = fn(string $text, string $sort = '', string $class = ''): string => html_writer::tag(
    'th',
    s($text),
    array_filter(['class' => $class, 'data-sort' => $sort, 'style' => $sort !== '' ? 'cursor:pointer' : ''])
);

echo '<div class="table-responsive">';
echo '<table class="table table-sm table-striped align-middle" id="integrity-table">';
echo '<thead class="table-dark"><tr>';
echo $th(get_string('placement_col_name', $component), 'text');
foreach ($fieldnames as $name) {
    // The field name is already formatted for display.
    echo html_writer::tag('th', $name, ['data-sort' => 'text', 'style' => 'cursor:pointer']);
}
if ($extexamon) {
    echo $th(get_string('extexam_col_earlier', 'local_meetinghouse_transcript'), 'text');
}
foreach (array_keys($shown) as $key) {
    echo $th(get_string('integrity_col_duration', $component, $testlabels[$key]), 'num', 'text-center');
    echo $th(get_string('integrity_col_average', $component, $testlabels[$key]), 'num', 'text-center');
}
echo $th(get_string('placement_col_flags', $component));
echo $th(get_string('placement_col_recommendation', $component), 'text', 'text-center');
echo '</tr></thead><tbody>';

$leadcols = 1 + count($fieldnames) + ($extexamon ? 1 : 0);
$totalcols = $leadcols + (2 * count($shown)) + 2;

// Duration and average cells for one test.
$rendertestcols = function (?object $test): string {
    if ($test === null) {
        return '<td class="text-center text-muted">-</td><td class="text-center text-muted">-</td>';
    }
    $durcls = ($test->avg_seconds > 0 && $test->avg_seconds < 20) ? ' text-danger fw-bold' : '';
    $avgcls = '';
    if ($test->avg_seconds > 0 && $test->avg_seconds < 10) {
        $avgcls = ' text-danger fw-bold';
    } else if ($test->avg_seconds > 0 && $test->avg_seconds < 20) {
        $avgcls = ' text-warning fw-bold';
    }
    return "<td class=\"text-center$durcls\">" . block_meetinghouse_admin_integrity_duration($test->duration) . '</td>'
        . "<td class=\"text-center$avgcls\">"
        . get_string('integrity_duration_s', 'block_meetinghouse_admin', round($test->avg_seconds, 1)) . '</td>';
};

// Per-question detail for one test.
$renderdetail = function (?object $test, string $label): string {
    $c = 'block_meetinghouse_admin';
    if ($test === null) {
        return '';
    }
    $out = html_writer::start_div('mb-2') . html_writer::tag('strong', s($label)) . ' '
        . get_string('integrity_detail_summary', $c, (object) [
            'duration' => block_meetinghouse_admin_integrity_duration($test->duration),
            'correct' => count(array_filter($test->questions, fn($q) => $q->correct)),
            'total' => $test->total_questions,
            'average' => round($test->avg_seconds, 1),
        ]) . html_writer::empty_tag('br');
    $out .= html_writer::start_div('d-flex flex-wrap gap-1 mt-1');
    foreach ($test->questions as $q) {
        $style = 'background:#2c3e50;color:#fff';
        if ($q->seconds !== null && $q->seconds > 0) {
            if ($q->seconds < 3) {
                $style = 'background:#c0392b;color:#fff';
            } else if ($q->seconds < 5) {
                $style = 'background:#e67e22;color:#fff';
            } else if ($q->correct) {
                $style = 'background:#27ae60;color:#fff';
            } else {
                $style = 'background:#2471a3;color:#fff';
            }
        } else if ($q->seconds === 0) {
            $style = 'background:#95a5a6;color:#fff';
        }
        $lbl = ($q->seconds !== null && $q->seconds > 0) ? get_string('integrity_duration_s', $c, $q->seconds) : '-';
        $title = $q->name . ' | ' . get_string($q->correct ? 'integrity_legend_correct' : 'integrity_legend_wrong', $c)
            . ' | ' . ($q->band ?? get_string('integrity_legend_na', $c));
        $out .= html_writer::tag(
            'span',
            $q->slot . ':' . $lbl,
            ['class' => 'badge', 'style' => $style . ';font-size:0.65em;cursor:help', 'title' => $title]
        );
    }
    return $out . html_writer::end_div() . html_writer::end_div();
};

foreach ($students as $s) {
    $summary = $s->summary;
    $namecell = html_writer::tag('strong', s($s->name));
    $leadcells = '';
    foreach ($s->fields as $value) {
        $leadcells .= html_writer::tag('td', html_writer::tag('small', $value !== '' ? s($value) : '-'), ['dir' => 'auto']);
    }

    if ($summary->taken === 0) {
        echo '<tr class="table-light">';
        echo html_writer::tag('td', $namecell) . $leadcells;
        if ($extexamon) {
            echo '<td><small>' . \local_meetinghouse_transcript\extexam\placement_check::cell($s->priors, []) . '</small></td>';
        }
        echo html_writer::tag(
            'td',
            get_string('integrity_noattempts', $component),
            ['colspan' => $totalcols - $leadcols, 'class' => 'text-muted text-center']
        );
        echo '</tr>';
        continue;
    }

    $rc = !empty($summary->flags) ? 'table-warning' : '';
    // Severe: any test with extreme rush.
    foreach ([$s->detail, $s->cat_gv, $s->cat_reading] as $test) {
        if ($test && $test->avg_seconds > 0 && $test->avg_seconds < 10) {
            $rc = 'table-danger';
        }
    }

    $rowid = 'detail-' . $s->id;
    echo html_writer::start_tag('tr', ['class' => $rc, 'data-detail' => $rowid]);
    echo html_writer::tag('td', $namecell . ' ' . html_writer::tag('button', get_string('integrity_details', $component), [
        'type' => 'button', 'class' => 'btn btn-sm ms-1 py-0 px-1 integrity-details', 'data-target' => $rowid,
        'style' => 'font-size:0.65em;background:#2471a3;color:#fff;border:none']), ['class' => 'text-nowrap']);
    echo $leadcells;
    if ($extexamon) {
        echo '<td><small>' . \local_meetinghouse_transcript\extexam\placement_check::cell($s->priors, $s->extexam_flags)
            . '</small></td>';
    }

    if (isset($shown['quiz'])) {
        echo $rendertestcols($s->detail);
    }
    if (isset($shown['catgv'])) {
        echo $rendertestcols($s->cat_gv);
    }
    if (isset($shown['catreading'])) {
        echo $rendertestcols($s->cat_reading);
    }

    // Flags column.
    echo '<td>';
    foreach ($summary->flags as $flag) {
        echo '<span class="badge d-block mb-1" style="font-size:0.7em;white-space:normal;background:#e67e22;color:#fff">'
            . s($flag) . '</span>';
    }
    echo '</td>';

    // Integrity recommendation.
    $recstyles = [
        'donotenroll' => 'background:#1a1a1a;color:#fff',
        'deceptive' => 'background:#c0392b;color:#fff',
        'ok' => 'background:#27ae60;color:#fff',
    ];
    echo '<td class="text-center">' . html_writer::tag(
        'span',
        get_string('integrity_rec_' . $summary->rec, $component),
        ['class' => 'badge', 'style' => $recstyles[$summary->rec]]
    );
    if ($summary->reasons) {
        echo '<br><small>' . s(implode(', ', $summary->reasons)) . '</small>';
    }
    echo '</td>';
    echo '</tr>';

    // Detail row with all tests, opened by the button beside the name.
    echo html_writer::start_tag('tr', ['id' => $rowid, 'style' => 'display:none']);
    echo html_writer::start_tag('td', ['colspan' => $totalcols]);
    echo html_writer::div(
        $renderdetail($s->detail, $testlonglabels['quiz'])
        . $renderdetail($s->cat_gv, $testlonglabels['catgv'])
        . $renderdetail($s->cat_reading, $testlonglabels['catreading']),
        'small p-2',
        ['style' => 'background:#f8f5f0']
    );
    echo html_writer::end_tag('td') . html_writer::end_tag('tr');
}

echo '</tbody></table></div>';

// Detail toggle, sort and filter.
$PAGE->requires->js_call_amd('block_meetinghouse_admin/integrity_report', 'init');

echo $OUTPUT->footer();
