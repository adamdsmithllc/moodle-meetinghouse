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
 * Bulk exam settings: one page to open every upcoming exam.
 *
 * Rows are the scheduled sittings a quiz delivers, one per class. Open and
 * close prefill from the scheduled date and time, so the usual pass is
 * reading down a page that is already right and pressing Apply.
 *
 * Nothing is written until the diff has been shown and confirmed. The
 * diff is built against the live quiz, so it says what will actually
 * change rather than restating the form. Classes sitting one exam share
 * one quiz, and the settings are written onto that quiz; see
 * exam_quiz_manager for why.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_quiz_manager;
use local_meetinghouse_transcript\exam_schedule_engine;
use local_meetinghouse_transcript\tenant_context;

require_login();
$syscontext = context_system::instance();
require_capability('local/meetinghouse_transcript:manageexamsettings', $syscontext);

$cohortid = optional_param('cohortid', 0, PARAM_INT);
$groupid  = optional_param('groupid', 0, PARAM_INT);
$window   = optional_param('window', 'next', PARAM_ALPHA);
$action   = optional_param('action', '', PARAM_ALPHANUMEXT);

if (!in_array($window, ['next', 'upcoming', 'past', 'all'], true)) {
    $window = 'next';
}

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/exam_settings.php');
$viewparams = array_filter([
    'cohortid' => $cohortid,
    'groupid'  => $groupid,
    'window'   => $window !== 'next' ? $window : null,
]);
$PAGE->set_url($baseurl, $viewparams);
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('examsettings_title', $component));
$PAGE->set_heading(get_string('examsettings_title', $component));
$PAGE->set_pagelayout('admin');

/**
 * Parse a datetime-local field in the site's timezone: the one the When
 * column and the exam schedule print, so a lead abroad reads one clock.
 *
 * @param string $value
 * @return int Zero when empty or unparseable
 */
function local_meetinghouse_transcript_exam_settings_time(string $value): int {
    $value = trim($value);
    if ($value === '') {
        return 0;
    }
    $dt = DateTime::createFromFormat(
        '!Y-m-d\TH:i',
        substr($value, 0, 16),
        core_date::get_server_timezone_object()
    );
    return $dt ? $dt->getTimestamp() : 0;
}

/**
 * Format a timestamp for a datetime-local field in the site's timezone.
 *
 * @param int $time
 * @return string
 */
function local_meetinghouse_transcript_exam_settings_local(int $time): string {
    if (!$time) {
        return '';
    }
    $dt = new DateTime('@' . $time);
    $dt->setTimezone(core_date::get_server_timezone_object());
    return $dt->format('Y-m-d\TH:i');
}

/**
 * Read the submitted grid back into one settings array per sitting.
 *
 * @return array sittingid => settings
 */
function local_meetinghouse_transcript_exam_settings_submitted(): array {
    $opens     = optional_param_array('timeopen', [], PARAM_RAW);
    $closes    = optional_param_array('timeclose', [], PARAM_RAW);
    $limits    = optional_param_array('timelimit', [], PARAM_RAW);
    $passwords = optional_param_array('password', [], PARAM_RAW);
    $include   = optional_param_array('include', [], PARAM_RAW);
    $previewed = optional_param_array('previewcmid', [], PARAM_INT);

    $out = [];
    foreach ($include as $sittingid => $on) {
        $sittingid = (int)$sittingid;
        if (!$sittingid || empty($on)) {
            continue;
        }
        $out[$sittingid] = [
            'timeopen'  => local_meetinghouse_transcript_exam_settings_time((string)($opens[$sittingid] ?? '')),
            'timeclose' => local_meetinghouse_transcript_exam_settings_time((string)($closes[$sittingid] ?? '')),
            'timelimit' => max(0, (int)($limits[$sittingid] ?? 0)) * MINSECS,
            'password'  => trim((string)($passwords[$sittingid] ?? '')),
        ];
        if (!empty($previewed[$sittingid])) {
            $out[$sittingid]['previewcmid'] = (int)$previewed[$sittingid];
        }
    }
    return $out;
}

/**
 * What makes two sittings one line: one paper at one moment. Classes
 * sitting the same quiz at the same time are one exam run once, so they
 * take one window and one password, which is all a quiz can hold.
 *
 * @param stdClass $row
 * @return string Empty where the row has no quiz to fold on
 */
function local_meetinghouse_transcript_exam_settings_foldkey(stdClass $row): string {
    if (empty($row->cmid)) {
        return '';
    }
    return (int)$row->cmid . '|' . (int)$row->sittingdate . '|' . (int)$row->starttime;
}

/**
 * Rows for the grid: live sittings that a quiz delivers.
 *
 * @param array  $cohortids
 * @param int    $groupid Filter, zero for all
 * @param string $window  next|upcoming|past|all
 * @return array
 */
