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
 * Faculty Performance Appraisal management page.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use block_meetinghouse_admin\local\access;
use block_meetinghouse_admin\local\school;
use local_meetinghouse_transcript\school_scope;

require_login();
require_once($CFG->libdir . '/adminlib.php');

$syscontext = context_system::instance();
$PAGE->set_context($syscontext);
$PAGE->set_url(new moodle_url('/blocks/meetinghouse_admin/appraisal.php'));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('appraisal_title', 'block_meetinghouse_admin'));
$PAGE->set_heading(get_string('appraisal_title', 'block_meetinghouse_admin'));

// A manager of appraisals works on every teacher; anyone else sees only their own.
$isadmin = access::can(access::MANAGEAPPRAISALS);
$datefmt = get_string('strftimedatemonthabbr', 'langconfig');

$action = optional_param('action', '', PARAM_ALPHA);
$periodid = optional_param('periodid', 0, PARAM_INT);
$teacherid = optional_param('teacherid', 0, PARAM_INT);
$tab = optional_param('tab', 'periods', PARAM_ALPHA);
$sort = optional_param('sort', 'lastname', PARAM_ALPHA);
$dir = optional_param('dir', 'asc', PARAM_ALPHA);
$search = optional_param('search', '', PARAM_TEXT);

// Teachers can only see their own.
if (!$isadmin) {
    $tab = 'myappraisal';
    $teacherid = $USER->id;
} else if ($tab !== 'myappraisal') {
    // A manager outside every school has no teachers to appraise; their own
    // appraisal stays theirs to read.
    school::stop_if_no_school();
}

/**
 * Get teachers from a cohort.
 *
 * @param int $cohortid Cohort id
 * @param string $sort Sort column: lastname, firstname or email
 * @param string $dir asc or desc
 * @param string $search Text to match in name or email
 * @return array User records
 */
function block_meetinghouse_admin_get_cohort_teachers(
    int $cohortid,
    string $sort = 'lastname',
    string $dir = 'asc',
    string $search = ''
): array {
    global $DB;
    $dir = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
    $validcols = ['lastname', 'firstname', 'email'];
    if (!in_array($sort, $validcols)) {
        $sort = 'lastname';
    }

    $params = ['cohortid' => $cohortid];
    $where = '';
    if ($search !== '') {
        $where = " AND (LOWER(u.firstname) LIKE :s1 OR LOWER(u.lastname) LIKE :s2 OR LOWER(u.email) LIKE :s3)";
        $params['s1'] = '%' . $DB->sql_like_escape(strtolower($search)) . '%';
        $params['s2'] = $params['s1'];
        $params['s3'] = $params['s1'];
    }

    return $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.email
           FROM {user} u
           JOIN {cohort_members} cm ON cm.userid = u.id
          WHERE cm.cohortid = :cohortid AND u.deleted = 0 AND u.suspended = 0{$where}
       ORDER BY u.{$sort} {$dir}",
        $params
    );
}

/**
 * Get academic year options (current year +/- 3).
 */
function block_meetinghouse_admin_get_academic_years(): array {
    $current = (int) date('Y');
    $years = [];
    for ($y = $current - 3; $y <= $current + 1; $y++) {
        $label = $y . '-' . ($y + 1);
        $years[$label] = $label;
    }
    return $years;
}

// Form handlers (admin only).
if ($isadmin && $action === 'saveperiod' && confirm_sesskey()) {
    $record = new stdClass();
    $record->name = required_param('name', PARAM_TEXT);
    $record->description = optional_param('description', '', PARAM_RAW);
    $record->period_start = strtotime(required_param('period_start', PARAM_TEXT));
    $record->period_end = strtotime(required_param('period_end', PARAM_TEXT));
    $record->scoring_start = strtotime(required_param('scoring_start', PARAM_TEXT));
    $record->scoring_end = strtotime(required_param('scoring_end', PARAM_TEXT));
    $record->status = optional_param('status', 0, PARAM_INT);
    $record->cohortid = optional_param('cohortid', 0, PARAM_INT);
    $record->academic_year = optional_param('academic_year', '', PARAM_TEXT);
    $record->timemodified = time();

    $editid = optional_param('editid', 0, PARAM_INT);
    if (school::is_scoped()) {
        // A school's period is tied to one of its cohorts; a period tied to
        // none is site-wide and stays with site admins.
        $current = $editid ? $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $editid]) : null;
        $problem = '';
        if ($editid && !school::can_read_period($current)) {
            $problem = get_string('appraisal_invalid_period_teacher', 'block_meetinghouse_admin');
        } else if ($editid && !school::can_write_period($current)) {
            $problem = get_string('appraisal_period_siteonly', 'block_meetinghouse_admin');
        } else if (!school_scope::can_see_cohort((int) $record->cohortid)) {
            $problem = get_string('invalidcohort', 'block_meetinghouse_admin');
        }
        if ($problem !== '') {
            \core\notification::error($problem);
            redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']));
        }
    }
    if ($editid) {
        $record->id = $editid;
        $DB->update_record('block_meetinghouse_admin_appraisal_periods', $record);
        \core\notification::success(get_string('appraisal_period_updated', 'block_meetinghouse_admin'));
    } else {
        $record->createdby = $USER->id;
        $record->timecreated = time();
        $DB->insert_record('block_meetinghouse_admin_appraisal_periods', $record);
        \core\notification::success(get_string('appraisal_period_created', 'block_meetinghouse_admin'));
    }
    redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']));
}

