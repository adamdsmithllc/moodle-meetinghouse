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
 * Sends Moodle notifications for absence events.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript;

/**
 * Sends Moodle notifications for absence events.
 */
class absence_notifier {
    /**
     * Notify coordinators assigned to the student's cohorts that a new absence was submitted.
     *
     * @param object $absence  The local_meetinghouse_transcript_absences record.
     * @param object $student  The user record of the student.
     */
    public static function notify_coordinators_on_submit(object $absence, object $student): void {
        global $DB;

        // Program coordinators only: the message carries the reason and the
        // student's details, which can be medical, and a client must not get them.
        $coordinators = self::get_coordinators_for_user((int) $student->id, 'program');
        if (empty($coordinators)) {
            return;
        }

        $reasonstr = get_string('reason_' . $absence->reason, 'local_meetinghouse_transcript');
        $datestr   = userdate($absence->absencedate, get_string('strftimedate', 'langconfig'));

        foreach ($coordinators as $coord) {
            $message = new \core\message\message();
            $message->component         = 'local_meetinghouse_transcript';
            $message->name              = 'absence_submitted';
            $message->userfrom          = $student;
            $message->userto            = $coord;
            $message->subject           = get_string(
                'notify_absence_submitted_subject',
                'local_meetinghouse_transcript',
                (object) ['student' => fullname($student)]
            );
            $message->fullmessage       = get_string(
                'notify_absence_submitted_body',
                'local_meetinghouse_transcript',
                (object) [
                    'student' => fullname($student),
                    'date'    => $datestr,
                    'reason'  => $reasonstr,
                    'details' => $absence->details ?? '',
                ]
            );
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml   = get_string(
                'notify_absence_submitted_html',
                'local_meetinghouse_transcript',
                (object) [
                    'student' => fullname($student),
                    'date'    => $datestr,
                    'reason'  => $reasonstr,
                    'details' => s($absence->details ?? ''),
                    'reviewurl' => (new \moodle_url(
                        '/local/meetinghouse_transcript/absence_review.php',
                        ['status' => 'pending']
                    ))->out(false),
                ]
            );
            $message->smallmessage      = get_string(
                'notify_absence_submitted_small',
                'local_meetinghouse_transcript',
                (object) ['student' => fullname($student), 'date' => $datestr]
            );
            $message->notification      = 1;
            $message->contexturl        = new \moodle_url(
                '/local/meetinghouse_transcript/absence_review.php',
                ['status' => 'pending']
            );
            $message->contexturlname    = get_string('absence_review', 'local_meetinghouse_transcript');

            try {
                message_send($message);
            } catch (\Throwable $e) {
                debugging(
                    'absence_notifier: failed to notify ' . $coord->email . ': ' . $e->getMessage(),
                    DEBUG_DEVELOPER
                );
            }
        }
    }

    /**
     * Notify the student that their absence report was reviewed.
     *
     * @param object $absence   The updated local_meetinghouse_transcript_absences record.
     * @param object $reviewer  The user record of the coordinator.
     */
    public static function notify_student_on_review(object $absence, object $reviewer): void {
        global $DB;

        $student = $DB->get_record('user', ['id' => $absence->userid]);
        if (!$student) {
            return;
        }

        $datestr   = userdate($absence->absencedate, get_string('strftimedate', 'langconfig'));
        $statusstr = get_string('absence_' . $absence->status . '_label', 'local_meetinghouse_transcript');

        $message = new \core\message\message();
        $message->component         = 'local_meetinghouse_transcript';
        $message->name              = 'absence_reviewed';
        $message->userfrom          = $reviewer;
        $message->userto            = $student;
        $message->subject           = get_string(
            'notify_absence_reviewed_subject',
            'local_meetinghouse_transcript',
            (object) ['status' => $statusstr, 'date' => $datestr]
        );
        $message->fullmessage       = get_string(
            'notify_absence_reviewed_body',
            'local_meetinghouse_transcript',
            (object) [
                'date'       => $datestr,
                'status'     => $statusstr,
                'reviewer'   => fullname($reviewer),
                'reviewnote' => $absence->reviewnote ?? '',
            ]
        );
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml   = get_string(
            'notify_absence_reviewed_html',
            'local_meetinghouse_transcript',
            (object) [
                'date'       => $datestr,
                'status'     => $statusstr,
                'reviewer'   => fullname($reviewer),
                'reviewnote' => s($absence->reviewnote ?? ''),
                'viewurl'    => (new \moodle_url('/local/meetinghouse_transcript/report_absence.php'))->out(false),
            ]
        );
        $message->smallmessage      = get_string(
            'notify_absence_reviewed_small',
            'local_meetinghouse_transcript',
            (object) ['status' => $statusstr, 'date' => $datestr]
        );
        $message->notification      = 1;
        $message->contexturl        = new \moodle_url('/local/meetinghouse_transcript/report_absence.php');
        $message->contexturlname    = get_string('my_absences', 'local_meetinghouse_transcript');

        try {
            message_send($message);
        } catch (\Throwable $e) {
            debugging(
                'absence_notifier: failed to notify student ' . $student->email . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * Get all coordinators assigned to a student's cohorts.
     *
     * @param int $userid Student user id.
     * @param string|null $type Optional filter: 'program', 'client', or null for all.
     * @return array User records for the matching coordinators.
     */
    public static function get_coordinators_for_user(int $userid, ?string $type = null): array {
        global $DB;

        $params = ['studentid' => $userid];
        $typeclause = '';
        if ($type !== null) {
            $typeclause = ' AND cc.coord_type = :type ';
            $params['type'] = $type;
        }

        return $DB->get_records_sql(
            "SELECT DISTINCT u.*
               FROM {local_meetinghouse_transcript_cohort_coords} cc
               JOIN {cohort_members} cm ON cm.cohortid = cc.cohortid
               JOIN {user} u ON u.id = cc.userid
              WHERE cm.userid = :studentid AND u.deleted = 0 AND u.suspended = 0
                    {$typeclause}",
            $params
        );
    }
}
