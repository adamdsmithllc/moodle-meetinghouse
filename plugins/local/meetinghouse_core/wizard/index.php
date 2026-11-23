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
 * Setup wizard entry point and router.
 *
 * Dispatches to the current step, handling GET for display and POST for
 * form submission. Form classes live in classes/wizard/form/.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
admin_externalpage_setup('meetinghouse_setupwizard');
require_capability('local/meetinghouse_core:manageinstitution', context_system::instance());

use local_meetinghouse_core\wizard\state;
use local_meetinghouse_core\wizard\form\institution_type_form;
use local_meetinghouse_core\wizard\form\identity_form;
use local_meetinghouse_core\institution_type;

$step = optional_param('step', state::STEP_WELCOME, PARAM_ALPHANUMEXT);
$action = optional_param('action', '', PARAM_ALPHA);

// Validate step is in the current flow.
if ($step !== state::STEP_DONE && !in_array($step, state::steps(), true)) {
    $step = state::STEP_WELCOME;
}

// Seed state from existing institution on first entry, if not already seeded.
if (empty(state::get_state()) && \local_meetinghouse_core\institution::exists()) {
    state::seed_from_existing();
}

$baseurl = new moodle_url('/local/meetinghouse_core/wizard/index.php');
$PAGE->set_url(new moodle_url($baseurl, ['step' => $step]));
$PAGE->set_title(get_string('setupwizard', 'local_meetinghouse_core'));
$PAGE->set_heading(get_string('meetinghouse', 'local_meetinghouse_core'));

