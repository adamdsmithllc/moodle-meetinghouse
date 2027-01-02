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
 * Rating scales of a school: what it uses, its drafts, and its scales from and
 * to a file. Whoever shapes the school's exam schemes writes its scales.
 *
 * URL: /local/meetinghouse_transcript/scales_manage.php[?school=N]
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use core\output\notification;
use local_meetinghouse_core\confirm_modal;
use local_meetinghouse_transcript\form\rating_scale_import_form;
use local_meetinghouse_transcript\output\rating_scale_view;
use local_meetinghouse_transcript\rating_scale_format;
use local_meetinghouse_transcript\rating_scales;
use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();
require_capability(rating_scales::CAPABILITY, $syscontext);

$component = 'local_meetinghouse_transcript';
$school = optional_param('school', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);

$schools = rating_scales::manager_schools();
if ($school && !isset($schools[$school])) {
    throw new moodle_exception('rscale_err_notfound', $component);
}
if (!$school && count($schools) === 1) {
    $school = (int) array_key_first($schools);
}

$baseurl = new moodle_url('/local/meetinghouse_transcript/scales_manage.php', $school ? ['school' => $school] : []);
$PAGE->set_url($baseurl);
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('admin');
$title = get_string('rscale_manage', $component);
$PAGE->set_title($title);
$PAGE->set_heading($title);

// The version a button belongs to, refused like one that does not exist when it is another school's.
$asked = static function (bool $own) use ($school, $component): stdClass {
    $version = rating_scales::get_version(required_param('v', PARAM_INT));
    if (!$version || ($version->tenantid !== $school && ($own || $version->tenantid || !$version->timepublished))) {
        throw new moodle_exception('rscale_err_notfound', $component);
    }
    return $version;
};
$editurl = static fn(int $id): moodle_url => new moodle_url('/local/meetinghouse_transcript/scale_edit.php', ['v' => $id]);

if ($school && $action !== '' && data_submitted()) {
    require_sesskey();
    switch ($action) {
        case 'copy':
            $from = $asked(false);
            [$id, $new] = rating_scales::open_draft($school, $from->skill, $from->scalelevel, $from->content);
            redirect(
                $editurl($id),
                get_string($new ? 'rscale_done_copied' : 'rscale_done_open', $component),
                null,
                notification::NOTIFY_INFO
            );
            break;

        case 'add':
            $skill = required_param('skill', PARAM_ALPHA);
            $level = rating_scale_format::tidy(required_param('level', PARAM_RAW_TRIMMED));
            $problem = rating_scale_format::level_problem($level);
            if (!in_array($skill, rating_scale_format::SKILLS, true)) {
                $problem = get_string('rscale_err_skill', $component, $skill);
            }
            if ($problem) {
                redirect($baseurl, $problem, null, notification::NOTIFY_ERROR);
            }
            $content = optional_param('v', 0, PARAM_INT) ? $asked(false)->content : rating_scale_format::blank();
            [$id, $new] = rating_scales::open_draft($school, $skill, $level, $content);
            redirect(
                $editurl($id),
                get_string($new ? 'rscale_done_added' : 'rscale_done_open', $component),
                null,
                notification::NOTIFY_INFO
            );
            break;

        case 'publish':
        case 'publishall':
            $drafts = $action === 'publish' ? [$asked(true)] : rating_scales::drafts($school);
            $done = 0;
            foreach ($drafts as $draft) {
                $problems = rating_scales::publish($draft->id);
                $done += $problems ? 0 : 1;
                if ($problems) {
                    notification::add(get_string('rscale_err_notready', $component, (object) [
                        'scale' => s(rating_scales::label($draft->skill, $draft->scalelevel)),
                        'problems' => count($problems),
                    ]), notification::NOTIFY_WARNING);
                }
            }
            redirect(
                $baseurl,
                $done ? get_string('rscale_done_published', $component, $done) : '',
                null,
                notification::NOTIFY_SUCCESS
            );
            break;

        case 'deletedraft':
            rating_scales::delete_draft($asked(true)->id);
            redirect($baseurl, get_string('rscale_done_deleted', $component), null, notification::NOTIFY_SUCCESS);
            break;

        case 'withdraw':
            rating_scales::withdraw($asked(true)->scaleid);
            redirect($baseurl, get_string('rscale_done_withdrawn', $component), null, notification::NOTIFY_SUCCESS);
            break;

        case 'readymade':
            rating_scales::set_ready_made($school, optional_param('use', 0, PARAM_BOOL));
            redirect($baseurl, get_string('changessaved'), null, notification::NOTIFY_SUCCESS);
            break;
    }
}

