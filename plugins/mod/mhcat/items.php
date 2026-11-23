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
 * Item pool of one CAT Quiz: import, refresh, edit, response export and parameter upload.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once(__DIR__ . '/locallib.php');

use mod_mhcat\item_bank;

$id       = required_param('id', PARAM_INT);
$action   = optional_param('action', '', PARAM_ALPHA);
$edititem = optional_param('edititem', 0, PARAM_INT);
$strand   = optional_param('strand', '', PARAM_ALPHANUMEXT);

$cm     = get_coursemodule_from_id('mhcat', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
$mhcat  = $DB->get_record('mhcat', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/mhcat:manageitems', $context);

$selfurl = new moodle_url('/mod/mhcat/items.php', ['id' => $cm->id]);
$PAGE->set_url($selfurl);
$PAGE->set_title(get_string('manageitems', 'mhcat'));
$PAGE->set_heading(format_string($course->fullname));

$summarytext = function (stdClass $summary): string {
    return get_string('syncsummary', 'mhcat', (object) [
        'added' => (int) ($summary->added ?? 0),
        'updated' => (int) ($summary->updated ?? 0),
        'skipped' => (int) ($summary->skippedtype ?? 0) + (int) ($summary->skippedhidden ?? 0),
        'total' => (int) ($summary->total ?? 0),
    ]);
};

if ($action === 'import' && confirm_sesskey()) {
    $summary = item_bank::sync($mhcat, false);
    \core\notification::success($summarytext($summary));
    redirect($selfurl);
}

if ($action === 'refresh' && confirm_sesskey()) {
    $summary = item_bank::sync($mhcat, true);
    \core\notification::success($summarytext($summary));
    redirect($selfurl);
}

if ($action === 'exportresponses' && confirm_sesskey()) {
    \mod_mhcat\calibration_export::send($mhcat, \mod_mhcat\viewer_scope::sql($cm, $context, 'a.userid'));
    exit;
}

if ($action === 'delete' && confirm_sesskey()) {
    // A status, not a row delete: see item_bank::STATUS_REMOVED. Restore is the enable action.
    $item = $DB->get_record(
        'mhcat_items',
        ['id' => required_param('itemid', PARAM_INT), 'catquizid' => $mhcat->id],
        '*',
        MUST_EXIST
    );
    $DB->update_record('mhcat_items', (object) ['id' => $item->id, 'status' => item_bank::STATUS_REMOVED,
        'timemodified' => time()]);
    \core\notification::success(get_string('itemdeleted', 'mhcat'));
    redirect($selfurl);
}

if ($action === 'deleteall' && confirm_sesskey()) {
    $count = $DB->count_records('mhcat_items', ['catquizid' => $mhcat->id]);
    $DB->delete_records('mhcat_items', ['catquizid' => $mhcat->id]);
    \core\notification::success(get_string('allitemsdeleted', 'mhcat', $count));
    // A sitting in progress waits for the next import; the engine holds it with a message.
    $held = $DB->count_records('mhcat_attempts', ['catquizid' => $mhcat->id, 'status' => 'inprogress']);
    if ($held) {
        \core\notification::warning(get_string('allitemsdeleted_held', 'mhcat', $held));
    }
    redirect($selfurl);
}

if ($action === 'deleteorphaned' && confirm_sesskey()) {
    $orphans = $DB->get_fieldset_sql(
        'SELECT i.id FROM {mhcat_items} i
      LEFT JOIN {question} q ON q.id = i.questionid
          WHERE i.catquizid = ? AND q.id IS NULL',
        [$mhcat->id]
    );
    if ($orphans) {
        $DB->delete_records_list('mhcat_items', 'id', $orphans);
    }
    \core\notification::success(get_string('orphaneditemsdeleted', 'mhcat', count($orphans)));
    redirect($selfurl);
}

if (($action === 'enable' || $action === 'disable') && confirm_sesskey()) {
    $item = $DB->get_record(
        'mhcat_items',
        ['id' => required_param('itemid', PARAM_INT), 'catquizid' => $mhcat->id],
        '*',
        MUST_EXIST
    );
    $DB->update_record('mhcat_items', (object) ['id' => $item->id, 'status' => $action === 'enable' ? 1 : 0,
        'timemodified' => time()]);
    \core\notification::success(get_string('itemupdated', 'mhcat'));
    redirect(new moodle_url($selfurl, ['strand' => $strand]));
}

if ($action === 'update' && confirm_sesskey()) {
    $item = $DB->get_record(
        'mhcat_items',
        ['id' => required_param('itemid', PARAM_INT), 'catquizid' => $mhcat->id],
        '*',
        MUST_EXIST
    );
    $a = unformat_float(required_param('discrimination', PARAM_RAW_TRIMMED), true);
    $b = unformat_float(required_param('difficulty', PARAM_RAW_TRIMMED), true);
    $c = unformat_float(required_param('guessing', PARAM_RAW_TRIMMED), true);
    if ($a === false || $b === false || $c === false || $a <= 0 || $a > 5 || $b < -6 || $b > 6 || $c < 0 || $c >= 1) {
        \core\notification::error(get_string('err_itemparams', 'mhcat'));
        redirect(new moodle_url($selfurl, ['edititem' => $item->id, 'strand' => $strand], 'item' . $item->id));
    }
    $update = (object) ['id' => $item->id, 'discrimination' => $a, 'difficulty' => $b, 'guessing' => $c,
        'status' => optional_param('status', 0, PARAM_BOOL) ? 1 : 0, 'timemodified' => time()];
    // A hand edit is an upload of one row: Refresh then warns before overwriting it with the tags.
    if (
        abs($a - (float) $item->discrimination) > 0.00005 || abs($b - (float) $item->difficulty) > 0.00005
            || abs($c - (float) $item->guessing) > 0.00005
    ) {
        $update->irtsource = 'upload';
    }
    $DB->update_record('mhcat_items', $update);
    \core\notification::success(get_string('itemupdated', 'mhcat'));
    redirect(new moodle_url($selfurl, ['strand' => $strand], 'item' . $item->id));
}

// The parsed upload waits in the session between preview and confirm, so
// nothing is written until staff have seen what would change.
$uploadform = new \mod_mhcat\form\param_upload_form($selfurl);
if ($action === 'uploadparams' && confirm_sesskey()) {
    // When no file was picked get_data() is empty; the form's own error would need the whole page,
    // so the notice is given the way every other action on this page gives it.
    $content = $uploadform->get_data() ? $uploadform->get_file_content('paramcsv') : false;
    if ($content === false || $content === '') {
        \core\notification::error(get_string('err_nofile', 'mhcat'));
        redirect($selfurl);
    }
    try {
        $rows = item_bank::parse_parameter_csv((string) $content);
    } catch (moodle_exception $e) {
        \core\notification::error($e->getMessage());
        redirect($selfurl);
    }
    $SESSION->mhcat_paramupload[$mhcat->id] = $rows;
    redirect(new moodle_url($selfurl, ['action' => 'previewparams']));
}

if ($action === 'applyparams' && confirm_sesskey()) {
    $rows = $SESSION->mhcat_paramupload[$mhcat->id] ?? null;
    unset($SESSION->mhcat_paramupload[$mhcat->id]);
    if (!$rows) {
        \core\notification::error(get_string('err_nofile', 'mhcat'));
        redirect($selfurl);
    }
    $result = item_bank::apply_parameters($mhcat, $rows, optional_param('allactivities', 0, PARAM_BOOL));
    \core\notification::success(get_string('paramsapplied', 'mhcat', (object) [
        'updated' => (int) $result->updated, 'activities' => (int) $result->activities, 'unmatched' => (int) $result->unmatched]));
    if (!empty($result->skipped)) {
        \core\notification::info(get_string('paramsskipped', 'mhcat', (int) $result->skipped));
    }
    redirect($selfurl);
}

if ($action === 'cancelparams' && confirm_sesskey()) {
    unset($SESSION->mhcat_paramupload[$mhcat->id]);
    redirect($selfurl);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('manageitems', 'mhcat'));

if ($action === 'previewparams' && !empty($SESSION->mhcat_paramupload[$mhcat->id])) {
    $preview = item_bank::preview_parameters($mhcat, $SESSION->mhcat_paramupload[$mhcat->id]);
    echo html_writer::start_div('card mb-4');
    echo html_writer::start_div('card-body');
    echo $OUTPUT->heading(get_string('paramspreview', 'mhcat'), 4);
    echo html_writer::tag('p', get_string('paramspreview_counts', 'mhcat', (object) [
        'matched' => (int) $preview->matched, 'unmatched' => (int) $preview->unmatched, 'changed' => (int) $preview->changed]));
    if (!empty($preview->largest)) {
        $table = new html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [get_string('questionname', 'mhcat'), get_string('oldb', 'mhcat'), get_string('newb', 'mhcat'),
            get_string('change', 'mhcat')];
        foreach ($preview->largest as $l) {
            $l = (array) $l;
            $table->data[] = [s($l['name'] ?? $l[0]), format_float((float) ($l['oldb'] ?? $l[1]), 3),
                format_float((float) ($l['newb'] ?? $l[2]), 3), format_float((float) ($l['delta'] ?? $l[3]), 3)];
        }
        echo html_writer::tag('p', get_string('paramspreview_largest', 'mhcat'), ['class' => 'small text-muted mb-1']);
        echo html_writer::table($table);
    }
    if (!empty($preview->unmatchednames)) {
        echo html_writer::tag('p', get_string(
            'paramspreview_unmatched',
            'mhcat',
            s(implode(', ', array_slice($preview->unmatchednames, 0, 20)))
        ), ['class' => 'small text-muted']);
    }
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $selfurl->out(false)]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'applyparams']);
    echo html_writer::div(html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'allactivities', 'value' => 1,
        'id' => 'mhcat-allactivities', 'class' => 'form-check-input']) .
        html_writer::label(
            get_string('paramsallactivities', 'mhcat'),
            'mhcat-allactivities',
            false,
            ['class' => 'form-check-label']
        ), 'form-check mb-3');
    if ($preview->otheractivities > 0 || $preview->skippedactivities > 0) {
        echo html_writer::tag(
            'p',
            get_string('paramspreview_others', 'mhcat', (object) [
            'others' => (int) $preview->otheractivities, 'skipped' => (int) $preview->skippedactivities]),
            ['class' => 'small text-muted']
        );
    }
    echo html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary me-2',
        'value' => get_string('paramsapply', 'mhcat')]);
    echo html_writer::link(
        new moodle_url($selfurl, ['action' => 'cancelparams', 'sesskey' => sesskey()]),
        get_string('cancel'),
        ['class' => 'btn btn-secondary']
    );
    echo html_writer::end_tag('form');
    echo html_writer::end_div();
    echo html_writer::end_div();
}

