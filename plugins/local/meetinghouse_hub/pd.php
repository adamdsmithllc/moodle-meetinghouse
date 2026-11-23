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
 * My Professional Development: a teacher logs PD activities for approval.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');

/**
 * The PD activity a teacher logs for approval.
 */
class local_meetinghouse_hub_pd_form extends moodleform {
    /**
     * What the certificate file manager accepts; the server enforces it.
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
     * The stored date for a day picked in the form.
     *
     * PD dates have always been stored as server midnight of the day, and the
     * yearly totals compare against server-time year bounds, so the picked day
     * is turned back into that same value.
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
        $c = 'local_meetinghouse_hub';

        $mform->addElement('text', 'title', get_string('title', $c), ['size' => 50, 'maxlength' => 255]);
        $mform->setType('title', PARAM_TEXT);
        $mform->addRule('title', null, 'required', null, 'client');

        $mform->addElement('select', 'pdtype', get_string('pdtype', $c), $this->_customdata['pdtypes']);

        $mform->addElement('text', 'hours', get_string('hours', $c), ['size' => 6]);
        $mform->setType('hours', PARAM_FLOAT);
        $mform->addRule('hours', null, 'required', null, 'client');

        $mform->addElement(
            'text',
            'provider',
            get_string('provider', $c),
            ['size' => 50, 'maxlength' => 255, 'placeholder' => get_string('pd_providerhint', $c)]
        );
        $mform->setType('provider', PARAM_TEXT);

        $mform->addElement('date_selector', 'startdate', get_string('startdate', $c));

        $mform->addElement('date_selector', 'enddate', get_string('enddate', $c), ['optional' => true]);

        $mform->addElement('textarea', 'description', get_string('description', $c), ['rows' => 2, 'cols' => 60]);
        $mform->setType('description', PARAM_CLEANHTML);

        $mform->addElement(
            'text',
            'externalurl',
            get_string('externalurl', $c),
            ['size' => 60, 'maxlength' => 1333, 'placeholder' => 'https://']
        );
        $mform->setType('externalurl', PARAM_URL);

        $mform->addElement('filemanager', 'certificate', get_string('certificate', $c), null, self::file_options());

        $this->add_action_buttons(false, get_string('pd_submit', $c));
    }

    /**
     * Refuses hours the column cannot hold and an end before the start.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $hours = (float) $data['hours'];
        if ($hours <= 0 || $hours >= 10000) {
            $errors['hours'] = get_string('pd_hoursinvalid', 'local_meetinghouse_hub');
        }
        if (!empty($data['enddate']) && $data['enddate'] < $data['startdate']) {
            $errors['enddate'] = get_string('pd_endbeforestart', 'local_meetinghouse_hub');
        }
        return $errors;
    }
}

require_login();
require_once(__DIR__ . '/lib.php');
\local_meetinghouse_hub\staff_access::require_page('local/meetinghouse_hub:submitpd', 'pd_permission');

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/pd.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('mypd', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('mypd', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('standard');

$userid = $USER->id;
$now = time();
$systemcontext = context_system::instance();

$pdtypes = [
    'workshop' => get_string('pdtype_workshop', 'local_meetinghouse_hub'),
    'course' => get_string('pdtype_course', 'local_meetinghouse_hub'),
    'conference' => get_string('pdtype_conference', 'local_meetinghouse_hub'),
    'selfstudy' => get_string('pdtype_selfstudy', 'local_meetinghouse_hub'),
    'webinar' => get_string('pdtype_webinar', 'local_meetinghouse_hub'),
    'other' => get_string('pdtype_other', 'local_meetinghouse_hub'),
];
$statuslabels = [
    'pending' => get_string('pending', 'local_meetinghouse_hub'),
    'approved' => get_string('approved', 'local_meetinghouse_hub'),
    'rejected' => get_string('rejected', 'local_meetinghouse_hub'),
];

$form = new local_meetinghouse_hub_pd_form($PAGE->url, ['pdtypes' => $pdtypes]);

// Handle submission.
if ($data = $form->get_data()) {
    $record = new stdClass();
    $record->userid = $userid;
    $record->title = $data->title;
    $record->pdtype = isset($pdtypes[$data->pdtype]) ? $data->pdtype : 'other';
    $record->provider = $data->provider ?? '';
    $record->description = $data->description ?? '';
    $record->hours = (float) $data->hours;
    $record->startdate = local_meetinghouse_hub_pd_form::stored_date((int) $data->startdate);
    $record->enddate = !empty($data->enddate)
        ? local_meetinghouse_hub_pd_form::stored_date((int) $data->enddate) : null;
    $record->status = 'pending';
    $record->externalurl = $data->externalurl ?? '';
    $record->timecreated = $now;
    $record->timemodified = $now;

    $pdid = $DB->insert_record('local_meetinghouse_hub_pd', $record);

    // The certificate moves from the form's draft area into the certificate
    // area, and the row keeps the stored file's id for the download link.
    file_save_draft_area_files(
        (int) $data->certificate,
        $systemcontext->id,
        'local_meetinghouse_hub',
        'pd_certificate',
        $pdid,
        local_meetinghouse_hub_pd_form::file_options()
    );
    $stored = get_file_storage()->get_area_files(
        $systemcontext->id,
        'local_meetinghouse_hub',
        'pd_certificate',
        $pdid,
        'id',
        false
    );
    if ($stored) {
        $DB->set_field('local_meetinghouse_hub_pd', 'certfileid', reset($stored)->get_id(), ['id' => $pdid]);
    }

    redirect(
        $PAGE->url,
        get_string('pdsubmitted', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

if ($action === 'delete' && confirm_sesskey() && $id) {
    $pd = $DB->get_record('local_meetinghouse_hub_pd', ['id' => $id, 'userid' => $userid], '*', MUST_EXIST);
    // Only allow deleting pending entries.
    if ($pd->status === 'pending') {
        // Delete certificate files.
        $fs = get_file_storage();
        $fs->delete_area_files($systemcontext->id, 'local_meetinghouse_hub', 'pd_certificate', $id);
        $DB->delete_records('local_meetinghouse_hub_pd', ['id' => $id]);
        redirect(
            $PAGE->url,
            get_string('pd_deleted', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    } else {
        redirect(
            $PAGE->url,
            get_string('pd_cannotdelete', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
}

// Load teacher's PD records.
$pdrecords = $DB->get_records('local_meetinghouse_hub_pd', ['userid' => $userid], 'startdate DESC');

// Calculate totals.
$year = date('Y');
$yearstart = strtotime("$year-01-01");
$yearend = strtotime("$year-12-31");
$approvedhours = 0;
$pendinghours = 0;
foreach ($pdrecords as $pd) {
    if ($pd->startdate >= $yearstart && $pd->startdate <= $yearend) {
        if ($pd->status === 'approved') {
            $approvedhours += (float)$pd->hours;
        } else if ($pd->status === 'pending') {
            $pendinghours += (float)$pd->hours;
        }
    }
}

// One yearly target for every teacher, from the pdtargethours setting.
$targethours = (float) get_config('local_meetinghouse_hub', 'pdtargethours');

echo $OUTPUT->header();

// Progress summary.
echo '<div class="card mb-4">';
echo '<div class="card-body">';
echo html_writer::tag('h4', get_string('pd_progressheading', 'local_meetinghouse_hub', $year));
if ($targethours > 0) {
    $pct = min(100, round(($approvedhours / $targethours) * 100));
    echo '<div class="progress mb-2" style="height: 25px;">';
    $barclass = $pct >= 100 ? 'bg-success' : ($pct >= 50 ? 'bg-primary' : 'bg-warning');
    echo '<div class="progress-bar ' . $barclass . '" role="progressbar" style="width: ' . $pct . '%">';
    echo get_string(
        'pdhoursprogress',
        'local_meetinghouse_hub',
        (object) ['completed' => $approvedhours, 'target' => $targethours]
    );
    echo '</div></div>';
} else {
    echo html_writer::tag('p', get_string('pd_approvedhours', 'local_meetinghouse_hub', $approvedhours));
}
if ($pendinghours > 0) {
    echo html_writer::tag(
        'p',
        get_string('pd_pendinghours', 'local_meetinghouse_hub', $pendinghours),
        ['class' => 'text-muted mb-0']
    );
}
echo '</div></div>';

// Add PD form.
echo html_writer::tag('h3', get_string('pd_log', 'local_meetinghouse_hub'));
$form->display();

// PD records table.
echo html_writer::tag('h3', get_string('pd_mine', 'local_meetinghouse_hub'));
if (empty($pdrecords)) {
    echo $OUTPUT->notification(get_string('nopd', 'local_meetinghouse_hub'), 'info');
} else {
    $statusbadge = [
        'pending' => 'bg-warning text-dark',
        'approved' => 'bg-success',
        'rejected' => 'bg-danger',
    ];
    echo '<table class="table table-striped">';
    echo '<thead><tr>'
        . '<th>' . get_string('title', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('pdtype', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('provider', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('hours', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('date', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('status', 'local_meetinghouse_hub') . '</th>'
        . '<th>' . get_string('actions', 'local_meetinghouse_hub') . '</th>'
        . '</tr></thead>';
    echo '<tbody>';
    foreach ($pdrecords as $pd) {
        echo '<tr>';
        echo '<td>' . format_string($pd->title) . '</td>';
        echo '<td>' . s($pdtypes[$pd->pdtype] ?? $pd->pdtype) . '</td>';
        echo '<td>' . format_string($pd->provider ?? '') . '</td>';
        echo '<td>' . number_format((float)$pd->hours, 1) . '</td>';
        echo '<td>' . userdate($pd->startdate, '%Y-%m-%d') . '</td>';
        echo '<td><span class="badge ' . ($statusbadge[$pd->status] ?? 'bg-secondary') . '">';
        echo s($statuslabels[$pd->status] ?? $pd->status) . '</span></td>';
        echo '<td>';
        if ($pd->certfileid && ($certurl = local_meetinghouse_hub_certificate_url((int) $pd->certfileid))) {
            echo html_writer::link(
                $certurl,
                get_string('certificate', 'local_meetinghouse_hub'),
                ['class' => 'btn btn-sm btn-outline-secondary']
            ) . ' ';
        }
        // The address was typed into the form, so it is cleaned again on the way out.
        $externalurl = clean_param((string) $pd->externalurl, PARAM_URL);
        if ($externalurl !== '') {
            echo html_writer::link(
                $externalurl,
                get_string('link', 'local_meetinghouse_hub'),
                ['target' => '_blank', 'rel' => 'noopener', 'class' => 'btn btn-sm btn-outline-secondary']
            ) . ' ';
        }
        if ($pd->status === 'pending') {
            $delurl = new moodle_url($PAGE->url, [
                'action' => 'delete',
                'id' => $pd->id,
                'sesskey' => sesskey(),
            ]);
            echo $OUTPUT->action_link(
                $delurl,
                get_string('delete', 'local_meetinghouse_hub'),
                new confirm_action(get_string('pd_deleteconfirm', 'local_meetinghouse_hub')),
                ['class' => 'btn btn-sm btn-outline-danger']
            );
        }
        echo '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';
}

echo $OUTPUT->footer();
