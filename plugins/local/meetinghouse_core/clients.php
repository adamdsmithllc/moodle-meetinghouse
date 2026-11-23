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
 * Client management admin page.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
admin_externalpage_setup('meetinghouse_clients');

$context = context_system::instance();
require_capability('local/meetinghouse_core:manageclients', $context);

use local_meetinghouse_core\institution;
use local_meetinghouse_core\client\manager as client_manager;
use local_meetinghouse_core\learner\manager as learner_manager;
use local_meetinghouse_core\form\client_form;

$action = optional_param('action', 'list', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);
$filterstatus = optional_param('filter_status', 'active', PARAM_ALPHA);

$institutionrecord = institution::get();
if (!$institutionrecord) {
    \core\notification::warning(get_string('institutionnotfound', 'local_meetinghouse_core'));
    redirect(new moodle_url('/local/meetinghouse_core/wizard/index.php'));
}

$baseurl = new moodle_url('/local/meetinghouse_core/clients.php');
$PAGE->set_url($baseurl);
$PAGE->set_title(get_string('manageclients', 'local_meetinghouse_core'));
$PAGE->set_heading(get_string('manageclients', 'local_meetinghouse_core'));

switch ($action) {
    case 'add':
    case 'edit':
        $client = null;
        if ($action === 'edit' && $id) {
            $client = client_manager::get($id);
            if (!$client) {
                throw new moodle_exception('invalidclient', 'local_meetinghouse_core');
            }
        }

        $formurl = new moodle_url($baseurl, ['action' => $action, 'id' => $id]);
        $form = new client_form($formurl, [
            'institution_id' => $institutionrecord->id,
        ]);

        if ($client) {
            $form->set_data([
                'id' => $client->id,
                'division_id' => $client->division_id,
                'learner_type_id' => $client->learner_type_id,
                'name' => $client->name,
                'shortname' => $client->shortname,
                'idnumber' => $client->idnumber,
                'description' => $client->description,
                'status' => $client->status,
                'contract_start' => $client->contract_start,
                'contract_end' => $client->contract_end,
                'default_native_language' => $client->default_native_language,
            ]);
        }

        if ($form->is_cancelled()) {
            redirect($baseurl);
        } else if ($data = $form->get_data()) {
            $payload = [
                'division_id' => (int) $data->division_id,
                'learner_type_id' => (int) $data->learner_type_id,
                'name' => $data->name,
                'shortname' => $data->shortname,
                'idnumber' => $data->idnumber,
                'description' => $data->description,
                'status' => $data->status,
                'contract_start' => !empty($data->contract_start) ? $data->contract_start : null,
                'contract_end' => !empty($data->contract_end) ? $data->contract_end : null,
                'default_native_language' => !empty($data->default_native_language)
                    ? $data->default_native_language : null,
            ];

            if (!empty($data->id)) {
                client_manager::update((int) $data->id, $payload);
                \core\notification::success(get_string('changessaved'));
            } else {
                client_manager::create($payload);
                \core\notification::success(get_string(
                    'clientcreated',
                    'local_meetinghouse_core'
                ));
            }
            redirect($baseurl);
        }

        echo $OUTPUT->header();
        echo $OUTPUT->heading($action === 'edit'
            ? get_string('editclient', 'local_meetinghouse_core')
            : get_string('addclient', 'local_meetinghouse_core'));
        $form->display();
        echo $OUTPUT->footer();
        exit;

    case 'delete':
        require_sesskey();
        try {
            client_manager::delete($id, false); // Archive, not hard delete.
            \core\notification::success(get_string(
                'clientarchived',
                'local_meetinghouse_core'
            ));
        } catch (\moodle_exception $e) {
            \core\notification::error($e->getMessage());
        }
        redirect($baseurl);
        break;
}

// List view.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('manageclients', 'local_meetinghouse_core'));

$addurl = new moodle_url($baseurl, ['action' => 'add']);
echo $OUTPUT->single_button(
    $addurl,
    get_string('addclient', 'local_meetinghouse_core'),
    'get'
);

// Filter controls.
echo html_writer::start_tag('form', [
    'method' => 'get', 'action' => $baseurl->out(false), 'class' => 'meetinghouse-filter',
]);
$statusoptions = [
    'active' => get_string('clientstatus_active', 'local_meetinghouse_core'),
    'inactive' => get_string('clientstatus_inactive', 'local_meetinghouse_core'),
    'archived' => get_string('clientstatus_archived', 'local_meetinghouse_core'),
    'all' => get_string('all'),
];
echo html_writer::label(
    get_string('filter') . ': ',
    'filter_status',
    false,
    ['class' => 'me-2']
);
echo html_writer::select(
    $statusoptions,
    'filter_status',
    $filterstatus,
    null,
    ['id' => 'filter_status']
);
echo ' ';
echo html_writer::empty_tag('input', [
    'type' => 'submit', 'value' => get_string('apply'), 'class' => 'btn btn-secondary',
]);
echo html_writer::end_tag('form');

// Fetch clients.
global $DB;
$conditions = [];
$sql = "SELECT c.*, d.name AS division_name, d.path AS division_path,
               lt.label AS learner_type_label
          FROM {local_meetinghouse_core_clients} c
          JOIN {local_meetinghouse_core_divisions} d ON d.id = c.division_id
          JOIN {local_meetinghouse_core_learner_types} lt ON lt.id = c.learner_type_id
         WHERE d.institution_id = ?";
$params = [$institutionrecord->id];

if ($filterstatus !== 'all') {
    $sql .= " AND c.status = ?";
    $params[] = $filterstatus;
}
$sql .= " ORDER BY c.name ASC";

$clients = $DB->get_records_sql($sql, $params);

if (empty($clients)) {
    echo html_writer::tag(
        'p',
        get_string('noclientsyet', 'local_meetinghouse_core'),
        ['class' => 'alert alert-info']
    );
} else {
    $table = new html_table();
    $table->head = [
        get_string('clientname', 'local_meetinghouse_core'),
        get_string('clientshortname', 'local_meetinghouse_core'),
        get_string('clientdivision', 'local_meetinghouse_core'),
        get_string('clientlearnertype', 'local_meetinghouse_core'),
        get_string('clientstatus', 'local_meetinghouse_core'),
        get_string('actions'),
    ];
    $table->attributes = ['class' => 'generaltable'];

    foreach ($clients as $c) {
        $editurl = new moodle_url($baseurl, ['action' => 'edit', 'id' => $c->id]);
        $deleteurl = new moodle_url($baseurl, [
            'action' => 'delete', 'id' => $c->id, 'sesskey' => sesskey(),
        ]);

        $actions = html_writer::link($editurl, get_string('edit'));
        if ($c->status !== 'archived') {
            $actions .= ' | ';
            $actions .= $OUTPUT->action_link(
                $deleteurl,
                get_string('archive', 'local_meetinghouse_core'),
                new confirm_action(get_string('confirmarchiveclient', 'local_meetinghouse_core'))
            );
        }

        $table->data[] = [
            format_string($c->name),
            s($c->shortname),
            format_string($c->division_name),
            format_string($c->learner_type_label),
            get_string('clientstatus_' . $c->status, 'local_meetinghouse_core'),
            $actions,
        ];
    }

    echo html_writer::table($table);
}

echo $OUTPUT->footer();
