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
 * My English exams: a student's own results, added with the score report.
 *
 *   (no parameters)          the list
 *   ?add=1                   step one: pick the exam
 *   ?exam=X[&variant=Y]      step two: the form
 *   ?id=N                    edit an own row while it is unlocked
 *   ?id=N&delete=1           delete an own row while it is unlocked
 *   ?id=N&files=1            add score report files, locked or not
 *
 * Only the student's own rows; no other id is accepted.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
// The score report file manager's options use the repository constants.
require_once($CFG->dirroot . '/repository/lib.php');
require_once($CFG->libdir . '/formslib.php');

use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\form\extexam_form;
use local_meetinghouse_transcript\output\extexam_display as D;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_transcript:reportownextexam', $context);

$component = 'local_meetinghouse_transcript';
// Strings about the second mark name its verifier through {$a}.
$str = fn(string $k, $a = null) => get_string(
    $k,
    $component,
    $a ?? \local_meetinghouse_transcript\extexam\verification::verifier_name()
);

$id      = optional_param('id', 0, PARAM_INT);
$add     = optional_param('add', 0, PARAM_BOOL);
$exam    = optional_param('exam', '', PARAM_ALPHANUMEXT);
$variant = optional_param('variant', '', PARAM_ALPHANUMEXT);
$pick    = optional_param('pick', '', PARAM_RAW_TRIMMED);
$delete  = optional_param('delete', 0, PARAM_BOOL);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
$filesmode = optional_param('files', 0, PARAM_BOOL);

if ($pick !== '') {
    [$exam, $variant] = array_pad(explode(':', $pick, 2), 2, '');
    $exam = clean_param($exam, PARAM_ALPHANUMEXT);
    $variant = clean_param($variant, PARAM_ALPHANUMEXT);
}

$selfreport = (bool) get_config($component, 'extexam_selfreport');
$baseurl = new moodle_url('/local/meetinghouse_transcript/my_extexams.php');
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title($str('extexam_my'));
$PAGE->set_heading($str('extexam_my'));

$rows = register::rows_for_user((int) $USER->id, 'student');
$row = null;
if ($id) {
    foreach ($rows as $r) {
        if ((int) $r->id === $id) {
            $row = $r;
        }
    }
    if (!$row) {
        throw new moodle_exception('extexam_notfound', $component);
    }
}

/**
 * Whether the student may still edit or delete an own row. Student rows
 * arrive stripped of staff fields, so the register's own verdict is used.
 *
 * @param stdClass $row Result row
 * @return bool
 */
function local_meetinghouse_transcript_extexam_my_can_edit(stdClass $row): bool {
    return isset($row->canedit) ? (bool) $row->canedit : register::can_student_edit($row);
}

/**
 * Adds files to an own row, which stays possible after it is locked.
 */
class local_meetinghouse_transcript_my_extexams_files_form extends moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'files', 1);
        $mform->setType('files', PARAM_INT);
        $mform->addElement('static', 'summary', '', $this->_customdata['summary']);
        $mform->addElement(
            'static',
            'uploadhint',
            '',
            html_writer::div(get_string('extexam_upload_hint', 'local_meetinghouse_transcript'), 'small text-muted')
        );
        $mform->addElement(
            'filemanager',
            'reportfiles',
            get_string('extexam_reportfiles', 'local_meetinghouse_transcript'),
            null,
            register::file_options()
        );
        $this->add_action_buttons(true, get_string('savechanges'));
    }
}