if ($isadmin && $action === 'deleteperiod' && confirm_sesskey() && $periodid) {
    if (school::is_scoped()) {
        $current = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
        $problem = '';
        if (!school::can_read_period($current)) {
            $problem = get_string('appraisal_invalid_period_teacher', 'block_meetinghouse_admin');
        } else if (!school::can_write_period($current)) {
            $problem = get_string('appraisal_period_siteonly', 'block_meetinghouse_admin');
        } else {
            // Deleting the period deletes every score in it, so one that a site
            // admin also used for another school's teachers is left to them.
            [$personsql, $params] = school::person_in_sql('x.teacherid', 'dp');
            $params['dppid1'] = $periodid;
            [$personsql2, $params2] = school::person_in_sql('y.teacherid', 'dq');
            $foreign = $DB->record_exists_sql(
                "SELECT 1 FROM {block_meetinghouse_admin_appraisal_scores} x
                  WHERE x.periodid = :dppid1 AND NOT $personsql",
                $params
            )
                || $DB->record_exists_sql(
                    "SELECT 1 FROM {block_meetinghouse_admin_appraisal_feedback} y
                  WHERE y.periodid = :dqpid AND NOT $personsql2",
                    $params2 + ['dqpid' => $periodid]
                );
            if ($foreign) {
                $problem = get_string('appraisal_period_otherschools', 'block_meetinghouse_admin');
            }
        }
        if ($problem !== '') {
            \core\notification::error($problem);
            redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']));
        }
    }
    // Observations are the classroom record, not part of the period's scoring.
    $obscount = $DB->count_records('block_meetinghouse_admin_observations', ['periodid' => $periodid]);
    if ($obscount > 0) {
        \core\notification::error(get_string('appraisal_periodhasobservations', 'block_meetinghouse_admin', $obscount));
        redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']));
    }
    $DB->delete_records('block_meetinghouse_admin_appraisal_scores', ['periodid' => $periodid]);
    $DB->delete_records('block_meetinghouse_admin_appraisal_feedback', ['periodid' => $periodid]);
    $DB->delete_records('block_meetinghouse_admin_observations', ['periodid' => $periodid]);
    $DB->delete_records('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
    \core\notification::success(get_string('appraisal_period_deleted', 'block_meetinghouse_admin'));
    redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']));
}

if ($isadmin && $action === 'savescores' && confirm_sesskey() && $periodid && $teacherid) {
    // The Score tab offers draft and active periods only; a closed one
    // reached by URL or a stale form is refused the same way.
    $period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
    if (school::is_scoped() && !school::can_read_period($period)) {
        \core\notification::error(get_string('appraisal_invalid_period_teacher', 'block_meetinghouse_admin'));
        redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'score']));
    }
    if (!$period || (int) $period->status === 2) {
        \core\notification::error(get_string('appraisal_periodclosed', 'block_meetinghouse_admin'));
        redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
            'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $teacherid,
        ]));
    }
    // The teacher id comes from the form; outside the school it is no teacher at all.
    if (!school::can_see_person($teacherid)) {
        \core\notification::error(get_string('appraisal_invalid_period_teacher', 'block_meetinghouse_admin'));
        redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'score', 'periodid' => $periodid]));
    }
    $structure = \block_meetinghouse_admin\appraisal_kpis::get_structure();
    $now = time();

    foreach ($structure as $objid => $obj) {
        foreach ($obj['kpis'] as $kpiid => $kpi) {
            $key = $objid . '_' . $kpiid;
            $score = optional_param('score_' . $key, -1, PARAM_INT);
            $comment = optional_param('comment_' . $key, '', PARAM_RAW);

            // Score is stored as 0-20 (internal). -1 means not scored.
            if ($score < 0 || $score > 20) {
                continue;
            }

            $existing = $DB->get_record('block_meetinghouse_admin_appraisal_scores', [
                'periodid' => $periodid,
                'teacherid' => $teacherid,
                'scorerid' => $USER->id,
                'kpi_key' => $key,
            ]);

            if ($existing) {
                $existing->score = $score;
                $existing->comment = $comment;
                $existing->timemodified = $now;
                $DB->update_record('block_meetinghouse_admin_appraisal_scores', $existing);
            } else {
                $DB->insert_record('block_meetinghouse_admin_appraisal_scores', (object) [
                    'periodid' => $periodid,
                    'teacherid' => $teacherid,
                    'scorerid' => $USER->id,
                    'kpi_key' => $key,
                    'score' => $score,
                    'comment' => $comment,
                    'timecreated' => $now,
                    'timemodified' => $now,
                ]);
            }
        }
    }

    // Save feedback.
    $additionalfeedback = optional_param('additional_feedback', '', PARAM_RAW);
    $trainingrecommendations = optional_param('training_recommendations', '', PARAM_RAW);
    $privatefeedback = optional_param('private_feedback', '', PARAM_RAW);

    $fbexisting = $DB->get_record('block_meetinghouse_admin_appraisal_feedback', [
        'periodid' => $periodid,
        'teacherid' => $teacherid,
        'scorerid' => $USER->id,
    ]);
    if ($fbexisting) {
        $fbexisting->additional_feedback = $additionalfeedback;
        $fbexisting->training_recommendations = $trainingrecommendations;
        $fbexisting->private_feedback = $privatefeedback;
        $fbexisting->timemodified = $now;
        $DB->update_record('block_meetinghouse_admin_appraisal_feedback', $fbexisting);
    } else {
        $DB->insert_record('block_meetinghouse_admin_appraisal_feedback', (object) [
            'periodid' => $periodid,
            'teacherid' => $teacherid,
            'scorerid' => $USER->id,
            'additional_feedback' => $additionalfeedback,
            'training_recommendations' => $trainingrecommendations,
            'private_feedback' => $privatefeedback,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
    }

    \core\notification::success(get_string('appraisal_scores_saved', 'block_meetinghouse_admin'));
    redirect(new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
        'tab' => 'score',
        'periodid' => $periodid,
        'teacherid' => $teacherid,
    ]));
}

echo $OUTPUT->header();

// Tab navigation.
if ($isadmin) {
    $tabs = [
        new tabobject(
            'periods',
            new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']),
            get_string('appraisal_tab_periods', 'block_meetinghouse_admin')
        ),
        new tabobject(
            'score',
            new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'score']),
            get_string('appraisal_tab_score', 'block_meetinghouse_admin')
        ),
        new tabobject(
            'summary',
            new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'summary']),
            get_string('appraisal_tab_summary', 'block_meetinghouse_admin')
        ),
    ];
    echo $OUTPUT->tabtree($tabs, $tab);
}

