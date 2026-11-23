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
 * Report Absence: a student reports an absence.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');

/**
 * The absence report a student fills in.
 */
class local_meetinghouse_transcript_report_absence_form extends moodleform {
    /**
     * What the documentation file manager accepts; the server enforces it.
     *
     * @return array
     */
    public static function file_options(): array {
        global $CFG;
        return [
            'subdirs' => 0,
            'maxfiles' => 1,
            'maxbytes' => $CFG->maxbytes,
            'accepted_types' => ['.pdf', '.jpg', '.jpeg', '.png', '.doc', '.docx'],
        ];
    }

    /**
     * The stored absence date for a day picked in the form.
     *
     * Absence dates have always been stored as server midnight of the reported
     * day, and the duplicate check compares them exactly, so the picked day is
     * turned back into that same value.
     *
     * @param int $picked the date selector's value
     * @return int
     */
    public static function stored_date(int $picked): int {
        $day = (new DateTime('@' . $picked))->setTimezone(core_date::get_user_timezone_object())->format('Y-m-d');
        return (int) strtotime($day);
    }

    /**
     * Form fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = 'local_meetinghouse_transcript';

        $mform->addElement('date_selector', 'absencedate', get_string('absence_date', $c));

        $mform->addElement('select', 'reason', get_string('absence_reason', $c), [
            'medical'  => get_string('reason_medical', $c),
            'personal' => get_string('reason_personal', $c),
            'family'   => get_string('reason_family', $c),
            'other'    => get_string('reason_other', $c),
        ]);

        $mform->addElement(
            'textarea',
            'details',
            get_string('absence_details', $c),
            ['rows' => 3, 'cols' => 60, 'maxlength' => 1000]
        );
        $mform->setType('details', PARAM_TEXT);

        $mform->addElement(
            'filemanager',
            'documentation',
            get_string('absence_documentation', $c),
            null,
            self::file_options()
        );
        $mform->addElement(
            'static',
            'documentationhelp',
            '',
            html_writer::div(get_string('absence_file_help', $c), 'small text-muted')
        );

        $this->add_action_buttons(false, get_string('submit_absence', $c));
    }

    /**
     * Refuses a future date and a second report for the same day.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        global $DB, $USER;
        $errors = parent::validation($data, $files);
        $timestamp = self::stored_date((int) $data['absencedate']);
        if (!$timestamp || $timestamp > time() + DAYSECS) {
            $errors['absencedate'] = get_string('invalid_date', 'local_meetinghouse_transcript');
        } else if (
            $DB->record_exists(
                'local_meetinghouse_transcript_absences',
                ['userid' => $USER->id, 'absencedate' => $timestamp]
            )
        ) {
            $errors['absencedate'] = get_string('absence_duplicate', 'local_meetinghouse_transcript');
        }
        return $errors;
    }
}

require_login();
$syscontext = context_system::instance();
// Students hold the student role in their courses, not at site level, so the right is also looked for in any
// course they are enrolled in, as Update my information does.
$canreport = has_capability('local/meetinghouse_transcript:reportabsence', $syscontext);
if (!$canreport) {
    foreach (enrol_get_users_courses($USER->id, true, 'id') as $enrolled) {
        if (has_capability('local/meetinghouse_transcript:reportabsence', context_course::instance($enrolled->id))) {
            $canreport = true;
            break;
        }
    }
}
if (!$canreport) {
    throw new required_capability_exception($syscontext, 'local/meetinghouse_transcript:reportabsence', 'nopermissions', '');
}

$PAGE->set_url('/local/meetinghouse_transcript/report_absence.php');
$PAGE->set_context($syscontext);
$PAGE->set_title(get_string('report_absence', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('report_absence', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

$form = new local_meetinghouse_transcript_report_absence_form($PAGE->url);

// Handle form submission.
if ($data = $form->get_data()) {
    $validreasons = ['medical', 'personal', 'family', 'other'];

    $record = new stdClass();
    $record->userid      = $USER->id;
    $record->absencedate = local_meetinghouse_transcript_report_absence_form::stored_date((int) $data->absencedate);
    $record->reason      = in_array($data->reason, $validreasons, true) ? $data->reason : 'other';
    $record->details     = $data->details;
    $record->status      = 'pending';
    $record->timecreated = time();
    $record->timemodified = time();
    $absenceid = $DB->insert_record('local_meetinghouse_transcript_absences', $record);

    file_save_draft_area_files(
        (int) $data->documentation,
        $syscontext->id,
        'local_meetinghouse_transcript',
        'absence_documentation',
        $absenceid,
        local_meetinghouse_transcript_report_absence_form::file_options()
    );

    // Notify assigned coordinators.
    $record->id = $absenceid;
    \local_meetinghouse_transcript\absence_notifier::notify_coordinators_on_submit($record, $USER);

    \core\notification::success(get_string('absence_submitted', 'local_meetinghouse_transcript'));
    redirect(new moodle_url('/local/meetinghouse_transcript/report_absence.php'));
}

// Page output.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('report_absence', 'local_meetinghouse_transcript'));

// Show existing reports for this student.
$myabsences = $DB->get_records(
    'local_meetinghouse_transcript_absences',
    ['userid' => $USER->id],
    'absencedate DESC',
    '*',
    0,
    20
);

// Form.
echo '<div class="card mb-4"><div class="card-body">';
echo '<h5 class="card-title">' . get_string('new_absence_report', 'local_meetinghouse_transcript') . '</h5>';
$form->display();
echo '</div></div>';

// My absence history.
if (!empty($myabsences)) {
    echo '<h5>' . get_string('my_absences', 'local_meetinghouse_transcript') . '</h5>';
    $table = new html_table();
    $table->head = [
        get_string('date'),
        get_string('absence_reason', 'local_meetinghouse_transcript'),
        get_string('status'),
        get_string('absence_details', 'local_meetinghouse_transcript'),
        get_string('documentation', 'local_meetinghouse_transcript'),
    ];
    $table->attributes['class'] = 'generaltable';

    $statuscolors = ['pending' => 'warning', 'approved' => 'success', 'denied' => 'danger'];
    $statuslabels = [
        'pending'  => get_string('absence_pending', 'local_meetinghouse_transcript'),
        'approved' => get_string('absence_approved_label', 'local_meetinghouse_transcript'),
        'denied'   => get_string('absence_denied_label', 'local_meetinghouse_transcript'),
    ];
    $fs = get_file_storage();

    foreach ($myabsences as $ab) {
        $statusbadge = html_writer::tag(
            'span',
            $statuslabels[$ab->status] ?? s($ab->status),
            ['class' => 'badge bg-' . ($statuscolors[$ab->status] ?? 'secondary')]
        );

        // Check for attached file.
        $files = $fs->get_area_files(
            $syscontext->id,
            'local_meetinghouse_transcript',
            'absence_documentation',
            $ab->id,
            'filename',
            false
        );
        $filelink = '';
        foreach ($files as $f) {
            $url = moodle_url::make_pluginfile_url(
                $f->get_contextid(),
                $f->get_component(),
                $f->get_filearea(),
                $f->get_itemid(),
                $f->get_filepath(),
                $f->get_filename()
            );
            $filelink .= html_writer::link(
                $url,
                s($f->get_filename()),
                ['class' => 'small', 'target' => '_blank']
            ) . ' ';
        }

        $detailtext = s($ab->details);
        if ($ab->status === 'denied' && !empty($ab->reviewnote)) {
            $detailtext .= '<br><span class="small text-danger">'
                . get_string('review_note', 'local_meetinghouse_transcript') . ': '
                . s($ab->reviewnote) . '</span>';
        }

        $table->data[] = [
            userdate($ab->absencedate, get_string('strftimedate', 'langconfig')),
            get_string('reason_' . $ab->reason, 'local_meetinghouse_transcript'),
            $statusbadge,
            $detailtext,
            $filelink ?: ' - ',
        ];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->footer();
