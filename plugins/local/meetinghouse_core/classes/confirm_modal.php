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

namespace local_meetinghouse_core;

/**
 * Attributes that make a link or submit button ask a question before it acts.
 *
 * Core loads its confirmation listener on every page, so the question needs no
 * script of the suite's own, and where the modal cannot open the element still
 * works as the plain link or button it is.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class confirm_modal {
    /**
     * The attributes, for html_writer.
     *
     * @param string $question Plain text, as get_string returns it.
     * @return array
     */
    public static function attributes(string $question): array {
        // The modal prints its content as HTML, so the question is escaped
        // once here for the modal and once more by html_writer for the attribute.
        return [
            'data-modal' => 'confirmation',
            'data-modal-title-str' => json_encode(['confirm', 'core']),
            'data-modal-content' => s($question),
            'data-modal-yes-button-str' => json_encode(['yes', 'core']),
        ];
    }

    /**
     * The same attributes as markup, for pages that build their tags as strings.
     *
     * @param string $question Plain text, as get_string returns it.
     * @return string Attributes with a leading space.
     */
    public static function html(string $question): string {
        return \html_writer::attributes(self::attributes($question));
    }
}