// TAB: My Appraisal (teacher self-view, read-only).
if ($tab === 'myappraisal') {
    $mywhere = '';
    $myparams = [];
    if (school::is_scoped()) {
        // Another school's period names stay with that school: a teacher is
        // offered the site-wide periods, their own cohort's, and any that
        // holds an appraisal of them.
        $mywhere = " AND (p.cohortid = 0
                OR EXISTS (SELECT 1 FROM {cohort_members} mcm WHERE mcm.cohortid = p.cohortid AND mcm.userid = :myu1)
                OR EXISTS (SELECT 1 FROM {block_meetinghouse_admin_appraisal_scores} mas
                            WHERE mas.periodid = p.id AND mas.teacherid = :myu2)
                OR EXISTS (SELECT 1 FROM {block_meetinghouse_admin_appraisal_feedback} maf
                            WHERE maf.periodid = p.id AND maf.teacherid = :myu3))";
        $myparams = ['myu1' => $USER->id, 'myu2' => $USER->id, 'myu3' => $USER->id];
    }
    $periods = $DB->get_records_sql(
        "SELECT p.* FROM {block_meetinghouse_admin_appraisal_periods} p
          WHERE p.status IN (1, 2){$mywhere}
       ORDER BY p.period_start DESC",
        $myparams
    );
    echo '<h3>' . get_string('appraisal_my', 'block_meetinghouse_admin') . '</h3>';

    // The sheet is loaded by period id, so an id that is not on the list
    // (a draft, another school's) falls back to the first one offered.
    if ($periodid && !isset($periods[$periodid])) {
        $periodid = 0;
    }
    if (!$periodid && !empty($periods)) {
        $first = reset($periods);
        $periodid = $first->id;
    }
    if (empty($periods)) {
        echo '<p class="text-muted">' . get_string('appraisal_no_active_periods', 'block_meetinghouse_admin') . '</p>';
        echo $OUTPUT->footer();
        exit;
    }

    // Period selector with year grouping.
    echo '<div class="card mb-4"><div class="card-body">';
    echo '<form method="get" class="row g-3 align-items-end">';
    echo '<input type="hidden" name="tab" value="myappraisal">';
    echo '<div class="col-md-6">';
    echo '<label class="form-label fw-bold" for="mh-appraisal-period">' . get_string('appraisal_period', 'block_meetinghouse_admin')
        . '</label>';
    echo '<select name="periodid" id="mh-appraisal-period" class="form-select">';
    foreach ($periods as $p) {
        $sel = ($periodid == $p->id) ? ' selected' : '';
        $yearlabel = !empty($p->academic_year) ? $p->academic_year : userdate($p->period_start, '%Y');
        echo '<option value="' . $p->id . '"' . $sel . '>' . get_string(
            'appraisal_period_option',
            'block_meetinghouse_admin',
            ['name' => s($p->name), 'year' => s($yearlabel)]
        ) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-md-6"><button type="submit" class="btn btn-primary">' . get_string('view') . '</button></div>';
    echo '</form>';
    echo '</div></div>';

    if ($periodid) {
        $merged = \block_meetinghouse_admin\appraisal_kpis::merge($DB->get_records('block_meetinghouse_admin_appraisal_scores', [
            'periodid' => $periodid,
            'teacherid' => $USER->id,
        ]));
        $scoremap = $merged['scores'];
        $commentmap = $merged['comments'];

        if (empty($scoremap)) {
            echo '<div class="alert alert-info">' . get_string('appraisal_no_scores_yet', 'block_meetinghouse_admin') . '</div>';
        } else {
            $structure = \block_meetinghouse_admin\appraisal_kpis::get_structure();
            $calc = \block_meetinghouse_admin\appraisal_kpis::calculate($scoremap);
            $maxscore = \block_meetinghouse_admin\appraisal_kpis::MAX_SCORE;

            $pct = $calc['pct'];
            $color = $pct >= 80 ? 'success' : ($pct >= 60 ? 'warning' : 'danger');
            echo '<div class="card mb-4 border-' . $color . '">';
            echo '<div class="card-body text-center">';
            echo '<h2 class="text-' . $color . '">' . get_string(
                'appraisal_score_outof',
                'block_meetinghouse_admin',
                ['score' => $calc['final'], 'max' => $maxscore]
            ) . '</h2>';
            echo '<h4 class="text-' . $color . '">' . $calc['pct'] . '%</h4>';
            echo '<p class="text-muted">' . get_string('appraisal_overall_score', 'block_meetinghouse_admin')
                . ($merged['scorers'] > 1
                ? ' (' . get_string('appraisal_scorers', 'block_meetinghouse_admin', $merged['scorers']) . ')' : '') . '</p>';
            echo '</div></div>';

            foreach ($structure as $objid => $obj) {
                echo '<div class="card mb-3">';
                echo '<div class="card-header"><strong>' . s($obj['label'])
                    . '</strong> <span class="badge bg-primary">' . $obj['weight'] . '%</span>'
                    . ' <span class="float-end badge bg-secondary">'
                    . ($calc['objectives'][$objid] ?? 0) . '/' . $maxscore . '</span></div>';
                echo '<div class="card-body">';
                foreach ($obj['kpis'] as $kpiid => $kpi) {
                    $key = $objid . '_' . $kpiid;
                    $s = $scoremap[$key] ?? 0;
                    $display = \block_meetinghouse_admin\appraisal_kpis::to_display($s);
                    $c = $commentmap[$key] ?? '';
                    echo '<div class="row mb-2">';
                    echo '<div class="col-md-5"><strong>' . s($kpi['label']) . '</strong></div>';
                    echo '<div class="col-md-3">' . get_string(
                        'appraisal_score_outof',
                        'block_meetinghouse_admin',
                        ['score' => number_format($display, 1), 'max' => $maxscore]
                    ) . '</div>';
                    echo '<div class="col-md-4 text-muted">' . s($c) . '</div>';
                    echo '</div>';
                }
                echo '</div></div>';
            }

            // Feedback, from every scorer.
            $feedback = \block_meetinghouse_admin\appraisal_kpis::merge_feedback(
                $DB->get_records('block_meetinghouse_admin_appraisal_feedback', ['periodid' => $periodid, 'teacherid' => $USER->id])
            );
            if ($feedback && !empty($feedback->additional_feedback)) {
                echo '<div class="card mb-3"><div class="card-body">';
                echo '<h5>' . get_string('appraisal_additional_feedback', 'block_meetinghouse_admin') . '</h5>';
                echo '<p>' . nl2br(s($feedback->additional_feedback)) . '</p>';
                echo '</div></div>';
            }
            if ($feedback && !empty($feedback->training_recommendations)) {
                echo '<div class="card mb-3"><div class="card-body">';
                echo '<h5>' . get_string('appraisal_training_recommendations', 'block_meetinghouse_admin') . '</h5>';
                echo '<p>' . nl2br(s($feedback->training_recommendations)) . '</p>';
                echo '</div></div>';
            }
            if ($feedback && !empty($feedback->private_feedback)) {
                echo '<div class="card mb-3 border-secondary"><div class="card-body">';
                echo '<h5><i class="fa fa-lock" aria-hidden="true"></i> '
                    . get_string('appraisal_private_feedback', 'block_meetinghouse_admin') . '</h5>';
                echo '<p>' . nl2br(s($feedback->private_feedback)) . '</p>';
                echo '</div></div>';
            }
        }
    }
    echo $OUTPUT->footer();
    exit;
}

// Admin-only below.
if (!$isadmin) {
    throw new moodle_exception('accessdenied', 'admin');
}

