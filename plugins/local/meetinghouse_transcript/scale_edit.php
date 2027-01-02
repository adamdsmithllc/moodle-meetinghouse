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
 * Change a draft of a rating scale with a plain form.
 *
 * Adding a row saves the draft and comes back with the row, so the page needs
 * no script for it and nothing typed is lost.
 *
 * URL: /local/meetinghouse_transcript/scale_edit.php?v=N
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use core\output\notification;
use local_meetinghouse_core\confirm_modal;
use local_meetinghouse_transcript\output\rating_scale_editor;
use local_meetinghouse_transcript\rating_scale_format;
use local_meetinghouse_transcript\rating_scales;

require_login();
$syscontext = context_system::instance();
require_capability(rating_scales::CAPABILITY, $syscontext);

$component = 'local_meetinghouse_transcript';
$versionid = required_param('v', PARAM_INT);
$draft = rating_scales::get_version($versionid);
if (!$draft || !isset(rating_scales::manager_schools()[$draft->tenantid])) {
    throw new moodle_exception('rscale_err_notfound', $component);
}
if ($draft->timepublished) {
    throw new moodle_exception('rscale_err_published', $component);
}

$baseurl = new moodle_url('/local/meetinghouse_transcript/scale_edit.php', ['v' => $versionid]);
$listurl = new moodle_url('/local/meetinghouse_transcript/scales_manage.php', ['school' => $draft->tenantid]);
$readurl = new moodle_url('/local/meetinghouse_transcript/scales.php', ['v' => $versionid]);
$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('admin');
$label = rating_scales::label($draft->skill, $draft->scalelevel);
$title = get_string('rscale_edit', $component, $label);
$PAGE->set_title($title);
$PAGE->set_heading($title);

$content = $draft->content;
$changedmeanwhile = false;
if (data_submitted()) {
    require_sesskey();
    $go = optional_param('go', 'save', PARAM_ALPHA);
    $changedmeanwhile = required_param('stamp', PARAM_ALPHANUM) !== sha1(json_encode($draft->content));
    $content = rating_scale_editor::from_post(optional_param_array('f', [], PARAM_RAW));
    if (!$changedmeanwhile) {
        if (in_array($go, rating_scale_editor::lists(), true)) {
            rating_scales::save_draft($versionid, rating_scale_editor::add_row($content, $go));
            redirect(new moodle_url($baseurl, null, 'mh-rscale-' . $go));
        }
        rating_scales::save_draft($versionid, $content);
        if ($go !== 'publish') {
            redirect(
                $go === 'preview' ? $readurl : $baseurl,
                get_string('rscale_done_saved', $component),
                null,
                notification::NOTIFY_SUCCESS
            );
        }
        if (!rating_scales::publish($versionid)) {
            redirect($listurl, get_string('rscale_done_published', $component, 1), null, notification::NOTIFY_SUCCESS);
        }
        $draft->content = $content;
    }
}

$problems = rating_scale_format::problems($content);
$data = rating_scale_editor::context($content) + [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'stamp' => sha1(json_encode($draft->content)),
    'listurl' => $listurl->out(false),
    'changedmeanwhile' => $changedmeanwhile,
    'hasproblems' => (bool) $problems,
    'problems' => $problems,
    'publishattributes' => confirm_modal::html(get_string('rscale_confirm_publish', $component)),
];

$PAGE->requires->js_call_amd('core_form/changechecker', 'watchFormById', ['mh-rscale-form']);
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/rating_scale_edit', $data);
echo $OUTPUT->footer();