$uploaded = item_bank::count_uploaded((int) $mhcat->id);
$refreshconfirm = get_string('refreshparams_confirm', 'mhcat');
if ($uploaded > 0) {
    $refreshconfirm = get_string('refreshparams_confirmupload', 'mhcat', $uploaded) . ' ' . $refreshconfirm;
}
$button = function (string $action, string $label, string $class, ?string $confirm = null) use ($selfurl): string {
    $attrs = ['class' => 'btn btn-sm ' . $class . ' mb-2 me-2'];
    if ($confirm !== null) {
        $attrs += \local_meetinghouse_core\confirm_modal::attributes($confirm);
    }
    return html_writer::link(new moodle_url($selfurl, ['action' => $action, 'sesskey' => sesskey()]), $label, $attrs);
};
echo html_writer::div(
    $button('import', get_string('importfromqbank', 'mhcat'), 'btn-primary') .
    $button('refresh', get_string('refreshparams', 'mhcat'), 'btn-warning', $refreshconfirm) .
    $button('exportresponses', get_string('downloadresponses', 'mhcat'), 'btn-outline-secondary') .
    $button(
        'deleteorphaned',
        get_string('deleteorphaned', 'mhcat'),
        'btn-outline-danger',
        get_string('deleteorphaned_confirm', 'mhcat')
    ) .
    $button('deleteall', get_string('deleteallitems', 'mhcat'), 'btn-danger', get_string('deleteallitems_confirm', 'mhcat')),
    'mb-2'
);

