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
 * Web service function that serves the current or next item of a sitting.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhcat\external;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');
require_once($CFG->libdir . '/questionlib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Serve the item on screen, or a new one, or report that the sitting is over.
 *
 * Asking again returns the same item in the same option order, so a refresh
 * never rerolls a hard item. Nothing about the score goes to the browser.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class get_next_item extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module ID'),
            'attemptid' => new external_value(PARAM_INT, 'Attempt ID'),
        ]);
    }

    /**
     * Serve the next item.
     *
     * @param int $cmid
     * @param int $attemptid
     * @return array
     */
    public static function execute(int $cmid, int $attemptid): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid, 'attemptid' => $attemptid,
        ]);

        $cm = get_coursemodule_from_id('mhcat', $params['cmid'], 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        $mhcat = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);
        $attempt = $DB->get_record('mhcat_attempts', [
            'id' => $params['attemptid'],
            'userid' => $USER->id,
            'catquizid' => $mhcat->id,
        ], '*', MUST_EXIST);

        $engine = new \mod_mhcat\cat_engine($mhcat);
        $engine->check_access($context, false);
        $served = $engine->serve_next($attempt);

        if ($served['finished']) {
            return ['finished' => true, 'questionhtml' => '', 'itemid' => 0, 'itemnum' => 0,
                'total' => (int) $served['total'], 'timeleft' => 0];
        }

        $question = \question_bank::load_question((int) $served['item']->questionid);
        return [
            'finished'     => false,
            'questionhtml' => self::render_question($question, $served['options'], $context),
            'itemid'       => (int) $served['item']->id,
            'itemnum'      => (int) $served['itemnum'],
            'total'        => (int) $served['total'],
            'timeleft'     => (int) $served['timeleft'],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'finished'     => new external_value(PARAM_BOOL, 'Whether the sitting is over'),
            'questionhtml' => new external_value(PARAM_RAW, 'Rendered question HTML'),
            'itemid'       => new external_value(PARAM_INT, 'Item ID'),
            'itemnum'      => new external_value(PARAM_INT, 'Question number in the sitting'),
            'total'        => new external_value(PARAM_INT, 'Questions in a full sitting'),
            'timeleft'     => new external_value(PARAM_INT, 'Seconds left by the server clock, 0 when untimed'),
        ]);
    }

    /**
     * Render the question with its options in the stored order.
     *
     * @param \question_definition $question
     * @param int[] $order answer ids in display order
     * @param \context_module $context
     * @return string
     */
    private static function render_question(
        \question_definition $question,
        array $order,
        \context_module $context
    ): string {
        $html = '<div class="mhcat-question">';
        $html .= '<div class="mhcat-question-text">' . format_text(
            $question->questiontext,
            $question->questiontextformat,
            ['context' => $context]
        ) . '</div>';
        $html .= '<div class="mhcat-options">';
        $answers = $question->answers ?? [];
        foreach ($order as $i => $ansid) {
            if (!isset($answers[$ansid])) {
                continue;
            }
            $answer = $answers[$ansid];
            $html .= '<label class="mhcat-option" for="opt' . $i . '">';
            $html .= '<input type="radio" name="answer" value="' . (int) $ansid . '" id="opt' . $i . '">';
            $html .= '<span class="mhcat-option-marker"></span>';
            $html .= '<span class="mhcat-option-text">' .
                format_text($answer->answer, $answer->answerformat, ['context' => $context, 'para' => false]) . '</span>';
            $html .= '</label>';
        }
        $html .= '</div></div>';
        return $html;
    }
}
