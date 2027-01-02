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
 * Rating scales as a file, in the format the import reads: one version, or
 * everything a school uses, or the ready-made set (school 0).
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use local_meetinghouse_transcript\rating_scale_format;
use local_meetinghouse_transcript\rating_scales;

require_login();
$PAGE->set_context(context_system::instance());
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/scale_export.php'));
require_capability(rating_scales::CAPABILITY, context_system::instance());

$versionid = optional_param('v', 0, PARAM_INT);
if ($versionid) {
    $version = rating_scales::get_version($versionid);
    $rows = $version && $version->timepublished && rating_scales::can_read($version) ? [$version] : [];
    $name = $rows ? $version->skill . '-' . $version->scalelevel . '-version-' . $version->version : '';
} else {
    $school = required_param('school', PARAM_INT);
    $allowed = !$school || isset(rating_scales::manager_schools()[$school]);
    $rows = $allowed ? rating_scales::in_use($school) : [];
    $name = $school ? 'all' : 'ready-made';
}
if (!$rows) {
    throw new moodle_exception('rscale_err_notfound', 'local_meetinghouse_transcript');
}

\core\session\manager::write_close();
$scales = array_map(static fn($row) => [$row->skill, $row->scalelevel, $row->content], $rows);
send_file(
    rating_scale_format::write_file($scales),
    clean_filename('rating-scales-' . core_text::strtolower($name) . '.json'),
    0,
    0,
    true,
    true,
    'application/json'
);
