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
 * Main view of one CAT Quiz activity.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:view', $context);

use local_meetinghouse_core\cefr_mapper as core_mapper;

$engine = new \mod_mhcat\cat_engine($mhcat);
$isstaff = has_capability('mod/mhcat:viewallresults', $context);

// A sitting left open past its deadline closes here as well as in the
// scheduled task, so the candidate never sees a stale "continue" button.
$inprogress = $DB->get_record(
    'mhcat_attempts',
    ['catquizid' => $mhcat->id, 'userid' => $USER->id, 'status' => 'inprogress']
);
if ($inprogress && $engine->close_if_expired($inprogress)) {
    $inprogress = false;
}

// Trigger view event.
$event = \mod_mhcat\event\course_module_viewed::create([
    'objectid' => $mhcat->id,
    'context' => $context,
]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('mhcat', $mhcat);
$event->trigger();

$PAGE->set_url('/mod/mhcat/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($mhcat->name));
$PAGE->set_heading(format_string($course->fullname));

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($mhcat->name));

if ($mhcat->intro) {
    echo $OUTPUT->box(format_module_intro('mhcat', $mhcat, $cm->id), 'generalbox', 'intro');
}

$completed = $DB->get_records(
    'mhcat_attempts',
    ['catquizid' => $mhcat->id, 'userid' => $USER->id, 'status' => 'completed'],
    'timemodified DESC, id DESC'
);
$mapper = new \mod_mhcat\cefr_mapper($mhcat);

$problem = $engine->first_item_problem();
$cansettings = has_capability('moodle/course:manageactivities', $context);
$canitems = has_capability('mod/mhcat:manageitems', $context);
if ($problem !== null && ($cansettings || $canitems)) {
    $a = null;
    if ($problem === 'nostrand') {
        $a = s(\mod_mhcat\item_bank::normalize_quotas(\mod_mhcat\item_bank::quotas_or_empty($mhcat->strandquotas ?? '')));
    } else if ($problem === 'ceiling') {
        $a = (int) round((float) \mod_mhcat\item_bank::pool_max_gse($mhcat->reportceiling ?? null));
    } else if ($problem === 'timelimit') {
        $a = (object) ['limit' => format_time((int) $mhcat->timelimit),
            'min' => format_time(\mod_mhcat\cat_engine::min_timelimit())];
    }
    $fix = [];
    if ($cansettings) {
        $fix[] = html_writer::link(
            new moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]),
            get_string('editsettings')
        );
    }
    // Only the settings hold the time limit, so Manage Items would be a dead end.
    if ($canitems && $problem !== 'timelimit') {
        $fix[] = html_writer::link(new moodle_url('/mod/mhcat/items.php', ['id' => $cm->id]), get_string('manageitems', 'mhcat'));
    }
    echo $OUTPUT->notification(
        get_string('noitems_staff_' . $problem, 'mhcat', $a) . ' ' . implode(' | ', $fix),
        'warning',
        false
    );
}

