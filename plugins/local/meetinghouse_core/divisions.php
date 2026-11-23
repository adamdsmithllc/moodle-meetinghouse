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
 * Division management admin page.
 *
 * Lists the division tree and provides add/edit/delete/move actions.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
admin_externalpage_setup('meetinghouse_divisions');

$context = context_system::instance();
require_capability('local/meetinghouse_core:managedivisions', $context);

use local_meetinghouse_core\institution;
use local_meetinghouse_core\division\manager as division_manager;
use local_meetinghouse_core\division\type_manager;
use local_meetinghouse_core\form\division_form;

$action = optional_param('action', 'list', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$institutionrecord = institution::get();
if (!$institutionrecord) {
    \core\notification::warning(get_string('institutionnotfound', 'local_meetinghouse_core'));
    redirect(new moodle_url('/local/meetinghouse_core/wizard/index.php'));
}

$baseurl = new moodle_url('/local/meetinghouse_core/divisions.php');
$PAGE->set_url($baseurl);
$PAGE->set_title(get_string('managedivisions', 'local_meetinghouse_core'));
$PAGE->set_heading(get_string('managedivisions', 'local_meetinghouse_core'));

// Handle actions.
switch ($action) {
    case 'add':
    case 'edit':
        $division = null;
        if ($action === 'edit' && $id) {
            $division = division_manager::get($id);
            if (!$division || (int) $division->institution_id !== (int) $institutionrecord->id) {
                throw new moodle_exception('invaliddivision', 'local_meetinghouse_core');
            }
        }

        $formurl = new moodle_url($baseurl, ['action' => $action, 'id' => $id]);
        $form = new division_form($formurl, [
            'institution_id' => $institutionrecord->id,
            'id' => $division ? (int) $division->id : null,
        ]);

        if ($division) {
            $form->set_data([
                'id' => $division->id,
                'institution_id' => $division->institution_id,
                'type_id' => $division->type_id,
                'name' => $division->name,
                'shortname' => $division->shortname,
                'parent_id' => $division->parent_id ?? 0,
                'idnumber' => $division->idnumber,
                'description' => $division->description,
            ]);
        }

        if ($form->is_cancelled()) {
            redirect($baseurl);
        } else if ($data = $form->get_data()) {
            $payload = [
                'institution_id' => $institutionrecord->id,
                'type_id' => (int) $data->type_id,
                'name' => $data->name,
                'shortname' => $data->shortname,
                'idnumber' => $data->idnumber,
                'description' => $data->description,
            ];
            $newparent = !empty($data->parent_id) ? (int) $data->parent_id : null;

            if (!empty($data->id)) {
                division_manager::update((int) $data->id, $payload);
                // Move if parent changed.
                $current = division_manager::get((int) $data->id);
                if ((int) ($current->parent_id ?? 0) !== (int) ($newparent ?? 0)) {
                    division_manager::move((int) $data->id, $newparent);
                }
                \core\notification::success(get_string('changessaved'));
            } else {
                $payload['parent_id'] = $newparent;
                division_manager::create($payload);
                \core\notification::success(get_string(
                    'divisioncreated',
                    'local_meetinghouse_core'
                ));
            }
            redirect($baseurl);
        }

        echo $OUTPUT->header();
        echo $OUTPUT->heading($action === 'edit'
            ? get_string('editdivision', 'local_meetinghouse_core')
            : get_string('adddivision', 'local_meetinghouse_core'));
        $form->display();
        echo $OUTPUT->footer();
        exit;

    case 'delete':
        require_sesskey();
        $division = division_manager::get($id);
        if ($division && (int) $division->institution_id === (int) $institutionrecord->id) {
            try {
                division_manager::delete($id);
                \core\notification::success(get_string(
                    'divisiondeleted',
                    'local_meetinghouse_core'
                ));
            } catch (\moodle_exception $e) {
                \core\notification::error($e->getMessage());
            }
        }
        redirect($baseurl);
        break;
}

// With no action, the page shows the list.
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('managedivisions', 'local_meetinghouse_core'));

$addurl = new moodle_url($baseurl, ['action' => 'add']);
echo $OUTPUT->single_button(
    $addurl,
    get_string('adddivision', 'local_meetinghouse_core'),
    'get'
);

// Check if vocabulary exists first - can't add divisions without types.
$types = type_manager::get_all((int) $institutionrecord->id);
if (empty($types)) {
    echo $OUTPUT->notification(
        get_string('novocabulary', 'local_meetinghouse_core'),
        \core\output\notification::NOTIFY_WARNING
    );
    echo $OUTPUT->footer();
    exit;
}

// List all divisions ordered by path for tree display.
$divisions = $DB->get_records(
    'local_meetinghouse_core_divisions',
    ['institution_id' => $institutionrecord->id],
    'path ASC, sortorder ASC, name ASC'
);

if (empty($divisions)) {
    echo html_writer::tag(
        'p',
        get_string('nodivisionsyet', 'local_meetinghouse_core'),
        ['class' => 'alert alert-info']
    );
} else {
    $typemap = [];
    foreach ($types as $t) {
        $typemap[(int) $t->id] = format_string($t->label, true, ['context' => $context]);
    }

    $table = new html_table();
    $table->head = [
        get_string('divisionname', 'local_meetinghouse_core'),
        get_string('divisiontype', 'local_meetinghouse_core'),
        get_string('divisionshortname', 'local_meetinghouse_core'),
        get_string('actions'),
    ];
    $table->attributes = ['class' => 'generaltable meetinghouse-divisions-table'];

    foreach ($divisions as $d) {
        $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', (int) $d->depth);
        $name = $indent . format_string($d->name, true, ['context' => $context]);

        $editurl = new moodle_url($baseurl, ['action' => 'edit', 'id' => $d->id]);
        $deleteurl = new moodle_url($baseurl, [
            'action' => 'delete', 'id' => $d->id, 'sesskey' => sesskey(),
        ]);

        $actions = html_writer::link($editurl, get_string('edit'));
        $actions .= ' | ';
        $actions .= $OUTPUT->action_link(
            $deleteurl,
            get_string('delete'),
            new confirm_action(get_string('confirmdeletedivision', 'local_meetinghouse_core'))
        );

        $table->data[] = [
            $name,
            $typemap[(int) $d->type_id] ?? '',
            s($d->shortname),
            $actions,
        ];
    }

    echo html_writer::table($table);
}

echo $OUTPUT->footer();
