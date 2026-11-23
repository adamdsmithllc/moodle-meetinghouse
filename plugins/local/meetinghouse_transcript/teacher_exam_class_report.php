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
 * Teacher-tier exam class report.
 *
 * Index view (no params): lists every (quiz, group) pair where the
 * logged-in user has the editingteacher/teacher role at the quiz's
 * course context AND is a member of the group, with a link to the
 * per-class report.
 *
 * Per-class view (?quizid=X&groupid=Y): renders the teacher-tier
 * report for that class on that exam.
 *
 * Permission model:
 *   - require_login() (no system-context capability check, since
 *     teacher roles are typically assigned at course context).
 *   - For the per-class view, the user must (a) hold the teacher cap
 *     in the quiz's course context, AND (b) be a member of the group.
 *     Coordinators/admins/managers with the cap at any level pass.
 *   - Whatever the capability, the group must be a class of the viewer's
 *     school; only a site admin sees every school's classes.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_meetinghouse_transcript\examreview\report_renderer;
use local_meetinghouse_transcript\school_scope;

require_login();

$quizid  = optional_param('quizid', 0, PARAM_INT);
$groupid = optional_param('groupid', 0, PARAM_INT);

$baseurl = new moodle_url('/local/meetinghouse_transcript/teacher_exam_class_report.php');
$PAGE->set_url($baseurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('examrev_teacher_title', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('examrev_teacher_title', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('standard');

echo $OUTPUT->header();

if ($quizid > 0 && $groupid > 0) {
    // Per-class view.
    $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
    $group = $DB->get_record('groups', ['id' => $groupid], '*', MUST_EXIST);
    if ((int) $group->courseid !== (int) $quiz->course) {
        // Refuse - the group does not belong to the quiz's course.
        throw new \moodle_exception('invalidaccessparameter');
    }

    $coursectx = context_course::instance($quiz->course);
    $cap = 'local/meetinghouse_transcript:viewexamreview_teacher';

    // Pass if: cap at this course context, OR cap at system context
    // (managers/admins), OR cap at category context.
    $allowed = has_capability($cap, $coursectx);
    if (!$allowed) {
        // Group membership for editingteacher/teacher: the user must be
        // assigned the teacher role in this course at all. has_capability
        // already covers this for the cap check; but additionally, a
        // teacher should only see groups they themselves teach unless
        // they have a higher role.
        throw new \moodle_exception('nopermissions', 'error', '', get_capability_string($cap));
    }

    // For non-manager teachers, require that they are a member of the
    // group they're trying to view, OR explicitly teach all groups
    // (moodle/site:accessallgroups).
    $accessallgroups = has_capability('moodle/site:accessallgroups', $coursectx);
    $ismember = $DB->record_exists(
        'groups_members',
        ['groupid' => $groupid, 'userid' => $USER->id]
    );
    if (!$accessallgroups && !$ismember) {
        // Allow drill-down for users with the cap at system level
        // (e.g. coordinators) - they're not teaching the group but
        // are entitled to oversight visibility.
        $hasssyscap = has_capability($cap, context_system::instance());
        if (!$hasssyscap) {
            throw new \moodle_exception(
                'nopermissions',
                'error',
                '',
                get_string('noperm_thisgroup', 'local_meetinghouse_transcript')
            );
        }
    }

    if (!school_scope::can_see_group($groupid)) {
        throw new \moodle_exception('nopermissions', 'error', '', get_string('noperm_thisgroup', 'local_meetinghouse_transcript'));
    }

    echo $OUTPUT->heading(format_string($quiz->name), 3);

    $payload = report_renderer::teacher_class_payload($quizid, $groupid);
    if (empty($payload['ready'])) {
        echo $OUTPUT->notification(
            get_string('examrev_t_notready', 'local_meetinghouse_transcript'),
            \core\output\notification::NOTIFY_INFO
        );
    } else {
        echo $OUTPUT->render_from_template(
            'local_meetinghouse_transcript/examreview/teacher_class',
            $payload
        );
    }

    echo '<div class="mt-4"><a href="' . $baseurl->out(false) . '">'
        . get_string('examrev_t_back', 'local_meetinghouse_transcript') . '</a></div>';
} else {
    // Index view: every (quiz, group) the user is entitled to see.
    // Strategy: only surface (quiz, group) pairs where at least one
    // member of the group has a finished attempt on the quiz. This
    // automatically excludes groups that don't take a given exam,
    // and hides future exams until they actually run.
    //
    // For non-admin teachers, additionally restrict to groups the
    // teacher is themself a member of, in courses where they have a
    // teaching role.

    $isadmin = is_siteadmin() || has_capability(
        'local/meetinghouse_transcript:viewexamreview_admin',
        context_system::instance()
    );

    // A group is listed only through a member of the viewer's school, which
    // also keeps the two schools' classes apart on a shared course.
    [$schoolsql, $schoolparams] = school_scope::user_in_sql('gm.userid', 'tecr');
    $schoolwhere = $schoolsql === '' ? '' : "AND $schoolsql";

    if ($isadmin) {
        $sql = "
            SELECT DISTINCT q.id AS quizid, q.name AS quizname,
                   g.id AS groupid, g.name AS groupname,
                   c.id AS courseid, c.fullname AS coursename
              FROM {quiz} q
              JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
              JOIN {course} c ON c.id = q.course
              JOIN {local_meetinghouse_transcript_examrev_attempt} a ON a.quizid = q.id
              JOIN {groups_members} gm ON gm.userid = a.userid
              JOIN {groups} g ON g.id = gm.groupid AND g.courseid = c.id
             WHERE 1=1 $schoolwhere
          ORDER BY c.fullname ASC, q.name ASC, g.name ASC";
        // Use recordset, not get_records_sql - the latter keys by first
        // column (quizid) and silently collapses K/L which share a quiz.
        $rs = $DB->get_recordset_sql($sql, $schoolparams);
        $rows = [];
        foreach ($rs as $r) {
            $rows[] = $r;
        }
        $rs->close();
    } else {
        $sql = "
            SELECT DISTINCT q.id AS quizid, q.name AS quizname,
                   g.id AS groupid, g.name AS groupname,
                   c.id AS courseid, c.fullname AS coursename
              FROM {quiz} q
              JOIN {local_meetinghouse_transcript_examrev_flagged} f ON f.quizid = q.id
              JOIN {course} c ON c.id = q.course
              JOIN {local_meetinghouse_transcript_examrev_attempt} a ON a.quizid = q.id
              JOIN {groups_members} gm ON gm.userid = a.userid
              JOIN {groups} g ON g.id = gm.groupid AND g.courseid = c.id
              JOIN {groups_members} mygm ON mygm.groupid = g.id
                                          AND mygm.userid = :uid1
              JOIN {context} ctx ON ctx.instanceid = c.id
                                  AND ctx.contextlevel = 50
              JOIN {role_assignments} ra ON ra.contextid = ctx.id
                                          AND ra.userid = :uid2
              JOIN {role} r ON r.id = ra.roleid
             WHERE r.shortname IN ('teacher', 'editingteacher', 'manager',
                                   'pm_teacher', 'pm_coordinator', 'pm_client')
                   $schoolwhere
          ORDER BY c.fullname ASC, q.name ASC, g.name ASC";
        $rs = $DB->get_recordset_sql($sql, [
            'uid1' => $USER->id, 'uid2' => $USER->id] + $schoolparams);
        $rows = [];
        foreach ($rs as $r) {
            $rows[] = $r;
        }
        $rs->close();
    }

    if (empty($rows)) {
        echo '<p class="text-muted">'
            . get_string('examrev_t_none', 'local_meetinghouse_transcript') . '</p>';
    } else {
        // Group by course then by quiz for clarity.
        $bycourse = [];
        foreach ($rows as $r) {
            $bycourse[$r->courseid] ??= ['name' => $r->coursename, 'quizzes' => []];
            $bycourse[$r->courseid]['quizzes'][$r->quizid] ??=
                ['name' => $r->quizname, 'groups' => []];
            $bycourse[$r->courseid]['quizzes'][$r->quizid]['groups'][] = [
                'id' => $r->groupid, 'name' => $r->groupname,
            ];
        }
        foreach ($bycourse as $courseid => $cinfo) {
            echo '<h4 class="mt-3">' . s($cinfo['name']) . '</h4>';
            foreach ($cinfo['quizzes'] as $quizid => $qinfo) {
                echo '<div class="mb-3">';
                echo '<div class="fw-medium">' . s($qinfo['name']) . '</div>';
                echo '<ul class="list-unstyled small mb-0 ms-3">';
                foreach ($qinfo['groups'] as $g) {
                    $url = new moodle_url($baseurl, [
                        'quizid' => $quizid, 'groupid' => $g['id']]);
                    echo '<li><a href="' . $url->out(false) . '">'
                        . s($g['name']) . '</a></li>';
                }
                echo '</ul>';
                echo '</div>';
            }
        }
    }
}

echo $OUTPUT->footer();
