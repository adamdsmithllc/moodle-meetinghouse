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
 * Makes the transcript course of a program and keeps it in step with its classes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use stdClass;

/**
 * Makes the transcript course of a program and keeps it in step with its classes.
 *
 * plan() says what is missing and build() makes it: the course with its cohort
 * sync, the program's one register, a place for surveys about teachers, and for
 * each class a group, a section only that class and staff can see, and an
 * exam gradebook in it. Classes of one name that follow each other share a
 * group; two that run at the same time do not.
 *
 * Nothing is ever moved or deleted, and a second run finds nothing to do. Both
 * take a cohort id and ask nothing of the person running them: the page that
 * calls them checks the right and the school.
 */
class transcript_course_builder {
    /** The activity each class's exam results are kept in. */
    public const GRADEBOOK = 'mhgradebook';

    /** Which group stands for which class. */
    private const LINKS = 'local_meetinghouse_transcript_course_classes';

    /** What nobody who teaches may do in a transcript course: each would take a class's record from its students. */
    private const COURSE_RIGHTS = ['moodle/course:update', 'moodle/course:sectionvisibility', 'moodle/course:movesections'];

    /** The same on one activity. */
    private const ACTIVITY_RIGHTS = ['moodle/course:manageactivities', 'moodle/course:activityvisibility'];

    /** @var bool Whether build() is at work, which puts everybody right itself at the end */
    private static bool $building = false;

    /** Keeps the register of each class; the hub's, when it is installed. */
    private const REGISTER = '\\local_meetinghouse_hub\\class_register';

    /** The right to see a section closed to others. */
    private const SEE_ALL = 'moodle/course:ignoreavailabilityrestrictions';

    // What there is, and what is missing.

    /**
     * The course a program keeps its record in, or the one it would take.
     *
     * Before a program is laid out, that is the course New intake made: it
     * enrolls the cohort and has a register for the whole course. A course in which classes study is
     * a level's, whatever it enrolls, and is never taken.
     *
     * @param int $cohortid
     * @return stdClass {courseid (0 when there is none), bound (whether it is the program's already),
     *     passed (names of courses not taken because classes study in them)}
     */
    public static function find_course(int $cohortid): stdClass {
        global $DB;

        $out = (object) ['courseid' => transcript_course::id_for_cohort($cohortid), 'bound' => true, 'passed' => []];
        if ($out->courseid) {
            return $out;
        }
        $out->bound = false;
        $classes = $DB->get_manager()->table_exists('local_meetinghouse_hub_classes')
            ? '(SELECT COUNT(1) FROM {local_meetinghouse_hub_classes} cl WHERE cl.courseid = c.id)' : '0';
        $courses = $DB->get_records_sql(
            "SELECT c.id, c.fullname, $classes AS classes
               FROM {course} c
              WHERE EXISTS (SELECT 1 FROM {enrol} e
                             WHERE e.courseid = c.id AND e.enrol = 'cohort' AND e.customint1 = :cohort1)
                AND EXISTS (SELECT 1 FROM {mhattendance} a
                             WHERE a.course = c.id AND a.cohortid = :cohort2 AND (a.groupid = 0 OR a.groupid IS NULL))
                AND NOT EXISTS (SELECT 1 FROM {" . transcript_course::COURSES . "} tc WHERE tc.courseid = c.id)
           ORDER BY c.id",
            ['cohort1' => $cohortid, 'cohort2' => $cohortid]
        );
        foreach ($courses as $course) {
            if ($course->classes) {
                $out->passed[] = format_string($course->fullname);
            } else if (!$out->courseid) {
                $out->courseid = (int) $course->id;
            }
        }
        return $out;
    }

