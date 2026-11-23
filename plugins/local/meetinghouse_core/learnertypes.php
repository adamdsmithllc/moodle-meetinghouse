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
 * Learner type management admin page.
 *
 * For v0.1: view-only list of system and custom learner types with their
 * profile field templates. Editing custom types and managing per-institution
 * overrides is a follow-up feature.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
admin_externalpage_setup('meetinghouse_learnertypes');

$context = context_system::instance();
require_capability('local/meetinghouse_core:managelearnertypes', $context);

use local_meetinghouse_core\institution;
use local_meetinghouse_core\learner\manager as learner_manager;

$institutionrecord = institution::get();

$baseurl = new moodle_url('/local/meetinghouse_core/learnertypes.php');
$PAGE->set_url($baseurl);
$PAGE->set_title(get_string('managelearnertypes', 'local_meetinghouse_core'));
$PAGE->set_heading(get_string('managelearnertypes', 'local_meetinghouse_core'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('managelearnertypes', 'local_meetinghouse_core'));

// Intro text.
echo html_writer::tag(
    'p',
    get_string('learnertypes_intro', 'local_meetinghouse_core')
);

// List all learner types visible to this institution.
$institutionid = $institutionrecord ? (int) $institutionrecord->id : null;
$learnertypes = learner_manager::get_all($institutionid);

if (empty($learnertypes)) {
    echo html_writer::tag(
        'p',
        get_string('nolearnertypesyet', 'local_meetinghouse_core'),
        ['class' => 'alert alert-info']
    );
    echo $OUTPUT->footer();
    exit;
}

$table = new html_table();
$table->head = [
    get_string('learnertype_label', 'local_meetinghouse_core'),
    get_string('learnertype_key', 'local_meetinghouse_core'),
    get_string('learnertype_fields', 'local_meetinghouse_core'),
    get_string('learnertype_subclassification', 'local_meetinghouse_core'),
    get_string('learnertype_scope', 'local_meetinghouse_core'),
];
$table->attributes = ['class' => 'generaltable'];

foreach ($learnertypes as $lt) {
    // Profile fields summary.
    $fields = learner_manager::get_profile_fields($lt);
    $fieldcount = count($fields);
    $fieldsummary = $fieldcount > 0
        ? implode(', ', array_map(fn($f) => s($f['shortname']), $fields))
        : get_string('none');

    // Sub-classification summary.
    $rules = learner_manager::get_sub_classification_rules($lt);
    if ($rules === null) {
        $subsummary = get_string('none');
    } else {
        $derived = $rules['derived_field'] ?? '';
        $source = $rules['source_field'] ?? '';
        $subsummary = s($source) . ' &rarr; ' . s($derived);
    }

    // Scope.
    $scope = (int) $lt->is_system === 1
        ? get_string('learnertype_system', 'local_meetinghouse_core')
        : get_string('learnertype_custom', 'local_meetinghouse_core');

    $table->data[] = [
        format_string($lt->label),
        html_writer::tag('code', s($lt->typekey)),
        html_writer::tag('span', $fieldsummary, [
            'title' => get_string('learnertype_fieldcount', 'local_meetinghouse_core', $fieldcount),
            'class' => 'text-muted',
        ]),
        $subsummary,
        $scope,
    ];
}

echo html_writer::table($table);

echo html_writer::tag(
    'p',
    html_writer::tag(
        'em',
        get_string('learnertypes_editnote', 'local_meetinghouse_core')
    ),
    ['class' => 'text-muted']
);

echo $OUTPUT->footer();
