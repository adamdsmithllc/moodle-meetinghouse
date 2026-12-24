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
 * The hub's notices to staff about requests, coverage and class assignments.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_hub;

/**
 * The hub's notices to staff: a decision on their request, a coverage they
 * give or receive, a class they are put on.
 *
 * Sent through the Message API as the hub's notice provider, from the
 * site's support address, so each person chooses how they receive them. A
 * notice that cannot be sent never fails the decision it reports.
 */
class notify {
    /**
     * Send one notice to an active user; a failure is logged, never thrown.
     *
     * @param int $userid Recipient.
     * @param string $subjectkey Hub string for the subject.
     * @param string $bodykey Hub string for the body.
     * @param mixed $a String placeholders.
     * @return void
     */
    public static function send(int $userid, string $subjectkey, string $bodykey, $a = null): void {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid, 'deleted' => 0, 'suspended' => 0]);
        if (!$user) {
            return;
        }
        try {
            $subject = get_string($subjectkey, 'local_meetinghouse_hub', $a);
            $body = get_string($bodykey, 'local_meetinghouse_hub', $a);
            // The provider is registered by the upgrade that ships db/messages.php;
            // until that has run, mail goes out directly so no notice is lost.
            if (!$DB->record_exists('message_providers', ['component' => 'local_meetinghouse_hub', 'name' => 'notice'])) {
                email_to_user($user, \core_user::get_support_user(), $subject, $body, text_to_html($body));
                return;
            }
            $message = new \core\message\message();
            $message->component = 'local_meetinghouse_hub';
            $message->name = 'notice';
            $message->userfrom = \core_user::get_support_user();
            $message->userto = $user;
            $message->subject = $subject;
            $message->fullmessage = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = text_to_html($body);
            $message->smallmessage = $subject;
            $message->notification = 1;
            $message->contexturl = (new \moodle_url('/local/meetinghouse_hub/dashboard.php'))->out(false);
            $message->contexturlname = get_string('pluginname', 'local_meetinghouse_hub');
            message_send($message);
        } catch (\Throwable $e) {
            debugging('local_meetinghouse_hub notify: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }

    /**
     * A decision on a request, to the person who filed it.
     *
     * @param int $userid The requester.
     * @param string $type Request type code (attendance_adjust, behavior_remove, class_coverage, leave, pd).
     * @param bool $approved
     * @param string $notes The reviewer's note, if any.
     */
    public static function decision(int $userid, string $type, bool $approved, string $notes = ''): void {
        $sm = get_string_manager();
        $what = $sm->string_exists('notify_what_' . $type, 'local_meetinghouse_hub')
            ? get_string('notify_what_' . $type, 'local_meetinghouse_hub') : $type;
        self::send($userid, 'notify_decision_subject', 'notify_decision_body', (object) [
            'what' => $what,
            'outcome' => get_string($approved ? 'approved' : 'rejected', 'local_meetinghouse_hub'),
            'notes' => $notes !== '' ? $notes : '-',
            'url' => (new \moodle_url('/local/meetinghouse_hub/dashboard.php'))->out(false),
        ]);
    }

    /**
     * A coverage assignment: the covering teacher hears whom they cover, the
     * covered teacher hears who covers.
     *
     * @param int $requesterid The teacher being covered.
     * @param int $coveredby The covering teacher.
     * @param int $date Midnight of the coverage day.
     */
    public static function coverage(int $requesterid, int $coveredby, int $date): void {
        global $DB;
        $requester = $DB->get_record('user', ['id' => $requesterid]);
        $cover = $DB->get_record('user', ['id' => $coveredby]);
        if (!$requester || !$cover) {
            return;
        }
        // Cover dates are server midnights: shown in the server's zone, they name the same day to everyone.
        $day = \local_meetinghouse_core\schedule_day::format($date, get_string('strftimedaydate', 'langconfig'));
        $url = (new \moodle_url('/local/meetinghouse_hub/dashboard.php'))->out(false);
        self::send(
            $coveredby,
            'notify_cover_subject',
            'notify_cover_body',
            (object) ['teacher' => fullname($requester), 'date' => $day, 'url' => $url]
        );
        self::send(
            $requesterid,
            'notify_covered_subject',
            'notify_covered_body',
            (object) ['teacher' => fullname($cover), 'date' => $day, 'url' => $url]
        );
    }

    /**
     * What one save on Teacher absences changed in cover, told once per
     * person: each cover teacher hears in one notice the days they now cover
     * (with the classes) and the days they no longer cover; the absent
     * teacher hears the cover as it now stands from today on. A save that
     * changed no cover sends nothing. Assign class coverage and an approved
     * request keep their per-day coverage() notice.
     *
     * @param int $absentid The absent teacher.
     * @param int[] $gained Day midnight => cover teacher given the day.
     * @param int[] $lost Day midnight => cover teacher who no longer has it.
     * @param \stdClass[] $days absence::teaching_days() entries keyed by day: the class names, and the
     *     days the absent teacher's summary lists.
     * @param bool $tellabsent Whether the absent teacher hears the cover as it stands (not on a cancel).
     */
    public static function absence_cover(int $absentid, array $gained, array $lost, array $days, bool $tellabsent = true): void {
        global $DB;
        // A change to a day already past corrects the record and tells nobody:
        // no register opens or closes for it.
        $today = \local_meetinghouse_core\schedule_day::today();
        $gained = array_filter($gained, fn($day): bool => (int) $day >= $today, ARRAY_FILTER_USE_KEY);
        $lost = array_filter($lost, fn($day): bool => (int) $day >= $today, ARRAY_FILTER_USE_KEY);
        if (!$gained && !$lost) {
            return;
        }
        $absent = $DB->get_record('user', ['id' => $absentid]);
        if (!$absent) {
            return;
        }
        ksort($gained);
        ksort($lost);
        $url = (new \moodle_url('/local/meetinghouse_hub/dashboard.php'))->out(false);
        $fmt = get_string('strftimedaydate', 'langconfig');
        $date = fn(int $day): string => \local_meetinghouse_core\schedule_day::format($day, $fmt);
        $classes = function (int $day) use ($days): string {
            $out = [];
            foreach ($days[$day]->classes ?? [] as $cl) {
                $out[] = html_entity_decode($cl->label, ENT_QUOTES) . ' (' . implode(', ', $cl->times) . ')';
            }
            return implode('; ', $out);
        };
        $line = fn(int $day, string $what): string => get_string(
            'notify_abs_line',
            'local_meetinghouse_hub',
            (object) ['date' => $date($day), 'what' => $what]
        );
        $people = [];
        foreach ($gained as $day => $coverid) {
            $people[(int) $coverid]['gained'][] = $line((int) $day, $classes((int) $day));
        }
        foreach ($lost as $day => $coverid) {
            $people[(int) $coverid]['lost'][] = $date((int) $day);
        }
        foreach ($people as $coverid => $what) {
            $a = (object) ['teacher' => fullname($absent), 'url' => $url,
                'lines' => implode("\n", $what['gained'] ?? []), 'lostlines' => implode("\n", $what['lost'] ?? [])];
            if (!empty($what['gained']) && !empty($what['lost'])) {
                self::send($coverid, 'notify_abschanged_subject', 'notify_abschanged_body', $a);
            } else if (!empty($what['gained'])) {
                self::send($coverid, 'notify_abscover_subject', 'notify_abscover_body', $a);
            } else {
                self::send($coverid, 'notify_abslost_subject', 'notify_abslost_body', $a);
            }
        }
        if (!$tellabsent) {
            return;
        }
        $standing = [];
        foreach ($days as $day => $td) {
            if ((int) $day < $today) {
                continue;
            }
            $cover = $DB->get_field_sql(
                "SELECT u.id FROM {local_meetinghouse_hub_coverage} c JOIN {user} u ON u.id = c.coveredby
                  WHERE c.requesterid = :uid AND c.coveragedate = :day",
                ['uid' => $absentid, 'day' => (int) $day],
                IGNORE_MULTIPLE
            );
            $name = $cover ? fullname(\core_user::get_user((int) $cover)) : get_string('abs_nocover', 'local_meetinghouse_hub');
            $standing[] = $line((int) $day, $name);
        }
        if ($standing) {
            self::send($absentid, 'notify_abscovered_subject', 'notify_abscovered_body', (object) [
                'lines' => implode("\n", $standing), 'url' => $url,
            ]);
        }
    }

    /**
     * A teacher put on a class's schedule.
     *
     * @param int $userid The teacher.
     * @param \stdClass $class The hub class row.
     * @param int $from First day the rows apply.
     */
    public static function assigned(int $userid, \stdClass $class, int $from): void {
        global $DB;
        $course = $DB->get_record('course', ['id' => $class->courseid], 'id, shortname, fullname');
        $label = ($class->name ?? '') ?: ($DB->get_field('groups', 'name', ['id' => (int) $class->groupid]) ?: '');
        // Sent from pages and tasks alike, so the context is named instead of read off the page.
        $options = ['context' => \context_system::instance()];
        self::send($userid, 'notify_assigned_subject', 'notify_assigned_body', (object) [
            'class' => format_string($label !== '' ? $label : ($course->shortname ?? ''), true, $options),
            'course' => format_string($course->fullname ?? '', true, $options),
            'from' => \local_meetinghouse_core\schedule_day::format($from, get_string('strftimedaydate', 'langconfig')),
            'url' => (new \moodle_url('/local/meetinghouse_hub/dashboard.php'))->out(false),
        ]);
    }
}
