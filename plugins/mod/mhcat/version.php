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
 * Plugin version and other metadata for mod_mhcat.
 *
 * Computer Adaptive Testing (CAT) engine using Item Response Theory (IRT):
 * strand quotas, EAP estimation, maximum information selection with a
 * randomesque pick, a reporting ceiling, effort-moderated scoring, and
 * GSE, CEFR, IELTS and TOEFL equivalents via local_meetinghouse_core.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'mod_mhcat';
$plugin->version   = 2026111400;
$plugin->release   = '1.0.0';
$plugin->requires  = 2026100500; // Moodle 5.3.
$plugin->supported = [503, 503];
$plugin->maturity  = MATURITY_STABLE;

$plugin->dependencies = [
    'local_meetinghouse_core' => 2026111302,
];
