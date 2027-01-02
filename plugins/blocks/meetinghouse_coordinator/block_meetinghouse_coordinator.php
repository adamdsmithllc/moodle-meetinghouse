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
 * Coordinator dashboard block: cohort cards, report links, program schedule and alerts.
 *
 * @package    block_meetinghouse_coordinator
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class block_meetinghouse_coordinator extends block_base {
    /**
     * Set the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_meetinghouse_coordinator');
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
        global $USER, $DB, $OUTPUT;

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
                get_string('block_unavailable', 'block_meetinghouse_coordinator'),
                ['class' => 'small text-muted']
            );
            debugging('block_meetinghouse_coordinator: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $this->content;
    }

    /**
     * Render the block for the logged-in user.
     *
     * @return string HTML
     */
    private function build_content(): string {
        return $this->render_for_user(null);
    }

    /**
     * Render the block content for a specific user. Used by the admin
     * preview page.
     *
     * @param int|null $previewuserid Render as this user. Only honored for siteadmins.
     */
    public function render_for_user(?int $previewuserid): string {
        global $USER, $DB, $OUTPUT;

        // Public for the admin preview page: anyone else gets their own block.
        if ($previewuserid !== null && !is_siteadmin()) {
            $previewuserid = null;
        }
        $isadminpreview = ($previewuserid !== null && is_siteadmin());

        // Siteadmin on their own dashboard: render admin preview mode
        // with a coord-picker instead of hiding the block entirely.
        if ($previewuserid === null && is_siteadmin()) {
            return $this->render_admin_preview_mode();
        }

        $syscontext = context_system::instance();
        // The viewall gate should still apply to the *viewer*, not the
        // previewed user (any admin can preview any coord).
        if (
            !$isadminpreview
            && !has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)
        ) {
            return '';
        }

        $targetuserid = $previewuserid ?? (int) $USER->id;

        // Get cohorts visible to the target user.
        $cohorts = $this->get_visible_cohorts($targetuserid, !$isadminpreview);
        if (empty($cohorts)) {
            // The real viewer gets the plain no-school notice the report
            // pages use; the block's own string stays for admin previews.
            $empty = (!$isadminpreview && class_exists('\local_meetinghouse_transcript\school_scope')
                && \local_meetinghouse_transcript\school_scope::is_empty())
                ? \local_meetinghouse_transcript\school_scope::empty_notice()
                : get_string('no_cohorts', 'block_meetinghouse_coordinator');
            return '<p class="small text-muted">' . $empty . '</p>';
        }

        $html = '';

        // Sections ordered alphabetically by heading.

        // Cohort dashboards section (Quick Dashboards).
        $html .= '<div class="cp-section">';
        $html .= '<div class="cp-header small text-uppercase text-muted fw-bold mb-1">'
            . get_string('quick_dashboards', 'block_meetinghouse_coordinator') . '</div>';

        foreach ($cohorts as $c) {
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $c->id]
            ))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/dashboard', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . format_string($c->name) . '</a>';
        }
        $html .= '</div>';

        // Reports and exports section.
        // Links ordered alphabetically within section.
        $syscontext = context_system::instance();
        $cangenerate = has_capability('local/meetinghouse_transcript:generate', $syscontext, null, false);

        $html .= '<div class="cp-section">';
        $html .= '<div class="cp-header small text-uppercase text-muted fw-bold mb-2">'
            . get_string('reports', 'block_meetinghouse_coordinator') . '</div>';

        // Absence management links.
        if (has_capability('local/meetinghouse_transcript:manageabsences', $syscontext, null, false)) {
            $dbman = $DB->get_manager();
            if ($dbman->table_exists('local_meetinghouse_transcript_absences')) {
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/absence_report.php'))->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                    . ' ' . get_string('absence_report', 'block_meetinghouse_coordinator') . '</a>';

                $pendingcount = 0;
                if (class_exists('\local_meetinghouse_transcript\school_scope')) {
                    // Ruling X12: count only the viewer's schools; a site admin counts all.
                    [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('a.userid', 'pa');
                    $pendingcount = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_absences} a
                        WHERE a.status = 'pending'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
                }
                $badge = $pendingcount > 0
                    ? ' <span class="badge bg-danger">' . $pendingcount . '</span>' : '';
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/absence_review.php'))->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon('i/checkedcircle', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                    . ' ' . get_string('absence_review', 'block_meetinghouse_coordinator') . $badge . '</a>';
            }
        }

        // Info change review.
        if (has_capability('local/meetinghouse_transcript:reviewinfochange', $syscontext, null, false)) {
            $dbman = $DB->get_manager();
            if ($dbman->table_exists('local_meetinghouse_transcript_info_changes')) {
                // Ruling X12, as for absences: the viewer's schools only.
                [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::user_in_sql('ic.userid', 'pic');
                $icpending = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_info_changes} ic
                    WHERE ic.status = 'pending'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
                $icbadge = $icpending > 0
                    ? ' <span class="badge bg-danger">' . $icpending . '</span>' : '';
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/info_change_review.php'))->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon('i/edit', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                    . ' ' . get_string('info_change_review', 'block_meetinghouse_coordinator') . $icbadge . '</a>';
            }
        }

        if (has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/analytics.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/dashboard', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('analytics', 'block_meetinghouse_coordinator') . '</a>';
        }

        // At-risk students - shown if the user coordinates at least one
        // cohort or has viewall capability.
        $showatrisk = has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)
            || has_capability('local/meetinghouse_transcript:manageabsences', $syscontext, null, false)
            || $DB->record_exists(
                'local_meetinghouse_transcript_cohort_coords',
                ['userid' => $targetuserid]
            );
        if ($showatrisk) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/at_risk.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/warning', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('at_risk_students', 'block_meetinghouse_coordinator') . '</a>';
        }

        // Attendance summary - same visibility rule as at-risk.
        if ($showatrisk) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/attendance_summary.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/grades', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('attendance_summary', 'block_meetinghouse_coordinator') . '</a>';
        }

        // Class progress - the page asks for both rights; a client holds only the first.
        if (
            class_exists('\\block_meetinghouse_admin\\output\\class_progress_page')
            && has_capability('local/meetinghouse_transcript:viewall', $syscontext, $targetuserid, false)
            && has_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext, $targetuserid, false)
        ) {
            $html .= '<a href="' . (new moodle_url(\block_meetinghouse_admin\output\class_progress_page::URL))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('classprogress', 'block_meetinghouse_admin') . '</a>';
        }

        // Exam grade release - draft-pending count badge.
        if (has_capability('local/meetinghouse_transcript:releaseexamgrades', $syscontext, null, false)) {
            $dbman = $DB->get_manager();
            if ($dbman->table_exists('local_meetinghouse_transcript_exam_schemes')) {
                [$scopesql, $scopeparams] = \local_meetinghouse_transcript\school_scope::cohort_in_sql('s.cohortid', 'pds');
                $pendingcount = $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_exam_schemes} s
                    WHERE s.state = 'draft'" . ($scopesql === '' ? '' : " AND {$scopesql}"), $scopeparams);
                $badge = $pendingcount > 0
                    ? ' <span class="badge bg-warning text-dark">' . $pendingcount . '</span>'
                    : '';
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/release_grades.php'))->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon('i/checked', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                    . ' ' . get_string('exam_grade_release', 'block_meetinghouse_coordinator')
                    . $badge . '</a>';
            }
        }

        // Exam review reports - cohort-tier triage view. Visible if the
        // user coordinates at least one cohort, or has viewall.
        $showexamrev = (has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)
            || $DB->record_exists(
                'local_meetinghouse_transcript_cohort_coords',
                ['userid' => $targetuserid]
            ))
            // The report itself asks for one of these, so the link is not offered without it.
            && (has_capability('local/meetinghouse_transcript:viewexamreview_admin', $syscontext, $targetuserid)
                || \local_meetinghouse_transcript\report_access::can(
                    'local/meetinghouse_transcript:viewexamreview_coordinator',
                    $targetuserid
                ));
        if ($showexamrev) {
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php'
            ))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon(
                    'i/report',
                    '',
                    'moodle',
                    ['class' => 'icon', 'style' => 'width:14px']
                )
                . ' ' . get_string('exam_reviews', 'block_meetinghouse_coordinator')
                . '</a>';
        }

        // Admin-tier exam tools - psychometric report and flag-quizzes UI.
        // Gated to users with the admin examreview capability (manager
        // archetype). Surfaced here as a convenience shortcut in addition
        // to the canonical Site admin -> Reports entries.
        if (
            has_capability(
                'local/meetinghouse_transcript:viewexamreview_admin',
                $syscontext,
                null,
                false
            )
        ) {
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/admin_exam_psychometrics.php'
            ))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon(
                    'i/scales',
                    '',
                    'moodle',
                    ['class' => 'icon', 'style' => 'width:14px']
                )
                . ' ' . get_string(
                    'exam_psychometrics',
                    'block_meetinghouse_coordinator'
                )
                . '</a>';
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/examrev_flag_quizzes.php'
            ))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon(
                    'i/flagged',
                    '',
                    'moodle',
                    ['class' => 'icon', 'style' => 'width:14px']
                )
                . ' ' . get_string('flag_exams', 'block_meetinghouse_coordinator')
                . '</a>';
        }

        if ($cangenerate) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/generate.php', ['format' => 'csv']))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/export', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('export_csv', 'block_meetinghouse_coordinator') . '</a>';

            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/generate.php',
                ['format' => 'certificate']
            ))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/badge', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('generate_certificate', 'block_meetinghouse_coordinator') . '</a>';

            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/generate.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('a/download_all', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('generate_transcript', 'block_meetinghouse_coordinator') . '</a>';
        }

        // Grade distribution - same visibility as at-risk.
        if ($showatrisk) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/grade_distribution.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/grades', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('grade_distribution', 'block_meetinghouse_coordinator') . '</a>';
        }

        // Makeup exams - shown by the page's own test.
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager')
            && \local_meetinghouse_transcript\exam_makeup_manager::can_open($targetuserid)
        ) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/exam_makeups.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/calendar', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('makeups', 'local_meetinghouse_transcript') . '</a>';
        }

        // Unified overdue attendance audit - coordinator-level visibility.
        if (
            has_capability('local/meetinghouse_transcript:manageabsences', $syscontext, null, false)
            || has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)
        ) {
            $html .= '<a href="' . (new moodle_url('/mod/mhattendance/audit_all.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/warning', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('overdue_attendance', 'block_meetinghouse_coordinator') . '</a>';
        }

        // Placement results - same visibility as at-risk.
        if ($showatrisk) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/placement_results.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/scales', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('placement_results', 'block_meetinghouse_coordinator') . '</a>';
        }

        if (class_exists('\\local_meetinghouse_transcript\\rating_scales')) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/scales.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/scales', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('rscales', 'local_meetinghouse_transcript') . '</a>';
        }

        $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/index.php'))->out(false)
            . '" class="small d-block py-1 text-decoration-none">'
            . $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
            . ' ' . get_string('recent_transcripts', 'block_meetinghouse_coordinator') . '</a>';

        $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/verify.php'))->out(false)
            . '" class="small d-block py-1 text-decoration-none">'
            . $OUTPUT->pix_icon('i/valid', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
            . ' ' . get_string('verify', 'block_meetinghouse_coordinator') . '</a>';

        // Weekly digest - same visibility rule as at-risk.
        if ($showatrisk) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/weekly_digest.php'))->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/email', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('weekly_digest', 'block_meetinghouse_coordinator') . '</a>';
        }

        $html .= '</div>';

        // Your Cohorts section.
        $html .= '<div class="cp-section cp-wide">';
        $html .= '<div class="cp-header small text-uppercase text-muted fw-bold mb-2">'
            . get_string('your_cohorts', 'block_meetinghouse_coordinator') . '</div>';

        // The class assignment sheet is a hub page; the link goes only to
        // those the hub lets in.
        $canopenclasses = has_capability('local/meetinghouse_hub:viewclasses', $syscontext)
            || has_capability('local/meetinghouse_hub:manageschedule', $syscontext);
        $html .= '<div class="cp-cohort-grid">';
        foreach ($cohorts as $c) {
            $membercount = $DB->count_records('cohort_members', ['cohortid' => $c->id]);
            $warnings = $this->get_warning_count($c->id);

            $html .= '<div class="cp-cohort-card p-2" style="background:rgba(0,0,0,0.02);border-radius:6px">';
            $html .= '<div class="d-flex justify-content-between align-items-center">';
            $html .= '<strong class="small">' . format_string($c->name) . '</strong>';
            $html .= '<span class="badge text-bg-secondary">' . $membercount . '</span>';
            $html .= '</div>';

            $stats = $this->get_cohort_quick_stats($c->id);
            if ($stats) {
                $html .= '<div class="d-flex gap-2 mt-1" style="font-size:0.7rem">';
                if ($stats->avg_attendance !== null) {
                    $html .= '<span title="' . s(get_string('avg_attendance_title', 'block_meetinghouse_coordinator')) . '">'
                        . get_string('avg_attendance_short', 'block_meetinghouse_coordinator', s($stats->avg_attendance))
                        . '</span>';
                }
                if ($stats->avg_grade !== null) {
                    $html .= '<span title="' . s(get_string('avg_grade_title', 'block_meetinghouse_coordinator')) . '">'
                        . get_string('avg_grade_short', 'block_meetinghouse_coordinator', s($stats->avg_grade))
                        . '</span>';
                }
                if ($warnings > 0) {
                    $html .= '<span class="text-danger" title="'
                        . s(get_string('at_risk_students', 'block_meetinghouse_coordinator')) . '">&#9888; '
                        . get_string('at_risk_short', 'block_meetinghouse_coordinator', (int) $warnings) . '</span>';
                }
                $html .= '</div>';
            }

            $html .= '<div class="d-flex flex-wrap gap-2 mt-2" style="font-size:0.75rem">';
            if ($canopenclasses) {
                $html .= '<a href="' . (new moodle_url(
                    '/local/meetinghouse_hub/class_assignments.php',
                    ['cohortid' => $c->id]
                ))->out(false)
                    . '" class="text-decoration-none">'
                    . get_string('class_assignments', 'block_meetinghouse_coordinator') . '</a>';
            }
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/cohort_report.php',
                ['cohortid' => $c->id]
            ))->out(false)
                . '" class="text-decoration-none">' . get_string('cohort_report', 'block_meetinghouse_coordinator') . '</a>';
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $c->id]
            ))->out(false)
                . '" class="text-decoration-none">' . get_string('dashboard', 'block_meetinghouse_coordinator') . '</a>';
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/program_schedule.php',
                ['cohortid' => $c->id]
            ))->out(false)
                . '" class="text-decoration-none">' . get_string('schedule', 'block_meetinghouse_coordinator') . '</a>';
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/warnings.php',
                ['cohortid' => $c->id]
            ))->out(false)
                . '" class="text-decoration-none">' . get_string('warnings', 'block_meetinghouse_coordinator') . '</a>';
            $html .= '</div>';
            $html .= '</div>';
        }
        $html .= '</div></div>';

        return '<div class="cp-grid">' . $html . '</div>';
    }

    /**
     * Cohorts the block lists for $uid: their direct coordinator
     * assignments plus, for the real viewer, their school's cohorts. The
     * real viewer's direct assignments are held to their school too, so a
     * coordinator removed from a school loses that school's cohorts even
     * while the assignment row remains. An admin previewing another
     * coordinator sees that person's direct assignments as recorded; the
     * school lookup is session-bound and the admin sees everything anyway.
     *
     * @param int $uid User the block is rendered for
     * @param bool $realviewer True when $uid is the logged-in user
     */
    private function get_visible_cohorts(int $uid, bool $realviewer): array {
        global $DB;

        try {
            $dbman = $DB->get_manager();
            $directcohorts = [];
            if ($dbman->table_exists('local_meetinghouse_transcript_cohort_coords')) {
                $directcohorts = $DB->get_records_sql(
                    "SELECT c.* FROM {cohort} c
                       JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
                      WHERE cc.userid = :userid
                      ORDER BY c.name",
                    ['userid' => $uid]
                );
            }

            $tenantcohorts = [];
            if ($realviewer && class_exists('\local_meetinghouse_transcript\school_scope')) {
                $directcohorts = \local_meetinghouse_transcript\school_scope::filter_cohorts($directcohorts);
                $tenantcohorts = \local_meetinghouse_transcript\school_scope::cohorts();
            }

            $merged = $directcohorts + $tenantcohorts;
            uasort($merged, fn($a, $b) => strcmp($a->name, $b->name));
            return $merged;
        } catch (\Throwable $e) {
            debugging('block_meetinghouse_coordinator: cohort list failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }

    /**
     * Count the at-risk students in a cohort, or 0 when the count cannot be had.
     *
     * @param int $cohortid Cohort id
     * @return int
     */
    private function get_warning_count(int $cohortid): int {
        try {
            if (class_exists('\local_meetinghouse_transcript\early_warning')) {
                // Lightweight aggregate-based count, not the full
                // per-student warning pipeline. The per-student version
                // walks every cohort member through ~30 queries each;
                // on a dashboard with multiple cohorts this used to be
                // a major contributor to the slow load.
                return \local_meetinghouse_transcript\early_warning::get_cohort_at_risk_count($cohortid);
            }
        } catch (\Throwable $e) {
            // The card still renders without the count; the failure goes to the developer.
            debugging('block_meetinghouse_coordinator: at-risk count failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return 0;
    }

    /**
     * Average attendance and grade for a cohort card.
     *
     * @param int $cohortid Cohort id
     * @return stdClass|null Null when the stats are not available
     */
    private function get_cohort_quick_stats(int $cohortid): ?object {
        try {
            if (class_exists('\local_meetinghouse_transcript\cohort_analytics')) {
                // Lightweight aggregate - avg_attendance and avg_grade
                // only. Replaces a former call to get_portal_data() that
                // ran the full dashboard pipeline (data_collector per
                // student per cohort), which on the admin dashboard
                // ballooned to ~100k DB queries when the block iterates
                // every cohort.
                return \local_meetinghouse_transcript\cohort_analytics::get_quick_stats($cohortid);
            }
        } catch (\Throwable $e) {
            // The card still renders without the averages; the failure goes to the developer.
            debugging('block_meetinghouse_coordinator: quick stats failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
        return null;
    }

    /**
     * Render the block in admin-preview mode: show a coordinator
     * picker at the top and render the block body for the selected
     * coordinator. Candidate list comes from
     * local_meetinghouse_transcript_cohort_coords assignments.
     */
    private function render_admin_preview_mode(): string {
        global $DB;

        // The choice is stored, so a link without the session key must not change it.
        $setid = optional_param('set_admin_coord', 0, PARAM_INT);
        if (
            $setid > 0 && confirm_sesskey() &&
            $DB->record_exists('user', ['id' => $setid, 'deleted' => 0])
        ) {
            set_user_preference('block_meetinghouse_coordinator_adminpreview', $setid);
        }

        $previewid = (int) get_user_preferences('block_meetinghouse_coordinator_adminpreview', 0);

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_meetinghouse_transcript_cohort_coords')) {
            return '<p class="small text-muted">'
                . get_string('adminpreview_no_coords', 'block_meetinghouse_coordinator')
                . '</p>';
        }

        $coords = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.firstname, u.lastname
               FROM {user} u
               JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.userid = u.id
              WHERE u.deleted = 0 AND u.suspended = 0
           ORDER BY u.firstname ASC, u.lastname ASC",
            [],
            0,
            500
        );

        if (empty($coords)) {
            return '<p class="small text-muted">'
                . get_string('adminpreview_no_coords', 'block_meetinghouse_coordinator')
                . '</p>';
        }
        if (!$previewid || !isset($coords[$previewid])) {
            $previewid = (int) array_key_first($coords);
        }

        $pageurl = ($this->page && $this->page->url) ? clone $this->page->url : new moodle_url('/my/');
        $pageurl->remove_params('set_admin_coord', 'sesskey');
        $action = $pageurl->out_omit_querystring();

        $html = '<form method="get" action="' . s($action)
            . '" class="mb-2 p-2 rounded"'
            . ' style="background:#fff3cd;border:1px solid #ffeaa7">';
        foreach ($pageurl->params() as $k => $v) {
            $html .= '<input type="hidden" name="' . s($k)
                . '" value="' . s($v) . '">';
        }
        $selectid = html_writer::random_id('mhcoordpreview');
        $html .= '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        $html .= '<label class="small fw-semibold d-block mb-1" for="' . $selectid . '">';
        $html .= get_string('adminpreview_label_coord', 'block_meetinghouse_coordinator');
        $html .= '</label>';
        $html .= '<div class="d-flex flex-wrap gap-2">';
        $html .= '<select name="set_admin_coord" id="' . $selectid . '"'
            . ' class="form-select form-select-sm w-auto">';
        foreach ($coords as $c) {
            $sel = ($c->id == $previewid) ? ' selected' : '';
            $label = trim($c->firstname . ' ' . $c->lastname);
            $html .= '<option value="' . (int) $c->id . '"' . $sel . '>'
                . s($label) . '</option>';
        }
        $html .= '</select>';
        $html .= '<button type="submit" class="btn btn-secondary btn-sm">'
            . get_string('adminpreview_submit', 'block_meetinghouse_coordinator') . '</button></div>';
        $html .= '</form>';

        try {
            $body = $this->render_for_user($previewid);
        } catch (\Throwable $e) {
            $body = '<p class="small text-danger">'
                . s($e->getMessage()) . '</p>';
        }
        if (trim($body) === '') {
            $body = '<p class="small text-muted">'
                . get_string('adminpreview_empty', 'block_meetinghouse_coordinator')
                . '</p>';
        }

        return $html . $body;
    }
}
