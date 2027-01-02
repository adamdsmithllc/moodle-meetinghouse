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
 * Keeps exam papers closed to teachers.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * The exam preview lock: non-editing teaching roles cannot open an exam paper.
 *
 * An exam paper is a quiz that the exam quiz map, a sitting of the exam
 * schedule, or a makeup names. At such a quiz the lock takes three rights from every
 * role of the teacher archetype: the preview, the results with the attempt
 * view, and the statistics, since each of them shows the questions. Manual
 * grading has a right of its own and stays. Roles that arrange the exams
 * are left alone, and within one person an allow from another role still wins,
 * so an editing teacher, a manager, and an administrator keep everything.
 *
 * Each right the lock writes is on record, with what stood there before, so
 * that it takes off exactly its own and never an override a person made.
 *
 * Only role overrides are written, and previews deleted; the quiz itself is not
 * touched, because Moodle works out the closing time of every open attempt again
 * when a quiz or one of its overrides is saved. Previews wait as well until
 * nobody is writing on the quiz.
 */
class exam_preview_lock {
    /** What the lock takes at an exam quiz. */
    public const CAPABILITIES = ['mod/quiz:preview', 'mod/quiz:viewreports', 'quiz/statistics:view'];

    /** The record of what the lock wrote. */
    private const TABLE = 'local_meetinghouse_transcript_preview_locks';

    /**
     * Is the lock switched on?
     *
     * @return bool
     */
    public static function is_on(): bool {
        return (bool) get_config('local_meetinghouse_transcript', 'exampreviewlock');
    }

