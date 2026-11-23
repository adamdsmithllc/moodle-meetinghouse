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
 * Program schedule upload from a CSV file.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');

use local_meetinghouse_transcript\school_scope;

/**
 * The program schedule upload: a cohort and its CSV file.
 */
class local_meetinghouse_transcript_program_schedule_upload_form extends moodleform {
    /**
     * Form fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = 'local_meetinghouse_transcript';

        $mform->addElement('select', 'cohortid', get_string('cohort', $c), $this->_customdata['cohorts']);
        $mform->addRule('cohortid', null, 'required');

        $mform->addElement(
            'filepicker',
            'csvfile',
            get_string('psched_csvfile', $c),
            null,
            ['accepted_types' => ['.csv']]
        );
        $mform->addRule('csvfile', null, 'required');
        $mform->addElement(
            'static',
            'csvformat',
            '',
            html_writer::div(
                get_string('psched_csv_format', $c, (object)[
                'first' => \local_meetinghouse_transcript\exam_schedule_engine::weekday_name(
                    \local_meetinghouse_core\teaching_week::first_day()
                ),
                'last' => \local_meetinghouse_transcript\exam_schedule_engine::weekday_name(
                    \local_meetinghouse_core\teaching_week::last_day()
                ),
                ]),
                'small text-muted'
            )
        );

        $this->add_action_buttons(false, get_string('psched_upload_button', $c));
    }
}

require_login();
require_capability('local/meetinghouse_transcript:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHA);
$cohortid = optional_param('cohortid', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

// Upload and delete both key on the posted cohort id, so another school's
// id is refused before either runs.
if ($cohortid && !school_scope::can_see_cohort($cohortid)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
}

$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/program_schedule_upload.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('psched_upload_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('psched_upload_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

$now = time();

// The picker lists the viewer's own cohorts only.
$cohorts = school_scope::cohorts();
$cohortoptions = ['' => get_string('psched_selectcohort', 'local_meetinghouse_transcript')];
foreach ($cohorts as $c) {
    $cohortoptions[$c->id] = format_string($c->name);
}
$form = new local_meetinghouse_transcript_program_schedule_upload_form($PAGE->url, ['cohorts' => $cohortoptions]);

// Handle CSV upload.
if (($data = $form->get_data()) && !empty($data->cohortid)) {
    $cohortid = (int) $data->cohortid;
    if (!school_scope::can_see_cohort($cohortid)) {
        throw new moodle_exception('nopermissions', 'error', '', get_string('noperm_cohort', 'local_meetinghouse_transcript'));
    }
    $cohort = $DB->get_record('cohort', ['id' => $cohortid], '*', MUST_EXIST);

    $content = $form->get_file_content('csvfile');
    if ($content === false || $content === '') {
        redirect(
            $PAGE->url,
            get_string('psched_nofile', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $lines = preg_split('/\r?\n/', $content);

    // Parse the CSV.
    $trackheaders = str_getcsv(array_shift($lines), ',', '"', '\\'); // Row 1: track names.
    $colheaders = str_getcsv(array_shift($lines), ',', '"', '\\');    // Row 2: column headers.

    // Every named column header from the fifth column on starts a track;
    // the track name is whatever the institution wrote there.
    $tracks = [];
    for ($i = 0; $i < count($trackheaders); $i++) {
        $th = trim($trackheaders[$i]);
        if (!empty($th) && $i >= 4) { // Skip Notes, week start, week end and Week columns.
            $tracks[] = ['name' => $th, 'startcol' => $i];
        }
    }

    // Parse data rows.
    $weeks = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if (empty($line)) {
            continue;
        }

        $cols = str_getcsv($line, ',', '"', '\\');
        if (count($cols) < 4) {
            continue;
        }

        // Columns 2 and 3 hold the dates of the teaching week's first and
        // last day. They are stored under the original format's keys,
        // 'sunday' and 'thursday', which saved schedules already use.
        $notes = trim($cols[0] ?? '');
        $sunday = trim($cols[1] ?? '');
        $thursday = trim($cols[2] ?? '');
        $weeknum = trim($cols[3] ?? '');

        // Skip if no week number and no dates.
        if ($weeknum === '' && empty($sunday)) {
            continue;
        }

        $week = [
            'notes' => $notes,
            'sunday' => $sunday,
            'thursday' => $thursday,
            'week' => $weeknum,
            'tracks' => [],
        ];

        // Parse each track (5 columns per track: Book, Lv, Exam, Content, %).
        foreach ($tracks as $idx => $track) {
            $sc = $track['startcol'];
            $week['tracks'][] = [
                'book' => trim($cols[$sc] ?? ''),
                'level' => trim($cols[$sc + 1] ?? ''),
                'exam' => trim($cols[$sc + 2] ?? ''),
                'content' => trim($cols[$sc + 3] ?? ''),
                'percent' => trim($cols[$sc + 4] ?? ''),
            ];
        }

        $weeks[] = $week;
    }

    $scheduledata = [
        'tracks' => array_map(function ($t) {
            return $t['name'];
        }, $tracks),
        'weeks' => $weeks,
    ];

    // Save or update.
    $existing = $DB->get_record('local_meetinghouse_transcript_schedules', ['cohortid' => $cohortid]);
    if ($existing) {
        $existing->name = get_string('psched_schedule_name', 'local_meetinghouse_transcript', $cohort->name);
        $existing->scheduledata = json_encode($scheduledata);
        $existing->tracks = count($tracks);
        $existing->timemodified = $now;
        $DB->update_record('local_meetinghouse_transcript_schedules', $existing);
    } else {
        $record = new stdClass();
        $record->cohortid = $cohortid;
        $record->name = get_string('psched_schedule_name', 'local_meetinghouse_transcript', $cohort->name);
        $record->scheduledata = json_encode($scheduledata);
        $record->tracks = count($tracks);
        $record->createdby = $USER->id;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $DB->insert_record('local_meetinghouse_transcript_schedules', $record);
    }

    // The sittings follow the schedule they were planned from.
    $regen = \local_meetinghouse_transcript\exam_schedule_engine::generate_for_cohort($cohortid);
    redirect(
        new moodle_url('/local/meetinghouse_transcript/program_schedule.php', ['cohortid' => $cohortid]),
        get_string(
            'psched_uploaded',
            'local_meetinghouse_transcript',
            (object) ['weeks' => count($weeks), 'tracks' => count($tracks)]
        ) . ' '
            . get_string('sched_msg_regenerated', 'local_meetinghouse_transcript', (object) [
                'created' => $regen[0], 'updated' => $regen[1], 'preserved' => $regen[2]])
            . (($regen[3] ?? 0) ? ' ' . get_string('sched_msg_unconfirmed', 'local_meetinghouse_transcript', (object) [
                'sittings' => $regen[3], 'windows' => $regen[4] ?? 0, 'kept' => $regen[5] ?? 0]) : ''),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Handle delete: asked first, then done on the confirmed post.
if ($action === 'delete' && $cohortid && !$confirm) {
    // A schedule outlives its cohort, and the list shows it as Unknown; it must still be deletable.
    $cohortname = $DB->get_field('cohort', 'name', ['id' => $cohortid]);
    $cohortname = ($cohortname === false)
        ? get_string('unknown', 'local_meetinghouse_transcript')
        : format_string($cohortname);
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('psched_delete_confirm', 'local_meetinghouse_transcript', $cohortname),
        new moodle_url($PAGE->url, ['action' => 'delete', 'cohortid' => $cohortid, 'confirm' => 1,
            'sesskey' => sesskey()]),
        $PAGE->url
    );
    echo $OUTPUT->footer();
    exit;
}
if ($action === 'delete' && $cohortid && $confirm && confirm_sesskey()) {
    $DB->delete_records('local_meetinghouse_transcript_schedules', ['cohortid' => $cohortid]);
    $orphaned = \local_meetinghouse_transcript\exam_schedule_engine::orphan_cohort($cohortid);
    redirect(
        $PAGE->url,
        get_string('psched_deleted', 'local_meetinghouse_transcript') . ' '
        . get_string('sched_msg_orphaned', 'local_meetinghouse_transcript', $orphaned),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Load the schedules that belong to the viewer's cohorts.
[$scopesql, $scopeparams] = school_scope::cohort_in_sql('cohortid');
$schedules = $DB->get_records_select(
    'local_meetinghouse_transcript_schedules',
    $scopesql ?: '1=1',
    $scopeparams,
    '',
    'id, cohortid, name, tracks, timemodified'
);
$schedbycoort = [];
foreach ($schedules as $s) {
    $schedbycoort[$s->cohortid] = $s;
}

echo $OUTPUT->header();

if (school_scope::is_empty()) {
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Upload form.
echo $OUTPUT->heading(get_string('psched_upload_heading', 'local_meetinghouse_transcript'), 3);
$form->display();

// Existing schedules.
echo $OUTPUT->heading(get_string('psched_existing', 'local_meetinghouse_transcript'), 3);
if (empty($schedules)) {
    echo html_writer::tag('p', get_string('psched_none', 'local_meetinghouse_transcript'), ['class' => 'text-muted']);
} else {
    echo '<table class="table table-striped">';
    echo '<thead><tr><th>' . get_string('cohort', 'local_meetinghouse_transcript') . '</th><th>'
        . get_string('psched_col_tracks', 'local_meetinghouse_transcript') . '</th><th>'
        . get_string('psched_col_updated', 'local_meetinghouse_transcript') . '</th><th>'
        . get_string('actions') . '</th></tr></thead>';
    echo '<tbody>';
    foreach ($schedules as $s) {
        $cohortname = isset($cohorts[$s->cohortid])
            ? format_string($cohorts[$s->cohortid]->name)
            : get_string('unknown', 'local_meetinghouse_transcript');
        echo '<tr>';
        echo '<td>' . $cohortname . '</td>';
        echo '<td>' . (int) $s->tracks . '</td>';
        echo '<td>' . userdate($s->timemodified, '%Y-%m-%d %H:%M') . '</td>';
        echo '<td>';
        $viewurl = new moodle_url('/local/meetinghouse_transcript/program_schedule.php', ['cohortid' => $s->cohortid]);
        echo html_writer::link($viewurl, get_string('view'), ['class' => 'btn btn-sm btn-outline-primary']) . ' ';
        $delurl = new moodle_url($PAGE->url, ['action' => 'delete', 'cohortid' => $s->cohortid]);
        echo html_writer::link($delurl, get_string('delete'), ['class' => 'btn btn-sm btn-outline-danger']);
        echo '</td></tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