    /**
     * What a program's transcript course lacks.
     *
     * @param int $cohortid
     * @param stdClass|null $settings What a new course is to be like; what is left open the program itself decides
     * @return stdClass {cohortid, cohortname, courseid (0 for a new one), coursename, bound, settings (of a new
     *     course, else null), sync, register, survey (bool, to be added), slots (key => {groupid, name, oldname,
     *     classes, links (class group ids to link), sectionid, gradebook (cm id), addsection, addgradebook,
     *     join (class group ids to take onto the program's register), own (those with a register of their own)}),
     *     people (from transcript_course_people), rights (count), leftout (list of {name, why}), changes (count),
     *     state (a mark that changes with the plan)}
     */
    public static function plan(int $cohortid, ?stdClass $settings = null): stdClass {
        global $CFG, $DB;

        $cohort = $DB->get_record('cohort', ['id' => $cohortid]);
        if (!$cohort) {
            throw new \moodle_exception('setup_err_cohort_missing', 'local_meetinghouse_transcript');
        }
        $found = self::find_course($cohortid);
        $plan = (object) ['cohortid' => $cohortid, 'cohortname' => format_string($cohort->name), 'courseid' => $found->courseid,
            'coursename' => '', 'bound' => $found->bound, 'settings' => null, 'leftout' => []];
        $classes = program_classes::of([$cohortid])[$cohortid];
        $names = $classes ? $DB->get_records_list('groups', 'id', array_keys($classes), '', 'id, name') : [];
        foreach ($found->passed as $name) {
            $plan->leftout[] = transcript_course_people::left_out($name, 'levelcourse');
        }
        foreach ($classes as $groupid => $class) {
            if ($class->courseid === $plan->courseid) {
                $plan->leftout[] = transcript_course_people::left_out($names[$groupid]->name, 'classhere');
                unset($classes[$groupid]);
            }
        }
        if ($plan->courseid) {
            $plan->coursename = format_string(get_course($plan->courseid)->fullname);
        } else {
            $plan->settings = self::settings($cohort, $classes, $settings);
            $plan->coursename = format_string($plan->settings->coursename);
        }

        $sync = $plan->courseid ? $DB->get_records('enrol', ['courseid' => $plan->courseid, 'enrol' => 'cohort',
            'customint1' => $cohortid], 'status', 'id, status') : [];
        $plan->sync = !$sync;
        $willenrol = enrol_is_enabled('cohort') && (!$sync || reset($sync)->status == ENROL_INSTANCE_ENABLED);
        if (!$willenrol) {
            $plan->leftout[] = transcript_course_people::left_out(
                get_string('tcourse_enrollment', 'local_meetinghouse_transcript'),
                'syncoff'
            );
        }
        $plan->register = !$plan->courseid || !$DB->record_exists_select(
            'mhattendance',
            'course = ? AND (groupid = 0 OR groupid IS NULL)',
            [$plan->courseid]
        );
        $surveysection = (int) $DB->get_field(transcript_course::COURSES, 'surveysectionid', ['cohortid' => $cohortid]);
        $plan->survey = !$surveysection || !$DB->record_exists('course_sections', ['id' => $surveysection]);
        if ($plan->survey && !self::module('feedback')) {
            $plan->survey = false;
            $plan->leftout[] = self::not_installed('feedback');
        }

        $plan->slots = self::slots($cohortid, $plan->courseid, $classes);
        self::plan_sections($plan);
        foreach ($plan->slots as $slot) {
            $standing = [];
            foreach (class_exists(self::REGISTER) ? array_keys($slot->classes) : [] as $classgroupid) {
                $standing[$classgroupid] = (self::REGISTER)::standing($classgroupid);
            }
            $slot->join = array_keys($standing, 'open', true);
            $slot->own = array_keys($standing, 'own', true);
        }
        $plan->people = transcript_course_people::plan($cohortid, $plan->courseid, $plan->slots, $willenrol);
        foreach (self::strangers($cohortid, array_keys($classes)) as $name) {
            $plan->leftout[] = transcript_course_people::left_out($name, 'notincohort');
        }
        $plan->leftout = array_merge($plan->leftout, $plan->people->leftout);
        $plan->rights = $plan->courseid ? count(self::missing_rights($plan->courseid, $plan->slots)) : 0;

        $plan->changes = (int) !$plan->bound + (int) $plan->sync + (int) $plan->register + (int) $plan->survey + $plan->rights
            + transcript_course_people::count($plan->people);
        foreach ($plan->slots as $slot) {
            $plan->changes += (int) !$slot->groupid + (int) ($slot->oldname !== '') + count($slot->links) + (int) $slot->addsection
                + (int) $slot->addgradebook + count($slot->join);
        }
        $slots = array_map(
            static fn($slot) => [$slot->groupid, $slot->name, $slot->links, $slot->sectionid, $slot->gradebook, $slot->join,
                $slot->own],
            $plan->slots
        );
        $plan->state = sha1(json_encode([$plan->courseid, $plan->bound, $plan->sync, $plan->register, $plan->survey, $plan->rights,
            $slots,
            array_diff_key((array) $plan->people, ['leftout' => 1])]));
        return $plan;
    }

