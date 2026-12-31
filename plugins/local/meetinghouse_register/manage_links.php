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
 * Admin page to create and manage B2B partner registration links.
 *
 * @package    local_meetinghouse_register
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/cohort/lib.php');

use local_meetinghouse_register\form\link_form;
use local_meetinghouse_register\local\link_manager;

require_login();
$context = context_system::instance();
require_capability('local/meetinghouse_register:managelinks', $context);

$action = optional_param('action', '', PARAM_ALPHA);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_register/manage_links.php'));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('managelinks', 'local_meetinghouse_register'));
$PAGE->set_heading(get_string('managelinks', 'local_meetinghouse_register'));

// Schools are kept apart: a link belongs to the school of the cohort it
// enrols into, so a non-admin lists, toggles, deletes and creates links for
// their own school's cohorts only. A link on the site default cohort (0)
// belongs to no school. The partition lives in the hub, which this plugin
// does not depend on; without it there is no school to partition by.
$scope = class_exists('\\local_meetinghouse_hub\\school_scope')
    ? \local_meetinghouse_hub\school_scope::for_user() : null;
$linkvisible = function (?object $link) use ($scope): bool {
    if (!$link) {
        return false;
    }
    if (!$scope || $scope->sees_all()) {
        return true;
    }
    return $link->cohortid > 0 && $scope->can_see_cohort((int) $link->cohortid);
};
$refuse = function () use ($scope, $PAGE): void {
    redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
};

// A course belongs to the schools whose students are enrolled in it, which is
// how the hub places a class. A link sends every registrant into its course,
// so a school member may not point one at a course that holds another
// school's students and none of their own. A course with no school's students
// yet belongs to no school and stays open, or a new partner's course could
// never get its first link.
$courseforeign = function (int $courseid) use ($scope, $DB): bool {
    if (
        $courseid <= 0 || !$scope || $scope->sees_all()
            || !$DB->get_manager()->table_exists('local_meetinghouse_transcript_tenant_cohorts')
    ) {
        return false;
    }
    $mine = $scope->cohort_ids();
    if (!$mine) {
        return true;
    }
    $enrolled = "FROM {enrol} e
                 JOIN {user_enrolments} ue ON ue.enrolid = e.id
                 JOIN {cohort_members} cm ON cm.userid = ue.userid";
    [$insql, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'lcm');
    if (
        $DB->record_exists_sql(
            "SELECT 1 $enrolled WHERE e.courseid = :courseid AND cm.cohortid $insql",
            $params + ['courseid' => $courseid]
        )
    ) {
        return false;
    }
    [$outsql, $params] = $DB->get_in_or_equal($mine, SQL_PARAMS_NAMED, 'lcf', false);
    return $DB->record_exists_sql(
        "SELECT 1 $enrolled
           JOIN {local_meetinghouse_transcript_tenant_cohorts} tc ON tc.cohortid = cm.cohortid
          WHERE e.courseid = :courseid AND cm.cohortid $outsql",
        $params + ['courseid' => $courseid]
    );
};

// A viewer partitioned down to nothing is stopped here, before any action
// or form post is processed: otherwise a member of no school could still
// create cohorts and live signup links that belong to no school.
if ($scope && $scope->sees_nothing()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification($scope->empty_message(), 'info');
    echo $OUTPUT->footer();
    die();
}

