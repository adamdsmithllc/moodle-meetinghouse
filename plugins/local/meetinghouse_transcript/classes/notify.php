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
 * The transcript's notices for dismissals and for confirmed or changed exam sittings.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

use stdClass;

/**
 * The transcript's notices for a dismissal and for an exam sitting that is
 * confirmed or changed, in the shape of the hub's notices: sent from the
 * site's support user, and a notice that cannot be sent never fails the
 * action it reports.
 *
 * Recipients are kept to the cohort's school: someone who belongs to
 * another school only never gets one. A person in no school (a site admin's
 * pick) still does.
 */
class notify {
    /**
     * One notice through one of this plugin's message providers.
     *
     * @param int $userid Recipient
     * @param string $provider Message provider name (db/messages.php)
     * @param string $subjectkey String for the subject
     * @param string $bodykey String for the body
     * @param stdClass $a String placeholders
     * @param \moodle_url $url Page the notice points to
     * @param string $urlname That page's name
     * @return bool Sent
     */
    public static function send(
        int $userid,
        string $provider,
        string $subjectkey,
        string $bodykey,
        stdClass $a,
        \moodle_url $url,
        string $urlname
    ): bool {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]);
        if (!$user) {
            return false;
        }
        try {
            $body = get_string($bodykey, 'local_meetinghouse_transcript', $a);
            $message = new \core\message\message();
            $message->component         = 'local_meetinghouse_transcript';
            $message->name              = $provider;
            $message->userfrom          = \core_user::get_support_user();
            $message->userto            = $user;
            $message->subject           = get_string($subjectkey, 'local_meetinghouse_transcript', $a);
            $message->fullmessage       = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml   = text_to_html(s($body));
            $message->smallmessage      = $message->subject;
            $message->notification      = 1;
            $message->contexturl        = $url;
            $message->contexturlname    = $urlname;
            return (bool) message_send($message);
        } catch (\Throwable $e) {
            debugging('local_meetinghouse_transcript notify: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Drop the users who belong to another school than the cohort's.
     *
     * @param int[] $userids
     * @param int $cohortid
     * @return int[]
     */
    public static function same_school(array $userids, int $cohortid): array {
        global $DB;
        $userids = array_values(array_unique(array_filter(array_map('intval', $userids))));
        if (!$userids) {
            return [];
        }
        $tenantid = (int) $DB->get_field(
            'local_meetinghouse_transcript_tenant_cohorts',
            'tenantid',
            ['cohortid' => $cohortid],
            IGNORE_MULTIPLE
        );
        if (!$tenantid) {
            return $userids;
        }
        // A person's schools: those they are a member of, and those whose
        // cohorts they sit in.
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        [$insql2, $params2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'v');
        $rows = $DB->get_recordset_sql(
            "SELECT tu.userid, tu.tenantid
               FROM {local_meetinghouse_transcript_tenant_users} tu
              WHERE tu.userid $insql
          UNION
             SELECT cm.userid, tc.tenantid
               FROM {cohort_members} cm
               JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
              WHERE cm.userid $insql2",
            $params + $params2
        );
        $schools = [];
        foreach ($rows as $r) {
            $schools[(int) $r->userid][(int) $r->tenantid] = true;
        }
        $rows->close();
        return array_values(array_filter(
            $userids,
            static fn($id) => empty($schools[$id]) || isset($schools[$id][$tenantid])
        ));
    }

    /**
     * A dismissal: the student hears what happened and whom to contact; the
     * cohort's program coordinators hear who, which cohort and the reason as
     * recorded. Client coordinators are not told: the client report shows a
     * dismissal without its reason.
     *
     * @param stdClass $row The local_meetinghouse_transcript_dismissals row
     */
    public static function dismissal(stdClass $row): void {
        global $DB;
        $student = $DB->get_record('user', ['id' => $row->userid]);
        $cohortname = (string) $DB->get_field('cohort', 'name', ['id' => $row->cohortid]);
        if (!$student || $cohortname === '') {
            return;
        }
        $coordids = $DB->get_fieldset_select(
            'local_meetinghouse_transcript_cohort_coords',
            'userid',
            'cohortid = :c AND coord_type = :t',
            ['c' => $row->cohortid, 't' => 'program']
        );
        $coordids = self::same_school($coordids, (int) $row->cohortid);
        $coords = $coordids ? $DB->get_records_list('user', 'id', $coordids, 'lastname, firstname') : [];
        $names = [];
        foreach ($coords as $c) {
            if (!$c->deleted && !$c->suspended) {
                $names[] = fullname($c) . ' (' . $c->email . ')';
            }
        }
        $cohort = format_string($cohortname);
        $a = (object) [
            'cohort' => $cohort,
            'contact' => $names ? implode(', ', $names)
                : get_string('notify_dismissal_contact_none', 'local_meetinghouse_transcript'),
        ];
        self::send(
            (int) $student->id,
            'dismissal',
            'notify_dismissal_student_subject',
            'notify_dismissal_student_body',
            $a,
            new \moodle_url('/my/'),
            get_string('myhome')
        );

        $a = (object) [
            'student' => fullname($student),
            'cohort' => $cohort,
            'reason' => dismissal_engine::reason_label((string) $row->reason),
            'notes' => trim((string) $row->notes) !== '' ? (string) $row->notes : '-',
        ];
        $url = new \moodle_url('/local/meetinghouse_transcript/dismissals.php', ['cohortid' => $row->cohortid]);
        foreach (array_keys($coords) as $coordid) {
            self::send(
                (int) $coordid,
                'dismissal',
                'notify_dismissal_coord_subject',
                'notify_dismissal_coord_body',
                $a,
                $url,
                get_string('dismiss_pagetitle', 'local_meetinghouse_transcript')
            );
        }
    }

    /**
     * What a sitting's notice compares: its state, day, start and place.
     *
     * @param stdClass $sitting
     * @return array
     */
    public static function sitting_state(stdClass $sitting): array {
        return [(string) $sitting->status, (int) $sitting->sittingdate, (int) $sitting->starttime,
            (int) $sitting->roomid, trim((string) $sitting->roomname)];
    }

    /**
     * A sitting confirmed, or a confirmed sitting given another day, start
     * or room: its students (the class group's members in the scheme's
     * cohort) and its invigilators are told. Anything else, a sitting going
     * back to draft included, sends nothing.
     *
     * @param array $before sitting_state() before the save
     * @param int $sittingid
     * @return int Notices sent
     */
    public static function sitting(array $before, int $sittingid): int {
        global $DB;
        $sitting = $DB->get_record('local_meetinghouse_transcript_exam_sittings', ['id' => $sittingid]);
        if (!$sitting || $sitting->status !== 'confirmed') {
            return 0;
        }
        $after = self::sitting_state($sitting);
        if ($before === $after) {
            return 0;
        }
        $kind = $before[0] === 'confirmed' ? 'changed' : 'confirmed';
        if ($kind === 'changed' && array_slice($before, 1) === array_slice($after, 1)) {
            return 0;
        }
        $exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $sitting->examid]);
        $cohortid = $exam
            ? (int) $DB->get_field('local_meetinghouse_transcript_exam_schemes', 'cohortid', ['id' => $exam->schemeid])
            : 0;
        if (!$cohortid) {
            return 0;
        }
        $invigilators = array_map('intval', $DB->get_fieldset_select(
            'local_meetinghouse_transcript_exam_invigilators',
            'userid',
            'sittingid = :s',
            ['s' => $sittingid]
        ));
        $students = array_map('intval', $DB->get_fieldset_sql(
            "SELECT DISTINCT gm.userid
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid AND cm.cohortid = :c
              WHERE gm.groupid = :g",
            ['c' => $cohortid, 'g' => (int) $sitting->groupid]
        ));
        // Only who the registers and grade sheets still list sits the exam:
        // not a Former Student, a dismissed student or a suspended account.
        $courseid = (int) $DB->get_field('groups', 'courseid', ['id' => (int) $sitting->groupid]);
        $gone = $students ? array_keys(student_status::inactive_in_course($courseid, $students, $cohortid)) : [];
        $students = array_diff(self::same_school($students, $cohortid), $invigilators, $gone);
        $invigilators = self::same_school($invigilators, $cohortid);

        $a = self::sitting_strings($sitting, $exam);
        $a->was = $kind === 'changed' ? self::sitting_strings((object) [
            'sittingdate' => $before[1], 'starttime' => $before[2], 'roomid' => $before[3],
            'roomname' => $before[4]], $exam)->when : '';
        $url = new \moodle_url('/local/meetinghouse_transcript/exam_schedule.php');
        $urlname = get_string('examschedule', 'local_meetinghouse_transcript');
        $sent = 0;
        foreach ($students as $userid) {
            $sent += (int) self::send(
                $userid,
                'sitting_changed',
                'notify_sitting_' . $kind . '_subject',
                'notify_sitting_' . $kind . '_student',
                $a,
                new \moodle_url('/my/'),
                get_string('myhome')
            );
        }
        foreach ($invigilators as $userid) {
            $sent += (int) self::send(
                $userid,
                'sitting_changed',
                'notify_sitting_' . $kind . '_subject',
                'notify_sitting_' . $kind . '_invigilator',
                $a,
                $url,
                $urlname
            );
        }
        return $sent;
    }

    /**
     * sitting(), for a caller in the middle of a save: a notice that fails
     * never stops the save.
     *
     * @param array $before sitting_state() before the save
     * @param int $sittingid
     */
    public static function sitting_safe(array $before, int $sittingid): void {
        try {
            self::sitting($before, $sittingid);
        } catch (\Throwable $e) {
            debugging(
                'local_meetinghouse_transcript notify: sitting ' . $sittingid . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * A makeup scheduled, called off, or given another day, start, place,
     * length, quiz or invigilator: the student and the invigilator are told.
     * An invigilator who was replaced is told it is off.
     *
     * @param stdClass|null $before The makeup before the save, null for a new one
     * @param stdClass $row The makeup as saved
     * @return int Notices sent
     */
    public static function makeup(?stdClass $before, stdClass $row): int {
        global $DB;
        $told = ['status', 'sittingdate', 'starttime', 'duration', 'roomid', 'roomname', 'mode', 'cmid', 'notes'];
        $changed = !$before || array_filter($told, static fn($f) => (string) $before->$f !== (string) $row->$f);
        $kind = $row->status === exam_makeup_manager::CANCELLED ? 'cancelled' : ($before ? 'changed' : 'scheduled');
        $exam = $DB->get_record('local_meetinghouse_transcript_exams', ['id' => $row->examid], '*', MUST_EXIST);
        $cohortid = (int) $DB->get_field('local_meetinghouse_transcript_exam_schemes', 'cohortid', ['id' => $exam->schemeid]);
        $student = \core_user::get_user((int) $row->userid, '*', MUST_EXIST);
        $a = (object) [
            'exam' => exam_makeup_manager::paper_label($exam->name, $row->part, $row->component),
            'student' => fullname($student),
            'when' => exam_makeup_manager::when($row),
            'minutes' => (int) $row->duration,
            'notes' => (string) $row->notes !== '' ? "\n\n" . $row->notes : '',
        ];
        $list = new \moodle_url('/local/meetinghouse_transcript/exam_makeups.php');
        $listname = get_string('makeups', 'local_meetinghouse_transcript');
        $sent = 0;
        if ($changed) {
            $url = $kind === 'cancelled' ? $list : exam_makeup_manager::student_url($row);
            $sent += (int) self::send(
                (int) $row->userid,
                'makeup_changed',
                'notify_makeup_' . $kind . '_subject',
                'notify_makeup_' . $kind . '_student',
                $a,
                $url,
                $url === $list ? $listname : $a->exam
            );
        }
        $was = $before ? (int) $before->invigilatorid : 0;
        $now = (int) $row->invigilatorid;
        $tell = [];
        if ($now && ($changed || $now !== $was)) {
            $tell[$now] = $now === $was ? $kind : ($kind === 'cancelled' ? $kind : 'scheduled');
        }
        if ($was && $was !== $now) {
            $tell[$was] = 'cancelled';
        }
        foreach (self::same_school(array_keys($tell), $cohortid) as $userid) {
            $sent += (int) self::send(
                $userid,
                'makeup_changed',
                'notify_makeup_' . $tell[$userid] . '_subject',
                'notify_makeup_' . $tell[$userid] . '_invigilator',
                $a,
                $list,
                $listname
            );
        }
        return $sent;
    }

    /**
     * makeup(), for a save that is already done: a notice that fails never
     * makes it look undone.
     *
     * @param stdClass|null $before
     * @param stdClass $row
     */
    public static function makeup_safe(?stdClass $before, stdClass $row): void {
        try {
            self::makeup($before, $row);
        } catch (\Throwable $e) {
            debugging('local_meetinghouse_transcript notify: makeup ' . $row->id . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * Placeholders that describe a sitting.
     *
     * @param stdClass $sitting
     * @param stdClass|false $exam
     * @return stdClass
     */
    private static function sitting_strings(stdClass $sitting, $exam): stdClass {
        global $DB;
        $day = $sitting->sittingdate
            ? userdate(
                (int) $sitting->sittingdate,
                get_string('strftimedaydate', 'langconfig'),
                \core_date::get_server_timezone()
            )
            : get_string('notify_sitting_nodate', 'local_meetinghouse_transcript');
        $start = sprintf('%02d:%02d', intdiv((int) $sitting->starttime, 60), (int) $sitting->starttime % 60);
        $place = trim((string) $sitting->roomname);
        if ($place === '' && !empty($sitting->roomid)) {
            $room = exam_schedule_engine::rooms()[(int) $sitting->roomid] ?? null;
            $place = $room ? exam_schedule_engine::room_label($room) : '';
        }
        if ($place === '') {
            $place = get_string('notify_sitting_noroom', 'local_meetinghouse_transcript');
        }
        $a = (object) [
            'exam' => $exam ? format_string($exam->name) : '',
            'class' => isset($sitting->groupid)
                ? format_string((string) $DB->get_field('groups', 'name', ['id' => (int) $sitting->groupid])) : '',
            'when' => get_string(
                'notify_sitting_when',
                'local_meetinghouse_transcript',
                (object) ['day' => $day, 'start' => $start, 'place' => format_string($place)]
            ),
        ];
        return $a;
    }
}
