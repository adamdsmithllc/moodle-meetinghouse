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
 * Issued documents: a student's transcripts and certificates, and giving one again.
 *
 * Three views on one address: find a student, the list of a student's documents with what was done with them,
 * and one document (id) to give again as it was or to replace by one with today's figures.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\issued_documents;
use local_meetinghouse_transcript\school_scope;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:generate', $context);
// The same paper again is for whoever may issue one. Taking a document out of force is for the office that runs
// the end of a program, and a client's own staff never do it.
$mayreplace = has_capability('local/meetinghouse_transcript:manage', $context);

$id = optional_param('id', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$search = trim(optional_param('q', '', PARAM_TEXT));

$self = '/local/meetinghouse_transcript/documents.php';
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url($self, array_filter(['id' => $id, 'userid' => $userid, 'q' => $search])));
$PAGE->set_title(get_string('docs_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('docs_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$str = fn(string $key, $a = null): string => get_string($key, 'local_meetinghouse_transcript', $a);
$datetime = fn($time): string => userdate((int) $time, get_string('strftimedatetimeshort', 'langconfig'));
$kind = fn(stdClass $issue): string => $str(
    ['pdf' => 'transcript', 'certificate' => 'certificate', 'screen' => 'docs_kind_screen'][$issue->format] ?? 'docs_kind_csv'
);
$person = function ($userid): string {
    static $names = [];
    if (!$userid) {
        return get_string('docs_bysystem', 'local_meetinghouse_transcript');
    }
    if (!isset($names[$userid])) {
        $user = core_user::get_user((int) $userid);
        $names[$userid] = $user ? fullname($user) : get_string('unknown', 'local_meetinghouse_transcript');
    }
    return $names[$userid];
};

// A document or a student of another school is answered like one that does not exist.
$issue = null;
if ($id) {
    $issue = $DB->get_record('local_meetinghouse_transcript_issues', ['id' => $id]);
    if (!$issue || !$issue->userid || !issued_documents::can_reach($issue)) {
        throw new moodle_exception('docs_err_none', 'local_meetinghouse_transcript');
    }
    $userid = (int) $issue->userid;
}
$student = $userid ? $DB->get_record('user', ['id' => $userid, 'deleted' => 0]) : null;
if ($userid && (!$student || !school_scope::can_see_user($userid))) {
    throw new moodle_exception('docs_err_none', 'local_meetinghouse_transcript');
}

$error = '';
$reason = '';
$action = $mayreplace ? '' : 'same';
if ($issue && data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    $reason = trim(optional_param('reason', '', PARAM_TEXT));
    if ($reason === '') {
        $error = $str('docs_err_reason');
    } else {
        $file = $action === 'new' ? issued_documents::replace($issue, $reason) : issued_documents::give_again($issue, $reason);
        send_stored_file($file, 0, 0, true, ['cacheability' => 'private']);
    }
}

echo $OUTPUT->header();

if ($issue) {
    echo $OUTPUT->heading($str('docs_again'));
    $refusal = issued_documents::refusal($issue);
    $hasfile = (bool) issued_documents::file($issue);
    $isdocument = isset(issued_documents::STUDENT_AREAS[$issue->format]);
    $cansame = $isdocument && $hasfile;
    $cannew = $mayreplace && $refusal === '';
    // With one thing left to do it is chosen already.
    $action = $action === '' && $cansame !== $cannew ? ($cannew ? 'new' : 'same') : $action;
    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/document_again', [
        'facts' => [
            ['label' => $str('student_name'), 'value' => fullname($student)],
            ['label' => $str('verify_document'), 'value' => $kind($issue)],
            ['label' => $str('verification_code'), 'value' => $issue->verifycode],
            ['label' => $str('generated_on'), 'value' => $datetime($issue->timecreated)],
            ['label' => $str('docs_issuedby'), 'value' => $person($issue->generatedby)],
        ],
        'replaced' => $issue->supersededat ? $str('docs_replacedon', $datetime($issue->supersededat)) : '',
        'notdocument' => !$isdocument,
        'form' => $cansame || $cannew,
        'action' => $PAGE->url->out(false),
        'sesskey' => sesskey(),
        'error' => $error,
        'reason' => $reason,
        'choices' => [
            [
                'value' => 'same', 'label' => $str('docs_same'), 'checked' => $cansame && $action === 'same',
                'disabled' => !$cansame, 'help' => $cansame ? $str('docs_same_help') : $str('docs_err_nofile'),
            ],
            [
                'value' => 'new', 'label' => $str('docs_new'), 'checked' => $cannew && $action === 'new',
                'disabled' => !$cannew,
                'help' => $cannew ? $str('docs_new_help') : $str($mayreplace ? ($refusal ?: 'docs_new_help') : 'docs_err_office'),
            ],
        ],
        'back' => (new moodle_url($self, ['userid' => $userid]))->out(false),
    ]);
} else if ($student) {
    echo $OUTPUT->heading($str('docs_heading', fullname($student)));
    $issues = issued_documents::for_student($userid);
    $successor = [];
    foreach ($issues as $row) {
        if ($row->reissueof) {
            $successor[(int) $row->reissueof] = $row->verifycode;
        }
    }
    $rows = [];
    foreach ($issues as $row) {
        $rows[] = [
            'kind' => $kind($row),
            'code' => $row->verifycode,
            'checkurl' => (new moodle_url('/local/meetinghouse_transcript/verify.php', ['code' => $row->verifycode]))->out(false),
            'name' => (string) $row->docname,
            'issued' => $datetime($row->timecreated),
            'by' => $person($row->generatedby),
            'replaced' => $row->supersededat ? $str('docs_replacedby', (object) [
                'date' => $datetime($row->supersededat),
                'code' => $successor[(int) $row->id] ?? '-',
            ]) : '',
            'againurl' => isset(issued_documents::STUDENT_AREAS[$row->format])
                ? (new moodle_url($self, ['id' => $row->id]))->out(false) : '',
        ];
    }
    $history = [];
    foreach (issued_documents::history($issues) as $row) {
        $history[] = [
            'when' => $datetime($row->timecreated),
            'who' => $person($row->doneby),
            'document' => $kind($issues[$row->issueid]) . ' ' . $issues[$row->issueid]->verifycode,
            'what' => $row->newissueid
                ? $str('docs_did_new', $issues[$row->newissueid]->verifycode ?? '-') : $str('docs_did_same'),
            'reason' => $row->reason,
        ];
    }
    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/documents_student', [
        'hasrows' => (bool) $rows, 'rows' => $rows,
        'hashistory' => (bool) $history, 'history' => $history,
        'back' => (new moodle_url($self))->out(false),
    ]);
} else {
    echo $OUTPUT->heading($str('docs_title'));
    if (school_scope::is_empty()) {
        echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
        echo $OUTPUT->footer();
        exit;
    }
    $rows = [];
    $most = issued_documents::MOST_STUDENTS;
    // One more than is shown, which tells that there are more.
    $found = $search === '' ? [] : issued_documents::students($search, $most + 1);
    foreach (array_slice($found, 0, $most) as $row) {
        $rows[] = [
            'name' => fullname($row),
            'url' => (new moodle_url($self, ['userid' => $row->id]))->out(false),
            'documents' => (int) $row->documents,
            'last' => $datetime($row->lastissued),
        ];
    }
    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/documents_find', [
        'action' => (new moodle_url($self))->out(false),
        'search' => $search,
        'searched' => $search !== '',
        'hasrows' => (bool) $rows,
        'rows' => $rows,
        'more' => count($found) > $most ? $str('docs_more', $most) : '',
    ]);
}

echo $OUTPUT->footer();