if (has_capability('mod/mhcat:attempt', $context)) {
    $now = time();
    $total = 0;
    if (!empty($mhcat->strandquotas)) {
        try {
            $total = array_sum(\mod_mhcat\item_bank::parse_quotas($mhcat->strandquotas));
        } catch (moodle_exception $e) {
            $total = 0;
        }
    }
    $total = $total ?: (int) $mhcat->maxitems;

    // Candidates see their own sub-level label and nothing more: no GSE, no
    // range, no strand detail. Staff get the full card further down.
    if ($completed && !$isstaff) {
        $label = \mod_mhcat\api::student_level(reset($completed));
        if ($label !== '') {
            echo html_writer::div(
                html_writer::tag('span', get_string('yourlevel', 'mhcat'), ['class' => 'me-2']) .
                mhcat_cefr_badge($label, $label),
                'mhcat-student-level card card-body mb-3 fs-5'
            );
        }
    }

    $notopen = !empty($mhcat->timeopen) && $now < $mhcat->timeopen;
    $closed = !empty($mhcat->timeclose) && $now > $mhcat->timeclose;

    if ($notopen && !$inprogress) {
        echo $OUTPUT->notification(get_string('notopenyet', 'mhcat', userdate($mhcat->timeopen)), 'warning');
    } else if ($closed && !$inprogress) {
        echo $OUTPUT->notification(get_string('alreadyclosed', 'mhcat', userdate($mhcat->timeclose)), 'warning');
    } else {
        $passwordok = empty($mhcat->quizpassword) || !empty($SESSION->mhcat_password[$mhcat->id]);
        $submittedpw = optional_param('quizpassword', '', PARAM_RAW_TRIMMED);
        if (!$passwordok && $submittedpw !== '' && confirm_sesskey()) {
            if (hash_equals((string) $mhcat->quizpassword, $submittedpw)) {
                $passwordok = true;
                // Both attempt.php and the web services read this flag, so the password is asked once a session.
                $SESSION->mhcat_password[$mhcat->id] = true;
            } else {
                echo $OUTPUT->notification(get_string('passwordwrong', 'mhcat'), 'error');
            }
        }

        if (!$passwordok) {
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out(false),
                'class' => 'mhcat-password-form']);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::start_div('card p-4 mb-4');
            echo html_writer::tag('h4', get_string('quizpasswordrequired', 'mhcat'));
            echo html_writer::tag('p', get_string('quizpasswordrequired_desc', 'mhcat'), ['class' => 'text-muted']);
            echo html_writer::label(
                get_string('quizpassword', 'mhcat'),
                'mhcat-quizpassword',
                false,
                ['class' => 'visually-hidden sr-only']
            );
            echo html_writer::empty_tag('input', ['type' => 'password', 'name' => 'quizpassword', 'id' => 'mhcat-quizpassword',
                'class' => 'form-control mb-3', 'placeholder' => get_string('quizpassword', 'mhcat'), 'autocomplete' => 'off']);
            echo html_writer::empty_tag('input', ['type' => 'submit', 'value' => get_string('submit'),
                'class' => 'btn btn-primary']);
            echo html_writer::end_div();
            echo html_writer::end_tag('form');
        } else if ($inprogress) {
            $attempttotal = $engine->total_items($inprogress);
            $info = get_string(
                'attemptinprogress_of',
                'mhcat',
                (object) ['n' => (int) $inprogress->itemsadministered, 'total' => $attempttotal]
            );
            if (!empty($mhcat->timelimit)) {
                $left = $engine->get_time_remaining($inprogress);
                $info .= ' ' . get_string('timeleftinfo', 'mhcat', (int) ceil($left / 60));
            }
            echo $OUTPUT->box($info, 'generalbox mhcat-status-box');
            echo $OUTPUT->single_button(
                new moodle_url('/mod/mhcat/attempt.php', ['id' => $cm->id]),
                get_string('continueattempt', 'mhcat'),
                'get'
            );
        } else {
            $start = $engine->can_start((int) $USER->id);
            if (!empty($start['allowed']) && $problem !== null) {
                echo $OUTPUT->box(get_string('noitems_student', 'mhcat'), 'generalbox mhcat-info-box mhcat-noitems');
            } else if (!empty($start['allowed'])) {
                $info = get_string('testinfo_total', 'mhcat', $total);
                if (!empty($mhcat->timelimit)) {
                    $info .= ' ' . get_string('timelimitinfo', 'mhcat', (int) round($mhcat->timelimit / 60));
                }
                $info .= ' ' . get_string('testinfo_noback', 'mhcat');
                echo $OUTPUT->box($info, 'generalbox mhcat-info-box');
                if (!empty($mhcat->timeclose)) {
                    echo $OUTPUT->notification(get_string('closesinfo', 'mhcat', userdate($mhcat->timeclose)), 'info');
                }
                echo $OUTPUT->single_button(
                    new moodle_url('/mod/mhcat/attempt.php', ['id' => $cm->id]),
                    get_string('startattempt', 'mhcat'),
                    'post'
                );
            } else if (!empty($start['from'])) {
                echo $OUTPUT->box(get_string(
                    'retakefrom',
                    'mhcat',
                    userdate((int) $start['from'], get_string('strftimedate', 'langconfig'))
                ), 'generalbox mhcat-info-box');
            } else if ($completed && $isstaff) {
                echo $OUTPUT->box(get_string('noretakes', 'mhcat'), 'generalbox mhcat-info-box');
            } else if ($completed) {
                echo $OUTPUT->box(get_string('testcompleted_ask', 'mhcat'), 'generalbox mhcat-info-box');
            } else {
                echo $OUTPUT->notification(get_string('testcompleted_ask', 'mhcat'), 'warning');
            }
        }
    }
}