$allcohorts = school_scope::cohorts();
[$periodsql, $periodparams] = school::period_sql('cohortid');
$academicyears = block_meetinghouse_admin_get_academic_years();
$statuses = [
    0 => get_string('appraisal_status_draft', 'block_meetinghouse_admin'),
    1 => get_string('active', 'block_meetinghouse_admin'),
    2 => get_string('appraisal_status_closed', 'block_meetinghouse_admin'),
];

// TAB: Periods.
if ($tab === 'periods') {
    $editperiod = null;
    $editid = optional_param('edit', 0, PARAM_INT);
    if ($editid) {
        $editperiod = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $editid]);
        if (!school::can_write_period($editperiod)) {
            $editperiod = null;
        }
    }

    echo '<div class="card mb-4"><div class="card-body">';
    echo '<h5>' . get_string($editperiod ? 'appraisal_edit_period' : 'appraisal_create_period', 'block_meetinghouse_admin')
        . '</h5>';
    echo '<form method="post" action="">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="saveperiod">';
    if ($editperiod) {
        echo '<input type="hidden" name="editid" value="' . $editperiod->id . '">';
    }

    echo '<div class="row">';
    echo '<div class="col-md-4 mb-3">';
    echo '<label class="form-label fw-bold" for="mh-period-name">' . get_string('appraisal_field_title', 'block_meetinghouse_admin')
        . '</label>';
    echo '<input type="text" name="name" id="mh-period-name" class="form-control" required value="'
        . s($editperiod->name ?? get_string('appraisal_title', 'block_meetinghouse_admin')) . '">';
    echo '</div>';

    echo '<div class="col-md-4 mb-3">';
    echo '<label class="form-label fw-bold" for="mh-period-cohort">'
        . get_string('appraisal_cohort_source', 'block_meetinghouse_admin') . '</label>';
    echo '<select name="cohortid" id="mh-period-cohort" class="form-select" required>';
    echo '<option value="">' . get_string('appraisal_select_cohort', 'block_meetinghouse_admin') . '</option>';
    foreach ($allcohorts as $c) {
        $sel = (isset($editperiod->cohortid) && $editperiod->cohortid == $c->id) ? ' selected' : '';
        echo '<option value="' . $c->id . '"' . $sel . '>' . get_string('appraisal_cohort_option', 'block_meetinghouse_admin', [
            'name' => format_string($c->name, true, ['context' => $syscontext]),
            'count' => $DB->count_records('cohort_members', ['cohortid' => $c->id]),
        ]) . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-md-2 mb-3">';
    echo '<label class="form-label fw-bold" for="mh-period-year">'
        . get_string('appraisal_academic_year', 'block_meetinghouse_admin') . '</label>';
    echo '<select name="academic_year" id="mh-period-year" class="form-select">';
    foreach ($academicyears as $y) {
        $sel = (isset($editperiod->academic_year) && $editperiod->academic_year === $y) ? ' selected' : '';
        echo '<option value="' . $y . '"' . $sel . '>' . $y . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-md-2 mb-3">';
    echo '<label class="form-label fw-bold" for="mh-period-status">' . get_string('status') . '</label>';
    echo '<select name="status" id="mh-period-status" class="form-select">';
    foreach ($statuses as $val => $label) {
        $sel = (isset($editperiod->status) && (int) $editperiod->status === $val) ? ' selected' : '';
        echo '<option value="' . $val . '"' . $sel . '>' . $label . '</option>';
    }
    echo '</select></div>';
    echo '</div>';

    echo '<div class="mb-3">';
    echo '<label class="form-label fw-bold" for="mh-period-description">' . get_string('description') . '</label>';
    echo '<textarea name="description" id="mh-period-description" class="form-control" rows="2">'
        . s($editperiod->description ?? '') . '</textarea>';
    echo '</div>';

    echo '<div class="row">';
    $datefields = [
        'period_start' => get_string('appraisal_period_starts', 'block_meetinghouse_admin'),
        'period_end' => get_string('appraisal_period_ends', 'block_meetinghouse_admin'),
        'scoring_start' => get_string('appraisal_scoring_starts', 'block_meetinghouse_admin'),
        'scoring_end' => get_string('appraisal_scoring_ends', 'block_meetinghouse_admin'),
    ];
    foreach ($datefields as $field => $label) {
        $val = '';
        if ($editperiod && !empty($editperiod->$field)) {
            $val = date('Y-m-d', $editperiod->$field);
        }
        echo '<div class="col-md-3 mb-3">';
        echo '<label class="form-label fw-bold" for="mh-period-' . $field . '">' . $label . '</label>';
        echo '<input type="date" name="' . $field . '" id="mh-period-' . $field
            . '" class="form-control" required value="' . $val . '">';
        echo '</div>';
    }
    echo '</div>';

    echo '<button type="submit" class="btn btn-primary">'
        . get_string($editperiod ? 'appraisal_update_period_btn' : 'appraisal_create_period_btn', 'block_meetinghouse_admin')
        . '</button>';
    if ($editperiod) {
        echo ' <a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods']))->out(false)
            . '" class="btn btn-secondary">' . get_string('cancel') . '</a>';
    }
    echo '</form>';
    echo '</div></div>';

    // List periods.
    $periods = $DB->get_records_select(
        'block_meetinghouse_admin_appraisal_periods',
        $periodsql,
        $periodparams,
        'academic_year DESC, period_start DESC'
    );
    if ($periods) {
        echo '<table class="table table-striped">';
        echo '<thead><tr><th>' . get_string('appraisal_field_title', 'block_meetinghouse_admin') . '</th>'
            . '<th>' . get_string('appraisal_col_year', 'block_meetinghouse_admin') . '</th>'
            . '<th>' . get_string('cohort', 'cohort') . '</th>'
            . '<th>' . get_string('appraisal_col_period', 'block_meetinghouse_admin') . '</th>'
            . '<th>' . get_string('appraisal_col_scoring_window', 'block_meetinghouse_admin') . '</th>'
            . '<th>' . get_string('status') . '</th>'
            . '<th>' . get_string('actions') . '</th></tr></thead>';
        echo '<tbody>';
        foreach ($periods as $p) {
            $statuslabel = $statuses[$p->status] ?? get_string('appraisal_status_unknown', 'block_meetinghouse_admin');
            $badge = [0 => 'bg-secondary', 1 => 'bg-success', 2 => 'bg-danger'][$p->status] ?? 'bg-secondary';
            $cohortname = '-';
            if (!empty($p->cohortid) && isset($allcohorts[$p->cohortid])) {
                $cohortname = format_string($allcohorts[$p->cohortid]->name, true, ['context' => $syscontext]);
            }
            echo '<tr>';
            echo '<td>' . s($p->name) . '</td>';
            echo '<td>' . s($p->academic_year ?? '-') . '</td>';
            echo '<td>' . $cohortname . '</td>';
            echo '<td>' . get_string('appraisal_date_range', 'block_meetinghouse_admin', [
                'from' => userdate($p->period_start, $datefmt), 'to' => userdate($p->period_end, $datefmt),
            ]) . '</td>';
            echo '<td>' . get_string('appraisal_date_range', 'block_meetinghouse_admin', [
                'from' => userdate($p->scoring_start, $datefmt), 'to' => userdate($p->scoring_end, $datefmt),
            ]) . '</td>';
            echo '<td><span class="badge ' . $badge . '">' . $statuslabel . '</span></td>';
            echo '<td>';
            if (!school::can_write_period($p)) {
                echo '</td>';
                echo '</tr>';
                continue;
            }
            echo '<a href="'
                . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', ['tab' => 'periods', 'edit' => $p->id]))->out(false)
                . '" class="btn btn-sm btn-outline-primary me-1">' . get_string('edit') . '</a>';
            echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                    'action' => 'deleteperiod', 'periodid' => $p->id, 'sesskey' => sesskey(),
                ]))->out(false) . '" class="btn btn-sm btn-outline-danger"'
                . \local_meetinghouse_core\confirm_modal::html(
                    get_string('appraisal_confirm_delete_period', 'block_meetinghouse_admin')
                )
                . '>' . get_string('delete') . '</a>';
            echo '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    } else {
        echo '<p class="text-muted">' . get_string('appraisal_no_periods', 'block_meetinghouse_admin') . '</p>';
    }
}

