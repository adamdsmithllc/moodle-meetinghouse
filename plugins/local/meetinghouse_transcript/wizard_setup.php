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
 * First-time setup wizard for the transcript plugin.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');

/**
 * Step one of the setup wizard: branding, with the logo through the file API.
 */
class local_meetinghouse_transcript_wizard_branding_form extends moodleform {
    /**
     * What the logo file manager accepts, the same as the logo setting.
     *
     * @return array
     */
    public static function logo_options(): array {
        return ['subdirs' => 0, 'maxfiles' => 1, 'accepted_types' => ['.png', '.jpg', '.jpeg']];
    }

    /**
     * Form fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = 'local_meetinghouse_transcript';

        $mform->addElement(
            'text',
            'institution',
            get_string('institution_name', $c),
            ['size' => 50, 'placeholder' => get_string('wizard_institution_placeholder', $c)]
        );
        $mform->setType('institution', PARAM_TEXT);

        $mform->addElement('filemanager', 'logo', get_string('logo', $c), null, self::logo_options());

        // The form library has no colour element, so the two pickers stay plain
        // inputs inside the form and are read as parameters on submit.
        foreach (['headercolor' => 'header_color', 'accentcolor' => 'accent_color'] as $name => $label) {
            $mform->addElement(
                'static',
                $name . 'pick',
                get_string($label, $c),
                html_writer::empty_tag('input', ['type' => 'color', 'name' => $name,
                'value' => $this->_customdata[$name],
                'class' => 'form-control form-control-color'])
            );
        }

        $mform->addElement(
            'text',
            'footertext',
            get_string('footer_text', $c),
            ['size' => 50, 'placeholder' => get_string('wizard_footer_placeholder', $c)]
        );
        $mform->setType('footertext', PARAM_TEXT);

        $this->add_action_buttons(false, get_string('next_step', $c));
    }
}

require_login();

$context = context_system::instance();
// Branding, behavior types and risk thresholds here apply to every school, and
// a school's Manager holds the manage capability, so the capability cannot gate it.
if (!is_siteadmin()) {
    throw new \moodle_exception('setup_admin_only', 'local_meetinghouse_transcript');
}

$step = optional_param('step', 1, PARAM_INT);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/wizard_setup.php', ['step' => $step]));
$PAGE->set_title(get_string('setup_wizard_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('setup_wizard_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$totalsteps = 3;

// Handle submissions.
$brandingform = null;
if ($step === 1) {
    $brandingform = new local_meetinghouse_transcript_wizard_branding_form($PAGE->url, [
        'headercolor' => get_config('local_meetinghouse_transcript', 'headercolor') ?: '#003366',
        'accentcolor' => get_config('local_meetinghouse_transcript', 'accentcolor') ?: '#0066CC',
    ]);
    $logodraft = file_get_submitted_draft_itemid('logo');
    file_prepare_draft_area(
        $logodraft,
        $context->id,
        'local_meetinghouse_transcript',
        'logo',
        0,
        local_meetinghouse_transcript_wizard_branding_form::logo_options()
    );
    $brandingform->set_data([
        'institution' => get_config('local_meetinghouse_transcript', 'institution') ?: '',
        'footertext' => get_config('local_meetinghouse_transcript', 'footertext') ?: '',
        'logo' => $logodraft,
    ]);

    if ($data = $brandingform->get_data()) {
        set_config('institution', $data->institution, 'local_meetinghouse_transcript');
        set_config('headercolor', optional_param('headercolor', '#003366', PARAM_TEXT), 'local_meetinghouse_transcript');
        set_config('accentcolor', optional_param('accentcolor', '#0066CC', PARAM_TEXT), 'local_meetinghouse_transcript');
        set_config('footertext', $data->footertext, 'local_meetinghouse_transcript');
        file_save_draft_area_files(
            (int) $data->logo,
            $context->id,
            'local_meetinghouse_transcript',
            'logo',
            0,
            local_meetinghouse_transcript_wizard_branding_form::logo_options()
        );
        redirect(new moodle_url('/local/meetinghouse_transcript/wizard_setup.php', ['step' => 2]));
    }
}

if ($step !== 1 && data_submitted() && confirm_sesskey()) {
    switch ($step) {
        case 2: // Behavior types.
            $names = optional_param_array('beh_name', [], PARAM_TEXT);
            $deductions = optional_param_array('beh_deduction', [], PARAM_FLOAT);
            $compounds = optional_param_array('beh_compound', [], PARAM_INT);

            for ($i = 0; $i < count($names); $i++) {
                if (empty(trim($names[$i]))) {
                    continue;
                }

                $exists = $DB->get_record(
                    'mhattendance_beh_types',
                    ['name' => trim($names[$i])]
                );
                if ($exists) {
                    continue;
                }

                $maxsort = $DB->get_field_sql(
                    "SELECT MAX(sortorder) FROM {mhattendance_beh_types}"
                ) ?? 0;

                $DB->insert_record('mhattendance_beh_types', (object) [
                    'name' => trim($names[$i]),
                    'deduction' => $deductions[$i] ?? 1.0,
                    'compound' => $compounds[$i] ?? 0,
                    'active' => 1,
                    'sortorder' => $maxsort + 1,
                    'timecreated' => time(),
                ]);
            }
            break;

        case 3: // Risk thresholds.
            set_config('risk_attendance', optional_param('risk_attendance', 80, PARAM_INT), 'local_meetinghouse_transcript');
            set_config('risk_grade', optional_param('risk_grade', 60, PARAM_INT), 'local_meetinghouse_transcript');
            set_config('risk_behavior', optional_param('risk_behavior', 90, PARAM_INT), 'local_meetinghouse_transcript');
            // Done  -  redirect to index.
            set_config('setup_complete', 1, 'local_meetinghouse_transcript');
            redirect(
                new moodle_url('/local/meetinghouse_transcript/index.php'),
                get_string('setup_complete', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
            break;
    }

    // Advance to next step.
    redirect(new moodle_url('/local/meetinghouse_transcript/wizard_setup.php', ['step' => $step + 1]));
}

echo $OUTPUT->header();

// Progress bar.
$steplabels = [
    1 => get_string('step_branding', 'local_meetinghouse_transcript'),
    2 => get_string('step_behavior', 'local_meetinghouse_transcript'),
    3 => get_string('step_thresholds', 'local_meetinghouse_transcript'),
];

echo html_writer::start_div('d-flex gap-2 mb-4');
foreach ($steplabels as $num => $label) {
    $active = ($num === $step) ? 'btn-primary' : ($num < $step ? 'btn-success' : 'btn-outline-secondary');
    echo html_writer::tag('span', "{$num}. {$label}", [
        'class' => "btn btn-sm {$active} disabled flex-fill text-center",
    ]);
}
echo html_writer::end_div();

if ($step === 1) {
    echo $OUTPUT->heading(get_string('step_branding', 'local_meetinghouse_transcript'), 3);
    echo html_writer::tag('p', get_string('step_branding_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);
    $brandingform->display();
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => (new moodle_url('/local/meetinghouse_transcript/wizard_setup.php', ['step' => $step]))->out(false),
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

switch ($step) {
    case 2: // Behavior types.
        echo $OUTPUT->heading(get_string('step_behavior', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_behavior_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        // Show existing.
        $existing = $DB->get_records('mhattendance_beh_types', ['active' => 1], 'sortorder ASC');
        if ($existing) {
            echo html_writer::tag(
                'p',
                get_string('existing_types', 'local_meetinghouse_transcript', count($existing)),
                ['class' => 'text-success small']
            );
        }

        // Input rows for new types.
        $defaults = [
            [get_string('wizard_beh_default_phone', 'local_meetinghouse_transcript'), 1.0, 0],
            [get_string('wizard_beh_default_disruptive', 'local_meetinghouse_transcript'), 2.0, 1],
            [get_string('wizard_beh_default_tardiness', 'local_meetinghouse_transcript'), 0.5, 0],
            [get_string('wizard_beh_default_offcampus', 'local_meetinghouse_transcript'), 3.0, 1],
            [get_string('wizard_beh_default_dishonesty', 'local_meetinghouse_transcript'), 5.0, 0],
        ];

        echo '<table class="table"><thead><tr>'
            . '<th>' . get_string('type_name', 'local_meetinghouse_transcript') . '</th>'
            . '<th style="width:120px">' . get_string('deduction_pct', 'local_meetinghouse_transcript') . '</th>'
            . '<th style="width:120px">' . get_string('compounds', 'local_meetinghouse_transcript') . '</th>'
            . '</tr></thead><tbody>';

        for ($i = 0; $i < 8; $i++) {
            $name = $defaults[$i][0] ?? '';
            $ded = $defaults[$i][1] ?? 1.0;
            $comp = $defaults[$i][2] ?? 0;

            echo '<tr>';
            echo '<td><input type="text" name="beh_name[]" value="' . s($name)
                . '" class="form-control form-control-sm" placeholder="'
                . s(get_string('wizard_beh_blank_skip', 'local_meetinghouse_transcript')) . '"></td>';
            echo '<td><input type="number" name="beh_deduction[]" value="' . $ded
                . '" class="form-control form-control-sm" min="0.5" max="50" step="0.5"></td>';
            echo '<td class="text-center"><input type="hidden" name="beh_compound[]" value="0">'
                . '<input type="checkbox" name="beh_compound[' . $i . ']" value="1"'
                . ($comp ? ' checked' : '') . ' class="form-check-input"></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        break;

    case 3: // Risk thresholds.
        echo $OUTPUT->heading(get_string('step_thresholds', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_thresholds_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        $riskatt = get_config('local_meetinghouse_transcript', 'risk_attendance') ?: 80;
        $riskgrade = get_config('local_meetinghouse_transcript', 'risk_grade') ?: 60;
        $riskbeh = get_config('local_meetinghouse_transcript', 'risk_behavior') ?: 90;

        echo html_writer::start_div('row g-3', ['style' => 'max-width:600px']);

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('risk_attendance_threshold', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::tag(
            'div',
            get_string('risk_att_explain', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted small mb-2']
        );
        echo html_writer::start_div('input-group');
        echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'risk_attendance',
            'value' => $riskatt, 'class' => 'form-control', 'min' => 50, 'max' => 100]);
        echo html_writer::tag('span', '%', ['class' => 'input-group-text']);
        echo html_writer::end_div();
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('risk_grade_threshold', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::tag(
            'div',
            get_string('risk_grade_explain', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted small mb-2']
        );
        echo html_writer::start_div('input-group');
        echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'risk_grade',
            'value' => $riskgrade, 'class' => 'form-control', 'min' => 30, 'max' => 100]);
        echo html_writer::tag('span', '%', ['class' => 'input-group-text']);
        echo html_writer::end_div();
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('risk_behavior_threshold', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::tag(
            'div',
            get_string('risk_beh_explain', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted small mb-2']
        );
        echo html_writer::start_div('input-group');
        echo html_writer::empty_tag('input', ['type' => 'number', 'name' => 'risk_behavior',
            'value' => $riskbeh, 'class' => 'form-control', 'min' => 50, 'max' => 100]);
        echo html_writer::tag('span', '%', ['class' => 'input-group-text']);
        echo html_writer::end_div();
        echo html_writer::end_div();

        echo html_writer::end_div();

        echo html_writer::start_div('alert alert-success mt-4');
        echo html_writer::tag('strong', get_string('setup_almost_done', 'local_meetinghouse_transcript'));
        echo ' ' . get_string('setup_almost_done_desc', 'local_meetinghouse_transcript');
        echo html_writer::end_div();
        break;
}

echo html_writer::start_div('d-flex justify-content-between mt-4');
if ($step > 1) {
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/wizard_setup.php', ['step' => $step - 1]),
        get_string('back', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-secondary']
    );
} else {
    echo html_writer::tag('span', '');
}

$btnlabel = ($step === $totalsteps)
    ? get_string('finish_setup', 'local_meetinghouse_transcript')
    : get_string('next_step', 'local_meetinghouse_transcript');
echo html_writer::tag('button', $btnlabel . ' &raquo;', [
    'type' => 'submit',
    'class' => 'btn btn-primary',
]);
echo html_writer::end_div();

echo html_writer::end_tag('form');
echo $OUTPUT->footer();