function local_meetinghouse_transcript_exam_settings_rows(array $cohortids, int $groupid, string $window): array {
    global $DB;

    if (!$cohortids) {
        return [];
    }
    [$insql, $params] = $DB->get_in_or_equal($cohortids, SQL_PARAMS_NAMED);
    $where = "s.cohortid $insql AND st.status <> 'orphaned'";
    if ($groupid) {
        $where .= ' AND st.groupid = :groupid';
        $params['groupid'] = $groupid;
    }
    // Yesterday rather than today, so a sitting earlier today is still
    // reachable when something has to be reopened mid morning.
    $yesterday = (new DateTime('yesterday', core_date::get_server_timezone_object()))->getTimestamp();
    if ($window === 'upcoming' || $window === 'next') {
        $where .= ' AND st.sittingdate >= :from';
        $params['from'] = $yesterday;
    } else if ($window === 'past') {
        $where .= ' AND st.sittingdate < :to';
        $params['to'] = $yesterday;
    }

    $sql = "SELECT st.*, e.name AS examname, g.name AS groupname, g.courseid,
                   co.name AS cohortname
              FROM {local_meetinghouse_transcript_exam_sittings} st
              JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
              JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              JOIN {cohort} co ON co.id = s.cohortid
              JOIN {groups} g ON g.id = st.groupid
             WHERE $where
          ORDER BY st.sittingdate, st.starttime, g.name, st.id";

    $rows = [];
    foreach ($DB->get_records_sql($sql, $params) as $record) {
        if (!exam_quiz_manager::needs_quiz($record)) {
            continue;
        }
        $record->examnumber = (int)exam_quiz_manager::exam_number((int)$record->examid);
        $rows[] = $record;
    }

    // The next round, anchored on its first sitting rather than on today,
    // so a round three weeks out still shows; a week from that first
    // sitting holds a round spread over several days.
    if ($window === 'next' && $rows) {
        $horizon = (int)$rows[0]->sittingdate + 6 * DAYSECS;
        foreach ($rows as $index => $row) {
            if ((int)$row->sittingdate > $horizon) {
                $rows = array_slice($rows, 0, $index);
                break;
            }
        }
    }
    return $rows;
}

/**
 * Short label of a row's exam, as the schedule writes it.
 *
 * @param stdClass $row
 * @return string
 */
function local_meetinghouse_transcript_exam_settings_label(stdClass $row): string {
    return $row->examnumber . strtolower((string)$row->part) . ' ' . $row->component;
}

/**
 * The classes a plan entry covers, as one line.
 *
 * @param array $rows
 * @return string
 */
function local_meetinghouse_transcript_exam_settings_classes(array $rows): string {
    $names = [];
    foreach ($rows as $row) {
        $names[(string)$row->groupname] = (string)$row->groupname;
    }
    return implode(', ', $names);
}

/**
 * Diff between what is live and what has been asked for, one entry per
 * quiz, because the settings being written are the quiz's.
 *
 * @param array $rows Sitting records keyed by id
 * @param array $submitted
 * @return array [plan, problems]
 */
