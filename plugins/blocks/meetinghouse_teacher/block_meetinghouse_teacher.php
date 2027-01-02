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
 * Teacher dashboard block: class roster, attendance links, schedule and PD tracking.
 *
 * @package    block_meetinghouse_teacher
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class block_meetinghouse_teacher extends block_base {
    /**
     * Set the block title.
     */
    public function init(): void {
        $this->title = get_string('pluginname', 'block_meetinghouse_teacher');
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
                get_string('block_unavailable', 'block_meetinghouse_teacher'),
                ['class' => 'small text-muted']
            );
            debugging('block_meetinghouse_teacher: ' . $e->getMessage(), DEBUG_DEVELOPER);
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
        // with a teacher-picker instead of hiding the block entirely.
        if ($previewuserid === null && is_siteadmin()) {
            return $this->render_admin_preview_mode();
        }

        $targetuserid = $previewuserid ?? (int) $USER->id;

        // Find courses where user has a teacher role. Uses every role
        // cloned from the editingteacher or teacher archetype.
        $teacherroles = get_archetype_roles('editingteacher')
                      + get_archetype_roles('teacher');
        $teacherroleids = array_map(
            static fn($r) => (int) $r->id,
            $teacherroles
        );
        if (empty($teacherroleids)) {
            return '';
        }
        [$tinsql, $tinparams] = $DB->get_in_or_equal(
            $teacherroleids,
            SQL_PARAMS_NAMED,
            'tr'
        );
        $teachercourses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.shortname, c.fullname
               FROM {course} c
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
               JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = :uid
              WHERE ra.roleid $tinsql
                AND c.id <> :siteid
           ORDER BY c.shortname ASC",
            array_merge(
                ['uid' => $targetuserid, 'level' => CONTEXT_COURSE, 'siteid' => SITEID],
                $tinparams
            )
        );

        // The role goes when a class ends, and the office may still be waiting for its ratings. Who is asked, and for
        // which school's class, is decided there.
        $requests = self::rating_requests($targetuserid);
        if (empty($teachercourses)) {
            return $requests;
        }

        // Partition rule: staff taken out of every school keep their course roles,
        // so the roles alone must not open the school's courses and schedules. A
        // preview shows what the previewed teacher sees, so it takes their school.
        if ($isadminpreview) {
            $tc = \local_meetinghouse_transcript\tenant_context::for_user($targetuserid);
            $noschool = !$tc->is_super_admin() && !$tc->get_visible_cohort_ids();
            $notice = $noschool ? get_string(
                $tc->has_tenant() ? 'exam_schoolempty' : 'exam_noschool',
                'local_meetinghouse_transcript'
            ) : '';
        } else {
            $noschool = \local_meetinghouse_transcript\school_scope::is_empty();
            $notice = $noschool ? \local_meetinghouse_transcript\school_scope::empty_notice() : '';
        }
        if ($noschool) {
            return '<div class="alert alert-warning py-2 mb-0 small">' . s($notice) . '</div>';
        }

        // A course can hold several schools' classes, so a role in the course, a group
        // seat or a schedule row left from another school must not list that school's
        // class: every list below is held to the teacher's school by the class group.
        $hubscope = \local_meetinghouse_hub\school_scope::for_user($targetuserid);
        $teachercourses = self::courses_in_scope($teachercourses, $hubscope);
        if (empty($teachercourses)) {
            return $requests;
        }

        $html = $requests;
        $today = usergetmidnight(time());
        // Read in the server's zone, as the attendance module and the hub's
        // coverage read the same timestamp: the sessions listed here must be
        // the ones the register counts and the cover is granted for. A change
        // to the user's zone has to be made in all of them together.
        $dow = (int) date('w', $today);

        // Check if mhattendance module exists.
        $dbman = $DB->get_manager();
        $hasattendance = $dbman->table_exists('mhattendance');

        // Today's coverage status section.
        // Check if this user is covering someone else today, or if their
        // own classes are being covered by someone else.
        $coveringfor = [];     // Teachers I am covering for today.
        $coveredby = null;     // Teacher covering for me today.
        if ($dbman->table_exists('local_meetinghouse_hub_coverage')) {
            $coveringfor = $DB->get_records_sql(
                "SELECT c.id, c.requesterid, u.firstname, u.lastname
                   FROM {local_meetinghouse_hub_coverage} c
                   JOIN {user} u ON u.id = c.requesterid
                  WHERE c.coveredby = :uid AND c.coveragedate = :day",
                ['uid' => $targetuserid, 'day' => \local_meetinghouse_core\schedule_day::today()]
            );
            $coveredby = $DB->get_record_sql(
                "SELECT c.id, u.firstname, u.lastname
                   FROM {local_meetinghouse_hub_coverage} c
                   JOIN {user} u ON u.id = c.coveredby
                  WHERE c.requesterid = :uid AND c.coveragedate = :day",
                ['uid' => $targetuserid, 'day' => \local_meetinghouse_core\schedule_day::today()]
            );
        }

        if (!empty($coveringfor)) {
            $names = [];
            $coveredids = [];
            foreach ($coveringfor as $cf) {
                $names[] = trim($cf->firstname . ' ' . $cf->lastname);
                $coveredids[] = (int) $cf->requesterid;
            }
            $html .= '<div class="alert alert-info py-2 mb-3 small">'
                . get_string('covering_today', 'block_meetinghouse_teacher', s(implode(', ', $names)))
                . '</div>';

            // Pull the covered teachers' scheduled sessions for today from
            // local_meetinghouse_hub_schedule (canonical source of who teaches
            // what when) rather than from mhattendance instances. This
            // way coverage is visible regardless of whether mhattendance
            // is set up, group memberships are populated, etc.  -  and
            // when nothing matches we can still render a clear empty
            // state instead of silently rendering nothing.
            $covsessions = self::get_coverage_sessions_today(
                $coveredids,
                $today,
                $dow,
                $hubscope
            );

            $html .= '<div class="tp-section">';
            $html .= '<div class="tp-header small text-uppercase text-muted '
                . 'fw-bold mb-2">' . get_string('sessions_to_cover', 'block_meetinghouse_teacher') . '</div>';

            if (!empty($covsessions)) {
                $bycovered = [];
                foreach ($covsessions as $s) {
                    $bycovered[$s->coveredname][] = $s;
                }
                ksort($bycovered);
                $multi = count($bycovered) > 1;
                foreach ($bycovered as $cname => $sessions) {
                    if ($multi) {
                        $html .= '<div class="small fw-semibold mt-2">'
                            . s($cname) . '</div>';
                    }
                    foreach ($sessions as $s) {
                        $classlabel = $s->coursename
                            ? s($s->coursename)
                            : get_string('course_fallback', 'block_meetinghouse_teacher', (int) $s->courseid);
                        if (!empty($s->groupname)) {
                            $classlabel = get_string(
                                'course_with_group',
                                'block_meetinghouse_teacher',
                                (object) ['course' => $classlabel, 'group' => s($s->groupname)]
                            );
                        }
                        $line = get_string('coverage_session_line', 'block_meetinghouse_teacher', (object) [
                            'class' => $classlabel,
                            'start' => s($s->starttime),
                            'end' => s($s->endtime),
                        ]);
                        if (!empty($s->cmid)) {
                            $params = ['id' => (int) $s->cmid, 'date' => $today];
                            if (!empty($s->sessionnumber)) {
                                $params['session'] = (int) $s->sessionnumber;
                            }
                            // For course-wide mhattendance instances
                            // (instgroupid = 0/null), pass the schedule's
                            // groupid so attendance.php filters students
                            // to the covered teacher's group rather than
                            // defaulting to the covering teacher's own
                            // group memberships.
                            if (empty($s->instgroupid) && !empty($s->groupid)) {
                                $params['groupid'] = (int) ($s->registergroupid ?? $s->groupid);
                            }
                            $url = new moodle_url(
                                '/mod/mhattendance/attendance.php',
                                $params
                            );
                            $html .= '<div class="ps-1"><a href="'
                                . $url->out(false) . '">' . $line . '</a></div>';
                        } else {
                            $html .= '<div class="ps-1">' . $line
                                . ' <small class="text-muted">'
                                . get_string('no_attendance_instance', 'block_meetinghouse_teacher')
                                . '</small></div>';
                        }
                    }
                }
            } else {
                $html .= '<div class="text-muted">'
                    . get_string('no_sessions_to_cover', 'block_meetinghouse_teacher') . '</div>';
                // Row counts that explain an empty list are for a developer, never the page.
                if (is_siteadmin() && debugging('', DEBUG_DEVELOPER)) {
                    $diag = self::diagnose_empty_coverage($coveredids, $today, $dow);
                    if ($diag !== '') {
                        debugging('block_meetinghouse_teacher: no sessions to cover. ' . $diag, DEBUG_DEVELOPER);
                    }
                }
            }
            $html .= '</div>';
        }
        if ($coveredby) {
            $coveredname = trim($coveredby->firstname . ' ' . $coveredby->lastname);
            $html .= '<div class="alert alert-info py-2 mb-3 small">'
                . get_string('covered_today', 'block_meetinghouse_teacher', s($coveredname)) . '</div>';
        }

        // Build attendance instance map by course (if available).
        // Only show instances tied to groups the teacher is a member of  -  a
        // teacher assigned to only the morning group in a course shouldn't
        // see the evening group's mhattendance instance.
        $attmap = []; // Keyed by course id, each a list of instance objects.
        if ($hasattendance) {
            $courseids = array_keys($teachercourses);
            [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
            $params['now'] = time() - 30 * DAYSECS;

            // Teacher's group memberships  -  used to filter instances.
            // Ints, because the strict in_array() below never matches the
            // strings the database driver returns, which hid every
            // group-bound register from its own teacher.
            $teachergroupids = array_map('intval', $DB->get_fieldset_sql(
                "SELECT DISTINCT groupid FROM {groups_members} WHERE userid = :uid",
                ['uid' => $targetuserid]
            ));

            $params['now2'] = $params['now'];
            $instances = $DB->get_records_sql(
                "SELECT ca.id, ca.name, ca.course, ca.groupid, ca.sessions_per_day,
                        ca.days_of_week, ca.startdate, ca.enddate,
                        c.shortname AS coursename, cm.id AS cmid, g.name AS groupname
                   FROM {mhattendance} ca
                   JOIN {course} c ON c.id = ca.course
                   JOIN {course_modules} cm ON cm.instance = ca.id
                   JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
              LEFT JOIN {groups} g ON g.id = ca.groupid
                  WHERE ca.course {$insql}
                    AND (ca.enddate > :now OR ca.enddate = 0
                         OR EXISTS (SELECT 1
                                      FROM {mhattendance_classes} rc
                                     WHERE rc.instanceid = ca.id AND (rc.enddate > :now2 OR rc.enddate = 0)))
               ORDER BY c.shortname ASC, g.name ASC",
                $params
            );

            // One entry for each class of a register several share, with the class's own dates and times.
            foreach (\mod_mhattendance\api::by_class($instances, $targetuserid) as $inst) {
                $ctx = context_module::instance($inst->cmid);
                if (!has_capability('mod/mhattendance:takeattendance', $ctx)) {
                    continue;
                }
                // If the instance is tied to a specific group, skip it unless
                // the teacher is in that group. Course-wide instances
                // (groupid NULL or 0) fall through so site admins and
                // course-only teachers still see them.
                $instgroup = (int) ($inst->groupid ?? 0);
                if (
                    $instgroup > 0 && (!in_array($instgroup, $teachergroupids, true)
                        || !self::group_in_scope($hubscope, $instgroup))
                ) {
                    continue;
                }
                // The register of a transcript course is this teacher's only for classes without one of their own.
                $record = '\local_meetinghouse_transcript\transcript_course';
                if (
                    $instgroup === 0 && $record::cohorts_for_courses([(int) $inst->course])
                        && !$record::groups_on_register((int) $inst->course, $targetuserid)
                ) {
                    continue;
                }
                $attmap[$inst->course][] = $inst;
            }
        }

        // Today's sessions section, shown only when attendance exists.
        if (!empty($attmap)) {
            $html .= '<div class="tp-section">';
            $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                . get_string('todays_sessions', 'block_meetinghouse_teacher') . '</div>';

            // If the user is being covered for today, their own sessions
            // aren't theirs to take  -  render them struck-through and not
            // clickable so the covering teacher's workflow is the one in
            // play (their sessions appear in the 'You are covering' banner
            // above with working links).
            $isbeingcovered = !empty($coveredby);

            $anysessions = false;
            foreach ($attmap as $cid => $cinsts) {
                foreach ($cinsts as $inst) {
                    $sessions = \mod_mhattendance\api::sessions_due($inst, $today);
                    if (!$sessions) {
                        continue;
                    }
                    // Check if this mhattendance instance corresponds to
                    // a mock class. local_meetinghouse_hub's hours helper walks
                    // the class/building/cohort/client mock cascade for
                    // any row with courseid+groupid.
                    $instmock = false;
                    if (class_exists('\local_meetinghouse_hub\hours')) {
                        $probe = (object) [
                            'courseid' => $inst->course,
                            'groupid'  => (int) ($inst->groupid ?? 0),
                        ];
                        if (!empty($inst->regclass)) {
                            // The mock flag sits on the class, in the course it studies in.
                            $probe->groupid = (int) $inst->regclass->classgroupid;
                            $probe->courseid = (int) $DB->get_field('groups', 'courseid', ['id' => $probe->groupid]);
                        }
                        $instmock = \local_meetinghouse_hub\hours::is_schedule_mock($probe);
                    }
                    foreach ($sessions as $sess) {
                        $anysessions = true;
                        $taken = \mod_mhattendance\api::has_marks($inst, $today, (int) $sess->sessionnumber);
                        $icon = $taken ? '&#10003;' : '&#9679;';
                        $cls = $taken ? 'text-success' : 'text-primary fw-bold';
                        $classlabel = s($inst->coursename);
                        if (!empty($inst->groupname)) {
                            $classlabel = get_string(
                                'course_with_group',
                                'block_meetinghouse_teacher',
                                (object) ['course' => $classlabel, 'group' => s($inst->groupname)]
                            );
                        }
                        $mockbadge = $instmock
                            ? '<span class="badge bg-dark me-1">'
                                . get_string('mock_badge', 'block_meetinghouse_teacher') . '</span>'
                            : '';
                        // Every part is escaped here, so the label is printed as it is below.
                        $label = get_string('session_label', 'block_meetinghouse_teacher', (object) [
                            'class' => $classlabel,
                            'number' => (int) $sess->sessionnumber,
                            'start' => s($sess->starttime),
                            'end' => s($sess->endtime),
                        ]);

                        if ($isbeingcovered) {
                            // Display-only, struck through so the user
                            // knows the class exists but isn't theirs
                            // to take that day.
                            $html .= '<div class="small py-1 text-muted" '
                                . 'style="text-decoration: line-through;">'
                                . $mockbadge . $icon . ' ' . $label
                                . ' <em>' . get_string('session_covered', 'block_meetinghouse_teacher') . '</em></div>';
                        } else if ($taken) {
                            $html .= '<div class="small py-1 ' . $cls . '">' . $mockbadge . $icon . ' ' . $label
                                . ' <span class="text-muted">'
                                . get_string('session_done', 'block_meetinghouse_teacher') . '</span></div>';
                        } else {
                            $url = new moodle_url('/mod/mhattendance/attendance.php', [
                                'id' => $inst->cmid,
                                'date' => $today,
                                'session' => $sess->sessionnumber,
                            ] + (empty($inst->regclass) ? [] : ['groupid' => $inst->groupid]));
                            $html .= '<a href="' . $url->out(false)
                                . '" class="small d-block py-1 ' . $cls . ' text-decoration-none">'
                                . $mockbadge . $icon . ' ' . $label . ' &rarr;</a>';
                        }
                    }
                }
            }

            if (!$anysessions) {
                $html .= '<div class="small text-muted">'
                    . get_string('no_sessions_today', 'block_meetinghouse_teacher') . '</div>';
            }
            $html .= '</div>';
        }

        $ratingclasses = [];
        if (class_exists('\\local_meetinghouse_transcript\\class_ratings')) {
            foreach (\local_meetinghouse_transcript\class_ratings::my_classes($targetuserid) as $class) {
                $ratingclasses[(int) $class->courseid][] = $class;
            }
        }

        // My courses section.
        $html .= '<div class="tp-section">';
        $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
            . get_string('my_courses', 'block_meetinghouse_teacher') . '</div>';

        foreach ($teachercourses as $course) {
            $courseurl = new moodle_url('/course/view.php', ['id' => $course->id]);
            $html .= '<a href="' . $courseurl->out(false)
                . '" class="small d-block py-1 text-decoration-none">'
                . $OUTPUT->pix_icon('i/course', '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                . ' ' . s($course->shortname) . '</a>';

            // Attendance sub-links if available.
            if (isset($attmap[$course->id])) {
                foreach ($attmap[$course->id] as $inst) {
                    // Disambiguate when a teacher has multiple groups in the
                    // same course  -  show the group name inline.
                    $grpsuffix = !empty($inst->groupname) ? ' (' . s($inst->groupname) . ')' : '';
                    $linkparams = ['id' => $inst->cmid] + (empty($inst->regclass) ? [] : ['groupid' => $inst->groupid]);

                    $html .= '<a href="' . (new moodle_url('/mod/mhattendance/view.php', $linkparams))->out(false)
                        . '" class="small d-block py-1 text-muted text-decoration-none" style="padding-left:20px">'
                        . '&#8627; ' . get_string('attendance', 'block_meetinghouse_teacher') . $grpsuffix . '</a>';

                    $html .= '<a href="' . (new moodle_url('/mod/mhattendance/behavior.php', $linkparams))->out(false)
                        . '" class="small d-block py-1 text-muted text-decoration-none" style="padding-left:20px">'
                        . '&#8627; ' . get_string('log_behavior', 'block_meetinghouse_teacher') . $grpsuffix . '</a>';
                }
            }
            foreach ($ratingclasses[$course->id] ?? [] as $class) {
                $url = new moodle_url('/local/meetinghouse_transcript/class_ratings.php', ['groupid' => (int) $class->id]);
                $html .= '<a href="' . $url->out(false)
                    . '" class="small d-block py-1 text-muted text-decoration-none" style="padding-left:20px">'
                    . '&#8627; ' . get_string('class_ratings', 'block_meetinghouse_teacher')
                    . ' (' . s($class->name) . ')</a>';
            }
        }
        $html .= '</div>';

        // Upcoming courses section.
        // Scheduled assignments that haven't started yet.
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('local_meetinghouse_hub_schedule')) {
            [$upscope, $upparams] = self::schedule_scope($hubscope, 'tup');
            $upcoming = $DB->get_records_sql(
                "SELECT c.id, c.shortname, c.fullname,
                        MIN(sc.effectivefrom) AS startson
                   FROM {local_meetinghouse_hub_schedule} sc
                   JOIN {course} c ON c.id = sc.courseid
                  WHERE sc.userid = :uid
                    AND sc.effectivefrom > :today
                    AND $upscope
               GROUP BY c.id, c.shortname, c.fullname
               ORDER BY MIN(sc.effectivefrom) ASC, c.shortname ASC",
                ['uid' => $targetuserid, 'today' => $today] + $upparams
            );
            if (!empty($upcoming)) {
                $html .= '<div class="tp-section">';
                $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                    . get_string('upcoming_courses', 'block_meetinghouse_teacher') . '</div>';
                foreach ($upcoming as $c) {
                    $startlabel = \local_meetinghouse_core\schedule_day::format((int) $c->startson, '%Y-%m-%d');
                    $courseurl = new moodle_url('/course/view.php', ['id' => $c->id]);
                    $html .= '<a href="' . $courseurl->out(false)
                        . '" class="small d-block py-1 text-decoration-none">'
                        . $OUTPUT->pix_icon(
                            'i/calendar',
                            '',
                            'moodle',
                            ['class' => 'icon', 'style' => 'width:14px']
                        )
                        . ' ' . s($c->shortname)
                        . ' <span class="text-muted">'
                        . get_string('starts_on', 'block_meetinghouse_teacher', s($startlabel)) . '</span></a>';
                }
                $html .= '</div>';
            }
        }

        // Program schedules section for the teacher's cohorts.
        if ($dbman->table_exists('local_meetinghouse_transcript_schedules')) {
            // Cohorts belong to one school, so this list is held to the teacher's school as the app's is.
            [$psscope, $psparams] = $hubscope->cohort_sql('co.id', 'tps');
            $cohortrows = $DB->get_records_sql(
                "SELECT DISTINCT co.id, co.name
                   FROM {cohort} co
                   JOIN {cohort_members} cm ON cm.cohortid = co.id
                   JOIN {groups_members} gm ON gm.userid = cm.userid
                   JOIN {groups_members} me ON me.groupid = gm.groupid AND me.userid = :uid
                   JOIN {local_meetinghouse_transcript_schedules} s ON s.cohortid = co.id
                  WHERE co.name <> :staffcohort AND $psscope
               ORDER BY co.name ASC",
                ['uid' => $targetuserid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()] + $psparams
            );
            if (!empty($cohortrows)) {
                $html .= '<div class="tp-section">';
                $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                    . get_string('program_schedules', 'block_meetinghouse_teacher') . '</div>';
                foreach ($cohortrows as $c) {
                    $url = new moodle_url(
                        '/local/meetinghouse_transcript/program_schedule.php',
                        ['cohortid' => $c->id]
                    );
                    $html .= '<a href="' . $url->out(false)
                        . '" class="small d-block py-1 text-decoration-none">'
                        . $OUTPUT->pix_icon(
                            'i/timer',
                            '',
                            'moodle',
                            ['class' => 'icon', 'style' => 'width:14px']
                        )
                        . ' ' . s($c->name) . '</a>';
                }
                $html .= '</div>';
            }
        }

        // My week section, a schedule preview.
        if ($dbman->table_exists('local_meetinghouse_hub_schedule')) {
            [$wkscope, $wkparams] = self::schedule_scope($hubscope, 'twk');
            // The dates of this teaching week: a row shows on a day only while
            // it is in force, so a change in mid-week shows each teacher on
            // their own days.
            $weekstart = \local_meetinghouse_hub\work_week::week_start(\local_meetinghouse_core\schedule_day::today());
            $firstday = \local_meetinghouse_core\teaching_week::first_day();
            $weekentries = $DB->get_records_sql(
                "SELECT sc.id, sc.courseid, sc.groupid, sc.dayofweek,
                        sc.classroom, sc.building, sc.iscore, sc.effectivefrom, sc.effectiveto,
                        ts.starttime, ts.endtime,
                        c.shortname AS courseshortname,
                        g.name AS groupname
                   FROM {local_meetinghouse_hub_schedule} sc
              LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
              LEFT JOIN {course} c ON c.id = sc.courseid
              LEFT JOIN {groups} g ON g.id = sc.groupid
                  WHERE sc.userid = :uid
                    AND sc.effectivefrom <= :weekend
                    AND (sc.effectiveto IS NULL OR sc.effectiveto = 0 OR sc.effectiveto >= :weekstart)
                    AND $wkscope
               ORDER BY sc.dayofweek ASC, ts.starttime ASC",
                ['uid' => $targetuserid, 'weekend' => \local_meetinghouse_core\schedule_day::plus_days($weekstart, 7) - 1,
                    'weekstart' => $weekstart] + $wkparams
            );
            $weekentries = array_filter($weekentries, function ($e) use ($weekstart, $firstday) {
                $day = \local_meetinghouse_core\schedule_day::plus_days($weekstart, ((int) $e->dayofweek - $firstday + 7) % 7);
                return (int) $e->effectivefrom <= $day
                    && \local_meetinghouse_core\schedule_day::in_force(empty($e->effectiveto) ? null : (int) $e->effectiveto, $day);
            });

            if (!empty($weekentries)) {
                $daynames = [];
                foreach (['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'] as $daynum => $daykey) {
                    $daynames[$daynum] = get_string($daykey, 'calendar');
                }
                $byday = [];
                foreach ($weekentries as $e) {
                    $byday[(int) $e->dayofweek][] = $e;
                }
                ksort($byday);

                $html .= '<div class="tp-section tp-wide">';
                $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                    . get_string('myweek', 'block_meetinghouse_teacher') . '</div>';
                $hasmockhelper = class_exists('\local_meetinghouse_hub\hours');
                $html .= '<div class="tp-days">';
                foreach ($byday as $d => $entries) {
                    $istoday = ($d === $dow);
                    $html .= '<div>';
                    $html .= '<div class="small mb-1' . ($istoday ? ' fw-bold' : '') . '">'
                        . s($daynames[$d] ?? '?') . '</div>';
                    foreach ($entries as $e) {
                        // Escaped here, so the row below prints it as it is.
                        $loc = trim(($e->classroom ? s($e->classroom) : '') . ' '
                            . ($e->building
                                ? get_string('building_label', 'block_meetinghouse_teacher', s($e->building)) : ''));
                        $emock = $hasmockhelper
                            && \local_meetinghouse_hub\hours::is_schedule_mock($e);
                        $eot = !$emock && empty($e->iscore);
                        $prefix = '';
                        if ($emock) {
                            $prefix = '<span class="badge bg-dark me-1">'
                                . get_string('mock_badge', 'block_meetinghouse_teacher') . '</span>';
                        } else if ($eot) {
                            $prefix = '<span class="badge bg-warning text-dark me-1">'
                                . get_string('overtime_badge', 'block_meetinghouse_teacher') . '</span>';
                        }
                        $rowstyle = 'padding-left:18px';
                        if ($emock) {
                            $rowstyle .= '; opacity:0.65';
                        }
                        $html .= '<div class="small text-muted py-0" style="' . $rowstyle . '">'
                            . $prefix
                            . s(($e->starttime ?? '?') . '  -  ' . ($e->endtime ?? '?')) . '   '
                            . s($e->courseshortname ?? '') . ' / ' . s($e->groupname ?? '')
                            . ($loc !== '' ? '   <em>' . $loc . '</em>' : '')
                            . '</div>';
                    }
                    $html .= '</div>';
                }
                $html .= '</div>';
                $html .= '<div class="mt-2">';
                $html .= '<a href="' . (new moodle_url('/local/meetinghouse_hub/myschedule.php'))->out(false)
                    . '" class="small text-decoration-none">'
                    . get_string('full_schedule', 'block_meetinghouse_teacher') . ' &rarr;</a>';
                $html .= '</div>';
                $html .= '</div>';
            }
        }

        // Quick links section.
        // In categories, each ordered by label.
        $html .= '<div class="tp-section tp-wide">';
        $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-1">'
            . get_string('quick_links', 'block_meetinghouse_teacher') . '</div>';

        $links = [
            ['my_appraisal', '/blocks/meetinghouse_admin/appraisal.php', 'i/competencies', 'myrecord'],
            ['my_availability', '/local/meetinghouse_hub/availability.php', 'i/calendar', 'schedules'],
            ['my_hours', '/local/meetinghouse_hub/myschedule.php', 'i/duration', 'myrecord'],
            ['my_observations', '/blocks/meetinghouse_admin/my_observations.php', 'i/preview', 'myrecord'],
            ['my_pd', '/local/meetinghouse_hub/pd.php', 'i/badge', 'myrecord'],
            ['request_attendance', '/local/meetinghouse_hub/request_attendance.php', 'i/edit', 'requests'],
            ['request_behavior', '/local/meetinghouse_hub/request_behavior.php', 'i/delete', 'requests'],
            ['request_coverage', '/local/meetinghouse_hub/request_coverage.php', 'i/userevent', 'requests'],
            ['request_leave', '/local/meetinghouse_hub/leave.php', 'i/calendareventtime', 'requests'],
        ];
        // Alphabetize by visible label. Two links lead to the Program Manager
        // block, which this block does not require: no link to a page that is
        // not installed.
        $hasadminblock = core_component::get_component_directory('block_meetinghouse_admin') !== null;
        // The hub's self-service pages are for its own staff. A coordinator or client sees
        // this panel through a teacher-type role without being hub staff, and is not
        // offered a link the hub would refuse.
        $hubcaps = [
            '/local/meetinghouse_hub/availability.php' => 'local/meetinghouse_hub:editavailability',
            '/local/meetinghouse_hub/pd.php' => 'local/meetinghouse_hub:submitpd',
        ];
        $categories = array_fill_keys(['myrecord', 'requests', 'schedules'], []);
        foreach ($links as $l) {
            if (!$hasadminblock && strpos($l[1], '/blocks/meetinghouse_admin/') === 0) {
                continue;
            }
            if (
                strpos($l[1], '/local/meetinghouse_hub/') === 0 && !\local_meetinghouse_hub\staff_access::can(
                    $hubcaps[$l[1]] ?? 'local/meetinghouse_hub:viewown',
                    $targetuserid
                )
            ) {
                continue;
            }
            $categories[$l[3]][] = ['label' => get_string($l[0], 'block_meetinghouse_teacher'), 'url' => $l[1], 'icon' => $l[2]];
        }
        // Shown only to someone the pages let in: the schedule once it is
        // published, the makeups once there is a class or a makeup.
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_schedule_engine')
                && \local_meetinghouse_transcript\exam_schedule_engine::can_view($targetuserid)
        ) {
            $categories['schedules'][] = ['label' => get_string('exam_schedule', 'block_meetinghouse_teacher'),
                'url' => '/local/meetinghouse_transcript/exam_schedule.php', 'icon' => 'i/calendar'];
        }
        if (
            class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager')
                && \local_meetinghouse_transcript\exam_makeup_manager::can_open((int) $targetuserid)
        ) {
            $categories['schedules'][] = ['label' => get_string('makeups', 'local_meetinghouse_transcript'),
                'url' => '/local/meetinghouse_transcript/exam_makeups.php', 'icon' => 'i/calendar'];
        }
        if (class_exists('\\local_meetinghouse_transcript\\rating_scales')) {
            $categories['schedules'][] = ['label' => get_string('rscales', 'local_meetinghouse_transcript'),
                'url' => '/local/meetinghouse_transcript/scales.php', 'icon' => 'i/scales'];
        }
        if (
            class_exists('\\local_meetinghouse_transcript\\student_feedback')
                && \local_meetinghouse_transcript\student_feedback::has_survey((int) $targetuserid)
        ) {
            $categories['myrecord'][] = ['label' => get_string('my_student_feedback', 'block_meetinghouse_teacher'),
                'url' => '/local/meetinghouse_transcript/student_feedback.php', 'icon' => 't/message'];
        }

        $html .= '<div class="tp-cats">';
        foreach (array_filter($categories) as $category => $links) {
            \core_collator::asort_array_of_arrays_by_key($links, 'label');
            $html .= '<div><div class="small text-muted fw-semibold mt-2 mb-1">'
                . get_string('linkcat_' . $category, 'block_meetinghouse_teacher') . '</div>';
            foreach ($links as $l) {
                $html .= '<a href="' . (new moodle_url($l['url']))->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon($l['icon'], '', 'moodle', ['class' => 'icon', 'style' => 'width:14px'])
                    . ' ' . s($l['label']) . '</a>';
            }
            $html .= '</div>';
        }
        $html .= '</div>';
        $html .= '</div>';

        // Exam grade entry section.
        // Schemes covering groups this teacher teaches. Shows draft +
        // released; teachers can enter scores in either state. Late
        // entries on released schemes are visible to students
        // immediately - which is intentional, but the page warns about
        // it on entry.
        //
        // No has_capability() check here: the teacher's archetype
        // role assignment is at course context, not system context,
        // so a system-context check would return false even though
        // they hold the cap effectively. The SQL below already
        // restricts to schemes whose group lives in a course where
        // the user holds editingteacher or teacher - that role
        // assignment itself is the ground truth.
        $dbman2 = $DB->get_manager();
        if ($dbman2->table_exists('local_meetinghouse_transcript_exam_scheme_groups')) {
            $teacherroles2 = get_archetype_roles('editingteacher')
                          + get_archetype_roles('teacher');
            $roleids = array_map(static fn($r) => (int) $r->id, $teacherroles2);
            if (!empty($roleids)) {
                [$tinsql, $tinparams] = $DB->get_in_or_equal(
                    $roleids,
                    SQL_PARAMS_NAMED,
                    'tr'
                );
                $params = array_merge(['uid' => $targetuserid], $tinparams);
                $teacherschemes = $DB->get_records_sql(
                    "SELECT DISTINCT s.id, s.state, s.cohortid,
                            co.name AS cohortname
                       FROM {local_meetinghouse_transcript_exam_schemes} s
                       JOIN {cohort} co ON co.id = s.cohortid
                       JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
                       JOIN {groups} g ON g.id = sg.groupid
                       JOIN {course} c ON c.id = g.courseid
                       JOIN {context} ctx ON ctx.instanceid = c.id
                                          AND ctx.contextlevel = 50
                       JOIN {role_assignments} ra ON ra.contextid = ctx.id
                                                 AND ra.userid = :uid
                                                 AND ra.roleid $tinsql
                   ORDER BY co.name ASC, s.id ASC",
                    $params
                );
                if (!empty($teacherschemes)) {
                    $html .= '<div class="tp-section">';
                    $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                        . get_string('exam_grade_entry', 'block_meetinghouse_teacher')
                        . '</div>';
                    foreach ($teacherschemes as $s) {
                        $statebadge = $s->state === 'released'
                            ? '<span class="badge text-bg-success small">'
                                . get_string('released', 'block_meetinghouse_teacher')
                                . '</span>'
                            : '<span class="badge text-bg-secondary small">'
                                . get_string('draft', 'block_meetinghouse_teacher')
                                . '</span>';

                        // Hydrate group + course names for this scheme.
                        $gids = \local_meetinghouse_transcript\exam_scheme_engine::get_scheme_groups((int) $s->id);
                        $label = format_string($s->cohortname);
                        if (!empty($gids)) {
                            [$ginsql, $ginparams] = $DB->get_in_or_equal(
                                $gids,
                                SQL_PARAMS_NAMED,
                                'g'
                            );
                            $rows2 = $DB->get_records_sql(
                                "SELECT g.id, g.name, c.shortname
                                   FROM {groups} g JOIN {course} c ON c.id = g.courseid
                                  WHERE g.id $ginsql ORDER BY g.name ASC",
                                $ginparams
                            );
                            $names = [];
                            $courses = [];
                            foreach ($rows2 as $r2) {
                                $names[] = format_string($r2->name);
                                if (!in_array($r2->shortname, $courses, true)) {
                                    $courses[] = $r2->shortname;
                                }
                            }
                            if (!empty($names)) {
                                $label = implode(', ', $names);
                                if (!empty($courses)) {
                                    $label .= ' <span class="text-muted">('
                                        . s(implode(', ', $courses)) . ')</span>';
                                }
                            }
                        }

                        $url = new moodle_url(
                            '/local/meetinghouse_transcript/enter_grades.php',
                            ['schemeid' => $s->id]
                        );
                        $html .= '<a href="' . $url->out(false)
                            . '" class="small d-block py-1 text-decoration-none">'
                            . $OUTPUT->pix_icon(
                                'i/grades',
                                '',
                                'moodle',
                                ['class' => 'icon', 'style' => 'width:14px']
                            )
                            . ' ' . $label . ' '
                            . $statebadge . '</a>';
                    }
                    $html .= '</div>';
                }
            }
        }

        // Exam reviews section.
        // Class-level exam review reports for groups the teacher leads.
        // The destination page does its own filtering by group membership
        // and ownership, so we surface a single link if the teacher has
        // ANY group with attempt data.
        if ($dbman2->table_exists('local_meetinghouse_transcript_examrev_attempt')) {
            $hasanyclass = $DB->record_exists_sql(
                "SELECT 1
                   FROM {local_meetinghouse_transcript_examrev_attempt} a
                   JOIN {groups_members} gm ON gm.userid = a.userid
                   JOIN {groups_members} mygm ON mygm.groupid = gm.groupid
                                              AND mygm.userid = :uid",
                ['uid' => $targetuserid]
            );
            if ($hasanyclass || is_siteadmin($targetuserid)) {
                $html .= '<div class="tp-section">';
                $html .= '<div class="tp-header small text-uppercase text-muted fw-bold mb-2">'
                    . get_string('exam_reviews', 'block_meetinghouse_teacher') . '</div>';
                $url = new moodle_url(
                    '/local/meetinghouse_transcript/teacher_exam_class_report.php'
                );
                $html .= '<a href="' . $url->out(false)
                    . '" class="small d-block py-1 text-decoration-none">'
                    . $OUTPUT->pix_icon(
                        'i/report',
                        '',
                        'moodle',
                        ['class' => 'icon', 'style' => 'width:14px']
                    )
                    . ' ' . get_string(
                        'view_class_exam_reports',
                        'block_meetinghouse_teacher'
                    ) . '</a>';
                $html .= '</div>';
            }
        }

        return '<div class="tp-grid">' . $html . '</div>';
    }

    /**
     * A notice for each class the office has asked this teacher to rate.
     *
     * @param int $userid
     * @return string
     */
    private static function rating_requests(int $userid): string {
        if (!class_exists('\\local_meetinghouse_transcript\\class_rating_request')) {
            return '';
        }
        $html = '';
        foreach (\local_meetinghouse_transcript\class_rating_request::open_for_teacher($userid) as $request) {
            $text = '<strong>' . get_string(
                'class_ratings_requested',
                'block_meetinghouse_teacher',
                s(\local_meetinghouse_transcript\class_rating_request::name($request))
            ) . '</strong>';
            if ($request->timedue) {
                $overdue = \local_meetinghouse_transcript\class_rating_request::overdue($request);
                $text .= ' ' . get_string(
                    $overdue ? 'class_ratings_overdue' : 'class_ratings_due',
                    'block_meetinghouse_teacher',
                    \local_meetinghouse_transcript\class_rating_request::day($request)
                );
            }
            $url = new moodle_url(
                '/local/meetinghouse_transcript/class_ratings.php',
                ['groupid' => (int) $request->groupid]
            );
            $html .= '<div class="alert alert-warning py-2 mb-3 small">' . $text . ' <a href="' . $url->out(false) . '">'
                . get_string('class_ratings_open', 'block_meetinghouse_teacher') . '</a></div>';
        }
        return $html;
    }

    /**
     * Render the block in admin-preview mode: show a teacher picker
     * at the top and render the block body for the selected teacher.
     */
    private function render_admin_preview_mode(): string {
        global $DB;

        // The choice is stored, so a link without the session key must not change it.
        $setid = optional_param('set_admin_teacher', 0, PARAM_INT);
        if (
            $setid > 0 && confirm_sesskey() &&
            $DB->record_exists('user', ['id' => $setid, 'deleted' => 0])
        ) {
            set_user_preference('block_meetinghouse_teacher_adminpreview', $setid);
        }

        $previewid = (int) get_user_preferences('block_meetinghouse_teacher_adminpreview', 0);

        $teachers = $DB->get_records_sql(
            "SELECT DISTINCT u.id, u.firstname, u.lastname
               FROM {user} u
               JOIN {role_assignments} ra ON ra.userid = u.id
               JOIN {role} r ON r.id = ra.roleid
              WHERE r.shortname IN ('teacher', 'editingteacher', 'pm_teacher')
                AND u.deleted = 0 AND u.suspended = 0
           ORDER BY u.firstname ASC, u.lastname ASC",
            [],
            0,
            500
        );

        if (empty($teachers)) {
            return '<p class="small text-muted">'
                . get_string('adminpreview_no_teachers', 'block_meetinghouse_teacher')
                . '</p>';
        }
        if (!$previewid || !isset($teachers[$previewid])) {
            $previewid = (int) array_key_first($teachers);
        }

        $pageurl = ($this->page && $this->page->url) ? clone $this->page->url : new moodle_url('/my/');
        $pageurl->remove_params('set_admin_teacher', 'sesskey');
        $action = $pageurl->out_omit_querystring();

        $html = '<form method="get" action="' . s($action)
            . '" class="mb-2 p-2 rounded"'
            . ' style="background:#fff3cd;border:1px solid #ffeaa7">';
        foreach ($pageurl->params() as $k => $v) {
            $html .= '<input type="hidden" name="' . s($k)
                . '" value="' . s($v) . '">';
        }
        $selectid = html_writer::random_id('mhteacherpreview');
        $html .= '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        $html .= '<label class="small fw-semibold d-block mb-1" for="' . $selectid . '">';
        $html .= get_string('adminpreview_label_teacher', 'block_meetinghouse_teacher');
        $html .= '</label>';
        $html .= '<div class="d-flex flex-wrap gap-2">';
        $html .= '<select name="set_admin_teacher" id="' . $selectid . '"'
            . ' class="form-select form-select-sm w-auto">';
        foreach ($teachers as $t) {
            $sel = ($t->id == $previewid) ? ' selected' : '';
            $label = trim($t->firstname . ' ' . $t->lastname);
            $html .= '<option value="' . (int) $t->id . '"' . $sel . '>'
                . s($label) . '</option>';
        }
        $html .= '</select>';
        $html .= '<button type="submit" class="btn btn-secondary btn-sm">'
            . get_string('adminpreview_submit', 'block_meetinghouse_teacher') . '</button></div>';
        $html .= '</form>';

        try {
            $body = $this->render_for_user($previewid);
        } catch (\Throwable $e) {
            $body = '<p class="small text-danger">'
                . s($e->getMessage()) . '</p>';
        }
        if (trim($body) === '') {
            $body = '<p class="small text-muted">'
                . get_string('adminpreview_empty', 'block_meetinghouse_teacher')
                . '</p>';
        }

        return $html . $body;
    }

    /**
     * For each covered teacher (requester), find their scheduled sessions
     * for today from local_meetinghouse_hub_schedule, and link each one to its
     * matching mhattendance instance/session when one exists.
     *
     * Schedule rows are the canonical source of who teaches what when
     * (the same data the Manage Schedule UI shows). Pulling from there
     * means coverage stays visible even when mhattendance instances
     * haven't been created, group memberships are out of sync, or the
     * mhattendance days_of_week field disagrees with the timetable.
     *
     * @param int[] $coveredids requester userids
     * @param int $today midnight timestamp
     * @param int $dow 0=Sun..6=Sat
     * @param \local_meetinghouse_hub\school_scope $hubscope The covering teacher's school
     * @return array of objects with coveredname, courseid, coursename,
     *         groupname, starttime, endtime, cmid|null, sessionnumber|null
     */
    private static function get_coverage_sessions_today(
        array $coveredids,
        int $today,
        int $dow,
        \local_meetinghouse_hub\school_scope $hubscope
    ): array {
        global $DB;
        if (empty($coveredids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(
            $coveredids,
            SQL_PARAMS_NAMED,
            'cu'
        );
        [$scopesql, $scopeparams] = self::schedule_scope($hubscope, 'tcv');
        $params += $scopeparams;
        $params['now'] = $today;
        $params['now2'] = \local_meetinghouse_core\schedule_day::today();
        $params['dow'] = $dow;

        $rows = $DB->get_records_sql(
            "SELECT sc.id, sc.userid, sc.courseid, sc.groupid,
                    ts.starttime, ts.endtime, ts.sortorder,
                    co.shortname AS coursename, g.name AS groupname,
                    u.firstname, u.lastname
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
               JOIN {user} u ON u.id = sc.userid
          LEFT JOIN {course} co ON co.id = sc.courseid
          LEFT JOIN {groups} g ON g.id = sc.groupid
              WHERE sc.userid {$insql}
                AND sc.dayofweek = :dow
                AND sc.effectivefrom <= :now
                AND (sc.effectiveto IS NULL OR sc.effectiveto = 0
                     OR sc.effectiveto >= :now2)
                AND $scopesql
           ORDER BY u.lastname, u.firstname, ts.sortorder",
            $params
        );

        if (empty($rows)) {
            return [];
        }

        // Resolve mhattendance cmid + matching session number per
        // (courseid, groupid). Cache to avoid repeated lookups when a
        // teacher has multiple timeslots in the same class.
        $instcache = [];
        $sesscache = [];
        $out = [];
        foreach ($rows as $r) {
            $r->coveredname = trim($r->firstname . ' ' . $r->lastname);
            $r->cmid = null;
            $r->sessionnumber = null;
            $r->instanceid = null;

            $key = ((int) $r->courseid) . ':' . ((int) $r->groupid);
            if (!array_key_exists($key, $instcache)) {
                // Match either a group-specific instance (ca.groupid =
                // schedule.groupid) or a course-wide instance (ca.groupid
                // null/0). Course-wide is the common pattern for
                // courses where one mhattendance covers every group;
                // attendance.php filters students by the URL groupid we
                // pass below. Prefer group-specific when both exist.
                $instcache[$key] = $DB->get_record_sql(
                    "SELECT ca.id AS instanceid, cm.id AS cmid,
                            ca.groupid AS instgroupid
                       FROM {mhattendance} ca
                       JOIN {course_modules} cm ON cm.instance = ca.id
                       JOIN {modules} m ON m.id = cm.module
                            AND m.name = 'mhattendance'
                      WHERE ca.course = :cid
                        AND (ca.groupid = :gid
                             OR ca.groupid IS NULL OR ca.groupid = 0)
                   ORDER BY CASE WHEN ca.groupid = :gid2
                            THEN 0 ELSE 1 END",
                    ['cid' => (int) $r->courseid,
                     'gid' => (int) $r->groupid,
                     'gid2' => (int) $r->groupid],
                    IGNORE_MULTIPLE
                ) ?: null;
            }
            $inst = $instcache[$key];
            // A class on its program's shared register is taken there, under the group that stands for it.
            $place = \mod_mhattendance\shared_register::place((int) $r->groupid);
            if ($place) {
                $r->instanceid = $place->instanceid;
                $r->cmid = $place->cmid;
                $r->instgroupid = 0;
                $r->registergroupid = $place->groupid;
                foreach (\mod_mhattendance\shared_register::sessions($place->row) as $session) {
                    if ($session->starttime === $r->starttime) {
                        $r->sessionnumber = (int) $session->sessionnumber;
                    }
                }
            } else if ($inst) {
                $r->instanceid = (int) $inst->instanceid;
                $r->cmid = (int) $inst->cmid;
                $r->instgroupid = (int) ($inst->instgroupid ?? 0);
                $skey = $r->instanceid . ':' . $r->starttime;
                if (!array_key_exists($skey, $sesscache)) {
                    $sesscache[$skey] = $DB->get_field(
                        'mhattendance_sessions',
                        'sessionnumber',
                        ['instanceid' => $r->instanceid, 'regclassid' => 0,
                         'starttime' => $r->starttime],
                        IGNORE_MISSING
                    ) ?: null;
                }
                if ($sesscache[$skey] !== null) {
                    $r->sessionnumber = (int) $sesscache[$skey];
                }
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * SQL holding schedule rows (alias sc) to the teacher's school. A row with
     * no group names no class, so there is nothing of another school in it.
     * Only a class that demonstrably belongs to another school is left out
     * (its group holds that school's students, or, while empty, its branch is
     * that school's), so a class set up ahead of its students still shows to
     * the teacher it is assigned to.
     *
     * @param \local_meetinghouse_hub\school_scope $hubscope
     * @param string $prefix Parameter name prefix, unique within the query
     * @return array [string sql, array params]
     */
    private static function schedule_scope(\local_meetinghouse_hub\school_scope $hubscope, string $prefix): array {
        [$sql, $params] = $hubscope->not_foreign_class_sql('sc.groupid', $prefix);
        return ["(sc.groupid IS NULL OR sc.groupid = 0 OR $sql)", $params];
    }

    /**
     * Is a register's group of the teacher's school? Judged as schedule_scope()
     * judges a schedule row's group.
     *
     * @param \local_meetinghouse_hub\school_scope $hubscope
     * @param int $groupid
     * @return bool
     */
    private static function group_in_scope(\local_meetinghouse_hub\school_scope $hubscope, int $groupid): bool {
        global $DB;
        if ($hubscope->sees_all()) {
            return true;
        }
        [$sql, $params] = $hubscope->not_foreign_class_sql('g.id', 'tgr');
        $params['tgrid'] = $groupid;
        return $DB->record_exists_sql("SELECT 1 FROM {groups} g WHERE g.id = :tgrid AND $sql", $params);
    }

    /**
     * The teacher's courses less those whose hub classes all belong to other
     * schools. A course with no class at all (a placement course) carries no
     * school and stays.
     *
     * @param array $courses id => course record
     * @param \local_meetinghouse_hub\school_scope $hubscope
     * @return array
     */
    private static function courses_in_scope(array $courses, \local_meetinghouse_hub\school_scope $hubscope): array {
        global $DB;
        if (
            !$courses || $hubscope->sees_all()
                || !$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')
        ) {
            return $courses;
        }
        [$cinsql, $cinparams] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED, 'tco');
        [$clscope, $clparams] = $hubscope->not_foreign_class_sql('cl.groupid', 'tcl');
        $withclass = $DB->get_fieldset_sql(
            "SELECT DISTINCT cl.courseid FROM {local_meetinghouse_hub_classes} cl WHERE cl.courseid $cinsql",
            $cinparams
        );
        $withown = $DB->get_fieldset_sql(
            "SELECT DISTINCT cl.courseid FROM {local_meetinghouse_hub_classes} cl
              WHERE cl.courseid $cinsql AND $clscope",
            $cinparams + $clparams
        );
        return array_diff_key($courses, array_flip(array_diff($withclass, $withown)));
    }

    /**
     * Developer diagnostic for "Sessions to cover today" coming back
     * empty. Reports per-covered-teacher schedule-row counts and filter
     * outcomes, for the debugging() output only.
     *
     * @param int[] $coveredids
     * @param int $today
     * @param int $dow
     * @return string plain text; empty if there is nothing to report
     */
    private static function diagnose_empty_coverage(
        array $coveredids,
        int $today,
        int $dow
    ): string {
        global $DB;
        if (empty($coveredids)) {
            return '';
        }
        $lines = [];
        foreach ($coveredids as $uid) {
            $u = $DB->get_record(
                'user',
                ['id' => $uid],
                'id, firstname, lastname',
                IGNORE_MISSING
            );
            if (!$u) {
                continue;
            }
            $name = trim($u->firstname . ' ' . $u->lastname);

            $totalrows = $DB->count_records(
                'local_meetinghouse_hub_schedule',
                ['userid' => $uid]
            );
            $todayrows = $DB->count_records_sql(
                "SELECT COUNT(*) FROM {local_meetinghouse_hub_schedule}
                  WHERE userid = :uid AND dayofweek = :dow
                    AND effectivefrom <= :now
                    AND (effectiveto IS NULL OR effectiveto = 0
                         OR effectiveto >= :now2)",
                ['uid' => $uid, 'dow' => $dow,
                'now' => $today,
                'now2' => \local_meetinghouse_core\schedule_day::today()]
            );
            $groupcount = $DB->count_records(
                'groups_members',
                ['userid' => $uid]
            );

            $lines[] = sprintf(
                '%s: %d total schedule rows, %d active for today (dow=%d), '
                . '%d group memberships',
                $name,
                (int) $totalrows,
                (int) $todayrows,
                $dow,
                (int) $groupcount
            );
        }
        if (empty($lines)) {
            return '';
        }
        return implode('; ', $lines);
    }
}