// Toggle / delete actions are confirmed via sesskey.
if ($action && confirm_sesskey()) {
    if (!$linkvisible($DB->get_record(link_manager::TABLE, ['id' => $id]))) {
        $refuse();
    }
    if ($action === 'disable') {
        link_manager::set_enabled($id, false);
    } else if ($action === 'enable') {
        // A link switched off because its cohort or course was deleted stays off:
        // enabled again it would route the partner's registrants nowhere.
        $link = $DB->get_record(link_manager::TABLE, ['id' => $id]);
        if (
            $link && (($link->cohortid > 0 && !$DB->record_exists('cohort', ['id' => $link->cohortid]))
                || ($link->courseid > 0 && !$DB->record_exists('course', ['id' => $link->courseid])))
        ) {
            redirect(
                $PAGE->url,
                get_string('link_target_deleted', 'local_meetinghouse_register'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        // A link made before the course check existed is not switched back on
        // by a school member while it points into another school's course.
        foreach ($link ? link_manager::course_ids($link) : [] as $courseid) {
            if ($courseforeign($courseid)) {
                $refuse();
            }
        }
        link_manager::set_enabled($id, true);
    } else if ($action === 'delete') {
        link_manager::delete($id);
    }
    redirect($PAGE->url, get_string('changessaved'), 1);
}

$pickable = $scope ? $scope->cohorts() : $DB->get_records('cohort', null, 'name ASC', 'id, name');
// A viewer of every school says which one a fresh cohort belongs to; a
// school member's own school is taken below.
$schools = [];
if ((!$scope || $scope->sees_all()) && class_exists('\\local_meetinghouse_transcript\\tenant_manager')) {
    foreach (\local_meetinghouse_transcript\tenant_manager::get_active_tenants() as $t) {
        $schools[$t->id] = format_string($t->name);
    }
}
$mform = new link_form($PAGE->url->out(false), ['cohorts' => $pickable, 'schools' => $schools]);
if ($data = $mform->get_data()) {
    // The course is checked before anything is created: 0 is the site
    // default, anything else must be a real course other than the front page.
    $chosen = array_merge([$data->courseid ?? 0], (array) ($data->extracourses ?? []));
    $courseids = array_values(array_unique(array_filter(array_map('intval', $chosen))));
    foreach ($courseids as $courseid) {
        if ($courseid == SITEID || !$DB->record_exists('course', ['id' => $courseid])) {
            redirect(
                $PAGE->url,
                get_string('link_course_invalid', 'local_meetinghouse_register'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        if ($courseforeign($courseid)) {
            $refuse();
        }
    }
    // The raw parameter, not the cleaned one: a cohort outside the viewer's
    // picker fails the form's own check and would otherwise fall through to
    // the new-cohort path as if nothing had been chosen.
    $cohortid = optional_param('cohortid', 0, PARAM_INT);
    if ($cohortid && $scope && !$scope->can_see_cohort($cohortid)) {
        $refuse();
    }
    if (!$cohortid) {
        // Create a cohort named after the partner.
        $cohortid = cohort_add_cohort((object) [
            'contextid' => $context->id,
            'name'      => $data->name,
            'idnumber'  => 'mh_b2b_' . substr(md5($data->name . microtime(true)), 0, 8),
            'description' => get_string('cohort_partner_desc', 'local_meetinghouse_register', s($data->name)),
            'descriptionformat' => FORMAT_HTML,
            'visible'   => 1,
        ]);
        // A fresh cohort made by a school member joins that school, or it
        // would fall outside their own view the moment it was created.
        if (
            $scope && !$scope->sees_all() && $scope->has_school()
                && class_exists('\\local_meetinghouse_transcript\\tenant_manager')
        ) {
            $tenantid = \local_meetinghouse_transcript\tenant_context::for_user((int) $USER->id)->get_tenant_id();
            if ($tenantid) {
                \local_meetinghouse_transcript\tenant_manager::assign_cohort($tenantid, $cohortid);
            }
        } else if ($schools) {
            $tenantid = optional_param('tenantid', 0, PARAM_INT);
            if (isset($schools[$tenantid])) {
                \local_meetinghouse_transcript\tenant_manager::assign_cohort($tenantid, $cohortid);
            }
        }
    }
    link_manager::create(
        $data->name,
        $courseids[0] ?? 0,
        $cohortid,
        array_slice($courseids, 1),
        !empty($data->leadform),
        !empty($data->leadform) ? trim((string) ($data->intro ?? '')) : ''
    );
    redirect($PAGE->url, get_string('link_created', 'local_meetinghouse_register'), 2);
}

echo $OUTPUT->header();

// Public registration page: the open, partner-agnostic funnel. Shown at the
// top so staff can grab and share it directly.
$publicurl = (new moodle_url('/local/meetinghouse_register/index.php'))->out(false);
echo html_writer::start_div('mhreg-publicurl-box', ['style' => 'margin-bottom:1.5rem;']);
echo html_writer::tag(
    'label',
    get_string('link_publicurl', 'local_meetinghouse_register'),
    ['style' => 'display:block;font-weight:600;margin-bottom:0.35rem;', 'for' => 'mhreg-publicurl']
);
echo html_writer::tag('input', '', [
    'type' => 'text', 'readonly' => 'readonly', 'value' => $publicurl,
    'class' => 'mhreg-urlfield', 'size' => 60, 'id' => 'mhreg-publicurl',
]);
echo html_writer::end_div();

echo $OUTPUT->heading(get_string('link_existing', 'local_meetinghouse_register'), 3);

$links = array_filter(link_manager::get_all(), $linkvisible);
if (empty($links)) {
    echo html_writer::div(get_string('link_none', 'local_meetinghouse_register'), 'alert alert-info');
} else {
    $table = new html_table();
    $table->head = [
        get_string('link_partnername', 'local_meetinghouse_register'),
        get_string('link_course', 'local_meetinghouse_register'),
        get_string('link_regcount', 'local_meetinghouse_register'),
        get_string('link_url', 'local_meetinghouse_register'),
        get_string('link_status', 'local_meetinghouse_register'),
        get_string('actions'),
    ];
    $table->attributes['class'] = 'generaltable mhreg-linktable';
    foreach ($links as $l) {
        $url = link_manager::public_url($l->token, !empty($l->leadform))->out(false);
        $coursename = $l->courseid
            ? format_string($DB->get_field('course', 'fullname', ['id' => $l->courseid]))
            : get_string('link_defaultcourse', 'local_meetinghouse_register');
        if ($l->courseid && !$DB->record_exists('course', ['id' => $l->courseid])) {
            $coursename = get_string('link_course_deleted', 'local_meetinghouse_register');
        }
        $more = count(link_manager::course_ids($l)) - 1;
        if ($more > 0) {
            $coursename .= ' ' . get_string('link_morecourses', 'local_meetinghouse_register', $more);
        }

        $urlcell = html_writer::tag('input', '', [
            'type' => 'text', 'readonly' => 'readonly', 'value' => $url,
            'class' => 'mhreg-urlfield', 'size' => 48,
            'aria-label' => get_string('link_url', 'local_meetinghouse_register'),
        ]);

        $statuskey = $l->enabled ? 'enabled' : 'disabled';
        $status = get_string($statuskey, 'local_meetinghouse_register');
        if ($l->cohortid && !$DB->record_exists('cohort', ['id' => $l->cohortid])) {
            $status .= ' (' . get_string('link_cohort_deleted', 'local_meetinghouse_register') . ')';
        }

        $actions = [];
        if ($l->enabled) {
            $actions[] = html_writer::link(
                new moodle_url($PAGE->url, ['action' => 'disable', 'id' => $l->id, 'sesskey' => sesskey()]),
                get_string('disable', 'local_meetinghouse_register')
            );
        } else {
            $actions[] = html_writer::link(
                new moodle_url($PAGE->url, ['action' => 'enable', 'id' => $l->id, 'sesskey' => sesskey()]),
                get_string('enable', 'local_meetinghouse_register')
            );
        }
        $actions[] = $OUTPUT->action_link(
            new moodle_url($PAGE->url, ['action' => 'delete', 'id' => $l->id, 'sesskey' => sesskey()]),
            get_string('delete'),
            new confirm_action(get_string('link_confirmdelete', 'local_meetinghouse_register'))
        );

        $table->data[] = [
            format_string($l->name),
            $coursename,
            $l->regcount,
            $urlcell,
            $status,
            implode(' | ', $actions),
        ];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->heading(get_string('link_createnew', 'local_meetinghouse_register'), 3);
$mform->display();

echo $OUTPUT->footer();