$uploadform->display();

$items = $DB->get_records_sql(
    "SELECT i.*, q.name AS qname, q.qtype
       FROM {mhcat_items} i
  LEFT JOIN {question} q ON q.id = i.questionid
      WHERE i.catquizid = ?
   ORDER BY i.strand, i.gse, i.difficulty, q.name",
    [$mhcat->id]
);

if (!$items) {
    echo $OUTPUT->notification(get_string('noitems', 'mhcat'), 'info');
    echo $OUTPUT->footer();
    exit;
}

$poolmax = item_bank::pool_max_gse($mhcat->reportceiling ?? null);
$labels = item_bank::strand_labels((int) $mhcat->id);
$gseof = fn($item) => \mod_mhcat\irt\item_selector::item_gse($item);

// Summary panel.
$perstrand = [];
$percalib = [];
$persource = [];
$passages = [];
$abovepool = 0;
foreach ($items as $item) {
    if ((int) $item->status === item_bank::STATUS_REMOVED) {
        continue;
    }
    $code = (string) $item->strand;
    $perstrand[$code] = $perstrand[$code] ?? ['all' => 0, 'active' => 0, 'usable' => 0];
    $perstrand[$code]['all']++;
    $over = $poolmax !== null && $gseof($item) > $poolmax;
    if ($over) {
        $abovepool++;
    }
    if ((int) $item->status === 1) {
        $perstrand[$code]['active']++;
        if (!$over) {
            $perstrand[$code]['usable']++;
        }
    }
    $calib = (string) ($item->calibstatus ?? '');
    $percalib[$calib !== '' ? $calib : '-'] = ($percalib[$calib !== '' ? $calib : '-'] ?? 0) + 1;
    $source = (string) ($item->irtsource ?? '');
    $persource[$source !== '' ? $source : '-'] = ($persource[$source !== '' ? $source : '-'] ?? 0) + 1;
    if (!empty($item->passagekey)) {
        $passages[$item->passagekey][] = $item->id;
    }
}
$groups = array_filter($passages, fn($ids) => count($ids) > 1);
$fmtcounts = function (array $counts): string {
    ksort($counts);
    $out = [];
    foreach ($counts as $k => $n) {
        $out[] = s($k) . ': ' . $n;
    }
    return implode(', ', $out);
};