function local_meetinghouse_transcript_exam_settings_plan(array $rows, array $submitted): array {
    global $DB;

    $component = 'local_meetinghouse_transcript';
    $plan = [];
    $problems = [];
    $clashes = [];
    $shared = [];

    // Rows folded into a grid line post no fields of their own and take the
    // line's, which makes them one exam rather than one configured class
    // and several forgotten ones.
    $byfold = [];
    foreach ($rows as $row) {
        $key = local_meetinghouse_transcript_exam_settings_foldkey($row);
        // A line replayed for a quiz the row is no longer on lends its
        // values to nobody, so a class rebound onto that moment is not
        // written to, or blamed, in its place.
        $posted = $submitted[(int)$row->id] ?? null;
        if (
            $key !== '' && $posted !== null
                && (empty($posted['previewcmid']) || $posted['previewcmid'] === (int)$row->cmid)
        ) {
            $byfold[$key] = $posted;
        }
    }

    foreach ($rows as $row) {
        $settings = $submitted[(int)$row->id]
            ?? ($byfold[local_meetinghouse_transcript_exam_settings_foldkey($row)] ?? null);
        if ($settings === null) {
            continue;
        }
        if (empty($row->cmid)) {
            $problems[] = get_string('examsettings_problem_nobinding', $component, s($row->groupname));
            continue;
        }
        $cm = get_coursemodule_from_id('quiz', (int)$row->cmid, 0, false, IGNORE_MISSING);
        if (!$cm || $cm->deletioninprogress) {
            $problems[] = get_string('examsettings_problem_noquiz', $component, s($row->groupname));
            continue;
        }
        // Apply writes only to the quiz the preview showed: a class rebound
        // in the meantime would otherwise get the reviewed values on a quiz
        // nobody reviewed.
        if (!empty($settings['previewcmid']) && $settings['previewcmid'] !== (int)$cm->id) {
            // Named only as a quiz of this class's course: the posted id is
            // the browser's, and could point anywhere or at nothing now.
            $reviewed = $DB->get_field_sql(
                "SELECT q.name
                                              FROM {course_modules} cm
                                              JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                                              JOIN {quiz} q ON q.id = cm.instance
                                             WHERE cm.id = :cmid AND cm.course = :courseid",
                ['cmid' => $settings['previewcmid'], 'courseid' => (int)$row->courseid]
            );
            $problems[] = get_string('examsettings_problem_quizchanged', $component, (object)[
                'class' => s($row->groupname),
                'exam'  => s(local_meetinghouse_transcript_exam_settings_label($row)),
                'quiz'  => s($reviewed !== false ? (string)$reviewed : get_string('examsettings_quizgone', $component)),
            ]);
            continue;
        }
        if ($settings['timeopen'] && $settings['timeclose'] && $settings['timeclose'] <= $settings['timeopen']) {
            $problems[] = get_string('examsettings_problem_closefirst', $component, s($row->groupname));
            continue;
        }
        // A quiz's window, password and access serve every class that sits
        // it, so a course shared with a cohort this user cannot see is left
        // to someone who sees all of them.
        $courseid = (int)$cm->course;
        if (!isset($shared[$courseid])) {
            $shared[$courseid] = exam_quiz_manager::course_in_scope($courseid)
                ? false : (string)$DB->get_field('course', 'fullname', ['id' => $courseid]);
        }
        if ($shared[$courseid] !== false) {
            // Named with its course: quiz names repeat from course to course.
            $problems['shared' . $cm->id] = get_string(
                'examsettings_problem_shared',
                $component,
                (object)['quiz' => s($cm->name), 'course' => s($shared[$courseid])]
            );
            continue;
        }

        // One quiz holds one window and one password; classes asking for
        // different ones cannot both be served, and saying so beats letting
        // whichever row came last decide.
        $quizid = (int)$cm->instance;
        if (isset($plan[$quizid])) {
            if ($plan[$quizid]->settings !== $settings) {
                $clashes[$quizid] = true;
            }
            $plan[$quizid]->rows[] = $row;
            continue;
        }
        $quiz = $DB->get_record('quiz', ['id' => $quizid]);
        if (!$quiz) {
            $problems[] = get_string('examsettings_problem_noquiz', $component, s($row->groupname));
            continue;
        }
        $plan[$quizid] = (object)[
            'row'       => $row,
            'rows'      => [$row],
            'quiz'      => $quiz,
            'cm'        => $cm,
            'settings'  => $settings,
            'changes'   => exam_quiz_manager::settings_changes($quiz, $settings),
            'live'      => exam_quiz_manager::live_attempts($quizid),
            'overrides' => exam_quiz_manager::override_count($quizid),
        ];
    }

    foreach (array_keys($clashes) as $quizid) {
        $problems[] = get_string('examsettings_problem_twowindows', $component, (object)[
            'quiz'   => s($plan[$quizid]->quiz->name),
            'course' => s((string)$DB->get_field('course', 'fullname', ['id' => $plan[$quizid]->cm->course])),
        ]);
        unset($plan[$quizid]);
    }
    // Every upcoming class bound to the quiz goes on its access rule, not
    // only the lines being applied: the rule is the quiz's, and a class left
    // off it is locked out of its own exam.
    $from = (new DateTime('yesterday', core_date::get_server_timezone_object()))->getTimestamp();
    foreach ($plan as $item) {
        $groupids = array_map(function ($row) {
            return (int)$row->groupid;
        }, $item->rows);
        foreach ($rows as $other) {
            if ((int)$other->cmid === (int)$item->cm->id && (int)$other->sittingdate >= $from) {
                $groupids[] = (int)$other->groupid;
            }
        }
        $item->access = exam_quiz_manager::availability_for((int)$item->cm->id, $groupids);
        $item->handset = !$item->access
            && local_meetinghouse_transcript_exam_settings_handset((string)$item->cm->availability);
    }
    return [$plan, $problems];
}

/**
 * Whether a restriction is one availability_for() leaves alone: anything
 * but a flat allow-list of groups. The lead is told, because the classes
 * scheduled for the quiz were then not written into its access rule.
 *
 * @param string $availability course_modules.availability
 * @return bool
 */
function local_meetinghouse_transcript_exam_settings_handset(string $availability): bool {
    global $CFG;

    if (empty($CFG->enableavailability) || $availability === '') {
        return false;
    }
    $tree = json_decode($availability, true);
    if (!is_array($tree)) {
        return true;
    }
    $op = $tree['op'] ?? '';
    $conditions = $tree['c'] ?? [];
    if (!is_array($conditions) || !($op === '|' || ($op === '&' && count($conditions) === 1))) {
        return true;
    }
    foreach ($conditions as $condition) {
        if (($condition['type'] ?? '') !== 'group') {
            return true;
        }
    }
    return false;
}

/**
 * Cohorts this user may work on: visible to them and carrying a scheme.
 *
 * @return array id => cohort
 */
function local_meetinghouse_transcript_exam_settings_cohorts(): array {
    global $DB;
    $withscheme = array_flip(array_map(
        'intval',
        $DB->get_fieldset_sql('SELECT DISTINCT cohortid FROM {local_meetinghouse_transcript_exam_schemes}')
    ));
    $out = [];
    foreach (exam_schedule_engine::visible_cohorts() as $c) {
        if (isset($withscheme[(int)$c->id])) {
            $out[(int)$c->id] = $c;
        }
    }
    return $out;
}

/**
 * Every sitting the operator could have submitted, keyed by id. The form
 * is trusted no further than the ids in it: preview and apply re-resolve
 * rows from the cohorts this user can see. A sitting planned before its
 * course was mapped is bound here; the binding is stored only on apply.
 *
 * @param bool $store Store new bindings (apply) or only use them (preview)
 * @return array
 */
