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
 * Student dashboard block: scores, progress, upcoming classes and attendance.
 *
 * @package    block_meetinghouse_student
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class block_meetinghouse_student extends block_base {
    /**
     * Set the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_meetinghouse_student');
    }

    /**
     * Page formats the block can be added to.
     *
     * @return array
     */
    public function applicable_formats(): array {
        return ['my' => true, 'site-index' => true, 'course-view' => true, 'mod' => false];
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
                get_string('block_unavailable', 'block_meetinghouse_student'),
                ['class' => 'small text-muted']
            );
            debugging('block_meetinghouse_student: ' . $e->getMessage(), DEBUG_DEVELOPER);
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
     * preview page. When $previewuserid is null, falls back to the
     * logged-in user and applies the normal auto-hide gating.
     *
     * @param int|null $previewuserid Render as this user. Only honored for siteadmins.
     * @return string HTML
     */
    public function render_for_user(?int $previewuserid): string {
        global $USER, $DB, $OUTPUT;

        // The method is public for the admin preview page, so a caller who is
        // not a site admin must never get another user's grades or attendance.
        if ($previewuserid !== null && !is_siteadmin()) {
            $previewuserid = null;
        }

        // Apply auto-hide gate unless an admin is explicitly previewing
        // OR the admin is on their own dashboard (new: show with picker).
        $isadminpreview = ($previewuserid !== null && is_siteadmin());
        $syscontext = context_system::instance();

        // Siteadmin on their own dashboard: render admin preview mode
        // with a user picker instead of hiding the block entirely.
        if ($previewuserid === null && is_siteadmin()) {
            return $this->render_admin_preview_mode();
        }

        if (!$isadminpreview) {
            if (has_capability('local/meetinghouse_transcript:manage', $syscontext, null, false)) {
                return '';
            }
            if (has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)) {
                return '';
            }
        }

        $targetuserid = $previewuserid ?? (int) $USER->id;

        if (!$isadminpreview) {
            // Check if user is a teacher in any course - only relevant when
            // rendering for the logged-in user. Uses every role cloned
            // from the editingteacher or teacher archetype so any custom
            // teacher role is detected automatically.
            $teacherroles = get_archetype_roles('editingteacher')
                          + get_archetype_roles('teacher');
            $teacherroleids = array_map(
                static fn($r) => (int) $r->id,
                $teacherroles
            );
            $isteacher = false;
            if (!empty($teacherroleids)) {
                [$tinsql, $tinparams] = $DB->get_in_or_equal(
                    $teacherroleids,
                    SQL_PARAMS_NAMED,
                    'tr'
                );
                $isteacher = $DB->record_exists_sql(
                    "SELECT 1 FROM {role_assignments} ra
                       JOIN {context} ctx ON ctx.id = ra.contextid
                      WHERE ra.userid = :uid AND ctx.contextlevel = :level
                        AND ra.roleid $tinsql",
                    array_merge(
                        ['uid' => $targetuserid, 'level' => CONTEXT_COURSE],
                        $tinparams
                    )
                );
            }
            if ($isteacher) {
                return '';
            }
        }

        $html = '';

        // Sections ordered alphabetically by heading.

        // Behavior score section.
        $behavior = $this->get_user_behavior($targetuserid);
        if ($behavior !== null) {
            $bcolor = $behavior >= 90 ? '#28a745' : ($behavior >= 75 ? '#ffc107' : '#dc3545');
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                . get_string('behavior_score', 'block_meetinghouse_student') . '</div>';
            $html .= '<div class="d-flex align-items-center gap-2">';
            $html .= '<div class="h4 mb-0" style="color:' . $bcolor . '">' . $behavior . '%</div>';
            $html .= '</div></div>';
        }

        // Attendance summary section.
        $attendances = $this->get_user_attendance($targetuserid);
        if (!empty($attendances)) {
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                . get_string('my_attendance', 'block_meetinghouse_student') . '</div>';

            foreach ($attendances as $att) {
                $pct = $att->attendance_pct;
                $color = $pct >= 90 ? '#28a745' : ($pct >= 75 ? '#ffc107' : '#dc3545');
                $barwidth = min(100, max(3, $pct));

                $html .= '<div class="mb-2">';
                $html .= '<div class="d-flex justify-content-between small">';
                $html .= '<span>' . s($att->coursename) . '</span>';
                $html .= '<strong>' . $pct . '%</strong>';
                $html .= '</div>';
                $html .= '<div style="background:#eee;border-radius:4px;height:8px;overflow:hidden">';
                $html .= '<div style="width:' . $barwidth . '%;height:100%;background:' . $color . ';border-radius:4px"></div>';
                $html .= '</div>';
                $html .= '<div class="d-flex gap-3 mt-1" style="font-size:0.7rem;color:#888">';
                $html .= '<span>' . get_string('att_present_short', 'block_meetinghouse_student', (int) $att->present) . '</span>';
                $html .= '<span>' . get_string('att_absent_short', 'block_meetinghouse_student', (int) $att->absent) . '</span>';
                $html .= '<span>' . get_string('att_late_short', 'block_meetinghouse_student', (int) $att->late) . '</span>';
                $html .= '<span>' . get_string('att_excused_short', 'block_meetinghouse_student', (int) $att->excused) . '</span>';
                $html .= '</div></div>';
            }
            $html .= '</div>';
        }

        // My Classes section.
        $myclasses = $this->get_user_classes($targetuserid);
        if (!empty($myclasses)) {
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                . get_string('my_classes', 'block_meetinghouse_student') . '</div>';

            foreach ($myclasses as $mc) {
                $html .= '<div class="small py-1 border-bottom">';
                $html .= '<div class="fw-bold">' . get_string(
                    'class_label',
                    'block_meetinghouse_student',
                    (object) ['course' => s($mc->courseshortname), 'group' => s($mc->groupname)]
                ) . '</div>';

                // Shift name + time window e.g. "Morning  0800 - 1145".
                $timelabel = '';
                if (!empty($mc->shiftstart) && !empty($mc->shiftend)) {
                    $timelabel = str_replace(':', '', $mc->shiftstart)
                        . ' - ' . str_replace(':', '', $mc->shiftend);
                }
                $shiftcell = s($mc->shiftname);
                if ($timelabel !== '') {
                    $shiftcell .= '  <span class="fw-semibold">' . s($timelabel) . '</span>';
                }
                $html .= '<div class="text-muted">' . $shiftcell . '</div>';

                if (!empty($mc->teachers)) {
                    $html .= '<div>' . get_string('teacher_label', 'block_meetinghouse_student', s($mc->teachers)) . '</div>';
                }
                $loc = array_filter([
                    s($mc->campusname ?? ''),
                    !empty($mc->buildingname)
                        ? get_string('building_label', 'block_meetinghouse_student', s($mc->buildingname)) : '',
                    s($mc->roomname ?? ''),
                ]);
                if (!empty($loc)) {
                    $html .= '<div class="text-muted">' . implode(', ', $loc) . '</div>';
                }
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        // Exam grades section.
        // Released exam-scheme grades only. Drafts are filtered at
        // the SQL level so unreleased grades never leak into the
        // student's view of their progress. A user is "in" a scheme
        // when they're in the cohort AND in at least one of the
        // scheme's groups (junction table).
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')) {
            $examschemes = $DB->get_records_sql(
                "SELECT DISTINCT s.id, c.name AS cohort_name
                   FROM {local_meetinghouse_transcript_exam_schemes} s
                   JOIN {cohort} c ON c.id = s.cohortid
                   JOIN {cohort_members} cm ON cm.cohortid = s.cohortid
                                            AND cm.userid = :uid1
                   JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
                   JOIN {groups_members} gm ON gm.groupid = sg.groupid
                                            AND gm.userid = :uid2
                  WHERE s.state = 'released'
               ORDER BY c.name ASC",
                ['uid1' => $targetuserid, 'uid2' => $targetuserid]
            );
            if (!empty($examschemes)) {
                $html .= '<div class="sp-section">';
                $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                    . get_string('my_exam_grades', 'block_meetinghouse_student') . '</div>';
                foreach ($examschemes as $s) {
                    $total = \local_meetinghouse_transcript\exam_scheme_engine::compute_total(
                        (int) $s->id,
                        (int) $targetuserid
                    );
                    $totallabel = $total !== null
                        ? '<strong>' . round($total, 1) . '%</strong>'
                        : '<span class="text-muted small">-</span>';

                    // Hydrate group label.
                    $gids = \local_meetinghouse_transcript\exam_scheme_engine::get_scheme_groups((int) $s->id);
                    $label = format_string($s->cohort_name);
                    if (!empty($gids)) {
                        [$ginsql, $ginparams] = $DB->get_in_or_equal(
                            $gids,
                            SQL_PARAMS_NAMED,
                            'g'
                        );
                        $names = $DB->get_fieldset_sql(
                            "SELECT name FROM {groups} WHERE id $ginsql ORDER BY name ASC",
                            $ginparams
                        );
                        if (!empty($names)) {
                            $label .= ' - '
                                . implode(', ', array_map('format_string', $names));
                        }
                    }
                    $html .= '<div class="d-flex justify-content-between small py-1 border-bottom">';
                    $html .= '<span>' . $label . '</span>';
                    $html .= $totallabel;
                    $html .= '</div>';
                }
                // Link to detail page.
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/my_grades.php'))->out(false)
                    . '" class="small text-decoration-none mt-1 d-inline-block">'
                    . get_string('view_all_exam_grades', 'block_meetinghouse_student')
                    . ' &rarr;</a>';
                $html .= '</div>';
            }
        }

        $showexamschedule = false;
        // Exam schedule: with the quick links rather than My exam grades,
        // because sittings are confirmed long before any grade is released.
        // Shown once published and only when one of the student's classes
        // has a confirmed sitting, which is all the page would show them.
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_schedule_engine')
                && $dbman->table_exists('local_meetinghouse_transcript_exam_sittings')
                && \local_meetinghouse_transcript\exam_schedule_engine::can_view((int) $targetuserid)
                && $DB->record_exists_sql(
                    "SELECT 1
                       FROM {local_meetinghouse_transcript_exam_sittings} st
                       JOIN {groups_members} gm ON gm.groupid = st.groupid AND gm.userid = :uid
                       JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                       JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                       JOIN {cohort} c ON c.id = s.cohortid AND c.visible = 1
                      WHERE st.status = 'confirmed'",
                    ['uid' => $targetuserid]
                )
        ) {
            $showexamschedule = true;
        }

        // Makeup exams still to come, shown whether or not the exam schedule
        // is published: a makeup is arranged with the student.
        $makeups = class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager')
            ? \local_meetinghouse_transcript\exam_makeup_manager::upcoming_for((int) $targetuserid) : [];
        if ($makeups) {
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                . get_string('makeups', 'local_meetinghouse_transcript') . '</div>';
            foreach ($makeups as $makeup) {
                $html .= '<div class="small mb-1"><a href="' . $makeup->url->out() . '" class="text-decoration-none">'
                    . $makeup->exam . '</a><div class="text-muted">' . s($makeup->when) . '</div></div>';
            }
            $html .= '</div>';
        }

        // Exam reviews section.
        // Single link to the per-student exam review report page.
        // Surfaced for any logged-in user; the destination page filters
        // by ownership so only their own attempts appear.
        if ($dbman->table_exists('local_meetinghouse_transcript_examrev_attempt')) {
            $hasanyreview = $DB->record_exists(
                'local_meetinghouse_transcript_examrev_attempt',
                ['userid' => $targetuserid]
            );
            if ($hasanyreview) {
                $html .= '<div class="sp-section">';
                $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                    . get_string('exam_reviews', 'block_meetinghouse_student') . '</div>';
                $html .= '<a href="' . (new moodle_url(
                    '/local/meetinghouse_transcript/student_exam_reviews.php'
                ))->out(false)
                    . '" class="small text-decoration-none">'
                    . get_string('view_exam_reviews', 'block_meetinghouse_student')
                    . ' &rarr;</a>';
                $html .= '</div>';
            }
        }

        // Grades section.
        $grades = $this->get_user_grades($targetuserid);
        if (!empty($grades)) {
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-1">'
                . get_string('my_grades', 'block_meetinghouse_student') . '</div>';

            foreach ($grades as $g) {
                // The stored total is out of the item's maximum (300 on a three-exam course), so the
                // percent sign needs the figure scaled to the item's range first.
                $range = (float) $g->grademax - (float) $g->grademin;
                $gpct = $g->grade !== null && $range > 0
                    ? round(((float) $g->grade - (float) $g->grademin) / $range * 100, 1) : null;
                $html .= '<div class="d-flex justify-content-between small py-1 border-bottom">';
                $html .= '<span>' . s($g->coursename) . '</span>';
                $html .= '<strong>' . ($gpct !== null ? $gpct . '%' : '-') . '</strong>';
                $html .= '</div>';
            }
            $html .= '</div>';
        }

        // Placement and CEFR section.
        $placement = $this->get_user_placement($targetuserid);
        if ($placement) {
            $html .= '<div class="sp-section">';
            $html .= '<div class="sp-header small text-uppercase text-muted fw-bold mb-2">'
                . get_string('placement_level', 'block_meetinghouse_student') . '</div>';

            // CEFR row (initial only - current is inaccurate and has
            // been removed; see local_meetinghouse_transcript v1.3.17 for background).
            $html .= '<div class="d-flex gap-3 mb-2">';
            if (!empty($placement->initial_cefr)) {
                $html .= '<div class="text-center"><div class="small text-muted">'
                    . get_string('initial', 'block_meetinghouse_student') . '</div>'
                    . '<div class="h5 mb-0">' . s($placement->initial_cefr) . '</div></div>';
            }
            $html .= '</div>';

            // Equivalents table. The IELTS and TOEFL figures are estimates
            // from the NELTCAT result, and students may see only their own
            // sub-level label (ruling G), so only the admin preview gets them.
            if (
                $isadminpreview
                    && (!empty($placement->ielts) || !empty($placement->toefl) || !empty($placement->toefl_legacy))
            ) {
                $html .= '<table class="table table-sm table-bordered mb-0" style="font-size:0.8rem;">';
                $html .= '<tbody>';
                if (!empty($placement->ielts)) {
                    $html .= '<tr><th class="w-50">' . get_string('equiv_ielts', 'block_meetinghouse_student')
                        . '</th><td>' . s($placement->ielts) . '</td></tr>';
                }
                if (!empty($placement->toefl)) {
                    $html .= '<tr><th>' . get_string('equiv_toefl', 'block_meetinghouse_student')
                        . '</th><td>' . s($placement->toefl) . '</td></tr>';
                }
                if (!empty($placement->toefl_legacy)) {
                    $html .= '<tr><th>' . get_string('equiv_toefl_legacy', 'block_meetinghouse_student')
                        . '</th><td>' . s($placement->toefl_legacy) . '</td></tr>';
                }
                $html .= '</tbody></table>';
            }

            $html .= '</div>';
        }

        // Quick links section.
        $html .= '<div class="sp-section sp-wide"><div class="sp-links">';

        if ($showexamschedule) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/exam_schedule.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/calendar', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('exam_schedule', 'block_meetinghouse_student') . '</a>';
        }

        if (class_exists('\\local_meetinghouse_transcript\\rating_scales')) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/scales.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/scales', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('rscales', 'local_meetinghouse_transcript') . '</a>';
        }

        $html .= '<a href="' . (new moodle_url('/grade/report/overview/index.php'))->out(false)
            . '" class="small d-block py-1">'
            . $OUTPUT->pix_icon('i/grades', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
            . ' ' . get_string('full_grades', 'block_meetinghouse_student') . '</a>';

        // Boost does not render the root navigation node the transcript
        // plugin adds, so this is the student's way to the score report upload.
        $register = '\\local_meetinghouse_transcript\\extexam\\register';
        if (
            class_exists($register) && $register::selfreport_on() && ($isadminpreview
                || has_capability('local/meetinghouse_transcript:reportownextexam', $syscontext))
        ) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/my_extexams.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('extexam_my', 'local_meetinghouse_transcript') . '</a>';
        }

        // Program schedule link - find student's cohort.
        $studentcohorts = $DB->get_records_sql(
            "SELECT c.id, c.name FROM {cohort} c
               JOIN {cohort_members} cm ON cm.cohortid = c.id
              WHERE cm.userid = :userid AND c.name <> :staffcohort
           ORDER BY cm.timeadded DESC, cm.id DESC",
            ['userid' => $targetuserid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()],
            0,
            1
        );
        if (!empty($studentcohorts)) {
            $scohort = reset($studentcohorts);
            $html .= '<a href="' . (new moodle_url(
                '/local/meetinghouse_transcript/program_schedule.php',
                ['cohortid' => $scohort->id]
            ))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/calendar', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('program_schedule', 'block_meetinghouse_student') . '</a>';
        }

        // Report Absence link. The block's own auto-hide gate already
        // ensures only students see this block, and the admin-preview
        // picker only surfaces students, so the row-level has_capability
        // check was redundant and misfired in preview mode (it checked
        // the viewer's caps against null, not the previewed user). The
        // page itself (report_absence.php) still gates access.
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('local_meetinghouse_transcript_absences')) {
            $pendingcount = $DB->count_records(
                'local_meetinghouse_transcript_absences',
                ['userid' => $targetuserid, 'status' => 'pending']
            );
            $badge = $pendingcount > 0
                ? ' <span class="badge bg-warning text-dark">' . $pendingcount . '</span>' : '';
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/report_absence.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/calendar', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('report_absence', 'block_meetinghouse_student') . $badge . '</a>';
        }

        // Update my information link. Same rationale as absence link.
        if ($dbman->table_exists('local_meetinghouse_transcript_info_changes')) {
            $icpending = $DB->count_records(
                'local_meetinghouse_transcript_info_changes',
                ['userid' => $targetuserid, 'status' => 'pending']
            );
            $icbadge = $icpending > 0
                ? ' <span class="badge bg-warning text-dark">' . $icpending . '</span>' : '';
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/request_info_change.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/edit', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('update_my_info', 'block_meetinghouse_student') . $icbadge . '</a>';
        }

        // The student's own transcripts and certificates, served by the Transcripts page under view-own.
        if (has_capability('local/meetinghouse_transcript:viewown', $syscontext, $targetuserid, false)) {
            $html .= '<a href="' . (new moodle_url('/local/meetinghouse_transcript/index.php'))->out(false)
                . '" class="small d-block py-1">'
                . $OUTPUT->pix_icon('i/report', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . get_string('my_documents', 'block_meetinghouse_student') . '</a>';
        }

        $html .= '</div></div>';

        if (empty($html)) {
            $html = '<p class="small text-muted">' . get_string('no_data_yet', 'block_meetinghouse_student') . '</p>';
        }

        return '<div class="sp-grid">' . $html . '</div>';
    }

    /**
     * Render the block in admin-preview mode: show a student picker at
     * the top and render the block body for the selected student.
     *
     * Candidate students are scoped to ACTIVE cohorts only (cohorts
     * where today falls inside the earliest attendance startdate and
     * the latest attendance enddate across any member's enrolled
     * attendance-tracked course).
     *
     * The picker is organized as <optgroup> elements labeled
     * "Cohort / Group", with students inside each group sorted
     * alphabetically by firstname then lastname.
     */
    private function render_admin_preview_mode(): string {
        global $DB;

        // Handle inline preference update from the picker.
        // The choice is stored, so a link without the session key must not change it.
        $setid = optional_param('set_admin_student', 0, PARAM_INT);
        if (
            $setid > 0 && confirm_sesskey() &&
            $DB->record_exists('user', ['id' => $setid, 'deleted' => 0])
        ) {
            set_user_preference('block_meetinghouse_student_adminpreview', $setid);
        }

        $previewid = (int) get_user_preferences('block_meetinghouse_student_adminpreview', 0);

        // Determine active cohorts from attendance date ranges.
        $now = time();
        $cohortdates = $DB->get_records_sql(
            "SELECT cm.cohortid AS cohortid,
                    MIN(ca.startdate) AS mindate,
                    MAX(ca.enddate)   AS maxdate
               FROM {cohort_members} cm
               JOIN {user_enrolments} ue ON ue.userid = cm.userid
               JOIN {enrol} e ON e.id = ue.enrolid
               JOIN {mhattendance} ca ON ca.course = e.courseid
           GROUP BY cm.cohortid"
        );
        // And those with a class on today, where the last of the dates does not say so.
        $activeids = array_map('intval', array_keys(\mod_mhattendance\api::get_active_cohorts()));
        foreach ($cohortdates as $r) {
            if (
                (int) $r->mindate > 0 && (int) $r->maxdate > 0
                && (int) $r->mindate <= $now && (int) $r->maxdate >= $now
            ) {
                $activeids[] = (int) $r->cohortid;
            }
        }
        $activeids = array_unique($activeids);

        if (empty($activeids)) {
            return '<p class="small text-muted">'
                . get_string('adminpreview_no_active_cohorts', 'block_meetinghouse_student')
                . '</p>';
        }

        [$insql, $inparams] = $DB->get_in_or_equal(
            $activeids,
            SQL_PARAMS_NAMED,
            'co'
        );

        // Students in active cohorts, with the lowest-named group name
        // from any attendance-tracked (hub) course the student is in.
        // Aggregating with MIN(g.name) gives a stable single label per
        // cohort member even if they appear in multiple hub groups.
        $sql = "SELECT " . $DB->sql_concat("u.id", "'-'", "co.id") . " AS rowid,
                       u.id, u.firstname, u.lastname,
                       co.id   AS cohortid,
                       co.name AS cohortname,
                       MIN(g.name) AS groupname
                  FROM {user} u
                  JOIN {cohort_members} cm ON cm.userid = u.id
                  JOIN {cohort} co ON co.id = cm.cohortid
             LEFT JOIN {groups_members} gm ON gm.userid = u.id
             LEFT JOIN {groups} g ON g.id = gm.groupid
                       AND g.courseid IN (
                           SELECT DISTINCT ca2.course FROM {mhattendance} ca2
                       )
                 WHERE u.deleted = 0 AND u.suspended = 0
                   AND co.id $insql
              GROUP BY u.id, u.firstname, u.lastname, co.id, co.name
              ORDER BY co.name ASC, MIN(g.name) ASC,
                       u.firstname ASC, u.lastname ASC";

        $rows = $DB->get_records_sql($sql, $inparams);

        if (empty($rows)) {
            return '<p class="small text-muted">'
                . get_string('adminpreview_no_students_active', 'block_meetinghouse_student')
                . '</p>';
        }

        // Group rows by "Cohort / Group" label.
        $nogrouplabel = get_string('adminpreview_no_group', 'block_meetinghouse_student');
        $tree = [];
        $alluserids = [];
        foreach ($rows as $r) {
            $gname = $r->groupname !== null && trim($r->groupname) !== ''
                ? $r->groupname : $nogrouplabel;
            $optlabel = $r->cohortname . ' / ' . $gname;
            if (!isset($tree[$optlabel])) {
                $tree[$optlabel] = [];
            }
            // A student could appear in multiple cohorts (rare); use id
            // as the key to preserve uniqueness per optgroup.
            $tree[$optlabel][(int) $r->id] = trim($r->firstname . ' ' . $r->lastname);
            $alluserids[(int) $r->id] = true;
        }

        // Validate current preview ID.
        if (!$previewid || !isset($alluserids[$previewid])) {
            $previewid = (int) array_key_first($alluserids);
        }

        // Build the form. Preserve any existing GET params on the page.
        $pageurl = ($this->page && $this->page->url) ? clone $this->page->url : new moodle_url('/my/');
        $pageurl->remove_params('set_admin_student', 'sesskey');
        $action = $pageurl->out_omit_querystring();

        $html = '<form method="get" action="' . s($action)
            . '" class="mb-2 p-2 rounded"'
            . ' style="background:#fff3cd;border:1px solid #ffeaa7">';
        foreach ($pageurl->params() as $k => $v) {
            $html .= '<input type="hidden" name="' . s($k)
                . '" value="' . s($v) . '">';
        }
        $selectid = html_writer::random_id('mhstudentpreview');
        $html .= '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        $html .= '<label class="small fw-semibold d-block mb-1" for="' . $selectid . '">';
        $html .= get_string('adminpreview_label_student', 'block_meetinghouse_student');
        $html .= '</label>';
        $html .= '<select name="set_admin_student" id="' . $selectid . '"'
            . ' class="form-select form-select-sm">';
        foreach ($tree as $optlabel => $students) {
            $html .= '<optgroup label="' . s($optlabel) . '">';
            foreach ($students as $uid => $name) {
                $sel = ($uid === $previewid) ? ' selected' : '';
                $html .= '<option value="' . $uid . '"' . $sel . '>'
                    . s($name) . '</option>';
            }
            $html .= '</optgroup>';
        }
        $html .= '</select>';
        $html .= '<button type="submit" class="btn btn-secondary btn-sm mt-1">'
            . get_string('adminpreview_submit', 'block_meetinghouse_student') . '</button>';
        $html .= '</form>';

        // Render the actual block body for the selected student.
        try {
            $body = $this->render_for_user($previewid);
        } catch (\Throwable $e) {
            $body = '<p class="small text-danger">'
                . s($e->getMessage()) . '</p>';
        }
        if (trim($body) === '') {
            $body = '<p class="small text-muted">'
                . get_string('adminpreview_empty', 'block_meetinghouse_student')
                . '</p>';
        }

        return $html . $body;
    }

    /**
     * Attendance summaries for the student's own registers.
     *
     * @param int $userid Student user id
     * @return array List of attendance summary objects
     */
    private function get_user_attendance(int $userid): array {
        global $DB;

        $results = [];
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('mhattendance')) {
            return $results;
        }

        // Only the student's own registers: course-wide, their class group's, or one
        // holding a mark of theirs from an earlier class. A course two classes or two
        // schools share has a register for each, and the others are not theirs to see.
        $instances = $DB->get_records_sql(
            "SELECT ca.id, ca.name, c.shortname AS coursename, cm.id AS cmid
               FROM {mhattendance} ca
               JOIN {course} c ON c.id = ca.course
               JOIN {course_modules} cm ON cm.instance = ca.id
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
              WHERE EXISTS (SELECT 1
                              FROM {enrol} e
                              JOIN {user_enrolments} ue ON ue.enrolid = e.id
                             WHERE e.courseid = c.id AND ue.userid = :uid)
                AND (ca.groupid IS NULL OR ca.groupid = 0
                     OR EXISTS (SELECT 1 FROM {groups_members} sgm
                                 WHERE sgm.groupid = ca.groupid AND sgm.userid = :uid2)
                     OR EXISTS (SELECT 1 FROM {mhattendance_records} sr
                                 WHERE sr.instanceid = ca.id AND sr.userid = :uid3))
           ORDER BY c.shortname",
            ['uid' => $userid, 'uid2' => $userid, 'uid3' => $userid]
        );

        foreach ($instances as $inst) {
            $summary = \mod_mhattendance\api::get_attendance_summary($inst->id, $userid);
            $summary->coursename = $inst->coursename . ': ' . $inst->name;
            $summary->cmid = $inst->cmid;
            $results[] = $summary;
        }

        return $results;
    }

    /**
     * Behavior score out of 100 after incident deductions.
     *
     * @param int $userid Student user id
     * @return float|null Null when there are no incidents
     */
    private function get_user_behavior(int $userid): ?float {
        global $DB;

        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('mhattendance_behaviors')) {
            return null;
        }

        $incidents = $DB->get_records_sql(
            "SELECT b.*, bt.deduction, bt.compound
               FROM {mhattendance_behaviors} b
               JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
              WHERE b.userid = :uid
           ORDER BY b.timecreated ASC",
            ['uid' => $userid]
        );

        if (empty($incidents)) {
            return null;
        }

        $score = 100.0;
        $typecounts = [];
        foreach ($incidents as $inc) {
            $tid = $inc->typeid;
            if (!isset($typecounts[$tid])) {
                $typecounts[$tid] = 0;
            }
            $typecounts[$tid]++;

            $deduction = (float) $inc->deduction;
            if ($inc->compound) {
                $deduction = $deduction * pow(2, $typecounts[$tid] - 1);
            }
            $score -= $deduction;
        }

        return max(0, round($score, 1));
    }

    /**
     * Course totals the student may see, placement courses left out.
     *
     * @param int $userid Student user id
     * @return array Grade records keyed by course id
     */
    private function get_user_grades(int $userid): array {
        global $DB;

        // A placement course's total is the GSE, which students never see (ruling G). Same test as the
        // transcript's sorting of courses: it has the placement activity and no register.
        return $DB->get_records_sql(
            "SELECT c.id, c.shortname AS coursename, gg.finalgrade AS grade, gi.grademax, gi.grademin
               FROM {course} c
               JOIN {grade_items} gi ON gi.courseid = c.id AND gi.itemtype = 'course'
          LEFT JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.userid = :uid1
              WHERE EXISTS (SELECT 1
                              FROM {enrol} e
                              JOIN {user_enrolments} ue ON ue.enrolid = e.id
                             WHERE e.courseid = c.id AND ue.userid = :uid2)
                AND c.id <> :siteid
                AND gi.hidden = 0
                AND NOT (EXISTS (SELECT 1 FROM {course_modules} pcm
                                   JOIN {modules} pm ON pm.id = pcm.module AND pm.name = 'mhcat'
                                  WHERE pcm.course = c.id)
                         AND NOT EXISTS (SELECT 1 FROM {course_modules} rcm
                                           JOIN {modules} rm ON rm.id = rcm.module AND rm.name = 'mhattendance'
                                          WHERE rcm.course = c.id))
           ORDER BY c.shortname",
            ['uid1' => $userid, 'uid2' => $userid, 'siteid' => SITEID]
        );
    }

    /**
     * Initial CEFR level and score equivalents from placement.
     *
     * @param int $userid Student user id
     * @return stdClass|null Null when there is no placement result
     */
    private function get_user_placement(int $userid): ?object {
        global $DB;

        $dbman = $DB->get_manager();
        if (
            !$dbman->table_exists('mhcat_attempts')
            || !class_exists('\local_meetinghouse_transcript\data_collector')
        ) {
            return null;
        }

        try {
            // Route through the local_meetinghouse_transcript wrapper so this
            // block shows the same initial result as the transcript: the
            // first completed placement attempt.
            $initial = \local_meetinghouse_transcript\data_collector::get_initial_placement($userid);
            $current = \local_meetinghouse_transcript\data_collector::get_current_placement($userid);

            if (!$initial && !$current) {
                return null;
            }

            // Use the richer get_placement() data if available (cefr_sub, ielts, etc.).
            $result          = new stdClass();
            $result->initial_cefr   = $initial->cefr_sub ?? $initial->cefr_computed ?? $initial->cefrlevel ?? '';
            $result->ielts          = $current->ielts ?? $initial->ielts ?? '';
            $result->toefl          = $current->toefl ?? $initial->toefl ?? '';
            $result->toefl_legacy   = $current->toefl_legacy ?? $initial->toefl_legacy ?? '';
            return $result;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Active classes the student is in, with their teachers.
     *
     * @param int $userid Student user id
     * @return array Class records
     */
    private function get_user_classes(int $userid): array {
        global $DB;

        try {
            $dbman = $DB->get_manager();
            if (!$dbman->table_exists('local_meetinghouse_hub_classes')) {
                return [];
            }

            // Find classes the student is in via group membership.
            $sql = "SELECT cl.id, cl.courseid, co.shortname AS courseshortname, g.name AS groupname,
                           sh.name AS shiftname,
                           sh.starttime AS shiftstart, sh.endtime AS shiftend,
                           camp.name AS campusname, bld.name AS buildingname, rm.name AS roomname
                      FROM {local_meetinghouse_hub_classes} cl
                      JOIN {course} co ON co.id = cl.courseid
                      JOIN {groups} g ON g.id = cl.groupid
                      JOIN {groups_members} gm ON gm.groupid = cl.groupid AND gm.userid = :userid
                      JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
                 LEFT JOIN {local_meetinghouse_hub_campuses} camp ON camp.id = cl.campusid
                 LEFT JOIN {local_meetinghouse_hub_buildings} bld ON bld.id = cl.buildingid
                 LEFT JOIN {local_meetinghouse_hub_rooms} rm ON rm.id = cl.roomid
                     WHERE cl.status = 'active'
                  ORDER BY sh.sortorder, co.shortname";
            $classes = $DB->get_records_sql($sql, ['userid' => $userid]);
            // A student keeps their group after leaving a class; it is no
            // longer theirs to show.
            if (class_exists('\\local_meetinghouse_transcript\\student_status')) {
                $classes = array_filter($classes, static fn($cl) => empty(
                    \local_meetinghouse_transcript\student_status::inactive_in_course(
                        (int) $cl->courseid,
                        [$userid]
                    )
                ));
            }
            if (empty($classes)) {
                return [];
            }

            // Pull all current teachers for these classes in ONE query,
            // then group in PHP. Was doing N+1 (one teachers query per
            // class), which on a typical student dashboard fired 5-10
            // extra queries for nothing.
            $classids = array_keys($classes);
            [$insql, $inparams] = $DB->get_in_or_equal(
                $classids,
                SQL_PARAMS_NAMED,
                'cl'
            );
            $inparams['now'] = \local_meetinghouse_core\schedule_day::today();

            // SELECT all name fields fullname() needs - bare firstname /
            // lastname triggered a debug warning about missing
            // firstnamephonetic, lastnamephonetic, middlename,
            // alternatename. Returning the standard user-name field
            // list silences that and is correct.
            $namefields = \core_user\fields::for_name()->get_sql(
                'u',
                false,
                '',
                '',
                false
            )->selects;
            $rows = $DB->get_records_sql(
                "SELECT DISTINCT " . $DB->sql_concat('u.id', "'-'", 'sc.classid') . " AS pk, sc.classid, $namefields
                   FROM {local_meetinghouse_hub_schedule} sc
                   JOIN {user} u ON u.id = sc.userid
                  WHERE sc.classid $insql
                    AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now)
               ORDER BY u.lastname, u.firstname",
                $inparams
            );

            $byclass = [];
            foreach ($rows as $r) {
                $byclass[(int) $r->classid][] = fullname($r);
            }

            foreach ($classes as $cl) {
                $cl->teachers = !empty($byclass[(int) $cl->id])
                    ? implode(', ', array_unique($byclass[(int) $cl->id]))
                    : '';
            }

            return $classes;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
