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
 * Cohort comparison.
 *
 * User picks 2 or more cohorts and sees side-by-side
 * metrics across all of them in a single view. PM-only.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\school_scope;

require_login();
$syscontext = context_system::instance();

if (!is_siteadmin() && !has_capability('local/meetinghouse_transcript:manage', $syscontext)) {
    throw new \moodle_exception(
        'nopermissions',
        'error',
        '',
        get_string('nopermission_view_cohort_comparison', 'local_meetinghouse_transcript')
    );
}

$selected = optional_param_array('cohortids', [], PARAM_INT);

$PAGE->set_url('/local/meetinghouse_transcript/cohort_comparison.php');
$PAGE->set_context($syscontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('cohort_comparison', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('cohort_comparison', 'local_meetinghouse_transcript'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('cohort_comparison', 'local_meetinghouse_transcript'));

$allcohorts = school_scope::cohorts('id, name');

if (empty($allcohorts)) {
    echo $OUTPUT->notification(
        school_scope::is_empty()
            ? school_scope::empty_notice()
        : get_string('no_cohorts_found', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Selection form.
echo html_writer::start_tag('form', [
    'method' => 'get',
    'action' => $PAGE->url->out_omit_querystring(),
    'class' => 'mb-4',
]);
echo html_writer::tag(
    'p',
    get_string('cc_pick_instruction', 'local_meetinghouse_transcript'),
    ['class' => 'small text-muted mb-2']
);

echo html_writer::start_div('row g-2 mb-2');
foreach ($allcohorts as $c) {
    $checked = in_array($c->id, $selected) ? ['checked' => 'checked'] : [];
    echo html_writer::start_div('col-md-4 col-lg-3');
    echo html_writer::start_div('form-check');
    echo html_writer::empty_tag('input', array_merge([
        'type' => 'checkbox', 'name' => 'cohortids[]',
        'value' => $c->id, 'id' => 'cc-' . $c->id,
        'class' => 'form-check-input',
    ], $checked));
    echo html_writer::tag(
        'label',
        format_string($c->name),
        ['for' => 'cc-' . $c->id, 'class' => 'form-check-label small']
    );
    echo html_writer::end_div();
    echo html_writer::end_div();
}
echo html_writer::end_div();

echo html_writer::tag(
    'button',
    get_string('cc_compare', 'local_meetinghouse_transcript'),
    ['type' => 'submit', 'class' => 'btn btn-primary btn-sm']
);
echo html_writer::end_tag('form');

if (count($selected) < 2) {
    echo html_writer::tag(
        'p',
        get_string('cc_need_two', 'local_meetinghouse_transcript'),
        ['class' => 'text-muted']
    );
    echo $OUTPUT->footer();
    exit;
}

// Compute rollups.
$rollups = [];
foreach ($selected as $cid) {
    if (!isset($allcohorts[$cid])) {
        continue;
    }
    $rollups[$cid] = \local_meetinghouse_transcript\cohort_analytics::compute_cohort_rollup($cid);
}

if (count($rollups) < 2) {
    echo $OUTPUT->notification(
        get_string('cc_need_two', 'local_meetinghouse_transcript'),
        'info'
    );
    echo $OUTPUT->footer();
    exit;
}

// Side-by-side table.
// Transposed so metrics are rows and cohorts are columns.
$fmtpct = function (?float $v, ?float $threshold = null): string {
    if ($v === null) {
        return html_writer::tag('span', '-', ['class' => 'text-muted']);
    }
    $cls = ($threshold !== null && $v < $threshold) ? 'text-danger fw-bold' : '';
    return html_writer::tag('span', $v . '%', ['class' => $cls]);
};

// Identify best/worst across row for visual highlighting.
$highlightextremes = function (array $values, string $better): array {
    // Returns [bestidx, worstidx] for highlighting.
    $nonnull = array_filter($values, fn($v) => $v !== null);
    if (count($nonnull) < 2) {
        return [null, null];
    }
    if ($better === 'high') {
        return [
            array_search(max($nonnull), $values, true),
            array_search(min($nonnull), $values, true),
        ];
    }
    return [
        array_search(min($nonnull), $values, true),
        array_search(max($nonnull), $values, true),
    ];
};

$cohortids = array_keys($rollups);
$rollupslist = array_values($rollups);
$n = count($rollupslist);

$table = new html_table();
$table->attributes['class'] = 'table table-bordered';
$headerrow = [get_string('metric', 'local_meetinghouse_transcript')];
foreach ($rollupslist as $r) {
    // The rollup already cleans the name; cleaning again costs nothing and
    // keeps this header safe if the rollup ever hands over the stored value.
    $label = format_string($r->cohortname);
    if ($r->is_running) {
        $label .= ' ' . html_writer::tag(
            'span',
            get_string('outcomes_running', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-success']
        );
    }
    $headerrow[] = $label;
}
$table->head = $headerrow;

// Helper: build a data row with green/red highlighting for best/worst.
$buildrow = function (
    string $label,
    array $values,
    callable $formatter,
    string $better = 'high'
) use ($highlightextremes): array {
    [$bestidx, $worstidx] = $highlightextremes($values, $better);
    $cells = [$label];
    foreach ($values as $idx => $v) {
        $formatted = $formatter($v);
        if ($idx === $bestidx) {
            $cells[] = html_writer::tag(
                'span',
                $formatted,
                ['class' => 'bg-success-subtle px-1 rounded']
            );
        } else if ($idx === $worstidx) {
            $cells[] = html_writer::tag(
                'span',
                $formatted,
                ['class' => 'bg-danger-subtle px-1 rounded']
            );
        } else {
            $cells[] = $formatted;
        }
    }
    return $cells;
};

// Students.
$table->data[] = $buildrow(
    get_string('students', 'local_meetinghouse_transcript'),
    array_map(fn($r) => $r->student_count, $rollupslist),
    fn($v) => (string) $v,
    'high'
);

// Date range.
$table->data[] = array_merge(
    [get_string('outcomes_start', 'local_meetinghouse_transcript')],
    array_map(
        fn($r) => $r->start_date
        ? userdate($r->start_date, get_string('strftimedatefullshort', 'langconfig'))
        : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $rollupslist
    )
);
$table->data[] = array_merge(
    [get_string('outcomes_end', 'local_meetinghouse_transcript')],
    array_map(
        fn($r) => $r->end_date
        ? userdate($r->end_date, get_string('strftimedatefullshort', 'langconfig'))
        : html_writer::tag('span', '-', ['class' => 'text-muted']),
        $rollupslist
    )
);

// Attendance.
$table->data[] = $buildrow(
    get_string('outcomes_attendance', 'local_meetinghouse_transcript'),
    array_map(fn($r) => $r->avg_attendance, $rollupslist),
    fn($v) => $v === null
        ? html_writer::tag('span', '-', ['class' => 'text-muted'])
        : $v . '%',
    'high'
);

// Grade.
$table->data[] = $buildrow(
    get_string('outcomes_grade', 'local_meetinghouse_transcript'),
    array_map(fn($r) => $r->avg_grade, $rollupslist),
    fn($v) => $v === null
        ? html_writer::tag('span', '-', ['class' => 'text-muted'])
        : $v . '%',
    'high'
);

// Behavior.
$table->data[] = $buildrow(
    get_string('outcomes_behavior', 'local_meetinghouse_transcript'),
    array_map(fn($r) => $r->avg_behavior, $rollupslist),
    fn($v) => $v === null
        ? html_writer::tag('span', '-', ['class' => 'text-muted'])
        : $v,
    'high'
);

// At-risk - lower is better.
$table->data[] = $buildrow(
    get_string('outcomes_at_risk', 'local_meetinghouse_transcript'),
    array_map(fn($r) => (int) $r->at_risk_count, $rollupslist),
    fn($v) => (string) $v,
    'low'
);

// Running flag.
$table->data[] = array_merge(
    [get_string('cc_status', 'local_meetinghouse_transcript')],
    array_map(
        fn($r) => $r->is_running
        ? html_writer::tag(
            'span',
            get_string('outcomes_running', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-success']
        )
        : html_writer::tag(
            'span',
            get_string('cp_status_completed', 'local_meetinghouse_transcript'),
            ['class' => 'badge text-bg-secondary']
        ),
        $rollupslist
    )
);

echo html_writer::table($table);

echo html_writer::tag(
    'p',
    get_string('cc_legend', 'local_meetinghouse_transcript'),
    ['class' => 'small text-muted']
);

echo $OUTPUT->footer();
