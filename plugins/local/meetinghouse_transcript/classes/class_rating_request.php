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
 * The office asks the teachers of a class for their ratings.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use local_meetinghouse_core\schedule_day;
use stdClass;

/**
 * The office asks the teachers of a class for their ratings, by a date.
 *
 * One open request for a class. Each of its teachers answers for themselves
 * with Save and finish. That is never read off the ratings: one that still
 * holds is saved without a change, and a student who left needs none. The
 * request closes when all have answered, or when the office closes it.
 */
class class_rating_request {
    /** The requests. */
    public const TABLE = 'local_meetinghouse_transcript_class_rating_requests';

    /** Who has finished. */
    public const ANSWERS = 'local_meetinghouse_transcript_class_rating_answers';

    /**
     * Ask for ratings.
     *
     * A class with an open request keeps it and its answers, with the new date
     * and note, as long as somebody has still to answer. A class without a
     * teacher or a student is passed over.
     *
     * @param stdClass[] $classes From client_report_data::classes()
     * @param int $timedue Midnight of the last day, 0 for none
     * @param string $note
     * @return stdClass {classes, teachers}: how many were asked
     */
    public static function create(array $classes, int $timedue, string $note): stdClass {
        global $DB, $USER;

        $teachers = class_ratings::teachers(array_column($classes, 'id'), true);
        $asked = [];
        $transaction = $DB->start_delegated_transaction();
        foreach ($classes as $class) {
            $groupid = (int) $class->id;
            if (empty($teachers[$groupid]) || !class_ratings::students($class)) {
                continue;
            }
            $row = (object) ['groupid' => $groupid, 'cohortid' => (int) $class->cohortid, 'requestedby' => (int) $USER->id,
                'timedue' => $timedue, 'note' => $note, 'timecreated' => time(), 'timeclosed' => 0];
            $open = (int) $DB->get_field(self::TABLE, 'MAX(id)', ['groupid' => $groupid, 'timeclosed' => 0]);
            // The last one waited for may have left the class: the others have finished, and are asked anew.
            if ($open && !array_diff_key($teachers[$groupid], self::answers([$open])[$open] ?? [])) {
                self::close($open);
                $open = 0;
            }
            if ($open) {
                $row->id = $open;
                $DB->update_record(self::TABLE, $row);
            } else {
                $row->id = (int) $DB->insert_record(self::TABLE, $row);
            }
            $asked[] = $row->id;
        }
        $transaction->allow_commit();
        return (object) ['classes' => count($asked), 'teachers' => self::notify($asked)];
    }

    /**
     * The open requests of the programs the viewer may see, the first due on
     * top and those without a date last.
     *
     * @return stdClass[] by id: the row, groupname, course and courseid
     */
    public static function open(): array {
        [$where, $params] = school_scope::cohort_in_sql('r.cohortid', 'crr');
        return self::rows($where === '' ? '1 = 1' : $where, $params);
    }

    /**
     * The open requests this teacher has still to answer.
     *
     * Asked on every load of the dashboard, so the class's teachers are read
     * only where there is a request.
     *
     * @param int $userid
     * @return stdClass[] as open()
     */
    public static function open_for_teacher(int $userid): array {
        [$now, $before, $params] = class_ratings::candidate_sql('r.groupid', $userid);
        $rows = self::rows(
            "($now OR $before)
             AND NOT EXISTS (SELECT 1 FROM {" . self::ANSWERS . '} a WHERE a.requestid = r.id AND a.teacherid = :teacher)',
            $params + ['teacher' => $userid]
        );
        $teachers = class_ratings::teachers(array_column($rows, 'groupid'));
        return array_filter($rows, static fn($row) => isset($teachers[(int) $row->groupid][$userid]));
    }

    /**
     * Open requests by a condition.
     *
     * @param string $where
     * @param array $params
     * @return stdClass[]
     */
    private static function rows(string $where, array $params): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT r.*, g.name AS groupname, g.courseid, c.shortname AS course
               FROM {" . self::TABLE . "} r
               JOIN {groups} g ON g.id = r.groupid
               JOIN {course} c ON c.id = g.courseid
              WHERE r.timeclosed = 0 AND $where
           ORDER BY CASE WHEN r.timedue = 0 THEN 1 ELSE 0 END, r.timedue, g.name, r.id",
            $params
        );
    }

