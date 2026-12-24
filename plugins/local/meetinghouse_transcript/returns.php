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
 * Bring a student back.
 *
 * URL: /local/meetinghouse_transcript/returns.php?userid=N
 *
 * Shows where a student who left or was dismissed stands in each program, and
 * offers the ways back: into the same running program (route=resume), or into
 * a later one (route=later) where they left off, by a new placement test or by
 * an outside score. Each way shows what it will do before it is confirmed.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\return_engine;
use local_meetinghouse_transcript\school_scope;

require_login(null, false);
$context = context_system::instance();
require_capability(return_engine::CAPABILITY, $context);

$userid = optional_param('userid', 0, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$route = optional_param('route', '', PARAM_ALPHA);
$query = trim(optional_param('q', '', PARAM_TEXT));

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/returns.php');
$studenturl = new moodle_url($baseurl, ['userid' => $userid]);
$PAGE->set_url($baseurl, array_filter(['userid' => $userid, 'route' => $route, 'cohortid' => $cohortid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('return_pagetitle', $component));
$PAGE->set_heading(get_string('return_pagetitle', $component));

if (school_scope::is_empty()) {
    if (data_submitted()) {
        throw new moodle_exception('return_err_nostudent', $component);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    die();
}

$user = $userid ? return_engine::require_student($userid) : null;

if ($user && data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    $note = optional_param('note', '', PARAM_TEXT);
    try {
        if ($action === 'resume') {
            $done = return_engine::resume($userid, $cohortid, $note);
            $message = $done->plan->class
                ? get_string('return_done_class', $component, $done->plan->class->name)
                : get_string('return_done_reversed', $component);
        } else if ($action === 'later') {
            $done = return_engine::later($userid, $cohortid, required_param('way', PARAM_ALPHA), (object) [
                'classid' => optional_param('classid', 0, PARAM_INT),
                'testid' => optional_param('testid', 0, PARAM_INT),
                'resultid' => optional_param('resultid', 0, PARAM_INT),
                'note' => $note,
            ]);
            $message = $done->class ? get_string('return_done_class', $component, $done->class->name)
                : get_string('return_done_retest', $component);
        } else if ($action === 'place') {
            $done = return_engine::place_waiting(
                required_param('returnid', PARAM_INT),
                $userid,
                optional_param('classid', 0, PARAM_INT),
                $note
            );
            $message = get_string('return_done_class', $component, $done->class->name);
        } else {
            throw new moodle_exception('return_err_noroute', $component);
        }
        redirect($studenturl, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        redirect($PAGE->url, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
    }
}

$day = static fn(int $time): string => $time ? schedule_day::format($time, get_string('strftimedate', 'langconfig')) : '-';
$classlabel = static function (stdClass $class) use ($component): string {
    $details = [$class->course];
    if ($class->level !== null) {
        $details[] = $class->level;
    }
    $details[] = get_string('return_step', $component, $class);
    return $class->name . ' (' . implode(', ', $details) . ')';
};
$options = static fn(array $classes, array $fits): array => array_values(array_map(static fn($class) => [
    'value' => $class->groupid,
    'label' => $classlabel($class)
        . (in_array($class->groupid, $fits, true) ? ' - ' . get_string('return_suggested', $component) : ''),
], $classes));

$data = [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'query' => $query,
    'userid' => $userid,
];

if (!$user) {
    if ($query !== '') {
        $found = core_text::strlen($query) >= 2 ? return_engine::search($query) : [];
        $data['searched'] = true;
        $data['found'] = array_values(array_map(static fn($match) => [
            'name' => fullname($match),
            'idnumber' => $match->idnumber,
            'url' => (new moodle_url($baseurl, ['userid' => $match->id]))->out(false),
        ], $found));
        $data['hasfound'] = (bool) $found;
    }
} else {
    $programs = return_engine::standing($userid);
    $rows = [];
    foreach ($programs as $program) {
        [$total, $absence] = return_engine::figures($userid, $program);
        $resumable = $program->status === return_engine::DISMISSED
            || ($program->status === return_engine::LEFT && $program->ended === null);
        $rows[] = [
            'program' => $program->name,
            'status' => get_string('return_status_' . ($program->ended !== null && $program->status === return_engine::CURRENT
                ? 'stayed' : $program->status), $component),
            'running' => $program->ended === null ? get_string('return_running', $component)
                : get_string('return_ended', $component, $day($program->ended)),
            'lastclass' => $program->last ? $classlabel($program->last) : '-',
            'left' => $day(return_engine::left_at($userid, $program)),
            'total' => $total === null ? '-' : format_float($total, 1) . '%',
            'absence' => $absence === null ? '-' : format_float($absence, 1) . '%',
            'resumeurl' => $resumable ? (new moodle_url($studenturl, ['route' => 'resume',
                'cohortid' => $program->cohortid]))->out(false) : '',
        ];
    }
    $data['student'] = ['name' => fullname($user), 'idnumber' => $user->idnumber, 'suspended' => (bool) $user->suspended,
        'programs' => $rows];

    if ($route === 'resume') {
        $plan = return_engine::plan_resume($userid, $cohortid);
        $lines = [];
        if ($plan->blocked === '') {
            if ($plan->class) {
                $moved = $plan->class->groupid !== $plan->held->groupid;
                $lines[] = get_string($moved ? 'return_line_follow' : 'return_line_sameclass', $component, (object) [
                    'from' => $classlabel($plan->held), 'to' => $classlabel($plan->class)]);
                $lines[] = $plan->missed ? get_string('return_line_missed', $component, implode(', ', $plan->missed))
                    : get_string('return_line_nomissed', $component);
            } else {
                $lines[] = get_string($plan->program->ended ? 'return_line_ended' : 'return_line_noclass', $component);
            }
            if ($plan->reactivate) {
                $lines[] = get_string('return_line_reactivate', $component);
            }
        }
        $data['resume'] = ['program' => $plan->program->name ?? '', 'cohortid' => $cohortid, 'lines' => $lines,
            'blocked' => $plan->blocked === '' ? '' : get_string('return_err_' . $plan->blocked, $component),
            'cancelurl' => $studenturl->out(false)];
    }

    $history = return_engine::history($userid);
    $cohortnames = array_map(static fn($cohort) => format_string($cohort->name), $DB->get_records_list(
        'cohort',
        'id',
        array_unique(array_merge(array_column($history, 'fromcohortid'), array_column($history, 'tocohortid'))),
        '',
        'id, name'
    ));
    $people = \core\user::get_users_by_id(array_filter(array_merge(
        array_column($history, 'createdby'),
        array_column($history, 'placedby')
    )));
    $waiting = [];
    $past = [];
    foreach ($history as $row) {
        $open = $row->route === return_engine::ROUTE_RETEST && !(int) $row->timeplaced;
        if ($open) {
            $plan = return_engine::plan_place($row);
            $level = $plan->result ? \local_meetinghouse_core\cefr_mapper::display_label($plan->result->label) : '';
            $waiting[] = [
                'id' => (int) $row->id,
                'program' => $cohortnames[$row->tocohortid] ?? '',
                'test' => format_string((string) $DB->get_field('mhcat', 'name', ['id' => $row->catquizid])),
                'result' => $plan->result ? get_string('return_waiting_result', $component, (object) [
                    'level' => $level, 'date' => $day((int) $plan->result->timefinished)])
                    : get_string('return_waiting_notsat', $component),
                'left' => $row->leftclass,
                'leaving' => implode(', ', array_column($plan->leaving, 'name')),
                'classes' => $options($plan->classes, $plan->fits),
                'blocked' => $plan->blocked === '' ? ($plan->classes ? '' : get_string('return_noclasses', $component))
                    : get_string('return_err_' . $plan->blocked, $component),
            ];
        }
        $by = $people[(int) $row->createdby] ?? null;
        $past[] = [
            'when' => $day((int) $row->timecreated),
            'route' => get_string('return_route_' . $row->route, $component),
            'from' => $cohortnames[$row->fromcohortid] ?? '-',
            'to' => $cohortnames[$row->tocohortid] ?? '-',
            'class' => $open ? get_string('return_waiting', $component) : ($row->classname ?? '-'),
            'result' => $row->result ? ($row->route === return_engine::ROUTE_RETEST
                ? \local_meetinghouse_core\cefr_mapper::display_label($row->result) : $row->result) : '-',
            'by' => $by ? fullname($by) : '-',
            'note' => trim($row->note . "\n" . $row->placenote),
        ];
    }
    $data['waiting'] = $waiting;
    $data['history'] = $past;
    $data['hashistory'] = (bool) $past;

    $targets = return_engine::targets($userid);
    $data['hastargets'] = (bool) $targets;
    $data['targets'] = array_map(static fn($id, $name) => ['value' => $id, 'label' => $name,
        'selected' => $route === 'later' && $id === $cohortid], array_keys($targets), $targets);

    if ($route === 'later') {
        $plan = return_engine::plan_later($userid, $cohortid);
        $blocked = $plan->blocked === '' && $plan->waiting ? 'alreadywaiting' : $plan->blocked;
        $lines = [];
        if ($blocked === '') {
            $lines[] = $plan->left ? get_string('return_line_left', $component, (object) [
                'class' => $classlabel($plan->left), 'program' => $plan->from->name])
                : get_string('return_line_neverplaced', $component);
            foreach ($plan->leaving as $program) {
                $lines[] = get_string('return_line_leaving', $component, $program->name);
            }
            if ($plan->reactivate) {
                $lines[] = get_string('return_line_reactivate', $component);
            }
        }
        $scores = [];
        foreach ($blocked === '' ? return_engine::scores($userid) : [] as $score) {
            $fits = array_intersect_key($plan->classes, array_flip(return_engine::at_level($plan->classes, $score->rank)));
            $scores[] = ['value' => (int) $score->id, 'label' => get_string('return_score_option', $component, (object) [
                'exam' => $score->label,
                'score' => $score->overall === null ? '-' : catalog::fmt((float) $score->overall),
                'level' => $score->level,
                'date' => register::date_from_store((int) $score->testdate),
                'classes' => $fits ? implode(', ', array_column($fits, 'name')) : '-',
            ])];
        }
        $tests = $blocked === '' ? return_engine::placement_tests($userid, $cohortid) : [];
        $data['later'] = [
            'program' => $targets[$cohortid] ?? '',
            'cohortid' => $cohortid,
            'blocked' => $blocked === '' ? '' : get_string('return_err_' . $blocked, $component),
            'lines' => $lines,
            'hasclasses' => (bool) $plan->classes,
            'sameclasses' => $options($plan->classes, return_engine::same_place($plan->classes, $plan->left)),
            'classes' => $options($plan->classes, []),
            'hasscores' => (bool) $scores,
            'scores' => $scores,
            'scoresurl' => register::is_staff()
                ? (new moodle_url('/local/meetinghouse_transcript/extexams.php', ['userid' => $userid]))->out(false) : '',
            'hastests' => (bool) $tests,
            'tests' => array_map(static fn($id, $name) => ['value' => $id, 'label' => $name], array_keys($tests), $tests),
            'months' => \local_meetinghouse_transcript\extexam\placement_check::window_months(),
        ];
    }
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/returns', $data);
echo $OUTPUT->footer();