$data = [
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'hasschools' => count($schools) > 1,
    'schools' => array_map(static fn($id) => ['value' => $id, 'label' => format_string($schools[$id]),
        'selected' => $id === $school], array_keys($schools)),
    'school' => $school,
    'readyexport' => (new moodle_url('/local/meetinghouse_transcript/scale_export.php', ['school' => 0]))->out(false),
    'readurl' => (new moodle_url('/local/meetinghouse_transcript/scales.php', $school ? ['school' => $school] : []))->out(false),
    'format' => format_text(get_string('rscale_format_doc', $component), FORMAT_MARKDOWN, ['context' => $syscontext]),
];

if ($school) {
    $form = new rating_scale_import_form($baseurl->out(false), ['school' => $school]);
    if ($upload = $form->get_data()) {
        [$made, $same, $problems] = rating_scales::import(
            $school,
            (string) $form->get_file_content('scalefile'),
            !empty($upload->replace)
        );
        if (!$problems) {
            redirect(
                $baseurl,
                get_string('rscale_done_imported', $component, (object) ['made' => $made, 'same' => $same]),
                null,
                notification::NOTIFY_SUCCESS
            );
        }
        $data['hasproblems'] = true;
        $data['problems'] = $problems;
    }

    $read = static fn(int $id): string => (new moodle_url('/local/meetinghouse_transcript/scales.php', ['v' => $id]))->out(false);
    $name = static fn(stdClass $row): string => rating_scales::label($row->skill, $row->scalelevel);
    $drafts = [];
    foreach (rating_scales::drafts($school) as $row) {
        $drafts[rating_scales::key($row->skill, $row->scalelevel)] = [
            'id' => $row->id,
            'name' => $name($row),
            'url' => $editurl($row->id)->out(false),
            'readurl' => $read($row->id),
            'changed' => userdate($row->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
            'problems' => count(rating_scale_format::problems($row->content)),
            'publishattributes' => confirm_modal::html(get_string('rscale_confirm_publish', $component)),
            'deleteattributes' => confirm_modal::html(get_string('rscale_confirm_delete', $component)),
        ];
    }
    $inuse = [];
    foreach (rating_scales::in_use($school) as $row) {
        $inuse[] = [
            'id' => $row->id,
            'name' => $name($row),
            'readymade' => !$row->tenantid,
            'line' => rating_scale_view::version_line($row),
            'readurl' => $read($row->id),
            'exporturl' => (new moodle_url('/local/meetinghouse_transcript/scale_export.php', ['v' => $row->id]))->out(false),
            'hasdraft' => isset($drafts[rating_scales::key($row->skill, $row->scalelevel)]),
            'withdrawattributes' => confirm_modal::html(get_string('rscale_confirm_withdraw', $component)),
        ];
    }
    $ended = array_map(static fn($row) => ['id' => $row->id, 'name' => $name($row), 'readurl' => $read($row->id),
        'line' => rating_scale_view::version_line($row)], rating_scales::out_of_use($school));

    // Every scale the school can start a new one from: what it uses, and the whole ready-made set.
    $sources = [];
    foreach (array_merge(rating_scales::in_use($school), rating_scales::in_use(0)) as $row) {
        $sources[$row->id] = ['value' => $row->id, 'label' => s($name($row)) . ' ('
            . ($row->tenantid ? format_string($schools[$school]) : get_string('rscale_readymade', $component)) . ')'];
    }
    $data += [
        'schoolname' => format_string($schools[$school]),
        'useready' => rating_scales::uses_ready_made($school),
        'hasinuse' => (bool) $inuse,
        'inuse' => $inuse,
        'hasfilter' => count($inuse) > 10,
        'hasdrafts' => (bool) $drafts,
        'severaldrafts' => count($drafts) > 1,
        'publishallattributes' => confirm_modal::html(get_string('rscale_confirm_publish', $component)),
        'drafts' => array_values($drafts),
        'hasended' => (bool) $ended,
        'ended' => $ended,
        'skills' => array_map(static fn($skill) => ['value' => $skill,
            'label' => get_string('rscale_skill_' . $skill, $component)], rating_scale_format::SKILLS),
        'levels' => \local_meetinghouse_transcript\exam_scheme_engine::LEVELS,
        'sources' => array_values($sources),
        'exporturl' => (new moodle_url('/local/meetinghouse_transcript/scale_export.php', ['school' => $school]))->out(false),
        'importform' => $form->render(),
    ];
}

$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');
echo $OUTPUT->header();
if (!$schools) {
    echo $OUTPUT->notification(is_siteadmin() ? get_string('rscale_noschools', $component)
        : school_scope::empty_notice(), 'info');
} else {
    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/rating_scales_manage', $data);
}
echo $OUTPUT->footer();