// Handle apply action from the review step.
if ($action === 'apply' && $step === state::STEP_REVIEW) {
    require_sesskey();
    try {
        state::apply();
        \core\notification::success(get_string(
            'setupwizard_completed',
            'local_meetinghouse_core'
        ));
        redirect(new moodle_url($baseurl, ['step' => state::STEP_DONE]));
    } catch (\moodle_exception $e) {
        \core\notification::error($e->getMessage());
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('setupwizard', 'local_meetinghouse_core'));

if ($step === state::STEP_DONE) {
    local_meetinghouse_core_wizard_done_step();
    echo $OUTPUT->footer();
    exit;
}

// Progress indicator.
$steps = state::steps();
$currentidx = state::step_index($step);
echo html_writer::start_tag('ol', [
    'class' => 'meetinghouse-wizard-progress',
    'style' => 'display: flex; list-style: none; padding: 0; gap: 0.5rem; margin-bottom: 1.5rem;',
]);
foreach ($steps as $i => $s) {
    $classes = ['step'];
    $style = 'padding: 0.5rem 1rem; border-radius: 0.25rem;';
    if ($i < $currentidx) {
        $classes[] = 'completed';
        $style .= 'background: #d4edda; color: #155724;';
    } else if ($i === $currentidx) {
        $classes[] = 'current';
        $style .= 'background: #007bff; color: #fff; font-weight: bold;';
    } else {
        $style .= 'background: #f1f3f5; color: #6c757d;';
    }
    $label = get_string('setupwizard_' . $s, 'local_meetinghouse_core');
    echo html_writer::tag('li', ($i + 1) . '. ' . $label, [
        'class' => implode(' ', $classes),
        'style' => $style,
    ]);
}
echo html_writer::end_tag('ol');

// Dispatch to step handler.
switch ($step) {
    case state::STEP_WELCOME:
        local_meetinghouse_core_wizard_welcome_step($baseurl);
        break;

    case state::STEP_INSTITUTION_TYPE:
        local_meetinghouse_core_wizard_institution_type_step($baseurl);
        break;

    case state::STEP_IDENTITY:
        local_meetinghouse_core_wizard_identity_step($baseurl);
        break;

    case state::STEP_REVIEW:
        local_meetinghouse_core_wizard_review_step($baseurl);
        break;
}

echo $OUTPUT->footer();

// Step handlers.

/**
 * Welcome step: intro text + Continue button.
 *
 * @param moodle_url $baseurl
 */
function local_meetinghouse_core_wizard_welcome_step(moodle_url $baseurl) {
    global $OUTPUT;
    echo html_writer::tag('h2', get_string(
        'setupwizard_welcome_heading',
        'local_meetinghouse_core'
    ));
    echo html_writer::tag('p', get_string(
        'setupwizard_welcome_body',
        'local_meetinghouse_core'
    ));

    $nexturl = new moodle_url($baseurl, ['step' => state::next_step(state::STEP_WELCOME)]);
    echo $OUTPUT->single_button(
        $nexturl,
        get_string('setupwizard_continue', 'local_meetinghouse_core'),
        'get'
    );
}

/**
 * Institution type step: radio selection form.
 *
 * @param moodle_url $baseurl
 */
function local_meetinghouse_core_wizard_institution_type_step(moodle_url $baseurl) {
    $formurl = new moodle_url($baseurl, ['step' => state::STEP_INSTITUTION_TYPE]);
    $form = new institution_type_form($formurl);

    // Populate with current state.
    $state = state::get_state();
    if (!empty($state['institution']['type_key'])) {
        $form->set_data(['type_key' => $state['institution']['type_key']]);
    }

    if ($form->is_cancelled()) {
        redirect(new moodle_url('/admin/index.php'));
    } else if ($data = $form->get_data()) {
        // Persist selection to session state.
        $currentstate = state::get_state();
        $institution = $currentstate['institution'] ?? [];
        $institution['type_key'] = $data->type_key;
        state::update_state(['institution' => $institution]);

        // Advance to next step.
        redirect(new moodle_url($baseurl, [
            'step' => state::next_step(state::STEP_INSTITUTION_TYPE),
        ]));
    }

    $form->display();
}

/**
 * Identity step: name, shortname, color, timezone, languages.
 *
 * @param moodle_url $baseurl
 */
function local_meetinghouse_core_wizard_identity_step(moodle_url $baseurl) {
    $formurl = new moodle_url($baseurl, ['step' => state::STEP_IDENTITY]);
    $form = new identity_form($formurl);

    // Populate with current state.
    $state = state::get_state();
    if (!empty($state['institution'])) {
        $form->set_data($state['institution']);
    }

    if ($form->is_cancelled()) {
        redirect(new moodle_url($baseurl, ['step' => state::STEP_INSTITUTION_TYPE]));
    } else if ($data = $form->get_data()) {
        $currentstate = state::get_state();
        $institution = $currentstate['institution'] ?? [];

        foreach (
            ['name', 'shortname', 'primary_color', 'timezone',
                  'default_language', 'default_native_language',
                  'show_native_name_field', 'placement_course_shortname'] as $field
        ) {
            if (property_exists($data, $field)) {
                $institution[$field] = $data->$field;
            }
        }
        state::update_state(['institution' => $institution]);

        redirect(new moodle_url($baseurl, [
            'step' => state::next_step(state::STEP_IDENTITY),
        ]));
    }

    $form->display();
}

/**
 * Review step: show accumulated state, confirm Apply.
 *
 * @param moodle_url $baseurl
 */
function local_meetinghouse_core_wizard_review_step(moodle_url $baseurl) {
    global $OUTPUT;

    $state = state::get_state();
    $inst = $state['institution'] ?? [];

    if (empty($inst['name']) || empty($inst['shortname']) || empty($inst['type_key'])) {
        echo $OUTPUT->notification(
            get_string('missinginstitutionfields', 'local_meetinghouse_core'),
            \core\output\notification::NOTIFY_ERROR
        );
        $backurl = new moodle_url($baseurl, ['step' => state::STEP_INSTITUTION_TYPE]);
        echo $OUTPUT->single_button(
            $backurl,
            get_string('setupwizard_back', 'local_meetinghouse_core'),
            'get'
        );
        return;
    }

    echo html_writer::tag(
        'p',
        get_string('wizard_review_help', 'local_meetinghouse_core')
    );

    // Summary table.
    $table = new html_table();
    $table->attributes = ['class' => 'generaltable'];
    $table->head = [
        get_string('setting', 'local_meetinghouse_core'),
        get_string('value', 'local_meetinghouse_core'),
    ];

    $rows = [
        [get_string('setupwizard_institutiontype', 'local_meetinghouse_core'),
         institution_type::get_label($inst['type_key'])],
        [get_string('institution_name', 'local_meetinghouse_core'), s($inst['name'])],
        [get_string('institution_shortname', 'local_meetinghouse_core'),
         s($inst['shortname'])],
        [get_string('institution_primarycolor', 'local_meetinghouse_core'),
         html_writer::tag('span', s($inst['primary_color'] ?? ''), [
             'style' => 'display: inline-block; padding: 2px 10px; background: ' .
                        s($inst['primary_color'] ?? '#ccc') . '; color: #fff;',
         ])],
        [get_string('institution_timezone', 'local_meetinghouse_core'),
         s($inst['timezone'] ?? '')],
        [get_string('institution_defaultlanguage', 'local_meetinghouse_core'),
         s($inst['default_language'] ?? '')],
        [get_string('institution_defaultnativelanguage', 'local_meetinghouse_core'),
         s($inst['default_native_language'] ?? '')],
        [get_string('institution_placementcourse', 'local_meetinghouse_core'),
         s($inst['placement_course_shortname'] ?? '')],
    ];

    foreach ($rows as $row) {
        $table->data[] = $row;
    }

    echo html_writer::tag(
        'h3',
        get_string('setupwizard_typeandidentity', 'local_meetinghouse_core')
    );
    echo html_writer::table($table);

    // Show default vocabulary that will be seeded.
    $vocab = institution_type::default_division_vocabulary($inst['type_key']);
    echo html_writer::tag(
        'h3',
        get_string('setupwizard_divisionvocab', 'local_meetinghouse_core')
    );
    echo html_writer::tag(
        'p',
        get_string('wizard_review_vocab_help', 'local_meetinghouse_core')
    );
    $vocablist = array_map(fn($v) => format_string($v['label']), $vocab);
    echo html_writer::tag('p', implode(', ', $vocablist));

    // Action buttons.
    echo html_writer::start_tag('div', [
        'class' => 'wizard-buttons',
        'style' => 'display: flex; gap: 1rem; margin-top: 2rem;',
    ]);

    $backurl = new moodle_url($baseurl, ['step' => state::STEP_IDENTITY]);
    echo $OUTPUT->single_button(
        $backurl,
        get_string('setupwizard_back', 'local_meetinghouse_core'),
        'get'
    );

    $applyurl = new moodle_url($baseurl, [
        'step' => state::STEP_REVIEW,
        'action' => 'apply',
        'sesskey' => sesskey(),
    ]);
    $applybutton = new single_button(
        $applyurl,
        get_string('setupwizard_apply', 'local_meetinghouse_core'),
        'get'
    );
    $applybutton->primary = true;
    echo $OUTPUT->render($applybutton);

    echo html_writer::end_tag('div');
}

/**
 * Finish page: where the jobs the wizard does not do itself are done.
 */
function local_meetinghouse_core_wizard_done_step() {
    global $OUTPUT;

    $link = static function (string $plugin, string $path, string $key): string {
        if (!\core_component::get_component_directory($plugin)) {
            return '';
        }
        return ' ' . html_writer::link(new moodle_url($path), get_string($key, 'local_meetinghouse_core'));
    };
    $items = [
        get_string('setupwizard_done_profilefields', 'local_meetinghouse_core')
            . $link('block_meetinghouse_admin', '/blocks/meetinghouse_admin/intake_upload.php', 'setupwizard_done_intake'),
        get_string(
            'setupwizard_done_placement',
            'local_meetinghouse_core',
            s(\local_meetinghouse_core\institution::placement_course_shortname())
        )
            . $link('block_meetinghouse_admin', '/blocks/meetinghouse_admin/intake_upload.php', 'setupwizard_done_intake'),
        get_string('setupwizard_done_blocks', 'local_meetinghouse_core')
            . $link(
                'local_meetinghouse_transcript',
                '/local/meetinghouse_transcript/roles_setup.php',
                'setupwizard_done_rolesetup'
            ),
    ];
    echo html_writer::tag('h2', get_string('setupwizard_done_heading', 'local_meetinghouse_core'));
    echo html_writer::tag('p', get_string('setupwizard_done_intro', 'local_meetinghouse_core'));
    echo html_writer::alist($items);
    echo $OUTPUT->single_button(
        new moodle_url('/admin/index.php'),
        get_string('setupwizard_continue', 'local_meetinghouse_core'),
        'get'
    );
}
