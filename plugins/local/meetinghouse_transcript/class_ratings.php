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
 * Class ratings and notes: a teacher rates each student of a class they teach.
 *
 * URL: /local/meetinghouse_transcript/class_ratings.php[?groupid=N]
 *
 * Without a class, the classes the viewer teaches. A teacher of the class
 * changes their own column and reads the others; the office reads all of them.
 * Nobody else gets the page, a student least of all.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\class_rating_request;
use local_meetinghouse_transcript\class_ratings;
use local_meetinghouse_transcript\school_scope;

require_login(null, false);
if (isguestuser()) {
    throw new moodle_exception('noguest');
}

$groupid = optional_param('groupid', 0, PARAM_INT);

$component = 'local_meetinghouse_transcript';
$context = context_system::instance();
$indexurl = new moodle_url('/local/meetinghouse_transcript/class_ratings.php');
$baseurl = new moodle_url($indexurl, $groupid ? ['groupid' => $groupid] : []);
$office = has_capability(class_ratings::MANAGE, $context);
$myid = (int) $USER->id;

$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('crate_title', $component));
$PAGE->set_heading(get_string('crate_title', $component));

$data = [
    'indexurl' => $indexurl->out(false),
    'requestsurl' => $office ? (new moodle_url('/local/meetinghouse_transcript/class_rating_requests.php'))->out(false) : '',
];

if (!$groupid) {
    $requested = array_flip(array_column(class_rating_request::open_for_teacher($myid), 'groupid'));
    $classes = class_ratings::my_classes($myid);
    $data['index'] = [
        'hasclasses' => (bool) $classes,
        'notice' => school_scope::is_empty() ? school_scope::empty_notice() : get_string('crate_noclasses', $component),
        'classes' => array_values(array_map(static fn($class) => [
            'name' => format_string($class->name),
            'course' => format_string($class->course),
            'url' => (new moodle_url($indexurl, ['groupid' => (int) $class->id]))->out(false),
            'requested' => isset($requested[$class->id]),
        ], $classes)),
    ];
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_meetinghouse_transcript/class_ratings', $data);
    echo $OUTPUT->footer();
    die();
}

// Another school's class is refused like one that does not exist.
$class = class_ratings::find($groupid);
$teachers = $class ? class_ratings::teachers([$groupid])[$groupid] ?? [] : [];
$teaches = isset($teachers[$myid]);
if (!$class || (!$teaches && !($office && school_scope::can_see_group($groupid)))) {
    throw new moodle_exception('crate_err_noclass', $component, $indexurl);
}
$students = class_ratings::students($class);

if ($teaches && data_submitted()) {
    require_sesskey();
    $labels = optional_param_array('rating', [], PARAM_INT);
    // Raw, because PARAM_TEXT cuts a note at a bare less than sign. Whatever prints a note escapes it.
    $notes = optional_param_array('note', [], PARAM_RAW_TRIMMED);
    $given = [];
    foreach (array_intersect_key($notes, $students) as $userid => $note) {
        $given[$userid] = (object) ['labelid' => $labels[$userid] ?? 0, 'note' => $note];
    }
    $refused = class_ratings::save($class, $myid, $given);
    if ($refused) {
        $names = array_map(static fn($userid) => fullname($students[$userid]), $refused);
        redirect(
            $baseurl,
            get_string('crate_rateagain', $component, implode(', ', $names)),
            null,
            \core\output\notification::NOTIFY_WARNING
        );
    }
    if (optional_param('finish', 0, PARAM_BOOL)) {
        class_rating_request::answer($groupid, $myid);
        redirect($indexurl, get_string('crate_finished', $component), null, \core\output\notification::NOTIFY_SUCCESS);
    }
    redirect($baseurl, get_string('crate_saved', $component), null, \core\output\notification::NOTIFY_SUCCESS);
}

$ratings = class_ratings::for_groups([$groupid])[$groupid] ?? [];
$scale = $teaches ? class_ratings::scale(class_ratings::school_of($groupid)) : [];
// Teachers now, then those who taught the class before and rated somebody who is still in it.
$columns = $teachers + class_ratings::names(array_diff(
    array_keys(array_replace([], ...array_values(array_intersect_key($ratings, $students)))),
    array_keys($teachers)
));

$options = static function (?stdClass $entry) use ($scale, $component): array {
    $given = $entry->labelid ?? 0;
    $out = [];
    if ($given && !isset($scale[$given])) {
        // A rating of an earlier scale stands for its twin on today's, or is offered to this student alone.
        $twin = array_filter($scale, static fn($l) => $l->label === $entry->label && (string) $l->color === (string) $entry->color);
        foreach ($twin as $label) {
            $scale[$label->id] = (object) (['id' => $given] + (array) $label);
        }
        if (!$twin) {
            $scale[$given] = (object) ['id' => $given, 'color' => $entry->color,
                'label' => get_string('crate_earlier', $component, $entry->label)];
        }
    }
    foreach ($scale as $label) {
        $out[] = ['value' => (int) $label->id, 'label' => $label->label, 'color' => (string) $label->color,
            'ink' => class_ratings::ink($label->color), 'selected' => (int) $label->id === $given];
    }
    return $out;
};
$rows = [];
foreach ($students as $userid => $student) {
    $cells = [];
    $saved = 0;
    foreach ($columns as $teacherid => $name) {
        $entry = $ratings[$userid][$teacherid] ?? null;
        $mine = $teaches && $teacherid === $myid;
        if ($mine || !$teaches) {
            $saved = max($saved, $entry->timemodified ?? 0);
        }
        $cells[] = [
            'mine' => $mine,
            'options' => $mine ? $options($entry) : [],
            'label' => $entry->label ?? '',
            'color' => $entry->color ?? '',
            'ink' => $entry->ink ?? '',
            'note' => $entry->note ?? '',
        ];
    }
    $rows[] = ['userid' => (int) $userid, 'name' => fullname($student), 'cells' => $cells,
        'saved' => $saved ? userdate($saved, get_string('strftimedatetimeshort', 'langconfig')) : ''];
}

$request = null;
foreach ($teaches ? class_rating_request::open_for_teacher($myid) : [] as $open) {
    if ((int) $open->groupid === $groupid) {
        $request = $open;
        break;
    }
}
$data['class'] = [
    'name' => format_string($class->name),
    'course' => format_string($class->course),
    'teaches' => $teaches,
    'action' => $baseurl->out(false),
    'sesskey' => sesskey(),
    'request' => $request ? [
        'asked' => $request->timedue ? get_string('crate_askedby', $component, class_rating_request::day($request))
            : get_string('crate_asked', $component),
        'note' => (string) $request->note,
    ] : null,
    'hasstudents' => (bool) $rows,
    'columns' => array_map(
        static fn($id, $name) => ['name' => $name, 'mine' => $teaches && $id === $myid],
        array_keys($columns),
        $columns
    ),
    'rows' => $rows,
];

$PAGE->navbar->add(get_string('crate_title', $component), $indexurl);
$PAGE->navbar->add(format_string($class->name));
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_meetinghouse_transcript/class_ratings', $data);
echo $OUTPUT->footer();