function local_meetinghouse_transcript_exam_settings_scope(bool $store): array {
    $byid = [];
    $cohortids = array_keys(local_meetinghouse_transcript_exam_settings_cohorts());
    foreach (local_meetinghouse_transcript_exam_settings_rows($cohortids, 0, 'all') as $row) {
        if (empty($row->cmid)) {
            exam_quiz_manager::bind_sitting($row, $store);
        }
        $byid[(int)$row->id] = $row;
    }
    return $byid;
}

// A grid or replay cut short by the server's input limit would preview or
// write part of what was asked, with a password possibly blanked, so it is
// refused whole.
if (
    in_array($action, ['apply', 'preview'], true) && confirm_sesskey()
        && !optional_param('formcomplete', 0, PARAM_INT)
) {
    redirect(
        new moodle_url($baseurl, $viewparams),
        get_string('examsettings_truncated', $component),
        null,
        \core\output\notification::NOTIFY_ERROR
    );
}

if ($action === 'apply' && confirm_sesskey()) {
    $submitted = local_meetinghouse_transcript_exam_settings_submitted();
    $force = optional_param('force', 0, PARAM_INT);
    [$plan, $problems] = local_meetinghouse_transcript_exam_settings_plan(
        local_meetinghouse_transcript_exam_settings_scope(true),
        $submitted
    );

    $written = 0;
    $skipped = 0;
    foreach ($plan as $item) {
        $logbase = [
            'sittingid' => (int)$item->row->id,
            'cmid'      => (int)$item->cm->id,
            'quizid'    => (int)$item->quiz->id,
            'groupid'   => (int)$item->row->groupid,
        ];
        if ($item->live > 0 && !$force) {
            $skipped++;
            exam_quiz_manager::log($logbase + [
                'action' => 'skipped',
                'detail' => 'attempts in progress: ' . $item->live,
            ]);
            continue;
        }
        if (!$item->changes && !$item->access) {
            continue;
        }
        // Per quiz, so one failed write does not abort the batch and leave
        // the rest of the round unconfigured.
        try {
            if ($item->changes) {
                exam_quiz_manager::write_quiz_settings($item->quiz, $item->cm, $item->settings);
                exam_quiz_manager::log($logbase + [
                    'action'      => 'settings',
                    'timeopen'    => $item->settings['timeopen'] ?: null,
                    'timeclose'   => $item->settings['timeclose'] ?: null,
                    'timelimit'   => $item->settings['timelimit'] ?: null,
                    'passwordset' => $item->settings['password'] !== '' ? 1 : 0,
                    'detail'      => local_meetinghouse_transcript_exam_settings_classes($item->rows),
                ]);
            }
            if ($item->access) {
                exam_quiz_manager::write_availability((int)$item->cm->id, $item->access->availability);
                exam_quiz_manager::log($logbase + [
                    'action' => 'availability',
                    'detail' => implode(',', $item->access->groupids),
                ]);
            }
            $written++;
        } catch (Throwable $e) {
            $skipped++;
            $problems[] = get_string(
                'examsettings_problem_failed',
                $component,
                (object)['class' => s($item->quiz->name), 'error' => s($e->getMessage())]
            );
            exam_quiz_manager::log($logbase + [
                'action' => 'skipped',
                'detail' => $e->getMessage(),
            ]);
        }
    }

    $message = get_string(
        'examsettings_msg_applied',
        $component,
        (object)['written' => $written, 'skipped' => $skipped]
    );
    $type = \core\output\notification::NOTIFY_SUCCESS;
    if ($problems) {
        $message .= ' ' . implode(' ', $problems);
        $type = \core\output\notification::NOTIFY_WARNING;
    }
    redirect(new moodle_url($baseurl, $viewparams), $message, null, $type);
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();

// The confirmation step: nothing has been written yet.
if ($action === 'preview' && confirm_sesskey()) {
    $submitted = local_meetinghouse_transcript_exam_settings_submitted();
    $scoperows = local_meetinghouse_transcript_exam_settings_scope(false);
    [$plan, $problems] = local_meetinghouse_transcript_exam_settings_plan($scoperows, $submitted);

    // A quiz with attempts in progress is only written when forced.
    $force = optional_param('force', 0, PARAM_INT);
    $haschanges = (bool)array_filter(
        $plan,
        static fn($item) => ($item->changes || $item->access) && (!$item->live || $force)
    );
    echo '<h3>' . get_string(
        $haschanges ? 'examsettings_confirmheading' : 'examsettings_noneheading',
        $component
    ) . '</h3>';
    foreach ($problems as $problem) {
        echo $OUTPUT->notification($problem, 'error');
    }

    $changing = [];
    $unchanged = 0;
    $blocked = 0;
    foreach ($plan as $quizid => $item) {
        if (!$item->changes && !$item->access) {
            if ($item->handset) {
                echo $OUTPUT->notification(get_string(
                    'examsettings_handset_quiz',
                    $component,
                    s($item->quiz->name)
                ), 'warning');
            }
            $unchanged++;
            continue;
        }
        if ($item->live > 0) {
            $blocked++;
        }
        $changing[$quizid] = $item;
    }

    if (!$changing) {
        // With nothing matched, "already match" would contradict the
        // problems printed above.
        if ($unchanged && !$problems) {
            echo $OUTPUT->notification(get_string('examsettings_nochanges', $component, $unchanged), 'info');
        }
        // The browser's history keeps what was typed, so a problem can be
        // corrected without typing the line again; the link is the fallback.
        echo '<a href="' . new moodle_url($baseurl, $viewparams) . '" class="btn btn-secondary"'
            . ' data-mh-back="1">' . get_string('back') . '</a>';
        echo $OUTPUT->footer();
        die();
    }

    // Other upcoming classes on a quiz being written, taken from the rows the
    // grid works from, bound in memory as there, so a class whose binding is
    // only stored by Apply is counted too. Dates in the site's time zone, as
    // the grid shows them. Nothing is said when nothing will be written.
    $fmtday = get_string('strftimedateshort', 'langconfig');
    $servertz = core_date::get_server_timezone();
    $from = (new DateTime('yesterday', core_date::get_server_timezone_object()))->getTimestamp();
    $coursenames = [];
    foreach ($haschanges ? $changing : [] as $item) {
        $mine = array_flip(array_map(static fn($row) => (int)$row->id, $item->rows));
        $others = [];
        foreach ($scoperows as $other) {
            if (
                (int)$other->cmid === (int)$item->cm->id && !isset($mine[(int)$other->id])
                    && (int)$other->sittingdate >= $from
            ) {
                $others[] = $other->groupname . ' (' . userdate((int)$other->sittingdate, $fmtday, $servertz) . ')';
            }
        }
        if ($others) {
            $cid = (int)$item->cm->course;
            if (!isset($coursenames[$cid])) {
                $coursenames[$cid] = (string)$DB->get_field('course', 'fullname', ['id' => $cid]);
            }
            echo $OUTPUT->notification(get_string('examsettings_alsosat', $component, (object)[
                'quiz'    => s($item->quiz->name),
                'course'  => s($coursenames[$cid]),
                'classes' => s(implode(', ', $others)),
            ]), 'warning');
        }
    }

    echo '<table class="table table-sm">';
    echo '<thead><tr>';
    echo '<th>' . get_string('examsettings_col_class', $component) . '</th>';
    echo '<th>' . get_string('examsettings_col_quiz', $component) . '</th>';
    echo '<th>' . get_string('examsettings_col_change', $component) . '</th>';
    echo '</tr></thead><tbody>';
    $fmt = get_string('strftimedatetimeshort', 'langconfig');
    foreach ($changing as $item) {
        echo '<tr>';
        echo '<td>' . s(local_meetinghouse_transcript_exam_settings_classes($item->rows)) . '<br><small>'
            . s(local_meetinghouse_transcript_exam_settings_label($item->row)) . '</small></td>';
        echo '<td>' . s($item->quiz->name);
        if ($item->live > 0) {
            echo '<br><span class="badge text-bg-warning">'
                . get_string('examsettings_state_live', $component, $item->live) . '</span>';
        }
        echo '</td>';

        echo '<td><ul class="mb-0 ps-3">';
        foreach ($item->changes as $field => $pair) {
            [$was, $now] = $pair;
            if ($field === 'password') {
                $line = get_string(
                    'examsettings_diff_password_' . ($now ? ($was ? 'changed' : 'set') : 'cleared'),
                    $component
                );
            } else if ($field === 'timelimit') {
                $line = get_string(
                    'examsettings_diff_timelimit',
                    $component,
                    (object)['was' => intdiv($was, MINSECS), 'now' => intdiv($now, MINSECS)]
                );
            } else {
                $line = get_string('examsettings_diff_' . $field, $component, (object)[
                    'was' => $was ? userdate($was, $fmt, $servertz) : '-',
                    'now' => $now ? userdate($now, $fmt, $servertz) : '-',
                ]);
            }
            echo '<li>' . $line . '</li>';
        }
        if ($item->access) {
            [$insql, $inparams] = $DB->get_in_or_equal($item->access->groupids);
            $names = $DB->get_fieldset_select('groups', 'name', "id $insql", $inparams);
            sort($names);
            echo '<li>' . get_string('examsettings_diff_access', $component, s(implode(', ', $names))) . '</li>';
        } else if ($item->handset) {
            echo '<li class="text-warning">' . get_string('examsettings_diff_handset', $component) . '</li>';
        }
        $othercourse = [];
        foreach ($item->rows as $row) {
            if ((int)$row->courseid !== (int)$item->cm->course) {
                $othercourse[(string)$row->groupname] = (string)$row->groupname;
            }
        }
        if ($othercourse) {
            echo '<li class="text-warning">'
                . get_string('examsettings_othercourse', $component, s(implode(', ', $othercourse))) . '</li>';
        }
        if ($item->overrides) {
            echo '<li class="text-warning">'
                . get_string('examsettings_overrides_present', $component, $item->overrides) . '</li>';
        }
        echo '</ul></td>';
        echo '</tr>';
    }
    echo '</tbody></table>';

    if ($unchanged) {
        echo '<p class="text-muted">' . get_string('examsettings_alsounchanged', $component, $unchanged) . '</p>';
    }
    if ($blocked) {
        echo $OUTPUT->notification(get_string(
            $force ? 'examsettings_blocked_forced' : 'examsettings_blocked',
            $component,
            $blocked
        ), 'warning');
    }
    if (!$haschanges) {
        // Every change shown is held back by attempts in progress, so there
        // is nothing for Apply to do. The browser's own history keeps what
        // was typed in the grid; the link is the fallback.
        echo '<a href="' . new moodle_url($baseurl, $viewparams) . '" class="btn btn-secondary"'
            . ' data-mh-back="1">' . get_string('back') . '</a>';
        echo $OUTPUT->footer();
        die();
    }

    // Replay the reviewed values so Apply writes exactly what was shown
    // rather than re-reading a grid that could have moved. Every class of
    // a quiz is replayed: lines at different times fold into one quiz only
    // when both are posted, and the access rule is built from them all.
    echo '<form method="post" action="' . $baseurl . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="apply">';
    if ($force) {
        echo '<input type="hidden" name="force" value="1">';
    }
    foreach ($viewparams as $key => $value) {
        echo '<input type="hidden" name="' . s($key) . '" value="' . s($value) . '">';
    }
    foreach ($changing as $item) {
        foreach ($item->rows as $itemrow) {
            $sid = (int)$itemrow->id;
            echo '<input type="hidden" name="include[' . $sid . ']" value="1">';
            echo '<input type="hidden" name="previewcmid[' . $sid . ']" value="' . (int)$item->cm->id . '">';
            echo '<input type="hidden" name="timeopen[' . $sid . ']" value="'
                . local_meetinghouse_transcript_exam_settings_local((int)$item->settings['timeopen']) . '">';
            echo '<input type="hidden" name="timeclose[' . $sid . ']" value="'
                . local_meetinghouse_transcript_exam_settings_local((int)$item->settings['timeclose']) . '">';
            echo '<input type="hidden" name="timelimit[' . $sid . ']" value="'
                . intdiv((int)$item->settings['timelimit'], MINSECS) . '">';
            echo '<input type="hidden" name="password[' . $sid . ']" value="' . s($item->settings['password']) . '">';
        }
    }
    // Last field: a replay cut short by the server's input limit could lose
    // a password and clear it, so a post without this is refused.
    echo '<input type="hidden" name="formcomplete" value="1">';
    echo '<button type="submit" class="btn btn-primary me-2">' . get_string('examsettings_confirm', $component) . '</button>';
    echo '<a href="' . new moodle_url($baseurl, $viewparams) . '" class="btn btn-secondary"'
        . ' data-mh-back="1">' . get_string('cancel') . '</a>';
    echo '</form>';
    echo $OUTPUT->footer();
    die();
}

$cohorts = local_meetinghouse_transcript_exam_settings_cohorts();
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

echo '<form method="get" class="d-flex flex-wrap align-items-center gap-2 mb-3">';
echo '<label for="mh-es-cohort" class="me-1">' . get_string('cohort', 'cohort') . '</label>';
echo '<select id="mh-es-cohort" name="cohortid" class="form-select w-auto me-3">';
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

$targetids = ($cohortid === -1) ? $activeids : ($cohortid > 0 && isset($cohorts[$cohortid]) ? [$cohortid] : []);
if ($targetids) {
    [$insql, $inparams] = $DB->get_in_or_equal($targetids, SQL_PARAMS_NAMED);
    $grouplist = $DB->get_records_sql(
        "SELECT DISTINCT g.id, g.name
           FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
           JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
           JOIN {groups} g ON g.id = sg.groupid
          WHERE s.cohortid $insql
       ORDER BY g.name",
        $inparams
    );
    echo '<label for="mh-es-group" class="me-1">' . get_string('group') . '</label>';
    echo '<select id="mh-es-group" name="groupid" class="form-select w-auto me-3">';
    echo '<option value="0">' . get_string('sched_allgroups', $component) . '</option>';
    foreach ($grouplist as $g) {
        $sel = ((int)$g->id === $groupid) ? ' selected' : '';
        echo '<option value="' . (int)$g->id . '"' . $sel . '>' . s($g->name) . '</option>';
    }
    echo '</select>';
}

echo '<label for="mh-es-window" class="me-1">' . get_string('sched_show', $component) . '</label>';
echo '<select id="mh-es-window" name="window" class="form-select w-auto me-3">';
$windowlabels = [
    'next'     => get_string('examsettings_window_next', $component),
    'upcoming' => get_string('sched_window_upcoming', $component),
    'past'     => get_string('sched_window_past', $component),
    'all'      => get_string('sched_window_all', $component),
];
foreach ($windowlabels as $option => $label) {
    $sel = ($window === $option) ? ' selected' : '';
    echo '<option value="' . $option . '"' . $sel . '>' . $label . '</option>';
}
echo '</select>';
// A plain submit button applies the pickers, so they need no script.
echo '<button type="submit" class="btn btn-primary btn-sm me-3">' . get_string('apply', $component) . '</button>';
echo '<a href="' . new moodle_url('/local/meetinghouse_transcript/exam_quizmap.php')
    . '" class="btn btn-outline-secondary btn-sm me-2">' . get_string('quizmap_title', $component) . '</a>';
echo '<a href="' . new moodle_url('/local/meetinghouse_transcript/exam_schedule.php')
    . '" class="btn btn-outline-secondary btn-sm">' . get_string('examschedule', $component) . '</a>';
echo '</form>';

if (!$targetids) {
    echo $OUTPUT->notification(get_string('sched_pickcohort', $component), 'info');
    echo $OUTPUT->footer();
    die();
}

$rows = local_meetinghouse_transcript_exam_settings_rows($targetids, $groupid, $window);
if (!$rows) {
    echo $OUTPUT->notification(get_string('examsettings_norows', $component), 'info');
    echo $OUTPUT->footer();
    die();
}

// Sittings planned before their course was mapped show their quiz here
// rather than waiting for a regeneration. Done before folding, because the
// fold is on the quiz a row lands on. A plain page load stores nothing; the
// binding is written when the settings are applied.
foreach ($rows as $row) {
    if (empty($row->cmid)) {
        exam_quiz_manager::bind_sitting($row, false);
    }
}

$folded = [];
$covers = [];
$firstoffold = [];
$twowindows = [];
$firstkey = [];
foreach ($rows as $row) {
    $key = local_meetinghouse_transcript_exam_settings_foldkey($row);
    if ($key === '') {
        continue;
    }
    if (!isset($firstoffold[$key])) {
        $firstoffold[$key] = $row;
    } else {
        $covers[(int)$firstoffold[$key]->id][] = $row;
        $folded[(int)$row->id] = true;
    }
    // One quiz at two moments is the case a fold cannot absorb: a quiz
    // holds one window, so only one of the lines can be applied at once.
    $cmid = (int)$row->cmid;
    if (!isset($firstkey[$cmid])) {
        $firstkey[$cmid] = $key;
    } else if ($firstkey[$cmid] !== $key) {
        $twowindows[$cmid] = $cmid;
    }
}

echo '<p>' . get_string('examsettings_intro', $component) . '</p>';

echo '<form method="post" action="' . $baseurl . '">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="preview">';
foreach ($viewparams as $key => $value) {
    echo '<input type="hidden" name="' . s($key) . '" value="' . s($value) . '">';
}

echo '<div class="table-responsive"><table class="table table-sm">';
echo '<thead><tr>';
foreach (['apply', 'when', 'class', 'exam', 'quiz', 'open', 'close', 'limit', 'password', 'state'] as $col) {
    echo '<th>' . get_string('examsettings_col_' . $col, $component);
    if (in_array($col, ['when', 'open', 'close'], true)) {
        echo '<br><small class="fw-normal text-muted">' . s(core_date::get_server_timezone()) . '</small>';
    }
    echo '</th>';
}
echo '</tr></thead><tbody>';

$unbound = 0;
$lastdate = null;
$band = 0;
foreach ($rows as $row) {
    $sid = (int)$row->id;
    if (isset($folded[$sid])) {
        continue;
    }
    if ($lastdate !== null && (int)$row->sittingdate !== $lastdate) {
        $band = 1 - $band;
    }
    $lastdate = (int)$row->sittingdate;

    $quiz = null;
    $configured = false;
    if (!empty($row->cmid)) {
        $cm = $DB->get_record('course_modules', ['id' => $row->cmid], 'id, instance, deletioninprogress, availability');
        if ($cm && !$cm->deletioninprogress) {
            $quiz = $DB->get_record(
                'quiz',
                ['id' => $cm->instance],
                'id, name, timeopen, timeclose, timelimit, password'
            );
            // A class the quiz's access rule leaves out still needs an
            // Apply, whatever the window says.
            $configured = $quiz && exam_quiz_manager::configured_for($quiz, $row)
                && exam_quiz_manager::group_admitted((string)$cm->availability, (int)$row->groupid);
        }
    }

    // What is live wins where it belongs to this sitting, since the usual
    // pass is a small correction. Dates and a password left from an
    // earlier round fall back to the schedule: that round's students
    // already know the password.
    [$defopen, $defclose] = exam_quiz_manager::default_window($row);
    $open = $configured ? (int)$quiz->timeopen : $defopen;
    $close = $configured && $quiz->timeclose ? (int)$quiz->timeclose : $defclose;
    if ($configured && $quiz->timelimit) {
        $limit = (int)$quiz->timelimit;
    } else if (!empty($row->duration) && empty($row->perstudent)) {
        $limit = (int)$row->duration * MINSECS;
    } else {
        $limit = $quiz ? (int)$quiz->timelimit : 0;
    }
    $password = $configured ? (string)$quiz->password : '';

    echo '<tr' . ($band ? ' class="table-active"' : '') . '>';
    echo '<td>';
    if ($quiz) {
        echo '<input type="checkbox" name="include[' . $sid . ']" value="1" checked aria-label="'
            . s(get_string('examsettings_col_apply', $component)) . '">';
    } else {
        echo '-';
    }
    echo '</td>';

    echo '<td>' . ($row->sittingdate ? userdate(
        $row->sittingdate,
        get_string('strftimedateshort', 'langconfig'),
        core_date::get_server_timezone()
    ) : '')
        . '<br><small>' . ($row->starttime !== null
            ? sprintf('%02d:%02d', intdiv((int)$row->starttime, 60), (int)$row->starttime % 60) : '')
        . '</small></td>';

    $classnames = [(string)$row->groupname];
    $cohortnames = [(string)$row->cohortname => (string)$row->cohortname];
    $mine = local_meetinghouse_transcript_exam_settings_label($row);
    $also = [];
    foreach ($covers[$sid] ?? [] as $other) {
        $classnames[] = (string)$other->groupname;
        $cohortnames[(string)$other->cohortname] = (string)$other->cohortname;
        $label = local_meetinghouse_transcript_exam_settings_label($other);
        if ($label !== $mine) {
            $also[$label] = $label;
        }
    }
    echo '<td>' . s(implode(', ', $classnames)) . '<br><small>' . s(implode(', ', $cohortnames)) . '</small></td>';
    echo '<td>' . s($row->examnumber . strtolower((string)$row->part) . ' ' . $row->examname)
        . '<br><small>' . s($row->component) . '</small>';
    // Two cohorts at different points in their program can meet on one
    // paper: one exam to run, two numbers to read.
    if ($also) {
        echo '<br><small class="text-muted">'
            . s(get_string('examsettings_alsocovers', $component, implode(', ', $also))) . '</small>';
    }
    echo '</td>';

    echo '<td>';
    if ($quiz) {
        echo '<a href="' . new moodle_url('/mod/quiz/view.php', ['id' => $row->cmid]) . '" target="_blank">'
            . s($quiz->name) . '</a>';
    } else {
        $unbound++;
        echo '<span class="text-danger">' . get_string('examsettings_unbound', $component) . '</span>';
    }
    echo '</td>';

    $disabled = $quiz ? '' : ' disabled';
    echo '<td><input type="datetime-local" class="form-control form-control-sm" name="timeopen[' . $sid . ']" value="'
        . local_meetinghouse_transcript_exam_settings_local($open) . '"' . $disabled . ' aria-label="'
        . s(get_string('examsettings_col_open', $component)) . '"></td>';
    echo '<td><input type="datetime-local" class="form-control form-control-sm" name="timeclose[' . $sid . ']" value="'
        . local_meetinghouse_transcript_exam_settings_local($close) . '"' . $disabled . ' aria-label="'
        . s(get_string('examsettings_col_close', $component)) . '"></td>';
    echo '<td><input type="number" min="0" class="form-control form-control-sm" style="width:5rem" name="timelimit['
        . $sid . ']" value="' . ($limit ? intdiv($limit, MINSECS) : '') . '"' . $disabled . ' aria-label="'
        . s(get_string('examsettings_col_limit', $component)) . '"></td>';
    echo '<td><input type="text" class="form-control form-control-sm" style="width:8rem" name="password[' . $sid
        . ']" value="' . s($password) . '"' . $disabled . ' autocomplete="off" aria-label="'
        . s(get_string('examsettings_col_password', $component)) . '"></td>';

    echo '<td>';
    if (!$quiz) {
        echo '<span class="badge text-bg-danger">' . get_string('examsettings_state_nobinding', $component) . '</span>';
    } else {
        $live = exam_quiz_manager::live_attempts((int)$quiz->id);
        if ($live > 0) {
            echo '<span class="badge text-bg-warning">' . get_string('examsettings_state_live', $component, $live) . '</span>';
        } else if ($configured) {
            echo '<span class="badge text-bg-success">' . get_string('examsettings_state_configured', $component) . '</span>';
        } else {
            echo '<span class="badge text-bg-secondary">' . get_string('examsettings_state_new', $component) . '</span>';
        }
        $overrides = exam_quiz_manager::override_count((int)$quiz->id);
        if ($overrides) {
            echo ' <span class="badge text-bg-warning">'
                . get_string('examsettings_state_overrides', $component, $overrides) . '</span>';
        }
    }
    echo '</td>';
    echo '</tr>';
}
echo '</tbody></table></div>';

if ($unbound) {
    echo $OUTPUT->notification(get_string('examsettings_someunbound', $component, $unbound), 'warning');
}
if ($twowindows) {
    [$insql, $inparams] = $DB->get_in_or_equal(array_values($twowindows));
    // Named with the course: quiz names repeat from course to course.
    $names = $DB->get_fieldset_sql("SELECT " . $DB->sql_concat('q.name', "' ('", 'c.fullname', "')'") . "
                                      FROM {course_modules} cm
                                      JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                                      JOIN {quiz} q ON q.id = cm.instance
                                      JOIN {course} c ON c.id = cm.course
                                     WHERE cm.id $insql
                                  ORDER BY q.name, c.fullname", $inparams);
    echo $OUTPUT->notification(get_string('examsettings_twowindows', $component, s(implode(', ', $names))), 'warning');
}

echo '<div class="d-flex flex-wrap align-items-center gap-3 mb-3">';
echo '<button type="submit" class="btn btn-primary">' . get_string('examsettings_review', $component) . '</button>';
echo '<div class="form-check mb-0"><input type="checkbox" class="form-check-input" id="mh-es-force" name="force" value="1">'
    . '<label class="form-check-label" for="mh-es-force">' . get_string('examsettings_force', $component) . '</label></div>';
echo '</div>';
echo '<p class="text-muted"><small>' . get_string('examsettings_applyhelp', $component) . '</small></p>';
echo '<input type="hidden" name="formcomplete" value="1">';
echo '</form>';

echo $OUTPUT->footer();
