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
 * Exam quiz map: which quiz delivers which scheme exam in each course.
 *
 * Bindings belong to the course, not the cohort, so a paper is bound once
 * and every cohort that reaches that exam is put in front of it with no
 * further work. Papers are reached by cohort and class because that is
 * what the operator knows; the page says whose exams a binding changes.
 *
 * Suggestions come from flagged quizzes named in the neutral form. Two
 * quizzes competing for one paper are reported and left unbound rather
 * than resolved by guesswork.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_preview_lock;
use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:manageexamsettings', $syscontext);

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$groupid  = optional_param('groupid', 0, PARAM_INT);
// A course alone is the whole-course view, reached from the class view.
$courseid = optional_param('courseid', 0, PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHANUMEXT);

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_quizmap.php');
$viewparams = array_filter([
    'cohortid' => $cohortid,
    'groupid'  => $groupid,
    'courseid' => $groupid ? 0 : $courseid,
]);
$PAGE->set_url($baseurl, $viewparams);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('quizmap_title', $component));
$PAGE->set_heading(get_string('quizmap_title', $component));
$PAGE->set_pagelayout('admin');

if ($action === 'applylock' && data_submitted() && confirm_sesskey()) {
    $r = exam_preview_lock::reconcile();
    redirect(
        new moodle_url($baseurl, $viewparams),
        get_string('previewlock_applied', $component, $r)
            . ($r->waiting ? ' ' . get_string('previewlock_waiting', $component, $r->waiting) : ''),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'save' && confirm_sesskey()) {
    $target = required_param('courseid', PARAM_INT);
    $back = $viewparams ?: ['courseid' => $target];
    $scope = exam_quiz_manager::course_scope($target);
    if ($scope !== 'ok') {
        redirect(
            new moodle_url($baseurl, $back),
            get_string($scope === 'shared' ? 'quizmap_shared' : 'quizmap_notyours', $component),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $courseslots = exam_quiz_manager::slots_in_course($target);
    $current = exam_quiz_manager::map_for_course($target);

    // Parallel arrays indexed by row: optional_param_array drops any key
    // outside [a-z0-9_-], so a number|part|component key would lose every row.
    $cmids      = optional_param_array('slot', [], PARAM_INT);
    $numbers    = optional_param_array('slotnum', [], PARAM_INT);
    $parts      = optional_param_array('slotpart', [], PARAM_ALPHA);
    $components = optional_param_array('slotcomp', [], PARAM_ALPHANUM);
    $keeps      = optional_param_array('slotkeep', [], PARAM_BOOL);
    $wases      = optional_param_array('slotwas', [], PARAM_INT);
    $signatures = optional_param_array('slotsig', [], PARAM_ALPHANUM);
    $shownvals  = optional_param_array('slotshown', [], PARAM_INT);

    // Quizzes the form chooses by hand, so a preselected suggestion on one
    // row cannot take a quiz that another row of the same post claims.
    $handpicked = [];
    foreach ($cmids as $i => $posted) {
        $posted = (int)$posted;
        if ($posted > 0 && array_key_exists($i, $shownvals) && $posted !== (int)$shownvals[$i]) {
            $handpicked[$posted][] = $i;
        }
    }

    $saved = 0;
    $removed = 0;
    $cleared = 0;
    $changed = false;
    $refused = [];
    foreach ($cmids as $index => $cmid) {
        $number = (int)($numbers[$index] ?? 0);
        $part = strtolower(trim((string)($parts[$index] ?? '')));
        $code = strtoupper(trim((string)($components[$index] ?? '')));
        $key = exam_quiz_manager::slot_key($number, $part, $code);
        $label = get_string('quizmap_examlabel', $component, $number . $part) . ' ' . s($code);
        // Slots are echoed back from the schedule, so a posted slot the
        // course's schedule never produced is ignored, never created.
        if (!isset($courseslots[$key])) {
            if (array_key_exists($index, $wases)) {
                $refused[] = get_string('quizmap_refuse_gone', $component, $label);
            }
            continue;
        }
        $cmid = (int)$cmid;
        $record = $current[$key] ?? null;
        $bound = ($record && (int)$record->active === 1) ? (int)$record->cmid : 0;
        $state = exam_quiz_manager::map_state($record);
        $keep = !empty($keeps[$index]);
        // Judged against what the form showed, not against the map now, so
        // a tab opened earlier cannot undo a later choice. A row whose map
        // state or exams changed since the page was drawn is not saved; it
        // is only reported when the map does not already hold what was
        // posted (the same form sent twice).
        $was = array_key_exists($index, $wases) ? (int)$wases[$index] : null;
        $shown = array_key_exists($index, $shownvals) ? (int)$shownvals[$index] : null;
        $sameexams = (string)($signatures[$index] ?? '') === exam_quiz_manager::slot_signature($courseslots[$key]);
        if ($was === null || $shown === null || $was !== $state || !$sameexams) {
            if ($was === null || $shown === null || !$sameexams || $cmid !== $bound || $keep) {
                $refused[] = get_string('quizmap_refuse_changed', $component, $label);
            }
            continue;
        }
        // A row left on what it showed is not a choice, except a preselected
        // suggestion, which a save binds as shown.
        if ($cmid === $shown && $shown === max($was, 0) && !$keep) {
            continue;
        }
        // A preselected suggestion is refused once its quiz is bound at
        // another number, by an earlier row of this form or by another tab:
        // one class would sit one paper for two exams. Chosen by hand, it
        // stands.
        if (
            $cmid > 0 && $cmid === $shown && $shown !== max($was, 0)
                && (array_diff($handpicked[$cmid] ?? [], [$index])
                || $DB->record_exists_select(
                    'local_meetinghouse_transcript_exam_quizmap',
                    'courseid = :courseid AND cmid = :cmid AND active = 1
                     AND NOT (examnumber = :number AND part = :part AND component = :code)',
                    ['courseid' => $target, 'cmid' => $cmid, 'number' => $number, 'part' => $part, 'code' => $code]
                ))
        ) {
            $refused[] = get_string('quizmap_refuse_taken', $component, $label);
            continue;
        }
        // An unchanged binding is written only to keep a quiz whose exam
        // changed, so saving other rows never confirms one on the
        // operator's behalf.
        if ($cmid > 0 && $cmid === $bound && !exam_quiz_manager::stale_cohorts($record, $courseslots[$key])) {
            continue;
        }
        // Only a change is checked, so a binding the page shows as unusable
        // is not refused again on every save of the other rows.
        if ($cmid > 0 && $cmid !== $bound) {
            $reason = exam_quiz_manager::binding_refusal($target, $cmid, $bound);
            if ($reason !== null) {
                $refused[] = get_string($reason, $component, $label);
                continue;
            }
        }
        if (exam_quiz_manager::set_binding($target, $number, $part, $code, $cmid, $courseslots[$key])) {
            $changed = true;
            if ($cmid > 0) {
                $saved++;
            } else if ($bound > 0) {
                $removed++;
            } else {
                $cleared++;
            }
        }
    }
    if ($changed) {
        // Bind the sittings now, so the settings page shows the quiz
        // without waiting for the next schedule regeneration.
        $sql = "SELECT DISTINCT s.cohortid
                  FROM {local_meetinghouse_transcript_exam_sittings} st
                  JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                  JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                  JOIN {groups} g ON g.id = st.groupid
                 WHERE g.courseid = :courseid";
        foreach ($DB->get_fieldset_sql($sql, ['courseid' => $target]) as $boundcohort) {
            exam_quiz_manager::bind_cohort((int)$boundcohort);
        }
        if (exam_preview_lock::is_on()) {
            exam_preview_lock::reconcile();
        }
    }
    $message = get_string('quizmap_msg_saved', $component, $saved);
    if ($removed) {
        $message .= ' ' . get_string('quizmap_msg_removed', $component, $removed);
    }
    if ($cleared) {
        $message .= ' ' . get_string('quizmap_msg_cleared', $component, $cleared);
    }
    if ($refused) {
        $message .= '<br>' . get_string('quizmap_msg_refused', $component) . '<br>' . implode('<br>', $refused);
    }
    redirect(
        new moodle_url($baseurl, $back),
        $message,
        null,
        $refused ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();

// A cohort without an exam scheme can never be scheduled, so it has no papers.
$withscheme = array_flip(array_map(
    'intval',
    $DB->get_fieldset_sql('SELECT DISTINCT cohortid FROM {local_meetinghouse_transcript_exam_schemes}')
));
$cohorts = [];
foreach (exam_schedule_engine::visible_cohorts() as $c) {
    if (isset($withscheme[(int)$c->id])) {
        $cohorts[(int)$c->id] = $c;
    }
}
if (!is_siteadmin() && !exam_schedule_engine::visible_cohorts()) {
    echo $OUTPUT->notification(exam_schedule_engine::no_cohorts_message(), 'info');
    echo $OUTPUT->footer();
    die();
}
$activeids = [];
foreach ($cohorts as $c) {
    if (!property_exists($c, 'visible') || !empty($c->visible)) {
        $activeids[] = (int)$c->id;
    }
}

// A bookmarked link may carry only the class; fill the cohort back in so
// the two selects agree with the table under them.
if ($groupid && $cohortid === 0) {
    $found = $DB->get_fieldset_sql(
        "SELECT DISTINCT s.cohortid
           FROM {local_meetinghouse_transcript_exam_sittings} st
           JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
           JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
          WHERE st.groupid = :groupid",
        ['groupid' => $groupid]
    );
    if ($found) {
        $cohortid = (int)reset($found);
    }
}

echo '<form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3">';
echo '<label for="mh-qm-cohort" class="me-1">' . get_string('cohort', 'cohort') . '</label>';
echo '<select id="mh-qm-cohort" name="cohortid" class="form-select w-auto me-3">';
echo '<option value="0">' . get_string('choosedots') . '</option>';
if ($activeids) {
    echo '<option value="-1"' . ($cohortid === -1 ? ' selected' : '') . '>'
        . get_string('sched_allactive', $component) . '</option>';
}
foreach ($cohorts as $c) {
    $sel = ((int)$c->id === $cohortid) ? ' selected' : '';
    echo '<option value="' . (int)$c->id . '"' . $sel . '>' . s($c->name) . '</option>';
}
echo '</select>';

// Classes with scheduled sittings, because sittings are what produce papers.
$classes = [];
$pickercohorts = ($cohortid === -1) ? $activeids
    : ($cohortid > 0 && isset($cohorts[$cohortid]) ? [$cohortid] : []);
if ($pickercohorts) {
    [$insql, $inparams] = $DB->get_in_or_equal($pickercohorts, SQL_PARAMS_NAMED);
    $classes = $DB->get_records_sql(
        "SELECT DISTINCT g.id, g.name, g.courseid, c.fullname AS coursename, c.shortname AS courseshort
           FROM {local_meetinghouse_transcript_exam_sittings} st
           JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
           JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
           JOIN {groups} g ON g.id = st.groupid
           JOIN {course} c ON c.id = g.courseid
          WHERE s.cohortid $insql
       ORDER BY g.name",
        $inparams
    );

    echo '<label for="mh-qm-class" class="me-1">' . get_string('quizmap_class', $component) . '</label>';
    echo '<select id="mh-qm-class" name="groupid" class="form-select w-auto me-3">';
    echo '<option value="0">' . get_string('choosedots') . '</option>';
    foreach ($classes as $class) {
        $sel = ((int)$class->id === $groupid) ? ' selected' : '';
        echo '<option value="' . (int)$class->id . '"' . $sel . '>'
            . s($class->name) . ' (' . s($class->courseshort) . ')</option>';
    }
    echo '</select>';
}
// A plain submit button applies the two pickers, so the page needs no script.
echo '<button type="submit" class="btn btn-primary btn-sm me-3">' . get_string('sched_show', $component) . '</button>';
echo '<a href="' . new moodle_url('/local/meetinghouse_transcript/exam_settings.php')
    . '" class="btn btn-outline-secondary btn-sm">' . get_string('examsettings_title', $component) . '</a>';
echo '</form>';

// Sittings are only created from the schedule page, so a cohort nobody has
// scheduled yet has no classes here; say that rather than blame the exams.
if ($pickercohorts && !$classes && !$groupid) {
    $links = [];
    foreach ($pickercohorts as $pid) {
        $links[] = html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/exam_schedule.php',
            ['cohortid' => $pid]
        ), format_string($cohorts[$pid]->name));
    }
    echo $OUTPUT->notification(get_string('quizmap_nosittings', $component, implode(', ', $links)), 'info');
    echo $OUTPUT->footer();
    die();
}

$class = null;
if ($groupid) {
    $class = $classes[$groupid] ?? $DB->get_record_sql(
        "SELECT g.id, g.name, g.courseid, c.fullname AS coursename, c.shortname AS courseshort
           FROM {groups} g
           JOIN {course} c ON c.id = g.courseid
          WHERE g.id = :groupid",
        ['groupid' => $groupid]
    );
    if (!$class) {
        echo $OUTPUT->notification(get_string('quizmap_noclass', $component), 'error');
        echo $OUTPUT->footer();
        die();
    }
    $courseid = (int)$class->courseid;
}

if (!$courseid) {
    echo $OUTPUT->notification(get_string('quizmap_pickclass', $component), 'info');
    echo $OUTPUT->footer();
    die();
}

$course = $DB->get_record('course', ['id' => $courseid], 'id, fullname, shortname');
// A class or course typed into the address reaches no further than the
// cohort picker does.
$scope = $course ? exam_quiz_manager::course_scope($courseid) : 'none';
if (!$course || $scope !== 'ok') {
    $reason = !$course ? 'quizmap_nocourse' : ($scope === 'shared' ? 'quizmap_shared' : 'quizmap_notyours');
    echo $OUTPUT->notification(get_string($reason, $component), 'error');
    echo $OUTPUT->footer();
    die();
}

$quizzes = exam_quiz_manager::all_exam_quizzes($courseid);
$courseslots = exam_quiz_manager::slots_in_course($courseid);
$coursetotal = count($courseslots);
$slots = $class ? exam_quiz_manager::slots_in_group((int)$class->id) : $courseslots;
// Suggestions are made against the whole course even in the class view,
// because a quiz named for an exam is named for it whoever sits it.
[$suggestions, $conflicts] = exam_quiz_manager::propose_bindings($courseid, $courseslots);
$existing = exam_quiz_manager::map_for_course($courseid);
// Ambiguity about a paper this view does not show would read as a fault
// in this class's exams.
$conflicts = array_intersect_key($conflicts, $slots);

echo '<p>' . get_string('quizmap_intro', $component) . '</p>';

if (!$slots) {
    echo $OUTPUT->notification(get_string($class ? 'quizmap_noslots_class' : 'quizmap_noslots', $component), 'info');
    echo $OUTPUT->footer();
    die();
}

// Resolved before printing, because the scope banner has to say whether
// any binding reaches outside this course.
$rows = [];
$outside = false;
$inuse = [];
$extra = [];
$quizname = function (int $cmid) use ($quizzes, $component): string {
    if (isset($quizzes[$cmid])) {
        return (string)$quizzes[$cmid]->name;
    }
    $cm = get_coursemodule_from_id('', $cmid, 0, false, IGNORE_MISSING);
    return $cm ? (string)$cm->name : get_string('quizmap_missingcm', $component, $cmid);
};
$describe = function (stdClass $exam) use ($quizname, $component): string {
    $names = array_values(array_unique(array_map($quizname, array_values($exam->cmids))));
    if (!$names) {
        return get_string('quizmap_on_none', $component, $exam->cohort);
    }
    return get_string(
        $exam->unbound ? 'quizmap_on_some' : 'quizmap_on',
        $component,
        (object)['cohort' => $exam->cohort, 'quiz' => implode(', ', $names)]
    );
};
foreach ($slots as $key => $slot) {
    $courseslot = $courseslots[$key] ?? $slot;
    $record = $existing[$key] ?? null;
    $bound = ($record && (int)$record->active === 1) ? (int)$record->cmid : 0;
    $suggested = isset($suggestions[$key]) ? (int)$suggestions[$key]->cmid : 0;
    $strength = isset($suggestions[$key]) ? (string)$suggestions[$key]->strength : '';
    $notes = [];
    if (!$bound) {
        // A preselected suggestion is saved by any save of the page, and a
        // name only says which number a quiz was made for, so it is held
        // back wherever it could be the wrong paper.
        $history = exam_quiz_manager::slot_history($courseslot, $existing);
        // The same test the save applies: a quiz already bound at another
        // number is not offered here, so the page never preselects what a
        // save would refuse.
        $takenat = null;
        foreach ($suggested ? $existing : [] as $otherkey => $other) {
            if ($otherkey !== $key && (int)$other->active === 1 && (int)$other->cmid === $suggested) {
                $takenat = $other;
                break;
            }
        }
        if ($suggested && $record) {
            $notes[] = get_string('quizmap_cleared', $component);
            $suggested = 0;
        } else if ($takenat) {
            $notes[] = get_string('quizmap_takenat', $component, (object)[
                'quiz'  => $quizname($suggested),
                'paper' => $takenat->examnumber . $takenat->part . ' ' . $takenat->component,
            ]);
            $suggested = 0;
        } else if ($suggested && $history->shifted) {
            // Named, so a class view does not blame its own scheme for a
            // gap in another cohort's.
            $gapped = [];
            foreach ($courseslot->exams as $schemeid => $exam) {
                if (exam_quiz_manager::exam_shifted((int)$schemeid, (int)$exam->examid)) {
                    $gapped[$exam->cohort] = $exam->cohort;
                }
            }
            $notes[] = $gapped
                ? get_string('quizmap_holdback', $component, implode(', ', $gapped))
                : get_string('quizmap_holdback_moved', $component);
            $suggested = 0;
        } else if ($suggested && isset($history->owned[$suggested])) {
            $notes[] = get_string('quizmap_owned', $component, (object)[
                'quiz'   => $quizname($suggested),
                'cohort' => $history->owned[$suggested]->cohort,
                'exam'   => $history->owned[$suggested]->exam,
            ]);
            $suggested = 0;
        }
        if (!$suggested) {
            $strength = '';
        }
        // Only the exams this view shows, each named, so a class is never
        // pointed at another cohort's quiz.
        foreach ($slot->exams as $schemeid => $exam) {
            if (!empty($history->earlier[$schemeid])) {
                $notes[] = get_string('quizmap_earlier', $component, (object)[
                    'cohort' => $exam->cohort,
                    'exam'   => $exam->name,
                    'quiz'   => implode(', ', array_unique(array_map($quizname, array_values($history->earlier[$schemeid])))),
                ]);
            }
        }
        // Classes of different exams share whatever is chosen here. Exams
        // differ when their names do, and an exam after a deleted one may
        // be another paper whatever it is called.
        $examnames = array_unique(array_map(static fn($exam) => (string)$exam->name, $courseslot->exams));
        $anygap = false;
        foreach ($courseslot->exams as $schemeid => $exam) {
            $anygap = $anygap || exam_quiz_manager::exam_shifted((int)$schemeid, (int)$exam->examid);
        }
        if (count($courseslot->exams) > 1 && (count($examnames) > 1 || $anygap)) {
            $pairs = [];
            foreach ($courseslot->exams as $schemeid => $exam) {
                $gap = exam_quiz_manager::exam_shifted((int)$schemeid, (int)$exam->examid);
                $pairs[] = get_string(
                    $gap ? 'quizmap_cohortexam_gap' : 'quizmap_cohortexam',
                    $component,
                    (object)['cohort' => $exam->cohort, 'exam' => $exam->name]
                );
            }
            $notes[] = get_string('quizmap_diverged', $component, implode('; ', $pairs));
        }
    }
    $selected = $bound ?: $suggested;
    // A bound quiz the picker would not offer (unflagged since, or saved
    // before bindings were kept to the course) is still listed, so saving
    // another row cannot silently drop it; the state column says why.
    $unusable = null;
    if ($bound && !isset($quizzes[$bound])) {
        $unusable = exam_quiz_manager::binding_refusal($courseid, $bound, $bound);
        if (!isset($extra[$bound])) {
            $cm = get_coursemodule_from_id('', $bound, 0, false, IGNORE_MISSING);
            $extra[$bound] = $cm ? (string)$cm->name : get_string('quizmap_missingcm', $component, $bound);
        }
        if ($unusable !== null) {
            $outside = true;
        }
    }
    // Judged on the whole course, because the binding serves every class
    // of it and the save path checks it the same way. Every cohort at the
    // number is named with the quiz its classes are on, because a quiz
    // chosen here goes to all of them.
    $stalehelp = '';
    if ($bound) {
        $staleexams = exam_quiz_manager::stale_exams($record, $courseslot);
        if ($staleexams) {
            $changedtext = array_map($describe, array_values($staleexams));
            $unchanged = array_map($describe, array_values(array_diff_key($courseslot->exams, $staleexams)));
            $stalehelp = get_string('quizmap_stale_help', $component, (object)[
                'changed'   => s(implode('; ', $changedtext)),
                'unchanged' => $unchanged
                    ? ' ' . s(get_string('quizmap_stale_unchanged', $component, implode('; ', $unchanged))) : '',
            ]);
        }
    }
    $rows[$key] = (object)[
        'slot'      => $slot,
        'signature' => exam_quiz_manager::slot_signature($courseslot),
        'state'     => exam_quiz_manager::map_state($record),
        'bound'     => $bound,
        'suggested' => $suggested,
        'strength'  => $strength,
        'notes'     => $notes,
        'selected'  => $selected,
        'unusable'  => $unusable,
        'stalehelp' => $stalehelp,
    ];
    if ($selected) {
        $inuse[$selected] = true;
    }
}

// Only well-named quizzes are offered, plus any quiz a row already sits
// on, so no page load can drop a working binding by omitting its option.
[$timetable] = \local_meetinghouse_transcript\exam_schedule_engine::timetable();
$codes = array_keys($timetable);
$quizcourses = [];
$missed = [];
$missedcount = 0;
foreach ($quizzes as $quiz) {
    $wellnamed = exam_quiz_manager::parse_canonical_name((string)$quiz->name, $codes) !== null;
    $cid = (int)$quiz->courseid;
    if (!$wellnamed && !isset($inuse[(int)$quiz->cmid])) {
        $missed[$cid][] = $quiz;
        $missedcount++;
        continue;
    }
    if (!isset($quizcourses[$cid])) {
        $quizcourses[$cid] = (object)['name' => $quiz->coursename, 'quizzes' => []];
    }
    $quizcourses[$cid]->quizzes[] = $quiz;
}
$quizorder = array_keys($quizcourses);

echo '<div class="alert alert-info py-2">';
if ($class) {
    echo get_string(
        'quizmap_scope_class',
        $component,
        (object)['class' => s($class->name), 'course' => s($course->fullname)]
    );
    if ($coursetotal > count($slots)) {
        echo ' <a href="' . new moodle_url($baseurl, ['courseid' => $courseid]) . '">'
            . get_string(
                'quizmap_showlevel',
                $component,
                (object)['course' => s($course->fullname), 'count' => $coursetotal]
            ) . '</a>';
    }
} else {
    echo get_string('quizmap_scope_course', $component, s($course->fullname));
}
if ($outside) {
    echo '<br>' . get_string('quizmap_unusable_note', $component);
}
echo '</div>';

echo '<form method="post" action="' . $baseurl . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="courseid" value="' . $courseid . '">';
echo '<input type="hidden" name="cohortid" value="' . $cohortid . '">';
echo '<input type="hidden" name="groupid" value="' . $groupid . '">';
echo '<input type="hidden" name="action" value="save">';
echo '<p class="text-muted"><small>' . get_string('quizmap_pickerform', $component) . '</small></p>';

echo '<table class="table table-sm table-striped">';
echo '<thead><tr>';
echo '<th>' . get_string('quizmap_col_exam', $component) . '</th>';
echo '<th>' . get_string('quizmap_col_component', $component) . '</th>';
echo '<th>' . get_string('quizmap_col_usedby', $component) . '</th>';
echo '<th>' . get_string('quizmap_col_quiz', $component) . '</th>';
echo '<th>' . get_string('quizmap_col_state', $component) . '</th>';
echo '</tr></thead><tbody>';

$lockon = exam_preview_lock::is_on();
$closed = $lockon ? exam_preview_lock::status(array_keys(array_filter(array_column($rows, 'bound', 'bound')))) : [];
$index = 0;
foreach ($rows as $key => $row) {
    $slot = $row->slot;
    echo '<tr>';
    echo '<td>' . get_string('quizmap_examlabel', $component, $slot->examnumber . $slot->part) . '</td>';
    echo '<td>' . s($slot->component) . '</td>';
    echo '<td><small>' . get_string('quizmap_usedby', $component, (object)[
        'names'    => s(implode(', ', $slot->examnames)),
        'sittings' => $slot->sittings,
        'cohorts'  => s(implode(', ', $slot->cohorts)),
    ]) . '</small></td>';

    echo '<td>';
    echo '<input type="hidden" name="slotnum[' . $index . ']" value="' . (int)$slot->examnumber . '">';
    echo '<input type="hidden" name="slotpart[' . $index . ']" value="' . s($slot->part) . '">';
    echo '<input type="hidden" name="slotcomp[' . $index . ']" value="' . s($slot->component) . '">';
    echo '<input type="hidden" name="slotwas[' . $index . ']" value="' . (int)$row->state . '">';
    echo '<input type="hidden" name="slotsig[' . $index . ']" value="' . s($row->signature) . '">';
    echo '<input type="hidden" name="slotshown[' . $index . ']" value="' . (int)$row->selected . '">';
    // Grouped by course, this course first: names repeat across courses.
    echo '<select name="slot[' . $index . ']" class="form-select form-select-sm" aria-label="'
        . s(get_string('quizmap_col_quiz', $component)) . '">';
    echo '<option value="0">' . get_string('quizmap_nobinding', $component) . '</option>';
    if ($row->bound && isset($extra[$row->bound])) {
        echo '<option value="' . $row->bound . '" selected>'
            . get_string('quizmap_option_notoffered', $component, s($extra[$row->bound])) . '</option>';
    }
    foreach ($quizorder as $cid) {
        echo '<optgroup label="' . s($quizcourses[$cid]->name) . '">';
        foreach ($quizcourses[$cid]->quizzes as $quiz) {
            $sel = ((int)$quiz->cmid === $row->selected) ? ' selected' : '';
            echo '<option value="' . (int)$quiz->cmid . '"' . $sel . '>' . s($quiz->name) . '</option>';
        }
        echo '</optgroup>';
    }
    echo '</select></td>';

    echo '<td>';
    if ($row->unusable !== null) {
        echo '<span class="badge text-bg-danger">' . get_string('quizmap_state_unusable', $component) . '</span> <small>'
            . get_string($row->unusable, $component, get_string('quizmap_thisbinding', $component)) . '</small>';
    } else if ($row->stalehelp !== '') {
        echo '<span class="badge text-bg-warning">' . get_string('quizmap_state_stale', $component) . '</span> <small>'
            . $row->stalehelp . '</small>';
        echo '<div class="form-check mt-1">';
        echo '<input type="checkbox" class="form-check-input" name="slotkeep[' . $index . ']" value="1"'
            . ' id="mh-qm-keep-' . $index . '">';
        echo '<label class="form-check-label" for="mh-qm-keep-' . $index . '">'
            . get_string('quizmap_stale_keep', $component) . '</label>';
        echo '</div>';
    } else if (isset($conflicts[$key])) {
        echo '<span class="badge text-bg-danger">' . get_string('quizmap_state_ambiguous', $component) . '</span>';
    } else if ($row->bound && !isset($quizzes[$row->bound])) {
        echo '<span class="badge text-bg-warning">' . get_string('quizmap_state_unflagged', $component) . '</span>';
    } else if ($row->bound) {
        echo '<span class="badge text-bg-success">' . get_string('quizmap_state_bound', $component) . '</span>';
    } else if ($row->suggested) {
        echo '<span class="badge text-bg-info">'
            . get_string('quizmap_state_suggested_' . $row->strength, $component) . '</span>';
    } else {
        echo '<span class="badge text-bg-secondary">' . get_string('quizmap_state_unbound', $component) . '</span>';
    }
    if ($lockon && $row->bound && $row->unusable === null) {
        $shut = !empty($closed[$row->bound]);
        echo ' <span class="badge text-bg-' . ($shut ? 'light' : 'warning') . '">'
            . get_string($shut ? 'previewlock_closed' : 'previewlock_open', $component) . '</span>';
    }
    if ($row->notes) {
        echo ' <small>' . s(implode(' ', $row->notes)) . '</small>';
    }
    echo '</td>';
    echo '</tr>';
    $index++;
}
echo '</tbody></table>';
echo '<button type="submit" class="btn btn-primary">' . get_string('quizmap_save', $component) . '</button>';
echo '</form>';

echo '<h3 class="mt-4">' . get_string('previewlock', $component) . '</h3>';
echo '<p>' . get_string($lockon ? 'previewlock_on' : 'previewlock_off', $component) . '</p>';
if ($lockon) {
    echo '<form method="post" action="' . (new moodle_url($baseurl, $viewparams))->out() . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="applylock">';
    echo '<button type="submit" class="btn btn-outline-secondary">' . get_string('previewlock_apply', $component) . '</button>';
    echo '</form>';
}

if ($conflicts) {
    echo '<h3 class="mt-4">' . get_string('quizmap_conflicts', $component) . '</h3>';
    echo '<p>' . get_string('quizmap_conflicts_help', $component) . '</p>';
    echo '<ul>';
    foreach ($conflicts as $key => $matches) {
        $slot = $slots[$key];
        $names = [];
        foreach ($matches as $quiz) {
            $names[] = s($quiz->name) . ' (' . s($quiz->courseshort) . ')';
        }
        echo '<li><strong>' . get_string('quizmap_examlabel', $component, $slot->examnumber . $slot->part)
            . ' ' . s($slot->component) . '</strong>: ' . implode(', ', $names) . '</li>';
    }
    echo '</ul>';
}

// Why a quiz is absent from the picker: a naming slip otherwise leaves a
// quiz simply missing with nothing on screen to say why.
echo '<details class="mt-4">';
echo '<summary>' . get_string('quizmap_missing_title', $component, $missedcount) . '</summary>';
echo '<p class="mt-2">' . get_string(
    'quizmap_missing_help',
    $component,
    (new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php'))->out()
) . '</p>';
if (!$missed) {
    echo '<p><em>' . get_string('quizmap_missing_none', $component) . '</em></p>';
} else {
    $missedorder = array_keys($missed);
    if (isset($missed[$courseid])) {
        $missedorder = array_merge([$courseid], array_values(array_diff($missedorder, [$courseid])));
    }
    foreach ($missedorder as $cid) {
        $group = $missed[$cid];
        echo '<h5 class="mt-3">' . s($group[0]->coursename) . '</h5><ul>';
        // Capped: this identifies a quiz, it does not inventory the site.
        foreach (array_slice($group, 0, 25) as $quiz) {
            echo '<li>' . s($quiz->name) . '</li>';
        }
        if (count($group) > 25) {
            echo '<li><em>' . get_string('quizmap_missing_more', $component, count($group) - 25) . '</em></li>';
        }
        echo '</ul>';
    }
}
echo '</details>';

echo $OUTPUT->footer();
