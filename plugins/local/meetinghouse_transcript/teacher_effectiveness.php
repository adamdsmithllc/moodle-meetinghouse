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
 * Teacher effectiveness rollup.
 *
 * For every teacher (user with
 * mod/mhattendance:takeattendance capability in any course), shows:
 *  - Classes taught (count of groups they're a member of, in courses
 *    with attendance tracking)
 *  - Students (count of distinct students in those groups)
 *  - Avg attendance / grade / behavior across those students
 *  - Observations (count in the last 90 days, per block_meetinghouse_admin_observations)
 *  - Latest appraisal score (avg across KPI scores in the most recent
 *    appraisal period the teacher was scored in)
 *
 * PM-only report, gated by moodle/site:config or local/meetinghouse_transcript:manage.
 * A non-admin sees only the teachers of their own school.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

require_login();
$syscontext = context_system::instance();

$isadmin = is_siteadmin();
$canmanage = has_capability('local/meetinghouse_transcript:manage', $syscontext);
if (!$isadmin && !$canmanage) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('noperm_teacher_effectiveness', 'local_meetinghouse_transcript')
    );
}

$scope = optional_param('scope', 'running', PARAM_ALPHA); // Either running or all.
$sort = optional_param('sort', 'name', PARAM_ALPHANUMEXT);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);

