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
 * Setup wizard state machine.
 *
 * @package    local_meetinghouse_core
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_core\wizard;

/**
 * State machine controlling the setup wizard flow.
 *
 * Step data is stored in the Moodle session between page loads so the user
 * can navigate back and forth without losing input. On "apply", state is
 * flushed to the DB via appropriate manager classes and the session data
 * is cleared.
 */
class state {
    /** Session key for wizard state. */
    const SESSION_KEY = 'meetinghouse_wizard_state';

    /** Step: welcome text. */
    const STEP_WELCOME = 'welcome';
    /** Step: institution type. */
    const STEP_INSTITUTION_TYPE = 'institutiontype';
    /** Step: institution name, shortname, colors and timezone. */
    const STEP_IDENTITY = 'identity';
    /** Step: division type vocabulary. */
    const STEP_DIVISION_VOCAB = 'divisionvocab';
    /** Step: root division. */
    const STEP_ROOT_DIVISION = 'rootdivision';
    /** Step: profile fields. */
    const STEP_PROFILE_FIELDS = 'profilefields';
    /** Step: native language field. */
    const STEP_NATIVE_LANGUAGE = 'nativelanguage';
    /** Step: placement course. */
    const STEP_PLACEMENT_COURSE = 'placementcourse';
    /** Step: optional features. */
    const STEP_FEATURES = 'features';
    /** Step: review and apply. */
    const STEP_REVIEW = 'review';
    /** Shown after apply; not a step of the flow. */
    const STEP_DONE = 'done';

    /**
     * Ordered list of wizard steps.
     *
     * For v0.1: minimal 4-step path (welcome -> type -> identity -> review).
     * Division vocabulary is seeded from the institution type's default.
     * Profile fields, native language, placement course, features, and
     * root division all use sensible defaults applied in apply(), and can
     * be refined later through the admin pages.
     *
     * @return string[]
     */
    public static function steps(): array {
        return [
            self::STEP_WELCOME,
            self::STEP_INSTITUTION_TYPE,
            self::STEP_IDENTITY,
            self::STEP_REVIEW,
        ];
    }

    /**
     * Get the index of a step.
     *
     * @param string $step
     * @return int
     */
    public static function step_index(string $step): int {
        $index = array_search($step, self::steps(), true);
        return $index === false ? 0 : $index;
    }

    /**
     * Get the next step after the given one, or null if at the end.
     *
     * @param string $step
     * @return string|null
     */
    public static function next_step(string $step): ?string {
        $steps = self::steps();
        $idx = self::step_index($step);
        return $steps[$idx + 1] ?? null;
    }

    /**
     * Get the previous step before the given one, or null if at the start.
     *
     * @param string $step
     * @return string|null
     */
    public static function previous_step(string $step): ?string {
        $steps = self::steps();
        $idx = self::step_index($step);
        return $idx > 0 ? $steps[$idx - 1] : null;
    }

    /**
     * Get the current wizard state from the session.
     *
     * @return array
     */
    public static function get_state(): array {
        global $SESSION;
        return isset($SESSION->{self::SESSION_KEY}) ? (array) $SESSION->{self::SESSION_KEY} : [];
    }

    /**
     * Merge an update into the session state.
     *
     * @param array $update
     */
    public static function update_state(array $update): void {
        global $SESSION;
        $state = self::get_state();
        $state = array_merge($state, $update);
        $SESSION->{self::SESSION_KEY} = $state;
    }

    /**
     * Clear the session state (after successful apply).
     */
    public static function clear_state(): void {
        global $SESSION;
        unset($SESSION->{self::SESSION_KEY});
    }

    /**
     * Seed the wizard state from an existing institution record, so re-running
     * the wizard shows current values.
     */
    public static function seed_from_existing(): void {
        global $DB;

        $institution = \local_meetinghouse_core\institution::get();
        if (!$institution) {
            return;
        }

        $state = [
            'institution' => [
                'id' => $institution->id,
                'name' => $institution->name,
                'shortname' => $institution->shortname,
                'type_key' => $institution->type_key,
                'logo_url' => $institution->logo_url,
                'primary_color' => $institution->primary_color,
                'timezone' => $institution->timezone,
                'default_language' => $institution->default_language,
                'default_native_language' => $institution->default_native_language,
                'show_native_name_field' => (int) $institution->show_native_name_field,
                'placement_course_shortname' => $institution->placement_course_shortname,
            ],
            'settings' => \local_meetinghouse_core\institution::get_settings(),
        ];

        $divisiontypes = \local_meetinghouse_core\division\type_manager::get_all($institution->id);
        $state['division_vocabulary'] = array_values(array_map(
            function ($dt) {
                return [
                    'id' => (int) $dt->id,
                    'typekey' => $dt->typekey,
                    'label' => $dt->label,
                    'label_plural' => $dt->label_plural,
                    'sortorder' => (int) $dt->sortorder,
                ];
            },
            $divisiontypes
        ));

        global $SESSION;
        $SESSION->{self::SESSION_KEY} = $state;
    }

