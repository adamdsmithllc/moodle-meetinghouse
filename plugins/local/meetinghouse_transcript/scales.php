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
 * Rating scales: the speaking and writing scales of the reader's school, one
 * skill and level at a time. Open to every signed-in user, so that a student
 * can read before an exam what the marks will mean.
 *
 * URL: /local/meetinghouse_transcript/scales.php[?level=B1&skill=writing][&school=N]
 *      /local/meetinghouse_transcript/scales.php?v=N opens one version for good.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\output\rating_scale_view;
use local_meetinghouse_transcript\rating_scales;
use local_meetinghouse_transcript\tenant_manager;

require_login(null, false);
if (isguestuser()) {
    throw new moodle_exception('noguest');
}

$component = 'local_meetinghouse_transcript';
$versionid = optional_param('v', 0, PARAM_INT);
$level = optional_param('level', '', PARAM_TEXT);
$skill = optional_param('skill', '', PARAM_ALPHA);
$school = optional_param('school', -1, PARAM_INT);

$path = '/local/meetinghouse_transcript/scales.php';
$schools = rating_scales::reader_schools((int) $USER->id);
if ($school > 0 && !isset($schools[$school])) {
    throw new moodle_exception('rscale_err_notfound', $component);
}
$shown = null;
if ($versionid) {
    $shown = rating_scales::get_version($versionid);
    if (!$shown || !rating_scales::can_read($shown)) {
        throw new moodle_exception('rscale_err_notfound', $component);
    }
    if ($shown->tenantid) {
        // An administrator may open a scale of a school that is switched off, which has no list of its own.
        $school = isset($schools[$shown->tenantid]) ? $shown->tenantid : 0;
    }
}
if ($school < 0) {
    // An administrator belongs to no school and starts with the ready-made set.
    $school = is_siteadmin() ? 0 : (int) array_key_first($schools);
}

$scales = rating_scales::in_use($school);
if ($shown) {
    [$skill, $level] = [$shown->skill, $shown->scalelevel];
} else if ($scales) {
    // The level asked for, else the lowest; then the skill asked for, else the first this level has.
    $atlevel = array_filter($scales, static fn($row) => core_text::strtolower($row->scalelevel) === core_text::strtolower($level))
        ?: array_filter($scales, static fn($row) => $row->scalelevel === $scales[0]->scalelevel);
    $shown = current(array_filter($atlevel, static fn($row) => $row->skill === $skill)) ?: reset($atlevel);
    [$skill, $level] = [$shown->skill, $shown->scalelevel];
}

$params = $school ? ['school' => $school] : [];
$PAGE->set_url(new moodle_url($path, $versionid ? ['v' => $versionid] : array_filter(
    $params + ['level' => $level, 'skill' => $skill]
)));
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('report');
$title = get_string('rscales', $component);
$PAGE->set_title($shown ? rating_scales::label($skill, $level) . ' - ' . $title : $title);
$PAGE->set_heading($title);
$PAGE->requires->js_call_amd('local_meetinghouse_core/page_actions', 'init');

$levels = [];
$skills = [];
foreach ($scales as $row) {
    $key = core_text::strtolower($row->scalelevel);
    $samelevel = $key === core_text::strtolower($level);
    if (!isset($levels[$key]) || $row->skill === $skill) {
        $levels[$key] = ['label' => $row->scalelevel, 'current' => $samelevel,
            'url' => (new moodle_url($path, $params + ['level' => $row->scalelevel, 'skill' => $row->skill]))->out(false)];
    }
    if ($samelevel) {
        $skills[] = ['label' => get_string('rscale_skill_' . $row->skill, $component), 'current' => $row->skill === $skill,
            'url' => (new moodle_url($path, $params + ['level' => $row->scalelevel, 'skill' => $row->skill]))->out(false)];
    }
}

$options = is_siteadmin() ? [0 => get_string('rscale_readymade', $component)] : [];
foreach ($schools as $id => $name) {
    $options[$id] = format_string($name);
}
$data = [
    'action' => (new moodle_url($path))->out(false),
    'hasschools' => count($options) > 1,
    'schools' => array_map(
        static fn($id) => ['value' => $id, 'label' => $options[$id], 'selected' => $id === $school],
        array_keys($options)
    ),
    'level' => $level,
    'skill' => $skill,
    'levels' => array_values($levels),
    'skills' => $skills,
    'hasscales' => (bool) $scales,
];
if ($managed = rating_scales::manager_schools()) {
    $data['manageurl'] = (new moodle_url(
        '/local/meetinghouse_transcript/scales_manage.php',
        isset($managed[$school]) ? ['school' => $school] : []
    ))->out(false);
}
if ($shown) {
    $history = [];
    $current = 0;
    foreach (rating_scales::history($shown->scaleid) as $version) {
        $current = $version->timeended ? $current : (int) $version->id;
        if ((int) $version->id !== $shown->id) {
            $history[] = ['url' => (new moodle_url($path, ['v' => $version->id]))->out(false),
                'line' => rating_scale_view::version_line($version)];
        }
    }
    $data['scale'] = rating_scale_view::context($shown) + [
        'owner' => $shown->tenantid
            ? format_string(tenant_manager::get_tenant($shown->tenantid)->name ?? '') : get_string('rscale_readymade', $component),
        'line' => rating_scale_view::version_line($shown),
        'draft' => !$shown->timepublished,
        'ended' => (bool) $shown->timeended,
        'currenturl' => $current ? (new moodle_url($path, ['v' => $current]))->out(false) : '',
        'permalink' => $shown->timepublished ? (new moodle_url($path, ['v' => $shown->id]))->out(false) : '',
        'hashistory' => (bool) $history,
        'history' => $history,
    ];
}

echo $OUTPUT->header();
// Printed inline rather than in styles.css: Moodle serves every plugin
// stylesheet on every page, and @page cannot be scoped by selector.
echo '<style>@media print { @page { size: landscape; margin: 1cm; } }</style>';
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/rating_scale', $data);
echo $OUTPUT->footer();
