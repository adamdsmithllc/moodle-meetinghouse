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
 * Bringing a student back.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\extexam\catalog;
use local_meetinghouse_transcript\extexam\placement_check;
use local_meetinghouse_transcript\extexam\register;
use local_meetinghouse_transcript\extexam\verification;
use moodle_exception;
use stdClass;

/**
 * Bringing a student back.
 *
 * Three routes, each kept as one row of the returns table, which only grows:
 *  - resume: where they left off. Back into the same running program, in the
 *    class their classmates have reached, or into a later one.
 *  - retest: a later program, placed by one extra sitting of the placement
 *    test. The row waits until staff give the student a class.
 *  - score: a later program, placed by a recent result in the English exams
 *    register.
 *
 * Nothing of the earlier program is unenrolled, taken out of a group,
 * suspended, deleted or overwritten, because its results are read through
 * those rows. A student who still sat in an older running program is given the
 * former-student role there, as Promote gives it.
 */
class return_engine {
    /** The table the returns are kept in. */
    public const TABLE = 'local_meetinghouse_transcript_returns';

    /** The right that dismisses a student also brings one back. */
    public const CAPABILITY = 'local/meetinghouse_transcript:dismissstudent';

    /** Where they left off: the same program, or a later one. */
    public const ROUTE_RESUME = 'resume';
    /** A later program, placed by a new placement test. */
    public const ROUTE_RETEST = 'retest';
    /** A later program, placed by an outside score. */
    public const ROUTE_SCORE = 'score';

    /** Dismissed, and the dismissal still open. */
    public const DISMISSED = 'dismissed';
    /** Has left every class they had. */
    public const LEFT = 'left';
    /** Sits in a class. */
    public const CURRENT = 'current';
    /** On the cohort's list, and never placed in a class. */
    public const NOTPLACED = 'notplaced';

    /** The preference Suspend cohort leaves on an account; the block that sets it may be absent. */
    private const SUSPENDED_BY_COHORT = 'block_meetinghouse_admin_suspendedbycohort';

    // Who may act, and where.

    /**
     * Whether the current user may bring students back in this program: one
     * of their school's, and for a coordinator one they are mapped to, as on
     * the dismissals page.
     *
     * @param int $cohortid
     * @return bool
     */
    public static function in_scope(int $cohortid): bool {
        global $DB, $USER;

        $context = \context_system::instance();
        if (!has_capability(self::CAPABILITY, $context) || !school_scope::can_see_cohort($cohortid)) {
            return false;
        }
        return has_capability('local/meetinghouse_transcript:viewall', $context) || $DB->record_exists(
            'local_meetinghouse_transcript_cohort_coords',
            ['cohortid' => $cohortid, 'userid' => (int) $USER->id]
        );
    }

    /**
     * Students the current user may look up here, by name or ID number.
     *
     * @param string $query
     * @return stdClass[] user records with name fields and idnumber
     */
    public static function search(string $query): array {
        global $DB;

        $cohortids = array_filter(array_map('intval', array_keys(school_scope::cohorts('id, name'))), [self::class, 'in_scope']);
        $programs = array_keys(program_classes::ends($cohortids));
        if (!$programs) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($programs, SQL_PARAMS_NAMED, 'rs');
        $like = '%' . $DB->sql_like_escape($query) . '%';
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        return $DB->get_records_sql(
            "SELECT u.id, u.idnumber, $namefields
               FROM {user} u
              WHERE u.deleted = 0
                AND EXISTS (SELECT 1 FROM {cohort_members} cm WHERE cm.userid = u.id AND cm.cohortid $in)
                AND (" . $DB->sql_like($DB->sql_concat('u.firstname', "' '", 'u.lastname'), ':qname', false) . "
                     OR " . $DB->sql_like('u.idnumber', ':qid', false) . ")
           ORDER BY u.firstname, u.lastname, u.id",
            $params + ['qname' => $like, 'qid' => $like],
            0,
            50
        );
    }