// Files on an own row.
if ($row && $filesmode) {
    $form = new local_meetinghouse_transcript_my_extexams_files_form(
        new moodle_url($baseurl, ['id' => $row->id, 'files' => 1]),
        ['summary' => s(D::oneline($row))]
    );
    $draft = file_get_submitted_draft_itemid('reportfiles');
    file_prepare_draft_area($draft, $context->id, $component, 'extexam_report', $row->id, register::file_options());
    $form->set_data(['id' => $row->id, 'files' => 1, 'reportfiles' => $draft]);
    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    if ($data = $form->get_data()) {
        if (!register::attach_files((int) $row->id, (int) $data->reportfiles)) {
            redirect($baseurl);
        }
        redirect($baseurl, $str('extexam_saved'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($str('extexam_addfiles'));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// Delete an own unlocked row.
if ($row && $delete) {
    if (!local_meetinghouse_transcript_extexam_my_can_edit($row)) {
        throw new moodle_exception('extexam_err_locked', $component);
    }
    if ($confirm && confirm_sesskey()) {
        register::delete((int) $row->id);
        redirect($baseurl, $str('extexam_deleted'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        $str('extexam_delete_confirm', D::oneline($row)),
        new moodle_url($baseurl, ['id' => $row->id, 'delete' => 1, 'confirm' => 1, 'sesskey' => sesskey()]),
        $baseurl
    );
    echo $OUTPUT->footer();
    exit;
}

// Add or edit.
if ($row || $add || $exam !== '') {
    if (!$selfreport) {
        redirect($baseurl);
    }
    if ($row && !local_meetinghouse_transcript_extexam_my_can_edit($row)) {
        redirect(
            new moodle_url($baseurl, ['id' => $row->id, 'files' => 1]),
            $str('extexam_err_locked'),
            null,
            \core\output\notification::NOTIFY_INFO
        );
    }
    if ($row && $exam === '') {
        $exam = $row->examcode;
        $variant = (string) ($row->examvariant ?? '');
    }
    if ($exam === '' || !catalog::exam($exam) || (catalog::has_variants($exam) && !catalog::variant($exam, $variant))) {
        echo $OUTPUT->header();
        echo $OUTPUT->heading($str('extexam_add'));
        $groups = [];
        foreach (catalog::exams() as $code => $def) {
            $options = [];
            if (catalog::has_variants($code)) {
                foreach (array_keys($def['variants']) as $v) {
                    $options[$code . ':' . $v] = catalog::label($code, $v);
                }
            } else {
                $options[$code . ':'] = catalog::label($code, null);
            }
            $groups[] = [catalog::label($code, null) => $options];
        }
        echo html_writer::start_tag('form', ['method' => 'get', 'action' => $baseurl->out(false),
            'class' => 'd-flex flex-wrap gap-2 align-items-end']);
        if ($row) {
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $row->id]);
        }
        echo html_writer::div(html_writer::label($str('extexam_pickexam'), 'id_pick', true, ['class' => 'form-label fw-bold'])
            . html_writer::select($groups, 'pick', 'ielts:academic', false, ['id' => 'id_pick', 'class' => 'form-select']));
        echo html_writer::tag('button', $str('extexam_next'), ['type' => 'submit', 'class' => 'btn btn-primary']);
        echo html_writer::link($baseurl, get_string('cancel'), ['class' => 'btn btn-secondary']);
        echo html_writer::end_tag('form');
        echo $OUTPUT->footer();
        exit;
    }

    $hasfiles = $row ? D::filecount($row) > 0 || count(D::files($row)) > 0 : false;
    $formurl = new moodle_url($baseurl, array_filter(['id' => $row ? $row->id : null, 'exam' => $exam,
        'variant' => $variant !== '' ? $variant : null]));
    $form = new extexam_form($formurl, [
        'mode' => 'student', 'examcode' => $exam, 'variant' => $variant !== '' ? $variant : null,
        'marked' => false, 'needfile' => true, 'hasfiles' => $hasfiles,
    ]);
    $draft = file_get_submitted_draft_itemid('reportfiles');
    file_prepare_draft_area(
        $draft,
        $context->id,
        $component,
        'extexam_report',
        $row ? $row->id : null,
        register::file_options()
    );
    $values = $row ? extexam_form::from_row($row) : (object) ['status' => 'taken'];
    $values->exam = $exam;
    $values->variant = $variant;
    $values->userid = $USER->id;
    $values->reportfiles = $draft;
    $form->set_data($values);

    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    $failure = null;
    if ($data = $form->get_data()) {
        $data->userid = $USER->id;
        $data->id = $row ? $row->id : 0;
        $record = extexam_form::to_row($data, 'student');
        if ($row) {
            // The register::save() method keeps the staff-only fields from the stored row;
            // the copy here is stripped of them.
            unset($record->center, $record->timing, $record->timingnote, $record->notes);
        } else {
            // The most recent cohort anchors the row; none leaves it to site admins until staff anchor it.
            $record->cohortid = (int) $DB->get_field_sql(
                "SELECT cohortid FROM {cohort_members} WHERE userid = :u ORDER BY timeadded DESC, id DESC",
                ['u' => $USER->id],
                IGNORE_MULTIPLE
            );
        }
        try {
            $result = register::save($record, 'student');
            $warnings = $result['warnings'] ?? [];
            redirect(
                $baseurl,
                $warnings ? $str('extexam_saved_warnings', implode(' ', $warnings)) : $str('extexam_saved'),
                null,
                $warnings ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
            );
        } catch (moodle_exception $e) {
            $failure = $e->getMessage();
        }
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading($row ? $str('extexam_edit') : $str('extexam_add'));
    if ($failure) {
        echo $OUTPUT->notification(s($failure), 'error');
    }
    echo html_writer::div(html_writer::link(new moodle_url($baseurl, array_filter(['add' => $row ? null : 1,
        'id' => $row ? $row->id : null, 'exam' => null])), $str('extexam_changeexam')), 'mb-2');
    $form->display();
    if (in_array($exam, ['step', 'alcpt'], true)) {
        echo html_writer::div(s($str('extexam_estimate_help')), 'small text-muted mt-3');
    }
    echo $OUTPUT->footer();
    exit;
}

// The list.
echo $OUTPUT->header();
echo $OUTPUT->heading($str('extexam_my'));

if (!$selfreport) {
    echo $OUTPUT->notification($str('extexam_selfreport_off'), 'info');
}

if (!$rows) {
    echo html_writer::tag('p', $str('extexam_noresults'), ['class' => 'text-muted']);
} else {
    $table = new html_table();
    $table->attributes['class'] = 'table table-sm table-bordered align-middle';
    $table->head = array_map(
        fn($k) => $str('extexam_col_' . $k),
        ['date', 'exam', 'score', 'parts', 'cefr', 'verification', 'report', 'actions']
    );
    $estimates = false;
    foreach ($rows as $r) {
        $actions = [];
        if ($selfreport && local_meetinghouse_transcript_extexam_my_can_edit($r)) {
            $actions[] = html_writer::link(new moodle_url($baseurl, ['id' => $r->id]), get_string('edit'));
            $actions[] = html_writer::link(new moodle_url($baseurl, ['id' => $r->id, 'delete' => 1]), get_string('delete'));
        }
        $actions[] = html_writer::link(new moodle_url($baseurl, ['id' => $r->id, 'files' => 1]), $str('extexam_addfiles'));
        $files = D::files_html($r, true);
        if (D::filecount($r) === 0 && !D::files($r)) {
            $files .= html_writer::div($str('extexam_needreport'), 'small text-warning');
        }
        $estimates = $estimates || ($r->cefrbasis ?? '') === 'estimate';
        $table->data[] = [
            s(D::date($r)), s(D::exam_label($r)), s(D::score($r)), s(D::parts($r)),
            D::cefr_html($r, false), D::state_html($r, false), $files, implode('<br>', $actions),
        ];
    }
    echo html_writer::table($table);
    if ($estimates) {
        echo html_writer::div(s($str('extexam_estimate_help')), 'small text-muted');
    }
}

if ($selfreport) {
    echo html_writer::div(html_writer::link(
        new moodle_url($baseurl, ['add' => 1]),
        $str('extexam_add'),
        ['class' => 'btn btn-primary']
    ), 'mt-3');
}
echo $OUTPUT->footer();
