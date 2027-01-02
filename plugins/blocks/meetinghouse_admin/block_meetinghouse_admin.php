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

use block_meetinghouse_admin\local\access;

/**
 * Program Manager block.
 *
 * Provides quick-access links to all suite functionality:
 * attendance, transcripts, dashboards, wizards, group management,
 * analytics, and admin tools. Content adapts to the user's role.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class block_meetinghouse_admin extends block_base {
    /**
     * Set the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_meetinghouse_admin');
    }

    /**
     * Page formats the block can be added to.
     *
     * @return array
     */
    public function applicable_formats(): array {
        return [
            'my' => true,
            'site-index' => true,
            'course-view' => true,
            'mod' => false,
        ];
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
        // The settings page holds the login capture switch; without this it is never offered.
        return true;
    }

    /**
     * Build the block content, with a notice in its place if building fails.
     *
     * @return stdClass|null
     */
    public function get_content(): ?object {
        global $USER, $COURSE, $DB;

        if ($this->content !== null) {
            return $this->content;
        }

        $this->content = new stdClass();
        $this->content->text = '';
        $this->content->footer = '';

        try {
            $this->content->text = $this->build_content();
        } catch (\Throwable $e) {
            // Never break the dashboard.
            $this->content->text = html_writer::tag(
                'p',
                get_string('block_loading', 'block_meetinghouse_admin'),
                ['class' => 'small text-muted']
            );
            debugging('block_meetinghouse_admin: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $this->content;
    }

    /**
     * Build the actual block content. Separated so get_content can catch errors.
     */
    private function build_content(): string {
        global $USER, $DB;

        // The full hub is for site admins. Other roles have dedicated blocks
        // (Teacher Panel, Coordinator Portal, My Progress); a role given one of
        // this plugin's feature rights sees only that feature's links here.
        if (!is_siteadmin()) {
            return $this->build_delegated_content();
        }

        $syscontext = context_system::instance();
        $issuperadmin = true;
        $canmanage = has_capability('local/meetinghouse_transcript:manage', $syscontext);
        $cangenerate = has_capability('local/meetinghouse_transcript:generate', $syscontext);
        $canviewall = has_capability('local/meetinghouse_transcript:viewall', $syscontext);

        $sections = [];

        // Sections are ordered alphabetically by heading.

        // Assessment & Placement.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_assessment', 'block_meetinghouse_admin'),
                'assessment',
                $this->get_assessment_links()
            );
        }

        // Attendance & Behavior.
        if ($issuperadmin || $canmanage) {
            $attlinks = $this->get_attendance_links();
            if (!empty($attlinks)) {
                $sections[] = $this->render_section(
                    get_string('section_attendance', 'block_meetinghouse_admin'),
                    'attendance',
                    $attlinks
                );
            }
        }

        // Clients & Programs.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_programs', 'block_meetinghouse_admin'),
                'programs',
                $this->get_programs_links()
            );
        }

        // Cohort Dashboards.
        if ($issuperadmin || $canmanage || $canviewall) {
            $cohorts = array_filter(
                $this->get_visible_cohorts(),
                fn($c) => !empty($c->visible)
            );
            if (!empty($cohorts)) {
                $sections[] = $this->render_section(
                    get_string('section_dashboards', 'block_meetinghouse_admin'),
                    'dashboards',
                    $this->get_dashboard_links($cohorts)
                );
            }
        }

        // Intake & Enrollment.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_intake', 'block_meetinghouse_admin'),
                'intake',
                $this->get_intake_links()
            );
        }

        // Integrity & Security.
        if (access::can(access::VIEWFORENSICS)) {
            $sections[] = $this->render_section(
                get_string('section_integrity', 'block_meetinghouse_admin'),
                'integrity',
                $this->get_integrity_links()
            );
        }

        // Manage Classes.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_manage_classes', 'block_meetinghouse_admin'),
                'manageclasses',
                $this->get_manage_classes_links()
            );
        }

        // Manage Students.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_manage_students', 'block_meetinghouse_admin'),
                'managestudents',
                $this->get_manage_students_links()
            );
        }

        // Manage Teachers.
        if ($issuperadmin || $canmanage) {
            $sections[] = $this->render_section(
                get_string('section_teachers', 'block_meetinghouse_admin'),
                'teachers',
                $this->get_teacher_mgmt_links()
            );
        }

        // Moodle Admin (super admin only).
        if ($issuperadmin) {
            $sections[] = $this->render_section(
                get_string('section_moodle_admin', 'block_meetinghouse_admin'),
                'admin',
                $this->get_moodle_admin_links()
            );
        }

        // Program Schedules  -  one link per cohort with an uploaded schedule.
        if ($issuperadmin || $canmanage || $canviewall) {
            $scheduledcohorts = $this->get_scheduled_cohorts();
            if (!empty($scheduledcohorts)) {
                $sections[] = $this->render_section(
                    get_string('section_program_schedules', 'block_meetinghouse_admin'),
                    'schedules',
                    $this->get_program_schedule_links($scheduledcohorts)
                );
            }
        }

        // Registration & Leads  -  public signup funnel and partner links.
        if ($issuperadmin || $canmanage) {
            $reglinks = $this->get_registration_links();
            if (!empty($reglinks)) {
                $sections[] = $this->render_section(
                    get_string('section_registration', 'block_meetinghouse_admin'),
                    'registration',
                    $reglinks
                );
            }
        }

        // Reports  -  read-only listings, one section per category.
        if ($issuperadmin || $canmanage || $canviewall) {
            foreach ($this->get_report_groups() as $group => $links) {
                $sections[] = $this->render_section(
                    get_string('section_reports_' . $group, 'block_meetinghouse_admin'),
                    'reports_' . $group,
                    $links
                );
            }
        }

        // System (super admin only).
        if ($issuperadmin) {
            $sections[] = $this->render_section(
                get_string('section_system', 'block_meetinghouse_admin'),
                'system',
                $this->get_system_links()
            );
        }

        // Transcripts & Certificates.
        if ($cangenerate || $canmanage || $issuperadmin) {
            $sections[] = $this->render_section(
                get_string('section_transcripts', 'block_meetinghouse_admin'),
                'transcripts',
                $this->get_transcript_links()
            );
        }

        // Wrap in grid.
        $sections = array_filter($sections);
        if (!empty($sections)) {
            $html = '';

            // Pending requests alert  -  aggregates across every request-style
            // workflow currently in the system so the admin sees a single
            // roll-up count at the top of the block.
            $dbman = $DB->get_manager();
            $pending = 0;
            if ($dbman->table_exists('local_meetinghouse_hub_requests')) {
                $pending += (int) $DB->count_records(
                    'local_meetinghouse_hub_requests',
                    ['status' => 'pending']
                );
            }
            if ($dbman->table_exists('local_meetinghouse_hub_leave')) {
                $pending += (int) $DB->count_records(
                    'local_meetinghouse_hub_leave',
                    ['status' => 'pending']
                );
            }
            if ($dbman->table_exists('local_meetinghouse_hub_pd')) {
                $pending += (int) $DB->count_records(
                    'local_meetinghouse_hub_pd',
                    ['status' => 'pending']
                );
            }
            if ($dbman->table_exists('local_meetinghouse_transcript_absences')) {
                $pending += (int) $DB->count_records(
                    'local_meetinghouse_transcript_absences',
                    ['status' => 'pending']
                );
            }
            if ($pending > 0) {
                $reviewurl = new \moodle_url('/local/meetinghouse_hub/request_review.php');
                $pendingtext = get_string(
                    $pending === 1 ? 'pending_requests_one' : 'pending_requests_many',
                    'block_meetinghouse_admin',
                    html_writer::tag('strong', $pending)
                );
                $html .= '<div class="alert alert-warning py-2 mb-3 d-flex '
                    . 'justify-content-between align-items-center">'
                    . '<span>' . $pendingtext . '</span>'
                    . html_writer::link(
                        $reviewurl,
                        get_string('pending_requests_review', 'block_meetinghouse_admin'),
                        ['class' => 'btn btn-sm btn-warning']
                    )
                    . '</div>';
            }

            $html .= '<div class="pm-grid">';
            foreach ($sections as $section) {
                $html .= '<div class="pm-grid-cell">' . $section . '</div>';
            }
            $html .= '</div>';
            return $html;
        }

        return '';
    }

    /**
     * The links a user who is not a site admin may follow from this block:
     * each one shown by the same test its page applies, sections in the
     * order the full hub uses.
     */
    private function build_delegated_content(): string {
        $sections = [];

        if (access::can(access::INTAKE)) {
            $sections[] = $this->render_section(
                get_string('section_intake', 'block_meetinghouse_admin'),
                'intake',
                array_values(array_filter($this->get_intake_links(), fn($link) => in_array($link['url'], [
                    '/blocks/meetinghouse_admin/intake_upload.php',
                    '/blocks/meetinghouse_admin/placement.php',
                ], true)))
            );
        }

        if (access::can(access::VIEWFORENSICS)) {
            $sections[] = $this->render_section(
                get_string('section_integrity', 'block_meetinghouse_admin'),
                'integrity',
                $this->get_integrity_links()
            );
        }

        $canobserve = access::can(access::OBSERVE);
        $canappraise = access::can(access::MANAGEAPPRAISALS);
        if ($canobserve || $canappraise) {
            $teacherpages = [];
            if ($canobserve) {
                $teacherpages[] = '/blocks/meetinghouse_admin/observation.php';
            }
            if ($canappraise) {
                $teacherpages[] = '/blocks/meetinghouse_admin/appraisal.php';
                $teacherpages[] = '/blocks/meetinghouse_admin/teacher_profiles.php';
            }
            $sections[] = $this->render_section(
                get_string('section_teachers', 'block_meetinghouse_admin'),
                'teachers',
                array_values(array_filter(
                    $this->get_teacher_mgmt_links(),
                    fn($link) => in_array($link['url'], $teacherpages, true)
                ))
            );
        }

        // Pages a school's own managers may open, which no other block links.
        if (!\local_meetinghouse_transcript\school_scope::is_empty()) {
            $pages = [
                '/blocks/meetinghouse_admin/class_progress.php',
                '/blocks/meetinghouse_admin/cohort_psychometrics.php',
                '/local/meetinghouse_transcript/class_rating_requests.php',
                '/local/meetinghouse_transcript/dismissals.php',
                '/local/meetinghouse_transcript/returns.php',
                '/local/meetinghouse_transcript/scales_manage.php',
            ];
            if (\block_meetinghouse_admin\local\current_courses::can_view()) {
                $pages[] = '/blocks/meetinghouse_admin/current_courses.php';
            }
            $lists = [
                'section_assessment' => $this->get_assessment_links(),
                'section_manage_classes' => $this->get_manage_classes_links(),
                'section_manage_students' => $this->get_manage_students_links(),
            ];
            foreach ($this->get_report_groups() as $group => $links) {
                $lists['section_reports_' . $group] = $links;
            }
            foreach ($lists as $heading => $links) {
                $sections[] = $this->render_section(
                    get_string($heading, 'block_meetinghouse_admin'),
                    $heading,
                    array_values(array_filter($links, fn($link) => in_array($link['url'], $pages, true)))
                );
            }
        }

        $sections = array_filter($sections);
        if (empty($sections)) {
            return '';
        }
        $html = '<div class="pm-grid">';
        foreach ($sections as $section) {
            $html .= '<div class="pm-grid-cell">' . $section . '</div>';
        }
        return $html . '</div>';
    }

    // Link generators (one per section).

    /**
     * Links for the intake section: the pipeline steps in order, then what
     * an intake needs once per program.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_intake_links(): array {
        return [
            // Pipeline steps in order.
            [
                'url' => '/blocks/meetinghouse_admin/intake_upload.php',
                'label' => get_string('link_step1_intake', 'block_meetinghouse_admin'),
                'icon' => 'i/upload',
                'class' => 'text-primary fw-bold',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/placement.php',
                'label' => get_string('link_step2_placement', 'block_meetinghouse_admin'),
                'icon' => 'i/scales',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/program_schedule_upload.php',
                'label' => get_string('link_step3_schedule', 'block_meetinghouse_admin'),
                'icon' => 'i/calendar',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/classes.php',
                'label' => get_string('link_step4_classes', 'block_meetinghouse_admin'),
                'icon' => 'i/course',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/schedule.php',
                'label' => get_string('link_step5_teachers', 'block_meetinghouse_admin'),
                'icon' => 'i/users',
                'class' => '',
            ],
            // Utilities.
            [
                'url' => '/local/meetinghouse_transcript/exam_schemes.php',
                'label' => get_string('link_exam_schemes', 'block_meetinghouse_admin'),
                'icon' => 'i/grades',
                'class' => 'text-muted',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/manage_calendar_events.php',
                'label' => get_string('link_manage_calendar_events', 'block_meetinghouse_admin'),
                'icon' => 'i/calendar',
                'class' => 'text-muted',
            ],
        ];
    }

    /**
     * Links for the students section: every page that acts on students as
     * people. Read-only student reporting stays in the reports sections.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_manage_students_links(): array {
        $links = [
            [
                'url' => '/blocks/meetinghouse_admin/bulk_enrol_cohort.php',
                'label' => get_string('link_bulk_enrol_cohort', 'block_meetinghouse_admin'),
                'icon' => 'i/cohort',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/groups.php',
                'label' => get_string('link_group_management', 'block_meetinghouse_admin'),
                'icon' => 'i/group',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/info_change_review.php',
                'label' => get_string('link_info_change_review', 'block_meetinghouse_admin'),
                'icon' => 'i/edit',
                'class' => '',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/manage_enrollments.php',
                'label' => get_string('link_manage_enrollments', 'block_meetinghouse_admin'),
                'icon' => 'i/enrolusers',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/groups.php?tab=move',
                'label' => get_string('link_move_student', 'block_meetinghouse_admin'),
                'icon' => 'i/move_2d',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/groups.php?tab=history',
                'label' => get_string('link_student_movement', 'block_meetinghouse_admin'),
                'icon' => 'i/log',
                'class' => '',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/cohort_suspend.php',
                'label' => get_string('link_cohort_suspend', 'block_meetinghouse_admin'),
                'icon' => 'i/show',
                'class' => '',
            ],
        ];
        if (has_capability('local/meetinghouse_transcript:dismissstudent', \context_system::instance())) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/returns.php',
                'label' => get_string('link_return_student', 'block_meetinghouse_admin'),
                'icon' => 'i/return',
                'class' => '',
            ];
            $links[] = [
                'url' => '/local/meetinghouse_transcript/dismissals.php',
                'label' => get_string('link_student_dismissals', 'block_meetinghouse_admin'),
                'icon' => 'i/delete',
                'class' => '',
            ];
        }
        return $this->sort_links($links);
    }

    /**
     * Links for the classes section: the class as a unit, its roster, its
     * setup and its closeout.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_manage_classes_links(): array {
        return $this->sort_links([
            [
                'url' => '/local/meetinghouse_hub/classes.php',
                'label' => get_string('link_class_management', 'block_meetinghouse_admin'),
                'icon' => 'i/course',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/class_list.php',
                'label' => get_string('link_class_lists', 'block_meetinghouse_admin'),
                'icon' => 'i/users',
                'class' => '',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/current_courses.php',
                'label' => get_string('link_current_courses', 'block_meetinghouse_admin'),
                'icon' => 'i/group',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/transcript_course.php',
                'label' => get_string('link_cohort_setup', 'block_meetinghouse_admin'),
                'icon' => 'i/settings',
                'class' => '',
            ],
            [
                'url' => '#',
                'label' => get_string('link_closeout', 'block_meetinghouse_admin'),
                'icon' => 'i/completion-auto-pass',
                'class' => '',
                'cohort_dropdown' => 'closeout',
            ],
        ]);
    }

    /**
     * Links for the assessment section the viewer may use.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_assessment_links(): array {
        global $DB, $USER;

        $syscontext = \context_system::instance();
        $links = [];

        // Exam psychometrics - admin tier only.
        if (
            has_capability(
                'local/meetinghouse_transcript:viewexamreview_admin',
                $syscontext
            )
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
                'label' => get_string(
                    'link_exam_psychometrics',
                    'block_meetinghouse_admin'
                ),
                'icon' => 'i/scales',
                'class' => '',
            ];
        }

        // Exam reviews (cohort triage). Visible to admins and to users
        // assigned to a cohort.
        $showexamrev = has_capability('local/meetinghouse_transcript:viewall', $syscontext)
            || $DB->record_exists(
                'local_meetinghouse_transcript_cohort_coords',
                ['userid' => $USER->id]
            );
        if ($showexamrev) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php',
                'label' => get_string(
                    'link_exam_reviews_cohort',
                    'block_meetinghouse_admin'
                ),
                'icon' => 'i/report',
                'class' => '',
            ];
        }

        // Flag exams for review - admin tier only.
        if (
            has_capability(
                'local/meetinghouse_transcript:viewexamreview_admin',
                $syscontext
            )
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/examrev_flag_quizzes.php',
                'label' => get_string('link_flag_exams', 'block_meetinghouse_admin'),
                'icon' => 'i/flagged',
                'class' => '',
            ];
        }

        // English exams register, which took over IELTS score entry. An older
        // transcript plugin has no register, so the class is checked first.
        if (class_exists('\\local_meetinghouse_transcript\\extexam\\register')) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/extexams.php',
                'label' => get_string('extexams', 'local_meetinghouse_transcript'),
                'icon' => 'i/grades',
                'class' => '',
            ];
        }

        // Placement review.
        $links[] = [
            'url' => '/blocks/meetinghouse_admin/placement.php',
            'label' => get_string('link_placement_review', 'block_meetinghouse_admin'),
            'icon' => 'i/scales',
            'class' => '',
        ];

        // Refresh exam analysis - admin tier only. Resets the watermark
        // and reruns the aggregator inline so exams flagged after
        // Saturday's cron still appear in the psychometric reports.
        if (
            has_capability(
                'local/meetinghouse_transcript:viewexamreview_admin',
                $syscontext
            )
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/examrev_refresh.php',
                'label' => get_string(
                    'link_examrev_refresh',
                    'block_meetinghouse_admin'
                ),
                'icon' => 'i/reload',
                'class' => '',
            ];
        }

        // The exam schedule arrived in a later transcript release, so its
        // classes and capabilities are checked before use.
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_schedule_engine')
                && $DB->get_manager()->table_exists('local_meetinghouse_transcript_exam_sittings')
        ) {
            if (\local_meetinghouse_transcript\exam_schedule_engine::can_view()) {
                $links[] = [
                    'url' => '/local/meetinghouse_transcript/exam_schedule.php',
                    'label' => get_string('link_exam_schedule', 'block_meetinghouse_admin'),
                    'icon' => 'i/calendar',
                    'class' => '',
                ];
            }
            if (
                get_capability_info('local/meetinghouse_transcript:manageexamsettings')
                    && has_capability('local/meetinghouse_transcript:manageexamsettings', $syscontext)
            ) {
                $links[] = [
                    'url' => '/local/meetinghouse_transcript/exam_quizmap.php',
                    'label' => get_string('link_exam_quizmap', 'block_meetinghouse_admin'),
                    'icon' => 'i/link',
                    'class' => '',
                ];
                $links[] = [
                    'url' => '/local/meetinghouse_transcript/exam_settings.php',
                    'label' => get_string('link_exam_settings', 'block_meetinghouse_admin'),
                    'icon' => 'i/settings',
                    'class' => '',
                ];
            }
        }
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager')
                && \local_meetinghouse_transcript\exam_makeup_manager::can_open()
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/exam_makeups.php',
                'label' => get_string('makeups', 'local_meetinghouse_transcript'),
                'icon' => 'i/calendar',
                'class' => '',
            ];
        }

        if (class_exists('\\local_meetinghouse_transcript\\rating_scales')) {
            $links[] = [
                'url' => \local_meetinghouse_transcript\rating_scales::manager_schools()
                    ? '/local/meetinghouse_transcript/scales_manage.php' : '/local/meetinghouse_transcript/scales.php',
                'label' => get_string('rscales', 'local_meetinghouse_transcript'),
                'icon' => 'i/scales',
                'class' => '',
            ];
        }

        return $this->sort_links($links);
    }

    /**
     * Links for the programs section.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_programs_links(): array {
        return [
            [
                'url' => '/local/meetinghouse_hub/programs.php',
                'label' => get_string('link_clients_programs', 'block_meetinghouse_admin'),
                'icon' => 'i/cohort',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/cohort_coordinators.php',
                'label' => get_string('link_manage_coordinators', 'block_meetinghouse_admin'),
                'icon' => 'i/assignroles',
                'class' => '',
            ],
        ];
    }

    /**
     * Links for the registration section when the registration plugin is installed.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_registration_links(): array {
        // Only surface these when the public registration plugin is installed.
        if (!\core_component::get_component_directory('local_meetinghouse_register')) {
            return [];
        }

        $links = [];
        $links[] = [
            'url' => '/local/meetinghouse_register/index.php',
            'label' => get_string('link_public_signup', 'block_meetinghouse_admin'),
            'icon' => 'i/users',
            'class' => '',
        ];

        if (
            has_capability(
                'local/meetinghouse_register:managelinks',
                context_system::instance()
            )
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_register/manage_links.php',
                'label' => get_string('link_partner_links', 'block_meetinghouse_admin'),
                'icon' => 'i/publish',
                'class' => '',
            ];
        }

        return $links;
    }

    /**
     * Links for the teacher management section.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_teacher_mgmt_links(): array {
        return $this->without_missing_hub_pages([
            [
                'url' => '/local/meetinghouse_hub/weekboard.php',
                'label' => get_string('link_week_board', 'block_meetinghouse_admin'),
                'icon' => 'i/scheduled',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/absences.php',
                'label' => get_string('link_teacher_absences', 'block_meetinghouse_admin'),
                'icon' => 'i/userevent',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/assign_coverage.php',
                'label' => get_string('link_assign_coverage', 'block_meetinghouse_admin'),
                'icon' => 'i/switchrole',
                'class' => '',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/observation.php',
                'label' => get_string('link_observation', 'block_meetinghouse_admin'),
                'icon' => 'i/calendar',
                'class' => '',
            ],
            [
                'url' => '/blocks/meetinghouse_admin/appraisal.php',
                'label' => get_string('link_appraisal', 'block_meetinghouse_admin'),
                'icon' => 'i/competencies',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/request_review.php',
                'label' => get_string('link_request_review', 'block_meetinghouse_admin'),
                'icon' => 'i/edit',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_hub/shifts.php',
                'label' => get_string('link_teacher_shifts', 'block_meetinghouse_admin'),
                'icon' => 'i/settings',
                'class' => '',
            ],
            // Only a site administrator sees other people's results there.
            ...(is_siteadmin() ? [[
                'url' => '/local/meetinghouse_transcript/student_feedback.php',
                'label' => get_string('link_student_feedback', 'block_meetinghouse_admin'),
                'icon' => 't/message',
                'class' => '',
            ]] : []),
            [
                'url' => '/blocks/meetinghouse_admin/teacher_profiles.php',
                'label' => get_string('link_teacher_profiles', 'block_meetinghouse_admin'),
                'icon' => 'i/users',
                'class' => '',
            ],
        ]);
    }

    /**
     * Drop the links to hub pages that an older hub does not have.
     *
     * The block does not require the hub at a version, so a site that updates
     * the block before the hub must not be shown a link that leads nowhere.
     *
     * @param array $links List of link arrays with url, label, icon and class
     * @return array The same list without links to missing pages
     */
    private function without_missing_hub_pages(array $links): array {
        $hubdir = \core_component::get_component_directory('local_meetinghouse_hub');
        $newpages = [
            '/local/meetinghouse_hub/absences.php' => 'absences.php',
            '/local/meetinghouse_hub/weekboard.php' => 'weekboard.php',
        ];
        return array_values(array_filter($links, static function (array $link) use ($hubdir, $newpages): bool {
            $file = $newpages[$link['url']] ?? null;
            return $file === null || ($hubdir && file_exists($hubdir . '/' . $file));
        }));
    }

    /**
     * Reports section - read-only listings and aggregates across the
     * system. Everything that's primarily about reviewing data rather
     * than configuring things lives here.
     */
    private function get_integrity_links(): array {
        $mk = fn($file, $key) => [
            'url' => '/blocks/meetinghouse_admin/' . $file,
            'label' => get_string($key, 'block_meetinghouse_admin'),
            'icon' => 'i/report',
            'class' => '',
        ];
        return [
            $mk('exam_forensics.php', 'link_exam_forensics'),
            $mk('exam_previews.php', 'link_exam_previews'),
            $mk('exam_sessions.php', 'link_exam_sessions'),
            $mk('incident_report.php', 'link_incident_report'),
            $mk('integrity_report.php', 'link_integrity_report'),
            $mk('labenv.php', 'link_lab_diagnostic'),
            $mk('login_audit.php', 'link_login_audit'),
        ];
    }

    /**
     * Links for the reports sections the viewer may use.
     *
     * @return array Section => list of link arrays with url, label, icon and class
     */
    private function get_report_groups(): array {
        global $USER, $DB;

        // Sections in heading order.
        $groups = array_fill_keys(['activity', 'attendance', 'classes', 'students', 'teachers'], []);

        if (has_capability('local/meetinghouse_transcript:viewall', \context_system::instance())) {
            $groups['activity'][] = [
                'url' => '/blocks/meetinghouse_admin/report.php',
                'label' => get_string('link_activity_reports', 'block_meetinghouse_admin'),
                'icon' => 'i/report',
                'class' => '',
            ];
        }

        // At-risk students (cross-cohort).
        $groups['students'][] = [
            'url' => '/local/meetinghouse_transcript/at_risk.php',
            'label' => get_string('link_at_risk', 'block_meetinghouse_admin'),
            'icon' => 'i/warning',
            'class' => '',
        ];

        // Attendance summary.
        $groups['attendance'][] = [
            'url' => '/local/meetinghouse_transcript/attendance_summary.php',
            'label' => get_string('link_attendance_summary', 'block_meetinghouse_admin'),
            'icon' => 'i/grades',
            'class' => '',
        ];

        // Class assignments.
        $groups['classes'][] = [
            'url' => '/local/meetinghouse_hub/class_assignments.php',
            'label' => get_string('link_class_assignments', 'block_meetinghouse_admin'),
            'icon' => 'i/report',
            'class' => '',
        ];

        // Class progress.
        if (
            has_all_capabilities(
                ['local/meetinghouse_transcript:viewall', 'local/meetinghouse_transcript:releaseexamgrades'],
                \context_system::instance()
            )
        ) {
            $groups['classes'][] = [
                'url' => '/blocks/meetinghouse_admin/class_progress.php',
                'label' => get_string('link_class_progress', 'block_meetinghouse_admin'),
                'icon' => 'i/stats',
                'class' => '',
            ];
        }

        // Client portfolio.
        $groups['classes'][] = [
            'url' => '/local/meetinghouse_transcript/client_portfolio.php',
            'label' => get_string('link_client_portfolio', 'block_meetinghouse_admin'),
            'icon' => 'i/enrolusers',
            'class' => '',
        ];

        // Client report. Manager-tier (viewclientreport).
        if (
            has_capability(
                'local/meetinghouse_transcript:viewclientreport',
                \context_system::instance()
            )
        ) {
            $groups['classes'][] = [
                'url' => '/local/meetinghouse_transcript/client_report.php',
                'label' => get_string('link_client_report', 'block_meetinghouse_admin'),
                'icon' => 'i/report',
                'class' => '',
            ];
        }

        // Asking teachers for the ratings and notes that the client report prints.
        if (
            get_capability_info('local/meetinghouse_transcript:manageclassratings')
                && has_capability('local/meetinghouse_transcript:manageclassratings', \context_system::instance())
        ) {
            $groups['classes'][] = [
                'url' => '/local/meetinghouse_transcript/class_rating_requests.php',
                'label' => get_string('link_class_rating_requests', 'block_meetinghouse_admin'),
                'icon' => 't/message',
                'class' => '',
            ];
        }

        // Cohort comparison.
        $groups['classes'][] = [
            'url' => '/local/meetinghouse_transcript/cohort_comparison.php',
            'label' => get_string('link_cohort_comparison', 'block_meetinghouse_admin'),
            'icon' => 'i/scales',
            'class' => '',
        ];

        // Placement against exam results, for the people who may see exam psychometrics.
        if (has_capability('local/meetinghouse_transcript:viewexamreview_admin', \context_system::instance())) {
            $groups['students'][] = [
                'url' => '/blocks/meetinghouse_admin/cohort_psychometrics.php',
                'label' => get_string('link_cohort_psychometrics', 'block_meetinghouse_admin'),
                'icon' => 'i/scales',
                'class' => '',
            ];
        }

        // Faculty roster.
        $groups['teachers'][] = [
            'url' => '/local/meetinghouse_hub/roster.php',
            'label' => get_string('link_faculty_roster', 'block_meetinghouse_admin'),
            'icon' => 'i/users',
            'class' => '',
        ];

        // Grade distribution.
        $groups['students'][] = [
            'url' => '/local/meetinghouse_transcript/grade_distribution.php',
            'label' => get_string('link_grade_distribution', 'block_meetinghouse_admin'),
            'icon' => 'i/grades',
            'class' => '',
        ];

        // Hours & deficit.
        $groups['teachers'][] = [
            'url' => '/local/meetinghouse_hub/hours_report.php',
            'label' => get_string('link_hours_report', 'block_meetinghouse_admin'),
            'icon' => 'i/report',
            'class' => '',
        ];

        // Overdue attendance audit (cross-instance). Shown if the user has
        // audit capability on at least one of the currently-running instances.
        $showaudit = is_siteadmin();
        if (!$showaudit) {
            try {
                [$runningsql, $runningparams] = \mod_mhattendance\shared_register::running_sql('ca', time());
                $running = $DB->get_records_sql(
                    "SELECT ca.id, ca.course FROM {mhattendance} ca WHERE $runningsql",
                    $runningparams,
                    0,
                    20
                );
                foreach ($running as $inst) {
                    $cm = get_coursemodule_from_instance('mhattendance', $inst->id);
                    if (!$cm) {
                        continue;
                    }
                    $ctx = context_module::instance($cm->id);
                    if (has_capability('mod/mhattendance:audit', $ctx)) {
                        $showaudit = true;
                        break;
                    }
                }
            } catch (\Throwable $e) {
                // The audit link stays hidden when the attendance table is missing or the lookup fails.
                $showaudit = false;
            }
        }
        if ($showaudit) {
            $groups['attendance'][] = [
                'url' => '/mod/mhattendance/audit_all.php',
                'label' => get_string('link_audit_all', 'block_meetinghouse_admin'),
                'icon' => 'i/warning',
                'class' => '',
            ];
        }

        // Placement results.
        $groups['students'][] = [
            'url' => '/local/meetinghouse_transcript/placement_results.php',
            'label' => get_string('link_placement_results', 'block_meetinghouse_admin'),
            'icon' => 'i/scales',
            'class' => '',
        ];

        // Program outcomes cross-cohort table.
        if (
            has_capability(
                'local/meetinghouse_transcript:viewall',
                \context_system::instance()
            )
        ) {
            $groups['students'][] = [
                'url' => '/local/meetinghouse_transcript/program_outcomes.php',
                'label' => get_string('link_program_outcomes', 'block_meetinghouse_admin'),
                'icon' => 'i/report',
                'class' => '',
            ];
        }

        // Recent transcripts.
        $groups['students'][] = [
            'url' => '/local/meetinghouse_transcript/index.php',
            'label' => get_string('link_recent', 'block_meetinghouse_admin'),
            'icon' => 'i/report',
            'class' => '',
        ];

        // Teacher effectiveness.
        $groups['teachers'][] = [
            'url' => '/local/meetinghouse_transcript/teacher_effectiveness.php',
            'label' => get_string('link_teacher_effectiveness', 'block_meetinghouse_admin'),
            'icon' => 'i/cohort',
            'class' => '',
        ];

        // Teacher schedule.
        $groups['teachers'][] = [
            'url' => '/local/meetinghouse_hub/schedule.php',
            'label' => get_string('link_teacher_schedule', 'block_meetinghouse_admin'),
            'icon' => 'i/calendar',
            'class' => '',
        ];

        // Weekly digest.
        $groups['activity'][] = [
            'url' => '/local/meetinghouse_transcript/weekly_digest.php',
            'label' => get_string('link_weekly_digest', 'block_meetinghouse_admin'),
            'icon' => 'i/email',
            'class' => '',
        ];

        return array_map([$this, 'sort_links'], $groups);
    }

    /**
     * Links for the dashboards section.
     *
     * @param array $cohorts Cohort records
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_dashboard_links(array $cohorts): array {
        $links = [];

        // Master index link at the top of the dashboard list.
        $links[] = [
            'url' => '/local/meetinghouse_transcript/all_dashboards.php',
            'label' => get_string('link_all_dashboards', 'block_meetinghouse_admin'),
            'icon' => 'i/viewsection',
            'class' => 'text-primary fw-semibold',
        ];

        // Admin preview of student/teacher/coord blocks.
        $links[] = [
            'url' => '/local/meetinghouse_transcript/block_previews.php',
            'label' => get_string('link_block_previews', 'block_meetinghouse_admin'),
            'icon' => 'i/switchrole',
            'class' => 'text-primary fw-semibold',
        ];

        foreach ($cohorts as $c) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/dashboard.php?cohortid=' . $c->id,
                'label' => format_string($c->name),
                'icon' => 'i/dashboard',
                'class' => '',
            ];
        }
        if (has_capability('moodle/site:config', \context_system::instance())) {
            $links[] = [
                'url' => '/blocks/meetinghouse_admin/former_cohorts.php',
                'label' => get_string('link_former_cohorts', 'block_meetinghouse_admin'),
                'icon' => 'i/folder',
                'class' => 'text-muted',
            ];
        }
        return $links;
    }

    /**
     * Cohorts that currently have a program schedule uploaded.
     */
    private function get_scheduled_cohorts(): array {
        global $DB;
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists('local_meetinghouse_transcript_schedules')) {
            return [];
        }
        return $DB->get_records_sql(
            "SELECT co.id, co.name
               FROM {cohort} co
               JOIN {local_meetinghouse_transcript_schedules} s ON s.cohortid = co.id
              WHERE co.name <> :staffcohort
           ORDER BY co.name ASC",
            ['staffcohort' => \local_meetinghouse_core\staff_cohort::name()]
        );
    }

    /**
     * Build links to view each cohort's program schedule.
     *
     * @param array $cohorts Cohort records
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_program_schedule_links(array $cohorts): array {
        $links = [];
        foreach ($cohorts as $c) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/program_schedule.php?cohortid=' . $c->id,
                'label' => format_string($c->name),
                'icon' => 'i/timer',
                'class' => '',
            ];
        }
        return $links;
    }

    /**
     * Links for the transcripts section.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_transcript_links(): array {
        $syscontext = \context_system::instance();
        $links = [];

        // Admin-tier: pick a scheme to enter grades for. Teachers reach
        // enter_grades.php directly via their dashboard link, so this
        // picker is only useful (and only shown) to users who hold a
        // cross-scheme capability.
        if (
            has_capability('local/meetinghouse_transcript:viewall', $syscontext)
                || has_capability(
                    'local/meetinghouse_transcript:manageexamschemes',
                    $syscontext
                )
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/enter_grades_pick.php',
                'label' => get_string(
                    'link_enter_grades',
                    'block_meetinghouse_admin'
                ),
                'icon' => 'i/edit',
                'class' => '',
            ];
        }

        if (
            get_capability_info('local/meetinghouse_transcript:flagintegrity')
                && has_capability('local/meetinghouse_transcript:flagintegrity', $syscontext)
        ) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/exam_integrity.php',
                'label' => get_string('es_int_all', 'local_meetinghouse_transcript'),
                'icon' => 'i/flagged',
                'class' => '',
            ];
        }

        $links[] = [
            'url' => '/local/meetinghouse_transcript/generate.php',
            'label' => get_string('link_generate', 'block_meetinghouse_admin'),
            'icon' => 'a/download_all',
            'class' => '',
        ];
        $links[] = [
            'url' => '/local/meetinghouse_transcript/documents.php',
            'label' => get_string('link_issued_documents', 'block_meetinghouse_admin'),
            'icon' => 'i/files',
            'class' => '',
        ];
        $links[] = [
            'url' => '/local/meetinghouse_transcript/release_grades.php',
            'label' => get_string('link_release_grades', 'block_meetinghouse_admin'),
            'icon' => 'i/checked',
            'class' => '',
        ];
        $links[] = [
            'url' => '/local/meetinghouse_transcript/verify.php',
            'label' => get_string('link_verify', 'block_meetinghouse_admin'),
            'icon' => 'i/valid',
            'class' => '',
        ];

        return $links;
    }

    /**
     * Links for the attendance section.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_attendance_links(): array {
        global $USER, $DB;

        $links = [];

        try {
            $dbman = $DB->get_manager();
            if (!$dbman->table_exists('mhattendance')) {
                return $links;
            }

            // Active cohorts = cohorts whose members are enrolled in a course
            // that has a currently-running attendance instance. A viewer bound
            // to a school sees that school's cohorts; a site admin sees them all.
            $cohorts = \mod_mhattendance\api::get_active_cohorts();
            if (class_exists('\local_meetinghouse_transcript\school_scope')) {
                $cohorts = \local_meetinghouse_transcript\school_scope::filter_cohorts($cohorts);
            }

            foreach ($cohorts as $c) {
                $links[] = [
                    'url' => '/mod/mhattendance/cohort_overview.php?cohortid=' . $c->id,
                    'label' => format_string($c->name),
                    'icon' => 'i/cohort',
                    'class' => '',
                ];
            }

            // Site-wide admin tools (kept alphabetized).
            if (is_siteadmin()) {
                $links[] = [
                    'url' => '/mod/mhattendance/behaviortypes.php',
                    'label' => get_string('link_behavior_types', 'block_meetinghouse_admin'),
                    'icon' => 'i/settings',
                    'class' => '',
                ];
            }
        } catch (\Throwable $e) {
            debugging('block_meetinghouse_admin attendance: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }

        return $links;
    }

    /**
     * Links for the system section.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_system_links(): array {
        $links = [
            [
                'url' => '/local/meetinghouse_transcript/analytics.php',
                'label' => get_string('link_analytics', 'block_meetinghouse_admin'),
                'icon' => 'i/report',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/tenants.php',
                'label' => get_string('link_manage_tenants', 'block_meetinghouse_admin'),
                'icon' => 'i/cohort',
                'class' => '',
            ],
            [
                'url' => '/local/meetinghouse_transcript/roles_setup.php',
                'label' => get_string('link_role_setup', 'block_meetinghouse_admin'),
                'icon' => 'i/permissions',
                'class' => '',
            ],
        ];

        if (!get_config('local_meetinghouse_transcript', 'setup_complete')) {
            $links[] = [
                'url' => '/local/meetinghouse_transcript/wizard_setup.php',
                'label' => get_string('link_first_setup', 'block_meetinghouse_admin'),
                'icon' => 'i/warning',
                'class' => 'text-warning fw-bold',
            ];
        }

        return $links;
    }

    /**
     * Links to Moodle's own admin pages.
     *
     * @return array List of link arrays with url, label, icon and class
     */
    private function get_moodle_admin_links(): array {
        return [
            [
                'url' => '/admin/user.php',
                'label' => get_string('link_browse_users', 'block_meetinghouse_admin'),
                'icon' => 'i/users',
                'class' => '',
            ],
            [
                'url' => '/admin/tool/uploaduser/index.php',
                'label' => get_string('link_upload_users', 'block_meetinghouse_admin'),
                'icon' => 'i/import',
                'class' => '',
            ],
            [
                'url' => '/cohort/index.php',
                'label' => get_string('link_manage_cohorts', 'block_meetinghouse_admin'),
                'icon' => 'i/cohort',
                'class' => '',
            ],
            [
                'url' => '/course/management.php',
                'label' => get_string('link_manage_courses', 'block_meetinghouse_admin'),
                'icon' => 'i/course',
                'class' => '',
            ],
            [
                'url' => '/admin/settings.php?section=local_meetinghouse_transcript',
                'label' => get_string('link_transcript_settings', 'block_meetinghouse_admin'),
                'icon' => 'i/settings',
                'class' => '',
            ],
            [
                'url' => '/admin/tasklogs.php',
                'label' => get_string('link_task_logs', 'block_meetinghouse_admin'),
                'icon' => 'i/log',
                'class' => '',
            ],
        ];
    }

    // Rendering helpers.

    /**
     * Order links by their label, so one that depends on a right lands in
     * its place and not at the end.
     *
     * @param array $links List of link arrays
     * @return array
     */
    private function sort_links(array $links): array {
        \core_collator::asort_array_of_arrays_by_key($links, 'label');
        return array_values($links);
    }

    /**
     * Render one section of links, or nothing when it has none.
     *
     * @param string $title Section heading
     * @param string $id Section id
     * @param array $links Link arrays
     * @return string HTML
     */
    private function render_section(string $title, string $id, array $links): string {
        global $OUTPUT;

        if (empty($links)) {
            return '';
        }

        $html = '<div class="pm-section">';
        $html .= '<div class="pm-section-header">';
        $html .= '<strong class="small text-uppercase text-muted">' . $title . '</strong>';
        $html .= '</div>';
        $html .= '<div class="pm-section-body mt-1">';

        foreach ($links as $link) {
            if (!empty($link['cohort_dropdown'])) {
                $html .= $this->render_cohort_dropdown($link);
                continue;
            }

            $url = new moodle_url($link['url']);
            $class = 'pm-link d-block py-1 small ' . ($link['class'] ?? '');

            $html .= '<a href="' . $url->out(false) . '" class="' . $class . '">';
            if (!empty($link['icon'])) {
                $html .= $OUTPUT->pix_icon(
                    $link['icon'],
                    '',
                    'moodle',
                    ['class' => 'icon me-1', 'style' => 'width:16px;height:16px']
                );
            }
            $html .= $link['label'];
            $html .= '</a>';
        }

        $html .= '</div></div>';
        return $html;
    }

    /**
     * Render a link as a dropdown with one entry per visible cohort.
     *
     * @param array $link Link array whose cohort_dropdown key names the target page
     * @return string HTML
     */
    private function render_cohort_dropdown(array $link): string {
        global $OUTPUT;

        $cohorts = $this->get_visible_cohorts();
        if (empty($cohorts)) {
            return '';
        }

        $type = $link['cohort_dropdown'];
        $urlbases = [
            'closeout' => '/local/meetinghouse_transcript/wizard_closeout.php',
            'placement' => '/local/meetinghouse_transcript/placement_review.php',
        ];
        $urlbase = $urlbases[$type] ?? '/local/meetinghouse_transcript/wizard_closeout.php';

        $html = '<div class="dropdown d-block py-1">';
        // Moodle 4.4 and 4.5 ship Bootstrap 4 (data-toggle); 5.x ships Bootstrap 5 (data-bs-toggle).
        $html .= '<a href="#" class="small dropdown-toggle text-decoration-none" '
            . 'data-toggle="dropdown" data-bs-toggle="dropdown">';
        if (!empty($link['icon'])) {
            $html .= $OUTPUT->pix_icon(
                $link['icon'],
                '',
                'moodle',
                ['class' => 'icon me-1', 'style' => 'width:16px;height:16px']
            );
        }
        $html .= $link['label'] . '</a>';
        $html .= '<ul class="dropdown-menu">';

        foreach ($cohorts as $c) {
            $url = new moodle_url($urlbase, ['cohortid' => $c->id]);
            $html .= '<li><a class="dropdown-item small" href="' . $url->out(false) . '">'
                . format_string($c->name) . '</a></li>';
        }

        $html .= '</ul></div>';
        return $html;
    }

    /**
     * Cohorts the viewer may see, by name.
     *
     * @return array Cohort records keyed by id
     */
    private function get_visible_cohorts(): array {
        global $DB;

        try {
            if (is_siteadmin()) {
                return $DB->get_records('cohort', null, 'name ASC');
            }

            if (class_exists('\local_meetinghouse_transcript\tenant_context')) {
                // Check if tenant tables exist before querying.
                $dbman = $DB->get_manager();
                if ($dbman->table_exists('local_meetinghouse_transcript_tenant_users')) {
                    $tc = \local_meetinghouse_transcript\tenant_context::current();
                    return $tc->get_visible_cohorts();
                }
            }

            return $DB->get_records('cohort', null, 'name ASC');
        } catch (\Throwable $e) {
            // A failed lookup must not hand a school's delegate every school's cohorts: show none.
            debugging('The cohort list could not be built: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [];
        }
    }
}
