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
 * Idempotent environment setup: custom profile fields and default cohort.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_register\local;

/**
 * Idempotent environment setup: custom profile fields and default cohort.
 */
class setup {
    /** Default cohort idnumber used for public General Public signups. */
    const DEFAULT_COHORT_IDNUMBER = 'mh_general_public';

    /**
     * Name the profile field category had before it became a language
     * string; a site that already has it keeps using it.
     */
    const PROFILE_CATEGORY = 'Registration';

    /**
     * Job categories: stored value => language string key.
     *
     * The stored values are the menu options of the jobcategory profile
     * field and what existing accounts hold, so they stay as they are; the
     * registration form shows each one through its string.
     */
    const JOB_CATEGORIES = [
        'Student' => 'job_student',
        'Education' => 'job_education',
        'Food' => 'job_food',
        'Service' => 'job_service',
        'Healthcare' => 'job_healthcare',
        'Construction' => 'job_construction',
        'Transportation' => 'job_transportation',
        'Retail' => 'job_retail',
        'Hospitality' => 'job_hospitality',
        'Manufacturing' => 'job_manufacturing',
        'Cleaning and janitorial' => 'job_cleaning',
        'Childcare' => 'job_childcare',
        'Agriculture' => 'job_agriculture',
        'Military' => 'job_military',
        'Self-employed' => 'job_selfemployed',
        'Unemployed' => 'job_unemployed',
        'Other' => 'job_other',
    ];

    /**
     * Run every setup task. Safe to call repeatedly.
     */
    public static function ensure_all() {
        self::ensure_profile_fields();
        self::ensure_default_cohort();
    }

    /**
     * Create the custom user profile fields if missing.
     */
    public static function ensure_profile_fields() {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/user/profile/lib.php');

        // Each field: shortname => [type, param1]. The gender options are
        // stored values, like the job categories.
        $fields = [
            'birthcountry'   => ['text', ''],
            'nativelanguage' => ['text', ''],
            'dateofbirth'    => ['datetime', ''],
            'gender'         => ['menu', "Male\nFemale"],
            'jobcategory'    => ['menu', self::job_category_options()],
        ];

        $missing = [];
        foreach ($fields as $shortname => $def) {
            if (!$DB->record_exists('user_info_field', ['shortname' => $shortname])) {
                $missing[$shortname] = $def;
            }
        }
        if (!$missing) {
            return;
        }

        $catid = self::ensure_profile_category(array_keys($fields));
        $sortorder = (int) $DB->get_field('user_info_field', 'MAX(sortorder)', []) + 1;

        foreach ($missing as $shortname => $def) {
            [$datatype, $param1] = $def;
            $record = (object) [
                'shortname'    => $shortname,
                'name'         => get_string('profilefield_' . $shortname, 'local_meetinghouse_register'),
                'datatype'     => $datatype,
                'categoryid'   => $catid,
                'sortorder'    => $sortorder++,
                'required'     => 0,
                'locked'       => 0,
                'visible'      => 1, // PROFILE_VISIBLE_ALL.
                'forceunique'  => 0,
                'signup'       => 0,
                'defaultdata'  => '',
                'param1'       => $param1,
                'param2'       => '',
                'param3'       => '',
                'param4'       => '',
                'param5'       => '',
                'description'  => '',
                'descriptionformat' => FORMAT_HTML,
            ];
            \local_meetinghouse_core\profile_field_params::apply($record);
            $DB->insert_record('user_info_field', $record);
        }
    }

    /**
     * Job category options, newline separated for a menu profile field.
     */
    public static function job_category_options() {
        return implode("\n", array_keys(self::JOB_CATEGORIES));
    }

    /**
     * The id of the profile field category the plugin's fields go in.
     *
     * Fields that already exist keep their category; otherwise the category
     * is found by its name, in the site's language or the earlier English
     * one, and created when there is none.
     *
     * @param string[] $shortnames the plugin's profile field shortnames
     * @return int
     */
    protected static function ensure_profile_category(array $shortnames) {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($shortnames, SQL_PARAMS_NAMED);
        $catid = (int) $DB->get_field_select('user_info_field', 'MIN(categoryid)', "shortname $insql", $params);
        if ($catid && $DB->record_exists('user_info_category', ['id' => $catid])) {
            return $catid;
        }

        $name = get_string('profile_category', 'local_meetinghouse_register');
        foreach (array_unique([$name, self::PROFILE_CATEGORY]) as $candidate) {
            $found = $DB->get_records('user_info_category', ['name' => $candidate], 'id ASC', 'id', 0, 1);
            if ($found) {
                return (int) reset($found)->id;
            }
        }
        $sortorder = (int) $DB->get_field('user_info_category', 'MAX(sortorder)', []) + 1;
        return (int) $DB->insert_record('user_info_category', (object) [
            'name' => $name,
            'sortorder' => $sortorder,
        ]);
    }

    /**
     * Ensure the default General Public cohort exists, return its id.
     */
    public static function ensure_default_cohort() {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/cohort/lib.php');

        $existing = $DB->get_record('cohort', ['idnumber' => self::DEFAULT_COHORT_IDNUMBER]);
        if ($existing) {
            return $existing->id;
        }
        $context = \context_system::instance();
        $cohort = (object) [
            'contextid'   => $context->id,
            'name'        => get_string('cohort_public_name', 'local_meetinghouse_register'),
            'idnumber'    => self::DEFAULT_COHORT_IDNUMBER,
            'description' => get_string('cohort_public_desc', 'local_meetinghouse_register'),
            'descriptionformat' => FORMAT_HTML,
            'visible'     => 1,
        ];
        return cohort_add_cohort($cohort);
    }
}
