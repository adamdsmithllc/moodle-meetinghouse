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
 * Add, edit, delete, verify and unverify one English exam result.
 *
 *   ?userid=N                       step one of adding: pick the exam
 *   ?userid=N&exam=X[&variant=Y]    step two: the form for that exam
 *   ?id=N                           edit (the exam is fixed; Change exam goes back to step one)
 *   ?id=N&delete=1                  delete, after a confirmation
 *   ?id=N&verify=center|net         place a mark
 *   ?id=N&verify=center|net&unmark=1  remove a mark, with a reason
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
// The score report file manager's options use the repository constants.
require_once($CFG->dirroot . '/repository/lib.php');

use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\extexam\verification;
use local_meetinghouse_transcript\form\extexam_form;
use local_meetinghouse_transcript\form\extexam_verify_form;
use local_meetinghouse_transcript\output\extexam_display as D;

require_login();
$context = context_system::instance();
$component = 'local_meetinghouse_transcript';
// Strings about the second mark name its verifier through {$a}.
$str = fn(string $k, $a = null) => get_string(
    $k,
    $component,
    $a ?? \local_meetinghouse_transcript\extexam\verification::verifier_name()
);

$id      = optional_param('id', 0, PARAM_INT);
$userid  = optional_param('userid', 0, PARAM_INT);
$exam    = optional_param('exam', '', PARAM_ALPHANUMEXT);
$variant = optional_param('variant', '', PARAM_ALPHANUMEXT);
$pick    = optional_param('pick', '', PARAM_RAW_TRIMMED);
$change  = optional_param('change', 0, PARAM_BOOL);
$delete  = optional_param('delete', 0, PARAM_BOOL);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$verify  = optional_param('verify', '', PARAM_ALPHA);
$unmark  = optional_param('unmark', 0, PARAM_BOOL);

// Step one posts "code:variant" from one select, so exams and their versions sit in one list.
if ($pick !== '') {
    [$exam, $variant] = array_pad(explode(':', clean_param($pick, PARAM_RAW_TRIMMED), 2), 2, '');
    $exam = clean_param($exam, PARAM_ALPHANUMEXT);
    $variant = clean_param($variant, PARAM_ALPHANUMEXT);
}

$row = null;
if ($id) {
    // A row of another school fails exactly like a missing one.
    $row = register::get_visible($id);
    $userid = (int) $row->userid;
} else if (!$userid || !school_scope::can_see_user($userid)) {
    throw new moodle_exception('extexam_unknownuser', $component);
}
$student = $DB->get_record('user', ['id' => $userid, 'deleted' => 0], '*', MUST_EXIST);

$returnurl = new moodle_url('/local/meetinghouse_transcript/extexams.php', ['userid' => $userid]);
$pageparams = array_filter(['id' => $id, 'userid' => $id ? null : $userid, 'verify' => $verify ?: null,
    'unmark' => $unmark ?: null, 'delete' => $delete ?: null]);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/extexam_edit.php', $pageparams));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title($str('extexam_register'));
$PAGE->set_heading($str('extexam_register'));
$PAGE->navbar->add($str('extexam_register'), new moodle_url('/local/meetinghouse_transcript/extexams.php'));
$PAGE->navbar->add(fullname($student), $returnurl);

