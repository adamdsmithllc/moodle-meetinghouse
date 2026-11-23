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
 * Web service function that records the answer to the served item.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhcat\external;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Record the answer to the served item.
 *
 * Only the served item and an answer id from its stored options are
 * accepted; the display position is computed by the server from the stored
 * order, and the value the page sends is ignored. The reply carries no score.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class submit_response extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid'           => new external_value(PARAM_INT, 'Course module ID'),
            'attemptid'      => new external_value(PARAM_INT, 'Attempt ID'),
            'itemid'         => new external_value(PARAM_INT, 'Item ID'),
            'answerid'       => new external_value(PARAM_INT, 'Selected answer ID (question_answers.id)'),
            'responsetime'   => new external_value(PARAM_INT, 'Page milliseconds, for reference', VALUE_DEFAULT, 0),
            'answerposition' => new external_value(PARAM_INT, 'Ignored: the server computes it', VALUE_DEFAULT, -1),
        ]);
    }

    /**
     * Record the answer.
     *
     * @param int $cmid
     * @param int $attemptid
     * @param int $itemid
     * @param int $answerid
     * @param int $responsetime
     * @param int $answerposition
     * @return array
     */
    public static function execute(
        int $cmid,
        int $attemptid,
        int $itemid,
        int $answerid,
        int $responsetime = 0,
        int $answerposition = -1
    ): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid, 'attemptid' => $attemptid, 'itemid' => $itemid, 'answerid' => $answerid,
            'responsetime' => $responsetime, 'answerposition' => $answerposition,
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
        $result = $engine->submit($attempt, $params['itemid'], $params['answerid'], $params['responsetime']);

        return ['finished' => (bool) $result['finished'], 'answered' => (int) $result['answered']];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'finished' => new external_value(PARAM_BOOL, 'Whether the sitting is over'),
            'answered' => new external_value(PARAM_INT, 'Questions answered so far'),
        ]);
    }
}