if ($isstaff && $completed) {
    echo html_writer::start_div('mhcat-previous-results mb-4');
    echo $OUTPUT->heading(get_string('previousresults', 'mhcat'), 3);
    foreach ($completed as $attempt) {
        $placement = $mapper->get_placement((float) $attempt->currenttheta, (float) $attempt->currentse);
        [$gsetext, $rangetext] = mhcat_staff_gse_text($placement);
        $leveltext = $placement['cefr'] . ' (' . $placement['cefr_sub'] . ')';
        if (core_mapper::is_above($placement['cefr_sub'])) {
            $leveltext .= ', ' . get_string('estimatelevel', 'mhcat', $placement['est_sub']);
        }
        $closedat = !empty($attempt->timefinished) ? $attempt->timefinished : $attempt->timemodified;

        echo html_writer::start_div('card mb-3');
        echo html_writer::start_div('card-body');
        echo mhcat_cefr_badge($placement['cefr_sub'], $placement['cefr']) . ' ';
        if (core_mapper::is_above($placement['cefr_sub'])) {
            echo html_writer::tag(
                'span',
                s(get_string('estimatelevel', 'mhcat', $placement['est_sub'])),
                ['class' => 'small text-muted']
            );
        }
        echo html_writer::tag('span', get_string('gse', 'mhcat') . ': ' . s($gsetext), ['class' => 'mx-2']);
        echo html_writer::tag('small', userdate($closedat), ['class' => 'text-muted']);

        $rows = [
            [get_string('col_level', 'mhcat'), $leveltext],
            [get_string('col_gse', 'mhcat'), $gsetext . ' (' . get_string('range95', 'mhcat', $rangetext) . ')'],
            [get_string('col_ielts', 'mhcat'), $placement['est_ielts']],
            [get_string('col_toefl', 'mhcat'), $placement['est_toefl']],
            [get_string('col_toefl120', 'mhcat'), $placement['est_toefl_legacy']],
            [get_string('col_answered', 'mhcat'), get_string(
                'answeredof',
                'mhcat',
                (object) ['n' => (int) $attempt->itemsadministered, 'total' => $engine->total_items($attempt)]
            )],
        ];
        echo html_writer::start_tag('table', ['class' => 'table table-sm table-bordered mt-3 mb-2']);
        echo html_writer::start_tag('tbody');
        foreach ($rows as [$label, $value]) {
            echo html_writer::tag('tr', html_writer::tag('th', s($label), ['class' => 'w-25']) . html_writer::tag('td', s($value)));
        }
        echo html_writer::end_tag('tbody');
        echo html_writer::end_tag('table');

        $level = (string) ($attempt->effortlevel ?? '');
        $flags = [];
        $stored = !empty($attempt->integrityflags) ? json_decode($attempt->integrityflags, true) : null;
        if ($level !== '' && is_array($stored)) {
            foreach ($stored as $f) {
                $flags[] = strip_tags((string) ($f['detail'] ?? ''));
            }
        } else {
            // Attempts closed before the effort result was stored are analyzed on display.
            $responses = $DB->get_records_sql(
                'SELECT r.*, i.difficulty FROM {mhcat_responses} r LEFT JOIN {mhcat_items} i ON i.id = r.itemid
                  WHERE r.attemptid = ? ORDER BY r.sequencenumber',
                [$attempt->id]
            );
            $analysis = (new \mod_mhcat\integrity_analyzer($mhcat, $attempt, array_values($responses)))->analyze();
            $level = $level !== '' ? $level : (string) $analysis->severity;
            foreach ($analysis->flags as $f) {
                $flags[] = strip_tags($f['detail']);
            }
        }
        $check = in_array($level, ['medium', 'high'], true);
        echo html_writer::tag('p', html_writer::tag('strong', get_string('effortcheck', 'mhcat') . ': ')
            . get_string($check ? 'effort_check' : 'effort_noconcerns', 'mhcat')
            . ($check && $flags ? ' ' . s(implode('; ', $flags)) : ''), ['class' => 'mb-1']);
        if (empty($attempt->calibrated)) {
            echo html_writer::tag('p', get_string('provisional', 'mhcat'), ['class' => 'small text-muted mb-0']);
        }
        echo html_writer::end_div();
        echo html_writer::end_div();
    }
    echo html_writer::end_div();
}

if ($isstaff) {
    $links = [
        html_writer::link(new moodle_url('/mod/mhcat/report.php', ['id' => $cm->id]), get_string('viewallresults', 'mhcat')),
        html_writer::link(new moodle_url('/mod/mhcat/progress.php', ['id' => $cm->id]), get_string('progress', 'mhcat')),
        html_writer::link(new moodle_url('/mod/mhcat/anomalies.php', ['id' => $cm->id]), get_string('anomaly_analysis', 'mhcat')),
        html_writer::link(new moodle_url('/mod/mhcat/dashboard.php', ['id' => $cm->id]), get_string('dashboard', 'mhcat')),
    ];
    if (has_capability('mod/mhcat:manageitems', $context)) {
        $links[] = html_writer::link(new moodle_url('/mod/mhcat/items.php', ['id' => $cm->id]), get_string('manageitems', 'mhcat'));
    }
    echo html_writer::div(html_writer::alist($links, ['class' => 'list-unstyled']), 'mhcat-teacher-links mt-4');
}

echo $OUTPUT->footer();
