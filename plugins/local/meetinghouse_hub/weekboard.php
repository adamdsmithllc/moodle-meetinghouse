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
 * Week Board: which teacher has each class on each teaching day, set from one screen.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_hub\absence;
use local_meetinghouse_hub\school_scope;
use local_meetinghouse_hub\week_board;

require_once(__DIR__ . '/../../config.php');

require_login();
$context = context_system::instance();
// The schedule's own capability, checked as Manage schedule checks it: the
// teacher-page rule in staff_access lets any rostered teacher through.
require_capability('local/meetinghouse_hub:manageschedule', $context);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/weekboard.php'));
$PAGE->set_context($context);
$PAGE->set_title(get_string('weekboard', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('weekboard', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

$scope = school_scope::for_user();
$board = new week_board($scope);
$today = schedule_day::today();

// Changes start today or later: ending a row never reaches back into days taught.
$fromstr = optional_param('from', '', PARAM_TEXT);
$from = $today;
$fromnotice = '';
if ($fromstr !== '') {
    $read = absence::read_date($fromstr);
    if ($read === null) {
        $fromnotice = get_string('wb_badfrom', 'local_meetinghouse_hub');
    } else if ($read < $today) {
        $fromnotice = get_string('wb_pastfrom', 'local_meetinghouse_hub');
    } else {
        $from = $read;
    }
}
$boardurl = new moodle_url('/local/meetinghouse_hub/weekboard.php', ['from' => absence::ymd($from)]);

if (optional_param('action', '', PARAM_ALPHA) === 'save') {
    require_sesskey();
    if ($fromnotice !== '') {
        redirect($boardurl, $fromnotice, null, \core\output\notification::NOTIFY_ERROR);
    }
    $choices = optional_param_array('t', [], PARAM_INT);
    $was = optional_param_array('was', [], PARAM_INT);
    // Every changed cell's class and teacher id comes from the browser; one outside the
    // viewer's schools refuses the whole save, as Manage schedule refuses it.
    if ($scope->sees_nothing() || !$board->ids_in_scope($choices, $was)) {
        redirect($boardurl, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $adds = false;
    foreach ($choices as $key => $uid) {
        if ((int) $uid && (int) $uid !== (int) ($was[$key] ?? 0)) {
            $adds = true;
        }
    }
    if ($adds && !\local_meetinghouse_hub\teaching_role::resolve()) {
        redirect(
            $boardurl,
            get_string('teachingrolemissing', 'local_meetinghouse_hub', \local_meetinghouse_hub\teaching_role::DEFAULT_SHORTNAME),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    $result = $board->save($choices, $was, $from);

    // One notice per teacher per class, after the save has committed.
    $classes = $board->classes();
    foreach ($result['assigned'] as $uid => $classids) {
        foreach (array_keys($classids) as $cid) {
            \local_meetinghouse_hub\notify::assigned((int) $uid, $classes[$cid], $from);
        }
    }

    $msg = $result['cells'] === 0 && !$result['warnings']
        ? get_string('wb_savednone', 'local_meetinghouse_hub')
        : get_string('wb_saved', 'local_meetinghouse_hub', (object) [
            'from' => schedule_day::format($from, get_string('strftimedaydate', 'langconfig')),
            'cells' => $result['cells'],
            'added' => $result['added'],
            'ended' => $result['ended'],
            'deleted' => $result['deleted'],
        ]);
    $msg .= \local_meetinghouse_hub\closeout::notice($result['withdrawn']);
    if ($result['warnings']) {
        $msg .= ' ' . get_string('wb_warnings', 'local_meetinghouse_hub', implode(' ', $result['warnings']));
    }
    redirect(
        $boardurl,
        $msg,
        null,
        $result['warnings'] ? \core\output\notification::NOTIFY_WARNING : \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();

if ($scope->sees_nothing()) {
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}
if ($fromnotice !== '') {
    echo $OUTPUT->notification($fromnotice, 'warning');
}

$page = new \local_meetinghouse_hub\output\week_board_page($board, $from, $today);
echo $OUTPUT->render_from_template('local_meetinghouse_hub/week_board', $page->export_for_template($OUTPUT));
$PAGE->requires->js_call_amd('local_meetinghouse_hub/week_board', 'init');

echo $OUTPUT->footer();
