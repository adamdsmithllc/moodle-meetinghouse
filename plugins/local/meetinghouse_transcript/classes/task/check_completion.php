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

namespace local_meetinghouse_transcript\task;

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\data_collector;
use local_meetinghouse_transcript\issued_documents;
use local_meetinghouse_transcript\program_classes;
use local_meetinghouse_transcript\transcript_pdf;
use mod_mhattendance\shared_register;

/**
 * Check for completed programs and auto-generate transcripts.
 *
 * Runs nightly. Finds mhattendance instances where the end date
 * has passed, checks if transcripts have already been generated for
 * the enrolled students, and queues generation for those that haven't.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class check_completion extends \core\task\scheduled_task {
    /**
     * Return the task name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_check_completion', 'local_meetinghouse_transcript');
    }

    /**
     * Generate transcripts for students whose register has ended.
     */
    public function execute(): void {
        global $DB, $CFG;

        mtrace('Transcript: Checking for completed programs...');

        $now = time();
        $completed = self::completed();

        if (empty($completed)) {
            mtrace('  No completed programs found.');
            return;
        }

        $generated = 0;
        $skipped = 0;

        foreach ($completed as $instance) {
            $courseid = $instance->course;
            $course = $DB->get_record('course', ['id' => $courseid]);
            if (!$course) {
                continue;
            }

            mtrace("  Checking course: {$course->fullname} (enddate: " . userdate($instance->enddate) . ")");

            // The register's own roster: its group and cohort on a shared course. A student who
            // finished the level stays in the run, so a transcript stored before the grades were
            // released is redone; only the dismissed and the suspended drop out (Adam, 2026-11-07).
            $students = $instance->classgroup
                ? \mod_mhattendance\api::get_class_students($instance->classgroup, (int) $instance->cohortid)
                : \mod_mhattendance\api::get_students((int) $instance->id, null, true);
            if (!$instance->classgroup && empty($instance->groupid) && $instance->cohortid) {
                // The program's dates are over, and a class of it can still run: its own end will call its students.
                $studying = program_classes::still_studying((int) $instance->cohortid);
                $students = array_diff_key($students, array_flip($studying));
            }

            foreach ($students as $student) {
                // A stored transcript stands until something it reports changes.
                $lastissued = (int) $DB->get_field_sql(
                    "SELECT MAX(timecreated) FROM {local_meetinghouse_transcript_issues}
                      WHERE userid = :uid AND timecreated > :enddate",
                    ['uid' => $student->id, 'enddate' => $instance->enddate - DAYSECS]
                );

                if ($lastissued && !$this->changed_since((int) $student->id, $lastissued)) {
                    $skipped++;
                    continue;
                }

                // Generate transcript data.
                $courseids = data_collector::get_enrolled_course_ids($student->id);
                $data = data_collector::collect_student_data($student->id, $courseids);

                if (empty($data['student'])) {
                    continue;
                }

                // Generate and store the PDF.
                $verifycode = transcript_pdf::generate_verify_code();
                $fields = \local_meetinghouse_transcript\field_manager::get_default_fields();

                $schoolid = issued_documents::issuing_school((int) $student->id, (int) ($instance->cohortid ?? 0), 0);
                $pdf = new transcript_pdf($data, $fields, $verifycode, $schoolid);
                $content = $pdf->render();

                issued_documents::record((int) $student->id, $verifycode, 'pdf', $fields, $content, [
                    'schoolid'    => $schoolid,
                    'generatedby' => 0, // System-generated.
                    'time'        => $now,
                ]);
                issued_documents::file_for_student(
                    (int) $student->id,
                    'pdf',
                    ($data['student']->name_en ?? 'student') . '_transcript_' . date('Y-m-d') . '.pdf',
                    $content
                );

                $generated++;
                // The id, not the name: the cron log is kept outside Moodle's privacy tools.
                mtrace('    Generated transcript for user ' . $student->id);
                $this->notify_student((int) $student->id);
            }
        }

        mtrace("Transcript: Done. Generated: {$generated}, Skipped (already exists): {$skipped}");

        // Notify admin if any were generated.
        if ($generated > 0) {
            $this->notify_admin($generated);
        }
    }

    /**
     * The registers that are over, and the classes that are over on a register several share.
     *
     * A register can end before its class does: one whose class has moved to the program's register ends the day
     * before, and one that never ran ends before it starts. So a class that goes on anywhere is left out.
     * A register several classes share is over when the program is and none of its classes runs; before that,
     * each class on it is over on its own. The last day itself is not over yet.
     *
     * @return \stdClass[] mhattendance rows with classgroup: the group of the class that is over, in the course it
     *     studied in, or 0 for the whole register. For a class, enddate is the class's.
     */
    private static function completed(): array {
        global $DB;

        $today = schedule_day::today();
        $registers = $DB->get_records_sql(
            "SELECT a.*, 0 AS classgroup
               FROM {mhattendance} a
              WHERE a.enddate > 0 AND a.enddate < :today AND a.startdate <= a.enddate
                AND NOT EXISTS (SELECT 1
                                  FROM {mhattendance_classes} rc
                                 WHERE rc.instanceid = a.id AND (rc.enddate = 0 OR rc.enddate >= :today2))",
            ['today' => $today, 'today2' => $today]
        );
        $stays = $DB->get_records_select('mhattendance_classes', 'enddate > 0 AND enddate < ?', [$today], 'enddate');
        $goingon = array_flip(shared_register::going_on(array_merge(
            array_column($registers, 'groupid'),
            array_column($stays, 'classgroupid')
        )));
        $completed = array_filter($registers, static fn($register) => !isset($goingon[(int) $register->groupid]));
        foreach ($stays as $row) {
            $register = isset($goingon[(int) $row->classgroupid]) ? null
                : $DB->get_record('mhattendance', ['id' => $row->instanceid]);
            if ($register) {
                $register->enddate = $row->enddate;
                $register->classgroup = (int) $row->classgroupid;
                $completed['class' . $row->id] = $register;
            }
        }
        return $completed;
    }

    /**
     * Did the student's released grades or placement results change after this time? The same second counts:
     * a document is dated from the run's start, and a change while it was being made must not be lost.
     *
     * @param int $userid
     * @param int $since
     * @return bool
     */
    private function changed_since(int $userid, int $since): bool {
        global $DB;

        $graded = $DB->record_exists_sql(
            "SELECT 1
               FROM {local_meetinghouse_transcript_exam_schemes} s
               JOIN {local_meetinghouse_transcript_exams} e ON e.schemeid = s.id
               JOIN {local_meetinghouse_transcript_exam_grades} g ON g.examid = e.id AND g.userid = :uid
              WHERE s.state = 'released' AND (s.releasedat >= :since1 OR g.timemodified >= :since2)",
            ['uid' => $userid, 'since1' => $since, 'since2' => $since]
        );
        if ($graded) {
            return true;
        }
        // A later sitting, a set-aside, a relabel or a deletion all change the level a document prints.
        // The sitting that brings a student into a later program is not a result of this one.
        return \mod_mhcat\api::results_changed_since(
            $userid,
            $since,
            \local_meetinghouse_transcript\return_engine::sittings($userid)
        );
    }

    /**
     * Tell the student their transcript is ready, with the link to their documents.
     *
     * @param int $userid
     */
    private function notify_student(int $userid): void {
        $url = new \moodle_url('/local/meetinghouse_transcript/index.php');

        $message = new \core\message\message();
        $message->component = 'local_meetinghouse_transcript';
        $message->name = 'transcript_ready';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = \core_user::get_user($userid);
        $message->subject = get_string('auto_transcript_student_subject', 'local_meetinghouse_transcript');
        $message->fullmessage = get_string(
            'auto_transcript_student_body',
            'local_meetinghouse_transcript',
            $url->out(false)
        );
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        $message->notification = 1;
        $message->contexturl = $url;
        $message->contexturlname = get_string('my_documents', 'local_meetinghouse_transcript');

        message_send($message);
    }

    /**
     * Send a notification to site admins about auto-generated transcripts.
     *
     * @param int $count
     */
    private function notify_admin(int $count): void {
        $admins = get_admins();
        $sender = \core_user::get_noreply_user();

        foreach ($admins as $admin) {
            $message = new \core\message\message();
            $message->component = 'local_meetinghouse_transcript';
            $message->name = 'transcript_ready';
            $message->userfrom = $sender;
            $message->userto = $admin;
            $message->subject = get_string('auto_transcripts_subject', 'local_meetinghouse_transcript', $count);
            $message->fullmessage = get_string('auto_transcripts_body', 'local_meetinghouse_transcript', $count);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = get_string('auto_transcripts_subject', 'local_meetinghouse_transcript', $count);
            $message->notification = 1;
            $message->contexturl = new \moodle_url('/local/meetinghouse_transcript/index.php');
            $message->contexturlname = get_string('pluginname', 'local_meetinghouse_transcript');

            message_send($message);
        }
    }
}