    /**
     * The class groups of a program: those it has, and those its classes still need.
     *
     * @param int $cohortid
     * @param int $courseid Transcript course, 0 when there is none
     * @param stdClass[] $classes from program_classes, by class group id
     * @return stdClass[] key => {groupid, name (as it is stored), oldname ('' unless it is to be renamed), classes, links}
     */
    private static function slots(int $cohortid, int $courseid, array $classes): array {
        global $DB;

        $groups = $courseid ? $DB->get_records_menu('groups', ['courseid' => $courseid], 'id', 'id, name') : [];
        $kept = $courseid ? transcript_course::record_groups($courseid) : [];
        $slots = [];
        $new = static fn(int $groupid): stdClass => (object) ['groupid' => $groupid, 'name' => '', 'oldname' => '',
            'classes' => [], 'links' => []];
        $links = $courseid ? array_intersect_key(transcript_course::links($cohortid), $classes) : [];
        asort($links);
        foreach ($links as $classgroupid => $groupid) {
            $slots['g' . $groupid] ??= $new($groupid);
            $slots['g' . $groupid]->classes[$classgroupid] = $classes[$classgroupid];
        }
        foreach (array_diff_key($classes, $links) as $classgroupid => $class) {
            $key = self::slot_to_share($slots, $class);
            if ($key === null) {
                // A group of that name that somebody made by hand becomes the class's.
                $free = array_diff_key($groups, $kept, array_flip(array_column($slots, 'groupid')));
                $same = array_filter($free, static fn($name) => self::plain($name) === self::plain($class->name));
                $key = 'c' . $classgroupid;
                $slots[$key] = $new((int) array_key_first($same));
            }
            $slots[$key]->classes[$classgroupid] = $class;
            $slots[$key]->links[] = $classgroupid;
        }

        $taken = array_map([self::class, 'plain'], array_diff_key($groups, array_flip(array_column($slots, 'groupid'))));
        [$in, $params] = $DB->get_in_or_equal(array_keys($classes) ?: [0]);
        $stored = $DB->get_records_sql(
            "SELECT g.id, g.name, c.shortname FROM {groups} g JOIN {course} c ON c.id = g.courseid WHERE g.id $in",
            $params
        );
        foreach ($slots as $slot) {
            // The name the class has now, with its course where two classes of one name run side by side.
            $start = max(array_column($slot->classes, 'start'));
            $last = current(array_filter($slot->classes, static fn($class) => $class->start === $start));
            ['name' => $name, 'shortname' => $course] = (array) $stored[$last->groupid];
            $slot->name = trim($name);
            for ($i = 1; in_array(self::plain($slot->name), $taken, true); $i++) {
                $slot->name = trim($name) . " ($course)" . ($i > 1 ? " $i" : '');
            }
            $taken[] = self::plain($slot->name);
            if ($slot->groupid && $groups[$slot->groupid] !== $slot->name) {
                $slot->oldname = $groups[$slot->groupid];
            }
        }
        return $slots;
    }

    /**
     * The group of an earlier or later class of the same name that a class takes over.
     *
     * @param stdClass[] $slots
     * @param stdClass $class
     * @return string|null key of the slot
     */
    private static function slot_to_share(array $slots, stdClass $class): ?string {
        foreach ($slots as $key => $slot) {
            $fits = array_filter($slot->classes, static fn($other) => self::plain($other->name) === self::plain($class->name));
            $clash = array_filter($slot->classes, static fn($other) => $other->courseid === $class->courseid
                || self::side_by_side($other, $class));
            if ($fits && !$clash) {
                return $key;
            }
        }
        return null;
    }

    /**
     * Whether two classes run at the same time.
     *
     * A class with no end date runs on, unless the other has yet to start: a class made for the
     * next level is made while this one is still open.
     *
     * @param stdClass $a from program_classes
     * @param stdClass $b
     * @return bool
     */
    private static function side_by_side(stdClass $a, stdClass $b): bool {
        [$first, $second] = $a->start <= $b->start ? [$a, $b] : [$b, $a];
        if ($first->start === $second->start) {
            return true;
        }
        $today = \local_meetinghouse_core\schedule_day::today();
        if (!$first->end) {
            return !$first->over && $second->start <= $today;
        }
        return $second->start < $first->end;
    }

    /**
     * A name as it is compared with others.
     *
     * @param string $name
     * @return string
     */
    private static function plain(string $name): string {
        return \core_text::strtolower(trim(format_string($name)));
    }

    /**
     * Find the section and the gradebook of each class, and say which are missing.
     *
     * @param stdClass $plan Its slots get sectionid, gradebook, addsection and addgradebook
     */
    private static function plan_sections(stdClass $plan): void {
        global $CFG, $DB;

        $sections = $plan->courseid
            ? $DB->get_records('course_sections', ['course' => $plan->courseid], 'section', 'id, section, availability') : [];
        $kept = $plan->courseid ? transcript_course::record_groups($plan->courseid) : [];
        $module = self::module(self::GRADEBOOK);
        $gradebooks = $plan->courseid && $module ? $DB->get_records_sql_menu(
            "SELECT b.groupid, MIN(cm.id)
               FROM {" . self::GRADEBOOK . "} b
               JOIN {course_modules} cm ON cm.instance = b.id AND cm.module = :module AND cm.deletioninprogress = 0
              WHERE b.course = :course AND b.groupid > 0
           GROUP BY b.groupid",
            ['module' => $module, 'course' => $plan->courseid]
        ) : [];
        foreach ($plan->slots as $slot) {
            $slot->sectionid = isset($sections[$kept[$slot->groupid] ?? 0]) ? $kept[$slot->groupid] : 0;
            if (!$slot->sectionid && $slot->groupid) {
                // One somebody laid out by hand for this class.
                $own = array_filter($sections, static fn($section) => self::only_group($section->availability) === $slot->groupid);
                $slot->sectionid = (int) array_key_first($own);
            }
            $slot->gradebook = $slot->groupid ? (int) ($gradebooks[$slot->groupid] ?? 0) : 0;
            $slot->addsection = !$slot->sectionid && !empty($CFG->enableavailability);
            $slot->addgradebook = !$slot->gradebook && $module && ($slot->sectionid || $slot->addsection);
        }
        if ($plan->slots && empty($CFG->enableavailability)) {
            $plan->leftout[] = transcript_course_people::left_out(
                get_string('tcourse_sections', 'local_meetinghouse_transcript'),
                'availabilityoff'
            );
        }
        if ($plan->slots && !$module) {
            $plan->leftout[] = self::not_installed(self::GRADEBOOK);
        }
    }

