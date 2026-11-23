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
 * Backup activity task for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/mod/mhcat/backup/moodle2/backup_mhcat_stepslib.php');

/**
 * Backup task that adds the mhcat structure step and its question bank steps.
 */
class backup_mhcat_activity_task extends backup_activity_task {
    /**
     * The activity has no settings of its own.
     */
    protected function define_my_settings() {
    }
    /**
     * Adds the structure step and the question category steps.
     */
    protected function define_my_steps() {
        $this->add_step(new backup_mhcat_activity_structure_step('mhcat_structure', 'mhcat.xml'));
        // As quiz does: turn the annotated bank entries into the categories questions.xml carries.
        $this->add_step(new backup_calculate_question_categories('activity_question_categories'));
        $this->add_step(new backup_delete_temp_questions('clean_temp_questions'));
    }
    /**
     * Encodes links to the activity index page.
     *
     * @param string $content
     * @return string
     */
    public static function encode_content_links($content) {
        global $CFG;
        $base = preg_quote($CFG->wwwroot, '/');
        $search = [
            '/' . $base . '\/mod\/mhcat\/index\.php\?id=([0-9]+)/',
            '/' . $base . '\/mod\/mhcat\/view\.php\?id=([0-9]+)/',
        ];
        $replace = ['$@CATQUIZINDEX*$1@$', '$@CATQUIZVIEWBYID*$1@$'];
        return preg_replace($search, $replace, $content);
    }
}
