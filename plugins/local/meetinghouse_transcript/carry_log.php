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
 * Grade carry-over record: what each Move or Promote carried into the new group.
 *
 * Grade carry-over record: what each Move or Promote carried into the new
 * scheme and what it left behind, student by student and exam by exam.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\exam_integrity;
use local_meetinghouse_transcript\grade_transfer_engine;
use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$batch = optional_param('batch', '', PARAM_ALPHANUMEXT);
$userid = optional_param('userid', 0, PARAM_INT);

$params = [];
if ($batch !== '') {
    $params['batch'] = $batch;
}
if ($userid > 0) {
    $params['userid'] = $userid;
}
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/carry_log.php', $params));
$PAGE->set_title(get_string('carry_log_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('carry_log_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('carry_log_title', 'local_meetinghouse_transcript'));

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

$where = [];
$sqlparams = [];
if ($batch !== '') {
    $where[] = 'c.batch = :batch';
    $sqlparams['batch'] = $batch;
}
if ($userid > 0) {
    $where[] = 'c.userid = :userid';
    $sqlparams['userid'] = $userid;
}
// A school member sees only their own students' rows.
[$scopesql, $scopeparams] = school_scope::user_in_sql('c.userid', 'cs');
if ($scopesql !== '') {
    $where[] = $scopesql;
    $sqlparams += $scopeparams;
}
// A student of two schools has rows in both: the program a grade was moved in says whose row it is.
[$scopesql, $scopeparams] = school_scope::cohort_in_sql('ds.cohortid', 'cd');
if ($scopesql !== '') {
    $where[] = "EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_schemes} ds WHERE ds.id = c.dstschemeid AND $scopesql)";
    $sqlparams += $scopeparams;
}
$wheresql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$userfields = \core_user\fields::for_name()->get_sql('u', false, 'u_', '', true)->selects;
$byfields = \core_user\fields::for_name()->get_sql('b', false, 'b_', '', true)->selects;
$rows = $DB->get_records_sql(
    "SELECT c.*, COALESCE(eg.flagged, 0) AS flagged, fg.name AS fromgroupname, tg.name AS togroupname $userfields $byfields
       FROM {local_meetinghouse_transcript_grade_carry} c
       JOIN {user} u ON u.id = c.userid
  LEFT JOIN {user} b ON b.id = c.carriedby
  LEFT JOIN {local_meetinghouse_transcript_exam_grades} eg ON eg.examid = c.srcexamid AND eg.userid = c.userid
  LEFT JOIN {groups} fg ON fg.id = c.fromgroupid
  LEFT JOIN {groups} tg ON tg.id = c.togroupid
     $wheresql
   ORDER BY c.timecarried DESC, c.id DESC",
    $sqlparams,
    0,
    500
);

// The From exam belongs to the source scheme, not to the group the student
// left: a second move records older copies whose scheme is two classes
// back. Label it with the groups attached to that scheme (its cohort when
// none are), and keep fromgroupid for the action itself.
$schemelabels = [];
$schemeids = array_unique(array_map(fn($r) => (int)$r->srcschemeid, $rows));
if ($schemeids) {
    [$insql, $inparams] = $DB->get_in_or_equal($schemeids, SQL_PARAMS_NAMED, 'sch');
    $schemegroups = $DB->get_records_sql(
        "SELECT sg.id, sg.schemeid, g.name
           FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
           JOIN {groups} g ON g.id = sg.groupid
          WHERE sg.schemeid $insql
       ORDER BY g.name ASC",
        $inparams
    );
    foreach ($schemegroups as $sg) {
        $schemelabels[(int)$sg->schemeid][] = format_string($sg->name);
    }
    $schemecohorts = $DB->get_records_sql(
        "SELECT s.id, c.name
           FROM {local_meetinghouse_transcript_exam_schemes} s
      LEFT JOIN {cohort} c ON c.id = s.cohortid
          WHERE s.id $insql",
        $inparams
    );
    foreach ($schemecohorts as $sc) {
        if (empty($schemelabels[(int)$sc->id]) && $sc->name !== null) {
            $schemelabels[(int)$sc->id][] = format_string($sc->name);
        }
    }
}

echo html_writer::tag('p', get_string('carry_log_desc', 'local_meetinghouse_transcript'));
if ($batch !== '' || $userid > 0) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/carry_log.php'),
        get_string('carry_log_showall', 'local_meetinghouse_transcript')
    ));
}

if (!$rows) {
    echo $OUTPUT->notification(get_string('carry_log_none', 'local_meetinghouse_transcript'), 'info');
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->head = [
    get_string('carry_col_when', 'local_meetinghouse_transcript'),
    get_string('carry_col_action', 'local_meetinghouse_transcript'),
    get_string('carry_col_student', 'local_meetinghouse_transcript'),
    get_string('carry_col_from', 'local_meetinghouse_transcript'),
    get_string('carry_col_score', 'local_meetinghouse_transcript'),
    get_string('carry_col_to', 'local_meetinghouse_transcript'),
    get_string('carry_col_outcome', 'local_meetinghouse_transcript'),
    get_string('carry_col_by', 'local_meetinghouse_transcript'),
];
$table->attributes['class'] = 'generaltable';
foreach ($rows as $r) {
    $student = (object)[];
    $actor = (object)[];
    foreach ((array)$r as $k => $v) {
        if (strpos($k, 'u_') === 0) {
            $student->{substr($k, 2)} = $v;
        } else if (strpos($k, 'b_') === 0) {
            $actor->{substr($k, 2)} = $v;
        }
    }
    $student->id = $r->userid;
    $from = format_string($r->srcexamname);
    if (!empty($schemelabels[(int)$r->srcschemeid])) {
        $from .= ' (' . implode(', ', $schemelabels[(int)$r->srcschemeid]) . ')';
    } else if ($r->fromgroupname !== null) {
        $from .= ' (' . format_string($r->fromgroupname) . ')';
    }
    $to = $r->dstexamname === null ? '' : format_string($r->dstexamname);
    if ($to !== '' && $r->togroupname !== null) {
        $to .= ' (' . format_string($r->togroupname) . ')';
    }
    if ($r->outcome === grade_transfer_engine::OUTCOME_CARRIED) {
        $outcome = get_string(
            'carry_outcome_carried',
            'local_meetinghouse_transcript',
            grade_transfer_engine::fmt($r->dstscore)
        );
    } else if ($r->outcome === grade_transfer_engine::OUTCOME_TAKEN) {
        // Nothing was lost here, so the row must not read as a grade to
        // enter by hand.
        $outcome = get_string('carry_outcome_taken', 'local_meetinghouse_transcript');
    } else {
        $outcome = get_string('carry_reason_' . $r->outcome, 'local_meetinghouse_transcript');
    }
    $table->data[] = [
        userdate($r->timecarried, '%Y-%m-%d %H:%M'),
        get_string('carry_action_' . $r->action, 'local_meetinghouse_transcript'),
        html_writer::link(new moodle_url(
            '/local/meetinghouse_transcript/carry_log.php',
            ['userid' => $r->userid]
        ), s(fullname($student))),
        $from,
        exam_integrity::score_html((object) ['score' => $r->srcscore, 'flagged' => $r->flagged])
            . '/' . grade_transfer_engine::fmt($r->srcmax),
        $to,
        $outcome,
        $r->carriedby ? s(fullname($actor)) : '',
    ];
}
echo html_writer::table($table);
echo $OUTPUT->footer();
