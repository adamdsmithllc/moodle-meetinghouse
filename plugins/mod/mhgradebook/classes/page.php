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
 * What every page of the Exam gradebook begins with.
 *
 * @package    mod_mhgradebook
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace mod_mhgradebook;

use cm_info;
use context_module;
use local_meetinghouse_transcript\exam_integrity;
use moodle_url;
use stdClass;

/**
 * Opens the pages of one gradebook and knows their addresses. Who may see what is for access and the other classes to say.
 */
class page {
    /**
     * Set up a page of a gradebook the person is logged in to, for whoever may open the activity at all.
     *
     * @param cm_info $cm
     * @param string $script File name without .php
     * @param array $params Of the address, beside the gradebook
     * @param string $title String key; empty for the name of the activity
     * @return stdClass From gradebook::from_cm()
     */
    public static function open(cm_info $cm, string $script, array $params = [], string $title = ''): stdClass {
        global $PAGE;

        $course = $cm->get_course();
        require_capability('mod/mhgradebook:view', context_module::instance($cm->id));
        $gb = gradebook::from_cm($cm);
        $PAGE->set_url(self::url($gb, $script, $params));
        $PAGE->set_title(implode(': ', array_filter([
            format_string($course->shortname),
            $cm->get_formatted_name(),
            $title === '' ? '' : get_string($title, 'mhgradebook'),
        ])));
        $PAGE->set_heading(format_string($course->fullname));
        $PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
        return $gb;
    }

    /**
     * The address of a page of a gradebook.
     *
     * @param stdClass $gb From gradebook::get()
     * @param string $script File name without .php
     * @param array $params
     * @return moodle_url
     */
    public static function url(stdClass $gb, string $script, array $params = []): moodle_url {
        return new moodle_url("/mod/mhgradebook/$script.php", ['id' => $gb->cm->id] + array_filter($params));
    }

    /**
     * Was a form of this page sent? One without the session key stops here.
     *
     * @return bool
     */
    public static function posted(): bool {
        if (!data_submitted()) {
            return false;
        }
        require_sesskey();
        return true;
    }

    /**
     * The tabs: the class, the exams of one scheme, the history.
     *
     * @param stdClass $gb From gradebook::get(), for somebody who may see the class
     * @param string $current File name of the page without .php
     * @param int $examid The exam the page is about, 0 for none
     * @return array For the template nav
     */
    public static function nav(stdClass $gb, string $current, int $examid = 0): array {
        $tabs = [['name' => get_string('wholeclass', 'mhgradebook'), 'url' => self::url($gb, 'grid')->out(false),
            'current' => $current === 'grid']];
        $schemes = gradebook::schemes($gb);
        if (!access::can_see_drafts($gb)) {
            $schemes = array_filter($schemes, static fn($scheme) => $scheme->state === 'released');
        }
        $own = array_filter($schemes, static fn($scheme) => isset($scheme->exams[$examid]));
        $scheme = reset($own) ?: end($schemes);
        foreach ($scheme->exams ?? [] as $id => $exam) {
            $tabs[] = ['name' => $exam->name, 'url' => self::url($gb, 'exam', ['exam' => $id])->out(false),
                'current' => $current === 'exam' && $id === $examid];
        }
        if (access::can_see_history($gb)) {
            $tabs[] = ['name' => get_string('history', 'mhgradebook'), 'url' => self::url($gb, 'history')->out(false),
                'current' => $current === 'history'];
        }
        return ['tabs' => $tabs, 'class' => gradebook::class_name($gb)];
    }

    /**
     * The address of the rating scales, for whoever gives a mark for speaking or writing or wants to know how it was given.
     *
     * @param stdClass $gb
     * @param string $level Of the exam; empty for none
     * @return string Empty when this site has none
     */
    public static function scales_url(stdClass $gb, string $level = ''): string {
        $scales = '\\local_meetinghouse_transcript\\rating_scales';
        return class_exists($scales) ? $scales::reading_url((int) $gb->cohortid, $level)->out(false) : '';
    }

    /**
     * The address of the page that flags a score for a whole exam.
     *
     * @param int $examid
     * @param int $userid
     * @return string Empty when this site has none
     */
    public static function exam_flag_url(int $examid, int $userid): string {
        global $CFG;
        return is_readable($CFG->dirroot . '/local/meetinghouse_transcript/exam_integrity.php')
            ? exam_integrity::url($examid, $userid)->out(false) : '';
    }

    /**
     * Go to a page and say how it went.
     *
     * @param moodle_url $url
     * @param string $message HTML
     * @param bool $good
     */
    public static function leave(moodle_url $url, string $message, bool $good = true): never {
        redirect($url, $message, null, $good
            ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_ERROR);
    }
}
