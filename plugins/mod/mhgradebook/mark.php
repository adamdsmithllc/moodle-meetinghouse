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
 * One mark on one part of an exam: flag it for academic integrity, lift the flag, unlock it.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\access;
use mod_mhgradebook\gradebook;
use mod_mhgradebook\marks;
use mod_mhgradebook\output\cells;
use mod_mhgradebook\page;

$partid = required_param('part', PARAM_INT);
$userid = required_param('user', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'mark', ['part' => $partid, 'user' => $userid], 'markpage');
[$exam, $part, $row] = marks::standing($gradebook, $partid, $userid);
if (!access::can_flag($gradebook) && !access::can_unlock($gradebook)) {
    throw new moodle_exception('err_noaccess', 'mhgradebook');
}
$back = page::url($gradebook, 'exam', ['exam' => $exam->id]);

if (page::posted()) {
    $do = required_param('do', PARAM_ALPHA);
    $note = optional_param('note', '', PARAM_TEXT);
    try {
        if ($do === 'unlock') {
            marks::unlock($gradebook, $partid, $userid, $note);
        } else {
            marks::flag($gradebook, $partid, $userid, $do === 'flag', $note);
        }
    } catch (moodle_exception $e) {
        page::leave($PAGE->url, $e->getMessage(), false);
    }
    page::leave($back, get_string(['flag' => 'flagged', 'unlock' => 'unlocked'][$do] ?? 'lifted', 'mhgradebook'));
}

$cell = gradebook::grid($gradebook, (int) $exam->id)->cells[$userid][$exam->id];
$why = marks::flag_refusal($cell->row);
$flagger = $row->flagged && $row->flaggedby ? core_user::get_user($row->flaggedby) : null;
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_mhgradebook/mark_page', [
    'nav' => page::nav($gradebook, 'mark', (int) $exam->id),
    'backurl' => $back->out(false),
    'student' => gradebook::roster($gradebook)[$userid]->fullname,
    'exam' => $exam->name,
    'part' => $part->name,
    'mark' => cells::part($cell->parts[$partid]),
    'max' => cells::number($part->maxscore),
    'released' => $exam->state === 'released',
    'url' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'isflagged' => (bool) $row->flagged,
    'note' => (string) $row->flagnote,
    'by' => $flagger ? fullname($flagger) : '',
    'when' => $row->flagged ? userdate((int) $row->timeflagged, get_string('strftimedatetimeshort', 'langconfig')) : '',
    'canflag' => access::can_flag($gradebook) && !$row->flagged && $why === '',
    'canlift' => access::can_flag($gradebook) && $row->flagged && $why !== 'err_flagged',
    'why' => access::can_flag($gradebook) && $why !== '' ? get_string($why, 'mhgradebook') : '',
    'examflagurl' => access::can_flag($gradebook) && $why !== '' ? page::exam_flag_url((int) $exam->id, $userid) : '',
    'canunlock' => access::can_unlock($gradebook) && $row->locked && !$row->flagged && $exam->state !== 'released'
        && !$cell->flagged,
]);
echo $OUTPUT->footer();
