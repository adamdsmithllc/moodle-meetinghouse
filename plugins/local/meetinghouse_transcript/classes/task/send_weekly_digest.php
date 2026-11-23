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

use local_meetinghouse_transcript\weekly_digest;

/**
 * Email each program/client coordinator their weekly digest.
 *
 * Runs Friday morning, after the Sunday to Thursday week. For every program coordinator in
 * local_meetinghouse_transcript_cohort_coords, builds their scoped digest and sends
 * it as an HTML email. Admins/viewall users are NOT emailed - they can
 * open the page on demand. Client-type coordinators are NOT emailed: the
 * digest is internal.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class send_weekly_digest extends \core\task\scheduled_task {
    /**
     * Return the task name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_send_weekly_digest', 'local_meetinghouse_transcript');
    }

    /**
     * Send the weekly digest to every program coordinator.
     */
    public function execute(): void {
        global $DB, $CFG;

        mtrace('Weekly digest: building recipient list...');

        $userids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid FROM {local_meetinghouse_transcript_cohort_coords} WHERE coord_type = 'program'"
        );
        if (empty($userids)) {
            mtrace('  No coordinators assigned, nothing to send.');
            return;
        }

        $sent = 0;
        $skipped = 0;
        $errors = 0;
        foreach ($userids as $uid) {
            $user = $DB->get_record('user', ['id' => $uid, 'deleted' => 0,
                'suspended' => 0], '*');
            if (!$user || empty($user->email)) {
                $skipped++;
                continue;
            }
            // The digest goes only to someone who could open the digest page itself.
            $syscontext = \context_system::instance();
            if (
                !is_siteadmin($uid)
                    && !has_capability('local/meetinghouse_transcript:manage', $syscontext, $uid)
                    && !has_capability('local/meetinghouse_transcript:viewall', $syscontext, $uid)
                    && !\local_meetinghouse_transcript\report_access::can(
                        'local/meetinghouse_transcript:viewcohortreports',
                        (int) $uid
                    )
            ) {
                $skipped++;
                continue;
            }

            try {
                $payload = weekly_digest::build((int) $uid);
                if ($payload === null || empty($payload->cohorts)) {
                    $skipped++;
                    continue;
                }

                $subject = get_string('wd_email_subject', 'local_meetinghouse_transcript');

                $body = '<p>' . get_string(
                    'wd_email_greeting',
                    'local_meetinghouse_transcript',
                    s(fullname($user))
                ) . '</p>';
                $body .= weekly_digest::render_html($payload);

                // Deep links.
                $pageurl = new \moodle_url('/local/meetinghouse_transcript/weekly_digest.php');
                $body .= '<p style="margin-top:20px;font-size:12px;color:#6c757d">'
                    . get_string(
                        'wd_email_footer',
                        'local_meetinghouse_transcript',
                        $pageurl->out(false)
                    )
                    . '</p>';

                // Use plain email_to_user with html body.
                $plain = html_to_text($body);
                $from = \core_user::get_noreply_user();

                $ok = email_to_user($user, $from, $subject, $plain, $body);
                if ($ok) {
                    $sent++;
                } else {
                    $errors++;
                    // The id, not the address: the cron log is kept outside Moodle's privacy tools.
                    mtrace('  Failed for user ' . $uid);
                }
            } catch (\Throwable $e) {
                $errors++;
                mtrace('  Error for user ' . $uid . ': ' . $e->getMessage());
            }
        }

        mtrace("Weekly digest: sent={$sent}, skipped={$skipped}, errors={$errors}.");
    }
}