    /**
     * Apply the accumulated wizard state to the database.
     *
     * This creates or updates the institution record, seeds or updates the
     * division-type vocabulary, creates the root division if specified,
     * and marks setup as completed.
     *
     * @throws \moodle_exception on validation errors
     */
    public static function apply(): void {
        global $DB;

        $state = self::get_state();
        $instdata = $state['institution'] ?? [];

        if (empty($instdata['name']) || empty($instdata['shortname']) || empty($instdata['type_key'])) {
            throw new \moodle_exception('missinginstitutionfields', 'local_meetinghouse_core');
        }

        $transaction = $DB->start_delegated_transaction();

        if (empty($instdata['id'])) {
            $instdata['id'] = \local_meetinghouse_core\institution::create($instdata);
        } else {
            \local_meetinghouse_core\institution::update($instdata);
        }

        $institutionid = $instdata['id'];

        // Save feature settings.
        if (isset($state['settings']) && is_array($state['settings'])) {
            \local_meetinghouse_core\institution::set_settings($state['settings']);
        }

        // Seed division vocabulary if not already present.
        // For v0.1 minimal wizard, we always seed from the institution type default
        // since there's no vocabulary step in the UI.
        $existingtypes = \local_meetinghouse_core\division\type_manager::get_all($institutionid);
        if (empty($existingtypes)) {
            $vocab = !empty($state['division_vocabulary'])
                ? $state['division_vocabulary']
                : \local_meetinghouse_core\institution_type::default_division_vocabulary(
                    $instdata['type_key']
                );
            if (!empty($vocab)) {
                \local_meetinghouse_core\division\type_manager::seed($institutionid, $vocab);
            }
        }

        // TODO (post-v0.1): reconcile vocabulary updates when re-running the wizard
        // with division types already in use.

        // Create root division if supplied and not already present.
        if (!empty($state['root_division']) && is_array($state['root_division'])) {
            $rd = $state['root_division'];
            if (empty($rd['id']) && !empty($rd['name']) && !empty($rd['typekey'])) {
                $type = \local_meetinghouse_core\division\type_manager::get_by_key(
                    $institutionid,
                    $rd['typekey']
                );
                if ($type) {
                    \local_meetinghouse_core\division\manager::create([
                        'institution_id' => $institutionid,
                        'type_id' => $type->id,
                        'name' => $rd['name'],
                        'shortname' => $rd['shortname'] ?? self::slugify($rd['name']),
                        'description' => $rd['description'] ?? null,
                    ]);
                }
            }
        }

        // A root division named after the institution, of the vocabulary's
        // top type, when the site has none (ruling 34.24).
        $types = \local_meetinghouse_core\division\type_manager::get_all($institutionid);
        if (
            $types && !$DB->record_exists_select(
                'local_meetinghouse_core_divisions',
                'institution_id = :inst AND parent_id IS NULL',
                ['inst' => $institutionid]
            )
        ) {
            $top = reset($types);
            \local_meetinghouse_core\division\manager::create([
                'institution_id' => $institutionid,
                'type_id' => $top->id,
                'name' => $instdata['name'],
                'shortname' => $instdata['shortname'],
            ]);
        }

        // Profile fields, the placement course and the blocks are made by
        // other plugins; the finish page names where (wizard/index.php).

        \local_meetinghouse_core\institution::mark_setup_completed();

        $transaction->allow_commit();

        self::clear_state();
    }

    /**
     * Convert a string into a URL-safe slug.
     *
     * @param string $text
     * @return string
     */
    private static function slugify(string $text): string {
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9]+/', '-', $text);
        $text = trim($text, '-');
        return $text ?: 'unnamed';
    }
}