// Verify and unverify.
if ($verify !== '') {
    if (!$row || !in_array($verify, ['center', 'net'], true)) {
        throw new moodle_exception('extexam_notfound', $component);
    }
    $placed = !empty($row->{$verify . 'verifiedby'});
    if ($unmark) {
        if (!$placed) {
            throw new moodle_exception('extexam_err_nomark', $component);
        }
        $error = verification::can_unmark($row, $verify);
        if ($error !== null) {
            throw new moodle_exception($error, $component, '', verification::verifier_name());
        }
    } else {
        if ($placed) {
            throw new moodle_exception('extexam_err_alreadymarked', $component);
        }
        $error = verification::can_mark($row, $verify);
        // A verifier may attach the report they checked on this form, so a missing file is not yet a refusal.
        if ($error !== null && $error !== 'extexam_err_nofile') {
            echo $OUTPUT->header();
            echo $OUTPUT->notification($str($error), 'error');
            echo $OUTPUT->continue_button($returnurl);
            echo $OUTPUT->footer();
            exit;
        }
    }

    $files = D::files($row);
    $links = [];
    foreach ($files as $file) {
        $links[] = html_writer::link(
            moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                $component,
                'extexam_report',
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename(),
                true
            ),
            s($file->get_filename())
        );
    }
    $summary = html_writer::div(s(D::oneline($row, fullname($student))))
        . html_writer::div(s(D::parts($row, true)), 'small')
        . html_writer::div(s($str('extexam_reportref') . ': ' . ($row->reportref ?: '-')), 'small')
        . html_writer::div(D::state_html($row, true), 'mt-1');
    $form = new extexam_verify_form(null, [
        'kind' => $verify, 'unmark' => (bool) $unmark, 'summary' => $summary,
        'files' => implode('<br>', $links), 'hasref' => trim((string) $row->reportref) !== '',
        'hasfiles' => count($files) > 0,
    ]);
    $draft = file_get_submitted_draft_itemid('reportfiles');
    file_prepare_draft_area($draft, $context->id, $component, 'extexam_report', $row->id, register::file_options());
    $form->set_data(['id' => $row->id, 'verify' => $verify, 'unmark' => (int) $unmark, 'reportfiles' => $draft]);

    if ($form->is_cancelled()) {
        redirect($returnurl);
    }
    if ($data = $form->get_data()) {
        try {
            if ($unmark) {
                verification::unmark($row->id, $verify, trim($data->reason));
                redirect($returnurl, $str('extexam_unverified'), null, \core\output\notification::NOTIFY_SUCCESS);
            }
            register::attach_files($row->id, (int) $data->reportfiles);
            verification::mark($row->id, $verify, $data->method, trim((string) $data->note) ?: null);
            redirect($returnurl, $str('extexam_verified'), null, \core\output\notification::NOTIFY_SUCCESS);
        } catch (moodle_exception $e) {
            $failure = $e->getMessage();
        }
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str(($unmark ? 'extexam_unverify_' : 'extexam_verify_') . $verify));
    if (!empty($failure)) {
        echo $OUTPUT->notification(s($failure), 'error');
    }
    $form->display();
    if (($row->cefrbasis ?? '') === 'estimate') {
        echo html_writer::div(s($str('extexam_estimate_help')), 'small text-muted mt-3');
    }
    echo $OUTPUT->footer();
    exit;
}

// Everything below adds, edits or deletes, which only managers do.
require_capability('local/meetinghouse_transcript:manageextexams', $context);

// Delete.
if ($delete) {
    if (!$row) {
        throw new moodle_exception('extexam_notfound', $component);
    }
    if ($confirm && confirm_sesskey()) {
        register::delete($row->id);
        redirect($returnurl, $str('extexam_deleted'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        $str('extexam_delete_confirm', s(D::oneline($row, fullname($student)))),
        new moodle_url(
            '/local/meetinghouse_transcript/extexam_edit.php',
            ['id' => $row->id, 'delete' => 1, 'confirm' => 1, 'sesskey' => sesskey()]
        ),
        $returnurl
    );
    echo $OUTPUT->footer();
    exit;
}

// Step one: which exam.
if ($row && !$change && $exam === '') {
    $exam = $row->examcode;
    $variant = (string) ($row->examvariant ?? '');
}
if (
    $exam === '' || !catalog::exam($exam)
        || (catalog::has_variants($exam) && !catalog::variant($exam, $variant) && !($row && $variant === ''))
) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading($row ? $str('extexam_edit') : $str('extexam_add'));
    echo html_writer::tag('p', s(fullname($student)), ['class' => 'lead']);
    $groups = [];
    foreach (catalog::exams() as $code => $def) {
        $name = catalog::label($code, null);
        $options = [];
        if (catalog::has_variants($code)) {
            foreach (array_keys($def['variants']) as $v) {
                $options[$code . ':' . $v] = catalog::label($code, $v);
            }
        } else {
            $options[$code . ':'] = $name;
        }
        $groups[] = [$name => $options];
    }
    $current = $row ? $row->examcode . ':' . ($row->examvariant ?? '') : ($exam !== '' ? $exam . ':' . $variant : 'ielts:academic');
    echo html_writer::start_tag('form', ['method' => 'get',
        'action' => (new moodle_url('/local/meetinghouse_transcript/extexam_edit.php'))->out(false),
        'class' => 'd-flex flex-wrap gap-2 align-items-end']);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $row ? 'id' : 'userid',
        'value' => $row ? $row->id : $userid]);
    echo html_writer::div(html_writer::label($str('extexam_pickexam'), 'id_pick', true, ['class' => 'form-label fw-bold'])
        . html_writer::select($groups, 'pick', $current, false, ['id' => 'id_pick', 'class' => 'form-select']));
    echo html_writer::tag('button', $str('extexam_next'), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::link($returnurl, get_string('cancel'), ['class' => 'btn btn-secondary']);
    echo html_writer::end_tag('form');
    echo $OUTPUT->footer();
    exit;
}