// TAB: Score Teacher.
if ($tab === 'score') {
    $periods = $DB->get_records_select(
        'block_meetinghouse_admin_appraisal_periods',
        "status IN (0, 1) AND $periodsql",
        $periodparams,
        'academic_year DESC, period_start DESC'
    );

    // Period selector.
    echo '<div class="card mb-4"><div class="card-body">';
    echo '<form method="get" class="row g-3 align-items-end">';
    echo '<input type="hidden" name="tab" value="score">';
    echo '<div class="col-md-5">';
    echo '<label class="form-label fw-bold" for="mh-score-period">' . get_string('appraisal_period', 'block_meetinghouse_admin')
        . '</label>';
    echo '<select name="periodid" id="mh-score-period" class="form-select">';
    echo '<option value="">' . get_string('appraisal_select_period', 'block_meetinghouse_admin') . '</option>';
    foreach ($periods as $p) {
        $sel = ($periodid == $p->id) ? ' selected' : '';
        $optionlabel = empty($p->academic_year) ? s($p->name) : get_string(
            'appraisal_period_option',
            'block_meetinghouse_admin',
            ['name' => s($p->name), 'year' => s($p->academic_year)]
        );
        echo '<option value="' . $p->id . '"' . $sel . '>' . $optionlabel . '</option>';
    }
    echo '</select></div>';

    // Teacher selector - if period selected, show teachers from that cohort.
    if ($periodid) {
        $period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
        if (!school::can_read_period($period)) {
            $period = false;
        }
        if ($period && !empty($period->cohortid)) {
            $teachers = block_meetinghouse_admin_get_cohort_teachers($period->cohortid, $sort, $dir, $search);
        } else {
            // Fallback: all teachers, of the viewer's school when they have one.
            [$teachersql, $teacherparams] = school::and_person('u.id', 'apt');
            $teachers = $DB->get_records_sql(
                "SELECT DISTINCT u.id, u.firstname, u.lastname, u.email
                   FROM {user} u
                   JOIN {role_assignments} ra ON ra.userid = u.id
                   JOIN {role} r ON r.id = ra.roleid
                  WHERE r.shortname IN ('teacher', 'editingteacher', 'pm_teacher')
                    AND u.deleted = 0 AND u.suspended = 0{$teachersql}
               ORDER BY u.lastname, u.firstname",
                $teacherparams
            );
        }

        echo '<div class="col-md-3">';
        echo '<label class="form-label fw-bold" for="mh-score-teacher">'
            . get_string('appraisal_teacher', 'block_meetinghouse_admin') . '</label>';
        echo '<select name="teacherid" id="mh-score-teacher" class="form-select">';
        echo '<option value="">' . get_string('appraisal_select_teacher', 'block_meetinghouse_admin') . '</option>';
        foreach ($teachers as $t) {
            $sel = ($teacherid == $t->id) ? ' selected' : '';
            echo '<option value="' . $t->id . '"' . $sel . '>' . s($t->lastname . ', ' . $t->firstname) . '</option>';
        }
        echo '</select></div>';

        // Search filter.
        echo '<div class="col-md-2">';
        echo '<label class="form-label fw-bold" for="mh-score-search">' . get_string('search') . '</label>';
        echo '<input type="text" name="search" id="mh-score-search" class="form-control" placeholder="'
            . s(get_string('appraisal_filter_placeholder', 'block_meetinghouse_admin')) . '" value="' . s($search) . '">';
        echo '</div>';
    }

    echo '<div class="col-md-2">';
    echo '<button type="submit" class="btn btn-primary">' . get_string('appraisal_load_scorecard', 'block_meetinghouse_admin')
        . '</button>';
    echo '</div>';
    echo '</form>';
    echo '</div></div>';

    // Scoring form.
    if ($periodid && $teacherid) {
        $period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
        $teacher = $DB->get_record('user', ['id' => $teacherid]);
        if (!school::can_read_period($period) || ($teacher && !school::can_see_person((int) $teacher->id))) {
            $period = false;
        }

        if (!$period || !$teacher) {
            echo '<div class="alert alert-danger">' . get_string('appraisal_invalid_period_teacher', 'block_meetinghouse_admin')
                . '</div>';
        } else {
            // Load existing scores.
            $existingscores = $DB->get_records('block_meetinghouse_admin_appraisal_scores', [
                'periodid' => $periodid,
                'teacherid' => $teacherid,
                'scorerid' => $USER->id,
            ]);
            $scoremap = [];
            $commentmap = [];
            foreach ($existingscores as $es) {
                $scoremap[$es->kpi_key] = (int) $es->score;
                $commentmap[$es->kpi_key] = $es->comment;
            }

            $feedback = $DB->get_record('block_meetinghouse_admin_appraisal_feedback', [
                'periodid' => $periodid,
                'teacherid' => $teacherid,
                'scorerid' => $USER->id,
            ]);

            $obscount = $DB->count_records('block_meetinghouse_admin_observations', [
                'periodid' => $periodid,
                'teacherid' => $teacherid,
            ]);

            // Header with prev/next teacher navigation.
            if (!empty($period->cohortid)) {
                $allteachers = block_meetinghouse_admin_get_cohort_teachers($period->cohortid, $sort, $dir, $search);
            } else {
                $allteachers = $teachers ?? [];
            }
            $tids = array_keys($allteachers);
            $curridx = array_search($teacherid, $tids);
            $previd = ($curridx !== false && $curridx > 0) ? $tids[$curridx - 1] : 0;
            $nextid = ($curridx !== false && $curridx < count($tids) - 1) ? $tids[$curridx + 1] : 0;

            echo '<div class="d-flex justify-content-between align-items-center mb-3">';
            echo '<div>';
            if ($previd) {
                echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                    'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $previd,
                    'sort' => $sort, 'dir' => $dir, 'search' => $search,
                ]))->out(false) . '" class="btn btn-sm btn-outline-secondary">&laquo; ' . get_string('previous') . '</a> ';
            }
            echo '</div>';
            echo '<h4 class="mb-0">' . s(fullname($teacher)) . '</h4>';
            echo '<div>';
            if ($nextid) {
                echo ' <a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                    'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $nextid,
                    'sort' => $sort, 'dir' => $dir, 'search' => $search,
                ]))->out(false) . '" class="btn btn-sm btn-outline-secondary">' . get_string('next') . ' &raquo;</a>';
            }
            if (!empty($scoremap)) {
                echo ' <a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal_pdf.php', [
                    'periodid' => $periodid, 'teacherid' => $teacherid,
                ]))->out(false) . '" class="btn btn-sm btn-outline-dark ms-2" target="_blank">'
                    . get_string('appraisal_export_pdf', 'block_meetinghouse_admin') . '</a>';
            }
            echo '</div>';
            echo '</div>';

            // Observations.
            if ($obscount) {
                echo '<div class="alert alert-info py-2">';
                echo '<strong>' . get_string('appraisal_observations_onfile', 'block_meetinghouse_admin', $obscount) . '</strong> ';
                echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
                        'periodid' => $periodid, 'teacherid' => $teacherid,
                    ]))->out(false) . '">' . get_string('appraisal_view_add', 'block_meetinghouse_admin') . '</a>';
                echo '</div>';
            } else {
                echo '<div class="alert alert-warning py-2">';
                echo get_string('appraisal_no_observations', 'block_meetinghouse_admin') . ' <a href="'
                    . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
                        'periodid' => $periodid, 'teacherid' => $teacherid,
                    ]))->out(false) . '">' . get_string('appraisal_add_one', 'block_meetinghouse_admin') . '</a>';
                echo '</div>';
            }

            // Scoring form.
            echo '<form method="post" action="">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="savescores">';
            echo '<input type="hidden" name="periodid" value="' . $periodid . '">';
            echo '<input type="hidden" name="teacherid" value="' . $teacherid . '">';
            echo '<input type="hidden" name="tab" value="score">';

            $structure = \block_meetinghouse_admin\appraisal_kpis::get_structure();
            $scoreoptions = \block_meetinghouse_admin\appraisal_kpis::get_score_options();
            $maxscore = \block_meetinghouse_admin\appraisal_kpis::MAX_SCORE;

            foreach ($structure as $objid => $obj) {
                echo '<div class="card mb-3">';
                echo '<div class="card-header"><strong>' . s($obj['label'])
                    . '</strong> <span class="badge bg-primary">' . $obj['weight'] . '%</span></div>';
                echo '<div class="card-body">';

                foreach ($obj['kpis'] as $kpiid => $kpi) {
                    $key = $objid . '_' . $kpiid;
                    $currentscore = $scoremap[$key] ?? -1;
                    $currentcomment = $commentmap[$key] ?? '';

                    echo '<div class="row mb-3 pb-2 border-bottom">';
                    echo '<div class="col-md-4">';
                    echo '<strong>' . s($kpi['label']) . '</strong>';
                    echo '<br><small class="text-muted">'
                        . get_string('appraisal_kpi_weight', 'block_meetinghouse_admin', $kpi['weight']) . '</small>';
                    echo '</div>';

                    echo '<div class="col-md-4">';
                    echo '<select name="score_' . $key . '" class="form-select form-select-sm" aria-label="'
                        . s($kpi['label']) . '">';
                    echo '<option value="-1">' . get_string('appraisal_not_scored_option', 'block_meetinghouse_admin')
                        . '</option>';
                    foreach ($scoreoptions as $internal => $displabel) {
                        $sel = ($currentscore == $internal) ? ' selected' : '';
                        echo '<option value="' . $internal . '"' . $sel . '>' . get_string(
                            'appraisal_score_outof',
                            'block_meetinghouse_admin',
                            ['score' => $displabel, 'max' => $maxscore]
                        ) . '</option>';
                    }
                    echo '</select>';
                    echo '</div>';

                    echo '<div class="col-md-4">';
                    echo '<input type="text" name="comment_' . $key . '" class="form-control form-control-sm"'
                        . ' placeholder="' . s(get_string('appraisal_comment_optional', 'block_meetinghouse_admin'))
                        . '" value="' . s($currentcomment) . '">';
                    echo '</div>';
                    echo '</div>';
                }

                echo '</div></div>';
            }

            // Additional Feedback.
            echo '<div class="card mb-3 border-info">';
            echo '<div class="card-header bg-info text-white"><strong>'
                . get_string('appraisal_additional_feedback', 'block_meetinghouse_admin') . '</strong></div>';
            echo '<div class="card-body">';
            echo '<textarea name="additional_feedback" class="form-control" rows="4" '
                . 'aria-label="' . s(get_string('appraisal_additional_feedback', 'block_meetinghouse_admin')) . '" '
                . 'placeholder="' . s(get_string('appraisal_additional_feedback_placeholder', 'block_meetinghouse_admin')) . '">'
                . s($feedback->additional_feedback ?? '') . '</textarea>';
            echo '</div></div>';

            // Training Recommendations.
            echo '<div class="card mb-3 border-warning">';
            echo '<div class="card-header bg-warning"><strong>'
                . get_string('appraisal_training_recommendations', 'block_meetinghouse_admin') . '</strong></div>';
            echo '<div class="card-body">';
            echo '<textarea name="training_recommendations" class="form-control" rows="4" '
                . 'aria-label="' . s(get_string('appraisal_training_recommendations', 'block_meetinghouse_admin')) . '" '
                . 'placeholder="' . s(get_string('appraisal_training_placeholder', 'block_meetinghouse_admin')) . '">'
                . s($feedback->training_recommendations ?? '') . '</textarea>';
            echo '</div></div>';

            // Private Feedback (teacher-only, excluded from HR export).
            echo '<div class="card mb-3 border-secondary">';
            echo '<div class="card-header bg-secondary text-white"><strong>'
                . get_string('appraisal_private_feedback', 'block_meetinghouse_admin') . '</strong> '
                . '<span class="badge bg-light text-dark">' . get_string('appraisal_private_badge', 'block_meetinghouse_admin')
                . '</span></div>';
            echo '<div class="card-body">';
            echo '<textarea name="private_feedback" class="form-control" rows="4" '
                . 'aria-label="' . s(get_string('appraisal_private_feedback', 'block_meetinghouse_admin')) . '" '
                . 'placeholder="' . s(get_string('appraisal_private_placeholder', 'block_meetinghouse_admin')) . '">'
                . s($feedback->private_feedback ?? '') . '</textarea>';
            echo '</div></div>';

            // Current totals.
            if (!empty($scoremap)) {
                $calc = \block_meetinghouse_admin\appraisal_kpis::calculate($scoremap);
                echo '<div class="card mb-3 border-success">';
                echo '<div class="card-body">';
                echo '<h5>' . get_string(
                    'appraisal_current_score',
                    'block_meetinghouse_admin',
                    ['final' => $calc['final'], 'max' => $maxscore, 'pct' => $calc['pct']]
                ) . '</h5>';
                echo '<div class="row">';
                foreach ($structure as $objid => $obj) {
                    $objscore = $calc['objectives'][$objid] ?? 0;
                    echo '<div class="col-md-4 mb-2">';
                    echo '<small>' . get_string('appraisal_objective_score', 'block_meetinghouse_admin', [
                        'label' => s($obj['label']), 'score' => $objscore, 'max' => $maxscore, 'weight' => $obj['weight'],
                    ]) . '</small>';
                    echo '</div>';
                }
                echo '</div>';
                echo '</div></div>';
            }

            echo '<button type="submit" class="btn btn-success btn-lg">'
                . get_string('appraisal_save_scores', 'block_meetinghouse_admin') . '</button>';
            echo '</form>';
        }
    }
}

