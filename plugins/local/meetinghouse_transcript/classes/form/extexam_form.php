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
 * Step two of entering an English exam result: the fields of one exam.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\register;

/**
 * Step two of entering an English exam result: the fields of one exam.
 *
 * The exam and variant are fixed by step one (a plain GET form), so the
 * part fields are known when the form is built and no page script is needed.
 *
 * Custom data:
 *   mode       'staff' or 'student'
 *   examcode   catalog code
 *   variant    catalog variant or null
 *   cohorts    id => name, the student's cohorts the viewer can see (staff)
 *   marked     true when the row being edited carries a mark
 *   needfile   true when a Taken result must come with a file (student page)
 *   hasfiles   files already attached to the row being edited
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class extexam_form extends \moodleform {
    /** CEFR labels offered in the level menus, as reports print them. */
    private const CEFR_LABELS = ['Pre-A1', 'A0', 'A1', 'A2', 'B1', 'B2', 'C', 'C1', 'C2'];

    /**
     * A string from this plugin.
     *
     * @param string $key
     * @param string|object|array|int|null $a
     * @return string
     */
    private function str(string $key, $a = null): string {
        return get_string($key, 'local_meetinghouse_transcript', $a);
    }

    /**
     * The definition of the exam variant the form is for.
     *
     * @return array
     */
    private function def(): array {
        $c = $this->_customdata;
        return catalog::variant($c['examcode'], $c['variant'] ?? null)
            ?? (catalog::exam($c['examcode']) ?? []);
    }

    /**
     * The hint that states a score's allowed range and step.
     *
     * @param array $spec
     * @return string
     */
    private function range_hint(array $spec): string {
        [$min, $max] = [$spec[0] ?? null, $spec[1] ?? null];
        if (!is_numeric($min) || !is_numeric($max)) {
            return '';
        }
        $a = (object) ['min' => $min + 0, 'max' => $max + 0, 'step' => isset($spec[2]) ? $spec[2] + 0 : null];
        return $a->step && $a->step != 1 ? $this->str('extexam_range_step', $a) : $this->str('extexam_range_hint', $a);
    }

    /**
     * Build the external exam record form.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = $this->_customdata;
        $staff = ($c['mode'] ?? 'staff') === 'staff';
        $code = $c['examcode'];
        $exam = catalog::exam($code) ?? [];
        $def = $this->def();

        foreach (['id', 'userid'] as $h) {
            $mform->addElement('hidden', $h);
            $mform->setType($h, PARAM_INT);
        }
        $mform->addElement('hidden', 'exam', $code);
        $mform->setType('exam', PARAM_ALPHANUMEXT);
        $mform->addElement('hidden', 'variant', (string) ($c['variant'] ?? ''));
        $mform->setType('variant', PARAM_ALPHANUMEXT);

        if (!empty($c['marked'])) {
            $mform->addElement(
                'static',
                'clearsmarks',
                '',
                \html_writer::div($this->str('extexam_warn_clearsmarks'), 'alert alert-warning mb-0')
            );
        }

        $mform->addElement(
            'static',
            'examlabel',
            $this->str('extexam_field_exam'),
            s(catalog::label($code, $c['variant'] ?? null))
        );

        if ($staff) {
            $cohorts = $c['cohorts'] ?? [];
            $mform->addElement(
                'select',
                'cohortid',
                $this->str('extexam_field_cohort'),
                $cohorts ?: [0 => $this->str('extexam_nocohort')]
            );
            $mform->setType('cohortid', PARAM_INT);
        }

        if ($code === 'other') {
            $mform->addElement('text', 'examname', $this->str('extexam_field_examname'), ['size' => 40]);
            $mform->setType('examname', PARAM_TEXT);
            $mform->addRule('examname', null, 'required', null, 'client');
            $mform->addElement('text', 'scale', $this->str('extexam_field_scale'), ['size' => 40]);
            $mform->setType('scale', PARAM_TEXT);
        }

        $mform->addElement('text', 'edition', $this->str('extexam_field_edition'), ['size' => 30]);
        $mform->setType('edition', PARAM_TEXT);

        $mform->addElement('select', 'status', $this->str('extexam_field_status'), [
            'taken' => $this->str('extexam_status_taken'),
            'awaiting' => $this->str('extexam_status_awaiting'),
            'not_taken' => $this->str('extexam_status_not_taken'),
        ]);
        $mform->addElement('text', 'reason', $this->str('extexam_field_reason'), ['size' => 50]);
        $mform->setType('reason', PARAM_TEXT);
        $mform->hideIf('reason', 'status', 'neq', 'not_taken');

        $mform->addElement(
            'date_selector',
            'testdate',
            $this->str('extexam_field_testdate'),
            ['optional' => true, 'startyear' => 1990]
        );

        $mform->addElement('select', 'delivery', $this->str('extexam_field_delivery'), [
            '' => '-',
            'paper' => $this->str('extexam_delivery_paper'),
            'computer' => $this->str('extexam_delivery_computer'),
            'online' => $this->str('extexam_delivery_online'),
        ]);

        if ($staff) {
            $mform->addElement('select', 'centermode', $this->str('extexam_field_center'), [
                '' => '-',
                'home' => $this->str('extexam_center_home'),
                'other' => $this->str('extexam_center_other'),
            ]);
            $mform->addElement('text', 'centernumber', $this->str('extexam_center_number'), ['size' => 20]);
            $mform->setType('centernumber', PARAM_TEXT);
            $mform->hideIf('centernumber', 'centermode', 'neq', 'other');
        }

        $overalllabel = ($exam['overallrule'] ?? '') === 'ielts_mean'
            ? $this->str('extexam_field_overall_auto') : $this->str('extexam_field_overall');
        $hint = isset($def['min'], $def['max'])
            ? $this->range_hint([$def['min'], $def['max'], $def['step'] ?? null]) : '';
        $mform->addElement('text', 'overall', $overalllabel, ['size' => 8]);
        $mform->setType('overall', PARAM_RAW_TRIMMED);
        if ($hint !== '') {
            $mform->addElement('static', 'overallhint', '', \html_writer::span(s($hint), 'small text-muted'));
        }
        $mform->hideIf('overall', 'status', 'neq', 'taken');

        $cefrparts = $exam['cefrparts'] ?? [];
        foreach (($def['parts'] ?? []) as $part => $spec) {
            $name = 'part_' . $part;
            $label = get_string_manager()->string_exists('extexam_part_' . $part, 'local_meetinghouse_transcript')
                ? $this->str('extexam_part_' . $part) : $part;
            if (in_array($part, $cefrparts, true)) {
                $mform->addElement(
                    'select',
                    $name,
                    $label,
                    ['' => '-'] + array_combine(self::CEFR_LABELS, self::CEFR_LABELS)
                );
            } else {
                $phint = is_array($spec) ? $this->range_hint($spec) : '';
                $mform->addElement('text', $name, $label . ($phint !== '' ? " ({$phint})" : ''), ['size' => 8]);
                $mform->setType($name, PARAM_RAW_TRIMMED);
            }
            $mform->hideIf($name, 'status', 'neq', 'taken');
        }

        foreach (array_intersect($exam['printed'] ?? [], ['grade', 'result']) as $printed) {
            $mform->addElement('text', $printed, $this->str('extexam_part_' . $printed), ['size' => 20]);
            $mform->setType($printed, PARAM_TEXT);
            $mform->hideIf($printed, 'status', 'neq', 'taken');
        }
        if (!empty($exam['printslevel']) || $code === 'other') {
            $mform->addElement(
                'select',
                'cefrprinted',
                $this->str('extexam_cefrprinted'),
                ['' => '-'] + array_combine(self::CEFR_LABELS, self::CEFR_LABELS)
            );
            $mform->addHelpButton('cefrprinted', 'extexam_cefrprinted', 'local_meetinghouse_transcript');
            $mform->hideIf('cefrprinted', 'status', 'neq', 'taken');
        }

        $mform->addElement('text', 'reportref', $this->str('extexam_reportref'), ['size' => 30]);
        $mform->setType('reportref', PARAM_TEXT);
        if (!$staff) {
            $mform->addElement(
                'static',
                'reportrefhint',
                '',
                \html_writer::span($this->str('extexam_reportref_student_help'), 'small text-muted')
            );
        }

        if ($staff) {
            $mform->addElement('select', 'timing', $this->str('extexam_timing'), [
                '' => $this->str('extexam_when_auto'),
                'before' => $this->str('extexam_when_before'),
                'during' => $this->str('extexam_when_during'),
                'after' => $this->str('extexam_when_after'),
            ]);
            $mform->addElement('text', 'timingnote', $this->str('extexam_timingnote'), ['size' => 50]);
            $mform->setType('timingnote', PARAM_TEXT);
            $mform->hideIf('timingnote', 'timing', 'eq', '');
        }

        $mform->addElement(
            'static',
            'uploadhint',
            '',
            \html_writer::div($this->str('extexam_upload_hint'), 'small text-muted')
        );
        $mform->addElement(
            'filemanager',
            'reportfiles',
            $this->str('extexam_reportfiles'),
            null,
            register::file_options()
        );
        $mform->addHelpButton('reportfiles', 'extexam_reportfiles', 'local_meetinghouse_transcript');

        if ($staff) {
            $mform->addElement('textarea', 'notes', $this->str('extexam_field_notes'), ['rows' => 3, 'cols' => 50]);
            $mform->setType('notes', PARAM_TEXT);
        }

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * The submitted values in the shape of a register row, for validate() and save().
     *
     * @param \stdClass $data
     * @param string $mode
     * @return \stdClass
     */
    public static function to_row(\stdClass $data, string $mode): \stdClass {
        $row = new \stdClass();
        $row->id = !empty($data->id) ? (int) $data->id : null;
        $row->userid = (int) $data->userid;
        $row->examcode = $data->exam;
        $row->examvariant = ($data->variant ?? '') !== '' ? $data->variant : null;
        foreach (['examname', 'edition', 'reason', 'reportref', 'cefrprinted', 'delivery'] as $f) {
            $v = isset($data->$f) ? trim((string) $data->$f) : '';
            $row->$f = $v === '' ? null : $v;
        }
        $row->status = $data->status ?? 'taken';
        $row->testdate = empty($data->testdate) ? null
            : register::date_to_store((int) $data->testdate, \core_date::get_user_timezone());
        $overall = trim((string) ($data->overall ?? ''));
        $row->overall = $overall === '' ? null : $overall;
        $scores = [];
        foreach ((array) $data as $k => $v) {
            if (strpos($k, 'part_') === 0 && trim((string) $v) !== '') {
                $scores[substr($k, 5)] = is_numeric($v) ? $v + 0 : trim((string) $v);
            }
        }
        foreach (['grade', 'result', 'scale'] as $k) {
            if (isset($data->$k) && trim((string) $data->$k) !== '') {
                $scores[$k] = trim((string) $data->$k);
            }
        }
        $row->scores = $scores;
        if ($row->status !== 'taken') {
            $row->overall = null;
            $row->scores = [];
            $row->cefrprinted = null;
        }
        if ($mode === 'staff') {
            $row->cohortid = (int) ($data->cohortid ?? 0);
            $centermode = $data->centermode ?? '';
            $row->center = $centermode === 'home' ? 'home'
                : ($centermode === 'other' && trim((string) ($data->centernumber ?? '')) !== ''
                    ? trim((string) $data->centernumber) : null);
            $row->timing = ($data->timing ?? '') !== '' ? $data->timing : null;
            $row->timingnote = $row->timing ? trim((string) ($data->timingnote ?? '')) : null;
            $row->notes = trim((string) ($data->notes ?? '')) ?: null;
        }
        if (isset($data->reportfiles)) {
            $row->reportfiles = (int) $data->reportfiles;
        }
        return $row;
    }

    /**
     * Turns a stored row back into form values.
     *
     * @param \stdClass $row
     * @return \stdClass
     */
    public static function from_row(\stdClass $row): \stdClass {
        $data = clone $row;
        $data->exam = $row->examcode;
        $data->variant = (string) ($row->examvariant ?? '');
        if (!empty($row->testdate)) {
            // The stored noon UTC day is shown as that same day in the user's zone.
            [$y, $m, $d] = array_map('intval', explode('-', register::date_from_store((int) $row->testdate)));
            $data->testdate = make_timestamp($y, $m, $d);
        } else {
            $data->testdate = 0;
        }
        $data->overall = ($row->overall === null || $row->overall === '') ? ''
            : \local_meetinghouse_transcript\output\extexam_display::num($row->overall);
        $scores = \local_meetinghouse_transcript\output\extexam_display::scores($row);
        foreach ($scores as $k => $v) {
            if (in_array($k, ['grade', 'scale', 'result'], true)) {
                $data->$k = $v;
            } else {
                $data->{'part_' . $k} = is_numeric($v)
                    ? \local_meetinghouse_transcript\output\extexam_display::num($v) : $v;
            }
        }
        if (($row->center ?? '') === 'home') {
            $data->centermode = 'home';
        } else if (!empty($row->center)) {
            $data->centermode = 'other';
            $data->centernumber = $row->center;
        }
        $data->timing = (string) ($row->timing ?? '');
        return $data;
    }

    /**
     * Check the record against the exam's rules.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $c = $this->_customdata;
        $mode = $c['mode'] ?? 'staff';
        $row = self::to_row((object) $data, $mode);

        if ($row->status === 'not_taken' && $row->reason === null) {
            $errors['reason'] = $this->str('extexam_err_reason');
        }
        if ($row->status === 'taken' && empty($data['testdate'])) {
            $errors['testdate'] = $this->str('extexam_err_testdate');
        }
        if (
            !empty($data['testdate']) && $row->status !== 'awaiting'
                && $row->testdate > time() + DAYSECS
        ) {
            $errors['testdate'] = $this->str('extexam_err_futuredate');
        }
        if ($mode === 'staff') {
            if (!array_key_exists((int) $row->cohortid, $c['cohorts'] ?? [0 => ''])) {
                $errors['cohortid'] = $this->str('extexam_err_cohort');
            }
            if ($row->timing && $row->timingnote === '') {
                $errors['timingnote'] = $this->str('extexam_err_timingnote');
            }
        }
        if ($row->overall !== null && !is_numeric($row->overall)) {
            $errors['overall'] = $this->str('extexam_err_number');
        }

        $result = catalog::validate((array) $row);
        foreach (($result['errors'] ?? []) as $field => $message) {
            $element = $this->map_field($field);
            if (!isset($errors[$element])) {
                $errors[$element] = $message;
            }
        }

        if (!empty($c['needfile']) && $row->status === 'taken' && empty($c['hasfiles'])) {
            $draft = (int) ($data['reportfiles'] ?? 0);
            $info = file_get_draft_area_info($draft);
            if (empty($info['filecount'])) {
                $errors['reportfiles'] = $this->str('extexam_err_needfile');
            }
        }
        return $errors;
    }

    /**
     * Error keys from catalog::validate() name row fields; this finds the element.
     *
     * @param string $field
     * @return string
     */
    private function map_field(string $field): string {
        $map = ['examcode' => 'examlabel', 'examvariant' => 'examlabel', 'timing' => 'timing'];
        $element = $map[$field] ?? $field;
        if (!$this->_form->elementExists($element)) {
            $element = $this->_form->elementExists('overall') ? 'overall' : 'status';
        }
        return $element;
    }
}