// Step two: the form for that exam.
$memberships = $DB->get_records_sql(
    "SELECT c.id, c.name, cm.timeadded
       FROM {cohort} c JOIN {cohort_members} cm ON cm.cohortid = c.id
      WHERE cm.userid = :u
   ORDER BY cm.timeadded DESC, c.name",
    ['u' => $userid]
);
$memberships = school_scope::filter_cohorts($memberships);
$cohorts = [];
foreach ($memberships as $c) {
    $cohorts[(int) $c->id] = format_string($c->name);
}
// A row with no cohort stays reachable for site admins, who alone can see it.
if (!$cohorts || ($row && (int) $row->cohortid === 0)) {
    if (!school_scope::is_scoped()) {
        $cohorts[0] = $str('extexam_nocohort');
    }
}
if (!$cohorts) {
    throw new moodle_exception('extexam_unknownuser', $component);
}

$hasfiles = $row ? count(D::files($row)) > 0 : false;
$formurl = new moodle_url(
    '/local/meetinghouse_transcript/extexam_edit.php',
    $row ? ['id' => $row->id, 'exam' => $exam, 'variant' => $variant]
        : ['userid' => $userid, 'exam' => $exam, 'variant' => $variant]
);
$form = new extexam_form($formurl, [
    'mode' => 'staff', 'examcode' => $exam, 'variant' => $variant !== '' ? $variant : null,
    'cohorts' => $cohorts, 'marked' => $row && D::state($row) !== 'none',
    'needfile' => false, 'hasfiles' => $hasfiles,
]);

$draft = file_get_submitted_draft_itemid('reportfiles');
file_prepare_draft_area($draft, $context->id, $component, 'extexam_report', $row ? $row->id : null, register::file_options());
if ($row) {
    $values = extexam_form::from_row($row);
    $values->exam = $exam;
    $values->variant = $variant;
} else {
    $values = (object) ['userid' => $userid, 'exam' => $exam, 'variant' => $variant,
        'cohortid' => (int) array_key_first($cohorts), 'status' => 'taken'];
}
$values->reportfiles = $draft;
$values->userid = $userid;
$form->set_data($values);

if ($form->is_cancelled()) {
    redirect($returnurl);
}
$failure = null;
if ($data = $form->get_data()) {
    $data->userid = $userid;
    $data->id = $row ? $row->id : 0;
    $record = extexam_form::to_row($data, 'staff');
    if ($record->cohortid && !isset($cohorts[$record->cohortid])) {
        throw new moodle_exception('extexam_err_cohort', $component);
    }
    try {
        $result = register::save($record, 'staff');
        $warnings = $result['warnings'] ?? [];
        if ($warnings) {
            redirect(
                $returnurl,
                $str('extexam_saved_warnings', implode(' ', $warnings)),
                null,
                \core\output\notification::NOTIFY_WARNING
            );
        }
        redirect($returnurl, $str('extexam_saved'), null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $e) {
        $failure = $e->getMessage();
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(($row ? $str('extexam_edit') : $str('extexam_add')) . ': ' . s(fullname($student)));
if ($failure) {
    echo $OUTPUT->notification(s($failure), 'error');
}
$changeurl = new moodle_url(
    '/local/meetinghouse_transcript/extexam_edit.php',
    $row ? ['id' => $row->id, 'change' => 1] : ['userid' => $userid]
);
echo html_writer::div(html_writer::link($changeurl, $str('extexam_changeexam')), 'mb-2');
$form->display();
if (in_array($exam, ['step', 'alcpt'], true)) {
    echo html_writer::div(s($str('extexam_estimate_help')), 'small text-muted mt-3');
}
echo $OUTPUT->footer();
