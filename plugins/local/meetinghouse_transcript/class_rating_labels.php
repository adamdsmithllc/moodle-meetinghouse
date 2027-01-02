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
 * The labels a school's teachers rate their students with: words, order, colors.
 *
 * URL: /local/meetinghouse_transcript/class_rating_labels.php[?school=N]
 *
 * A school without a scale of its own uses the common one, which only a site
 * administrator changes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\tenant_manager;

require_login(null, false);
$context = context_system::instance();
require_capability(class_ratings::MANAGE, $context);

$component = 'local_meetinghouse_transcript';
$baseurl = new moodle_url('/local/meetinghouse_transcript/class_rating_labels.php');
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('crate_labels', $component));
$PAGE->set_heading(get_string('crate_labels', $component));

$schools = school_scope::is_scoped() ? [] : [0 => get_string('crate_commonscale', $component)];
foreach (tenant_manager::get_active_tenants() as $tenant) {
    if (!school_scope::is_scoped() || in_array((int) $tenant->id, school_scope::context()->get_tenant_ids(), true)) {
        $schools[(int) $tenant->id] = format_string($tenant->name);
    }
}
if (!$schools) {
    $PAGE->set_url($baseurl);
    echo $OUTPUT->header();
    echo $OUTPUT->notification(school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    die();
}
$school = optional_param('school', (int) array_key_first($schools), PARAM_INT);
if (!isset($schools[$school])) {
    throw new moodle_exception('crate_err_noschool', $component, $baseurl);
}
$url = new moodle_url($baseurl, ['school' => $school]);
$PAGE->set_url($url);

$rows = array_values(class_ratings::scale($school));
$common = $school && $rows && !(int) $rows[0]->tenantid;
// Two people with the page open: the second to save must not take off what the first has added.
$stamp = sha1(json_encode($rows));
$error = '';
if (data_submitted()) {
    require_sesskey();
    $ids = optional_param_array('id', [], PARAM_INT);
    $labels = optional_param_array('label', [], PARAM_TEXT);
    $colors = optional_param_array('color', [], PARAM_ALPHANUMEXT);
    $orders = optional_param_array('order', [], PARAM_INT);
    $remove = optional_param_array('remove', [], PARAM_BOOL);
    $rows = [];
    foreach ($labels as $i => $label) {
        $label = core_text::substr(trim($label), 0, 200);
        $id = (int) ($ids[$i] ?? 0);
        if (!empty($remove[$i]) || ($label === '' && !$id)) {
            continue;
        }
        // The color field always holds one, and white is the paper.
        $color = strtoupper(ltrim((string) ($colors[$i] ?? ''), '#'));
        $rows[] = (object) ['id' => $id, 'label' => $label, 'at' => (int) $i + 1, 'order' => (int) ($orders[$i] ?? 0),
            'color' => preg_match('/^[0-9A-F]{6}$/', $color) && $color !== 'FFFFFF' ? $color : null];
    }
    // A row whose number was changed takes the place it names: before the row
    // that stands there when it moves up, after it when it moves down.
    usort($rows, static fn($a, $b) => [$a->order, $a->order <=> $a->at, $a->at] <=> [$b->order, $b->order <=> $b->at, $b->at]);
    $words = array_map(static fn($row) => core_text::strtolower($row->label), $rows);
    if (optional_param('stamp', $stamp, PARAM_ALPHANUM) !== $stamp) {
        $error = 'crate_err_meanwhile';
    } else if (!$rows) {
        $error = 'crate_err_nolabel';
    } else if (in_array('', $words, true)) {
        $error = 'crate_err_empty';
    } else if (count(array_unique($words)) < count($words)) {
        $error = 'crate_err_same';
    } else {
        class_ratings::save_scale($school, $rows);
        redirect($url, get_string('crate_labelssaved', $component), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

// The common scale's counts cover every school, so a school using it is not shown them.
$uses = $common ? null : class_ratings::uses(array_filter(array_column($rows, 'id')));
$blank = (object) ['id' => 0, 'label' => '', 'color' => null];
$lines = [];
foreach (array_merge($rows, [$blank, $blank, $blank]) as $i => $row) {
    $lines[] = [
        'i' => $i,
        'number' => $i + 1,
        'id' => (int) $row->id,
        'label' => $row->label,
        'for' => $row->label !== '' ? $row->label : get_string('crate_newlabel', $component, $i + 1),
        'color' => strtolower($row->color ?? 'FFFFFF'),
        'known' => (bool) $row->id,
        'uses' => $uses === null ? '' : $uses[$row->id] ?? 0,
    ];
}
$kept = class_ratings::kept($school);

echo $OUTPUT->header();
if ($error !== '') {
    echo $OUTPUT->notification(get_string($error, $component), \core\output\notification::NOTIFY_ERROR);
}
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/class_rating_labels', [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'stamp' => $stamp,
    'school' => $school,
    'pickschool' => count($schools) > 1,
    'schools' => array_map(
        static fn($id, $name) => ['value' => $id, 'label' => $name, 'selected' => $id === $school],
        array_keys($schools),
        $schools
    ),
    'common' => $common,
    'rows' => $lines,
    'haskept' => (bool) $kept,
    'kept' => array_values(array_map(static fn($label) => ['label' => $label->label, 'color' => (string) $label->color,
        'ink' => class_ratings::ink($label->color)], $kept)),
    'requestsurl' => (new moodle_url('/local/meetinghouse_transcript/class_rating_requests.php'))->out(false),
]);
echo $OUTPUT->footer();
