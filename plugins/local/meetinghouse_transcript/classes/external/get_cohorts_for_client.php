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
 * Web service function that lists the cohorts of one client.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;
use core_external\external_multiple_structure;
use local_meetinghouse_transcript\school_scope;

/**
 * AJAX endpoint: list the cohorts under a client, joined through the hub's
 * portfolios and programs.
 */
class get_cohorts_for_client extends external_api {
    /**
     * Describe the parameters of execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'clientid' => new external_value(PARAM_INT, 'Client ID'),
        ]);
    }

    /**
     * List the cohorts under one client that the viewer may see.
     *
     * @param int $clientid
     * @return array
     */
    public static function execute(int $clientid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), ['clientid' => $clientid]);
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/meetinghouse_transcript:viewclientreport', $context);

        // Without the hub the client report stops at its schema notice, so a
        // direct call answers like a client with no cohorts instead of
        // surfacing a database error.
        $dbman = $DB->get_manager();
        foreach (['local_meetinghouse_hub_programs', 'local_meetinghouse_hub_portfolios'] as $table) {
            if (!$dbman->table_exists($table)) {
                return [];
            }
        }

        // Another school's client answers like one with no cohorts, and a
        // shared client lists only the viewer's own cohorts under it.
        if (!school_scope::can_see_client((int)$params['clientid'])) {
            return [];
        }
        $where = 'po.clientid = :clientid';
        $sqlparams = ['clientid' => $params['clientid']];
        [$cohortsql, $cohortparams] = school_scope::cohort_in_sql('c.id', 'gcc');
        if ($cohortsql !== '') {
            $where .= " AND {$cohortsql}";
            $sqlparams += $cohortparams;
        }

        // Keyed by program, which is unique here; a cohort under two programs of the client
        // is then listed once, with its last program, as before.
        $programs = $DB->get_records_sql(
            "SELECT pr.id AS programid, c.id, c.name, c.idnumber,
                    pr.name AS program_name, pr.status AS program_status,
                    po.name AS portfolio_name
               FROM {cohort} c
               JOIN {local_meetinghouse_hub_programs}   pr ON pr.cohortid = c.id
               JOIN {local_meetinghouse_hub_portfolios} po ON po.id = pr.portfolioid
              WHERE {$where}
           ORDER BY po.name ASC, pr.name ASC, c.name ASC",
            $sqlparams
        );
        $cohorts = [];
        foreach ($programs as $program) {
            $cohorts[(int)$program->id] = $program;
        }

        $out = [];
        foreach ($cohorts as $c) {
            $out[] = [
                'id'        => (int)$c->id,
                'name'      => format_string($c->name),
                'idnumber'  => $c->idnumber ?? '',
                'program'   => format_string($c->program_name ?? ''),
                'portfolio' => format_string($c->portfolio_name ?? ''),
                'status'    => $c->program_status ?? 'active',
            ];
        }
        return $out;
    }

    /**
     * Describe the value execute() returns.
     *
     * @return external_multiple_structure
     */
    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(
            new external_single_structure([
                'id'        => new external_value(PARAM_INT, 'Cohort ID'),
                'name'      => new external_value(PARAM_TEXT, 'Cohort name'),
                'idnumber'  => new external_value(PARAM_TEXT, 'Cohort idnumber'),
                'program'   => new external_value(PARAM_TEXT, 'Program name'),
                'portfolio' => new external_value(PARAM_TEXT, 'Portfolio name'),
                'status'    => new external_value(PARAM_ALPHA, 'Program status'),
            ])
        );
    }
}
