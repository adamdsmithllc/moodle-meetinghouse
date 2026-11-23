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
 * Capability definitions for block_meetinghouse_admin.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// The block's content is for program staff only, so neither add right goes
// to editing teachers or every user on a new install. Neither clones from
// core's block rights either: update_capabilities() ignores the archetypes
// whenever clonepermissionsfrom names an existing capability. A running site
// keeps whatever its roles already hold; core only applies these defaults to
// a capability it has not seen before, or when a role is reset.
//
// The four feature rights below carry no archetypes, so no role gains them by
// default on a new install or on upgrade. Each page also admits whoever
// passed its old test (site admin or moodle/site:config); a school grants
// these to delegate a feature to a non-admin role. Every page behind them
// holds anyone but a site admin to their own school: its students, its staff
// and its cohorts only. A holder in no active school, including a non-admin
// who holds moodle/site:config, now gets the notice that a site admin can add
// them to a school in place of the intake and forensics pages.
$capabilities = [
    'block/meetinghouse_admin:addinstance' => [
        'riskbitmask' => RISK_SPAM | RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_BLOCK,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    'block/meetinghouse_admin:myaddinstance' => [
        'riskbitmask' => RISK_SPAM | RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    'block/meetinghouse_admin:manageappraisals' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
    'block/meetinghouse_admin:observe' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
    'block/meetinghouse_admin:intake' => [
        'riskbitmask' => RISK_PERSONAL | RISK_SPAM,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
    'block/meetinghouse_admin:viewforensics' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
];
