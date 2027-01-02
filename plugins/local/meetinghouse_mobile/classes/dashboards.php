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

namespace local_meetinghouse_mobile;

use local_meetinghouse_transcript\class_rating_request;
use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\transcript_course;

/**
 * The five Meetinghouse dashboard blocks as data for the app.
 *
 * Each builder follows its block's get_content() for the user the token
 * belongs to: the same gates, sections, links, labels and figures, in the
 * same order. The blocks' admin preview modes are not ported; a site admin
 * gets each block's ordinary path as themselves. Where the blocks print
 * hard-coded English, the strings live in this plugin instead.
 *
 * Badge counts become stat items so the app can color them; every label is
 * plain text because the app renders no HTML.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class dashboards {
    /** @var string Plugin component, for this plugin's own strings. */
    private const C = 'local_meetinghouse_mobile';

    /**
     * Every dashboard the user sees, in the contract's order.
     *
     * @return array[] Each with key, title, sections
     */
    public static function for_current_user(): array {
        $out = [];
        $builders = [
            'student'     => 'student',
            'teacher'     => 'teacher',
            'leadteacher' => 'leadteacher',
            'coordinator' => 'coordinator',
            'admin'       => 'admin',
        ];
        foreach ($builders as $key => $method) {
            // A block that is not installed shows nobody anything.
            if (!\core_component::get_component_directory('block_meetinghouse_' . $key)) {
                continue;
            }
            try {
                $sections = self::$method();
            } catch (\Throwable $e) {
                // The blocks never break the dashboard; neither does one bad section here.
                debugging('local_meetinghouse_mobile ' . $key . ': ' . $e->getMessage(), DEBUG_DEVELOPER);
                $sections = null;
            }
            if ($sections === null) {
                continue;
            }
            $sections = array_values(array_filter($sections, static fn($s) => !empty($s['items'])));
            if (!$sections) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'title' => self::text(get_string('pluginname', 'block_meetinghouse_' . $key)),
                'sections' => $sections,
            ];
        }
        return $out;
    }

    // Student: block_meetinghouse_student.

    /**
     * My Progress. Only ever the caller's own records.
     *
     * @return array[]|null Null when the block would render nothing
     */
    private static function student(): ?array {
        global $USER, $DB;

        $b = 'block_meetinghouse_student';
        $syscontext = \context_system::instance();
        $uid = (int) $USER->id;

        // The block never shows a site admin their own progress, only the preview picker.
        if (is_siteadmin()) {
            return null;
        }
        if (
            has_capability('local/meetinghouse_transcript:manage', $syscontext, null, false)
                || has_capability('local/meetinghouse_transcript:viewall', $syscontext, null, false)
        ) {
            return null;
        }
        if (self::holds_teacher_role($uid)) {
            return null;
        }

        $dbman = $DB->get_manager();
        $sections = [];

        $behavior = self::student_behavior($uid);
        if ($behavior !== null) {
            $sections[] = self::section(get_string('behavior_score', $b), [
                self::item(
                    'stat',
                    get_string('behavior_score', $b),
                    self::pct($behavior),
                    '',
                    '',
                    'attendance',
                    self::band_tone($behavior)
                ),
            ]);
        }

        $items = [];
        foreach (self::student_attendance($uid) as $att) {
            $pct = (float) $att->attendance_pct;
            $items[] = self::item(
                'stat',
                $att->coursename,
                self::pct($pct),
                get_string('attendance_counts', self::C, (object) [
                    'present' => (int) $att->present, 'absent' => (int) $att->absent,
                    'late' => (int) $att->late, 'excused' => (int) $att->excused,
                ]),
                '',
                'attendance',
                self::band_tone($pct)
            );
        }
        $sections[] = self::section(get_string('my_attendance', $b), $items);

        $items = [];
        foreach (self::student_classes($uid) as $mc) {
            $time = '';
            if (!empty($mc->shiftstart) && !empty($mc->shiftend)) {
                $time = str_replace(':', '', $mc->shiftstart) . ' - ' . str_replace(':', '', $mc->shiftend);
            }
            $detail = [self::text($mc->shiftname)];
            if (!empty($mc->teachers)) {
                $detail[] = get_string('teacher_names', self::C, $mc->teachers);
            }
            $loc = array_filter([
                $mc->campusname ?? '',
                !empty($mc->buildingname) ? get_string('building_short', self::C, $mc->buildingname) : '',
                $mc->roomname ?? '',
            ]);
            if ($loc) {
                $detail[] = implode(', ', $loc);
            }
            $items[] = self::item(
                'row',
                $mc->courseshortname . ' - ' . $mc->groupname,
                $time,
                implode('; ', array_filter($detail)),
                '',
                'class'
            );
        }
        $sections[] = self::section(get_string('my_classes', $b), $items);

        // Released schemes only, filtered in SQL, so a draft grade never reaches the student.
        if ($dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')) {
            $schemes = $DB->get_records_sql(
                "SELECT DISTINCT s.id, c.name AS cohort_name
                   FROM {local_meetinghouse_transcript_exam_schemes} s
                   JOIN {cohort} c ON c.id = s.cohortid
                   JOIN {cohort_members} cm ON cm.cohortid = s.cohortid AND cm.userid = :uid1
                   JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
                   JOIN {groups_members} gm ON gm.groupid = sg.groupid AND gm.userid = :uid2
                  WHERE s.state = 'released'
               ORDER BY c.name ASC",
                ['uid1' => $uid, 'uid2' => $uid]
            );
            if ($schemes) {
                $items = [];
                foreach ($schemes as $s) {
                    $total = \local_meetinghouse_transcript\exam_scheme_engine::compute_total((int) $s->id, $uid);
                    $label = self::fmt($s->cohort_name);
                    $gids = \local_meetinghouse_transcript\exam_scheme_engine::get_scheme_groups((int) $s->id);
                    if ($gids) {
                        [$ginsql, $ginparams] = $DB->get_in_or_equal($gids, SQL_PARAMS_NAMED, 'g');
                        $names = $DB->get_fieldset_sql(
                            "SELECT name FROM {groups} WHERE id $ginsql ORDER BY name ASC",
                            $ginparams
                        );
                        if ($names) {
                            $label .= ' - ' . implode(', ', array_map([self::class, 'fmt'], $names));
                        }
                    }
                    $items[] = self::item(
                        'row',
                        $label,
                        $total !== null ? self::pct(round($total, 1)) : '-',
                        '',
                        '',
                        'grade'
                    );
                }
                $items[] = self::link(
                    get_string('view_all_exam_grades', $b),
                    '/local/meetinghouse_transcript/my_grades.php',
                    [],
                    'grade'
                );
                $sections[] = self::section(get_string('my_exam_grades', $b), $items);
            }
        }

        // Sittings are confirmed long before any grade is released, so the schedule stands alone.
        if (
            $dbman->table_exists('local_meetinghouse_transcript_exam_sittings')
                && \local_meetinghouse_transcript\exam_schedule_engine::can_view($uid)
                && $DB->record_exists_sql(
                    "SELECT 1
                       FROM {local_meetinghouse_transcript_exam_sittings} st
                       JOIN {groups_members} gm ON gm.groupid = st.groupid AND gm.userid = :uid
                       JOIN {local_meetinghouse_transcript_exams} e ON e.id = st.examid
                       JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
                       JOIN {cohort} c ON c.id = s.cohortid AND c.visible = 1
                      WHERE st.status = 'confirmed'",
                    ['uid' => $uid]
                )
        ) {
            $sections[] = self::section(get_string('exam_schedule', $b), [
                self::link(get_string('exam_schedule', $b), '/local/meetinghouse_transcript/exam_schedule.php', [], 'exam'),
            ]);
        }

        $items = [];
        foreach (self::makeups_ready() ? \local_meetinghouse_transcript\exam_makeup_manager::upcoming_for($uid) : [] as $makeup) {
            $items[] = self::item('row', $makeup->exam, '', $makeup->when, $makeup->url->out(false), 'exam');
        }
        if ($items) {
            $sections[] = self::section(get_string('makeups', 'local_meetinghouse_transcript'), $items);
        }

        if (
            $dbman->table_exists('local_meetinghouse_transcript_examrev_attempt')
                && $DB->record_exists('local_meetinghouse_transcript_examrev_attempt', ['userid' => $uid])
        ) {
            $sections[] = self::section(get_string('exam_reviews', $b), [
                self::link(
                    get_string('view_exam_reviews', $b),
                    '/local/meetinghouse_transcript/student_exam_reviews.php',
                    [],
                    'exam'
                ),
            ]);
        }

        $items = [];
        foreach (self::student_grades($uid) as $g) {
            // The stored total is out of the item's maximum, so scale to the range before the percent sign.
            $range = (float) $g->grademax - (float) $g->grademin;
            $gpct = $g->grade !== null && $range > 0
                ? round(((float) $g->grade - (float) $g->grademin) / $range * 100, 1) : null;
            $items[] = self::item('row', $g->coursename, $gpct !== null ? self::pct($gpct) : '-', '', '', 'grade');
        }
        $sections[] = self::section(get_string('my_grades', $b), $items);

        // Ruling G: the CEFR sub-level label only, never the GSE number or the score estimates.
        $level = self::student_placement($uid);
        if ($level !== '') {
            $sections[] = self::section(get_string('placement_level', $b), [
                self::item('stat', get_string('initial', $b), $level, '', '', 'placement'),
            ]);
        }

        $items = [];
        $items[] = self::link(get_string('full_grades', $b), '/grade/report/overview/index.php', [], 'grade');
        $register = '\\local_meetinghouse_transcript\\extexam\\register';
        if (
            class_exists($register) && $register::selfreport_on()
                && has_capability('local/meetinghouse_transcript:reportownextexam', $syscontext)
        ) {
            $items[] = self::link(
                get_string('extexam_my', 'local_meetinghouse_transcript'),
                '/local/meetinghouse_transcript/my_extexams.php',
                [],
                'report'
            );
        }
        $latest = $DB->get_records_sql(
            "SELECT c.id, c.name FROM {cohort} c
               JOIN {cohort_members} cm ON cm.cohortid = c.id
              WHERE cm.userid = :userid AND c.name <> :staffcohort
           ORDER BY cm.timeadded DESC, cm.id DESC",
            ['userid' => $uid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()],
            0,
            1
        );
        if ($latest) {
            $items[] = self::link(
                get_string('program_schedule', $b),
                '/local/meetinghouse_transcript/program_schedule.php',
                ['cohortid' => reset($latest)->id],
                'calendar'
            );
        }
        if ($dbman->table_exists('local_meetinghouse_transcript_absences')) {
            $pending = $DB->count_records('local_meetinghouse_transcript_absences', ['userid' => $uid, 'status' => 'pending']);
            $items[] = self::badge(
                get_string('report_absence', $b),
                $pending,
                '/local/meetinghouse_transcript/report_absence.php',
                'calendar'
            );
        }
        if ($dbman->table_exists('local_meetinghouse_transcript_info_changes')) {
            $pending = $DB->count_records('local_meetinghouse_transcript_info_changes', ['userid' => $uid, 'status' => 'pending']);
            $items[] = self::badge(
                get_string('update_my_info', $b),
                $pending,
                '/local/meetinghouse_transcript/request_info_change.php',
                'people'
            );
        }
        if (has_capability('local/meetinghouse_transcript:viewown', $syscontext, $uid, false)) {
            $items[] = self::link(get_string('my_documents', $b), '/local/meetinghouse_transcript/index.php', [], 'transcript');
        }
        $sections[] = self::section(get_string('links', self::C), $items);

        return $sections;
    }

    /**
     * Same score as the block: 100 less each incident's deduction, doubling
     * per repeat of a compounding type.
     *
     * @param int $userid
     * @return float|null
     */
    private static function student_behavior(int $userid): ?float {
        global $DB;
        if (!$DB->get_manager()->table_exists('mhattendance_behaviors')) {
            return null;
        }
        $incidents = $DB->get_records_sql(
            "SELECT b.id, b.typeid, bt.deduction, bt.compound
               FROM {mhattendance_behaviors} b
               JOIN {mhattendance_beh_types} bt ON bt.id = b.typeid
              WHERE b.userid = :uid
           ORDER BY b.timecreated ASC",
            ['uid' => $userid]
        );
        if (!$incidents) {
            return null;
        }
        $score = 100.0;
        $typecounts = [];
        foreach ($incidents as $inc) {
            $tid = (int) $inc->typeid;
            $typecounts[$tid] = ($typecounts[$tid] ?? 0) + 1;
            $deduction = (float) $inc->deduction;
            if ($inc->compound) {
                $deduction = $deduction * pow(2, $typecounts[$tid] - 1);
            }
            $score -= $deduction;
        }
        return max(0, round($score, 1));
    }

    /**
     * One summary per register that is the student's own: course-wide, their
     * class group's, or one that holds a mark of theirs from an earlier class.
     * A course two classes or two schools share has a register for each, and
     * the others are not this student's to see.
     *
     * @param int $userid
     * @return array
     */
    private static function student_attendance(int $userid): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('mhattendance')) {
            return [];
        }
        // DISTINCT because a student enrolled twice in one course would repeat the register.
        $instances = $DB->get_records_sql(
            "SELECT DISTINCT ca.id, ca.name, c.shortname AS coursename
               FROM {mhattendance} ca
               JOIN {course} c ON c.id = ca.course
               JOIN {course_modules} cm ON cm.instance = ca.id
               JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid = :uid
                AND (ca.groupid IS NULL OR ca.groupid = 0
                     OR EXISTS (SELECT 1 FROM {groups_members} sgm
                                 WHERE sgm.groupid = ca.groupid AND sgm.userid = :uid2)
                     OR EXISTS (SELECT 1 FROM {mhattendance_records} sr
                                 WHERE sr.instanceid = ca.id AND sr.userid = :uid3))
           ORDER BY c.shortname",
            ['uid' => $userid, 'uid2' => $userid, 'uid3' => $userid]
        );
        $out = [];
        foreach ($instances as $inst) {
            $summary = \mod_mhattendance\api::get_attendance_summary((int) $inst->id, $userid);
            $summary->coursename = self::fmt($inst->coursename) . ': ' . self::fmt($inst->name);
            $out[] = $summary;
        }
        return $out;
    }

    /**
     * Course totals, the placement course left out because its total is the GSE (ruling G).
     *
     * @param int $userid
     * @return array
     */
    private static function student_grades(int $userid): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.shortname AS coursename, gg.finalgrade AS grade, gi.grademax, gi.grademin
               FROM {course} c
               JOIN {enrol} e ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
               JOIN {grade_items} gi ON gi.courseid = c.id AND gi.itemtype = 'course'
          LEFT JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.userid = :uid1
              WHERE ue.userid = :uid2 AND c.id != :siteid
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
     * The first completed placement's CEFR sub-level label, as the transcript shows it.
     *
     * @param int $userid
     * @return string
     */
    private static function student_placement(int $userid): string {
        global $DB;
        if (!$DB->get_manager()->table_exists('mhcat_attempts')) {
            return '';
        }
        try {
            $initial = \local_meetinghouse_transcript\data_collector::get_initial_placement($userid);
        } catch (\Throwable $e) {
            return '';
        }
        if (!$initial) {
            return '';
        }
        return self::text((string) ($initial->cefr_sub ?? $initial->cefr_computed ?? $initial->cefrlevel ?? ''));
    }

    /**
     * Active hub classes the student sits in, with their current teachers.
     *
     * @param int $userid
     * @return array
     */
    private static function student_classes(int $userid): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
            return [];
        }
        $classes = $DB->get_records_sql(
            "SELECT cl.id, cl.courseid, co.shortname AS courseshortname, g.name AS groupname,
                    sh.name AS shiftname, sh.starttime AS shiftstart, sh.endtime AS shiftend,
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
           ORDER BY sh.sortorder, co.shortname",
            ['userid' => $userid]
        );
        // A student keeps their group after leaving a class; it is no longer theirs to show.
        $classes = array_filter($classes, static fn($cl) => empty(
            \local_meetinghouse_transcript\student_status::inactive_in_course((int) $cl->courseid, [$userid])
        ));
        if (!$classes) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($classes), SQL_PARAMS_NAMED, 'cl');
        $params['now'] = \local_meetinghouse_core\schedule_day::today();
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql(
            "SELECT DISTINCT " . $DB->sql_concat('u.id', "'-'", 'sc.classid') . " AS pk, sc.classid, $namefields
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {user} u ON u.id = sc.userid
              WHERE sc.classid $insql
                AND (sc.effectiveto IS NULL OR sc.effectiveto >= :now)
           ORDER BY u.lastname, u.firstname",
            $params
        );
        $byclass = [];
        foreach ($rows as $r) {
            $byclass[(int) $r->classid][] = fullname($r);
        }
        foreach ($classes as $cl) {
            $cl->courseshortname = self::fmt($cl->courseshortname);
            $cl->groupname = self::fmt($cl->groupname);
            $cl->teachers = !empty($byclass[(int) $cl->id]) ? implode(', ', array_unique($byclass[(int) $cl->id])) : '';
        }
        return $classes;
    }

    // Teacher: block_meetinghouse_teacher.

    /**
     * Teacher Panel. The caller's own courses, sessions and schedule.
     *
     * @return array[]|null
     */
    private static function teacher(): ?array {
        global $USER, $DB;

        $b = 'block_meetinghouse_teacher';
        $uid = (int) $USER->id;
        $roleids = self::teacher_role_ids();
        if (!$roleids) {
            return null;
        }
        [$tinsql, $tinparams] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'tr');
        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.shortname, c.fullname
               FROM {course} c
               JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
               JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = :uid
              WHERE ra.roleid $tinsql
                AND c.id != :siteid
           ORDER BY c.shortname ASC",
            array_merge(['uid' => $uid, 'level' => CONTEXT_COURSE, 'siteid' => SITEID], $tinparams)
        );
        // As in the block: what the office asks for stays when the class has ended and taken the role along.
        $requests = self::rating_requests($uid);
        if (!$courses) {
            return $requests ?: null;
        }
        // Partition rule: staff taken out of every school keep their course roles,
        // so the roles alone must not open the school's courses and schedules.
        if (school_scope::is_empty()) {
            return [self::section(get_string('pluginname', $b), [
                self::item('notice', self::text(school_scope::empty_notice()), '', '', '', 'info', 'warn'),
            ])];
        }

        // A course can hold several schools' classes, so a role in the course, a group
        // seat or a schedule row left from another school must not list that school's
        // class: every list below is held to the viewer's school by the class group.
        $hubscope = \local_meetinghouse_hub\school_scope::for_user($uid);
        $courses = self::courses_in_scope($courses, $hubscope);
        if (!$courses) {
            return $requests ?: null;
        }

        $sections = $requests;
        $today = usergetmidnight(time());
        // Read in the server's zone, as the attendance module, the hub's
        // coverage and the teacher block read the same timestamp; a change to
        // the user's zone has to be made in all of them together.
        $dow = (int) date('w', $today);
        $dbman = $DB->get_manager();
        $hasattendance = $dbman->table_exists('mhattendance');

        // Coverage for today, both directions.
        $coveringfor = [];
        $coveredby = null;
        if ($dbman->table_exists('local_meetinghouse_hub_coverage')) {
            $coveringfor = $DB->get_records_sql(
                "SELECT c.id, c.requesterid, u.firstname, u.lastname
                   FROM {local_meetinghouse_hub_coverage} c
                   JOIN {user} u ON u.id = c.requesterid
                  WHERE c.coveredby = :uid AND c.coveragedate = :day",
                ['uid' => $uid, 'day' => \local_meetinghouse_core\schedule_day::today()]
            );
            $coveredby = $DB->get_record_sql(
                "SELECT c.id, u.firstname, u.lastname
                   FROM {local_meetinghouse_hub_coverage} c
                   JOIN {user} u ON u.id = c.coveredby
                  WHERE c.requesterid = :uid AND c.coveragedate = :day",
                ['uid' => $uid, 'day' => \local_meetinghouse_core\schedule_day::today()],
                IGNORE_MULTIPLE
            );
        }
        if ($coveringfor) {
            $names = [];
            $coveredids = [];
            foreach ($coveringfor as $cf) {
                $names[] = trim($cf->firstname . ' ' . $cf->lastname);
                $coveredids[] = (int) $cf->requesterid;
            }
            $items = [self::item('notice', get_string('covering_today', self::C, implode(', ', $names)), '', '', '', 'info')];
            $covsessions = self::coverage_sessions_today($coveredids, $today, $dow, $hubscope);
            if ($covsessions) {
                usort($covsessions, static fn($x, $y) => strcmp($x->coveredname, $y->coveredname));
                $multi = count(array_unique(array_map(static fn($s) => $s->coveredname, $covsessions))) > 1;
                foreach ($covsessions as $s) {
                    $label = $s->coursename !== '' ? self::fmt($s->coursename)
                        : get_string('course_fallback', self::C, (int) $s->courseid);
                    if (!empty($s->groupname)) {
                        $label .= ' (' . self::fmt($s->groupname) . ')';
                    }
                    $time = $s->starttime . '-' . $s->endtime;
                    $detail = $multi ? $s->coveredname : '';
                    if (!empty($s->cmid)) {
                        $params = ['id' => (int) $s->cmid, 'date' => $today];
                        if (!empty($s->sessionnumber)) {
                            $params['session'] = (int) $s->sessionnumber;
                        }
                        // A course-wide register would otherwise list the covering teacher's own group.
                        if (empty($s->instgroupid) && !empty($s->groupid)) {
                            $params['groupid'] = (int) ($s->registergroupid ?? $s->groupid);
                        }
                        $items[] = self::item(
                            'link',
                            $label . ', ' . $time,
                            '',
                            $detail,
                            self::url('/mod/mhattendance/attendance.php', $params),
                            'attendance'
                        );
                    } else {
                        $items[] = self::item(
                            'row',
                            $label . ', ' . $time,
                            get_string('no_register_yet', self::C),
                            $detail,
                            '',
                            'attendance'
                        );
                    }
                }
            } else {
                $items[] = self::item('notice', get_string('nothing_to_cover', self::C), '', '', '', 'info');
            }
            $sections[] = self::section(get_string('sessions_to_cover', self::C), $items);
        }
        if ($coveredby) {
            $sections[] = self::section(get_string('coverage', self::C), [
                self::item('notice', get_string(
                    'being_covered',
                    self::C,
                    trim($coveredby->firstname . ' ' . $coveredby->lastname)
                ), '', '', '', 'info'),
            ]);
        }

        // Registers the teacher may take, held to the groups they are in.
        $attmap = [];
        if ($hasattendance) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($courses), SQL_PARAMS_NAMED);
            $params['now'] = time() - 30 * DAYSECS;
            $mygroups = array_map('intval', $DB->get_fieldset_sql(
                "SELECT DISTINCT groupid FROM {groups_members} WHERE userid = :uid",
                ['uid' => $uid]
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
            foreach (\mod_mhattendance\api::by_class($instances, $uid) as $inst) {
                if (!has_capability('mod/mhattendance:takeattendance', \context_module::instance($inst->cmid))) {
                    continue;
                }
                $instgroup = (int) ($inst->groupid ?? 0);
                if ($instgroup > 0 && (!in_array($instgroup, $mygroups, true) || !self::group_in_scope($hubscope, $instgroup))) {
                    continue;
                }
                // The register of a transcript course is this teacher's only for classes without one of their own.
                if (
                    $instgroup === 0 && transcript_course::cohorts_for_courses([(int) $inst->course])
                        && !transcript_course::groups_on_register((int) $inst->course, $uid)
                ) {
                    continue;
                }
                $attmap[$inst->course][] = $inst;
            }
        }

        if ($attmap) {
            $items = [];
            $beingcovered = !empty($coveredby);
            foreach ($attmap as $cinsts) {
                foreach ($cinsts as $inst) {
                    $sessions = \mod_mhattendance\api::sessions_due($inst, $today);
                    if (!$sessions) {
                        continue;
                    }
                    // The mock flag sits on the class, in the course it studies in.
                    $mockgroup = (int) (empty($inst->regclass) ? $inst->groupid : $inst->regclass->classgroupid);
                    $mockcourse = empty($inst->regclass) ? $inst->course
                        : (int) $DB->get_field('groups', 'courseid', ['id' => $mockgroup]);
                    $mock = class_exists('\local_meetinghouse_hub\hours')
                        && \local_meetinghouse_hub\hours::is_schedule_mock((object) [
                            'courseid' => $mockcourse, 'groupid' => $mockgroup]);
                    foreach ($sessions as $sess) {
                        $taken = \mod_mhattendance\api::has_marks($inst, $today, (int) $sess->sessionnumber);
                        $label = get_string('session_label', self::C, (object) [
                            'class' => self::fmt($inst->coursename)
                                . (!empty($inst->groupname) ? ' (' . self::fmt($inst->groupname) . ')' : ''),
                            'number' => $sess->sessionnumber,
                            'start' => $sess->starttime,
                            'end' => $sess->endtime,
                        ]);
                        $detail = $mock ? get_string('mock', self::C) : '';
                        if ($beingcovered) {
                            $items[] = self::item('row', $label, get_string('covered', self::C), $detail, '', 'attendance');
                        } else if ($taken) {
                            $items[] = self::item('row', $label, get_string('done', self::C), $detail, '', 'attendance', 'good');
                        } else {
                            $items[] = self::item('link', $label, '', $detail, self::url(
                                '/mod/mhattendance/attendance.php',
                                ['id' => $inst->cmid, 'date' => $today, 'session' => $sess->sessionnumber]
                                    + (empty($inst->regclass) ? [] : ['groupid' => $inst->groupid])
                            ), 'attendance');
                        }
                    }
                }
            }
            if (!$items) {
                $items[] = self::item('notice', get_string('no_sessions_today', $b), '', '', '', 'info');
            }
            $sections[] = self::section(get_string('todays_sessions', $b), $items);
        }

        $ratingclasses = [];
        foreach (class_ratings::my_classes($uid) as $class) {
            $ratingclasses[(int) $class->courseid][] = $class;
        }

        $items = [];
        foreach ($courses as $course) {
            $items[] = self::link(self::fmt($course->shortname), '/course/view.php', ['id' => $course->id], 'class');
            foreach ($attmap[$course->id] ?? [] as $inst) {
                $suffix = !empty($inst->groupname) ? ' (' . self::fmt($inst->groupname) . ')' : '';
                $linkparams = ['id' => $inst->cmid] + (empty($inst->regclass) ? [] : ['groupid' => $inst->groupid]);
                $items[] = self::link(
                    self::fmt($course->shortname) . ': ' . get_string('attendance', $b) . $suffix,
                    '/mod/mhattendance/view.php',
                    $linkparams,
                    'attendance'
                );
                $items[] = self::link(
                    self::fmt($course->shortname) . ': ' . get_string('log_behavior', $b) . $suffix,
                    '/mod/mhattendance/behavior.php',
                    $linkparams,
                    'attendance'
                );
            }
            foreach ($ratingclasses[$course->id] ?? [] as $class) {
                $items[] = self::link(
                    self::fmt($course->shortname) . ': ' . get_string('class_ratings', $b) . ' (' . self::fmt($class->name) . ')',
                    '/local/meetinghouse_transcript/class_ratings.php',
                    ['groupid' => (int) $class->id],
                    'report'
                );
            }
        }
        $sections[] = self::section(get_string('my_courses', $b), $items);

        if ($dbman->table_exists('local_meetinghouse_hub_schedule')) {
            [$upscope, $upparams] = self::schedule_scope($hubscope, 'tup');
            $upcoming = $DB->get_records_sql(
                "SELECT c.id, c.shortname, MIN(sc.effectivefrom) AS startson
                   FROM {local_meetinghouse_hub_schedule} sc
                   JOIN {course} c ON c.id = sc.courseid
                  WHERE sc.userid = :uid AND sc.effectivefrom > :today AND $upscope
               GROUP BY c.id, c.shortname
               ORDER BY MIN(sc.effectivefrom) ASC, c.shortname ASC",
                ['uid' => $uid, 'today' => $today] + $upparams
            );
            $items = [];
            foreach ($upcoming as $c) {
                $items[] = self::item(
                    'link',
                    self::fmt($c->shortname),
                    '',
                    get_string('starts_on', self::C, \local_meetinghouse_core\schedule_day::format((int) $c->startson, '%Y-%m-%d')),
                    self::url('/course/view.php', ['id' => $c->id]),
                    'calendar'
                );
            }
            $sections[] = self::section(get_string('upcoming_courses', $b), $items);
        }

        if ($dbman->table_exists('local_meetinghouse_transcript_schedules')) {
            // Cohorts belong to one school, unlike shared courses, so this list can be held
            // to the viewer's schools without hiding a shared-course class.
            [$pscope, $pparams] = self::and_scope(school_scope::cohort_in_sql('co.id', 'tps'));
            $cohorts = $DB->get_records_sql(
                "SELECT DISTINCT co.id, co.name
                   FROM {cohort} co
                   JOIN {cohort_members} cm ON cm.cohortid = co.id
                   JOIN {groups_members} gm ON gm.userid = cm.userid
                   JOIN {groups_members} me ON me.groupid = gm.groupid AND me.userid = :uid
                   JOIN {local_meetinghouse_transcript_schedules} s ON s.cohortid = co.id
                  WHERE co.name <> :staffcohort{$pscope}
               ORDER BY co.name ASC",
                ['uid' => $uid, 'staffcohort' => \local_meetinghouse_core\staff_cohort::name()] + $pparams
            );
            $items = [];
            foreach ($cohorts as $c) {
                $items[] = self::link(
                    self::fmt($c->name),
                    '/local/meetinghouse_transcript/program_schedule.php',
                    ['cohortid' => $c->id],
                    'calendar'
                );
            }
            $sections[] = self::section(get_string('program_schedules', $b), $items);
        }

        if ($dbman->table_exists('local_meetinghouse_hub_schedule')) {
            [$wkscope, $wkparams] = self::schedule_scope($hubscope, 'twk');
            // The dates of this teaching week: a row shows on a day only while
            // it is in force, as on My schedule.
            $weekstart = \local_meetinghouse_hub\work_week::week_start(\local_meetinghouse_core\schedule_day::today());
            $firstday = \local_meetinghouse_core\teaching_week::first_day();
            $entries = $DB->get_records_sql(
                "SELECT sc.id, sc.courseid, sc.groupid, sc.dayofweek, sc.classroom, sc.building, sc.iscore,
                        sc.effectivefrom, sc.effectiveto,
                        ts.starttime, ts.endtime, c.shortname AS courseshortname, g.name AS groupname
                   FROM {local_meetinghouse_hub_schedule} sc
              LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
              LEFT JOIN {course} c ON c.id = sc.courseid
              LEFT JOIN {groups} g ON g.id = sc.groupid
                  WHERE sc.userid = :uid
                    AND sc.effectivefrom <= :weekend
                    AND (sc.effectiveto IS NULL OR sc.effectiveto = 0 OR sc.effectiveto >= :weekstart)
                    AND $wkscope
               ORDER BY sc.dayofweek ASC, ts.starttime ASC",
                ['uid' => $uid, 'weekend' => \local_meetinghouse_core\schedule_day::plus_days($weekstart, 7) - 1,
                    'weekstart' => $weekstart] + $wkparams
            );
            $entries = array_filter($entries, function ($e) use ($weekstart, $firstday) {
                $day = \local_meetinghouse_core\schedule_day::plus_days($weekstart, ((int) $e->dayofweek - $firstday + 7) % 7);
                return (int) $e->effectivefrom <= $day
                    && \local_meetinghouse_core\schedule_day::in_force(empty($e->effectiveto) ? null : (int) $e->effectiveto, $day);
            });
            if ($entries) {
                $daykeys = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'];
                $hasmock = class_exists('\local_meetinghouse_hub\hours');
                $items = [];
                foreach ($entries as $e) {
                    $d = (int) $e->dayofweek;
                    $day = isset($daykeys[$d]) ? get_string($daykeys[$d], 'calendar') : '?';
                    $loc = trim(($e->classroom ?: '')
                        . ($e->building ? ' (' . get_string('building_short', self::C, $e->building) . ')' : ''));
                    $emock = $hasmock && \local_meetinghouse_hub\hours::is_schedule_mock($e);
                    $flags = [];
                    if ($emock) {
                        $flags[] = get_string('mock', self::C);
                    } else if (empty($e->iscore)) {
                        $flags[] = get_string('overtime', self::C);
                    }
                    if ($loc !== '') {
                        $flags[] = $loc;
                    }
                    $items[] = self::item(
                        'row',
                        $day . ' ' . ($e->starttime ?? '?') . ' - ' . ($e->endtime ?? '?'),
                        self::fmt($e->courseshortname ?? '') . ' / ' . self::fmt($e->groupname ?? ''),
                        implode('; ', $flags),
                        '',
                        'calendar',
                        $d === $dow ? 'good' : ''
                    );
                }
                $items[] = self::link(get_string('full_schedule', $b), '/local/meetinghouse_hub/myschedule.php', [], 'calendar');
                $sections[] = self::section(get_string('myweek', $b), $items);
            }
        }

        $links = [
            ['my_appraisal', '/blocks/meetinghouse_admin/appraisal.php', 'report'],
            ['my_availability', '/local/meetinghouse_hub/availability.php', 'calendar'],
            ['my_hours', '/local/meetinghouse_hub/myschedule.php', 'calendar'],
            ['my_observations', '/blocks/meetinghouse_admin/my_observations.php', 'report'],
            ['my_pd', '/local/meetinghouse_hub/pd.php', 'report'],
            ['request_attendance', '/local/meetinghouse_hub/request_attendance.php', 'attendance'],
            ['request_behavior', '/local/meetinghouse_hub/request_behavior.php', 'attendance'],
            ['request_coverage', '/local/meetinghouse_hub/request_coverage.php', 'people'],
            ['request_leave', '/local/meetinghouse_hub/leave.php', 'calendar'],
        ];
        // As in the block: a coordinator or client reaches this panel through a teacher-type
        // role without being hub staff, and is not offered a link the hub would refuse.
        $hubcaps = [
            '/local/meetinghouse_hub/availability.php' => 'local/meetinghouse_hub:editavailability',
            '/local/meetinghouse_hub/pd.php' => 'local/meetinghouse_hub:submitpd',
        ];
        $items = [];
        foreach ($links as $l) {
            if (
                strpos($l[1], '/local/meetinghouse_hub/') === 0 && !\local_meetinghouse_hub\staff_access::can(
                    $hubcaps[$l[1]] ?? 'local/meetinghouse_hub:viewown',
                    $uid
                )
            ) {
                continue;
            }
            $items[] = self::link(get_string($l[0], $b), $l[1], [], $l[2]);
        }
        usort($items, static fn($x, $y) => strcasecmp($x['label'], $y['label']));
        $sections[] = self::section(get_string('quick_links', $b), $items);

        // No capability check, as in the block: the course-level teacher role in the SQL is the ground truth.
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('local_meetinghouse_transcript_exam_scheme_groups')) {
            [$tinsql, $tinparams] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'tr');
            [$sscope, $sparams] = self::and_scope(school_scope::cohort_in_sql('s.cohortid', 'tss'));
            $schemes = $DB->get_records_sql(
                "SELECT DISTINCT s.id, s.state, s.cohortid, co.name AS cohortname
                   FROM {local_meetinghouse_transcript_exam_schemes} s
                   JOIN {cohort} co ON co.id = s.cohortid
                   JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.schemeid = s.id
                   JOIN {groups} g ON g.id = sg.groupid
                   JOIN {course} c ON c.id = g.courseid
                   JOIN {context} ctx ON ctx.instanceid = c.id AND ctx.contextlevel = :level
                   JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = :uid AND ra.roleid $tinsql
                  WHERE 1=1{$sscope}
               ORDER BY co.name ASC, s.id ASC",
                array_merge(['uid' => $uid, 'level' => CONTEXT_COURSE], $tinparams, $sparams)
            );
            $items = [];
            foreach ($schemes as $s) {
                $label = self::fmt($s->cohortname);
                $gids = \local_meetinghouse_transcript\exam_scheme_engine::get_scheme_groups((int) $s->id);
                if ($gids) {
                    [$ginsql, $ginparams] = $DB->get_in_or_equal($gids, SQL_PARAMS_NAMED, 'g');
                    $rows = $DB->get_records_sql(
                        "SELECT g.id, g.name, c.shortname
                           FROM {groups} g JOIN {course} c ON c.id = g.courseid
                          WHERE g.id $ginsql ORDER BY g.name ASC",
                        $ginparams
                    );
                    $names = [];
                    $cnames = [];
                    foreach ($rows as $r) {
                        $names[] = self::fmt($r->name);
                        $cnames[self::fmt($r->shortname)] = true;
                    }
                    if ($names) {
                        $label = implode(', ', $names) . ($cnames ? ' (' . implode(', ', array_keys($cnames)) . ')' : '');
                    }
                }
                $state = $s->state === 'released' ? get_string('released', $b) : get_string('draft', $b);
                $items[] = self::item(
                    'link',
                    $label,
                    $state,
                    '',
                    self::url('/local/meetinghouse_transcript/enter_grades.php', ['schemeid' => $s->id]),
                    'grade',
                    $s->state === 'released' ? 'good' : ''
                );
            }
            $sections[] = self::section(get_string('exam_grade_entry', $b), $items);
        }

        if (
            $dbman->table_exists('local_meetinghouse_transcript_exam_sittings')
                && \local_meetinghouse_transcript\exam_schedule_engine::can_view($uid)
        ) {
            $sections[] = self::section(get_string('exam_schedule', $b), [
                self::link(get_string('exam_schedule', $b), '/local/meetinghouse_transcript/exam_schedule.php', [], 'exam'),
            ]);
        }

        if (self::makeups_ready() && \local_meetinghouse_transcript\exam_makeup_manager::can_open($uid)) {
            $sections[] = self::section(get_string('makeups', 'local_meetinghouse_transcript'), [
                self::link(
                    get_string('makeups', 'local_meetinghouse_transcript'),
                    '/local/meetinghouse_transcript/exam_makeups.php',
                    [],
                    'exam'
                ),
            ]);
        }

        if ($dbman->table_exists('local_meetinghouse_transcript_examrev_attempt')) {
            $any = $DB->record_exists_sql(
                "SELECT 1
                   FROM {local_meetinghouse_transcript_examrev_attempt} a
                   JOIN {groups_members} gm ON gm.userid = a.userid
                   JOIN {groups_members} mygm ON mygm.groupid = gm.groupid AND mygm.userid = :uid",
                ['uid' => $uid]
            );
            if ($any || is_siteadmin($uid)) {
                $sections[] = self::section(get_string('exam_reviews', $b), [
                    self::link(
                        get_string('view_class_exam_reports', $b),
                        '/local/meetinghouse_transcript/teacher_exam_class_report.php',
                        [],
                        'exam'
                    ),
                ]);
            }
        }

        return $sections;
    }

    /**
     * A link for each class the office has asked this teacher to rate, as the block's notices.
     *
     * @param int $userid
     * @return array[] One section, none when nothing is asked
     */
    private static function rating_requests(int $userid): array {
        $b = 'block_meetinghouse_teacher';
        $items = [];
        foreach (class_rating_request::open_for_teacher($userid) as $request) {
            $due = class_rating_request::overdue($request) ? 'class_ratings_overdue' : 'class_ratings_due';
            $items[] = self::item(
                'link',
                get_string('class_ratings_requested', $b, class_rating_request::name($request)),
                '',
                $request->timedue ? get_string($due, $b, class_rating_request::day($request)) : '',
                self::url('/local/meetinghouse_transcript/class_ratings.php', ['groupid' => (int) $request->groupid]),
                'report',
                'warn'
            );
        }
        return $items ? [self::section(get_string('class_ratings', $b), $items)] : [];
    }

    /**
     * The covered teachers' scheduled slots for today, each tied to its
     * register and session when one exists. Same lookup as the block.
     *
     * @param int[] $coveredids
     * @param int $today
     * @param int $dow
     * @param \local_meetinghouse_hub\school_scope $hubscope The covering teacher's school
     * @return \stdClass[]
     */
    private static function coverage_sessions_today(
        array $coveredids,
        int $today,
        int $dow,
        \local_meetinghouse_hub\school_scope $hubscope
    ): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($coveredids, SQL_PARAMS_NAMED, 'cu');
        [$scopesql, $scopeparams] = self::schedule_scope($hubscope, 'tcv');
        $params += ['now' => $today, 'now2' => \local_meetinghouse_core\schedule_day::today(), 'dow' => $dow]
            + $scopeparams;
        $rows = $DB->get_records_sql(
            "SELECT sc.id, sc.userid, sc.courseid, sc.groupid, ts.starttime, ts.endtime, ts.sortorder,
                    co.shortname AS coursename, g.name AS groupname, u.firstname, u.lastname
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
               JOIN {user} u ON u.id = sc.userid
          LEFT JOIN {course} co ON co.id = sc.courseid
          LEFT JOIN {groups} g ON g.id = sc.groupid
              WHERE sc.userid {$insql}
                AND sc.dayofweek = :dow
                AND sc.effectivefrom <= :now
                AND (sc.effectiveto IS NULL OR sc.effectiveto = 0 OR sc.effectiveto >= :now2)
                AND $scopesql
           ORDER BY u.lastname, u.firstname, ts.sortorder",
            $params
        );
        $instcache = [];
        $sesscache = [];
        $out = [];
        foreach ($rows as $r) {
            $r->coveredname = trim($r->firstname . ' ' . $r->lastname);
            $r->coursename = (string) ($r->coursename ?? '');
            $r->cmid = null;
            $r->sessionnumber = null;
            $r->instgroupid = 0;
            $key = ((int) $r->courseid) . ':' . ((int) $r->groupid);
            if (!array_key_exists($key, $instcache)) {
                // A group's own register wins over a course-wide one.
                $instcache[$key] = $DB->get_record_sql(
                    "SELECT ca.id AS instanceid, cm.id AS cmid, ca.groupid AS instgroupid
                       FROM {mhattendance} ca
                       JOIN {course_modules} cm ON cm.instance = ca.id
                       JOIN {modules} m ON m.id = cm.module AND m.name = 'mhattendance'
                      WHERE ca.course = :cid
                        AND (ca.groupid = :gid OR ca.groupid IS NULL OR ca.groupid = 0)
                   ORDER BY CASE WHEN ca.groupid = :gid2 THEN 0 ELSE 1 END",
                    ['cid' => (int) $r->courseid, 'gid' => (int) $r->groupid, 'gid2' => (int) $r->groupid],
                    IGNORE_MULTIPLE
                ) ?: null;
            }
            $inst = $instcache[$key];
            // A class on its program's shared register is taken there, under the group that stands for it.
            $place = \mod_mhattendance\shared_register::place((int) $r->groupid);
            if ($place) {
                $r->cmid = $place->cmid;
                $r->registergroupid = $place->groupid;
                foreach (\mod_mhattendance\shared_register::sessions($place->row) as $session) {
                    if ($session->starttime === $r->starttime) {
                        $r->sessionnumber = (int) $session->sessionnumber;
                    }
                }
            } else if ($inst) {
                $r->cmid = (int) $inst->cmid;
                $r->instgroupid = (int) ($inst->instgroupid ?? 0);
                $skey = $inst->instanceid . ':' . $r->starttime;
                if (!array_key_exists($skey, $sesscache)) {
                    $sesscache[$skey] = $DB->get_field(
                        'mhattendance_sessions',
                        'sessionnumber',
                        ['instanceid' => $inst->instanceid, 'regclassid' => 0, 'starttime' => $r->starttime],
                        IGNORE_MULTIPLE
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

    // Lead teacher: block_meetinghouse_leadteacher.

    /**
     * Lead Teacher Panel. Every link capability-gated, as in the block; the
     * pending counts held to the viewer's school.
     *
     * @return array[]|null
     */
    private static function leadteacher(): ?array {
        global $DB;

        $b = 'block_meetinghouse_leadteacher';
        $sys = \context_system::instance();
        if (
            !has_capability('local/meetinghouse_transcript:resetstudentpassword', $sys, null, false)
                && !has_capability('local/meetinghouse_hub:reviewattendancerequests', $sys, null, false)
        ) {
            return null;
        }
        // Partition rule: a scoped viewer with no school sees the notice and nothing else.
        if (school_scope::is_empty()) {
            return [self::section(get_string('pluginname', $b), [
                self::item('notice', self::text(school_scope::empty_notice()), '', '', '', 'info', 'warn'),
            ])];
        }

        $dbman = $DB->get_manager();
        $sections = [];

        $items = [];
        if (
            has_capability('local/meetinghouse_transcript:manageabsences', $sys, null, false)
                && $dbman->table_exists('local_meetinghouse_transcript_absences')
        ) {
            $items[] = self::badge(
                get_string('absence_review', $b),
                self::pending_absences(),
                '/local/meetinghouse_transcript/absence_review.php',
                'attendance'
            );
        }
        if (
            (has_capability('local/meetinghouse_hub:reviewattendancerequests', $sys, null, false)
                || has_capability('local/meetinghouse_hub:manage', $sys, null, false))
                && $dbman->table_exists('local_meetinghouse_hub_requests')
        ) {
            $items[] = self::badge(
                get_string('attendance_change_requests', $b),
                self::pending_attendance_requests(),
                '/local/meetinghouse_hub/request_review.php',
                'attendance'
            );
        }
        if (
            has_capability('local/meetinghouse_transcript:reviewinfochange', $sys, null, false)
                && $dbman->table_exists('local_meetinghouse_transcript_info_changes')
        ) {
            $items[] = self::badge(
                get_string('profile_change_requests', $b),
                self::pending_info_changes(),
                '/local/meetinghouse_transcript/info_change_review.php',
                'people'
            );
        }
        $sections[] = self::section(get_string('sec_approvals', $b), $items);

        $items = [];
        $canviewall = has_capability('local/meetinghouse_transcript:viewall', $sys, null, false);
        if (
            has_capability('mod/mhattendance:viewall', $sys, null, false)
                || has_capability('mod/mhattendance:audit', $sys, null, false)
        ) {
            $items[] = self::link(get_string('class_attendance', $b), '/mod/mhattendance/classes.php', [], 'attendance');
        }
        if ($canviewall) {
            $items[] = self::link(
                get_string('attendance_summary', $b),
                '/local/meetinghouse_transcript/attendance_summary.php',
                [],
                'attendance'
            );
        }
        if ($canviewall || has_capability('local/meetinghouse_transcript:manageabsences', $sys, null, false)) {
            $items[] = self::link(get_string('overdue_attendance', $b), '/mod/mhattendance/audit_all.php', [], 'attendance');
        }
        $sections[] = self::section(get_string('sec_attendance', $b), $items);

        $items = [];
        if (
            has_capability('local/meetinghouse_transcript:releaseexamgrades', $sys, null, false)
                && $dbman->table_exists('local_meetinghouse_transcript_exam_schemes')
        ) {
            $items[] = self::badge(
                get_string('exam_grade_release', $b),
                self::draft_schemes(),
                '/local/meetinghouse_transcript/release_grades.php',
                'grade'
            );
        }
        if ($canviewall) {
            $items[] = self::link(
                get_string('exam_reviews', $b),
                '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php',
                [],
                'exam'
            );
            $items[] = self::link(
                get_string('grade_distribution', $b),
                '/local/meetinghouse_transcript/grade_distribution.php',
                [],
                'grade'
            );
        }
        if (has_capability('local/meetinghouse_transcript:enterexamgrades', $sys, null, false)) {
            $items[] = self::link(
                get_string('grade_entry', $b),
                '/local/meetinghouse_transcript/enter_grades_pick.php',
                [],
                'grade'
            );
        }
        if ($dbman->table_exists('local_meetinghouse_transcript_exam_sittings')) {
            if (\local_meetinghouse_transcript\exam_schedule_engine::can_view()) {
                $items[] = self::link(
                    get_string('exam_schedule', $b),
                    '/local/meetinghouse_transcript/exam_schedule.php',
                    [],
                    'exam'
                );
            }
            if (
                get_capability_info('local/meetinghouse_transcript:manageexamsettings')
                    && has_capability('local/meetinghouse_transcript:manageexamsettings', $sys, null, false)
            ) {
                $items[] = self::link(
                    get_string('exam_quizmap', $b),
                    '/local/meetinghouse_transcript/exam_quizmap.php',
                    [],
                    'exam'
                );
                $items[] = self::link(
                    get_string('exam_settings', $b),
                    '/local/meetinghouse_transcript/exam_settings.php',
                    [],
                    'settings'
                );
            }
        }
        if (self::makeups_ready() && \local_meetinghouse_transcript\exam_makeup_manager::can_open()) {
            $items[] = self::link(
                get_string('makeups', 'local_meetinghouse_transcript'),
                '/local/meetinghouse_transcript/exam_makeups.php',
                [],
                'exam'
            );
        }
        $sections[] = self::section(get_string('sec_grades', $b), $items);

        $items = [];
        if ($canviewall) {
            $items[] = self::link(
                get_string('at_risk_students', $b),
                '/local/meetinghouse_transcript/at_risk.php',
                [],
                'people'
            );
        }
        if (has_capability('local/meetinghouse_transcript:resetstudentpassword', $sys, null, false)) {
            $items[] = self::link(
                get_string('reset_student_password', $b),
                '/local/meetinghouse_transcript/reset_student_password.php',
                [],
                'settings'
            );
        }
        $sections[] = self::section(get_string('sec_students', $b), $items);

        if (!array_filter($sections, static fn($s) => !empty($s['items']))) {
            return [self::section(get_string('pluginname', $b), [
                self::item('notice', get_string('nothing_to_show', $b), '', '', '', 'info'),
            ])];
        }
        return $sections;
    }

    // Coordinator: block_meetinghouse_coordinator.

    /**
     * Coordinator Portal for the caller as the real viewer.
     *
     * @return array[]|null
     */
    private static function coordinator(): ?array {
        global $USER, $DB;

        $b = 'block_meetinghouse_coordinator';
        $sys = \context_system::instance();
        $uid = (int) $USER->id;
        if (!has_capability('local/meetinghouse_transcript:viewall', $sys, null, false)) {
            return null;
        }

        $cohorts = self::coordinator_cohorts($uid);
        if (!$cohorts) {
            $empty = school_scope::is_empty() ? school_scope::empty_notice() : get_string('no_cohorts', $b);
            return [self::section(get_string('pluginname', $b), [
                self::item('notice', self::text($empty), '', '', '', 'info', 'warn'),
            ])];
        }

        $dbman = $DB->get_manager();
        $sections = [];

        $items = [];
        foreach ($cohorts as $c) {
            $items[] = self::link(
                self::fmt($c->name),
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $c->id],
                'report'
            );
        }
        $sections[] = self::section(get_string('quick_dashboards', $b), $items);

        $items = [];
        $cangenerate = has_capability('local/meetinghouse_transcript:generate', $sys, null, false);
        $canviewall = has_capability('local/meetinghouse_transcript:viewall', $sys, null, false);
        $canabsences = has_capability('local/meetinghouse_transcript:manageabsences', $sys, null, false);
        if ($canabsences && $dbman->table_exists('local_meetinghouse_transcript_absences')) {
            $items[] = self::link(
                get_string('absence_report', $b),
                '/local/meetinghouse_transcript/absence_report.php',
                [],
                'report'
            );
            $items[] = self::badge(
                get_string('absence_review', $b),
                self::pending_absences(),
                '/local/meetinghouse_transcript/absence_review.php',
                'attendance'
            );
        }
        if (
            has_capability('local/meetinghouse_transcript:reviewinfochange', $sys, null, false)
                && $dbman->table_exists('local_meetinghouse_transcript_info_changes')
        ) {
            $items[] = self::badge(
                get_string('info_change_review', $b),
                self::pending_info_changes(),
                '/local/meetinghouse_transcript/info_change_review.php',
                'people'
            );
        }
        if ($canviewall) {
            $items[] = self::link(get_string('analytics', $b), '/local/meetinghouse_transcript/analytics.php', [], 'report');
        }
        $iscoord = $DB->record_exists('local_meetinghouse_transcript_cohort_coords', ['userid' => $uid]);
        $showatrisk = $canviewall || $canabsences || $iscoord;
        if ($showatrisk) {
            $items[] = self::link(
                get_string('at_risk_students', $b),
                '/local/meetinghouse_transcript/at_risk.php',
                [],
                'people'
            );
            $items[] = self::link(
                get_string('attendance_summary', $b),
                '/local/meetinghouse_transcript/attendance_summary.php',
                [],
                'attendance'
            );
        }
        if (
            has_capability('local/meetinghouse_transcript:releaseexamgrades', $sys, null, false)
                && $dbman->table_exists('local_meetinghouse_transcript_exam_schemes')
        ) {
            $items[] = self::badge(
                get_string('exam_grade_release', $b),
                self::draft_schemes(),
                '/local/meetinghouse_transcript/release_grades.php',
                'grade'
            );
        }
        if ($canviewall || $iscoord) {
            $items[] = self::link(
                get_string('exam_reviews', $b),
                '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php',
                [],
                'exam'
            );
        }
        if (has_capability('local/meetinghouse_transcript:viewexamreview_admin', $sys, null, false)) {
            $items[] = self::link(
                get_string('exam_psychometrics', $b),
                '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
                [],
                'exam'
            );
            $items[] = self::link(
                get_string('flag_exams', $b),
                '/local/meetinghouse_transcript/examrev_flag_quizzes.php',
                [],
                'exam'
            );
        }
        if ($cangenerate) {
            $items[] = self::link(
                get_string('export_csv', $b),
                '/local/meetinghouse_transcript/generate.php',
                ['format' => 'csv'],
                'report'
            );
            $items[] = self::link(
                get_string('generate_certificate', $b),
                '/local/meetinghouse_transcript/generate.php',
                ['format' => 'certificate'],
                'transcript'
            );
            $items[] = self::link(
                get_string('generate_transcript', $b),
                '/local/meetinghouse_transcript/generate.php',
                [],
                'transcript'
            );
        }
        if ($showatrisk) {
            $items[] = self::link(
                get_string('grade_distribution', $b),
                '/local/meetinghouse_transcript/grade_distribution.php',
                [],
                'grade'
            );
        }
        if ($canabsences || $canviewall) {
            $items[] = self::link(get_string('overdue_attendance', $b), '/mod/mhattendance/audit_all.php', [], 'attendance');
        }
        if ($showatrisk) {
            $items[] = self::link(
                get_string('placement_results', $b),
                '/local/meetinghouse_transcript/placement_results.php',
                [],
                'placement'
            );
        }
        $items[] = self::link(
            get_string('recent_transcripts', $b),
            '/local/meetinghouse_transcript/index.php',
            [],
            'transcript'
        );
        $items[] = self::link(get_string('verify', $b), '/local/meetinghouse_transcript/verify.php', [], 'transcript');
        if ($showatrisk) {
            $items[] = self::link(
                get_string('weekly_digest', $b),
                '/local/meetinghouse_transcript/weekly_digest.php',
                [],
                'report'
            );
        }
        $sections[] = self::section(get_string('reports', $b), $items);

        // One section per cohort: the block's card, its figures as a stat and its links under it.
        $canopenclasses = has_capability('local/meetinghouse_hub:viewclasses', $sys)
            || has_capability('local/meetinghouse_hub:manageschedule', $sys);
        foreach ($cohorts as $c) {
            $name = self::fmt($c->name);
            $members = $DB->count_records('cohort_members', ['cohortid' => $c->id]);
            $warnings = self::cohort_warnings((int) $c->id);
            $stats = self::cohort_stats((int) $c->id);
            $bits = [];
            if ($stats && $stats->avg_attendance !== null) {
                $bits[] = get_string('stat_attendance', self::C, $stats->avg_attendance);
            }
            if ($stats && $stats->avg_grade !== null) {
                $bits[] = get_string('stat_grade', self::C, $stats->avg_grade);
            }
            if ($warnings > 0) {
                $bits[] = get_string('stat_atrisk', self::C, $warnings);
            }
            $items = [self::item(
                'stat',
                get_string('members', self::C),
                (string) $members,
                implode(', ', $bits),
                '',
                'people',
                $warnings > 0 ? 'warn' : ''
            )];
            if ($canopenclasses) {
                $items[] = self::link(
                    get_string('class_assignments', self::C),
                    '/local/meetinghouse_hub/class_assignments.php',
                    ['cohortid' => $c->id],
                    'class'
                );
            }
            $items[] = self::link(
                get_string('cohort_report', $b),
                '/local/meetinghouse_transcript/cohort_report.php',
                ['cohortid' => $c->id],
                'report'
            );
            $items[] = self::link(
                get_string('dashboard', $b),
                '/local/meetinghouse_transcript/dashboard.php',
                ['cohortid' => $c->id],
                'report'
            );
            $items[] = self::link(
                get_string('schedule', self::C),
                '/local/meetinghouse_transcript/program_schedule.php',
                ['cohortid' => $c->id],
                'calendar'
            );
            $items[] = self::item(
                'link',
                get_string('warnings', $b),
                $warnings > 0 ? (string) $warnings : '',
                '',
                self::url('/local/meetinghouse_transcript/warnings.php', ['cohortid' => $c->id]),
                'integrity',
                $warnings > 0 ? 'warn' : ''
            );
            $sections[] = self::section(get_string('your_cohorts', $b) . ': ' . $name, $items);
        }

        return $sections;
    }

    /**
     * Direct coordinator assignments held to the viewer's school, plus the
     * school's cohorts, by name. Same merge as the block for the real viewer.
     *
     * @param int $uid
     * @return array
     */
    private static function coordinator_cohorts(int $uid): array {
        global $DB;
        $direct = [];
        if ($DB->get_manager()->table_exists('local_meetinghouse_transcript_cohort_coords')) {
            $direct = $DB->get_records_sql(
                "SELECT c.* FROM {cohort} c
                   JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.cohortid = c.id
                  WHERE cc.userid = :userid
               ORDER BY c.name",
                ['userid' => $uid]
            );
        }
        $merged = school_scope::filter_cohorts($direct) + school_scope::cohorts();
        uasort($merged, static fn($a, $b) => strcmp($a->name, $b->name));
        return $merged;
    }

    /**
     * At-risk count for a cohort, 0 when the transcript cannot say.
     *
     * @param int $cohortid
     * @return int
     */
    private static function cohort_warnings(int $cohortid): int {
        try {
            return \local_meetinghouse_transcript\early_warning::get_cohort_at_risk_count($cohortid);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Quick stats for a cohort, null when the transcript cannot say.
     *
     * @param int $cohortid
     * @return \stdClass|null
     */
    private static function cohort_stats(int $cohortid): ?\stdClass {
        try {
            return \local_meetinghouse_transcript\cohort_analytics::get_quick_stats($cohortid);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // Admin: block_meetinghouse_admin.

    /**
     * Program Manager. Site admins only, as in the block.
     *
     * @return array[]|null
     */
    private static function admin(): ?array {
        global $DB, $USER;

        if (!is_siteadmin()) {
            return null;
        }
        $b = 'block_meetinghouse_admin';
        $sys = \context_system::instance();
        $dbman = $DB->get_manager();
        $sections = [];

        // The block's roll-up alert across every request workflow, as one badge.
        $pending = 0;
        foreach (
            ['local_meetinghouse_hub_requests', 'local_meetinghouse_hub_leave', 'local_meetinghouse_hub_pd',
                'local_meetinghouse_transcript_absences'] as $table
        ) {
            if ($dbman->table_exists($table)) {
                $pending += (int) $DB->count_records($table, ['status' => 'pending']);
            }
        }
        if ($pending > 0) {
            $sections[] = self::section(get_string('pending', self::C), [
                self::badge(
                    get_string('pending_requests', self::C),
                    $pending,
                    '/local/meetinghouse_hub/request_review.php',
                    'people'
                ),
            ]);
        }

        $cohorts = $DB->get_records('cohort', null, 'name ASC');

        $items = [];
        if (has_capability('local/meetinghouse_transcript:viewexamreview_admin', $sys)) {
            $items[] = self::link(
                get_string('link_exam_psychometrics', $b),
                '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
                [],
                'exam'
            );
        }
        if (
            has_capability('local/meetinghouse_transcript:viewall', $sys)
                || $DB->record_exists('local_meetinghouse_transcript_cohort_coords', ['userid' => $USER->id])
        ) {
            $items[] = self::link(
                get_string('link_exam_reviews_cohort', $b),
                '/local/meetinghouse_transcript/coordinator_exam_cohort_report.php',
                [],
                'exam'
            );
        }
        if (has_capability('local/meetinghouse_transcript:viewexamreview_admin', $sys)) {
            $items[] = self::link(
                get_string('link_flag_exams', $b),
                '/local/meetinghouse_transcript/examrev_flag_quizzes.php',
                [],
                'exam'
            );
        }
        $items[] = self::link(
            get_string('extexams', 'local_meetinghouse_transcript'),
            '/local/meetinghouse_transcript/extexams.php',
            [],
            'grade'
        );
        $items[] = self::link(
            get_string('link_placement_review', $b),
            '/blocks/meetinghouse_admin/placement.php',
            [],
            'placement'
        );
        if (has_capability('local/meetinghouse_transcript:viewexamreview_admin', $sys)) {
            $items[] = self::link(
                get_string('link_examrev_refresh', $b),
                '/local/meetinghouse_transcript/examrev_refresh.php',
                [],
                'exam'
            );
        }
        // The block's closeout drop-down, one link per cohort.
        foreach ($cohorts as $c) {
            $items[] = self::link(
                get_string('link_closeout', $b) . ': ' . self::fmt($c->name),
                '/local/meetinghouse_transcript/wizard_closeout.php',
                ['cohortid' => $c->id],
                'transcript'
            );
        }
        $sections[] = self::section(get_string('section_assessment', $b), $items);

        $items = [];
        if ($dbman->table_exists('mhattendance')) {
            $active = school_scope::filter_cohorts(\mod_mhattendance\api::get_active_cohorts());
            foreach ($active as $c) {
                $items[] = self::link(
                    self::fmt($c->name),
                    '/mod/mhattendance/cohort_overview.php',
                    ['cohortid' => $c->id],
                    'attendance'
                );
            }
            $items[] = self::link(
                get_string('link_behavior_types', $b),
                '/mod/mhattendance/behaviortypes.php',
                [],
                'settings'
            );
            $items[] = self::link(
                get_string('link_manage_calendar_events', $b),
                '/blocks/meetinghouse_admin/manage_calendar_events.php',
                [],
                'calendar'
            );
        }
        $sections[] = self::section(get_string('section_attendance', $b), $items);

        $visible = array_filter($cohorts, static fn($c) => !empty($c->visible));
        if ($visible) {
            $items = [
                self::link(
                    get_string('link_all_dashboards', $b),
                    '/local/meetinghouse_transcript/all_dashboards.php',
                    [],
                    'report'
                ),
                self::link(
                    get_string('link_block_previews', $b),
                    '/local/meetinghouse_transcript/block_previews.php',
                    [],
                    'people'
                ),
            ];
            foreach ($visible as $c) {
                $items[] = self::link(
                    self::fmt($c->name),
                    '/local/meetinghouse_transcript/dashboard.php',
                    ['cohortid' => $c->id],
                    'report'
                );
            }
            if (has_capability('moodle/site:config', $sys)) {
                $items[] = self::link(
                    get_string('link_former_cohorts', $b),
                    '/blocks/meetinghouse_admin/former_cohorts.php',
                    [],
                    'report'
                );
            }
            $sections[] = self::section(get_string('section_dashboards', $b), $items);
        }

        $sections[] = self::section(get_string('section_programs', $b), [
            self::link(get_string('link_clients_programs', $b), '/local/meetinghouse_hub/programs.php', [], 'people'),
            self::link(
                get_string('link_manage_coordinators', $b),
                '/local/meetinghouse_transcript/cohort_coordinators.php',
                [],
                'people'
            ),
        ]);

        $sections[] = self::section(get_string('section_intake', $b), [
            self::link(get_string('link_step1_intake', $b), '/blocks/meetinghouse_admin/intake_upload.php', [], 'people'),
            self::link(get_string('link_step2_placement', $b), '/blocks/meetinghouse_admin/placement.php', [], 'placement'),
            self::link(
                get_string('link_step3_schedule', $b),
                '/local/meetinghouse_transcript/program_schedule_upload.php',
                [],
                'calendar'
            ),
            self::link(get_string('link_step4_classes', $b), '/local/meetinghouse_hub/classes.php', [], 'class'),
            self::link(get_string('link_step5_teachers', $b), '/local/meetinghouse_hub/schedule.php', [], 'people'),
            self::link(
                get_string('link_bulk_enrol_cohort', $b),
                '/blocks/meetinghouse_admin/bulk_enrol_cohort.php',
                [],
                'people'
            ),
            self::link(get_string('link_group_management', $b), '/local/meetinghouse_transcript/groups.php', [], 'people'),
            self::link(
                get_string('link_info_change_review', $b),
                '/local/meetinghouse_transcript/info_change_review.php',
                [],
                'people'
            ),
            self::link(
                get_string('link_manage_enrollments', $b),
                '/blocks/meetinghouse_admin/manage_enrollments.php',
                [],
                'people'
            ),
            self::link(get_string('link_cohort_suspend', $b), '/blocks/meetinghouse_admin/cohort_suspend.php', [], 'people'),
            self::link(get_string('link_cohort_setup', $b), '/local/meetinghouse_transcript/transcript_course.php', [], 'settings'),
        ]);

        $sections[] = self::section(get_string('section_moodle_admin', $b), [
            self::link(get_string('link_browse_users', $b), '/admin/user.php', [], 'people'),
            self::link(get_string('link_upload_users', $b), '/admin/tool/uploaduser/index.php', [], 'people'),
            self::link(get_string('link_manage_cohorts', $b), '/cohort/index.php', [], 'people'),
            self::link(get_string('link_manage_courses', $b), '/course/management.php', [], 'class'),
            self::link(
                get_string('link_transcript_settings', $b),
                '/admin/settings.php',
                ['section' => 'local_meetinghouse_transcript'],
                'settings'
            ),
            self::link(get_string('link_task_logs', $b), '/admin/tasklogs.php', [], 'settings'),
        ]);

        if ($dbman->table_exists('local_meetinghouse_transcript_schedules')) {
            $scheduled = $DB->get_records_sql(
                "SELECT DISTINCT co.id, co.name
                   FROM {cohort} co
                   JOIN {local_meetinghouse_transcript_schedules} s ON s.cohortid = co.id
                  WHERE co.name <> :staffcohort
               ORDER BY co.name ASC",
                ['staffcohort' => \local_meetinghouse_core\staff_cohort::name()]
            );
            $items = [];
            foreach ($scheduled as $c) {
                $items[] = self::link(
                    self::fmt($c->name),
                    '/local/meetinghouse_transcript/program_schedule.php',
                    ['cohortid' => $c->id],
                    'calendar'
                );
            }
            $sections[] = self::section(get_string('section_program_schedules', $b), $items);
        }

        if (\core_component::get_component_directory('local_meetinghouse_register')) {
            $items = [self::link(get_string('link_public_signup', $b), '/local/meetinghouse_register/index.php', [], 'people')];
            if (has_capability('local/meetinghouse_register:managelinks', $sys)) {
                $items[] = self::link(
                    get_string('link_partner_links', $b),
                    '/local/meetinghouse_register/manage_links.php',
                    [],
                    'link'
                );
            }
            $sections[] = self::section(get_string('section_registration', $b), $items);
        }

        $items = [];
        if (has_capability('local/meetinghouse_transcript:viewall', $sys)) {
            $items[] = self::link(get_string('link_activity_reports', $b), '/blocks/meetinghouse_admin/report.php', [], 'report');
        }
        $items[] = self::link(get_string('link_at_risk', $b), '/local/meetinghouse_transcript/at_risk.php', [], 'people');
        $items[] = self::link(
            get_string('link_attendance_summary', $b),
            '/local/meetinghouse_transcript/attendance_summary.php',
            [],
            'attendance'
        );
        $items[] = self::link(
            get_string('link_class_assignments', $b),
            '/local/meetinghouse_hub/class_assignments.php',
            [],
            'class'
        );
        $items[] = self::link(get_string('link_class_lists', $b), '/local/meetinghouse_hub/class_list.php', [], 'class');
        $items[] = self::link(
            get_string('link_client_portfolio', $b),
            '/local/meetinghouse_transcript/client_portfolio.php',
            [],
            'report'
        );
        if (has_capability('local/meetinghouse_transcript:viewclientreport', $sys)) {
            $items[] = self::link(
                get_string('link_client_report', $b),
                '/local/meetinghouse_transcript/client_report.php',
                [],
                'report'
            );
        }
        $items[] = self::link(
            get_string('link_cohort_comparison', $b),
            '/local/meetinghouse_transcript/cohort_comparison.php',
            [],
            'report'
        );
        $items[] = self::link(get_string('link_faculty_roster', $b), '/local/meetinghouse_hub/roster.php', [], 'people');
        $items[] = self::link(
            get_string('link_grade_distribution', $b),
            '/local/meetinghouse_transcript/grade_distribution.php',
            [],
            'grade'
        );
        $items[] = self::link(get_string('link_hours_report', $b), '/local/meetinghouse_hub/hours_report.php', [], 'report');
        $items[] = self::link(get_string('link_audit_all', $b), '/mod/mhattendance/audit_all.php', [], 'attendance');
        $items[] = self::link(
            get_string('link_placement_results', $b),
            '/local/meetinghouse_transcript/placement_results.php',
            [],
            'placement'
        );
        if (has_capability('local/meetinghouse_transcript:viewall', $sys)) {
            $items[] = self::link(
                get_string('link_program_outcomes', $b),
                '/local/meetinghouse_transcript/program_outcomes.php',
                [],
                'report'
            );
        }
        $items[] = self::link(get_string('link_recent', $b), '/local/meetinghouse_transcript/index.php', [], 'transcript');
        $items[] = self::link(
            get_string('link_teacher_effectiveness', $b),
            '/local/meetinghouse_transcript/teacher_effectiveness.php',
            [],
            'report'
        );
        $items[] = self::link(get_string('link_teacher_schedule', $b), '/local/meetinghouse_hub/schedule.php', [], 'calendar');
        $items[] = self::link(
            get_string('link_weekly_digest', $b),
            '/local/meetinghouse_transcript/weekly_digest.php',
            [],
            'report'
        );
        $sections[] = self::section(get_string('section_reports', $b), $items);

        if (has_capability('moodle/site:config', $sys)) {
            $items = [];
            foreach (
                [
                ['exam_forensics.php', 'link_exam_forensics'],
                ['incident_report.php', 'link_incident_report'],
                ['integrity_report.php', 'link_integrity_report'],
                ['labenv.php', 'link_lab_diagnostic'],
                ['login_audit.php', 'link_login_audit'],
                ] as [$file, $key]
            ) {
                $items[] = self::link(get_string($key, $b), '/blocks/meetinghouse_admin/' . $file, [], 'integrity');
            }
            $sections[] = self::section(get_string('section_integrity', $b), $items);
        }

        $items = [
            self::link(get_string('link_analytics', $b), '/local/meetinghouse_transcript/analytics.php', [], 'report'),
            self::link(get_string('link_manage_tenants', $b), '/local/meetinghouse_transcript/tenants.php', [], 'people'),
            self::link(get_string('link_role_setup', $b), '/local/meetinghouse_transcript/roles_setup.php', [], 'settings'),
        ];
        if (!get_config('local_meetinghouse_transcript', 'setup_complete')) {
            $items[] = self::item(
                'link',
                get_string('link_first_setup', $b),
                '',
                '',
                self::url('/local/meetinghouse_transcript/wizard_setup.php'),
                'settings',
                'warn'
            );
        }
        $sections[] = self::section(get_string('section_system', $b), $items);

        $sections[] = self::section(get_string('section_teachers', $b), [
            self::link(get_string('link_assign_coverage', $b), '/local/meetinghouse_hub/assign_coverage.php', [], 'people'),
            self::link(get_string('link_class_management', $b), '/local/meetinghouse_hub/classes.php', [], 'class'),
            self::link(get_string('link_observation', $b), '/blocks/meetinghouse_admin/observation.php', [], 'calendar'),
            self::link(get_string('link_appraisal', $b), '/blocks/meetinghouse_admin/appraisal.php', [], 'report'),
            self::link(get_string('link_request_review', $b), '/local/meetinghouse_hub/request_review.php', [], 'people'),
            self::link(get_string('link_teacher_shifts', $b), '/local/meetinghouse_hub/shifts.php', [], 'settings'),
            self::link(
                get_string('link_teacher_profiles', $b),
                '/blocks/meetinghouse_admin/teacher_profiles.php',
                [],
                'people'
            ),
        ]);

        $items = [];
        if (
            has_capability('local/meetinghouse_transcript:viewall', $sys)
                || has_capability('local/meetinghouse_transcript:manageexamschemes', $sys)
        ) {
            $items[] = self::link(
                get_string('link_enter_grades', $b),
                '/local/meetinghouse_transcript/enter_grades_pick.php',
                [],
                'grade'
            );
        }
        $items[] = self::link(
            get_string('link_exam_schemes', $b),
            '/local/meetinghouse_transcript/exam_schemes.php',
            [],
            'grade'
        );
        if ($dbman->table_exists('local_meetinghouse_transcript_exam_sittings')) {
            if (\local_meetinghouse_transcript\exam_schedule_engine::can_view()) {
                $items[] = self::link(
                    get_string('link_exam_schedule', $b),
                    '/local/meetinghouse_transcript/exam_schedule.php',
                    [],
                    'exam'
                );
            }
            if (
                get_capability_info('local/meetinghouse_transcript:manageexamsettings')
                    && has_capability('local/meetinghouse_transcript:manageexamsettings', $sys)
            ) {
                $items[] = self::link(
                    get_string('link_exam_quizmap', $b),
                    '/local/meetinghouse_transcript/exam_quizmap.php',
                    [],
                    'exam'
                );
                $items[] = self::link(
                    get_string('link_exam_settings', $b),
                    '/local/meetinghouse_transcript/exam_settings.php',
                    [],
                    'settings'
                );
            }
        }
        if (self::makeups_ready() && \local_meetinghouse_transcript\exam_makeup_manager::can_open()) {
            $items[] = self::link(
                get_string('makeups', 'local_meetinghouse_transcript'),
                '/local/meetinghouse_transcript/exam_makeups.php',
                [],
                'exam'
            );
        }
        $items[] = self::link(get_string('link_generate', $b), '/local/meetinghouse_transcript/generate.php', [], 'transcript');
        $items[] = self::link(
            get_string('link_release_grades', $b),
            '/local/meetinghouse_transcript/release_grades.php',
            [],
            'grade'
        );
        $items[] = self::link(get_string('link_verify', $b), '/local/meetinghouse_transcript/verify.php', [], 'transcript');
        $sections[] = self::section(get_string('section_transcripts', $b), $items);

        return $sections;
    }

    // Pending counts, held to the viewer's school.

    /**
     * Ruling X12: pending absences of the viewer's schools only; a site admin counts all.
     *
     * @return int
     */
    private static function pending_absences(): int {
        global $DB;
        [$sql, $params] = school_scope::user_in_sql('a.userid', 'pa');
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_absences} a
            WHERE a.status = 'pending'" . ($sql === '' ? '' : " AND {$sql}"), $params);
    }

    /**
     * Profile change requests come from students, so they follow the students' cohorts.
     *
     * @return int
     */
    private static function pending_info_changes(): int {
        global $DB;
        [$sql, $params] = school_scope::user_in_sql('ic.userid', 'pic');
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_info_changes} ic
            WHERE ic.status = 'pending'" . ($sql === '' ? '' : " AND {$sql}"), $params);
    }

    /**
     * Attendance change requests come from teachers, so they follow the teacher's school membership.
     *
     * @return int
     */
    private static function pending_attendance_requests(): int {
        global $DB;
        [$sql, $params] = \local_meetinghouse_hub\school_scope::for_user()->staff_sql('r.userid', 'par');
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_hub_requests} r
            WHERE r.status = 'pending' AND r.requesttype IN ('attendance_adjust', 'behavior_remove') AND {$sql}", $params);
    }

    /**
     * Draft exam schemes of the viewer's cohorts.
     *
     * @return int
     */
    private static function draft_schemes(): int {
        global $DB;
        [$sql, $params] = school_scope::cohort_in_sql('s.cohortid', 'pds');
        return (int) $DB->count_records_sql("SELECT COUNT(1) FROM {local_meetinghouse_transcript_exam_schemes} s
            WHERE s.state = 'draft'" . ($sql === '' ? '' : " AND {$sql}"), $params);
    }

    // Shared helpers.

    /**
     * A school_scope fragment as an AND clause: empty for a site admin, whose
     * fragment is empty, so callers can append it unconditionally.
     *
     * @param array $scope [string sql, array params] from school_scope
     * @return array [string sql, array params]
     */
    private static function and_scope(array $scope): array {
        [$sql, $params] = $scope;
        return [$sql === '' ? '' : " AND {$sql}", $params];
    }

    /**
     * SQL holding schedule rows (alias sc) to the viewer's school. A row with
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
        if (!$courses || $hubscope->sees_all() || !$DB->get_manager()->table_exists('local_meetinghouse_hub_classes')) {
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
     * Ids of every role cloned from the editingteacher or teacher archetype, so custom teacher roles count.
     *
     * @return int[]
     */
    public static function teacher_role_ids(): array {
        $roles = get_archetype_roles('editingteacher') + get_archetype_roles('teacher');
        return array_values(array_map(static fn($r) => (int) $r->id, $roles));
    }

    /**
     * Whether the user holds a teacher-archetype role in any course, or in the given one.
     *
     * @param int $userid
     * @param int $courseid 0 for any course
     * @return bool
     */
    public static function holds_teacher_role(int $userid, int $courseid = 0): bool {
        global $DB;
        $roleids = self::teacher_role_ids();
        if (!$roleids) {
            return false;
        }
        [$insql, $params] = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'tr');
        $params += ['uid' => $userid, 'level' => CONTEXT_COURSE];
        $coursesql = '';
        if ($courseid > 0) {
            $coursesql = ' AND ctx.instanceid = :courseid';
            $params['courseid'] = $courseid;
        }
        return $DB->record_exists_sql(
            "SELECT 1 FROM {role_assignments} ra
               JOIN {context} ctx ON ctx.id = ra.contextid
              WHERE ra.userid = :uid AND ctx.contextlevel = :level AND ra.roleid $insql" . $coursesql,
            $params
        );
    }

    /**
     * One dashboard section in the contract's shape.
     *
     * @param string $heading
     * @param array[] $items
     * @return array
     */
    private static function section(string $heading, array $items): array {
        return ['heading' => self::text($heading), 'items' => array_values($items)];
    }

    /**
     * Whether the installed Transcripts plugin has makeup exams.
     *
     * @return bool
     */
    private static function makeups_ready(): bool {
        return class_exists('\\local_meetinghouse_transcript\\exam_makeup_manager');
    }

    /**
     * One dashboard item in the contract's shape.
     *
     * @param string $type
     * @param string $label
     * @param string $value
     * @param string $detail
     * @param string $url
     * @param string $icon
     * @param string $tone
     * @return array
     */
    private static function item(
        string $type,
        string $label,
        string $value = '',
        string $detail = '',
        string $url = '',
        string $icon = '',
        string $tone = ''
    ): array {
        return [
            'type' => $type,
            'label' => self::text($label),
            'value' => self::text($value),
            'detail' => self::text($detail),
            'url' => $url,
            'icon' => $icon,
            'tone' => $tone,
        ];
    }

    /**
     * A link item to a page on this site.
     *
     * @param string $label
     * @param string $path
     * @param array $params
     * @param string $icon
     * @return array
     */
    private static function link(string $label, string $path, array $params = [], string $icon = 'link'): array {
        return self::item('link', $label, '', '', self::url($path, $params), $icon);
    }

    /**
     * A block's badge: a stat that opens its page, warn while anything is pending.
     *
     * @param string $label
     * @param int $count
     * @param string $path
     * @param string $icon
     * @return array
     */
    private static function badge(string $label, int $count, string $path, string $icon): array {
        return self::item('stat', $label, (string) $count, '', self::url($path), $icon, $count > 0 ? 'warn' : '');
    }

    /**
     * An absolute URL on this site, unescaped.
     *
     * @param string $path
     * @param array $params
     * @return string
     */
    private static function url(string $path, array $params = []): string {
        return (new \moodle_url($path, $params))->out(false);
    }

    /**
     * The blocks' color bands: green from 90, amber from 75, red below.
     *
     * @param float $pct
     * @return string
     */
    private static function band_tone(float $pct): string {
        return $pct >= 90 ? 'good' : ($pct >= 75 ? 'warn' : 'bad');
    }

    /**
     * Printed the way the blocks print it, so 100.0 reads 100% and 92.5 reads 92.5%.
     *
     * @param float $value
     * @return string
     */
    private static function pct(float $value): string {
        return $value . '%';
    }

    /**
     * A name as the blocks print it, multilang filtered, as plain text.
     *
     * @param string|null $value
     * @return string
     */
    public static function fmt(?string $value): string {
        return self::text(format_string((string) $value, true, ['context' => \context_system::instance()]));
    }

    /**
     * Plain text for the app: no tags, no entities.
     *
     * @param string|null $value
     * @return string
     */
    public static function text(?string $value): string {
        return trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
}
