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
 * New intake wizard.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/cohort/lib.php');

use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\transcript_course_builder;

require_login();

$context = context_system::instance();
require_capability('local/meetinghouse_transcript:manage', $context);

$step = optional_param('step', 1, PARAM_INT);
$cohortid = optional_param('cohortid', 0, PARAM_INT);

// Every later step keys on the cohort id, so another school's id is
// refused once here before any step reads or writes.
if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => $step, 'cohortid' => $cohortid]));
$PAGE->set_title(get_string('intake_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('intake_wizard', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$totalsteps = 5;

// Handle submissions.
if (data_submitted() && confirm_sesskey()) {
    switch ($step) {
        case 1: // Select or create cohort.
            $cohortid = optional_param('cohortid', 0, PARAM_INT);
            $newname = optional_param('new_cohort_name', '', PARAM_TEXT);
            if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
                throw new moodle_exception(
                    'nopermissions',
                    'error',
                    '',
                    get_string('noperm_cohort', 'local_meetinghouse_transcript')
                );
            }

            // A school member may only pick from their own cohorts; creating
            // one here would leave it outside every school, so that path is
            // reserved for the site admin.
            if (!$cohortid && !empty(trim($newname)) && school_scope::is_scoped()) {
                redirect(
                    new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => 1]),
                    get_string('intake_create_adminonly', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }

            if (!$cohortid && !empty(trim($newname))) {
                // Create new cohort.
                $cohort = new stdClass();
                $cohort->name = trim($newname);
                $cohort->idnumber = clean_param(strtolower(str_replace(' ', '-', trim($newname))), PARAM_ALPHANUMEXT);
                $cohort->contextid = $context->id;
                $cohort->description = '';
                $cohort->descriptionformat = FORMAT_HTML;
                $cohortid = cohort_add_cohort($cohort);
                // The school's staff see the cohort only once it is theirs.
                $tenantid = optional_param('tenantid', 0, PARAM_INT);
                if ($tenantid && \local_meetinghouse_transcript\tenant_manager::get_tenant($tenantid)) {
                    \local_meetinghouse_transcript\tenant_manager::assign_cohort($tenantid, $cohortid);
                }
            }

            if ($cohortid) {
                redirect(new moodle_url(
                    '/local/meetinghouse_transcript/wizard_intake.php',
                    ['step' => 2, 'cohortid' => $cohortid]
                ));
            } else {
                redirect(
                    new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => 1]),
                    get_string('error_no_cohort', 'local_meetinghouse_transcript'),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }
            break;

        case 2: // Create transcript course.
            // A cohort that has one gets what the page listed as missing from it.
            if (\local_meetinghouse_transcript\wizard_helper::cohort_has_hub_course($cohortid)) {
                $result = transcript_course_builder::build($cohortid);
                redirect(
                    new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => 3, 'cohortid' => $cohortid]),
                    implode(' ', $result->errors),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            }
            $data = new stdClass();
            $data->cohortid = $cohortid;
            $data->coursename = optional_param('coursename', '', PARAM_TEXT);
            $data->categoryid = required_param('categoryid', PARAM_INT);
            if (!isset(school_scope::course_categories()[$data->categoryid])) {
                throw new moodle_exception('unknowncategory');
            }
            $data->startdate = required_param('startdate', PARAM_INT);
            $data->enddate = required_param('enddate', PARAM_INT);
            // A picked date is stored as that day's UTC midnight, the value the
            // page used to compute in the browser; no pick keeps the posted default.
            foreach (['startdate', 'enddate'] as $datefield) {
                $rawdate = optional_param($datefield . '_raw', '', PARAM_TEXT);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawdate)) {
                    $data->{$datefield} = strtotime($rawdate . ' 00:00:00 UTC');
                }
            }
            $data->sessions_per_day = optional_param('sessions_per_day', 3, PARAM_INT);

            // Include group identifier in course name if provided.
            $groupname = optional_param('groupname', '', PARAM_TEXT);
            if (!empty(trim($groupname)) && !empty($data->coursename)) {
                // Only append if not already in the name.
                if (strpos($data->coursename, trim($groupname)) === false) {
                    $data->coursename = trim($groupname) . ' ' . $data->coursename;
                }
            }
            $data->groupname = $groupname;

            // Days.
            $days = optional_param_array('days', [], PARAM_INT);
            $data->days = $days;

            // Session times.
            for ($i = 1; $i <= 8; $i++) {
                $data->{"session_{$i}_start"} = optional_param("session_{$i}_start", '', PARAM_TEXT);
                $data->{"session_{$i}_end"} = optional_param("session_{$i}_end", '', PARAM_TEXT);
            }

            $result = transcript_course_builder::build($cohortid, $data);

            if ($result->courseid) {
                redirect(
                    new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => 3, 'cohortid' => $cohortid]),
                    implode(' ', $result->errors),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            } else {
                redirect(
                    new moodle_url(
                        '/local/meetinghouse_transcript/wizard_intake.php',
                        ['step' => 2, 'cohortid' => $cohortid]
                    ),
                    implode(' ', $result->errors),
                    null,
                    \core\output\notification::NOTIFY_ERROR
                );
            }
            break;

        case 3: // Textbook course enrollment  -  just advance (manual step).
            redirect(new moodle_url(
                '/local/meetinghouse_transcript/wizard_intake.php',
                ['step' => 4, 'cohortid' => $cohortid]
            ));
            break;

        case 4: // Placement test  -  just advance (manual step).
            redirect(new moodle_url(
                '/local/meetinghouse_transcript/wizard_intake.php',
                ['step' => 5, 'cohortid' => $cohortid]
            ));
            break;

        case 5: // Summary  -  done.
            redirect(
                new moodle_url('/local/meetinghouse_transcript/dashboard.php', ['cohortid' => $cohortid]),
                get_string('intake_complete', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_SUCCESS
            );
            break;
    }
}

