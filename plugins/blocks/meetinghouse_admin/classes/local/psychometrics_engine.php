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
use local_meetinghouse_transcript\cohort_analytics;
use local_meetinghouse_transcript\student_status;
use mod_mhcat\item_bank;
use mod_mhcat\strand_profile;

/**
 * Placement against exam results for one cohort.
 *
 * collect() reads everything in a fixed number of queries; build() turns it
 * into figures without touching the database, so the arithmetic can be checked
 * on made-up data. Whoever calls this has already checked that the viewer may
 * see the cohort; nothing outside the cohort's own schemes, classes and members
 * is read.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class psychometrics_engine {
    /** Fewest students behind any correlation, prediction, reliability or trend. */
    public const MIN_STUDENTS = 20;

    /** Fewest students who sat the same exams for their scores to be compared, and in a class for its spread. */
    public const MIN_SET = 5;

    /** Fewest exams a student's trend is drawn through. */
    public const MIN_EXAMS = 3;

    /** Chance finding accepted: 5 in 100. */
    public const ALPHA = 0.05;

    /** Effort check codes of the CAT Quiz that mean the level was not measured. */
    private const NO_EFFORT = ['no_responses', 'few_answers', 'mostly_rapid', 'very_fast'];

    /**
     * The whole analysis of one cohort.
     *
     * @param int $cohortid
     * @return \stdClass see build()
     */
    public static function analyze(int $cohortid): \stdClass {
        return self::build(self::collect($cohortid));
    }

    /**
     * Read what the analysis needs.
     *
     * @param int $cohortid
     * @return \stdClass students, placement, partnames, exams, grades, voided, classes, classnames, attendance, sections
     */
    public static function collect(int $cohortid): \stdClass {
        global $DB;

        $data = (object) ['students' => [], 'placement' => [], 'partnames' => [], 'exams' => [], 'grades' => [], 'voided' => [],
            'classes' => [], 'classnames' => [], 'attendance' => [], 'sections' => [],
            'attendancewarning' => \mod_mhattendance\api::attendance_warning()];

        // A student who left stays in: leaving out those who dropped out would
        // hide the placements that went worst, and a finished cohort is often
        // suspended as a whole. School staff kept in a cohort are not students.
        $namefields = implode(', ', array_map(fn($f) => 'u.' . $f, \core_user\fields::get_name_fields()));
        $users = $DB->get_records_sql(
            "SELECT u.id, u.suspended, $namefields
               FROM {cohort_members} cm
               JOIN {user} u ON u.id = cm.userid
              WHERE cm.cohortid = :cohortid AND u.deleted = 0
                AND NOT EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_tenant_users} tu
                                  JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.tenantid = tu.tenantid
                                 WHERE tu.userid = u.id AND tc.cohortid = cm.cohortid)",
            ['cohortid' => $cohortid]
        );
        if (!$users) {
            return $data;
        }
        $dismissed = student_status::dismissed(array_keys($users), $cohortid);
        foreach ($users as $user) {
            $data->students[(int) $user->id] = (object) [
                'name' => fullname($user),
                'left' => (bool) $user->suspended || isset($dismissed[(int) $user->id]),
            ];
        }

        [$in, $params] = $DB->get_in_or_equal(array_keys($data->students), SQL_PARAMS_NAMED, 'pu');
        self::collect_exams($data, $cohortid, $in, $params);
        self::collect_placement($data, $in, $params);
        self::collect_attendance($data, $cohortid, $in, $params);
        self::collect_sections($data, $cohortid, $in, $params);
        return $data;
    }

    /**
     * A name through the site's filters as plain text; the template and the CSV file each escape for themselves.
     *
     * @param string $name
     * @return string
     */
    private static function plain(string $name): string {
        return format_string($name, true, ['escape' => false]);
    }

    /**
     * The cohort's exams, results and classes. Unreleased results count: the
     * page is for staff, and most results are released only when a level ends.
     * An exam without weight or maximum adds nothing to a total and is left out.
     * So is a result under an academic integrity flag: the zero it counts is a
     * penalty, and the score earned is in doubt, so neither measures the student's
     * English. Only when it was given is kept, for the order of events.
     *
     * @param \stdClass $data filled in place
     * @param int $cohortid
     * @param string $in SQL list of the students
     * @param array $params of $in
     */
    private static function collect_exams(\stdClass $data, int $cohortid, string $in, array $params): void {
        global $DB;

        $rows = $DB->get_recordset_sql(
            "SELECT eg.id, eg.userid, eg.examid, eg.score, eg.flagged, eg.timegraded, e.schemeid, e.name, e.level, e.weight,
                    e.maxscore, e.sortorder
               FROM {local_meetinghouse_transcript_exam_grades} eg
               JOIN {local_meetinghouse_transcript_exams} e ON e.id = eg.examid
               JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = e.schemeid
              WHERE s.cohortid = :cohortid AND e.weight > 0 AND e.maxscore > 0 AND eg.userid $in",
            ['cohortid' => $cohortid] + $params
        );
        $begun = [];
        foreach ($rows as $row) {
            if ((int) $row->flagged === 1) {
                $data->voided[(int) $row->userid][] = (int) $row->timegraded;
                continue;
            }
            $examid = (int) $row->examid;
            $data->exams[$examid] = $data->exams[$examid] ?? (object) [
                'schemeid' => (int) $row->schemeid,
                'name' => trim($row->level . ' ' . $row->name),
                'weight' => (float) $row->weight,
                'sortorder' => (int) $row->sortorder,
            ];
            $data->grades[(int) $row->userid][$examid] = (object) [
                'percent' => 100 * (float) $row->score / (float) $row->maxscore,
                'time' => (int) $row->timegraded,
            ];
            $begun[(int) $row->schemeid] = min($begun[(int) $row->schemeid] ?? PHP_INT_MAX, (int) $row->timegraded);
        }
        $rows->close();
        // In the order sat: levels by when their results began, exams of a level by their place in the scheme.
        uksort($data->exams, function ($a, $b) use ($data, $begun) {
            [$one, $two] = [$data->exams[$a], $data->exams[$b]];
            return [$begun[$one->schemeid], $one->schemeid, $one->sortorder, $a]
                <=> [$begun[$two->schemeid], $two->schemeid, $two->sortorder, $b];
        });

        // A promoted student is in two classes of the cohort. Placement chose the first.
        $rows = $DB->get_recordset_sql(
            "SELECT gm.id, gm.userid, gm.groupid, g.name
               FROM {groups_members} gm
               JOIN {groups} g ON g.id = gm.groupid
              WHERE gm.userid $in
                AND EXISTS (SELECT 1
                              FROM {local_meetinghouse_transcript_exam_scheme_groups} sg
                              JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                             WHERE sg.groupid = g.id AND s.cohortid = :cohortid)
           ORDER BY gm.timeadded, gm.id",
            ['cohortid' => $cohortid] + $params
        );
        foreach ($rows as $row) {
            $data->classnames[(int) $row->groupid] = self::plain($row->name);
            $data->classes[(int) $row->userid] = $data->classes[(int) $row->userid] ?? (int) $row->groupid;
        }
        $rows->close();
    }

    /**
     * Each student's entry sitting of the placement test, chosen as the
     * placement pages choose it: the one staff labeled Entry, else the first.
     * A sitting labeled Exit, or finished after the student's first exam result,
     * came after what it would have to predict.
     *
     * @param \stdClass $data filled in place
     * @param string $in SQL list of the students
     * @param array $params of $in
     */
    private static function collect_placement(\stdClass $data, string $in, array $params): void {
        global $DB;

        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.userid, a.catquizid, a.currenttheta, a.gselevel, a.purpose, a.effortflags, a.timefinished,
                    cq.mintheta, cq.maxtheta, cq.reportceiling
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.status = 'completed' AND a.userid $in
           ORDER BY a.timecreated, a.id",
            $params
        );
        $chosen = [];
        foreach ($rows as $row) {
            $current = $chosen[$row->userid] ?? null;
            if (!$current || ($row->purpose === 'entry' && $current->purpose !== 'entry')) {
                $chosen[$row->userid] = $row;
            }
        }
        $rows->close();

        $attempts = [];
        foreach ($chosen as $userid => $row) {
            $theta = (float) $row->currenttheta;
            $gse = $row->gselevel !== null ? (float) $row->gselevel : \mod_mhcat\api::theta_to_gse($theta);
            $level = cefr_mapper::gse_to_level($gse, $row->reportceiling);
            $results = array_filter(array_merge(
                array_column($data->grades[$userid] ?? [], 'time'),
                $data->voided[$userid] ?? []
            ));
            $bound = strand_profile::bound($theta, (float) $row->mintheta, (float) $row->maxtheta);

            $why = [];
            if (cefr_mapper::is_above($level['label']) || $bound === 'ceiling') {
                $why[] = 'ceiling';
            } else if ($bound === 'floor') {
                $why[] = 'floor';
            }
            $flags = array_map(fn($flag) => strtok($flag, ':'), explode(',', (string) $row->effortflags));
            if (array_intersect(self::NO_EFFORT, $flags)) {
                $why[] = 'effort';
            }
            if ($row->purpose === 'exit' || ($results && (int) $row->timefinished > min($results))) {
                $why[] = 'late';
            }
            $data->placement[(int) $userid] = (object) ['gse' => $gse, 'level' => $level['label'], 'why' => $why,
                'parts' => []];
            $attempts[(int) $row->id] = $row;
        }
        if (!$attempts) {
            return;
        }

        [$in, $params] = $DB->get_in_or_equal(array_keys($attempts), SQL_PARAMS_NAMED, 'pa');
        $params['minanswers'] = strand_profile::MIN_CHECK;
        $rows = $DB->get_records_select(
            'mhcat_attempt_strands',
            "attemptid $in AND answered >= :minanswers AND theta IS NOT NULL AND strand <> ''",
            $params,
            'id',
            'id, attemptid, strand, theta'
        );
        $labels = [];
        foreach ($rows as $row) {
            $attempt = $attempts[$row->attemptid];
            $labels[$attempt->catquizid] = $labels[$attempt->catquizid]
                ?? item_bank::strand_labels((int) $attempt->catquizid);
            $data->partnames[$row->strand] = $data->partnames[$row->strand]
                ?? self::plain($labels[$attempt->catquizid][$row->strand] ?? $row->strand);
            $data->placement[(int) $attempt->userid]->parts[$row->strand] = 50 + 10 * (float) $row->theta;
        }
        // A test of one part has nothing to compare.
        if (count($data->partnames) < 2) {
            $data->partnames = [];
        }
    }

    /**
     * Share of the recorded sessions each student attended, on the registers of
     * the cohort's own classes and its cohort-wide ones, with the attendance
     * activity's own late weight, excused rule and holidays.
     *
     * @param \stdClass $data filled in place
     * @param int $cohortid
     * @param string $in SQL list of the students
     * @param array $params of $in
     */
    private static function collect_attendance(\stdClass $data, int $cohortid, string $in, array $params): void {
        global $DB;

        $registers = cohort_analytics::cohort_register_ids($cohortid);
        if (!$registers) {
            return;
        }
        [$regin, $regparams] = $DB->get_in_or_equal($registers, SQL_PARAMS_NAMED, 'pr');
        // A student of two schools has a class register at the other one; only this cohort's classes count here.
        [$classin, $classparams] = $DB->get_in_or_equal(array_merge([0], array_keys($data->classnames)), SQL_PARAMS_NAMED, 'pc');
        $attended = \mod_mhattendance\api::attended_sql('a');
        $notholiday = \mod_mhattendance\api::not_on_holiday_sql('a');
        $rows = $DB->get_records_sql(
            "SELECT a.userid, SUM($attended) AS attended, COUNT(1) AS sessions
               FROM {mhattendance_records} a
               JOIN {mhattendance} ca ON ca.id = a.instanceid
              WHERE a.userid $in AND a.instanceid $regin AND ca.groupid $classin AND a.status <> 'E' AND $notholiday
           GROUP BY a.userid",
            $params + $regparams + $classparams
        );
        foreach ($rows as $row) {
            $data->attendance[(int) $row->userid] = 100 * (float) $row->attended / (int) $row->sessions;
        }
    }

    /**
     * Each student's percent on the sections of the exams delivered as quizzes,
     * from the exam review cache: the best attempt of each quiz on a course of
     * the cohort's classes, leaving out the papers of an exam whose score is
     * under an academic integrity flag. The quizzes behind a figure are kept, because only
     * students measured on the same ones can be compared.
     *
     * @param \stdClass $data filled in place
     * @param int $cohortid
     * @param string $in SQL list of the students
     * @param array $params of $in
     */
    private static function collect_sections(\stdClass $data, int $cohortid, string $in, array $params): void {
        global $DB;

        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.userid, a.quizid, a.totalscore, a.sectionsjson
               FROM {local_meetinghouse_transcript_examrev_attempt} a
              WHERE a.userid $in
                AND a.courseid IN (SELECT g.courseid
                                     FROM {groups} g
                                     JOIN {local_meetinghouse_transcript_exam_scheme_groups} sg ON sg.groupid = g.id
                                     JOIN {local_meetinghouse_transcript_exam_schemes} s ON s.id = sg.schemeid
                                    WHERE s.cohortid = :cohortid)
                AND NOT EXISTS (SELECT 1
                                  FROM {local_meetinghouse_transcript_exam_grades} eg
                                  JOIN {local_meetinghouse_transcript_exam_sittings} st ON st.examid = eg.examid
                                  JOIN {groups_members} gm ON gm.groupid = st.groupid AND gm.userid = eg.userid
                                  JOIN {course_modules} cm ON cm.id = st.cmid
                                  JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                                 WHERE eg.userid = a.userid AND eg.flagged = 1 AND cm.instance = a.quizid)
           ORDER BY a.id",
            ['cohortid' => $cohortid] + $params
        );
        $best = [];
        foreach ($rows as $row) {
            $current = $best[$row->userid][$row->quizid] ?? null;
            if (!$current || (float) $row->totalscore > (float) $current->totalscore) {
                $best[$row->userid][$row->quizid] = $row;
            }
        }
        $rows->close();
        foreach ($best as $userid => $quizzes) {
            ksort($quizzes);
            $percents = [];
            foreach ($quizzes as $quizid => $row) {
                foreach ((array) json_decode((string) $row->sectionsjson, true) as $name => $section) {
                    if (is_array($section) && !empty($section['max'])) {
                        $percents[$name][$quizid] = 100 * (float) ($section['score'] ?? 0) / (float) $section['max'];
                    }
                }
            }
            foreach ($percents as $name => $values) {
                $data->sections[$name] = $data->sections[$name] ?? (object) ['percent' => [], 'sets' => []];
                $data->sections[$name]->percent[(int) $userid] = array_sum($values) / count($values);
                $data->sections[$name]->sets[(int) $userid] = implode(',', array_keys($values));
            }
        }
    }

    /**
     * Turn the collected data into the figures the page shows.
     *
     * Students are compared only with those who sat exactly the same exams.
     * Exams differ in difficulty and level, so a total from other exams, or one
     * short of a hard paper, would show up as a difference between students.
     *
     * @param \stdClass $data from collect()
     * @return \stdClass coverage, validity, regression, miss, basemiss, parts, agreement, sections, both, sets,
     *     classes, trend, students
     */
    public static function build(\stdClass $data): \stdClass {
        // The placement results that measured something, and every student's exam total and set.
        $gse = [];
        foreach ($data->placement as $userid => $placement) {
            if (!$placement->why) {
                $gse[$userid] = $placement->gse;
            }
        }
        $totals = [];
        $sets = [];
        $contributions = [];
        $series = [];
        foreach ($data->grades as $userid => $grades) {
            $sat = array_intersect_key($data->exams, $grades);
            $weights = array_sum(array_column($sat, 'weight'));
            $set = implode(',', array_keys($sat));
            foreach ($sat as $examid => $exam) {
                $contributions[$set][$userid][$examid] = $grades[$examid]->percent * $exam->weight / $weights;
                $series[$set][$userid][] = $grades[$examid]->percent;
            }
            $sets[$userid] = $set;
            $totals[$userid] = array_sum($contributions[$set][$userid]);
        }
        $sizes = array_count_values($sets);

        $out = new \stdClass();
        $out->sets = self::exam_sets($data, $contributions);
        $out->classes = self::classes($data, $gse);
        $out->trend = self::trend($series);

        // Does placement go with results? Reported from MIN_STUDENTS up.
        $out->validity = self::enough(stats::correlation($gse, $totals, $sets, self::MIN_SET));
        $out->validity->rho = $out->validity->r === null ? null
            : stats::rank_correlation($gse, $totals, $sets, self::MIN_SET);
        $out->validity->sdtested = stats::sd($gse);
        $out->validity->corrected = stats::range_corrected(
            $out->validity->r,
            $out->validity->sdx,
            $out->validity->sdtested
        );
        $out->regression = $out->validity->r === null ? null
            : stats::regression($gse, $totals, $sets, self::MIN_SET);
        $out->miss = $out->basemiss = null;
        if ($out->regression) {
            $size = fn($field) => array_map('abs', array_filter(
                array_column($out->regression->cases, $field),
                fn($v) => $v !== null
            ));
            $out->miss = stats::mean($size('loo'));
            $out->basemiss = stats::mean($size('base'));
        }

        // The parts of the placement test, and the sections of the exams.
        $parts = [];
        foreach (array_keys($data->partnames) as $part) {
            foreach (array_intersect_key($data->placement, $gse) as $userid => $placement) {
                if (isset($placement->parts[$part])) {
                    $parts[$part][$userid] = $placement->parts[$part];
                }
            }
        }
        $out->parts = [];
        foreach ($parts as $part => $values) {
            $out->parts[$part] = self::row($data->partnames[$part], $values, $totals, $sets, $values);
        }
        $out->parts = self::adjusted($out->parts);
        $out->agreement = self::agreement($data->partnames, $parts);
        $out->sections = [];
        foreach ($data->sections as $name => $section) {
            $out->sections[$name] = self::row((string) $name, $gse, $section->percent, $section->sets, $section->percent);
        }
        \core_collator::asort_objects_by_property($out->sections, 'name', \core_collator::SORT_NATURAL);
        $out->sections = self::adjusted($out->sections);

        // Placement and attendance side by side.
        $out->both = stats::two_predictors($gse, $data->attendance, $totals, $sets, self::MIN_SET);
        if ($out->both->n < self::MIN_STUDENTS) {
            $out->both = (object) (['n' => $out->both->n] + array_fill_keys(array_keys((array) $out->both), null));
        }

        $out->students = [];
        foreach ($data->students as $userid => $student) {
            $placement = $data->placement[$userid] ?? null;
            $case = $out->regression->cases[$userid] ?? null;
            $out->students[$userid] = (object) [
                'name' => $student->name,
                'left' => $student->left,
                'classname' => $data->classnames[$data->classes[$userid] ?? 0] ?? '',
                'gse' => $placement->gse ?? null,
                'level' => $placement->level ?? '',
                'why' => $placement->why ?? [],
                'total' => $totals[$userid] ?? null,
                'exams' => count($data->grades[$userid] ?? []),
                'attendance' => $data->attendance[$userid] ?? null,
                'predicted' => $case->predicted ?? null,
                'residual' => $case->residual ?? null,
                't' => $case->t ?? null,
                'p' => $case->p ?? null,
                'peers' => isset($sets[$userid]) ? $sizes[$sets[$userid]] - 1 : 0,
                'sem' => $out->sets[$sets[$userid] ?? '']->sem ?? null,
                'line' => $out->trend->lines[$userid] ?? null,
            ];
        }
        self::judge($out, $data->attendancewarning);

        $count = fn($test) => count(array_filter($out->students, $test));
        $out->coverage = (object) [
            'members' => count($data->students),
            'placement' => count($data->placement),
            'unmeasured' => $count(fn($s) => (bool) $s->why),
            'ceiling' => $count(fn($s) => in_array('ceiling', $s->why, true)),
            'exams' => count($totals),
            'attendance' => count($data->attendance),
            'compared' => $out->validity->n,
            'judged' => $count(fn($s) => $s->p !== null),
            'above' => $count(fn($s) => $s->status === 'above'),
            'below' => $count(fn($s) => $s->status === 'below'),
        ];
        \core_collator::asort_objects_by_property($out->students, 'name', \core_collator::SORT_NATURAL);
        return $out;
    }

    /**
     * Withhold a correlation that rests on too few students. The count stays,
     * so the page can say how many there were.
     *
     * @param \stdClass $figure from stats::correlation()
     * @return \stdClass
     */
    private static function enough(\stdClass $figure): \stdClass {
        if ($figure->n < self::MIN_STUDENTS) {
            $figure->r = $figure->p = $figure->low = $figure->high = $figure->sdx = null;
        }
        return $figure;
    }

    /**
     * One line of a table of correlations.
     *
     * @param string $name
     * @param float[] $x userid => value
     * @param float[] $y userid => value
     * @param array $sets userid => set key
     * @param float[] $described the column the line describes, for its mean and SD
     * @return \stdClass correlation() plus name, rho, mean, sd, described
     */
    private static function row(string $name, array $x, array $y, array $sets, array $described): \stdClass {
        $row = self::enough(stats::correlation($x, $y, $sets, self::MIN_SET));
        $row->name = $name;
        $row->rho = $row->r === null ? null : stats::rank_correlation($x, $y, $sets, self::MIN_SET);
        $row->described = count($described);
        $shown = $row->described >= self::MIN_SET;
        $row->mean = $shown ? stats::mean($described) : null;
        $row->sd = $shown ? stats::sd($described) : null;
        return $row;
    }

    /**
     * Raise the p values of a table for the number of lines looked at.
     *
     * @param \stdClass[] $rows
     * @return \stdClass[]
     */
    private static function adjusted(array $rows): array {
        foreach (stats::holm(array_map(fn($row) => $row->p, $rows)) as $key => $p) {
            $rows[$key]->p = $p;
        }
        return $rows;
    }

    /**
     * How far each pair of parts of the placement test agree. Everyone sat the
     * same kind of test, so there are no exam sets to keep apart.
     *
     * @param string[] $names part => name
     * @param array $parts part => userid => GSE
     * @return \stdClass[] correlation() plus name (the pair)
     */
    private static function agreement(array $names, array $parts): array {
        $pairs = [];
        $codes = array_keys($parts);
        foreach ($codes as $i => $one) {
            foreach (array_slice($codes, $i + 1) as $two) {
                $everyone = array_fill_keys(array_keys($parts[$one]), 1);
                $pair = self::enough(stats::correlation($parts[$one], $parts[$two], $everyone));
                $pair->name = get_string('psych_pair', 'block_meetinghouse_admin', (object) [
                    'one' => $names[$one], 'two' => $names[$two]]);
                $pairs[] = $pair;
            }
        }
        return self::adjusted($pairs);
    }

    /**
     * Each combination of exams some students share, with how repeatable its
     * total is. The parts of the total carry their weights, so alpha and the
     * standard error belong to the total itself.
     *
     * @param \stdClass $data from collect()
     * @param array $contributions set => userid => examid => points added to the total
     * @return \stdClass[] set => names (of the exams), n, mean, sd, alpha, sem
     */
    private static function exam_sets(\stdClass $data, array $contributions): array {
        $sets = [];
        foreach ($contributions as $set => $rows) {
            if (count($rows) < self::MIN_SET) {
                continue;
            }
            $figure = stats::alpha($rows);
            if ($figure->n < self::MIN_STUDENTS) {
                $figure->alpha = $figure->sem = null;
            }
            $figure->mean = stats::mean(array_map('array_sum', $rows));
            $figure->names = array_map(fn($id) => self::plain($data->exams[$id]->name), explode(',', $set));
            $sets[$set] = $figure;
        }
        uasort($sets, fn($a, $b) => $b->n <=> $a->n);
        return $sets;
    }

    /**
     * The classes students started in, lowest placement first, each with how
     * much of its spread it shares with the next one up.
     *
     * @param \stdClass $data from collect()
     * @param float[] $gse userid => GSE
     * @return \stdClass[] name, n, mean, sd, overlap (null for the last class and where a class is too small)
     */
    private static function classes(\stdClass $data, array $gse): array {
        $members = [];
        foreach (array_intersect_key($data->classes, $gse) as $userid => $groupid) {
            $members[$groupid][$userid] = $gse[$userid];
        }
        $classes = [];
        foreach ($members as $groupid => $values) {
            $shown = count($values) >= self::MIN_SET;
            $classes[] = (object) ['name' => $data->classnames[$groupid], 'n' => count($values),
                'mean' => $shown ? stats::mean($values) : null, 'sd' => $shown ? stats::sd($values) : null,
                'overlap' => null];
        }
        // Classes too small to describe go last and take no part in the comparison.
        usort($classes, fn($a, $b) => [$a->mean ?? INF, $a->name] <=> [$b->mean ?? INF, $b->name]);
        foreach ($classes as $i => $class) {
            $next = $classes[$i + 1] ?? null;
            $class->overlap = $next ? stats::overlap($class->mean, $class->sd, $next->mean, $next->sd) : null;
        }
        return $classes;
    }

    /**
     * Each student's direction over the exams, against those who sat the same
     * ones. A student is called gaining or losing only where the change holds
     * after allowing for how many students were looked at.
     *
     * @param array $series set => userid => percents in exam order
     * @return \stdClass stats::trends() plus gaining, losing; each line plus direction ('', gaining, losing)
     */
    private static function trend(array $series): \stdClass {
        $trend = stats::trends($series, self::MIN_SET, self::MIN_EXAMS);
        if ($trend->n < self::MIN_STUDENTS) {
            $trend->lines = [];
        }
        $trend->gaining = $trend->losing = 0;
        foreach (stats::holm(array_map(fn($line) => $line->p, $trend->lines)) as $userid => $p) {
            $line = $trend->lines[$userid];
            $line->direction = '';
            if ($p !== null && $p < self::ALPHA) {
                $line->direction = $line->slope > 0 ? 'gaining' : 'losing';
                $trend->{$line->direction}++;
            }
        }
        return $trend;
    }

    /**
     * Decide what may be said about each student: status, and strong where the
     * gap also holds after allowing for how many students were checked.
     *
     * A gap counts only when it is unusual for this cohort and larger than the
     * exam total's own error of measurement.
     *
     * @param \stdClass $out from build(), students changed in place
     * @param float $attendancewarning attendance percent below which the register warns
     */
    private static function judge(\stdClass $out, float $attendancewarning): void {
        $holm = stats::holm(array_map(fn($s) => $s->p, $out->students));
        foreach ($out->students as $userid => $student) {
            $student->strong = false;
            $student->lowattendance = false;
            if ($student->gse === null) {
                $student->status = 'noplacement';
            } else if ($student->why) {
                $student->status = 'unmeasured';
            } else if ($student->total === null) {
                $student->status = 'noexams';
            } else if ($student->peers + 1 < self::MIN_SET) {
                $student->status = 'nopeers';
            } else if ($student->p === null) {
                $student->status = 'notjudged';
            } else if ($student->p >= self::ALPHA || ($student->sem !== null && abs($student->residual) <= $student->sem)) {
                $student->status = 'expected';
            } else {
                $student->status = $student->residual > 0 ? 'above' : 'below';
                $student->strong = $holm[$userid] < self::ALPHA;
                $student->lowattendance = $student->status === 'below' && $student->attendance !== null
                    && $student->attendance < $attendancewarning;
            }
        }
    }
}
