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
 * Places or removes one verification mark, center or NELT, on one result.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\form;

defined('MOODLE_INTERNAL') || die();
require_once($GLOBALS['CFG']->libdir . '/formslib.php');

use local_meetinghouse_transcript\extexam\register;

/**
 * Places or removes one verification mark, center or NELT, on one result.
 *
 * Kept apart from the entry form so that typing a score in can never
 * verify it (ruling X6), and so each mark is its own deliberate act.
 *
 * Custom data:
 *   kind      'center' or 'net'
 *   unmark    true to remove the mark (asks for a reason)
 *   summary   HTML of the result, read only
 *   files     HTML links to the attached files
 *   hasref    whether the row has a score report number
 *   hasfiles  whether the row has at least one file
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class extexam_verify_form extends \moodleform {
    /**
     * A string from this plugin; the verifier's name fills {$a} when none is given.
     *
     * @param string $key
     * @param string|object|array|int|null $a
     * @return string
     */
    private function str(string $key, $a = null): string {
        // Strings about the second mark name its verifier through {$a}.
        return get_string(
            $key,
            'local_meetinghouse_transcript',
            $a ?? \local_meetinghouse_transcript\extexam\verification::verifier_name()
        );
    }

    /**
     * Build the form that places or removes a verification mark.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $c = $this->_customdata;
        $kind = $c['kind'];
        $unmark = !empty($c['unmark']);

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'verify', $kind);
        $mform->setType('verify', PARAM_ALPHA);
        $mform->addElement('hidden', 'unmark', $unmark ? 1 : 0);
        $mform->setType('unmark', PARAM_BOOL);

        $mform->addElement('static', 'summary', $this->str('extexam_verify_result'), $c['summary'] ?? '');
        $mform->addElement(
            'static',
            'filelinks',
            $this->str('extexam_verify_files'),
            ($c['files'] ?? '') !== '' ? $c['files'] : $this->str('extexam_nofiles')
        );

        if ($unmark) {
            $mform->addElement('textarea', 'reason', $this->str('extexam_unverify_reason'), ['rows' => 3, 'cols' => 50]);
            $mform->setType('reason', PARAM_TEXT);
            $mform->addRule('reason', null, 'required', null, 'client');
            $this->add_action_buttons(true, $this->str('extexam_unverify_' . $kind));
            return;
        }

        $mform->addElement(
            'filemanager',
            'reportfiles',
            $this->str('extexam_verify_addfile'),
            null,
            register::file_options()
        );
        $mform->addElement('select', 'method', $this->str('extexam_verify_method'), [
            '' => get_string('choosedots'),
            'ownerservice' => $this->str('extexam_method_ownerservice'),
            'original' => $this->str('extexam_method_original'),
            'issuer' => $this->str('extexam_method_issuer'),
        ]);
        $mform->addRule('method', null, 'required', null, 'client');
        $mform->addElement('text', 'note', $this->str('extexam_verify_note'), ['size' => 50]);
        $mform->setType('note', PARAM_TEXT);
        $this->add_action_buttons(true, $this->str('extexam_verify_' . $kind));
    }

    /**
     * Check that a removal gives its reason.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $c = $this->_customdata;
        if (!empty($c['unmark'])) {
            if (trim((string) ($data['reason'] ?? '')) === '') {
                $errors['reason'] = $this->str('extexam_err_unverifyreason');
            }
            return $errors;
        }
        if (!in_array($data['method'] ?? '', ['ownerservice', 'original', 'issuer'], true)) {
            $errors['method'] = $this->str('extexam_err_method');
        } else if ($data['method'] === 'ownerservice' && empty($c['hasref'])) {
            $errors['method'] = $this->str('extexam_err_verifyref');
        }
        if (empty($c['hasfiles'])) {
            $info = file_get_draft_area_info((int) ($data['reportfiles'] ?? 0));
            if (empty($info['filecount'])) {
                $errors['reportfiles'] = $this->str('extexam_err_nofile');
            }
        }
        return $errors;
    }
}