echo $OUTPUT->header();

$cohort = $cohortid ? $DB->get_record('cohort', ['id' => $cohortid]) : null;

// Progress bar.
$steplabels = [
    1 => get_string('step_cohort', 'local_meetinghouse_transcript'),
    2 => get_string('step_transcript_course', 'local_meetinghouse_transcript'),
    3 => get_string('step_textbooks', 'local_meetinghouse_transcript'),
    4 => get_string('step_placement', 'local_meetinghouse_transcript'),
    5 => get_string('step_review', 'local_meetinghouse_transcript'),
];

echo html_writer::start_div('d-flex gap-1 mb-4');
foreach ($steplabels as $num => $label) {
    $active = ($num === $step) ? 'btn-primary' : ($num < $step ? 'btn-success' : 'btn-outline-secondary');
    echo html_writer::tag('span', "{$num}. {$label}", [
        'class' => "btn btn-sm {$active} disabled flex-fill text-center",
    ]);
}
echo html_writer::end_div();

echo html_writer::start_tag('form', [
    'method' => 'post',
    'action' => (new moodle_url(
        '/local/meetinghouse_transcript/wizard_intake.php',
        ['step' => $step, 'cohortid' => $cohortid]
    ))->out(false),
]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);

switch ($step) {
    case 1: // Select or create cohort.
        echo $OUTPUT->heading(get_string('step_cohort', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_cohort_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        if (school_scope::is_empty()) {
            echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
            echo $OUTPUT->footer();
            exit;
        }
        $cohorts = school_scope::cohorts();
        echo html_writer::start_div('row g-3', ['style' => 'max-width:600px']);

        echo html_writer::start_div('col-12');
        echo html_writer::tag(
            'label',
            get_string('existing_cohort', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        $opts = [0 => ' -  ' . get_string('create_new', 'local_meetinghouse_transcript') . '  - '];
        foreach ($cohorts as $c) {
            $count = $DB->count_records('cohort_members', ['cohortid' => $c->id]);
            $opts[$c->id] = get_string(
                'intake_cohort_members',
                'local_meetinghouse_transcript',
                (object) ['name' => format_string($c->name), 'count' => $count]
            );
        }
        echo html_writer::select($opts, 'cohortid', $cohortid, false, ['class' => 'form-select']);
        echo html_writer::end_div();

        if (!school_scope::is_scoped()) {
            echo html_writer::start_div('col-12');
            echo html_writer::tag(
                'label',
                get_string('or_create_new', 'local_meetinghouse_transcript'),
                ['class' => 'form-label fw-bold']
            );
            echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'new_cohort_name',
                'class' => 'form-control',
                'placeholder' => get_string('intake_cohort_placeholder', 'local_meetinghouse_transcript')]);
            echo html_writer::tag(
                'small',
                get_string('new_cohort_help', 'local_meetinghouse_transcript'),
                ['class' => 'text-muted']
            );
            echo html_writer::end_div();

            $schools = [0 => get_string('intake_school_none', 'local_meetinghouse_transcript')];
            foreach (\local_meetinghouse_transcript\tenant_manager::get_active_tenants() as $t) {
                $schools[$t->id] = format_string($t->name);
            }
            echo html_writer::start_div('col-12');
            echo html_writer::tag(
                'label',
                get_string('intake_school', 'local_meetinghouse_transcript'),
                ['class' => 'form-label fw-bold']
            );
            echo html_writer::select($schools, 'tenantid', 0, false, ['class' => 'form-select']);
            echo html_writer::tag(
                'small',
                get_string('intake_school_help', 'local_meetinghouse_transcript'),
                ['class' => 'text-muted']
            );
            echo html_writer::end_div();
        }

        echo html_writer::end_div();
        break;

    case 2: // Create transcript course.
        echo $OUTPUT->heading(get_string('step_transcript_course', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string(
            'step_transcript_course_desc',
            'local_meetinghouse_transcript',
            format_string($cohort->name ?? '')
        ), ['class' => 'text-muted']);

        $plan = transcript_course_builder::plan($cohortid);
        $planview = new \local_meetinghouse_transcript\output\transcript_course_plan($plan);
        echo $OUTPUT->render_from_template(
            'local_meetinghouse_transcript/transcript_course_plan',
            $planview->export_for_template($PAGE->get_renderer('core'))
        );
        if ($plan->courseid) {
            echo html_writer::tag(
                'p',
                get_string('hub_skip_or_create', 'local_meetinghouse_transcript'),
                ['class' => 'text-muted']
            );
            break;
        }

        // Reuse setup_form fields inline.
        $categories = school_scope::course_categories();
        echo html_writer::start_div('row g-3', ['style' => 'max-width:700px']);

        echo html_writer::start_div('col-md-5');
        echo html_writer::tag(
            'label',
            get_string('course_name', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'coursename',
            'value' => get_string(
                'intake_default_coursename',
                'local_meetinghouse_transcript',
                $cohort->name ?? get_string('cohort', 'local_meetinghouse_transcript')
            ),
            'class' => 'form-control']);
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-3');
        echo html_writer::tag(
            'label',
            get_string('group_identifier', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'groupname',
            'class' => 'form-control', 'placeholder' => get_string('intake_group_placeholder', 'local_meetinghouse_transcript')]);
        echo html_writer::tag(
            'small',
            get_string('group_identifier_help', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted']
        );
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('course_category', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::select($categories, 'categoryid', '', false, ['class' => 'form-select']);
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('program_start', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'startdate_raw',
            'class' => 'form-control']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'startdate', 'value' => time()]);
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('program_end', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::empty_tag('input', ['type' => 'date', 'name' => 'enddate_raw',
            'class' => 'form-control']);
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'enddate', 'value' => time() + 270 * DAYSECS]);
        echo html_writer::end_div();

        echo html_writer::start_div('col-md-4');
        echo html_writer::tag(
            'label',
            get_string('sessions_per_day', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::select(
            array_combine(range(1, 6), range(1, 6)),
            'sessions_per_day',
            3,
            false,
            ['class' => 'form-select']
        );
        echo html_writer::end_div();

        // Day checkboxes.
        echo html_writer::start_div('col-12');
        echo html_writer::tag(
            'label',
            get_string('active_days', 'local_meetinghouse_transcript'),
            ['class' => 'form-label fw-bold']
        );
        echo html_writer::start_div('d-flex gap-3');
        $daynames = [];
        foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $daykey) {
            $daynames[] = get_string($daykey, 'calendar');
        }
        $defaulton = \local_meetinghouse_core\teaching_week::days();
        foreach ($daynames as $i => $dn) {
            $checked = in_array($i, $defaulton) ? ' checked' : '';
            echo "<label class='form-check-label'><input type='checkbox' name='days[{$i}]' value='1' "
                . "class='form-check-input'{$checked}> {$dn}</label>";
        }
        echo html_writer::end_div();
        echo html_writer::end_div();

        // Session times (first 3).
        $defaults = [1 => ['08:00', '09:30'], 2 => ['09:45', '11:15'], 3 => ['11:30', '13:00']];
        for ($i = 1; $i <= 3; $i++) {
            echo html_writer::start_div('col-md-3');
            echo html_writer::tag(
                'label',
                get_string('intake_session_n', 'local_meetinghouse_transcript', $i),
                ['class' => 'form-label small']
            );
            echo html_writer::empty_tag('input', ['type' => 'text', 'name' => "session_{$i}_start",
                'value' => $defaults[$i][0], 'class' => 'form-control form-control-sm',
                'placeholder' => get_string('intake_session_start', 'local_meetinghouse_transcript')]);
            echo html_writer::empty_tag('input', ['type' => 'text', 'name' => "session_{$i}_end",
                'value' => $defaults[$i][1], 'class' => 'form-control form-control-sm mt-1',
                'placeholder' => get_string('intake_session_end', 'local_meetinghouse_transcript')]);
            echo html_writer::end_div();
        }

        echo html_writer::end_div();
        break;

    case 3: // Textbook courses.
        echo $OUTPUT->heading(get_string('step_textbooks', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_textbooks_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        // Show courses cohort members are enrolled in.
        $members = $DB->get_fieldset_select('cohort_members', 'userid', 'cohortid = ?', [$cohortid]);
        $academicourses = \local_meetinghouse_transcript\wizard_helper::get_academic_courses_for_users($members);

        if (empty($academicourses)) {
            echo $OUTPUT->notification(get_string('no_textbook_courses', 'local_meetinghouse_transcript'), 'warning');
            echo html_writer::tag('p', get_string('textbook_enroll_instructions', 'local_meetinghouse_transcript'));
        } else {
            echo html_writer::tag(
                'p',
                get_string('textbook_found', 'local_meetinghouse_transcript', count($academicourses)),
                ['class' => 'text-success']
            );

            echo '<table class="table table-striped"><thead><tr>'
                . '<th>' . get_string('course') . '</th><th class="text-center">'
                . get_string('intake_col_enrolled', 'local_meetinghouse_transcript') . '</th>'
                . '<th class="text-center">' . get_string('intake_col_gradeitems', 'local_meetinghouse_transcript')
                . '</th><th>' . get_string('status') . '</th>'
                . '</tr></thead><tbody>';

            foreach ($academicourses as $ac) {
                $statusicon = $ac->grade_items > 0 ? '&#10003;' : '&#9888;';
                $statusclass = $ac->grade_items > 0 ? 'text-success' : 'text-warning';
                $statustext = $ac->grade_items > 0
                    ? get_string('gradebook_ready', 'local_meetinghouse_transcript')
                    : get_string('gradebook_empty', 'local_meetinghouse_transcript');

                echo '<tr>'
                    . '<td><a href="' . (new moodle_url('/course/view.php', ['id' => $ac->id]))->out(false) . '">'
                    . format_string($ac->fullname) . '</a></td>'
                    . '<td class="text-center">' . $ac->enrolled_count . '</td>'
                    . '<td class="text-center">' . $ac->grade_items . '</td>'
                    . "<td class=\"{$statusclass}\">{$statusicon} {$statustext}</td>"
                    . '</tr>';
            }
            echo '</tbody></table>';
        }

        echo html_writer::tag(
            'p',
            get_string('textbook_continue', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted small mt-3']
        );
        break;

    case 4: // Placement test.
        echo $OUTPUT->heading(get_string('step_placement', 'local_meetinghouse_transcript'), 3);
        echo html_writer::tag('p', get_string('step_placement_desc', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);

        // Check for mhcat instances.
        $members = $DB->get_fieldset_select('cohort_members', 'userid', 'cohortid = ?', [$cohortid]);
        $catquizcourses = \local_meetinghouse_transcript\wizard_helper::get_catquiz_courses_for_users($members);

        if (empty($catquizcourses)) {
            echo $OUTPUT->notification(get_string('no_placement_courses', 'local_meetinghouse_transcript'), 'info');
            echo html_writer::tag('p', get_string('placement_instructions', 'local_meetinghouse_transcript'));
        } else {
            echo html_writer::tag(
                'p',
                get_string('placement_found', 'local_meetinghouse_transcript'),
                ['class' => 'text-success']
            );

            foreach ($catquizcourses as $pc) {
                echo html_writer::div(
                    html_writer::link(
                        new moodle_url('/course/view.php', ['id' => $pc->id]),
                        format_string($pc->fullname)
                    ) . ' - ' . get_string('intake_placement_tests', 'local_meetinghouse_transcript', (int) $pc->quiz_count),
                    'mb-1'
                );
            }
        }

        echo html_writer::tag(
            'p',
            get_string('placement_continue', 'local_meetinghouse_transcript'),
            ['class' => 'text-muted small mt-3']
        );
        break;

    case 5: // Review.
        echo $OUTPUT->heading(get_string('step_review', 'local_meetinghouse_transcript'), 3);

        $membercount = $DB->count_records('cohort_members', ['cohortid' => $cohortid]);

        $checklist = \local_meetinghouse_transcript\wizard_helper::get_intake_checklist($cohortid);

        echo '<table class="table" style="max-width:600px">';
        foreach ($checklist as $item) {
            $icon = $item->done ? '<span class="text-success h5">&#10003;</span>'
                : '<span class="text-danger h5">&#10007;</span>';
            echo "<tr><td width=\"40\">{$icon}</td><td>"
                . "<strong>{$item->label}</strong><br>"
                . "<small class=\"text-muted\">{$item->detail}</small>"
                . "</td></tr>";
        }
        echo '</table>';

        $alldone = !in_array(false, array_column($checklist, 'done'));
        if ($alldone) {
            echo $OUTPUT->notification(get_string('intake_all_ready', 'local_meetinghouse_transcript'), 'success');
        } else {
            echo $OUTPUT->notification(get_string('intake_incomplete', 'local_meetinghouse_transcript'), 'warning');
        }
        break;
}

// Navigation buttons.
echo html_writer::start_div('d-flex justify-content-between mt-4');
if ($step > 1) {
    echo html_writer::link(
        new moodle_url('/local/meetinghouse_transcript/wizard_intake.php', ['step' => $step - 1, 'cohortid' => $cohortid]),
        '&laquo; ' . get_string('back', 'local_meetinghouse_transcript'),
        ['class' => 'btn btn-outline-secondary']
    );
} else {
    echo html_writer::tag('span', '');
}

$btnlabel = ($step === $totalsteps)
    ? get_string('go_to_dashboard', 'local_meetinghouse_transcript')
    : get_string('next_step', 'local_meetinghouse_transcript');
echo html_writer::tag('button', $btnlabel . ' &raquo;', [
    'type' => 'submit', 'class' => 'btn btn-primary',
]);
echo html_writer::end_div();

echo html_writer::end_tag('form');
echo $OUTPUT->footer();