echo html_writer::start_div('card mb-4');
echo html_writer::start_div('card-body');
echo $OUTPUT->heading(get_string('itemsummary', 'mhcat'), 4);
$table = new html_table();
$table->attributes['class'] = 'generaltable w-auto';
$table->head = [get_string('strand', 'mhcat'), get_string('items_all', 'mhcat'), get_string('items_active', 'mhcat'),
    get_string('items_usable', 'mhcat')];
ksort($perstrand);
foreach ($perstrand as $code => $n) {
    $table->data[] = [s(($code !== '' ? $code : '-') . (isset($labels[$code]) ? ' (' . $labels[$code] . ')' : '')),
        $n['all'], $n['active'], $n['usable']];
}
echo html_writer::table($table);
$lines = [
    get_string('summary_total', 'mhcat', count($items)),
    get_string('summary_passages', 'mhcat', (object) ['groups' => count($groups),
        'items' => array_sum(array_map('count', $groups))]),
    get_string('summary_calibration', 'mhcat', $fmtcounts($percalib)),
    get_string('summary_source', 'mhcat', $fmtcounts($persource)),
];
if ($poolmax !== null) {
    $lines[] = get_string('summary_abovepool', 'mhcat', (object) ['count' => $abovepool, 'gse' => format_float($poolmax, 0)]);
}
echo html_writer::alist(array_map('s', $lines), ['class' => 'small mb-0']);
echo html_writer::end_div();
echo html_writer::end_div();

$strandoptions = ['' => get_string('allstrands', 'mhcat')];
foreach (array_keys($perstrand) as $code) {
    if ($code !== '') {
        $strandoptions[$code] = $code . (isset($labels[$code]) ? ' (' . $labels[$code] . ')' : '');
    }
}
$select = new single_select($selfurl, 'strand', $strandoptions, $strand, null);
$select->label = get_string('filterbystrand', 'mhcat');
echo html_writer::div($OUTPUT->render($select), 'mb-3');

$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = [get_string('questionname', 'mhcat'), get_string('strand', 'mhcat'), get_string('col_gse', 'mhcat'),
    get_string('bucket', 'mhcat'), 'a', 'b', 'c', get_string('calibration', 'mhcat'), get_string('passagegroup', 'mhcat'),
    get_string('words', 'mhcat'), get_string('source', 'mhcat'), get_string('pfacility', 'mhcat'),
    get_string('administered', 'mhcat'), get_string('col_status', 'mhcat'), get_string('actions')];
$groupnumber = [];
foreach (array_keys($groups) as $i => $key) {
    $groupnumber[$key] = $i + 1;
}