$PAGE->set_url('/local/meetinghouse_transcript/teacher_effectiveness.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('teacher_effectiveness', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('teacher_effectiveness', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('teacher_effectiveness', 'local_meetinghouse_transcript'));

// Scope toggle.
$runningurl = new moodle_url($PAGE->url, ['scope' => 'running']);
$allurl = new moodle_url($PAGE->url, ['scope' => 'all']);
echo html_writer::start_div('btn-group mb-3');
echo html_writer::link(
    $runningurl,
    get_string('scope_running_instances', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'running' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::link(
    $allurl,
    get_string('scope_all_instances', 'local_meetinghouse_transcript'),
    ['class' => 'btn btn-sm ' . ($scope === 'all' ? 'btn-primary' : 'btn-outline-primary')]
);
echo html_writer::end_div();

// Find in-scope attendance instances and their courses.
$where = '';
$params = [];
if ($scope === 'running') {
    // A program's register also runs while one of the classes on it does, and what a running class has on the register
    // it had before counts with it.
    [$where, $params] = \mod_mhattendance\shared_register::running_sql('ca', time());
    [$moved, $movedparams] = \mod_mhattendance\shared_register::moved_sql('ca', \local_meetinghouse_core\schedule_day::today());
    $where = "WHERE $where OR $moved";
    $params += $movedparams;
}
$instances = $DB->get_records_sql(
    "SELECT ca.id, ca.course, ca.startdate, ca.enddate
       FROM {mhattendance} ca
       {$where}",
    $params
);

if (empty($instances)) {
    echo $OUTPUT->notification(
        $scope === 'running'
            ? get_string('outcomes_no_running', 'local_meetinghouse_transcript')
            : get_string('report_nothing_yet', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

$courseids = array_unique(array_map(fn($i) => (int) $i->course, $instances));
$instmap = []; // Keyed by course id, each value a list of instance ids.
foreach ($instances as $inst) {
    $instmap[(int) $inst->course][] = (int) $inst->id;
}
// A class on its program's register studies in the course of its level: its teacher and its students are there.
[$insql, $inparams] = $DB->get_in_or_equal(array_keys($instances));
$studiesin = $DB->get_recordset_sql(
    "SELECT DISTINCT g.courseid, rc.instanceid
       FROM {mhattendance_classes} rc
       JOIN {groups} g ON g.id = rc.classgroupid
      WHERE rc.instanceid $insql",
    $inparams
);
foreach ($studiesin as $class) {
    $instmap[(int) $class->courseid][] = (int) $class->instanceid;
}
$studiesin->close();
$courseids = array_keys($instmap);

// Identify teachers: users with takeattendance in those courses.
$teachers = [];
foreach ($courseids as $cid) {
    $coursectx = context_course::instance($cid);
    $users = get_users_by_capability(
        $coursectx,
        'mod/mhattendance:takeattendance',
        'u.id, u.email, ' . \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects
    );
    foreach ($users as $u) {
        if (!isset($teachers[$u->id])) {
            $teachers[$u->id] = new \stdClass();
            $teachers[$u->id]->userid = (int) $u->id;
            $teachers[$u->id]->name = fullname($u);
            $teachers[$u->id]->email = $u->email;
            $teachers[$u->id]->courseids = [];
        }
        $teachers[$u->id]->courseids[] = (int) $cid;
    }
}

[$staffsql, $staffparams] = \local_meetinghouse_transcript\school_scope::staff_in_sql('u.id', 'test');
if ($staffsql !== '' && $teachers) {
    [$idsql, $idparams] = $DB->get_in_or_equal(array_keys($teachers), SQL_PARAMS_NAMED, 'tid');
    $teachers = array_intersect_key($teachers, $DB->get_records_sql(
        "SELECT u.id FROM {user} u WHERE u.id $idsql AND $staffsql",
        $idparams + $staffparams
    ));
}

if (empty($teachers)) {
    echo $OUTPUT->notification(
        get_string('no_teachers_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Roll up per-teacher metrics.
$rows = [];
$ninetydaysago = time() - (90 * DAYSECS);

// Observations and appraisals live in the admin block, which this plugin does
// not require; without it those two columns stay empty.
$dbman = $DB->get_manager();
$hasobservations = $dbman->table_exists('block_meetinghouse_admin_observations');
$hasappraisals = $dbman->table_exists('block_meetinghouse_admin_appraisal_periods')
    && $dbman->table_exists('block_meetinghouse_admin_appraisal_scores');

// Preload: most recent appraisal period id, for convenience.
$recentperiodid = $hasappraisals ? (int) ($DB->get_field_sql(
    "SELECT id FROM {block_meetinghouse_admin_appraisal_periods}
     ORDER BY period_end DESC, id DESC",
    [],
    IGNORE_MULTIPLE
) ?: 0) : 0;

foreach ($teachers as $t) {
    $t->courseids = array_unique($t->courseids);
    $groupids = [];
    $studentids = [];

    foreach ($t->courseids as $cid) {
        // Both lists come from the membership table. Moodle's own lookups answer by
        // what the viewer may see, and the first also from a cache that can hold a
        // short list: a class group whose members show only to themselves then
        // counts as no class and no students for its teacher.
        $mygroups = $DB->get_fieldset_sql(
            "SELECT g.id
               FROM {groups} g
               JOIN {groups_members} gm ON gm.groupid = g.id
              WHERE g.courseid = :c AND gm.userid = :u
                AND " . \local_meetinghouse_transcript\transcript_course::not_record_group_sql('g.id'),
            ['c' => $cid, 'u' => $t->userid]
        );
        foreach ($mygroups as $gid) {
            $groupids[$gid] = true;
            // Collect student members.
            $members = $DB->get_fieldset_select('groups_members', 'userid', 'groupid = :gid', ['gid' => $gid]);
            foreach ($members as $memberid) {
                $studentids[$memberid] = true;
            }
        }
    }

    $t->class_count = count($groupids);
    $t->student_count = count($studentids);

    // If the teacher has no groups assigned, skip - they can't be
    // rolled up meaningfully.
    if ($t->student_count === 0) {
        $t->avg_attendance = null;
        $t->avg_grade = null;
        $t->avg_behavior = null;
    } else {
        $t->avg_attendance = local_meetinghouse_transcript_compute_teacher_student_attendance(
            array_keys($studentids),
            $t->courseids,
            $instmap,
            array_merge(array_keys($groupids), array_filter(array_map(
                [\local_meetinghouse_transcript\transcript_course::class, 'group_for_class'],
                array_keys($groupids)
            )))
        );
        $t->avg_grade = local_meetinghouse_transcript_compute_teacher_student_grade(
            array_keys($studentids),
            $t->courseids
        );
        $t->avg_behavior = local_meetinghouse_transcript_compute_teacher_student_behavior(
            array_keys($studentids),
            $t->courseids,
            $instmap
        );
    }

    // Observations in last 90 days.
    $t->observation_count = $hasobservations ? (int) $DB->count_records_select(
        'block_meetinghouse_admin_observations',
        'teacherid = :tid AND observation_date >= :cutoff',
        ['tid' => $t->userid, 'cutoff' => $ninetydaysago]
    ) : 0;

    // Latest appraisal avg.
    $t->appraisal_avg = null;
    $t->appraisal_period = null;
    if ($recentperiodid > 0) {
        $avgrow = $DB->get_record_sql(
            "SELECT AVG(score) AS avg_score, COUNT(*) AS n
               FROM {block_meetinghouse_admin_appraisal_scores}
              WHERE teacherid = :tid AND periodid = :pid",
            ['tid' => $t->userid, 'pid' => $recentperiodid]
        );
        if ($avgrow && $avgrow->n > 0) {
            $t->appraisal_avg = round((float) $avgrow->avg_score, 2);
            $t->appraisal_period = $recentperiodid;
        }
    }

    $rows[] = $t;
}

// Helper functions.
/**
 * Attendance percentage of the given students over the given courses.
 *
 * @param array $studentids Student user ids
 * @param array $courseids Course ids
 * @param array $instmap Attendance instance ids keyed by course id
 * @param array $groupids The teacher's groups: of a register several classes share, only their marks count
 * @return float|null
 */
function local_meetinghouse_transcript_compute_teacher_student_attendance(
    array $studentids,
    array $courseids,
    array $instmap,
    array $groupids
): ?float {
    global $DB;

    $allinstances = [];
    foreach ($courseids as $cid) {
        foreach ($instmap[$cid] ?? [] as $iid) {
            $allinstances[] = $iid;
        }
    }
    $allinstances = array_unique($allinstances);
    if (empty($allinstances) || empty($studentids)) {
        return null;
    }

    [$usersql, $userparams] = $DB->get_in_or_equal(
        $studentids,
        SQL_PARAMS_NAMED,
        'u'
    );
    [$instsql, $instparams] = $DB->get_in_or_equal(
        $allinstances,
        SQL_PARAMS_NAMED,
        'ca'
    );

    [$groupsql, $groupparams] = $DB->get_in_or_equal(array_merge([0], $groupids), SQL_PARAMS_NAMED, 'tg');
    $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');

    $row = $DB->get_record_sql(
        "SELECT
            SUM(CASE WHEN a.status = 'P' THEN 1
                     WHEN a.status = 'L' THEN 0.5
                     ELSE 0 END) AS attended,
            SUM(CASE WHEN a.status <> 'E' THEN 1 ELSE 0 END) AS denom
           FROM {mhattendance_records} a
          WHERE a.userid {$usersql}
            AND a.instanceid {$instsql}
            AND a.groupid {$groupsql}
            AND {$notholiday}
            AND a.finalized = 1",
        array_merge($userparams, $instparams, $groupparams)
    );

    if (!$row || !$row->denom) {
        return null;
    }
    return round(($row->attended / $row->denom) * 100, 1);
}

/**
 * Average course grade percentage of the given students.
 *
 * @param array $studentids Student user ids
 * @param array $courseids Course ids
 * @return float|null
 */
function local_meetinghouse_transcript_compute_teacher_student_grade(
    array $studentids,
    array $courseids
): ?float {
    global $DB;

    if (empty($studentids) || empty($courseids)) {
        return null;
    }

    [$usersql, $userparams] = $DB->get_in_or_equal(
        $studentids,
        SQL_PARAMS_NAMED,
        'u'
    );
    [$coursql, $courparams] = $DB->get_in_or_equal(
        $courseids,
        SQL_PARAMS_NAMED,
        'c'
    );

    $row = $DB->get_record_sql(
        "SELECT AVG((gg.finalgrade / gi.grademax) * 100) AS avg_pct,
                COUNT(gg.id) AS n
           FROM {grade_grades} gg
           JOIN {grade_items} gi ON gi.id = gg.itemid
          WHERE gi.itemtype = 'course'
            AND gi.grademax > 0
            AND gg.finalgrade IS NOT NULL
            AND gi.courseid {$coursql}
            AND gg.userid {$usersql}",
        array_merge($userparams, $courparams)
    );

    if (!$row || !$row->n) {
        return null;
    }
    return round((float) $row->avg_pct, 1);
}

/**
 * Average behavior score of the given students over the given courses.
 *
 * @param array $studentids Student user ids
 * @param array $courseids Course ids
 * @param array $instmap Attendance instance ids keyed by course id
 * @return float|null
 */
function local_meetinghouse_transcript_compute_teacher_student_behavior(
    array $studentids,
    array $courseids,
    array $instmap
): ?float {
    global $DB;

    $allinstances = [];
    foreach ($courseids as $cid) {
        foreach ($instmap[$cid] ?? [] as $iid) {
            $allinstances[] = $iid;
        }
    }
    $allinstances = array_unique($allinstances);
    if (empty($allinstances) || empty($studentids)) {
        return null;
    }

    $dbman = $DB->get_manager();
    if (!$dbman->table_exists('mhattendance_behaviors')) {
        return null;
    }

    [$usersql, $userparams] = $DB->get_in_or_equal(
        $studentids,
        SQL_PARAMS_NAMED,
        'u'
    );
    [$instsql, $instparams] = $DB->get_in_or_equal(
        $allinstances,
        SQL_PARAMS_NAMED,
        'ca'
    );

    // Per-student deduction, then avg 100-deduction. The register's own
    // calculation, because compounding types do not simply add up; asked only
    // for students with an incident, since most have none.
    $withincidents = array_flip($DB->get_fieldset_sql(
        "SELECT DISTINCT b.userid
           FROM {mhattendance_behaviors} b
          WHERE b.userid {$usersql}
            AND b.instanceid {$instsql}",
        array_merge($userparams, $instparams)
    ));

    $scores = [];
    foreach ($studentids as $uid) {
        $ded = 0.0;
        if (isset($withincidents[$uid])) {
            foreach ($allinstances as $iid) {
                $ded += \mod_mhattendance\api::calculate_behavior_deduction((int) $iid, (int) $uid);
            }
        }
        $scores[] = max(0, 100 - $ded);
    }
    if (empty($scores)) {
        return null;
    }
    return round(array_sum($scores) / count($scores), 1);
}

// Sort.
$sortmap = [
    'name' => fn($a, $b) => strnatcasecmp($a->name, $b->name),
    'classes' => fn($a, $b) => $a->class_count <=> $b->class_count,
    'students' => fn($a, $b) => $a->student_count <=> $b->student_count,
    'attendance' => fn($a, $b) => ($a->avg_attendance ?? -1) <=> ($b->avg_attendance ?? -1),
    'grade' => fn($a, $b) => ($a->avg_grade ?? -1) <=> ($b->avg_grade ?? -1),
    'behavior' => fn($a, $b) => ($a->avg_behavior ?? -1) <=> ($b->avg_behavior ?? -1),
    'appraisal' => fn($a, $b) => ($a->appraisal_avg ?? -1) <=> ($b->appraisal_avg ?? -1),
    'observations' => fn($a, $b) => $a->observation_count <=> $b->observation_count,
];
if (isset($sortmap[$sort])) {
    usort($rows, $sortmap[$sort]);
    if ($dir === 'desc') {
        $rows = array_reverse($rows);
    }
}

// Summary cards.
$teacherswithclasses = count(array_filter(
    $rows,
    fn($r) => $r->class_count > 0
));
$totalstudents = array_sum(array_map(fn($r) => $r->student_count, $rows));
$obs90 = array_sum(array_map(fn($r) => $r->observation_count, $rows));
$noobsteachers = count(array_filter(
    $rows,
    fn($r) => $r->class_count > 0 && $r->observation_count === 0
));

echo html_writer::start_div('row g-2 mb-3');
$cards = [
    ['label' => get_string('teachers', 'local_meetinghouse_transcript'),
     'value' => $teacherswithclasses, 'color' => ''],
    ['label' => get_string('students_total', 'local_meetinghouse_transcript'),
     'value' => $totalstudents, 'color' => ''],
];
if ($hasobservations) {
    $cards[] = ['label' => get_string('observations_90d', 'local_meetinghouse_transcript'),
        'value' => $obs90, 'color' => ''];
    $cards[] = ['label' => get_string('teachers_no_obs', 'local_meetinghouse_transcript'),
        'value' => $noobsteachers,
        'color' => $noobsteachers > 0 ? 'text-warning' : 'text-success'];
}
foreach ($cards as $card) {
    echo html_writer::start_div('col-6 col-md-3');
    echo html_writer::start_div('card');
    echo html_writer::start_div('card-body py-2 px-3');
    echo html_writer::tag('div', $card['label'], ['class' => 'small text-muted']);
    echo html_writer::tag(
        'div',
        $card['value'],
        ['class' => 'h4 mb-0 ' . $card['color']]
    );
    echo html_writer::end_div() . html_writer::end_div() . html_writer::end_div();
}
echo html_writer::end_div();

// Table.
$sortlink = function (string $key, string $label) use ($PAGE, $OUTPUT, $sort, $dir, $scope): string {
    $newdir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $url = new moodle_url(
        $PAGE->url,
        ['sort' => $key, 'dir' => $newdir, 'scope' => $scope]
    );
    $arrow = '';
    if ($sort === $key) {
        $arrow = ' ' . ($dir === 'asc'
            ? $OUTPUT->pix_icon('t/sort_asc', get_string('asc'))
            : $OUTPUT->pix_icon('t/sort_desc', get_string('desc')));
    }
    return html_writer::link(
        $url,
        s($label) . $arrow,
        ['class' => 'text-decoration-none']
    );
};

$table = new html_table();
$table->attributes['class'] = 'table table-striped table-sm';
$table->head = [
    $sortlink('name', get_string('teacher', 'local_meetinghouse_transcript')),
    $sortlink('classes', get_string('classes', 'local_meetinghouse_transcript')),
    $sortlink('students', get_string('students', 'local_meetinghouse_transcript')),
    $sortlink('attendance', get_string('outcomes_attendance', 'local_meetinghouse_transcript')),
    $sortlink('grade', get_string('outcomes_grade', 'local_meetinghouse_transcript')),
    $sortlink('behavior', get_string('outcomes_behavior', 'local_meetinghouse_transcript')),
    $sortlink('observations', get_string('observations_90d', 'local_meetinghouse_transcript')),
    $sortlink('appraisal', get_string('appraisal_avg', 'local_meetinghouse_transcript')),
];

foreach ($rows as $r) {
    if ($r->class_count === 0) {
        continue; // Teachers with no groups - filter out.
    }

    $namecell = html_writer::tag(
        'span',
        s($r->name),
        ['class' => 'fw-semibold']
    );
    if ($r->email) {
        $namecell .= html_writer::tag(
            'div',
            s($r->email),
            ['class' => 'small text-muted']
        );
    }

    $pctcolored = function (?float $v, float $threshold): string {
        if ($v === null) {
            return html_writer::tag('span', '-', ['class' => 'text-muted']);
        }
        $cls = $v < $threshold ? 'text-danger fw-bold' : '';
        return html_writer::tag('span', $v . '%', ['class' => $cls]);
    };

    // Observations - empty is concerning if teacher has classes.
    if (!$hasobservations) {
        $obscell = html_writer::tag('span', '-', ['class' => 'text-muted']);
    } else {
        $obscell = $r->observation_count === 0
            ? html_writer::tag(
                'span',
                '0',
                ['class' => 'text-warning fw-bold']
            )
            : (string) $r->observation_count;
    }

    // Appraisal average - display as raw avg.
    $appraisalcell = $r->appraisal_avg !== null
        ? html_writer::tag('span', $r->appraisal_avg)
        : html_writer::tag('span', '-', ['class' => 'text-muted']);

    $table->data[] = [
        $namecell,
        $r->class_count,
        $r->student_count,
        $pctcolored($r->avg_attendance, 80),
        $pctcolored($r->avg_grade, 60),
        $pctcolored($r->avg_behavior, 90),
        $obscell,
        $appraisalcell,
    ];
}

if (empty($table->data)) {
    echo $OUTPUT->notification(
        get_string('no_teachers_with_classes', 'local_meetinghouse_transcript'),
        'info'
    );
} else {
    echo html_writer::table($table);
    echo html_writer::tag(
        'p',
        get_string('te_note', 'local_meetinghouse_transcript'),
        ['class' => 'small text-muted']
    );
}

echo $OUTPUT->footer();
