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
 * Dashboard block for the pm_leadteacher role.
 *
 * Surfaces the approval
 * queues, grade entry, attendance oversight, and student tools that a
 * lead teacher needs to deputize for the program director. Every link
 * is capability-gated so the block degrades cleanly if a permission is
 * later removed from the role.
 *
 * @package    block_meetinghouse_leadteacher
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class block_meetinghouse_leadteacher extends block_base {
    /**
     * Set the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_meetinghouse_leadteacher');
    }

    /**
     * Page formats the block can be added to.
     *
     * @return array
     */
    public function applicable_formats(): array {
        return ['my' => true, 'site-index' => true, 'course-view' => false, 'mod' => false];
    }

    /**
     * Whether a page may hold more than one instance.
     *
     * @return bool
     */
    public function instance_allow_multiple(): bool {
        return false;
    }

    /**
     * Whether the block has site settings.
     *
     * @return bool
     */
    public function has_config(): bool {
        return false;
    }

    /**
     * Build the block content, with a notice in its place if building fails.
     *
     * @return stdClass|null
     */
    public function get_content(): ?object {
        if ($this->content !== null) {
            return $this->content;
        }

        $this->content = new stdClass();
        $this->content->text = '';
        $this->content->footer = '';
        try {
            $this->content->text = $this->build_content();
        } catch (\Throwable $e) {
            $this->content->text = html_writer::tag(
                'p',
                get_string('block_unavailable', 'block_meetinghouse_leadteacher'),
                ['class' => 'small text-muted']
            );
            debugging('block_meetinghouse_leadteacher: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $this->content;
    }

    /**
     * Render the block for the logged-in user.
     *
     * @return string HTML
     */
    private function build_content(): string {
        global $DB, $OUTPUT;

        $syscontext = context_system::instance();

        // The block belongs to lead teachers (and admins). The password
        // reset capability is the role's signature permission.
        if (
            !has_capability('local/meetinghouse_transcript:resetstudentpassword', $syscontext, null, false)
            && !has_capability('local/meetinghouse_hub:reviewattendancerequests', $syscontext, null, false)
        ) {
            return '';
        }

        $dbman = $DB->get_manager();
        $html = '';

        // Sections and links ordered alphabetically.

        // Approvals section.
        $approvals = '';

        if (
            has_capability('local/meetinghouse_transcript:manageabsences', $syscontext, null, false)
            && $dbman->table_exists('local_meetinghouse_transcript_absences')
        ) {
            $pending = 0;
            if (class_exists('\local_meetinghouse_transcript\school_scope')) {
                // Ruling X12: count only the viewer's schools; a site admin counts all.
                [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('a.userid', 'pa');
                $pending = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_absences} a
                    WHERE a.status = 'pending'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
            }
            $approvals .= $this->link(
                '/local/meetinghouse_transcript/absence_review.php',
                [],
                'i/checkedcircle',
                get_string('absence_review', 'block_meetinghouse_leadteacher'),
                $pending
            );
        }

        if (
            (has_capability('local/meetinghouse_hub:reviewattendancerequests', $syscontext, null, false)
                || has_capability('local/meetinghouse_hub:manage', $syscontext, null, false))
            && $dbman->table_exists('local_meetinghouse_hub_requests')
        ) {
            // Teachers file these, so the count follows their school, as the
            // review page does; a site admin counts all. Without the scope
            // class nothing is counted, never every school's requests.
            [$scopesql, $scopeparams] = class_exists('\\local_meetinghouse_hub\\school_scope')
                ? \local_meetinghouse_hub\school_scope::for_user()->staff_sql('r.userid', 'pr')
                : ['1=0', []];
            $pending = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_hub_requests} r
                WHERE r.status = 'pending' AND r.requesttype IN ('attendance_adjust', 'behavior_remove')
                  AND {$scopesql}", $scopeparams);
            $approvals .= $this->link(
                '/local/meetinghouse_hub/request_review.php',
                [],
                'i/reload',
                get_string('attendance_change_requests', 'block_meetinghouse_leadteacher'),
                $pending
            );
        }

        if (
            has_capability('local/meetinghouse_transcript:reviewinfochange', $syscontext, null, false)
            && $dbman->table_exists('local_meetinghouse_transcript_info_changes')
        ) {
            // Ruling X12, as for absences: the viewer's schools only.
            [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('ic.userid', 'pic');
            $pending = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_info_changes} ic
                WHERE ic.status = 'pending'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
            $approvals .= $this->link(
                '/local/meetinghouse_transcript/info_change_review.php',
                [],
                'i/edit',
                get_string('profile_change_requests', 'block_meetinghouse_leadteacher'),
                $pending
            );
        }

        $html .= $this->section(get_string('sec_approvals', 'block_meetinghouse_leadteacher'), $approvals);

        // Attendance section.
        $attendance = '';
        $canviewall = has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false);

        if (
            has_capability('mod/mhattendance:viewall', $syscontext, null, false)
            || has_capability('mod/mhattendance:audit', $syscontext, null, false)
        ) {
            $attendance .= $this->link(
                '/mod/mhattendance/classes.php',
                [],
                'i/course',
                get_string('class_attendance', 'block_meetinghouse_leadteacher')
            );
        }
        if ($canviewall) {
            $attendance .= $this->link(
                '/local/meetinghouse_transcript/attendance_summary.php',
                [],
                'i/grades',
                get_string('attendance_summary', 'block_meetinghouse_leadteacher')
            );
        }
        if (
            $canviewall
            || has_capability('local/meetinghouse_transcript:manageabsences', $syscontext, null, false)
        ) {
            $attendance .= $this->link(
                '/mod/mhattendance/audit_all.php',
                [],
                'i/warning',
                get_string('overdue_attendance', 'block_meetinghouse_leadteacher')
            );
        }

        $html .= $this->section(get_string('sec_attendance', 'block_meetinghouse_leadteacher'), $attendance);

        // Grades and Exams section.
        $grades = '';

        if (
            has_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext, null, false)
            && $dbman->table_exists('local_meetinghouse_transcript_exam_schemes')
        ) {
            [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::cohort_in_sql('s.cohortid', 'pds');
            $drafts = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_exam_schemes} s
                WHERE s.state = 'draft'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
            $grades .= $this->link(
                '/local/meetinghouse_transcript/release_grades.php',
                [],
                'i/checked',
                get_string('exam_grade_release', 'block_meetinghouse_leadteacher'),
                $drafts,
                'bg-warning text-dark'
            );
        }
        // Class progress asks for both rights and belongs to the admin block.
        if (
            $canviewall
            && class_exists('\\block_meetinghouse_admin\\output\\class_progress_page')
            && has_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext, null, false)
        ) {
            $grades .= $this->link(
                \block_meetinghouse_admin\output\class_progress_page::URL,
                [],
                'i/report',
                get_string('classprogress', 'block_meetinghouse_admin')
            );
        }
        if ($canviewall) {
            $grades .= $this->link(
                '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php',
                [],
                'i/report',
                get_string('exam_reviews', 'block_meetinghouse_leadteacher')
            );
            $grades .= $this->link(
                '/local/meetinghouse_transcript/grade_distribution.php',
                [],
                'i/grades',
                get_string('grade_distribution', 'block_meetinghouse_leadteacher')
            );
        }
        if (has_capability('local/meetinghouse_transcript:enterexamgrades', $syscontext, null, false)) {
            $grades .= $this->link(
                '/local/meetinghouse_transcript/enter_grades_pick.php',
                [],
                'i/grades',
                get_string('grade_entry', 'block_meetinghouse_leadteacher')
            );
        }
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_integrity')
            && \local_meetinghouse_transcript\exam_integrity::can_flag()
        ) {
            $grades .= $this->link(
                '/local/meetinghouse_transcript/exam_integrity.php',
                [],
                'i/flagged',
                get_string('es_int_all', 'local_meetinghouse_transcript')
            );
        }
        // The exam schedule arrived in a later transcript release than the
        // rest, so its class and capability are checked before use.
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_schedule_engine')
            && $dbman->table_exists('local_meetinghouse_transcript_exam_sittings')
        ) {
            if (\local_meetinghouse_transcript\exam_schedule_engine::can_view()) {
                $grades .= $this->link(
                    '/local/meetinghouse_transcript/exam_schedule.php',
                    [],
                    'i/calendar',
                    get_string('exam_schedule', 'block_meetinghouse_leadteacher')
                );
            }
            if (
                get_capability_info('local/meetinghouse_transcript:manageexamsettings')
                && has_capability('local/meetinghouse_transcript:manageexamsettings', $syscontext, null, false)
            ) {
                $grades .= $this->link(
                    '/local/meetinghouse_transcript/exam_quizmap.php',
                    [],
                    'i/link',
                    get_string('exam_quizmap', 'block_meetinghouse_leadteacher')
                );
                $grades .= $this->link(
                    '/local/meetinghouse_transcript/exam_settings.php',
                    [],
                    'i/settings',
                    get_string('exam_settings', 'block_meetinghouse_leadteacher')
                );
            }
        }

        if (
            class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager')
            && \local_meetinghouse_transcript\exam_makeup_manager::can_open()
        ) {
            $grades .= $this->link(
                '/local/meetinghouse_transcript/exam_makeups.php',
                [],
                'i/calendar',
                get_string('makeups', 'local_meetinghouse_transcript')
            );
        }

        if (class_exists('\\local_meetinghouse_transcript\\rating_scales')) {
            $grades .= $this->link(
                '/local/meetinghouse_transcript/scales.php',
                [],
                'i/scales',
                get_string('rscales', 'local_meetinghouse_transcript')
            );
        }

        $html .= $this->section(get_string('sec_grades', 'block_meetinghouse_leadteacher'), $grades);

        // Students section.
        $students = '';

        if ($canviewall) {
            $students .= $this->link(
                '/local/meetinghouse_transcript/at_risk.php',
                [],
                'i/warning',
                get_string('at_risk_students', 'block_meetinghouse_leadteacher')
            );
        }
        if (has_capability('local/meetinghouse_transcript:resetstudentpassword', $syscontext, null, false)) {
            $students .= $this->link(
                '/local/meetinghouse_transcript/reset_student_password.php',
                [],
                'i/key',
                get_string('reset_student_password', 'block_meetinghouse_leadteacher')
            );
        }

        $html .= $this->section(get_string('sec_students', 'block_meetinghouse_leadteacher'), $students);

        if ($html === '') {
            return '<p class="small text-muted">'
                . get_string('nothing_to_show', 'block_meetinghouse_leadteacher') . '</p>';
        }

        return '<div class="ltp-grid">' . $html . '</div>';
    }

    /**
     * Render one section if it has any links.
     *
     * @param string $heading Section heading
     * @param string $links Link HTML for the section
     * @return string HTML, empty when there are no links
     */
    private function section(string $heading, string $links): string {
        if ($links === '') {
            return '';
        }
        return '<div class="ltp-section">'
            . '<div class="ltp-header small text-uppercase text-muted fw-bold mb-1">'
            . $heading . '</div>' . $links . '</div>';
    }

    /**
     * Render one capability-gated link line with an optional count badge.
     *
     * @param string $path Page path
     * @param array $params URL parameters
     * @param string $icon Core pix icon name
     * @param string $label Link text
     * @param int|null $count Badge count, no badge when null or 0
     * @param string $badgeclass Badge CSS class
     * @return string HTML
     */
    private function link(
        string $path,
        array $params,
        string $icon,
        string $label,
        ?int $count = null,
        string $badgeclass = 'bg-danger'
    ): string {
        global $OUTPUT;

        $badge = '';
        if ($count !== null && $count > 0) {
            $badge = ' <span class="badge ' . $badgeclass . '">' . $count . '</span>';
        }
        return '<a href="' . (new moodle_url($path, $params))->out(false)
            . '" class="small d-block py-1 text-decoration-none">'
            . $OUTPUT->pix_icon($icon, '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
            . ' ' . $label . $badge . '</a>';
    }
}