    /**
     * The group a restriction opens to, when it is that group's alone.
     *
     * @param string|null $availability
     * @return int 0 when it is anything else
     */
    private static function only_group(?string $availability): int {
        $tree = json_decode((string) $availability);
        $alone = ($tree->op ?? '') === '&' && count($tree->c ?? []) === 1 && ($tree->c[0]->type ?? '') === 'group';
        return $alone ? (int) ($tree->c[0]->id ?? 0) : 0;
    }

    /**
     * Students who sit in a class of the program without being on its cohort's list, so that the program's register
     * does not list them. Another school's students are not named.
     *
     * @param int $cohortid
     * @param int[] $classgroupids
     * @return string[] user id => name
     */
    public static function strangers(int $cohortid, array $classgroupids): array {
        global $DB;

        if (!$classgroupids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($classgroupids, SQL_PARAMS_NAMED, 'str');
        [$scope, $scopeparams] = school_scope::user_in_sql('gm.userid', 'sts');
        $ids = $DB->get_fieldset_sql(
            "SELECT DISTINCT gm.userid
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
               JOIN {context} ctx ON ctx.contextlevel = :level AND ctx.instanceid = g.courseid
               JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = gm.userid
               JOIN {role} r ON r.id = ra.roleid AND r.archetype = 'student'
              WHERE gm.groupid $in
                AND NOT EXISTS (SELECT 1 FROM {cohort_members} cm WHERE cm.userid = gm.userid AND cm.cohortid = :cohort)"
                . ($scope === '' ? '' : " AND $scope"),
            $params + $scopeparams + ['level' => CONTEXT_COURSE, 'cohort' => $cohortid]
        );
        return transcript_course_people::names($ids);
    }

    /**
     * What a new course is made with: what was asked for, and for the rest what the program itself says.
     *
     * @param stdClass $cohort
     * @param stdClass[] $classes
     * @param stdClass|null $asked {coursename, categoryid, startdate, enddate, days (day => 1), sessions_per_day,
     *     session_1_start, session_1_end and so on}; any of them may be missing
     * @return stdClass the same, complete, with cohortid
     */
    private static function settings(stdClass $cohort, array $classes, ?stdClass $asked): stdClass {
        global $DB;

        $settings = (object) ['cohortid' => (int) $cohort->id,
            'days' => array_fill_keys(\local_meetinghouse_core\teaching_week::days(), 1),
            'coursename' => get_string('setup_hub_course_name', 'local_meetinghouse_transcript', $cohort->name)];
        $program = $DB->get_manager()->table_exists('local_meetinghouse_hub_programs')
            ? $DB->get_record('local_meetinghouse_hub_programs', ['cohortid' => $cohort->id], '*', IGNORE_MULTIPLE) : false;
        $settings->startdate = (int) ($program->startdate ?? 0) ?: min(array_column($classes, 'start') ?: [time()]);
        $settings->enddate = (int) ($program->enddate ?? 0) ?: max(array_column($classes, 'end') ?: [0]);
        if ($settings->enddate <= $settings->startdate) {
            $settings->enddate = schedule_day::plus_days((int) $settings->startdate, 270);
        }

        $categories = school_scope::course_categories();
        $level = $classes ? (int) $DB->get_field('course', 'category', ['id' => reset($classes)->courseid]) : 0;
        $settings->categoryid = isset($categories[$level]) ? $level : (int) array_key_first($categories);

        $times = array_map(static fn($slot) => [$slot->starttime, $slot->endtime], array_values(self::longest_shift($classes)));
        $times = $times ?: array_slice(setup_helper::SESSION_TIMES, 0, 3);
        foreach ($times as $i => [$start, $end]) {
            $settings->{'session_' . ($i + 1) . '_start'} = $start;
            $settings->{'session_' . ($i + 1) . '_end'} = $end;
        }
        $settings->sessions_per_day = count($times);
        foreach ((array) $asked as $name => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $settings->$name = $value;
            }
        }
        return $settings;
    }

