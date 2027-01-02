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
 * One at a time for everything that reads the marks of an exam and then writes.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use moodle_exception;

/**
 * What was read under the lock is still true when it is written: typing, the sync, a move and the scores that follow
 * from the marks all take it. Within one request it can be taken again by what it covers.
 */
class exam_lock {
    /** Seconds to wait for somebody else. */
    private const WAIT = 15;

    /** @var bool[] Exam id => true while this request has the lock. */
    private static array $held = [];

    /**
     * Do something while nobody else reads or writes the marks of an exam.
     *
     * @param int $examid
     * @param callable $do
     * @param bool $must Whether to refuse when the lock cannot be had. Without it the work goes on all the same: half
     *                   a move is worse than two writes on one cell, which the unique keys keep apart.
     * @return mixed What $do returns
     * @throws moodle_exception When somebody else keeps the lock
     */
    public static function run(int $examid, callable $do, bool $must = true) {
        if (isset(self::$held[$examid])) {
            return $do();
        }
        $lock = \core\lock\lock_config::get_lock_factory('mod_mhgradebook')->get_lock('exam' . $examid, self::WAIT);
        if (!$lock && $must) {
            throw new moodle_exception('err_busy', 'mhgradebook');
        }
        self::$held[$examid] = true;
        try {
            return $do();
        } finally {
            unset(self::$held[$examid]);
            if ($lock) {
                $lock->release();
            }
        }
    }
}