    /**
     * A teacher has finished with a class. Nothing happens when nobody asked.
     *
     * @param int $groupid
     * @param int $teacherid
     */
    public static function answer(int $groupid, int $teacherid): void {
        global $DB;

        foreach (self::open_for_teacher($teacherid) as $request) {
            if ((int) $request->groupid !== $groupid) {
                continue;
            }
            $DB->insert_record(self::ANSWERS, (object) ['requestid' => $request->id, 'teacherid' => $teacherid,
                'timecreated' => time()]);
            if (array_diff_key(class_ratings::teachers([$groupid])[$groupid] ?? [], self::answers([$request->id])[$request->id])) {
                continue;
            }
            self::close((int) $request->id);
            // Whoever asked may have gone to another school since.
            notify::send(
                notify::same_school([(int) $request->requestedby], (int) $request->cohortid)[0] ?? 0,
                'class_ratings_finished',
                'crate_msg_finished',
                'crate_msg_finished',
                (object) ['class' => self::name($request)],
                new \moodle_url('/local/meetinghouse_transcript/class_ratings.php', ['groupid' => $groupid]),
                get_string('crate_title', 'local_meetinghouse_transcript')
            );
        }
    }

    /**
     * Who has answered some requests, and when.
     *
     * @param int[] $requestids
     * @return array request id => [teacher id => time]
     */
    public static function answers(array $requestids): array {
        global $DB;
        $out = [];
        foreach ($DB->get_records_list(self::ANSWERS, 'requestid', $requestids, 'id') as $row) {
            $out[(int) $row->requestid][(int) $row->teacherid] = (int) $row->timecreated;
        }
        return $out;
    }

    /**
     * Close a request without waiting for answers. Saved ratings stay.
     *
     * @param int $id
     */
    public static function close(int $id): void {
        global $DB;
        $DB->set_field(self::TABLE, 'timeclosed', time(), ['id' => $id, 'timeclosed' => 0]);
    }

    /**
     * Tell the teachers who have still to answer: one message each, whatever
     * the number of classes.
     *
     * @param int[] $requestids Of one date and note
     * @return int teachers told
     */
    public static function notify(array $requestids): int {
        $requests = array_intersect_key(self::open(), array_flip($requestids));
        $teachers = class_ratings::teachers(array_column($requests, 'groupid'));
        $answers = self::answers(array_keys($requests));
        $waiting = [];
        foreach ($requests as $id => $request) {
            foreach (array_keys(array_diff_key($teachers[(int) $request->groupid] ?? [], $answers[$id] ?? [])) as $teacherid) {
                $waiting[$teacherid][] = $request;
            }
        }
        foreach ($waiting as $teacherid => $mine) {
            $first = reset($mine);
            notify::send(
                $teacherid,
                'class_ratings_requested',
                'crate_msg_subject',
                $first->timedue ? 'crate_msg_bodydue' : 'crate_msg_body',
                (object) ['classes' => implode(', ', array_map([self::class, 'name'], $mine)), 'due' => self::day($first),
                    'note' => (string) $first->note === '' ? '' : "\n\n" . $first->note],
                new \moodle_url(
                    '/local/meetinghouse_transcript/class_ratings.php',
                    count($mine) === 1 ? ['groupid' => (int) $first->groupid] : []
                ),
                get_string('crate_title', 'local_meetinghouse_transcript')
            );
        }
        return count($waiting);
    }

    /**
     * A class with its course: a program's classes can keep their names from course to course.
     *
     * @param stdClass $request
     * @return string Plain text
     */
    public static function name(stdClass $request): string {
        return format_string($request->groupname, true, ['escape' => false]) . ' ('
            . format_string($request->course, true, ['escape' => false]) . ')';
    }

    /**
     * The date to answer by.
     *
     * @param stdClass $request
     * @return string '' for none
     */
    public static function day(stdClass $request): string {
        return $request->timedue ? schedule_day::format((int) $request->timedue, get_string('strftimedate', 'langconfig')) : '';
    }

    /**
     * Whether the day to answer by is over.
     *
     * @param stdClass $request
     * @return bool
     */
    public static function overdue(stdClass $request): bool {
        return $request->timedue && (int) $request->timedue < schedule_day::today();
    }

    /**
     * Drop the requests of a deleted group or cohort.
     *
     * @param string $where
     * @param int $id
     */
    public static function forget(string $where, int $id): void {
        global $DB;
        $ids = $DB->get_fieldset_select(self::TABLE, 'id', $where, [$id]);
        if ($ids) {
            $DB->delete_records_list(self::ANSWERS, 'requestid', $ids);
            $DB->delete_records_list(self::TABLE, 'id', $ids);
        }
    }
}