    /**
     * The student, if the current user may act on them: a member of a program in scope.
     *
     * @param int $userid
     * @return stdClass
     * @throws moodle_exception the same for a student of another school and for no such user
     */
    public static function require_student(int $userid): stdClass {
        global $DB;

        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0]);
        if (!$user || !self::standing($userid)) {
            throw self::refusal('nostudent');
        }
        return $user;
    }

    // Where the student stands.

    /**
     * The student's standing in each of their programs, whoever is asking.
     *
     * @param int $userid
     * @return stdClass[] cohort id => {cohortid, name, status, ended (timestamp or null), dismissal (row or null),
     *     classes (the classes they sit or sat in), last (the class joined last, or null)}, oldest program first;
     *     a class carries former, whether they have left its course
     */
    private static function programs_of(int $userid): array {
        global $DB;

        $cohorts = $DB->get_records_sql(
            "SELECT c.id, c.name
               FROM {cohort_members} cm
               JOIN {cohort} c ON c.id = cm.cohortid
              WHERE cm.userid = :userid
           ORDER BY c.timecreated, c.id",
            ['userid' => $userid]
        );
        $ends = program_classes::ends(array_keys($cohorts));
        $programs = program_classes::of(array_keys($ends));
        $joined = $DB->get_records_menu('groups_members', ['userid' => $userid], '', 'groupid, timeadded');
        $former = [];
        $out = [];
        foreach (array_intersect_key($cohorts, $ends) as $cohortid => $cohort) {
            $classes = [];
            foreach (array_intersect_key($programs[$cohortid], $joined) as $groupid => $class) {
                $former[$class->courseid] ??= (bool) student_status::former_in_course($class->courseid, [$userid]);
                $classes[$groupid] = clone $class;
                $classes[$groupid]->former = $former[$class->courseid];
                $classes[$groupid]->joined = (int) $joined[$groupid];
            }
            uasort($classes, static fn($a, $b) => [$a->joined, $a->start, $a->groupid] <=> [$b->joined, $b->start, $b->groupid]);
            $dismissal = dismissal_engine::get_active($userid, $cohortid);
            if ($dismissal) {
                $status = self::DISMISSED;
            } else if (!$classes) {
                $status = self::NOTPLACED;
            } else {
                $status = array_filter($classes, static fn($class) => !$class->former) ? self::CURRENT : self::LEFT;
            }
            $out[$cohortid] = (object) ['cohortid' => (int) $cohortid, 'name' => format_string($cohort->name),
                'status' => $status, 'ended' => $ends[$cohortid], 'dismissal' => $dismissal, 'classes' => $classes,
                'last' => $classes ? end($classes) : null];
        }
        return $out;
    }

    /**
     * The student's standing in the programs the current user may act on.
     *
     * @param int $userid
     * @return stdClass[] as programs_of()
     */
    public static function standing(int $userid): array {
        return array_filter(self::programs_of($userid), [self::class, 'in_scope'], ARRAY_FILTER_USE_KEY);
    }

    /**
     * When the student left a program, as far as it is on record: the
     * dismissal, or the move out of the last class.
     *
     * @param int $userid
     * @param stdClass $program from standing()
     * @return int 0 when nothing says
     */
    public static function left_at(int $userid, stdClass $program): int {
        global $DB;

        if ($program->dismissal) {
            return (int) $program->dismissal->timedismissed;
        }
        return $program->status !== self::LEFT ? 0 : (int) $DB->get_field_select(
            'local_meetinghouse_transcript_promotions',
            'MAX(timepromoted)',
            "userid = ? AND sourcegroupid = ? AND sourceaction <> 'move'",
            [$userid, $program->last->groupid]
        );
    }

    /**
     * The exam total and the absence a student has in the last class of a program.
     *
     * @param int $userid
     * @param stdClass $program from standing()
     * @return array [exam total or null, absence percentage or null]
     */
    public static function figures(int $userid, stdClass $program): array {
        global $DB;

        if (!$program->last) {
            return [null, null];
        }
        $schemeid = (int) $DB->get_field_sql(
            "SELECT s.id
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
              WHERE s.cohortid = :cohortid AND sg.groupid = :groupid
           ORDER BY s.id DESC",
            ['cohortid' => $program->cohortid, 'groupid' => $program->last->groupid],
            IGNORE_MULTIPLE
        );
        $register = $program->last->registerid
            ? \mod_mhattendance\api::get_attendance_summary($program->last->registerid, $userid) : null;
        return [$schemeid ? exam_scheme_engine::compute_total($schemeid, $userid) : null,
            $register && $register->total_recorded ? $register->absent_pct : null];
    }

    /**
     * The class a student's class has become: where more than half of the
     * classmates still in the program now sit, course after course.
     *
     * Read from the classmates and not from the class's name, which a school
     * may change with each level.
     *
     * @param stdClass $class from programs_of()
     * @param int $userid the student, who does not count
     * @return stdClass the class now; the same one when it has not moved on
     */
    public static function class_now(stdClass $class, int $userid): stdClass {
        global $DB;

        $program = program_classes::of([$class->cohortid])[$class->cohortid];
        $seen = [];
        while (!isset($seen[$class->groupid])) {
            $seen[$class->groupid] = true;
            // Promote can take a classmate out of the old group; its log still names them.
            $promoted = $DB->get_records_select(
                'local_meetinghouse_transcript_promotions',
                "sourcegroupid = :groupid AND sourceaction <> 'move'",
                ['groupid' => $class->groupid],
                '',
                'id, userid, destgroupid'
            );
            $mates = array_merge(
                $DB->get_fieldset_select('groups_members', 'userid', 'groupid = ?', [$class->groupid]),
                array_column($promoted, 'userid')
            );
            $mates = array_diff(array_unique(array_map('intval', $mates)), [$userid]);
            $mates = array_diff($mates, array_keys(student_status::dismissed($mates, $class->cohortid)));
            $later = array_filter($program, static fn($other) => $other->courseid !== $class->courseid
                && ($other->step > $class->step || in_array($other->groupid, array_column($promoted, 'destgroupid'))));
            if (!$mates || !$later) {
                break;
            }
            // The class's teachers sit in its group too, and often in the next one.
            [$in, $params] = $DB->get_in_or_equal($mates, SQL_PARAMS_NAMED, 'cna');
            $staff = $DB->get_fieldset_sql(
                "SELECT DISTINCT ra.userid
                   FROM {role_assignments} ra
                   JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
                   JOIN {role} r ON r.id = ra.roleid
                  WHERE ctx.instanceid = :courseid AND ra.userid $in
                    AND r.archetype IN ('teacher', 'editingteacher', 'manager')",
                $params + ['level' => CONTEXT_COURSE, 'courseid' => $class->courseid]
            );
            $mates = array_diff($mates, array_map('intval', $staff));
            if (!$mates) {
                break;
            }
            [$uin, $uparams] = $DB->get_in_or_equal($mates, SQL_PARAMS_NAMED, 'cnu');
            [$gin, $gparams] = $DB->get_in_or_equal(array_keys($later), SQL_PARAMS_NAMED, 'cng');
            $sizes = $DB->get_records_sql_menu(
                "SELECT groupid, COUNT(DISTINCT userid)
                   FROM {groups_members}
                  WHERE groupid $gin AND userid $uin
               GROUP BY groupid",
                $uparams + $gparams
            );
            arsort($sizes);
            $next = array_key_first($sizes);
            if ($next === null || $sizes[$next] * 2 <= count($mates)) {
                break;
            }
            $class = $program[$next];
        }
        return $class;
    }

    // Back into the same program.

    /**
     * What going back into the same program will do.
     *
     * In a program that has ended the dismissal is reversed and nothing else:
     * there is no class to go back to.
     *
     * @param int $userid
     * @param int $cohortid
     * @return stdClass {blocked ('' or the reason), program, held (the class they had), class (where it is now, null
     *     when none is to be joined), missed (exam names), reactivate (bool)}
     */
    public static function plan_resume(int $userid, int $cohortid): stdClass {
        $program = self::in_scope($cohortid) ? (self::programs_of($userid)[$cohortid] ?? null) : null;
        $plan = (object) ['blocked' => '', 'program' => $program, 'held' => $program->last ?? null, 'class' => null,
            'missed' => [], 'reactivate' => false];
        if (!$program) {
            $plan->blocked = 'notprogram';
        } else if (!in_array($program->status, [self::DISMISSED, self::LEFT], true)) {
            $plan->blocked = 'notgone';
        } else if ($program->ended !== null) {
            $plan->blocked = $program->status === self::DISMISSED ? '' : 'ended';
        } else {
            $class = $plan->held ? self::class_now($plan->held, $userid) : null;
            if ($class && !$class->over) {
                $plan->class = $class;
                $plan->missed = self::missed_exams($userid, $program, $class);
                if ($class->courseid !== $plan->held->courseid && self::must_retire($userid, $plan->held, $class)) {
                    $plan->blocked = promotion_engine::get_completed_roleid() ? '' : 'noformerrole';
                }
            } else if ($program->status === self::LEFT) {
                $plan->blocked = 'noopenclass';
            }
            [$plan->reactivate, $refused] = self::reactivation($userid);
            $plan->blocked = $plan->blocked ?: $refused;
        }
        return $plan;
    }

    /**
     * Exams of the class sat while the student was away, for which they have no mark.
     *
     * @param int $userid
     * @param stdClass $program from programs_of()
     * @param stdClass $class
     * @return string[] exam names
     */
    private static function missed_exams(int $userid, stdClass $program, stdClass $class): array {
        global $DB;

        $since = self::left_at($userid, $program);
        if (!$since) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal([$class->groupid, $program->last->groupid], SQL_PARAMS_NAMED, 'me');
        $names = $DB->get_records_sql_menu(
            "SELECT e.id, e.name
               FROM {local_meetinghouse_transcript_exams} e
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid AND s.cohortid = :cohortid
              WHERE EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_sittings} st
                             WHERE st.examid = e.id AND st.groupid $in AND st.status <> 'orphaned'
                               AND st.sittingdate >= :since AND st.sittingdate < :today)
                AND NOT EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_grades} g
                                 WHERE g.examid = e.id AND g.userid = :userid AND g.score IS NOT NULL)
           ORDER BY e.sortorder, e.id",
            $params + ['cohortid' => $program->cohortid, 'since' => schedule_day::midnight($since),
                'today' => schedule_day::today(), 'userid' => $userid]
        );
        return array_values(array_map('format_string', $names));
    }

    /**
     * Bring the student back into the same program.
     *
     * @param int $userid
     * @param int $cohortid
     * @param string $note
     * @return stdClass {id (the returns row), plan}
     */
    public static function resume(int $userid, int $cohortid, string $note = ''): stdClass {
        return self::exclusively($userid, static function () use ($userid, $cohortid, $note): stdClass {
            $plan = self::plan_resume($userid, $cohortid);
            if ($plan->blocked !== '') {
                throw self::refusal($plan->blocked);
            }
            $changes = [];
            if ($plan->program->status === self::DISMISSED) {
                dismissal_engine::undismiss($userid, $cohortid, trim($note));
            }
            if ($plan->reactivate) {
                self::reactivate($userid);
            }
            if ($plan->class) {
                $changes = self::place($userid, $plan->class);
                if ($plan->held->courseid !== $plan->class->courseid) {
                    $changes['retired'] = self::retire($userid, [$plan->held], $plan->class);
                }
            }
            $id = self::write($userid, self::ROUTE_RESUME, $cohortid, $cohortid, $plan->held, $note, $changes, [
                'dismissalid' => (int) ($plan->program->dismissal->id ?? 0),
                'reactivated' => (int) $plan->reactivate,
            ], $plan->class ?? $plan->held);
            return (object) ['id' => $id, 'plan' => $plan];
        });
    }

    // Into a later program.

    /**
     * Running programs the student can be brought into, by name: those of the
     * user's scope they are not in, or are listed in without a class.
     *
     * @param int $userid
     * @return string[] cohort id => name
     */
    public static function targets(int $userid): array {
        $cohorts = array_filter(school_scope::cohorts('id, name'), static fn($c) => self::in_scope((int) $c->id));
        $running = array_filter(program_classes::ends(array_keys($cohorts)), 'is_null') + [];
        $mine = self::programs_of($userid);
        $out = [];
        foreach (array_keys($running) as $cohortid) {
            if (!isset($mine[$cohortid]) || $mine[$cohortid]->status === self::NOTPLACED) {
                $out[$cohortid] = format_string($cohorts[$cohortid]->name);
            }
        }
        \core_collator::asort($out, \core_collator::SORT_NATURAL);
        return $out;
    }

    /**
     * What bringing the student into a later program will do and offer.
     *
     * @param int $userid
     * @param int $cohortid the later program
     * @return stdClass {blocked ('' or the reason), from (the program they come from, or null), left (the class they
     *     had there, or null), classes (the open classes to place them in), leaving (older running programs whose
     *     classes they will leave), reactivate (bool), waiting (the open retest row, or null)}
     */
    public static function plan_later(int $userid, int $cohortid): stdClass {
        $plan = (object) ['blocked' => '', 'from' => null, 'left' => null, 'classes' => [], 'leaving' => [],
            'reactivate' => false, 'waiting' => null];
        if (!self::in_scope($cohortid)) {
            $plan->blocked = 'notprogram';
            return $plan;
        }
        $ends = program_classes::ends([$cohortid]);
        $mine = self::programs_of($userid);
        $target = $mine[$cohortid] ?? null;
        if (!$ends) {
            $plan->blocked = 'notprogram';
        } else if ($ends[$cohortid] !== null) {
            $plan->blocked = 'ended';
        } else if ($target && $target->status !== self::NOTPLACED) {
            $plan->blocked = $target->status === self::CURRENT ? 'currenthere' : 'gonehere';
        }
        foreach ($mine as $id => $program) {
            if ($id === $cohortid || !$program->last) {
                continue;
            }
            if (!self::in_scope($id)) {
                // Another school's program is no concern of this one. One of their own school that
                // this user is not mapped to is for somebody who may change it.
                if ($program->ended === null && $program->status === self::CURRENT && school_scope::can_see_cohort($id)) {
                    $plan->blocked = $plan->blocked ?: 'outofscope';
                }
                continue;
            }
            if (!$plan->left || $program->last->joined >= $plan->left->joined) {
                $plan->from = $program;
                $plan->left = $program->last;
            }
            if ($program->ended === null && array_filter($program->classes, static fn($class) => !$class->former)) {
                $plan->leaving[$id] = $program;
            }
        }
        if ($plan->leaving && !promotion_engine::get_completed_roleid()) {
            $plan->blocked = $plan->blocked ?: 'noformerrole';
        }
        $plan->classes = array_filter(
            program_classes::of([$cohortid])[$cohortid],
            static fn($class) => !$class->over
        );
        $plan->waiting = self::waiting($userid, $cohortid);
        [$plan->reactivate, $refused] = self::reactivation($userid);
        $plan->blocked = $plan->blocked ?: $refused;
        return $plan;
    }

    /**
     * The classes that take a student up where they left off: the same course,
     * else a course at the same CEFR level, else, where no level is set, the
     * course at the same place in the program.
     *
     * @param stdClass[] $classes open classes of the later program
     * @param stdClass|null $left the class they had
     * @return int[] group ids
     */
    public static function same_place(array $classes, ?stdClass $left): array {
        if (!$left) {
            return [];
        }
        $tests = [static fn($class) => $class->courseid === $left->courseid];
        if ($left->level !== null && array_filter($classes, static fn($class) => $class->level !== null)) {
            $tests[] = static fn($class) => $class->level === $left->level;
        } else {
            $tests[] = static fn($class) => $class->step === $left->step;
        }
        foreach ($tests as $test) {
            if ($found = array_filter($classes, $test)) {
                return array_keys($found);
            }
        }
        return [];
    }

    /**
     * The classes that fit a level: those at the highest level not above it,
     * or the lowest ones when every class is above it.
     *
     * @param stdClass[] $classes
     * @param int|null $rank a rank on the CEFR scale (catalog::level_rank())
     * @return int[] group ids; none when no level is known
     */
    public static function at_level(array $classes, ?int $rank): array {
        $ranks = array_filter(
            array_map(static fn($class) => catalog::level_rank($class->level), $classes),
            static fn($r) => $r !== null
        );
        if ($rank === null || !$ranks) {
            return [];
        }
        $under = array_filter($ranks, static fn($r) => $r <= $rank);
        return array_keys($ranks, $under ? max($under) : min($ranks), true);
    }

    /**
     * The student's results in the English exams register that may place them:
     * taken, with a CEFR level, recent, and verified by the center or by the
     * register's verifier. A typed score nobody has checked places nobody.
     *
     * @param int $userid
     * @return stdClass[] id => register row with label, level (text) and rank, the lowest level it can stand for
     */
    public static function scores(int $userid): array {
        if (!register::is_staff() || (!is_siteadmin() && !school_scope::can_see_user($userid))) {
            return [];
        }
        $oldest = strtotime('-' . placement_check::window_months() . ' months');
        $out = [];
        foreach (register::rows_for_user($userid, 'staff') as $row) {
            if (
                $row->status !== 'taken' || !$row->cefr || !$row->testdate || (int) $row->testdate < $oldest
                    || (int) $row->testdate > time() + DAYSECS || verification::state($row) === 'none'
            ) {
                continue;
            }
            $row->label = $row->examcode === 'other' && $row->examname ? format_string($row->examname)
                : catalog::row_label($row->examcode, $row->examvariant);
            $row->level = catalog::level_text($row->cefr, $row->cefrqual);
            $row->rank = placement_check::result_range($row)[0];
            $out[(int) $row->id] = $row;
        }
        return $out;
    }

    /**
     * The CAT Quizzes a returning student can sit again: those they have sat,
     * else those of the courses the later program's members are enrolled in.
     *
     * @param int $userid
     * @param int $cohortid the later program
     * @return string[] CAT Quiz id => name, the one sat last first
     */
    public static function placement_tests(int $userid, int $cohortid): array {
        global $DB;

        $tests = $DB->get_records_sql_menu(
            "SELECT q.id, q.name
               FROM {mhcat} q
               JOIN {mhcat_attempts} a ON a.catquizid = q.id AND a.userid = :userid AND a.status = 'completed'
           GROUP BY q.id, q.name
           ORDER BY MAX(a.timefinished) DESC, q.id",
            ['userid' => $userid]
        );
        $tests = $tests ?: $DB->get_records_sql_menu(
            "SELECT q.id, q.name
               FROM {mhcat} q
              WHERE EXISTS (SELECT 1
                              FROM {enrol} e
                              JOIN {user_enrolments} ue ON ue.enrolid = e.id
                              JOIN {cohort_members} cm ON cm.userid = ue.userid AND cm.cohortid = :cohortid
                             WHERE e.courseid = q.course)
           ORDER BY q.name, q.id",
            ['cohortid' => $cohortid]
        );
        return array_map('format_string', $tests);
    }

    /**
     * Bring the student into a later running program.
     *
     * A class other than one the route suggests needs a note that says why.
     *
     * @param int $userid
     * @param int $cohortid the later program
     * @param string $route one of the ROUTE constants
     * @param stdClass $data {classid (resume and score), testid (retest), resultid (score), note}
     * @return stdClass {id (the returns row), plan, class (or null)}
     */
    public static function later(int $userid, int $cohortid, string $route, stdClass $data): stdClass {
        return self::exclusively($userid, static function () use ($userid, $cohortid, $route, $data): stdClass {
            global $CFG;
            require_once($CFG->dirroot . '/cohort/lib.php');

            $plan = self::plan_later($userid, $cohortid);
            if ($plan->blocked === '' && $plan->waiting) {
                $plan->blocked = 'alreadywaiting';
            }
            if ($plan->blocked !== '') {
                throw self::refusal($plan->blocked);
            }
            $note = trim((string) ($data->note ?? ''));
            $class = null;
            $extra = ['reactivated' => (int) $plan->reactivate];
            if ($route === self::ROUTE_RETEST) {
                $testid = (int) ($data->testid ?? 0);
                if (!isset(self::placement_tests($userid, $cohortid)[$testid])) {
                    throw self::refusal('notest');
                }
                $extra += self::grant_sitting($userid, $testid, $note);
            } else {
                $fits = self::same_place($plan->classes, $plan->left);
                $free = !$plan->left;
                if ($route === self::ROUTE_SCORE) {
                    $score = self::scores($userid)[(int) ($data->resultid ?? 0)] ?? null;
                    if (!$score) {
                        throw self::refusal('noscore');
                    }
                    $fits = self::at_level($plan->classes, $score->rank);
                    $free = false;
                    $extra += ['extexamid' => (int) $score->id, 'result' => \core_text::substr(get_string(
                        'return_result_score',
                        'local_meetinghouse_transcript',
                        (object) ['exam' => $score->label, 'score' => $score->overall === null ? '-'
                            : catalog::fmt((float) $score->overall), 'level' => $score->level,
                            'date' => register::date_from_store((int) $score->testdate)]
                    ), 0, 255)];
                } else if ($route !== self::ROUTE_RESUME) {
                    throw self::refusal('noroute');
                }
                $class = self::pick($plan->classes, (int) ($data->classid ?? 0), $fits, $free, $note);
            }

            if (!isset(self::programs_of($userid)[$cohortid])) {
                cohort_add_member($cohortid, $userid);
            }
            if ($plan->reactivate) {
                self::reactivate($userid);
            }
            $changes = [];
            if ($class) {
                $changes = self::place($userid, $class);
                $changes['retired'] = self::retire($userid, self::classes_to_leave($plan->leaving), $class);
            }
            $id = self::write(
                $userid,
                $route,
                (int) ($plan->from->cohortid ?? 0),
                $cohortid,
                $plan->left,
                $note,
                $changes,
                $extra,
                $class
            );
            return (object) ['id' => $id, 'plan' => $plan, 'class' => $class];
        });
    }

    /**
     * The class chosen, checked against what the program offers and what the route suggests.
     *
     * @param stdClass[] $classes the open classes
     * @param int $classid
     * @param int[] $fits the suggested classes
     * @param bool $free whether any class will do, as for a student with no earlier class
     * @param string $note
     * @return stdClass
     */
    private static function pick(array $classes, int $classid, array $fits, bool $free, string $note): stdClass {
        if (!isset($classes[$classid])) {
            throw self::refusal('noclass');
        }
        if (!$free && $note === '' && !in_array($classid, $fits, true)) {
            throw self::refusal('neednote');
        }
        return $classes[$classid];
    }

    // The new placement test.

    /**
     * Let the student sit the placement test once more, and see to it that they can open it.
     *
     * An unused grant is used again, so nobody ends up with two extra sittings.
     *
     * @param int $userid
     * @param int $testid CAT Quiz id
     * @param string $note
     * @return array catquizid and grantid, for the returns row
     */
    private static function grant_sitting(int $userid, int $testid, string $note): array {
        global $DB;

        $courseid = (int) $DB->get_field('mhcat', 'course', ['id' => $testid], MUST_EXIST);
        self::make_active($userid, $courseid);
        $open = $DB->get_records(
            'mhcat_grants',
            ['catquizid' => $testid, 'userid' => $userid, 'attemptid' => 0],
            'id',
            'id',
            0,
            1
        );
        $grantid = $open ? (int) array_key_first($open) : \mod_mhcat\api::grant_new_sitting(
            $testid,
            $userid,
            get_string('return_grantreason', 'local_meetinghouse_transcript') . ($note === '' ? '' : ': ' . $note)
        );
        return ['catquizid' => $testid, 'grantid' => $grantid];
    }

    /**
     * The student's return into a program that still waits for its class, or null.
     *
     * @param int $userid
     * @param int $cohortid
     * @return stdClass|null
     */
    public static function waiting(int $userid, int $cohortid): ?stdClass {
        global $DB;

        $rows = $DB->get_records(
            self::TABLE,
            ['userid' => $userid, 'tocohortid' => $cohortid, 'route' => self::ROUTE_RETEST, 'timeplaced' => 0],
            'id DESC',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * The sitting a retest return led to, once it is completed.
     *
     * Found by the grant, so an earlier sitting, or a later one on other
     * grounds, is never taken for it.
     *
     * @param stdClass $row a returns row
     * @return stdClass|null the attempt, with label (CEFR sub-level) and rank
     */
    public static function test_result(stdClass $row): ?stdClass {
        foreach (\mod_mhcat\api::get_user_attempts((int) $row->userid, (int) $row->catquizid) as $attempt) {
            if ((int) $attempt->grantid === (int) $row->grantid && $attempt->status === 'completed') {
                $attempt->label = \mod_mhcat\api::student_level($attempt);
                $attempt->rank = placement_check::placement_rank($attempt->label)[0];
                return $attempt;
            }
        }
        return null;
    }

    /**
     * What placing a waiting student will do and offer.
     *
     * @param stdClass $row a returns row
     * @return stdClass {classes, fits, result (test_result()), leaving, blocked}
     */
    public static function plan_place(stdClass $row): stdClass {
        $userid = (int) $row->userid;
        $cohortid = (int) $row->tocohortid;
        $plan = self::plan_later($userid, $cohortid);
        $plan->result = self::test_result($row);
        $plan->fits = self::at_level($plan->classes, $plan->result->rank ?? null);
        if ($plan->blocked === 'currenthere') {
            // Placed on another page meanwhile: the row takes that class.
            $here = self::programs_of($userid)[$cohortid]->classes;
            $plan->blocked = '';
            $plan->classes = array_filter($here, static fn($class) => !$class->former);
            $plan->fits = array_keys($plan->classes);
        }
        return $plan;
    }

    /**
     * Give a waiting student their class, and complete the returns row.
     *
     * @param int $returnid
     * @param int $userid the student the page is open for
     * @param int $classid
     * @param string $note needed for a class the new test does not suggest
     * @return stdClass {id, class}
     */
    public static function place_waiting(int $returnid, int $userid, int $classid, string $note = ''): stdClass {
        return self::exclusively($userid, static function () use ($returnid, $userid, $classid, $note): stdClass {
            global $DB, $USER;

            $row = $DB->get_record(self::TABLE, ['id' => $returnid, 'userid' => $userid]);
            if (!$row || !self::in_scope((int) $row->tocohortid)) {
                throw self::refusal('nostudent');
            }
            if ($row->route !== self::ROUTE_RETEST || (int) $row->timeplaced > 0) {
                throw self::refusal('notwaiting');
            }
            $plan = self::plan_place($row);
            if ($plan->blocked !== '') {
                throw self::refusal($plan->blocked);
            }
            $class = self::pick($plan->classes, $classid, $plan->fits, false, trim($note));
            $changes = self::place($userid, $class);
            $changes['retired'] = self::retire($userid, self::classes_to_leave($plan->leaving), $class);
            $DB->update_record(self::TABLE, (object) ['id' => $row->id, 'groupid' => $class->groupid,
                'classname' => $class->name, 'result' => $plan->result->label ?? null,
                'changes' => json_encode(array_filter($changes)), 'placenote' => trim($note) === '' ? null : trim($note),
                'placedby' => (int) $USER->id, 'timeplaced' => time()]);
            return (object) ['id' => (int) $row->id, 'class' => $class];
        });
    }

    // What the rest of the plugin asks.

    /**
     * Whether a waiting retest opens this course to the student, whom an
     * earlier dismissal would keep out of it.
     *
     * @param int $userid
     * @param int $courseid
     * @return bool
     */
    public static function opens_course(int $userid, int $courseid): bool {
        global $DB;

        return $DB->record_exists_sql(
            "SELECT 1
               FROM {" . self::TABLE . "} r
               JOIN {mhcat} q ON q.id = r.catquizid
              WHERE r.userid = :userid AND r.timeplaced = 0 AND q.course = :courseid",
            ['userid' => $userid, 'courseid' => $courseid]
        );
    }

    /**
     * Placement sittings a student took to come back. They open a new program
     * and say nothing about the one before it.
     *
     * @param int $userid
     * @return int[] attempt ids
     */
    public static function sittings(int $userid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT a.id
               FROM {" . self::TABLE . "} r
               JOIN {mhcat_attempts} a ON a.grantid = r.grantid AND a.userid = r.userid AND a.catquizid = r.catquizid
              WHERE r.userid = :userid AND r.grantid > 0",
            ['userid' => $userid]
        ));
    }

    /**
     * The returns on record that the current user may see, newest first.
     *
     * @param int $userid
     * @return stdClass[]
     */
    public static function history(int $userid): array {
        global $DB;

        return array_filter(
            $DB->get_records(self::TABLE, ['userid' => $userid], 'timecreated DESC, id DESC'),
            static fn($row) => self::in_scope((int) $row->tocohortid)
        );
    }

    // Writing.

    /**
     * Run one return at a time for a student, all of it or nothing: two
     * people confirming at once must not write it twice.
     *
     * @param int $userid
     * @param callable $work
     * @return stdClass what the work returns
     */
    private static function exclusively(int $userid, callable $work): stdClass {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_meetinghouse_transcript')->get_lock('return_' . $userid, 10);
        if (!$lock) {
            throw self::refusal('busy');
        }
        try {
            self::require_student($userid);
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $work();
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            return $result;
        } finally {
            program_classes::reset();
            $lock->release();
        }
    }

    /**
     * Write the returns row.
     *
     * @param int $userid
     * @param string $route
     * @param int $from cohort id, 0 when there is no earlier program
     * @param int $to cohort id
     * @param stdClass|null $left the class they had
     * @param string $note
     * @param array $changes what place() and retire() did
     * @param array $extra further columns
     * @param stdClass|null $class the class given; without one a retest row waits
     * @return int row id
     */
    private static function write(
        int $userid,
        string $route,
        int $from,
        int $to,
        ?stdClass $left,
        string $note,
        array $changes,
        array $extra,
        ?stdClass $class
    ): int {
        global $DB, $USER;

        $placed = $route !== self::ROUTE_RETEST;
        return (int) $DB->insert_record(self::TABLE, (object) ($extra + [
            'userid' => $userid,
            'route' => $route,
            'fromcohortid' => $from,
            'tocohortid' => $to,
            'leftgroupid' => $left->groupid ?? 0,
            'leftclass' => $left->name ?? null,
            'groupid' => $class->groupid ?? 0,
            'classname' => $class->name ?? null,
            'changes' => array_filter($changes) ? json_encode(array_filter($changes)) : null,
            'note' => trim($note) === '' ? null : trim($note),
            'createdby' => (int) $USER->id,
            'timecreated' => time(),
            'placedby' => $placed ? (int) $USER->id : 0,
            'timeplaced' => $placed ? time() : 0,
        ]));
    }

    /**
     * Put the student in a class as a student in force.
     *
     * @param int $userid
     * @param stdClass $class
     * @return array enrolled and restored, each a course id or 0
     */
    private static function place(int $userid, stdClass $class): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/group/lib.php');

        $changes = self::make_active($userid, $class->courseid);
        // Read from the table: groups_is_member() answers by what the viewer may see.
        if (
            !$DB->record_exists('groups_members', ['groupid' => $class->groupid, 'userid' => $userid])
                && !groups_add_member($class->groupid, $userid)
        ) {
            throw self::refusal('noclass');
        }
        return $changes;
    }

    /**
     * Make the student a student in force in a course: enrolled, with a
     * student role, and without the former-student role an earlier move gave.
     *
     * @param int $userid
     * @param int $courseid
     * @return array enrolled and restored, each the course id or 0
     */
    private static function make_active(int $userid, int $courseid): array {
        global $CFG;
        require_once($CFG->libdir . '/enrollib.php');

        $context = \context_course::instance($courseid);
        $changes = ['enrolled' => 0, 'restored' => 0];
        if (!is_enrolled($context, $userid, '', true)) {
            $manual = enrol_get_plugin('manual');
            $find = static fn() => current(array_filter(
                enrol_get_instances($courseid, true),
                static fn($instance) => $instance->enrol === 'manual'
            ));
            $instance = $manual ? $find() : false;
            if ($manual && !$instance) {
                $manual->add_default_instance(get_course($courseid));
                $instance = $find();
            }
            if (!$instance) {
                throw self::refusal('noenrol');
            }
            // The role follows below, for someone whose own student role is still there.
            $manual->enrol_user($instance, $userid, null, 0, 0, ENROL_USER_ACTIVE);
            $changes['enrolled'] = $courseid;
        }

        if (promotion_engine::restore_student_role($userid, $context, true)) {
            $changes['restored'] = $courseid;
        }
        return $changes;
    }

    /**
     * The classes a student still sits in, of the programs they leave.
     *
     * @param stdClass[] $programs plan_later()'s leaving
     * @return stdClass[]
     */
    private static function classes_to_leave(array $programs): array {
        $classes = array_merge([], ...array_map(static fn($program) => array_values($program->classes), array_values($programs)));
        return array_filter($classes, static fn($class) => !$class->former);
    }

    /**
     * Whether leaving a class means giving the former-student role in its
     * course. It does not where they hold the role already, or where another
     * running class of theirs shares the course: the role is the whole course's.
     *
     * @param int $userid
     * @param stdClass $class the class they leave, from programs_of()
     * @param stdClass $new the class they join
     * @param int[] $leaving group ids of every class they leave
     * @return bool
     */
    private static function must_retire(int $userid, stdClass $class, stdClass $new, array $leaving = []): bool {
        if ($class->former || $class->courseid === $new->courseid) {
            return false;
        }
        foreach (self::programs_of($userid) as $program) {
            foreach ($program->ended === null ? $program->classes : [] as $other) {
                if (
                    $other->courseid === $class->courseid && $other->cohortid !== $class->cohortid
                        && !in_array($other->groupid, $leaving, true) && $program->status !== self::DISMISSED
                ) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Give the former-student role in the courses of the classes left, and log it as Promote does.
     *
     * @param int $userid
     * @param stdClass[] $classes from programs_of()
     * @param stdClass $new the class they join
     * @return array[] {courseid, groupid} of each class left
     */
    private static function retire(int $userid, array $classes, stdClass $new): array {
        global $DB, $USER;

        $roleid = promotion_engine::get_completed_roleid();
        $leaving = array_column($classes, 'groupid');
        $classes = array_filter($classes, static fn($class) => self::must_retire($userid, $class, $new, $leaving));
        $out = [];
        foreach ($classes as $class) {
            promotion_engine::apply_completed_role(
                $userid,
                \context_course::instance($class->courseid),
                promotion_engine::get_student_roleids(),
                $roleid
            );
            $DB->insert_record('local_meetinghouse_transcript_promotions', (object) [
                'userid' => $userid,
                'sourcecourseid' => $class->courseid,
                'sourcegroupid' => $class->groupid,
                'destcourseid' => $new->courseid,
                'destgroupid' => $new->groupid,
                'sourceaction' => 'completedrole',
                'completedroleid' => $roleid,
                'promotedby' => (int) $USER->id,
                'timepromoted' => time(),
            ]);
            $out[] = ['courseid' => $class->courseid, 'groupid' => $class->groupid];
        }
        return $out;
    }

    /**
     * Whether a return has to open the account again, and whether this user may.
     *
     * A school's staff open an account that Suspend cohort closed with a
     * cohort of their own. One closed by hand was closed for a reason of its
     * own, and waits for a site administrator.
     *
     * @param int $userid
     * @return array [bool to open it, reason it may not be opened or '']
     */
    private static function reactivation(int $userid): array {
        global $DB;

        if (!$DB->get_field('user', 'suspended', ['id' => $userid])) {
            return [false, ''];
        }
        $by = (int) get_user_preferences(self::SUSPENDED_BY_COHORT, 0, $userid);
        return is_siteadmin() || school_scope::can_see_cohort($by) ? [true, ''] : [false, 'suspended'];
    }

    /**
     * Open a suspended account.
     *
     * @param int $userid
     */
    private static function reactivate(int $userid): void {
        \core\user::update_user((object) ['id' => $userid, 'suspended' => 0], false, true);
        unset_user_preference(self::SUSPENDED_BY_COHORT, $userid);
    }

    /**
     * A refusal, in words for the page.
     *
     * @param string $reason
     * @return moodle_exception
     */
    private static function refusal(string $reason): moodle_exception {
        return new moodle_exception('return_err_' . $reason, 'local_meetinghouse_transcript');
    }
}