    /**
     * The course modules of every exam paper.
     *
     * @return int[] cmid => quiz id
     */
    public static function exam_quizzes(): array {
        global $DB;
        return array_map('intval', $DB->get_records_sql_menu(
            "SELECT cm.id, cm.instance
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE cm.deletioninprogress = 0
                AND (EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_quizmap} qm
                              WHERE qm.cmid = cm.id AND qm.active = 1)
                     OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_sittings} st
                                 WHERE st.cmid = cm.id AND st.status <> 'orphaned')
                     OR EXISTS (SELECT 1 FROM {local_meetinghouse_transcript_exam_makeups} mu
                                 WHERE mu.cmid = cm.id AND mu.status <> 'cancelled'))
           ORDER BY cm.id"
        ));
    }

    /**
     * The roles the lock applies to: the teacher archetype, without those that arrange the exams site-wide.
     *
     * @return int[]
     */
    public static function locked_roles(): array {
        $exempt = get_roles_with_capability(
            'local/meetinghouse_transcript:manageexamsettings',
            CAP_ALLOW,
            \context_system::instance()
        );
        return array_map('intval', array_keys(array_diff_key(get_archetype_roles('teacher'), $exempt)));
    }

    /**
     * Bring the site in line with the setting, the exam papers and the roles of this moment.
     *
     * @return stdClass quizzes (exam papers), locked and unlocked (quizzes changed now), previews (deleted),
     *                  waiting (quizzes whose previews stay until nobody is writing)
     */
    public static function reconcile(): stdClass {
        global $DB;

        $out = (object) ['quizzes' => 0, 'locked' => 0, 'unlocked' => 0, 'previews' => 0, 'waiting' => 0];
        $quizzes = self::is_on() ? self::exam_quizzes() : [];
        $out->quizzes = count($quizzes);
        $wanted = [];
        $roles = $quizzes ? self::locked_roles() : [];
        foreach (array_keys($quizzes) as $cmid) {
            foreach ($roles as $roleid) {
                foreach (self::CAPABILITIES as $capability) {
                    $wanted["$cmid-$roleid-$capability"] = [$cmid, $roleid, $capability];
                }
            }
        }

        $unlocked = [];
        $mine = [];
        foreach ($DB->get_records(self::TABLE) as $row) {
            $key = "$row->cmid-$row->roleid-$row->capability";
            $mine[$key] = $row;
            if (!isset($wanted[$key])) {
                self::take_off($row);
                $unlocked[(int) $row->cmid] = true;
            }
        }
        // A paper that only lost a role, such as a deleted one, is as closed as before.
        $out->unlocked = count(array_diff_key($unlocked, $quizzes));

        $held = self::overrides(array_keys($quizzes));
        $locked = [];
        foreach ($wanted as $key => [$cmid, $roleid, $capability]) {
            $now = $held[$key] ?? null;
            // What the lock wrote once and finds changed is an exception somebody made since.
            if ($now === CAP_PREVENT || $now === CAP_PROHIBIT || isset($mine[$key])) {
                continue;
            }
            assign_capability($capability, CAP_PREVENT, $roleid, \context_module::instance($cmid)->id, true);
            $DB->insert_record(self::TABLE, (object) [
                'cmid' => $cmid,
                'roleid' => $roleid,
                'capability' => $capability,
                'permissionbefore' => $now,
                'timecreated' => time(),
            ]);
            $locked[$cmid] = true;
        }
        $out->locked = count($locked);

        foreach (self::quizzes_with_previews($quizzes) as $cmid => $quizid) {
            $deleted = self::delete_previews($cmid, $quizid);
            if ($deleted === null) {
                $out->waiting++;
            } else {
                $out->previews += $deleted;
            }
        }
        return $out;
    }

    /**
     * Take every right of the lock off, whatever the setting says: for the plugin's removal, which drops the record.
     */
    public static function take_off_all(): void {
        global $DB;
        foreach ($DB->get_records(self::TABLE) as $row) {
            self::take_off($row);
        }
    }

    /**
     * Is a quiz closed by the lock for every role it applies to?
     *
     * @param int[] $cmids
     * @return bool[] cmid => closed
     */
    public static function status(array $cmids): array {
        $held = self::overrides($cmids);
        $roles = self::locked_roles();
        $out = [];
        foreach ($cmids as $cmid) {
            $out[$cmid] = (bool) $roles;
            foreach ($roles as $roleid) {
                foreach (self::CAPABILITIES as $capability) {
                    $now = $held["$cmid-$roleid-$capability"] ?? null;
                    $out[$cmid] = $out[$cmid] && ($now === CAP_PREVENT || $now === CAP_PROHIBIT);
                }
            }
        }
        return $out;
    }

    /**
     * Tell a teacher why the exam paper has no preview. Moodle's own page would tell them to enroll in the course.
     *
     * @param \core\hook\output\before_http_headers $hook
     */
    public static function explain(\core\hook\output\before_http_headers $hook): void {
        global $DB, $PAGE, $USER;

        if ($PAGE->pagetype !== 'mod-quiz-view' || !$PAGE->cm || during_initial_install() || !self::is_on()) {
            return;
        }
        $context = $PAGE->cm->context;
        if (has_capability('mod/quiz:preview', $context)) {
            return;
        }
        $roles = $DB->get_fieldset_select(self::TABLE, 'DISTINCT roleid', 'cmid = ?', [(int) $PAGE->cm->id]);
        $mine = $roles ? array_column(get_user_roles($context, $USER->id), 'roleid') : [];
        if (array_intersect($roles, $mine)) {
            \core\notification::info(get_string('previewlock_teacher', 'local_meetinghouse_transcript'));
        }
    }

    /**
     * Take one right of the lock off, and put back what stood there before. An override somebody changed
     * since then is theirs and stays.
     *
     * @param stdClass $row
     */
    private static function take_off(stdClass $row): void {
        global $DB;

        $context = \context_module::instance((int) $row->cmid, IGNORE_MISSING);
        $now = $context ? $DB->get_field('role_capabilities', 'permission', [
            'contextid' => $context->id,
            'roleid' => $row->roleid,
            'capability' => $row->capability,
        ]) : false;
        if ($now !== false && (int) $now === CAP_PREVENT) {
            if ($row->permissionbefore === null) {
                unassign_capability($row->capability, (int) $row->roleid, $context->id);
            } else {
                assign_capability($row->capability, (int) $row->permissionbefore, (int) $row->roleid, $context->id, true);
            }
        }
        $DB->delete_records(self::TABLE, ['id' => $row->id]);
    }

    /**
     * The overrides of the lock's rights at these quizzes.
     *
     * @param int[] $cmids
     * @return int[] "cmid-roleid-capability" => permission
     */
    private static function overrides(array $cmids): array {
        global $DB;

        if (!$cmids) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED, 'cm');
        [$capin, $capparams] = $DB->get_in_or_equal(self::CAPABILITIES, SQL_PARAMS_NAMED, 'cap');
        $out = [];
        $rows = $DB->get_records_sql(
            "SELECT rc.id, ctx.instanceid, rc.roleid, rc.capability, rc.permission
               FROM {role_capabilities} rc
               JOIN {context} ctx ON ctx.id = rc.contextid AND ctx.contextlevel = :level
              WHERE ctx.instanceid $in AND rc.capability $capin",
            $params + $capparams + ['level' => CONTEXT_MODULE]
        );
        foreach ($rows as $row) {
            $out["$row->instanceid-$row->roleid-$row->capability"] = (int) $row->permission;
        }
        return $out;
    }

    /**
     * Of these quizzes, the ones somebody has previewed.
     *
     * @param int[] $quizzes cmid => quiz id
     * @return int[] cmid => quiz id
     */
    private static function quizzes_with_previews(array $quizzes): array {
        global $DB;

        if (!$quizzes) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal($quizzes);
        $previewed = $DB->get_fieldset_select('quiz_attempts', 'DISTINCT quiz', "preview = 1 AND quiz $in", $params);
        return array_intersect($quizzes, array_map('intval', $previewed));
    }

    /**
     * Delete the previews of everyone who may not preview the quiz any more, so that none can be opened again.
     *
     * @param int $cmid
     * @param int $quizid
     * @return int|null Previews deleted; null when somebody is writing on the quiz and there are some to delete
     */
    private static function delete_previews(int $cmid, int $quizid): ?int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $context = \context_module::instance($cmid);
        $gone = array_filter(
            $DB->get_records('quiz_attempts', ['quiz' => $quizid, 'preview' => 1], 'id'),
            fn($attempt) => !has_capability('mod/quiz:preview', $context, (int) $attempt->userid)
        );
        if ($gone && exam_quiz_manager::live_attempts($quizid)) {
            return null;
        }
        $quiz = $gone ? $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST) : null;
        foreach ($gone as $attempt) {
            $quiz->cmid = $cmid;
            quiz_delete_attempt($attempt, $quiz);
        }
        return count($gone);
    }
}