    /**
     * The timeslots of the program's shift with the most of them.
     *
     * @param stdClass[] $classes by class group id
     * @return stdClass[] {starttime, endtime}
     */
    private static function longest_shift(array $classes): array {
        global $DB;

        if (!$classes || !$DB->get_manager()->table_exists('local_meetinghouse_hub_timeslots')) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($classes));
        $shiftid = (int) $DB->get_field_sql(
            "SELECT ts.shiftid
               FROM {local_meetinghouse_hub_timeslots} ts
              WHERE ts.shiftid IN (SELECT cl.shiftid FROM {local_meetinghouse_hub_classes} cl WHERE cl.groupid $in)
           GROUP BY ts.shiftid
           ORDER BY COUNT(ts.id) DESC, ts.shiftid",
            $params,
            IGNORE_MULTIPLE
        );
        return $DB->get_records(
            'local_meetinghouse_hub_timeslots',
            ['shiftid' => $shiftid],
            'sortorder, id',
            'id, starttime, endtime'
        );
    }

    /**
     * The id of an activity module that is installed and switched on.
     *
     * @param string $name
     * @return int 0 when it is not
     */
    private static function module(string $name): int {
        global $DB;
        return (int) $DB->get_field('modules', 'id', ['name' => $name, 'visible' => 1]);
    }

    /**
     * An activity that a plan leaves out because the site does not have it.
     *
     * @param string $name
     * @return stdClass {name, why}
     */
    private static function not_installed(string $name): stdClass {
        return transcript_course_people::left_out(
            get_string('tcourse_' . $name, 'local_meetinghouse_transcript'),
            'notinstalled'
        );
    }

    // Making it.

    /**
     * Make what a program's transcript course lacks.
     *
     * @param int $cohortid
     * @param stdClass|null $settings as for plan(); also switch (class group id => first day), the classes with a
     *     register of their own that a person chose to put on the program's from that day
     * @param bool $alone Nobody asked for it: a program that has no transcript course gets none, and one
     *     that has lost its register or its place for surveys keeps without
     * @return stdClass what plan() said before the run, with courseid, and errors (list of strings)
     */
    public static function build(int $cohortid, ?stdClass $settings = null, bool $alone = false): stdClass {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_meetinghouse_transcript')->get_lock('tcourse_' . $cohortid, 20);
        if (!$lock) {
            throw new \moodle_exception('tcourse_err_busy', 'local_meetinghouse_transcript');
        }
        self::$building = true;
        try {
            program_classes::reset();
            $plan = self::plan($cohortid, $settings);
            $plan->errors = [];
            if ($alone && !$plan->bound) {
                return $plan;
            }
            if (!$plan->courseid) {
                $made = setup_helper::create_cohort_hub($plan->settings);
                if ($made->error !== '') {
                    $plan->errors[] = $made->error;
                }
                if (!$made->success) {
                    return $plan;
                }
                $plan->courseid = (int) $made->courseid;
            } else if (!$alone) {
                self::repair_course($plan);
            }
            if (!$DB->record_exists(transcript_course::COURSES, ['cohortid' => $cohortid])) {
                $DB->insert_record(transcript_course::COURSES, (object) ['cohortid' => $cohortid, 'courseid' => $plan->courseid,
                    'timecreated' => time()]);
            }
            if ($plan->survey && !$alone) {
                self::add_survey_section($plan);
            }
            foreach ($plan->slots as $slot) {
                self::add_class($plan, $slot);
            }
            foreach (self::missing_rights($plan->courseid, $plan->slots) as [$roleid, $context, $right, $permission]) {
                role_change_permission($roleid, $context, $right, $permission);
            }
            if (!$alone) {
                self::enrol_cohort($plan->courseid);
            }
            $people = transcript_course_people::plan($cohortid, $plan->courseid, $plan->slots, false);
            transcript_course_people::apply($plan->courseid, $plan->slots, $people);
            self::put_on_register($plan, $alone ? [] : (array) ($settings->switch ?? []));
            return $plan;
        } finally {
            self::$building = false;
            program_classes::reset();
            $lock->release();
        }
    }

    /**
     * Give classes their days on the program's register: those that have no other, and those a person chose.
     *
     * @param stdClass $plan
     * @param int[] $switch class group id => first day there
     */
    private static function put_on_register(stdClass $plan, array $switch): void {
        if (!class_exists(self::REGISTER)) {
            return;
        }
        foreach ($plan->slots as $slot) {
            // Those just linked too: a class made since may have got a register before it had students.
            foreach (array_unique(array_merge($slot->join, $plan->bound ? $slot->links : [])) as $classgroupid) {
                (self::REGISTER)::join_program($classgroupid);
            }
            foreach (array_intersect_key($switch, array_flip($slot->own)) as $classgroupid => $day) {
                $done = (self::REGISTER)::switch_to_shared($classgroupid, (int) $day);
                if (!$done->done && $done->reason !== 'already') {
                    $plan->errors[] = $slot->name . ': ' . $done->message;
                }
            }
        }
    }

    /**
     * Give a course that is there what it lacks as a whole: the cohort sync and the register.
     *
     * @param stdClass $plan
     */
    private static function repair_course(stdClass $plan): void {
        global $DB;

        $course = get_course($plan->courseid);
        $cohort = $DB->get_record('cohort', ['id' => $plan->cohortid], '*', MUST_EXIST);
        if ($plan->sync && enrol_get_plugin('cohort')) {
            enrol_get_plugin('cohort')->add_instance($course, ['customint1' => $cohort->id,
                'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'])]);
        }
        if ($plan->register) {
            $classes = program_classes::of([$plan->cohortid])[$plan->cohortid];
            try {
                setup_helper::add_attendance_activity($course, self::settings($cohort, $classes, null), $cohort);
            } catch (\Throwable $e) {
                $plan->errors[] = get_string('tcourse_err_register', 'local_meetinghouse_transcript', $e->getMessage());
            }
        }
    }

    /**
     * Enroll the members of the cohort who are not in the course yet; Moodle's own sync does it, hourly.
     *
     * @param int $courseid
     */
    private static function enrol_cohort(int $courseid): void {
        global $CFG;
        if (enrol_is_enabled('cohort')) {
            require_once($CFG->dirroot . '/enrol/cohort/locallib.php');
            enrol_cohort_sync(new \null_progress_trace(), $courseid);
        }
    }

    /**
     * Make the section for surveys about teachers, or take the empty one a new course starts with.
     *
     * @param stdClass $plan
     */
    private static function add_survey_section(stdClass $plan): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $section = $DB->get_record('course_sections', ['course' => $plan->courseid, 'section' => 1]);
        if (!$section || (string) $section->name . $section->summary . $section->sequence . $section->availability !== '') {
            $section = course_create_section($plan->courseid);
        }
        course_update_section($plan->courseid, $section, [
            'name' => get_string('tcourse_survey', 'local_meetinghouse_transcript'),
            'summary' => get_string('tcourse_survey_summary', 'local_meetinghouse_transcript'),
            'summaryformat' => FORMAT_HTML,
        ]);
        $DB->set_field(transcript_course::COURSES, 'surveysectionid', $section->id, ['cohortid' => $plan->cohortid]);
    }

    /**
     * Give a class its group, its section and its gradebook, whichever is missing.
     *
     * @param stdClass $plan
     * @param stdClass $slot groupid, sectionid and gradebook are filled in
     */
    private static function add_class(stdClass $plan, stdClass $slot): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');
        require_once($CFG->dirroot . '/course/lib.php');

        if (!$slot->groupid) {
            $slot->groupid = (int) groups_create_group((object) ['courseid' => $plan->courseid, 'name' => $slot->name]);
        } else if ($slot->oldname !== '') {
            $group = groups_get_group($slot->groupid, '*', MUST_EXIST);
            $group->name = $slot->name;
            groups_update_group($group);
        }
        foreach ($slot->links as $classgroupid) {
            transcript_course::link($plan->courseid, $plan->cohortid, $slot->groupid, $classgroupid);
        }
        $restriction = json_encode(\core_availability\tree::get_root_json(
            [\availability_group\condition::get_json($slot->groupid)],
            \core_availability\tree::OP_AND,
            false
        ));
        if ($slot->addsection) {
            $section = course_create_section($plan->courseid);
            course_update_section($plan->courseid, $section, ['name' => $slot->name, 'availability' => $restriction]);
            $slot->sectionid = (int) $section->id;
        } else if ($slot->oldname !== '' && $slot->sectionid) {
            $section = $DB->get_record('course_sections', ['id' => $slot->sectionid]);
            if ((string) $section->name === $slot->oldname) {
                course_update_section($plan->courseid, $section, ['name' => $slot->name]);
            }
        }
        $row = $DB->get_record(transcript_course::GROUPS, ['groupid' => $slot->groupid]);
        if (!$row) {
            $DB->insert_record(transcript_course::GROUPS, (object) ['courseid' => $plan->courseid, 'groupid' => $slot->groupid,
                'sectionid' => $slot->sectionid]);
        } else if ((int) $row->sectionid !== $slot->sectionid) {
            $DB->set_field(transcript_course::GROUPS, 'sectionid', $slot->sectionid, ['id' => $row->id]);
        }
        if ($slot->addgradebook) {
            try {
                $slot->gradebook = self::add_gradebook($plan, $slot, $restriction);
            } catch (\Throwable $e) {
                $plan->errors[] = get_string('tcourse_err_gradebook', 'local_meetinghouse_transcript', (object) [
                    'class' => $slot->name, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Add a class's gradebook to its section.
     *
     * It carries the restriction of its own too, so that a section opened by mistake
     * still shows nobody the gradebook of another class.
     *
     * @param stdClass $plan
     * @param stdClass $slot
     * @param string $restriction
     * @return int course module id
     */
    private static function add_gradebook(stdClass $plan, stdClass $slot, string $restriction): int {
        global $DB;
        return setup_helper::add_activity((object) [
            'modulename' => self::GRADEBOOK,
            'module' => self::module(self::GRADEBOOK),
            'section' => (int) $DB->get_field('course_sections', 'section', ['id' => $slot->sectionid], MUST_EXIST),
            'visible' => 1,
            'cmidnumber' => '',
            'name' => get_string('tcourse_' . self::GRADEBOOK, 'local_meetinghouse_transcript'),
            'intro' => '',
            'introformat' => FORMAT_HTML,
            'groupid' => $slot->groupid,
            'cohortid' => $plan->cohortid,
            'availability' => $restriction,
        ], get_course($plan->courseid));
    }

    /**
     * The rights a transcript course still has to set.
     *
     * Whoever teaches may not change, hide or move a class's section, its gradebook or the register. The teacher
     * of a class sees the sections of their own classes only, and the program coordinator sees them all.
     *
     * @param int $courseid
     * @param stdClass[] $slots
     * @return array[] list of [role id, context, capability, permission]
     */
    private static function missing_rights(int $courseid, array $slots): array {
        global $DB;

        $context = \context_course::instance($courseid);
        $teaching = array_keys(get_archetype_roles('editingteacher') + get_archetype_roles('teacher'));
        $wanted = [];
        foreach ($teaching as $roleid) {
            foreach (self::COURSE_RIGHTS as $right) {
                $wanted[] = [$roleid, $context, $right, CAP_PREVENT];
            }
        }
        $wanted[] = [transcript_course_people::teaching_role(), $context, self::SEE_ALL, CAP_PREVENT];
        $coordinator = (int) $DB->get_field('role', 'id', ['shortname' => 'pm_coordinator']);
        if ($coordinator) {
            $wanted[] = [$coordinator, $context, self::SEE_ALL, CAP_ALLOW];
        }
        $cmids = array_filter(array_column($slots, 'gradebook'));
        $cmids = array_merge($cmids, $DB->get_fieldset_sql(
            "SELECT cm.id
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
               JOIN {mhattendance} a ON a.id = cm.instance AND (a.groupid = 0 OR a.groupid IS NULL)
              WHERE cm.course = ? AND cm.deletioninprogress = 0",
            [$courseid]
        ));
        foreach ($cmids as $cmid) {
            foreach ($teaching as $roleid) {
                foreach (self::ACTIVITY_RIGHTS as $right) {
                    $wanted[] = [$roleid, \context_module::instance($cmid), $right, CAP_PREVENT];
                }
            }
        }

        // A prohibition anywhere above stands whatever is set here, and the lowest setting wins over the rest.
        $contextids = $context->get_parent_context_ids(true);
        foreach ($wanted as $want) {
            $contextids[] = $want[1]->id;
        }
        [$in, $params] = $DB->get_in_or_equal(array_unique($contextids));
        [$rin, $rparams] = $DB->get_in_or_equal(array_merge(self::COURSE_RIGHTS, self::ACTIVITY_RIGHTS, [self::SEE_ALL]));
        $set = [];
        $rows = $DB->get_recordset_select('role_capabilities', "contextid $in AND capability $rin", array_merge($params, $rparams));
        foreach ($rows as $row) {
            $set[$row->roleid][$row->capability][$row->contextid] = (int) $row->permission;
        }
        $rows->close();
        return array_values(array_filter($wanted, static function (array $want) use ($set): bool {
            [$roleid, $at, $right, $permission] = $want;
            $path = $at->get_parent_context_ids(true);
            $held = array_intersect_key($set[$roleid][$right] ?? [], array_flip($path));
            $lowest = null;
            foreach ($path as $contextid) {
                $lowest ??= $held[$contextid] ?? null;
            }
            // A right a role has nowhere needs no denial, and Moodle writes none.
            return ($lowest ?? CAP_PREVENT) !== $permission && !in_array(CAP_PROHIBIT, $held, true);
        }));
    }

    // Keeping it right.

    /**
     * Put one person where they belong in a program's transcript course, or everybody.
     *
     * Only classes that have their group take part; build() gives a new class its own.
     *
     * @param int $cohortid
     * @param int $userid 0 for everybody
     */
    public static function sync_people(int $cohortid, int $userid = 0): void {
        $courseid = transcript_course::id_for_cohort($cohortid);
        if (!$courseid) {
            return;
        }
        $classes = program_classes::of([$cohortid])[$cohortid];
        $slots = [];
        $links = array_intersect_key(transcript_course::links($cohortid), $classes);
        $waiting = array_filter(
            array_diff_key($classes, $links),
            static fn($class) => !$class->over && $class->courseid !== $courseid
        );
        if ($userid && $waiting && self::sits_in(array_keys($waiting), $userid)) {
            // Their class has no group here yet. The task that makes it puts them in; until then they are nobody's
            // former student.
            return;
        }
        foreach ($links as $classgroupid => $groupid) {
            $slots[$groupid] ??= (object) ['groupid' => $groupid, 'classes' => []];
            $slots[$groupid]->classes[$classgroupid] = $classes[$classgroupid];
        }
        $plan = transcript_course_people::plan($cohortid, $courseid, $slots, false, $userid);
        transcript_course_people::apply($courseid, $slots, $plan);
    }

    /**
     * Whether somebody is in one of these classes.
     *
     * @param int[] $classgroupids
     * @param int $userid
     * @return bool
     */
    private static function sits_in(array $classgroupids, int $userid): bool {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal($classgroupids);
        return $DB->record_exists_select('groups_members', "groupid $in AND userid = ?", array_merge($params, [$userid]));
    }

    /**
     * A promotion or a return of somebody is on record now.
     *
     * Which class they have left, and which they came back to, is read from that record. It is written after
     * the places and the roles, so what the course made of those on the way is not the last word.
     *
     * @param int $userid
     */
    public static function move_recorded(int $userid): void {
        global $DB;

        if (self::$building || !self::any()) {
            return;
        }
        $cohortids = $DB->get_fieldset_sql(
            "SELECT tc.cohortid
               FROM {" . transcript_course::COURSES . "} tc
               JOIN {cohort_members} cm ON cm.cohortid = tc.cohortid
              WHERE cm.userid = ?",
            [$userid]
        );
        foreach ($cohortids as $cohortid) {
            self::sync_people((int) $cohortid, $userid);
        }
    }

    /**
     * A group is deleted. Was it one of a transcript course, its class has none there until the course is laid
     * out again, and nobody can mark it: that is done at once and not at night.
     *
     * @param int $groupid
     */
    public static function group_deleted(int $groupid): void {
        global $DB;

        $cohortids = $DB->get_fieldset_select(self::LINKS, 'DISTINCT cohortid', 'groupid = ?', [$groupid]);
        transcript_course::forget_group($groupid);
        foreach ($cohortids as $cohortid) {
            self::lay_out_soon((int) $cohortid);
        }
    }

    /**
     * Have a program's transcript course laid out by the next run of cron.
     *
     * @param int $cohortid
     */
    private static function lay_out_soon(int $cohortid): void {
        $task = new task\refresh_transcript_course();
        $task->set_custom_data(['cohortid' => $cohortid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * The place of somebody in a class has changed, or a class has: bring the transcript course along.
     *
     * People are put right at once. A class the course does not have yet is laid out by a task a moment
     * later, since making a section in the middle of a list of students being placed would hold them all up.
     *
     * @param int $classgroupid
     * @param int $userid 0 when it is the class that has changed
     * @param bool $gone Whether the person has just been taken out of the class
     */
    public static function class_changed(int $classgroupid, int $userid = 0, bool $gone = false): void {
        global $DB;

        if (self::$building || !$classgroupid || !self::any()) {
            return;
        }
        if (!$userid) {
            program_classes::reset();
        }
        $cohortids = $DB->get_fieldset_select(self::LINKS, 'cohortid', 'classgroupid = ?', [$classgroupid]);
        foreach ($cohortids as $cohortid) {
            // A move takes a student out before it puts them in. One who stays out is for the nightly run.
            if (!$gone || !self::between_classes((int) $cohortid, $userid)) {
                self::sync_people((int) $cohortid, $userid);
            }
        }
        if ($cohortids) {
            return;
        }
        foreach (self::programs_without($classgroupid) as $cohortid) {
            self::lay_out_soon((int) $cohortid);
        }
    }

    /**
     * Somebody's enrollment or role in a course has changed.
     *
     * @param int $courseid
     * @param int $userid
     */
    public static function person_changed(int $courseid, int $userid): void {
        global $DB;

        if (self::$building || !self::any()) {
            return;
        }
        $cohortids = $DB->get_fieldset_sql(
            "SELECT DISTINCT l.cohortid
               FROM {" . self::LINKS . "} l
               JOIN {groups} g ON g.id = l.classgroupid
               JOIN {groups_members} gm ON gm.groupid = g.id
              WHERE g.courseid = ? AND gm.userid = ?",
            [$courseid, $userid]
        );
        foreach ($cohortids as $cohortid) {
            self::sync_people((int) $cohortid, $userid);
        }
    }

    /**
     * Somebody has just been enrolled in a course: a transcript course gives them their group.
     *
     * @param int $courseid
     * @param int $userid
     */
    public static function person_enrolled(int $courseid, int $userid): void {
        if (self::$building || !self::any()) {
            return;
        }
        foreach (transcript_course::cohorts_for_courses([$courseid]) as $cohortid) {
            self::sync_people($cohortid, $userid);
        }
    }

    /**
     * Whether any program has a transcript course. Asked at every change of a group on the site.
     *
     * @return bool
     */
    private static function any(): bool {
        global $DB;
        static $any = false;
        return $any = $any || $DB->record_exists(transcript_course::COURSES, []);
    }

    /**
     * Whether a student of the program is in none of its classes at this moment.
     *
     * @param int $cohortid
     * @param int $userid
     * @return bool
     */
    private static function between_classes(int $cohortid, int $userid): bool {
        global $DB;
        return $DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid]) && !$DB->record_exists_sql(
            "SELECT 1
               FROM {" . self::LINKS . "} l
               JOIN {groups_members} gm ON gm.groupid = l.classgroupid
              WHERE l.cohortid = ? AND gm.userid = ?",
            [$cohortid, $userid]
        );
    }

    /**
     * The programs with a transcript course that may have to lay out this group as a class: it is a class of the
     * hub, or has a register or an exam scheme, and holds somebody of the program.
     *
     * @param int $groupid
     * @return int[] cohort ids
     */
    private static function programs_without(int $groupid): array {
        global $DB;

        $hub = $DB->get_manager()->table_exists('local_meetinghouse_hub_classes')
            ? 'EXISTS (SELECT 1 FROM {local_meetinghouse_hub_classes} cl WHERE cl.groupid = gm.groupid) OR' : '';
        return $DB->get_fieldset_sql(
            "SELECT DISTINCT tc.cohortid
               FROM {" . transcript_course::COURSES . "} tc
               JOIN {cohort_members} cm ON cm.cohortid = tc.cohortid
               JOIN {groups_members} gm ON gm.userid = cm.userid
              WHERE gm.groupid = :groupid
                AND ($hub EXISTS (SELECT 1 FROM {mhattendance} a WHERE a.groupid = gm.groupid)
                     OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                                 WHERE sg.groupid = gm.groupid))
                AND " . transcript_course::not_record_group_sql('gm.groupid'),
            ['groupid' => $groupid]
        );
    }
}
