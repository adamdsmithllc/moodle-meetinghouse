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

namespace block_meetinghouse_admin\local;

use local_meetinghouse_core\cefr_mapper;
use local_meetinghouse_core\institution;
use local_meetinghouse_transcript\exam_scheme_engine;
use local_meetinghouse_transcript\school_scope;
use local_meetinghouse_transcript\student_status;
use stdClass;

/**
 * Figures behind the Class progress report.
 *
 * A class is one course group read with one cohort: two schools can share a
 * course, and even a group, so each reads only its own cohort's students. A
 * level is a course, as everywhere in the suite; its place on the CEFR scale is
 * the level its exams are marked with. Every comparison stays inside the
 * class's own school, for a site admin too, so the page shows the same figures
 * to everyone who may open it.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class class_progress_engine {
    /** Below this many students a comparison figure is not reported. */
    public const MIN_REFERENCE = 5;

    /** @var stdClass[] Cohorts the viewer may see, by id: id, name, tenantid, start. */
    private array $cohorts = [];

    /** @var int[] School of every cohort on the site that has one: cohort id => school id. */
    private array $cohorttenants = [];

    /** @var int[] Cohorts that run a program or own an exam scheme, as keys. */
    private array $programcohorts = [];

    /** @var stdClass[] Course groups that are classes, by group id. */
    private array $groups = [];

    /** @var stdClass[] Classes the viewer may see, keyed "groupid-cohortid". */
    private array $classes = [];

    /** @var array Class groups each student sits in: userid => [groupid => time joined]. */
    private array $memberships = [];

    /** @var array Recorded moves and promotions by student, oldest first. */
    private array $moves = [];

    /** @var array Path of a student within a school, worked out once: "userid-tenantid" => steps. */
    private array $paths = [];

    /** @var array CEFR band of a course within a school: tenantid => courseid => band. */
    private array $courselevels = [];

    /** @var array Scores under an academic integrity flag: examid => userid => true. */
    private array $flagged = [];

    /**
     * Reads the classes, students and moves of every cohort the viewer may see.
     */
    public function __construct() {
        $this->load_cohorts();
        if ($this->cohorts) {
            $this->load_groups();
            $this->load_members();
            $this->load_moves();
            $this->load_exams();
            $this->load_cohort_starts();
        }
    }

    // What the page reads.

    /**
     * Every class the viewer may see, with its headline exam figures.
     *
     * @return stdClass[] Class objects plus graded, total and average; cohort then class name order
     */
    public function classes(): array {
        $grades = $this->grades($this->classes);
        $out = [];
        foreach ($this->classes as $c) {
            $averages = [];
            $graded = [];
            foreach ($c->roster as $uid) {
                $results = self::results($c, $grades, $uid);
                $averages[] = $results->average;
                $graded += array_filter($results->pct, fn($pct) => $pct !== null);
            }
            $row = clone $c;
            $row->graded = count($graded);
            $row->total = count($c->exams);
            $row->average = self::mean(array_filter($averages, fn($a) => $a !== null));
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Class names for the switcher, grouped by cohort.
     *
     * @return array cohort name => [class key => class name], unformatted
     */
    public function class_menu(): array {
        $menu = [];
        foreach ($this->classes as $key => $c) {
            $menu[$c->cohortname][$key] = $c->name;
        }
        return $menu;
    }

    /**
     * Everything the class page shows.
     *
     * @param int $groupid
     * @param int $cohortid 0 for the group's first class the viewer may see
     * @return stdClass|null Null when there is no such class for this viewer
     */
    public function class_report(int $groupid, int $cohortid = 0): ?stdClass {
        global $DB;

        $c = $this->find_class($groupid, $cohortid);
        if (!$c) {
            return null;
        }
        // Classes that can have sat the same exams: the same course, or the same scheme over two courses.
        $related = array_filter($this->classes, fn($o) => $o->key === $c->key || ($o->tenantid === $c->tenantid && !$o->mock
            && ($o->courseid === $c->courseid || ($c->scheme && $o->scheme && $o->scheme->id === $c->scheme->id))));
        // Oldest cohort first, so a student who sat an exam twice counts by the later sitting.
        uasort($related, fn($a, $b) => $this->cohorts[$a->cohortid]->start <=> $this->cohorts[$b->cohortid]->start);
        $grades = $this->grades($related);

        $r = (object) ['class' => $c, 'exams' => $c->exams, 'students' => []];
        $users = $DB->get_records_list(
            'user',
            'id',
            $c->roster,
            'firstname ASC, lastname ASC, id ASC',
            'id, ' . implode(', ', \core_user\fields::get_name_fields())
        );
        $recommended = $this->recommendations($c->roster);
        $dismissed = student_status::dismissed($c->roster, $c->cohortid);
        $suspended = student_status::suspended($c->roster);
        $former = student_status::former_in_course($c->courseid, $c->roster);
        foreach ($users as $uid => $user) {
            $s = self::results($c, $grades, (int) $uid);
            $s->user = $user;
            $s->userid = (int) $uid;
            $s->flagged = array_filter(array_map(fn($exam) => $this->flagged[$exam->id][$uid] ?? false, $c->exams));
            $s->path = $this->path((int) $uid, $c->tenantid);
            $s->placed = $s->path[0] ?? null;
            $s->now = $s->path ? $s->path[count($s->path) - 1] : null;
            $s->placement = $recommended[$uid] ?? null;
            $s->match = $this->match($s->placement, $s->placed, $c->tenantid);
            $s->status = 'active';
            if (isset($dismissed[$uid])) {
                $s->status = 'dismissed';
            } else if (isset($suspended[$uid])) {
                $s->status = 'suspended';
            } else if (isset($former[$uid])) {
                $s->status = ($s->now && $s->now->courseid !== $c->courseid) ? 'movedon' : 'former';
            }
            $r->students[$uid] = $s;
        }
        $r->start = $this->class_start($r->students);
        $this->compare($r, $related, $grades);
        $r->summary = $this->summary($r);
        return $r;
    }

    /**
     * The level a course is taught at on the CEFR scale.
     *
     * @param int $courseid
     * @param int $tenantid
     * @return string|null
     */
    public function course_band(int $courseid, int $tenantid): ?string {
        return $this->courselevels[$tenantid][$courseid] ?? null;
    }

    // Loading.

    /**
     * Cohorts the viewer may see, and the school of every cohort.
     */
    private function load_cohorts(): void {
        global $DB;
        $this->cohorttenants = array_map('intval', $DB->get_records_sql_menu(
            "SELECT cohortid, MIN(tenantid) FROM {local_meetinghouse_transcript_tenant_cohorts} GROUP BY cohortid"
        ));
        foreach (school_scope::cohorts('id, name') as $cohort) {
            $id = (int) $cohort->id;
            $this->cohorts[$id] = (object) [
                'id' => $id,
                'name' => $cohort->name,
                'tenantid' => $this->cohorttenants[$id] ?? 0,
                'start' => null,
            ];
        }
    }

    /**
     * The course groups that are classes: those with a class record in the hub,
     * and those an exam scheme covers. The placement course has groups but no classes.
     */
    private function load_groups(): void {
        global $DB;

        $sql = "SELECT %s AS rowid, g.id AS groupid, g.name, g.courseid, c.shortname, %s
                  FROM %s
                  JOIN {groups} g ON g.id = x.groupid
                  JOIN {course} c ON c.id = g.courseid
                 WHERE g.courseid <> :placement";
        $params = ['placement' => institution::placement_course_id()];
        $group = function (stdClass $row): stdClass {
            $gid = (int) $row->groupid;
            $this->groups[$gid] = $this->groups[$gid] ?? (object) [
                'id' => $gid, 'name' => $row->name, 'courseid' => (int) $row->courseid, 'course' => $row->shortname,
                'hub' => false, 'active' => false, 'mock' => false, 'startdate' => 0, 'enddate' => 0,
                'tenants' => [], 'schemes' => [],
            ];
            return $this->groups[$gid];
        };

        if (self::has_hub()) {
            $mock = \local_meetinghouse_hub\hours::mock_combos();
            $rows = $DB->get_records_sql(sprintf(
                $sql,
                'x.id',
                'x.status, x.startdate, x.enddate, br.tenantid',
                '{local_meetinghouse_hub_classes} x
                 LEFT JOIN {local_meetinghouse_hub_branches} br ON br.id = x.branchid'
            ), $params);
            foreach ($rows as $row) {
                $g = $group($row);
                $g->hub = true;
                $g->active = $g->active || $row->status === 'active';
                $g->mock = $g->mock || isset($mock[$row->courseid . '-' . $row->groupid]);
                if ($row->startdate && (!$g->startdate || $row->startdate < $g->startdate)) {
                    $g->startdate = (int) $row->startdate;
                }
                $g->enddate = max($g->enddate, (int) $row->enddate);
                if ((int) $row->tenantid > 0) {
                    $g->tenants[(int) $row->tenantid] = true;
                }
            }
        }

        $rows = $DB->get_records_sql(sprintf(
            $sql,
            'x.id',
            's.id AS schemeid, s.cohortid, s.state',
            '{local_meetinghouse_transcript_exam_scheme_groups} x
             JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = x.schemeid'
        ), $params);
        foreach ($rows as $row) {
            $g = $group($row);
            $cohortid = (int) $row->cohortid;
            $g->schemes[$cohortid] = (object) ['id' => (int) $row->schemeid, 'released' => $row->state === 'released'];
            if (!empty($this->cohorttenants[$cohortid])) {
                $g->tenants[$this->cohorttenants[$cohortid]] = true;
            }
            $this->programcohorts[$cohortid] = true;
        }
        if (self::has_hub()) {
            $this->programcohorts += array_flip($DB->get_fieldset_select(
                'local_meetinghouse_hub_programs',
                'DISTINCT cohortid',
                'cohortid IS NOT NULL'
            ));
        }
    }

    /**
     * Who sits in each class group, and so which cohorts' classes it is.
     */
    private function load_members(): void {
        global $DB;
        if (!$this->groups) {
            return;
        }
        // Course staff are often added to the class group, and may be cohort members too.
        $staff = [];
        [$cin, $params] = $DB->get_in_or_equal(
            array_unique(array_column($this->groups, 'courseid')),
            SQL_PARAMS_NAMED,
            'c'
        );
        $rs = $DB->get_recordset_sql(
            "SELECT DISTINCT ctx.instanceid AS courseid, ra.userid
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
               JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :ctxlevel
              WHERE ctx.instanceid $cin AND r.archetype IN ('editingteacher', 'teacher', 'manager', 'coursecreator')",
            $params + ['ctxlevel' => CONTEXT_COURSE]
        );
        foreach ($rs as $row) {
            $staff[$row->courseid][$row->userid] = true;
        }
        $rs->close();

        // Every school's cohorts are read here, because whose class a group is
        // cannot be told from the viewer's own students alone.
        $cohorts = [];
        [$gin, $params] = $DB->get_in_or_equal(array_keys($this->groups), SQL_PARAMS_NAMED, 'g');
        $rs = $DB->get_recordset_sql(
            "SELECT gm.groupid, gm.userid, gm.timeadded, cm.cohortid
               FROM {groups_members} gm
               JOIN {cohort_members} cm ON cm.userid = gm.userid
               JOIN {user} u ON u.id = gm.userid AND u.deleted = 0
              WHERE gm.groupid $gin",
            $params
        );
        foreach ($rs as $row) {
            if (isset($staff[$this->groups[$row->groupid]->courseid][$row->userid])) {
                continue;
            }
            $cohorts[$row->groupid][$row->userid][] = (int) $row->cohortid;
            if (!$this->groups[$row->groupid]->mock) {
                $this->memberships[$row->userid][$row->groupid] = (int) $row->timeadded;
            }
        }
        $rs->close();

        foreach ($cohorts as $gid => $members) {
            $g = $this->groups[$gid];
            foreach ($this->group_cohorts($g, $members) as $cohortid) {
                $this->add_class($g, $cohortid, $members);
                if (!empty($this->cohorttenants[$cohortid])) {
                    $g->tenants[$this->cohorttenants[$cohortid]] = true;
                }
            }
        }
        uasort($this->classes, fn($a, $b) => strnatcasecmp($a->cohortname, $b->cohortname)
            ?: strnatcasecmp($a->name, $b->name) ?: $a->groupid <=> $b->groupid);
    }

    /**
     * The cohorts a group is a class of, one per school.
     *
     * An exam scheme names the cohort outright. Failing that it is the cohort
     * most of the school's members of the group sit in, a program's cohort
     * before a general one, the newer on a tie: a promoted student joins the new
     * cohort and stays in the old. A school counts only through a member who is
     * its alone, or a student who changed schools would drag the old school's
     * class along. Cohorts of no school count only when no school claims the group.
     *
     * @param stdClass $g
     * @param array $members userid => cohort ids
     * @return int[]
     */
    private function group_cohorts(stdClass $g, array $members): array {
        $out = array_keys($g->schemes);
        $votes = [];
        $own = [];
        foreach ($members as $cohortids) {
            $tenants = [];
            foreach (array_unique($cohortids) as $cohortid) {
                $tenantid = $this->cohorttenants[$cohortid] ?? 0;
                $votes[$tenantid][$cohortid] = ($votes[$tenantid][$cohortid] ?? 0) + 1;
                $tenants[$tenantid] = true;
            }
            if (count($tenants) > 1) {
                unset($tenants[0]);
            }
            if (count($tenants) === 1) {
                $own[key($tenants)] = true;
            }
        }
        krsort($votes);
        foreach ($votes as $tenantid => $count) {
            $elsewhere = $tenantid ? $g->tenants && !isset($g->tenants[$tenantid]) : (bool) $out;
            $named = array_filter($out, fn($cohortid) => ($this->cohorttenants[$cohortid] ?? 0) === $tenantid);
            if ($elsewhere || $named || ($own && !isset($own[$tenantid]))) {
                continue;
            }
            $best = array_intersect_key($count, $this->programcohorts) ?: $count;
            $top = array_keys($best, max($best), true);
            $out[] = max($top);
        }
        return $out;
    }

    /**
     * Add one group and cohort to the viewer's classes, if the viewer may see it and it has students.
     *
     * @param stdClass $g
     * @param int $cohortid
     * @param array $members userid => cohort ids
     */
    private function add_class(stdClass $g, int $cohortid, array $members): void {
        $roster = array_keys(array_filter($members, fn($cohortids) => in_array($cohortid, $cohortids, true)));
        if (!isset($this->cohorts[$cohortid]) || !$roster) {
            return;
        }
        $cohort = $this->cohorts[$cohortid];
        $key = $g->id . '-' . $cohortid;
        $this->classes[$key] = (object) [
            'key' => $key,
            'groupid' => $g->id,
            'cohortid' => $cohortid,
            'tenantid' => $cohort->tenantid,
            'name' => $g->name,
            'cohortname' => $cohort->name,
            'courseid' => $g->courseid,
            'course' => $g->course,
            'hub' => $g->hub,
            'active' => $g->active,
            'mock' => $g->mock,
            'startdate' => $g->startdate,
            'enddate' => $g->enddate,
            'scheme' => $g->schemes[$cohortid] ?? null,
            'exams' => [],
            'roster' => $roster,
        ];
    }

    /**
     * Moves and promotions of the viewer's students, oldest first.
     */
    private function load_moves(): void {
        global $DB;
        [$scope, $params] = school_scope::user_in_sql('p.userid', 'cpm');
        $rs = $DB->get_recordset_sql(
            "SELECT p.id, p.userid, p.timepromoted,
                    p.sourcecourseid, sc.shortname AS sourcecourse, p.sourcegroupid, sg.name AS sourcegroup,
                    p.destcourseid, dc.shortname AS destcourse, p.destgroupid, dg.name AS destgroup,
                    (SELECT MIN(ue.timecreated)
                       FROM {user_enrolments} ue
                       JOIN {enrol} e ON e.id = ue.enrolid
                      WHERE ue.userid = p.userid AND e.courseid = p.sourcecourseid) AS sourceenrolled
               FROM {local_meetinghouse_transcript_promotions} p
          LEFT JOIN {course} sc ON sc.id = p.sourcecourseid
          LEFT JOIN {course} dc ON dc.id = p.destcourseid
          LEFT JOIN {groups} sg ON sg.id = p.sourcegroupid
          LEFT JOIN {groups} dg ON dg.id = p.destgroupid"
                . ($scope === '' ? '' : " WHERE $scope") . "
           ORDER BY p.timepromoted ASC, p.id ASC",
            $params
        );
        foreach ($rs as $row) {
            $this->moves[$row->userid][] = $row;
        }
        $rs->close();
    }

    /**
     * Each class's exams, read only once their scheme is released, and the CEFR level of each course.
     */
    private function load_exams(): void {
        global $DB;
        $schemeids = array_filter(array_map(fn($c) => $c->scheme->id ?? 0, $this->classes));
        if (!$schemeids) {
            return;
        }
        [$sin, $params] = $DB->get_in_or_equal(array_unique($schemeids), SQL_PARAMS_NAMED, 's');
        $exams = $DB->get_records_select(
            'local_meetinghouse_transcript_exams',
            "schemeid $sin",
            $params,
            'sortorder ASC, id ASC',
            'id, schemeid, name, level, weight, maxscore'
        );
        $levels = [];
        foreach ($this->classes as $c) {
            $seen = [];
            foreach ($exams as $e) {
                if (!$c->scheme || (int) $e->schemeid !== $c->scheme->id) {
                    continue;
                }
                $band = $e->level === null ? null : cefr_mapper::band_of($e->level);
                if ($band !== null) {
                    $levels[$c->tenantid][$c->courseid][$band] = ($levels[$c->tenantid][$c->courseid][$band] ?? 0) + 1;
                }
                // Cohorts set up their own schemes, so the same exam is found again
                // by its name on the same course; a repeated name counts by position.
                $name = \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $e->name)));
                $seen[$name] = ($seen[$name] ?? 0) + 1;
                if ($c->scheme->released) {
                    $c->exams[(int) $e->id] = (object) [
                        'id' => (int) $e->id,
                        'key' => $name . '#' . $seen[$name],
                        'name' => $e->name,
                        'level' => (string) $e->level,
                        'weight' => (float) $e->weight,
                        'max' => (float) $e->maxscore,
                    ];
                }
            }
        }
        foreach ($levels as $tenantid => $courses) {
            foreach ($courses as $courseid => $count) {
                $this->courselevels[$tenantid][$courseid] = array_search(max($count), $count, true);
            }
        }
    }

    /**
     * When each cohort began: its program's start, or its first class's.
     */
    private function load_cohort_starts(): void {
        global $DB;
        foreach ($this->classes as $c) {
            $cohort = $this->cohorts[$c->cohortid];
            if ($c->startdate && ($cohort->start === null || $c->startdate < $cohort->start)) {
                $cohort->start = $c->startdate;
            }
        }
        if (!self::has_hub()) {
            return;
        }
        $starts = $DB->get_records_sql_menu(
            "SELECT cohortid, MIN(startdate)
               FROM {local_meetinghouse_hub_programs}
              WHERE cohortid IS NOT NULL AND startdate > 0
           GROUP BY cohortid"
        );
        foreach (array_intersect_key($starts, $this->cohorts) as $cohortid => $start) {
            $this->cohorts[$cohortid]->start = (int) $start;
        }
    }

    /**
     * Exam scores of the given classes' students, as they count: zero under an academic integrity flag.
     *
     * @param stdClass[] $classes
     * @return array examid => userid => score
     */
    private function grades(array $classes): array {
        global $DB;
        $examids = [];
        foreach ($classes as $c) {
            $examids += $c->exams;
        }
        $out = [];
        if ($examids) {
            [$ein, $params] = $DB->get_in_or_equal(array_keys($examids), SQL_PARAMS_NAMED, 'e');
            $rs = $DB->get_recordset_select(
                'local_meetinghouse_transcript_exam_grades',
                "examid $ein",
                $params,
                '',
                'examid, userid, score, flagged'
            );
            foreach ($rs as $row) {
                $out[(int) $row->examid][(int) $row->userid] = exam_scheme_engine::counted($row);
                if ((int) $row->flagged === 1) {
                    $this->flagged[(int) $row->examid][(int) $row->userid] = true;
                }
            }
            $rs->close();
        }
        return $out;
    }

    /**
     * The placement result of each student: what the placement course
     * recommends, else the level the CAT found at entry.
     *
     * @param int[] $userids
     * @return stdClass[] userid => band (CEFR), label, open (that band or above), fromtests, cat, retest,
     *                    quiz, writing, speaking; students with no result are absent
     */
    private function recommendations(array $userids): array {
        $out = [];
        $cats = $this->cat_results($userids);
        foreach ($this->placement_tests($userids) + array_fill_keys(array_keys($cats), null) as $uid => $tests) {
            $p = $tests ?? (object) ['level' => null, 'quiz' => null, 'writing' => null, 'speaking' => null];
            $p->cat = $cats[$uid]->entry ?? null;
            $p->retest = $cats[$uid]->end ?? null;
            $p->fromtests = $p->level !== null;
            if ($p->fromtests) {
                $p->band = placement_recommendation::BANDS[$p->level];
                $p->open = $p->level === count(placement_recommendation::BANDS) - 1;
                $p->label = $p->open ? get_string('placement_level_b2plus', 'block_meetinghouse_admin') : $p->band;
            } else if ($p->cat) {
                $p->open = cefr_mapper::is_above($p->cat->label);
                $p->band = $p->open
                    ? cefr_mapper::next_band(substr($p->cat->label, strlen(cefr_mapper::ABOVE_PREFIX)))
                    : cefr_mapper::band_of($p->cat->label);
                $p->label = cefr_mapper::display_label($p->cat->label);
            } else {
                continue;
            }
            $out[$uid] = $p;
        }
        return $out;
    }

    /**
     * Entry sitting of the CAT and, when there was a later one, the latest, read as the documents read them:
     * the sitting staff labeled Entry or Exit wins over the first or last by time.
     *
     * @param int[] $userids
     * @return stdClass[] userid => entry, end; each with label, gse, time, or null
     */
    private function cat_results(array $userids): array {
        global $DB;
        [$uin, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $attempts = $DB->get_records_sql(
            "SELECT a.id, a.userid, a.gselevel, a.currenttheta, a.purpose, a.timefinished, cq.reportceiling
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.userid $uin AND a.status = 'completed'
           ORDER BY a.timecreated ASC, a.id ASC",
            $params
        );
        $byuser = [];
        foreach ($attempts as $a) {
            $byuser[(int) $a->userid][] = $a;
        }
        $read = function (stdClass $a): stdClass {
            $gse = $a->gselevel !== null ? (float) $a->gselevel : \mod_mhcat\api::theta_to_gse((float) $a->currenttheta);
            return (object) [
                'gse' => $gse,
                'label' => cefr_mapper::gse_to_level($gse, $a->reportceiling)['label'],
                'above' => cefr_mapper::above_gse($a->reportceiling),
                'time' => (int) $a->timefinished,
            ];
        };
        $out = [];
        foreach ($byuser as $uid => $list) {
            $entry = array_values(array_filter($list, fn($a) => $a->purpose === 'entry'))[0] ?? $list[0];
            $exits = array_filter($list, fn($a) => $a->purpose === 'exit') ?: $list;
            $end = end($exits);
            $out[$uid] = (object) ['entry' => $read($entry), 'end' => $end->id === $entry->id ? null : $read($end)];
        }
        return $out;
    }

    /**
     * The placement course's quiz, writing and speaking results, in one read for the whole class.
     *
     * @param int[] $userids
     * @return stdClass[] userid => level (index or null), quiz (mastery or null), writing, speaking (score or null)
     */
    private function placement_tests(array $userids): array {
        global $DB;

        $map = placement_recommendation::grade_map(institution::placement_course_id());
        [$uin, $uparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $out = [];
        $blank = fn(): stdClass => (object) ['level' => null, 'quiz' => null, 'writing' => null, 'speaking' => null];

        foreach (['writing' => 'writing_cat_total', 'speaking' => 'speaking'] as $field => $role) {
            $item = $map->map[$role] ?? null;
            if ($item === null) {
                continue;
            }
            $where = $role === 'speaking' ? 'gi.id = :item' : "gi.itemtype = 'category' AND gi.iteminstance = :item";
            $scores = $DB->get_records_sql_menu(
                "SELECT gg.userid, gg.finalgrade
                   FROM {grade_grades} gg
                   JOIN {grade_items} gi ON gi.id = gg.itemid
                  WHERE $where AND gg.finalgrade IS NOT NULL AND gg.userid $uin",
                $uparams + ['item' => (int) str_replace('cat_', '', (string) $item)]
            );
            foreach ($scores as $uid => $score) {
                $out[$uid] = $out[$uid] ?? $blank();
                $out[$uid]->$field = (float) $score;
            }
        }

        if ($map->quizid) {
            // Each student's best finished attempt, as the placement page takes it.
            $usages = [];
            $rows = $DB->get_records_sql(
                "SELECT id, uniqueid, userid
                   FROM {quiz_attempts}
                  WHERE quiz = :quizid AND state = 'finished' AND userid $uin
               ORDER BY sumgrades ASC, timestart ASC",
                $uparams + ['quizid' => $map->quizid]
            );
            foreach ($rows as $row) {
                $usages[(int) $row->userid] = (int) $row->uniqueid;
            }
            $results = [];
            if ($usages) {
                [$qin, $params] = $DB->get_in_or_equal($usages, SQL_PARAMS_NAMED, 'q');
                $rs = $DB->get_recordset_sql(
                    "SELECT qat.questionusageid, q.name AS qname, qas.state AS final_state
                       FROM {question_attempts} qat
                       JOIN {question} q ON q.id = qat.questionid
                  LEFT JOIN {question_attempt_steps} qas ON qas.questionattemptid = qat.id
                            AND qas.sequencenumber = (SELECT MAX(last.sequencenumber)
                                                        FROM {question_attempt_steps} last
                                                       WHERE last.questionattemptid = qat.id)
                      WHERE qat.questionusageid $qin",
                    $params
                );
                foreach ($rs as $row) {
                    $results[(int) $row->questionusageid][] = $row;
                }
                $rs->close();
            }
            foreach ($usages as $uid => $usage) {
                $out[$uid] = $out[$uid] ?? $blank();
                $out[$uid]->quiz = placement_recommendation::mastery($results[$usage] ?? []);
            }
        }

        foreach ($out as $p) {
            $p->level = placement_recommendation::combine(
                $p->quiz->mastered_level ?? null,
                $p->writing === null ? null : placement_recommendation::writing_level($p->writing),
                $p->speaking === null ? null : placement_recommendation::rubric_level($p->speaking)
            )->level;
        }
        return $out;
    }

    // Reading.

    /**
     * A class the viewer may see.
     *
     * @param int $groupid
     * @param int $cohortid
     * @return stdClass|null
     */
    private function find_class(int $groupid, int $cohortid): ?stdClass {
        if ($cohortid) {
            return $this->classes[$groupid . '-' . $cohortid] ?? null;
        }
        foreach ($this->classes as $c) {
            if ($c->groupid === $groupid) {
                return $c;
            }
        }
        return null;
    }

    /**
     * The classes a student has sat in at one school, in order.
     *
     * Recorded moves come first, because a move or a promotion can take the
     * student out of the old group; the groups they are in now fill in the rest.
     * A class known to be another school's is left out.
     *
     * @param int $uid
     * @param int $tenantid
     * @return stdClass[] courseid, course, groupid, name, time (null when nothing dates it)
     */
    private function path(int $uid, int $tenantid): array {
        $key = $uid . '-' . $tenantid;
        if (isset($this->paths[$key])) {
            return $this->paths[$key];
        }
        $joined = $this->memberships[$uid] ?? [];
        $steps = [];
        $done = [];
        $add = function (
            int $courseid,
            ?string $course,
            int $groupid,
            ?string $name,
            ?int $time,
            int $sort
        ) use (
            &$steps,
            &$done,
            $tenantid
        ): void {
            $done[$groupid] = true;
            $tenants = $this->groups[$groupid]->tenants ?? [];
            if ($course !== null && (!$tenants || !$tenantid || isset($tenants[$tenantid]))) {
                $steps[] = (object) ['courseid' => $courseid, 'course' => $course, 'groupid' => $groupid,
                    'name' => (string) $name, 'time' => $time, 'sort' => $sort];
            }
        };
        foreach ($this->moves[$uid] ?? [] as $m) {
            $time = (int) $m->timepromoted;
            $from = (int) $m->sourcegroupid;
            if (!isset($done[$from])) {
                $known = isset($joined[$from]) && $joined[$from] <= $time ? $joined[$from] : null;
                // A student moved out of a group leaves no joining date. Their enrolment on
                // the course can come from intake, so it orders the class but does not date it.
                $sort = $known ?? min((int) $m->sourceenrolled, $time);
                $add((int) $m->sourcecourseid, $m->sourcecourse, $from, $m->sourcegroup, $known, $sort);
            }
            $add((int) $m->destcourseid, $m->destcourse, (int) $m->destgroupid, $m->destgroup, $time, $time);
        }
        foreach ($joined as $groupid => $time) {
            if (!isset($done[$groupid])) {
                $g = $this->groups[$groupid];
                $add($g->courseid, $g->course, $groupid, $g->name, $time ?: null, $time);
            }
        }
        // The sort is stable, so an undated class stays ahead of the move that ended it.
        usort($steps, fn($a, $b) => $a->sort <=> $b->sort);
        $this->paths[$key] = $steps;
        return $steps;
    }

    /**
     * Course a student began in at a school.
     *
     * @param int $uid
     * @param int $tenantid
     * @return int 0 when unknown
     */
    private function start(int $uid, int $tenantid): int {
        return $this->path($uid, $tenantid)[0]->courseid ?? 0;
    }

    /**
     * One student's results on a class's exams.
     *
     * The total is the transcript's: an exam with no grade adds nothing. The
     * average divides by the weight graded so far, so students at different
     * points of the program can be read side by side.
     *
     * @param stdClass $c
     * @param array $grades
     * @param int $uid
     * @return stdClass pct (examid => float|null), total, average
     */
    private static function results(stdClass $c, array $grades, int $uid): stdClass {
        $pct = [];
        $total = 0.0;
        $weight = 0.0;
        foreach ($c->exams as $id => $e) {
            $score = $grades[$id][$uid] ?? null;
            $pct[$id] = $score === null || $e->max <= 0 ? null : $score / $e->max * 100;
            if ($pct[$id] !== null) {
                $total += $pct[$id] * $e->weight / 100;
                $weight += $e->weight;
            }
        }
        $graded = array_filter($pct, fn($p) => $p !== null);
        return (object) [
            'pct' => $pct,
            'total' => $graded ? round($total, 2) : null,
            'average' => $weight > 0 ? $total / $weight * 100 : self::mean($graded),
        ];
    }

    /**
     * How many CEFR levels above (or, negative, below) the recommendation a student was placed.
     *
     * @param stdClass|null $placement
     * @param stdClass|null $placed First step of the path
     * @param int $tenantid
     * @return int|null Null when either level is unknown
     */
    private function match(?stdClass $placement, ?stdClass $placed, int $tenantid): ?int {
        $band = $placed ? $this->course_band($placed->courseid, $tenantid) : null;
        if (!$placement || $band === null) {
            return null;
        }
        $order = array_flip(cefr_mapper::band_order());
        $diff = $order[$band] - $order[$placement->band];
        // A result that says "or above" agrees with every higher level.
        return $placement->open ? min(0, $diff) : $diff;
    }

    /**
     * The course most of a class's students began in.
     *
     * @param stdClass[] $students
     * @return stdClass|null courseid, course, count, of (students whose start is known)
     */
    private function class_start(array $students): ?stdClass {
        $counts = [];
        $names = [];
        foreach ($students as $s) {
            if ($s->placed) {
                $counts[$s->placed->courseid] = ($counts[$s->placed->courseid] ?? 0) + 1;
                $names[$s->placed->courseid] = $s->placed->course;
            }
        }
        if (!$counts) {
            return null;
        }
        $courseid = array_search(max($counts), $counts, true);
        return (object) ['courseid' => $courseid, 'course' => $names[$courseid], 'count' => $counts[$courseid],
            'of' => array_sum($counts)];
    }

    /**
     * Set every exam, and every student, against the students outside the class who took the same exam.
     *
     * Adds papers (examid => class, cohort, earlier, samestart) and breakdown to
     * the report, and to each student papers (examid => samestart, percentile,
     * diff), vsstart and vsstartn.
     *
     * @param stdClass $r
     * @param stdClass[] $related Classes of the same course and school, this one included
     * @param array $grades
     */
    private function compare(stdClass $r, array $related, array $grades): void {
        $c = $r->class;
        $start = $this->cohorts[$c->cohortid]->start;
        $r->papers = [];
        $bystart = [];
        $breakdown = [];
        foreach ($r->exams as $id => $e) {
            $sets = ['cohort' => [], 'earlier' => []];
            foreach ($related as $o) {
                foreach ($o->exams as $oid => $oe) {
                    if ($oe->key !== $e->key || $oe->max <= 0) {
                        continue;
                    }
                    $theirs = $this->cohorts[$o->cohortid]->start;
                    $earlier = $start !== null && $theirs !== null && $theirs < $start;
                    foreach (array_intersect_key($grades[$oid] ?? [], array_flip($o->roster)) as $uid => $score) {
                        $pct = $score / $oe->max * 100;
                        $breakdown[$o->cohortid][$o->key][$id][$uid] = $pct;
                        // This class's own students are never part of what it is compared with.
                        if (isset($r->students[$uid])) {
                            continue;
                        }
                        if ($o->cohortid === $c->cohortid) {
                            $sets['cohort'][$uid] = $pct;
                        } else if ($earlier) {
                            $sets['earlier'][$uid] = $pct;
                        }
                        $bystart[$id][$this->start($uid, $c->tenantid)][$uid] = $pct;
                    }
                }
            }
            $own = array_filter(array_map(fn($s) => $s->pct[$id], $r->students), fn($p) => $p !== null);
            $r->papers[$id] = (object) [
                'class' => self::describe($own),
                'cohort' => self::describe($sets['cohort']),
                'earlier' => self::describe($sets['earlier']),
                'samestart' => self::describe($r->start ? $bystart[$id][$r->start->courseid] ?? [] : []),
            ];
        }

        foreach ($r->students as $s) {
            $s->papers = [];
            $diffs = [];
            foreach ($r->exams as $id => $e) {
                $peers = $s->placed ? $bystart[$id][$s->placed->courseid] ?? [] : [];
                $p = (object) ['samestart' => self::describe($peers), 'percentile' => null, 'diff' => null];
                if ($s->pct[$id] !== null && $p->samestart->enough) {
                    $p->percentile = self::percentile_rank($s->pct[$id], $peers);
                    $p->diff = $s->pct[$id] - $p->samestart->mean;
                    $diffs[] = $p->diff;
                }
                $s->papers[$id] = $p;
            }
            $s->vsstart = self::mean($diffs);
            $s->vsstartn = count($diffs);
        }
        $r->breakdown = $this->breakdown($r, $breakdown);
    }

    /**
     * Rows of the table by cohort and class: cohorts oldest first, each one's classes under it.
     *
     * @param stdClass $r
     * @param array $data cohortid => class key => examid => userid => percentage
     * @return stdClass[] class (null on a cohort row), cohort, focal, earlier, cells (examid => figures)
     */
    private function breakdown(stdClass $r, array $data): array {
        $rows = [];
        $focal = $this->cohorts[$r->class->cohortid];
        uksort($data, function ($a, $b) {
            [$a, $b] = [$this->cohorts[$a], $this->cohorts[$b]];
            return ($a->start ?? 0) <=> ($b->start ?? 0) ?: strnatcasecmp($a->name, $b->name);
        });
        foreach ($data as $cohortid => $classes) {
            $cohort = $this->cohorts[$cohortid];
            $all = [];
            $classrows = [];
            foreach (array_intersect_key($this->classes, $classes) as $key => $class) {
                $cells = [];
                foreach ($r->exams as $id => $e) {
                    $values = $classes[$key][$id] ?? [];
                    $cells[$id] = self::describe($values);
                    $all[$id] = ($all[$id] ?? []) + $values;
                }
                $classrows[] = (object) ['class' => $class, 'cohort' => $cohort, 'focal' => $key === $r->class->key,
                    'earlier' => false, 'cells' => $cells];
            }
            $rows[] = (object) [
                'class' => null,
                'cohort' => $cohort,
                'focal' => $cohort === $focal,
                'earlier' => $cohort->start !== null && $focal->start !== null && $cohort->start < $focal->start,
                'cells' => array_map(fn($e) => self::describe($all[$e->id] ?? []), $r->exams),
            ];
            array_push($rows, ...$classrows);
        }
        return $rows;
    }

    /**
     * Headline counts of a class.
     *
     * @param stdClass $r
     * @return stdClass students, asrecommended, above, below, notcompared, graded, average
     */
    private function summary(stdClass $r): stdClass {
        $matches = array_map(fn($s) => $s->match, $r->students);
        $known = array_filter($matches, fn($m) => $m !== null);
        $above = count(array_filter($known, fn($m) => $m > 0));
        $below = count(array_filter($known, fn($m) => $m < 0));
        return (object) [
            'students' => count($r->students),
            'asrecommended' => count($known) - $above - $below,
            'above' => $above,
            'below' => $below,
            'notcompared' => count($matches) - count($known),
            'graded' => count(array_filter($r->papers, fn($p) => $p->class->n > 0)),
            'average' => self::mean(array_filter(
                array_map(fn($s) => $s->average, $r->students),
                fn($a) => $a !== null
            )),
        ];
    }

    // Small sums.

    /**
     * Whether the hub, which holds the class records, is installed. This block does not depend on it.
     *
     * @return bool
     */
    private static function has_hub(): bool {
        return class_exists('\\local_meetinghouse_hub\\hours') && school_scope::hub_has_owner();
    }

    /**
     * Mean of a set of numbers.
     *
     * @param float[] $values
     * @return float|null Null for an empty set
     */
    private static function mean(array $values): ?float {
        return $values ? array_sum($values) / count($values) : null;
    }

    /**
     * Summary of a set of percentages.
     *
     * @param float[] $values
     * @return stdClass n, enough (as many as a comparison needs), mean, p25, p75
     */
    private static function describe(array $values): stdClass {
        sort($values);
        $quantile = function (float $q) use ($values): ?float {
            if (!$values) {
                return null;
            }
            $at = $q * (count($values) - 1);
            $low = $values[(int) floor($at)];
            return $low + ($at - floor($at)) * ($values[(int) ceil($at)] - $low);
        };
        return (object) [
            'n' => count($values),
            'enough' => count($values) >= self::MIN_REFERENCE,
            'mean' => self::mean($values),
            'p25' => $quantile(0.25),
            'p75' => $quantile(0.75),
        ];
    }

    /**
     * Share of a group a value stands above, counting half of those level with it.
     *
     * @param float $value
     * @param float[] $values Not empty
     * @return float 0 to 100
     */
    private static function percentile_rank(float $value, array $values): float {
        $below = count(array_filter($values, fn($v) => $v < $value - 0.005));
        $equal = count(array_filter($values, fn($v) => abs($v - $value) < 0.005));
        return ($below + $equal / 2) / count($values) * 100;
    }
}
