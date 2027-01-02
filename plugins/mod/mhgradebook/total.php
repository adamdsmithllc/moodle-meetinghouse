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
 * The score of one student for a whole exam, typed over its parts or given back to them.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use mod_mhgradebook\gradebook;
use mod_mhgradebook\marks;
use mod_mhgradebook\output\cells;
use mod_mhgradebook\page;
use mod_mhgradebook\totals;

$examid = required_param('exam', PARAM_INT);
$userid = required_param('user', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid(required_param('id', PARAM_INT), 'mhgradebook');
require_login($course, true, $cm);
$gradebook = page::open($cm, 'total', ['exam' => $examid, 'user' => $userid], 'totalpage');
$exam = gradebook::require_exam($gradebook, $examid);
$grid = gradebook::grid($gradebook, $examid);
$shown = reset($grid->schemes)->exams[$examid] ?? null;
$cell = $grid->cells[$userid][$examid] ?? null;
if (!$shown || !$cell || !($grid->can->type || $grid->can->unlock || $grid->can->flag)) {
    throw new moodle_exception('err_noaccess', 'mhgradebook');
}
$back = page::url($gradebook, 'exam', ['exam' => $examid]);

if (page::posted()) {
    $reason = optional_param('reason', '', PARAM_TEXT);
    $message = 'givenback';
    try {
        if (optional_param('do', '', PARAM_ALPHA) === 'return') {
            marks::drop_total($gradebook, $examid, $userid, $reason);
        } else {
            $new = [$userid => required_param('score', PARAM_RAW_TRIMMED)];
            $drawn = [$userid => required_param('drawn', PARAM_RAW_TRIMMED)];
            $result = marks::save_totals($gradebook, $examid, $new, $drawn, $reason);
            if ($result->errors) {
                page::leave($PAGE->url, $result->errors[0]->message, false);
            }
            $message = $result->saved ? 'totalsaved' : 'savednothing';
        }
    } catch (moodle_exception $e) {
        page::leave($PAGE->url, $e->getMessage(), false);
    }
    page::leave($back, get_string($message, 'mhgradebook'));
}

// What the parts come to by themselves, beside the score that may stand over them.
$own = array_filter(array_map(static fn($part) => $part->row, $cell->parts));
$missed = array_keys(array_filter($cell->parts, static fn($part) => $part->missed));
$sofar = totals::result($shown->parts, $own, $missed, (float) $exam->maxscore);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_mhgradebook/total_page', [
    'nav' => page::nav($gradebook, 'total', $examid),
    'backurl' => $back->out(false),
    'student' => $grid->students[$userid]->fullname,
    'exam' => $exam->name,
    'hasscore' => $cell->score !== null,
    'score' => cells::number($cell->score),
    'isflagged' => $cell->flagged,
    'max' => cells::number($exam->maxscore),
    'source' => $cell->row ? cells::source($cell, (bool) $shown->parts) : '',
    'hasparts' => (bool) $shown->parts,
    'hassofar' => $sofar->sofar !== null,
    'partspct' => cells::number($sofar->sofar),
    'partsdone' => $sofar->pct !== null,
    'released' => $exam->state === 'released',
    'url' => $PAGE->url->out(false),
    'sesskey' => sesskey(),
    'drawn' => marks::fmt($cell->score),
    'cantype' => $cell->editable,
    'canreturn' => $cell->canreturn,
    'reason' => $cell->row && $grid->can->unlock,
    'flagurl' => $cell->row && $grid->can->flag ? page::exam_flag_url($examid, $userid) : '',
]);
echo $OUTPUT->footer();