foreach ($items as $item) {
    if ($strand !== '' && (string) $item->strand !== $strand) {
        continue;
    }
    $over = $poolmax !== null && $gseof($item) > $poolmax;
    $rowparams = ['itemid' => $item->id, 'sesskey' => sesskey(), 'strand' => $strand];
    $name = $item->qname !== null
        ? s(shorten_text($item->qname, 50))
        : html_writer::tag('em', get_string('deletedquestion', 'mhcat'));

    if ($edititem === (int) $item->id) {
        $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $selfurl->out(false),
            'class' => 'd-flex flex-wrap gap-2 align-items-center']);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => 'update']);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'itemid', 'value' => $item->id]);
        $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'strand', 'value' => $strand]);
        foreach (['discrimination' => 'a', 'difficulty' => 'b', 'guessing' => 'c'] as $field => $label) {
            $form .= html_writer::label($label, 'mhcat-' . $field . '-' . $item->id, false, ['class' => 'mb-0']);
            $form .= html_writer::empty_tag('input', ['type' => 'text', 'name' => $field,
                'id' => 'mhcat-' . $field . '-' . $item->id,
                'value' => format_float((float) $item->$field, 4, false), 'size' => 7,
                'class' => 'form-control form-control-sm w-auto']);
        }
        $statusattrs = ['type' => 'checkbox', 'name' => 'status', 'value' => 1, 'id' => 'mhcat-status-' . $item->id,
            'class' => 'form-check-input'];
        if ((int) $item->status === 1) {
            $statusattrs['checked'] = 'checked';
        }
        $form .= html_writer::div(
            html_writer::empty_tag('input', $statusattrs)
            . html_writer::label(
                get_string('itemactive', 'mhcat'),
                'mhcat-status-' . $item->id,
                false,
                ['class' => 'form-check-label']
            ),
            'form-check mb-0'
        );
        $form .= html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-sm btn-primary',
            'value' => get_string('savechanges')]);
        $form .= html_writer::link(
            new moodle_url($selfurl, ['strand' => $strand], 'item' . $item->id),
            get_string('cancel'),
            ['class' => 'btn btn-sm btn-secondary']
        );
        $form .= html_writer::end_tag('form');
        $cell = new html_table_cell($name . html_writer::div($form, 'mt-2'));
        $cell->colspan = 15;
        $row = new html_table_row([$cell]);
        $row->id = 'item' . $item->id;
        $table->data[] = $row;
        continue;
    }

    if ((int) $item->status === item_bank::STATUS_REMOVED) {
        $statusbadge = html_writer::tag('span', get_string('itemremoved', 'mhcat'), ['class' => 'badge bg-dark']);
    } else if ((int) $item->status === 1) {
        $statusbadge = html_writer::tag('span', get_string('itemactive', 'mhcat'), ['class' => 'badge bg-success']);
    } else {
        $statusbadge = html_writer::tag('span', get_string('itemdisabled', 'mhcat'), ['class' => 'badge bg-secondary']);
    }
    if ($over) {
        $statusbadge .= ' ' . html_writer::tag(
            'span',
            get_string('abovepool', 'mhcat'),
            ['class' => 'badge bg-light text-dark border', 'title' => get_string('abovepool_help', 'mhcat')]
        );
    }
    if ((int) $item->status === item_bank::STATUS_REMOVED) {
        $actions = html_writer::link(
            new moodle_url($selfurl, $rowparams + ['action' => 'enable']),
            get_string('restore'),
            ['class' => 'btn btn-sm btn-outline-secondary mb-1']
        );
    } else {
        $actions = html_writer::link(
            new moodle_url($selfurl, ['edititem' => $item->id, 'strand' => $strand], 'item' . $item->id),
            get_string('edit'),
            ['class' => 'btn btn-sm btn-outline-primary me-1 mb-1']
        )
            . html_writer::link(
                new moodle_url($selfurl, $rowparams + ['action' => (int) $item->status === 1 ? 'disable' : 'enable']),
                get_string((int) $item->status === 1 ? 'disable' : 'enable'),
                ['class' => 'btn btn-sm btn-outline-secondary me-1 mb-1']
            )
            . html_writer::link(
                new moodle_url($selfurl, $rowparams + ['action' => 'delete']),
                get_string('delete'),
                ['class' => 'btn btn-sm btn-outline-danger mb-1']
                + \local_meetinghouse_core\confirm_modal::attributes(get_string('deleteitem_confirm', 'mhcat'))
            );
    }
    $pfac = $item->timesadministered > 0 ? format_float($item->timescorrect / $item->timesadministered, 2) : '-';
    $row = new html_table_row([
        $name,
        s((string) $item->strand),
        format_float($gseof($item), 0),
        s((string) ($item->bucket ?? '')),
        format_float((float) $item->discrimination, 2),
        format_float((float) $item->difficulty, 2),
        format_float((float) $item->guessing, 2),
        s((string) ($item->calibstatus ?? '')),
        !empty($item->passagekey) && isset($groupnumber[$item->passagekey])
            ? html_writer::tag(
                'span',
                get_string('passagegroup_n', 'mhcat', $groupnumber[$item->passagekey]),
                ['title' => s($item->passagekey)]
            ) : '',
        (int) ($item->wordcount ?? 0),
        s((string) ($item->irtsource ?? '')),
        $pfac,
        (int) $item->timesadministered,
        $statusbadge,
        $actions,
    ]);
    $row->id = 'item' . $item->id;
    if ($over || (int) $item->status !== 1) {
        $row->attributes['class'] = 'text-muted';
    }
    $table->data[] = $row;
}
echo html_writer::table($table);

echo $OUTPUT->footer();