// TAB: Summary Report.
if ($tab === 'summary') {
    $periods = $DB->get_records_select(
        'block_meetinghouse_admin_appraisal_periods',
        $periodsql,
        $periodparams,
        'academic_year DESC, period_start DESC'
    );

    // Year filter.
    $yearfilter = optional_param('year', '', PARAM_TEXT);
    $allyears = [];
    foreach ($periods as $p) {
        if (!empty($p->academic_year)) {
            $allyears[$p->academic_year] = $p->academic_year;
        }
    }

    if (!$periodid && !empty($periods)) {
        $first = reset($periods);
        $periodid = $first->id;
    }

    echo '<div class="card mb-4"><div class="card-body">';
    echo '<form method="get" class="row g-3 align-items-end">';
    echo '<input type="hidden" name="tab" value="summary">';

    // Year filter.
    if (!empty($allyears)) {
        echo '<div class="col-md-3">';
        echo '<label class="form-label fw-bold" for="mh-summary-year">'
            . get_string('appraisal_academic_year', 'block_meetinghouse_admin') . '</label>';
        echo '<select name="year" id="mh-summary-year" class="form-select">';
        echo '<option value="">' . get_string('appraisal_all_years', 'block_meetinghouse_admin') . '</option>';
        foreach ($allyears as $y) {
            $sel = ($yearfilter === $y) ? ' selected' : '';
            echo '<option value="' . s($y) . '"' . $sel . '>' . s($y) . '</option>';
        }
        echo '</select></div>';
    }

    echo '<div class="col-md-5">';
    echo '<label class="form-label fw-bold" for="mh-summary-period">' . get_string('appraisal_period', 'block_meetinghouse_admin')
        . '</label>';
    echo '<select name="periodid" id="mh-summary-period" class="form-select">';
    foreach ($periods as $p) {
        if ($yearfilter && $p->academic_year !== $yearfilter) {
            continue;
        }
        $sel = ($periodid == $p->id) ? ' selected' : '';
        $optionlabel = empty($p->academic_year) ? s($p->name) : get_string(
            'appraisal_period_option',
            'block_meetinghouse_admin',
            ['name' => s($p->name), 'year' => s($p->academic_year)]
        );
        echo '<option value="' . $p->id . '"' . $sel . '>' . $optionlabel . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-md-4"><button type="submit" class="btn btn-primary">' . get_string('view') . '</button></div>';
    echo '</form>';
    echo '</div></div>';

    if ($periodid) {
        $period = $DB->get_record('block_meetinghouse_admin_appraisal_periods', ['id' => $periodid]);
        $allscores = $DB->get_records('block_meetinghouse_admin_appraisal_scores', ['periodid' => $periodid]);
        if (school::is_scoped() && !school::can_read_period($period)) {
            $period = false;
            $allscores = [];
        }
        $rowsbyteacher = [];
        foreach ($allscores as $s) {
            $rowsbyteacher[$s->teacherid][] = $s;
        }
        $byteacher = [];
        $scorersbyteacher = [];
        foreach ($rowsbyteacher as $tid => $rows) {
            $merged = \block_meetinghouse_admin\appraisal_kpis::merge($rows);
            $byteacher[$tid] = $merged['scores'];
            $scorersbyteacher[$tid] = $merged['scorers'];
        }

        $maxscore = \block_meetinghouse_admin\appraisal_kpis::MAX_SCORE;

        // If cohort set, also show unscored teachers.
        if (!empty($period->cohortid)) {
            $cohortteachers = block_meetinghouse_admin_get_cohort_teachers($period->cohortid, $sort, $dir, $search);
            foreach ($cohortteachers as $ct) {
                if (!isset($byteacher[$ct->id])) {
                    $byteacher[$ct->id] = [];
                }
            }
        }

        // A site-wide period holds every school's scores; a school sees its own teachers' only.
        if (school::is_scoped() && $byteacher) {
            $byteacher = array_intersect_key($byteacher, array_flip(school::filter_people(array_keys($byteacher))));
        }

        if (empty($byteacher)) {
            echo '<p class="text-muted">' . get_string('appraisal_no_teachers', 'block_meetinghouse_admin') . '</p>';
        } else {
            $obscounts = $DB->get_records_sql(
                "SELECT teacherid, COUNT(*) AS cnt FROM {block_meetinghouse_admin_observations} "
                    . "WHERE periodid = :pid GROUP BY teacherid",
                ['pid' => $periodid]
            );

            // Sortable headers.
            $baseurl = new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                'tab' => 'summary', 'periodid' => $periodid, 'year' => $yearfilter,
            ]);

            // Search.
            echo '<form method="get" class="mb-3">';
            echo '<input type="hidden" name="tab" value="summary">';
            echo '<input type="hidden" name="periodid" value="' . $periodid . '">';
            echo '<input type="hidden" name="year" value="' . s($yearfilter) . '">';
            echo '<div class="input-group" style="max-width:300px">';
            echo '<input type="text" name="search" class="form-control form-control-sm" placeholder="'
                . s(get_string('appraisal_search_teachers', 'block_meetinghouse_admin')) . '" aria-label="'
                . s(get_string('appraisal_search_teachers', 'block_meetinghouse_admin')) . '" value="' . s($search) . '">';
            echo '<button type="submit" class="btn btn-sm btn-outline-secondary">' . get_string('filter') . '</button>';
            if ($search) {
                echo '<a href="' . $baseurl->out(false) . '" class="btn btn-sm btn-outline-danger">' . get_string('clear') . '</a>';
            }
            echo '</div></form>';

            echo '<table class="table table-striped">';
            echo '<thead><tr>';

            // Sortable name column.
            $nameorder = ($sort === 'lastname' && $dir === 'asc') ? 'desc' : 'asc';
            $nameurl = new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                'tab' => 'summary', 'periodid' => $periodid, 'year' => $yearfilter,
                'sort' => 'lastname', 'dir' => $nameorder, 'search' => $search,
            ]);
            $namearrow = ($sort === 'lastname') ? ($dir === 'asc' ? ' &uarr;' : ' &darr;') : '';
            echo '<th><a href="' . $nameurl->out(false) . '" class="text-dark text-decoration-none">'
                . get_string('appraisal_teacher', 'block_meetinghouse_admin') . $namearrow . '</a></th>';
            echo '<th>' . get_string('appraisal_col_final', 'block_meetinghouse_admin') . '</th>'
                . '<th>' . get_string('appraisal_col_pct', 'block_meetinghouse_admin') . '</th>'
                . '<th>' . get_string('appraisal_col_observations', 'block_meetinghouse_admin') . '</th>'
                . '<th>' . get_string('actions') . '</th></tr></thead>';
            echo '<tbody>';

            $teacherids = array_keys($byteacher);
            $teacherrecords = $DB->get_records_list('user', 'id', $teacherids);

            // Sort.
            $sortedids = $teacherids;
            usort($sortedids, function ($a, $b) use ($teacherrecords, $byteacher, $sort, $dir) {
                $ua = $teacherrecords[$a] ?? null;
                $ub = $teacherrecords[$b] ?? null;
                if (!$ua || !$ub) {
                    return 0;
                }
                $cmp = strcasecmp($ua->lastname, $ub->lastname);
                return ($dir === 'desc') ? -$cmp : $cmp;
            });

            // Filter by search.
            if ($search) {
                $searchlower = strtolower($search);
                $sortedids = array_filter($sortedids, function ($tid) use ($teacherrecords, $searchlower) {
                    $u = $teacherrecords[$tid] ?? null;
                    if (!$u) {
                        return false;
                    }
                    return str_contains(strtolower($u->firstname), $searchlower)
                        || str_contains(strtolower($u->lastname), $searchlower)
                        || str_contains(strtolower($u->email), $searchlower);
                });
            }

            foreach ($sortedids as $tid) {
                $teacher = $teacherrecords[$tid] ?? null;
                if (!$teacher) {
                    continue;
                }

                $scores = $byteacher[$tid];
                $obscount = isset($obscounts[$tid]) ? $obscounts[$tid]->cnt : 0;

                if (empty($scores)) {
                    echo '<tr>';
                    echo '<td>' . s(fullname($teacher)) . '</td>';
                    echo '<td class="text-muted">' . get_string('appraisal_not_scored', 'block_meetinghouse_admin') . '</td>';
                    echo '<td class="text-muted">-</td>';
                    echo '<td>' . $obscount . '</td>';
                    echo '<td>';
                    echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                            'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $tid,
                        ]))->out(false) . '" class="btn btn-sm btn-outline-primary">'
                            . get_string('appraisal_score_btn', 'block_meetinghouse_admin') . '</a>';
                    echo '</td></tr>';
                    continue;
                }

                $calc = \block_meetinghouse_admin\appraisal_kpis::calculate($scores);
                $pct = $calc['pct'];
                $color = $pct >= 80 ? 'text-success' : ($pct >= 60 ? 'text-warning' : 'text-danger');

                echo '<tr>';
                echo '<td>' . s(fullname($teacher)) . '</td>';
                echo '<td class="' . $color . ' fw-bold">' . get_string(
                    'appraisal_score_outof',
                    'block_meetinghouse_admin',
                    ['score' => $calc['final'], 'max' => $maxscore]
                )
                    . (($scorersbyteacher[$tid] ?? 1) > 1 ? ' <small class="text-muted fw-normal">('
                        . get_string('appraisal_scorers', 'block_meetinghouse_admin', $scorersbyteacher[$tid]) . ')</small>' : '')
                    . '</td>';
                echo '<td class="' . $color . ' fw-bold">' . $calc['pct'] . '%</td>';
                echo '<td>' . $obscount . '</td>';
                echo '<td>';
                echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal.php', [
                        'tab' => 'score', 'periodid' => $periodid, 'teacherid' => $tid,
                    ]))->out(false) . '" class="btn btn-sm btn-outline-primary me-1">' . get_string('edit') . '</a>';
                echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/observation.php', [
                        'periodid' => $periodid, 'teacherid' => $tid,
                    ]))->out(false) . '" class="btn btn-sm btn-outline-secondary me-1">'
                    . get_string('appraisal_col_observations', 'block_meetinghouse_admin') . '</a>';
                echo '<a href="' . (new moodle_url('/blocks/meetinghouse_admin/appraisal_pdf.php', [
                        'periodid' => $periodid, 'teacherid' => $tid,
                    ]))->out(false) . '" class="btn btn-sm btn-outline-dark" target="_blank">'
                        . get_string('appraisal_pdf_btn', 'block_meetinghouse_admin') . '</a>';
                echo '</td></tr>';
            }

            echo '</tbody></table>';
        }
    }
}

echo $OUTPUT->footer();
