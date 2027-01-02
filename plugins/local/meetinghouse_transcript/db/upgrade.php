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
 * Upgrade steps for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Upgrades the plugin from an older version.
 *
 * @param int $oldversion The version being upgraded from
 * @return bool
 */
function xmldb_local_meetinghouse_transcript_upgrade($oldversion): bool {
    global $DB;
    require_once(__DIR__ . '/upgradelib.php');
    $dbman = $DB->get_manager();

    // This runs for installs that were at v1.0.0 (2026031308) where
    // install.xml didn't include tenant tables.
    if ($oldversion < 2026031309) {
        // Tenants table.
        $table = new xmldb_table('mh_transcript_tenants');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('name', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('shortname', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
            $table->add_field('logo', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('headercolor', XMLDB_TYPE_CHAR, '7', null, XMLDB_NOTNULL, null, '#003366');
            $table->add_field('accentcolor', XMLDB_TYPE_CHAR, '7', null, XMLDB_NOTNULL, null, '#0066CC');
            $table->add_field('footertext', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('portalsecret', XMLDB_TYPE_CHAR, '100', null, null);
            $table->add_field('domain', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('contactname', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('contactemail', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('maxstudents', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('active', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('ix_shortname', XMLDB_INDEX_UNIQUE, ['shortname']);
            $table->add_index('ix_active', XMLDB_INDEX_NOTUNIQUE, ['active']);
            $dbman->create_table($table);
        }

        // Tenant-cohort mapping.
        $table2 = new xmldb_table('mh_transcript_tenant_cohorts');
        if (!$dbman->table_exists($table2)) {
            $table2->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table2->add_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table2->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table2->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table2->add_key('fk_tenantid', XMLDB_KEY_FOREIGN, ['tenantid'], 'mh_transcript_tenants', ['id']);
            $table2->add_key('fk_cohortid', XMLDB_KEY_FOREIGN, ['cohortid'], 'cohort', ['id']);
            $table2->add_index('ix_tenant_cohort', XMLDB_INDEX_UNIQUE, ['tenantid', 'cohortid']);
            $dbman->create_table($table2);
        }

        // Tenant-user mapping.
        $table3 = new xmldb_table('mh_transcript_tenant_users');
        if (!$dbman->table_exists($table3)) {
            $table3->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table3->add_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table3->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table3->add_field('role', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'manager');
            $table3->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table3->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table3->add_key('fk_tenantid', XMLDB_KEY_FOREIGN, ['tenantid'], 'mh_transcript_tenants', ['id']);
            $table3->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table3->add_index('ix_tenant_user', XMLDB_INDEX_UNIQUE, ['tenantid', 'userid']);
            $dbman->create_table($table3);
        }

        upgrade_plugin_savepoint(true, 2026031309, 'local', 'meetinghouse_transcript');
    }

    // Version 1.1.1: Add mh_transcript_ielts table for storing exam scores and certificates.
    if ($oldversion < 2026031320) {
        $table = new xmldb_table('mh_transcript_ielts');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('testtype', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'Academic');
            $table->add_field('testdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('testcenter', XMLDB_TYPE_CHAR, '255', null, null, null, null);
            $table->add_field('overall', XMLDB_TYPE_NUMBER, '4,1', null, XMLDB_NOTNULL, null, '0.0');
            $table->add_field('listening', XMLDB_TYPE_NUMBER, '4,1', null, null, null, null);
            $table->add_field('reading', XMLDB_TYPE_NUMBER, '4,1', null, null, null, null);
            $table->add_field('writing', XMLDB_TYPE_NUMBER, '4,1', null, null, null, null);
            $table->add_field('speaking', XMLDB_TYPE_NUMBER, '4,1', null, null, null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('ix_userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        }
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026031320, 'local', 'meetinghouse_transcript');
    }

    // Version 1.3.0: Add absences table for student absence reporting.
    if ($oldversion < 2026040500) {
        $table = new xmldb_table('mh_transcript_absences');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('absencedate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('reason', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, 'medical');
            $table->add_field('details', XMLDB_TYPE_TEXT, null, null, null);
            $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'pending');
            $table->add_field('reviewedby', XMLDB_TYPE_INTEGER, '10', null, null);
            $table->add_field('reviewnote', XMLDB_TYPE_TEXT, null, null, null);
            $table->add_field('reviewedat', XMLDB_TYPE_INTEGER, '10', null, null);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('ix_userid_date', XMLDB_INDEX_NOTUNIQUE, ['userid', 'absencedate']);
            $table->add_index('ix_status', XMLDB_INDEX_NOTUNIQUE, ['status']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026040500, 'local', 'meetinghouse_transcript');
    }

    // Version 1.3.1: Add cohort coordinators table for assignment and notifications.
    if ($oldversion < 2026040501) {
        $table = new xmldb_table('mh_transcript_cohort_coords');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_cohortid', XMLDB_KEY_FOREIGN, ['cohortid'], 'cohort', ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('ix_cohort_user', XMLDB_INDEX_UNIQUE, ['cohortid', 'userid']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026040501, 'local', 'meetinghouse_transcript');
    }

    // Version 1.3.3: Program schedule table.
    if ($oldversion < 2026041001) {
        $table = new xmldb_table('mh_transcript_schedules');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('name', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('scheduledata', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('tracks', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '5');
            $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_cohortid', XMLDB_KEY_FOREIGN_UNIQUE, ['cohortid'], 'cohort', ['id']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026041001, 'local', 'meetinghouse_transcript');
    }

    // Version 1.3.4: coord_type column on cohort coordinator assignments.
    if ($oldversion < 2026041901) {
        $table = new xmldb_table('mh_transcript_cohort_coords');
        $field = new xmldb_field(
            'coord_type',
            XMLDB_TYPE_CHAR,
            '10',
            null,
            XMLDB_NOTNULL,
            null,
            'program',
            'userid'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026041901, 'local', 'meetinghouse_transcript');
    }

    // Version 1.3.13: student info-change requests table.
    if ($oldversion < 2026041910) {
        $table = new xmldb_table('mh_transcript_info_changes');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('field_key', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL);
            $table->add_field('old_value', XMLDB_TYPE_CHAR, '255');
            $table->add_field('new_value', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('reason', XMLDB_TYPE_TEXT);
            $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'pending');
            $table->add_field('reviewedby', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('reviewnote', XMLDB_TYPE_TEXT);
            $table->add_field('reviewedat', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_reviewedby', XMLDB_KEY_FOREIGN, ['reviewedby'], 'user', ['id']);
            $table->add_index('ix_status', XMLDB_INDEX_NOTUNIQUE, ['status']);
            $table->add_index('ix_user_status', XMLDB_INDEX_NOTUNIQUE, ['userid', 'status']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026041910, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026042140) {
        // Drop portalsecret field from tenants table; the client-portal feature
        // was removed (coordinators with logins replaced unauthenticated links).
        $table = new xmldb_table('mh_transcript_tenants');
        $field = new xmldb_field('portalsecret');
        if ($dbman->field_exists($table, $field)) {
            $dbman->drop_field($table, $field);
        }
        // Also clear the global config so nothing stale lingers.
        unset_config('portalsecret', 'local_meetinghouse_transcript');
        upgrade_plugin_savepoint(true, 2026042140, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026043001) {
        // Exam scheme system: five new tables for institution-wide
        // weighted exam tracking, separate from Moodle gradebook.
        // Schemes attach to a cohort and a list of course-level groups
        // (junction table); exams within a scheme have weights summing
        // to 100. Cell-level locks with a 30-min grace period; full
        // history table for audit. Release toggles student visibility.

        $table = new xmldb_table('mh_transcript_exam_schemes');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('state', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'draft');
            $table->add_field('releasedby', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('releasedat', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_cohort', XMLDB_KEY_FOREIGN, ['cohortid'], 'cohort', ['id']);
            $table->add_index('ix_state', XMLDB_INDEX_NOTUNIQUE, ['state']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_scheme_groups');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('schemeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_scheme', XMLDB_KEY_FOREIGN, ['schemeid'], 'mh_transcript_exam_schemes', ['id']);
            $table->add_key('fk_group', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
            $table->add_key('uq_scheme_group', XMLDB_KEY_UNIQUE, ['schemeid', 'groupid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exams');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('schemeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('name', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('level', XMLDB_TYPE_CHAR, '20');
            $table->add_field('weight', XMLDB_TYPE_NUMBER, '6, 3', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('maxscore', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '100');
            $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_scheme', XMLDB_KEY_FOREIGN, ['schemeid'], 'mh_transcript_exam_schemes', ['id']);
            $table->add_index('ix_scheme_sort', XMLDB_INDEX_NOTUNIQUE, ['schemeid', 'sortorder']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_grades');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('examid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('score', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('gradedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timegraded', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('locked', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('lockedat', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_exam', XMLDB_KEY_FOREIGN, ['examid'], 'mh_transcript_exams', ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('uq_exam_user', XMLDB_KEY_UNIQUE, ['examid', 'userid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_grade_history');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('examid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('schemeid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('action', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
            $table->add_field('oldscore', XMLDB_TYPE_NUMBER, '8, 2');
            $table->add_field('newscore', XMLDB_TYPE_NUMBER, '8, 2');
            $table->add_field('changedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('note', XMLDB_TYPE_TEXT);
            $table->add_field('timechanged', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_changedby', XMLDB_KEY_FOREIGN, ['changedby'], 'user', ['id']);
            $table->add_index('ix_exam_user', XMLDB_INDEX_NOTUNIQUE, ['examid', 'userid']);
            $table->add_index('ix_scheme', XMLDB_INDEX_NOTUNIQUE, ['schemeid']);
            $table->add_index('ix_action', XMLDB_INDEX_NOTUNIQUE, ['action']);
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026043001, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026043002) {
        // Exam review report system: four cache tables for the
        // four-tier (student/teacher/coordinator/admin) post-attempt
        // analytics. The flagged table replaces a former mod_quiz
        // customfield approach; absence of a row means a quiz is
        // treated as a practice quiz, not a graded exam.

        $table = new xmldb_table('mh_transcript_examrev_flagged');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('flaggedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timeflagged', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_flaggedby', XMLDB_KEY_FOREIGN, ['flaggedby'], 'user', ['id']);
            $table->add_key('uq_quizid', XMLDB_KEY_UNIQUE, ['quizid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_examrev_attempt');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('attemptid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('totalscore', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('totalmax', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('sectionsjson', XMLDB_TYPE_TEXT);
            $table->add_field('subskillsjson', XMLDB_TYPE_TEXT);
            $table->add_field('durationsec', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecomputed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('uq_attempt', XMLDB_KEY_UNIQUE, ['attemptid']);
            $table->add_index('ix_quiz_user', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'userid']);
            $table->add_index('ix_courseid', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_examrev_subskill');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('scope', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('scopeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('section', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
            $table->add_field('subskillkey', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
            $table->add_field('subskilllabel', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
            $table->add_field('nstudents', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('avgpct', XMLDB_TYPE_NUMBER, '6, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('below50', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('below70', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecomputed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('uq_quiz_scope_subskill', XMLDB_KEY_UNIQUE, ['quizid', 'scope', 'scopeid', 'subskillkey']);
            $table->add_index('ix_quiz_scope', XMLDB_INDEX_NOTUNIQUE, ['quizid', 'scope', 'scopeid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_examrev_commentary');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('scope', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('scopeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('tier', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('bodyjson', XMLDB_TYPE_TEXT);
            $table->add_field('model', XMLDB_TYPE_CHAR, '100');
            $table->add_field('timegenerated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('uq_quiz_scope_tier', XMLDB_KEY_UNIQUE, ['quizid', 'scope', 'scopeid', 'tier']);
            $dbman->create_table($table);
        }

        // Backfill the four examreview capabilities onto existing role
        // assignments. The capabilities were declared in v0.4.0 but
        // any existing pm_coordinator/pm_client role assignments made
        // before this upgrade won't have them in role_capabilities
        // until either the role is reinstalled or these are written
        // explicitly.
        $reviewcapstorolearchetypes = [
            'local/meetinghouse_transcript:viewexamreview_student' => ['student'],
            'local/meetinghouse_transcript:viewexamreview_teacher' =>
                ['teacher', 'editingteacher', 'manager'],
            'local/meetinghouse_transcript:viewexamreview_coordinator' => ['manager'],
            'local/meetinghouse_transcript:viewexamreview_admin' => ['manager'],
        ];
        $syscontext = \context_system::instance();
        foreach ($reviewcapstorolearchetypes as $cap => $archetypes) {
            foreach ($archetypes as $arch) {
                foreach (get_archetype_roles($arch) as $role) {
                    if (
                        !$DB->record_exists('role_capabilities', [
                        'roleid' => $role->id,
                        'contextid' => $syscontext->id,
                        'capability' => $cap,
                        ])
                    ) {
                        assign_capability(
                            $cap,
                            CAP_ALLOW,
                            $role->id,
                            $syscontext->id,
                            true
                        );
                    }
                }
            }
        }

        upgrade_plugin_savepoint(true, 2026043002, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052501) {
        // Promotions audit table for the "Promote students" tab on
        // group management. Captures each cross-course move so we can
        // answer "when did this student move up a level and who did it".
        $table = new xmldb_table('mh_transcript_promotions');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('sourcecourseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('sourcegroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('destcourseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('destgroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('sourceaction', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'keep');
            $table->add_field('promotedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timepromoted', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_sourcecourse', XMLDB_KEY_FOREIGN, ['sourcecourseid'], 'course', ['id']);
            $table->add_key('fk_destcourse', XMLDB_KEY_FOREIGN, ['destcourseid'], 'course', ['id']);
            $table->add_key('fk_promotedby', XMLDB_KEY_FOREIGN, ['promotedby'], 'user', ['id']);

            $table->add_index('ix_user_time', XMLDB_INDEX_NOTUNIQUE, ['userid', 'timepromoted']);
            $table->add_index('ix_destcourse_time', XMLDB_INDEX_NOTUNIQUE, ['destcourseid', 'timepromoted']);
            $table->add_index('ix_timepromoted', XMLDB_INDEX_NOTUNIQUE, ['timepromoted']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026052501, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052502) {
        // Dismissals audit table. Coordinators / managers mark students
        // dismissed from a cohort with a reason and optional notes; the
        // row is kept indefinitely as an audit trail. Un-dismissal flips
        // timeundismissed without deleting history.
        $table = new xmldb_table('mh_transcript_dismissals');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('reason', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
            $table->add_field('notes', XMLDB_TYPE_TEXT, null, null, null);
            $table->add_field('dismissedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timedismissed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('undismissedby', XMLDB_TYPE_INTEGER, '10', null, null);
            $table->add_field('timeundismissed', XMLDB_TYPE_INTEGER, '10', null, null);
            $table->add_field('undismissnote', XMLDB_TYPE_TEXT, null, null, null);

            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_cohortid', XMLDB_KEY_FOREIGN, ['cohortid'], 'cohort', ['id']);
            $table->add_key('fk_dismissedby', XMLDB_KEY_FOREIGN, ['dismissedby'], 'user', ['id']);
            $table->add_key('fk_undismissedby', XMLDB_KEY_FOREIGN, ['undismissedby'], 'user', ['id']);

            $table->add_index('ix_user_cohort', XMLDB_INDEX_NOTUNIQUE, ['userid', 'cohortid']);
            $table->add_index('ix_active', XMLDB_INDEX_NOTUNIQUE, ['cohortid', 'timeundismissed']);
            $table->add_index('ix_time', XMLDB_INDEX_NOTUNIQUE, ['timedismissed']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026052502, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052503) {
        // Official IELTS test results table. Supports retakes
        // (multiple rows per user/cohort); the most recent is what
        // the UI shows for inline editing.
        $table = new xmldb_table('mh_transcript_ielts_results');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('testdate', XMLDB_TYPE_INTEGER, '10', null, null);
            $table->add_field('format', XMLDB_TYPE_CHAR, '16', null, null);
            $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'taken');
            $table->add_field('not_taken_reason', XMLDB_TYPE_CHAR, '255', null, null);
            $table->add_field('center', XMLDB_TYPE_CHAR, '64', null, null);
            $table->add_field('listening', XMLDB_TYPE_NUMBER, '3, 1', null, null);
            $table->add_field('reading', XMLDB_TYPE_NUMBER, '3, 1', null, null);
            $table->add_field('writing', XMLDB_TYPE_NUMBER, '3, 1', null, null);
            $table->add_field('speaking', XMLDB_TYPE_NUMBER, '3, 1', null, null);
            $table->add_field('notes', XMLDB_TYPE_TEXT, null, null, null);
            $table->add_field('recordedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');

            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_cohortid', XMLDB_KEY_FOREIGN, ['cohortid'], 'cohort', ['id']);
            $table->add_key('fk_groupid', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
            $table->add_key('fk_recordedby', XMLDB_KEY_FOREIGN, ['recordedby'], 'user', ['id']);

            $table->add_index('ix_user_cohort', XMLDB_INDEX_NOTUNIQUE, ['userid', 'cohortid']);
            $table->add_index('ix_testdate', XMLDB_INDEX_NOTUNIQUE, ['testdate']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026052503, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052504) {
        // The old mh_transcript_ielts table (single-row IELTS scores)
        // was superseded by mh_transcript_ielts_results which supports
        // retakes and cohort/group context. Drop the dead schema.
        $table = new xmldb_table('mh_transcript_ielts');
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }
        upgrade_plugin_savepoint(true, 2026052504, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052505) {
        // Widen format column on mh_transcript_issues from VARCHAR(10)
        // to VARCHAR(20); 'certificate' (11 chars) overflowed and blocked
        // closeout-wizard issuance rows.
        $table = new xmldb_table('mh_transcript_issues');
        $field = new xmldb_field(
            'format',
            XMLDB_TYPE_CHAR,
            '20',
            null,
            XMLDB_NOTNULL,
            null,
            'pdf',
            'verifycode'
        );
        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_precision($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026052505, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026052506) {
        // Lock transcripts and certificates to admins only. Archetype
        // changes in access.php do not propagate retroactively to existing
        // role assignments, so we must explicitly revoke the capabilities
        // from roles that previously had them via archetype.
        $capstorevoke = [
            'local/meetinghouse_transcript:viewown'    => ['student'],
            'local/meetinghouse_transcript:viewothers' => ['teacher', 'editingteacher'],
            'local/meetinghouse_transcript:generate'   => ['teacher', 'editingteacher'],
        ];
        foreach ($capstorevoke as $cap => $archetypes) {
            foreach ($archetypes as $archetype) {
                $roles = $DB->get_records('role', ['archetype' => $archetype]);
                foreach ($roles as $role) {
                    unassign_capability($cap, $role->id);
                }
            }
        }
        upgrade_plugin_savepoint(true, 2026052506, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026092500) {
        // Rosters and counts keep a retired student off by the former-student
        // role their promotion assigned, and the setting naming that role
        // can change afterwards, so each promotion row now records the role
        // it used. Rows written before this step can only be backfilled
        // with the role the setting resolves to today.
        $table = new xmldb_table('mh_transcript_promotions');
        $field = new xmldb_field(
            'completedroleid',
            XMLDB_TYPE_INTEGER,
            '10',
            null,
            null,
            null,
            null,
            'sourceaction'
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $key = new xmldb_key('fk_completedrole', XMLDB_KEY_FOREIGN, ['completedroleid'], 'role', ['id']);
        $dbman->add_key($table, $key);

        $roleid = \local_meetinghouse_transcript\promotion_engine::get_completed_roleid();
        if ($roleid > 0) {
            $DB->set_field_select(
                'mh_transcript_promotions',
                'completedroleid',
                $roleid,
                "sourceaction = 'completedrole' AND completedroleid IS NULL"
            );
        }

        // This step also moved the IELTS results page's stored host-institution
        // center to the neutral token "home". Every site has run it, so the
        // conversion left the code on 2026-11-01 (row 157).

        upgrade_plugin_savepoint(true, 2026092500, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026092700) {
        // The 2026052505 widening never reached install.xml, so a site
        // installed after it still has VARCHAR(10) and every certificate
        // ('certificate' is 11 characters) failed to issue. Widening again
        // is harmless where the column is already 20.
        $table = new xmldb_table('mh_transcript_issues');
        $field = new xmldb_field(
            'format',
            XMLDB_TYPE_CHAR,
            '20',
            null,
            XMLDB_NOTNULL,
            null,
            'pdf',
            'verifycode'
        );
        if ($dbman->field_exists($table, $field)) {
            $dbman->change_field_precision($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026092700, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026093000) {
        // Exam schedule: sittings, invigilators, the quiz map and the bulk
        // settings audit, plus the program schedule track each scheme
        // group follows.
        $table = new xmldb_table('mh_transcript_exam_scheme_groups');
        $field = new xmldb_field('track', XMLDB_TYPE_INTEGER, '4', null, null, null, null, 'groupid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('mh_transcript_exam_sittings');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('examid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('part', XMLDB_TYPE_CHAR, '2', null, XMLDB_NOTNULL, null, null);
            $table->add_field('component', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
            $table->add_field('mode', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'paper');
            $table->add_field('sittingdate', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('starttime', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('duration', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('perstudent', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('roomid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('roomname', XMLDB_TYPE_CHAR, '100');
            $table->add_field('gradeentryid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('gradecheckid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('manualfields', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL, null, null);
            $table->add_field('notes', XMLDB_TYPE_TEXT);
            $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'draft');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_exam', XMLDB_KEY_FOREIGN, ['examid'], 'mh_transcript_exams', ['id']);
            $table->add_key('fk_group', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
            $table->add_key(
                'uq_exam_group_part_comp',
                XMLDB_KEY_UNIQUE,
                ['examid', 'groupid', 'part', 'component']
            );
            $table->add_index('ix_sittingdate', XMLDB_INDEX_NOTUNIQUE, ['sittingdate']);
            $table->add_index('ix_gradeentry', XMLDB_INDEX_NOTUNIQUE, ['gradeentryid']);
            $table->add_index('ix_cmid', XMLDB_INDEX_NOTUNIQUE, ['cmid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_invigilators');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('sittingid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('role', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'proctor');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_sitting', XMLDB_KEY_FOREIGN, ['sittingid'], 'mh_transcript_exam_sittings', ['id']);
            $table->add_key('fk_user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('uq_sitting_user_role', XMLDB_KEY_UNIQUE, ['sittingid', 'userid', 'role']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_quizmap');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('examnumber', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('part', XMLDB_TYPE_CHAR, '2', null, XMLDB_NOTNULL, null, null);
            $table->add_field('component', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('active', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
            $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key(
                'uq_course_exam_part_comp',
                XMLDB_KEY_UNIQUE,
                ['courseid', 'examnumber', 'part', 'component']
            );
            $table->add_index('ix_cmid', XMLDB_INDEX_NOTUNIQUE, ['cmid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_exam_applylog');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('sittingid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('quizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('action', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('timeopen', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timeclose', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('timelimit', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('passwordset', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('detail', XMLDB_TYPE_TEXT);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timeapplied', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('ix_cmid_time', XMLDB_INDEX_NOTUNIQUE, ['cmid', 'timeapplied']);
            $table->add_index('ix_sitting', XMLDB_INDEX_NOTUNIQUE, ['sittingid']);
            $dbman->create_table($table);
        }

        // The roles_setup.php page only builds roles that do not exist yet, so a
        // site whose lead teacher role predates these capabilities gets
        // them here. The capabilities are registered first because the
        // upgrade reaches this step before core refreshes them.
        update_capabilities('local_meetinghouse_transcript');
        $syscontext = context_system::instance();
        $role = $DB->get_record('role', ['shortname' => 'pm_leadteacher']);
        if ($role) {
            foreach (
                ['local/meetinghouse_transcript:manageexamschedule',
                    'local/meetinghouse_transcript:manageexamsettings'] as $cap
            ) {
                if (
                    !$DB->record_exists('role_capabilities', [
                    'roleid' => $role->id,
                    'contextid' => $syscontext->id,
                    'capability' => $cap,
                    ])
                ) {
                    assign_capability($cap, CAP_ALLOW, $role->id, $syscontext->id, true);
                }
            }
        }

        upgrade_plugin_savepoint(true, 2026093000, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026093002) {
        // A binding records which exams it was chosen for, so an exam
        // inserted, deleted or moved in a scheme afterwards cannot hand one
        // exam's quiz to another. Rows saved before this record nothing and
        // are trusted as before.
        $table = new xmldb_table('mh_transcript_exam_quizmap');
        $field = new xmldb_field('examsnapshot', XMLDB_TYPE_TEXT, null, null, null, null, null, 'component');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026093002, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026100200) {
        // Move and Promote write one row per source grade carried into the
        // new scheme or left behind, so the user can reopen what happened
        // and enter the leftovers by hand.
        $table = new xmldb_table('mh_transcript_grade_carry');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('batch', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
            $table->add_field('action', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('fromgroupid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('togroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('srcschemeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('srcexamid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('srcexamname', XMLDB_TYPE_CHAR, '255');
            $table->add_field('srcscore', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('srcmax', XMLDB_TYPE_NUMBER, '8, 2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('dstschemeid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('dstexamid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('dstexamname', XMLDB_TYPE_CHAR, '255');
            $table->add_field('dstscore', XMLDB_TYPE_NUMBER, '8, 2');
            $table->add_field('outcome', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('carriedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecarried', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_carriedby', XMLDB_KEY_FOREIGN, ['carriedby'], 'user', ['id']);
            $table->add_index('ix_batch', XMLDB_INDEX_NOTUNIQUE, ['batch']);
            $table->add_index('ix_user_time', XMLDB_INDEX_NOTUNIQUE, ['userid', 'timecarried']);
            $table->add_index('ix_dstexam', XMLDB_INDEX_NOTUNIQUE, ['dstexamid']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026100200, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026100501) {
        // English exams register: one row per sitting of any outside exam,
        // and an audit trail, replacing the IELTS-only table.
        $table = new xmldb_table('mh_transcript_extexam');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('examcode', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);
            $table->add_field('examvariant', XMLDB_TYPE_CHAR, '30');
            $table->add_field('examname', XMLDB_TYPE_CHAR, '255');
            $table->add_field('edition', XMLDB_TYPE_CHAR, '100');
            $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'taken');
            $table->add_field('reason', XMLDB_TYPE_CHAR, '255');
            $table->add_field('testdate', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('delivery', XMLDB_TYPE_CHAR, '16');
            $table->add_field('center', XMLDB_TYPE_CHAR, '64');
            $table->add_field('overall', XMLDB_TYPE_NUMBER, '7, 2');
            $table->add_field('scores', XMLDB_TYPE_TEXT);
            $table->add_field('cefr', XMLDB_TYPE_CHAR, '10');
            $table->add_field('cefrqual', XMLDB_TYPE_CHAR, '10');
            $table->add_field('cefrbasis', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'none');
            $table->add_field('cefrlow', XMLDB_TYPE_CHAR, '10');
            $table->add_field('cefrhigh', XMLDB_TYPE_CHAR, '10');
            $table->add_field('estimatever', XMLDB_TYPE_CHAR, '10');
            $table->add_field('cefrprinted', XMLDB_TYPE_CHAR, '10');
            $table->add_field('gse', XMLDB_TYPE_NUMBER, '5, 1');
            $table->add_field('reportref', XMLDB_TYPE_CHAR, '100');
            $table->add_field('centerverifiedby', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('centerverifiedtime', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('centerverifymethod', XMLDB_TYPE_CHAR, '16');
            $table->add_field('centerverifynote', XMLDB_TYPE_CHAR, '255');
            $table->add_field('netverifiedby', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('netverifiedtime', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('netverifymethod', XMLDB_TYPE_CHAR, '16');
            $table->add_field('netverifynote', XMLDB_TYPE_CHAR, '255');
            $table->add_field('timing', XMLDB_TYPE_CHAR, '10');
            $table->add_field('timingnote', XMLDB_TYPE_CHAR, '255');
            $table->add_field('notes', XMLDB_TYPE_TEXT);
            $table->add_field('enteredvia', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'staff');
            $table->add_field('legacyid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('enteredby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('modifiedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_key('fk_enteredby', XMLDB_KEY_FOREIGN, ['enteredby'], 'user', ['id']);
            $table->add_index('ix_user_exam', XMLDB_INDEX_NOTUNIQUE, ['userid', 'examcode']);
            $table->add_index('ix_cohort', XMLDB_INDEX_NOTUNIQUE, ['cohortid']);
            $table->add_index('ix_testdate', XMLDB_INDEX_NOTUNIQUE, ['testdate']);
            $table->add_index('ix_legacy', XMLDB_INDEX_NOTUNIQUE, ['enteredvia', 'legacyid']);
            $dbman->create_table($table);
        }

        $table = new xmldb_table('mh_transcript_extexam_log');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('examid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('action', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL);
            $table->add_field('detail', XMLDB_TYPE_TEXT);
            $table->add_field('actorid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('ix_examid', XMLDB_INDEX_NOTUNIQUE, ['examid']);
            $table->add_index('ix_user_time', XMLDB_INDEX_NOTUNIQUE, ['userid', 'timecreated']);
            $dbman->create_table($table);
        }

        // Capabilities are registered first because the grants below run
        // before core refreshes them.
        update_capabilities('local_meetinghouse_transcript');
        local_meetinghouse_transcript_extexam_grant_capabilities();

        $report = local_meetinghouse_transcript_extexam_migrate_ielts();
        $report += local_meetinghouse_transcript_extexam_migrate_profile_fields();
        local_meetinghouse_transcript_extexam_retire_profile_fields();
        // A second run copies nothing; keep the first run's report, which
        // is the one the register's box tells site admins about.
        $copied = $report['ielts_copied'] + $report['profile_numbers'] + $report['profile_text'];
        if ($copied > 0 || get_config('local_meetinghouse_transcript', 'extexam_migration') === false) {
            set_config('extexam_migration', json_encode($report + ['time' => time()]), 'local_meetinghouse_transcript');
        }

        upgrade_plugin_savepoint(true, 2026100501, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026111200) {
        // Marketplace rule: plugin tables carry the plugin's frankenstyle name.
        $dbman = $DB->get_manager();
        $renames = [
            'mh_transcript_issues' => 'local_meetinghouse_transcript_issues',
            'mh_transcript_profiles' => 'local_meetinghouse_transcript_profiles',
            'mh_transcript_tenants' => 'local_meetinghouse_transcript_tenants',
            'mh_transcript_tenant_cohorts' => 'local_meetinghouse_transcript_tenant_cohorts',
            'mh_transcript_tenant_users' => 'local_meetinghouse_transcript_tenant_users',
            'mh_transcript_absences' => 'local_meetinghouse_transcript_absences',
            'mh_transcript_cohort_coords' => 'local_meetinghouse_transcript_cohort_coords',
            'mh_transcript_info_changes' => 'local_meetinghouse_transcript_info_changes',
            'mh_transcript_ielts_results' => 'local_meetinghouse_transcript_ielts_results',
            'mh_transcript_promotions' => 'local_meetinghouse_transcript_promotions',
            'mh_transcript_dismissals' => 'local_meetinghouse_transcript_dismissals',
            'mh_transcript_schedules' => 'local_meetinghouse_transcript_schedules',
            'mh_transcript_exam_schemes' => 'local_meetinghouse_transcript_exam_schemes',
            'mh_transcript_exam_scheme_groups' => 'local_meetinghouse_transcript_exam_scheme_groups',
            'mh_transcript_exams' => 'local_meetinghouse_transcript_exams',
            'mh_transcript_exam_grades' => 'local_meetinghouse_transcript_exam_grades',
            'mh_transcript_exam_grade_history' => 'local_meetinghouse_transcript_exam_grade_history',
            'mh_transcript_examrev_flagged' => 'local_meetinghouse_transcript_examrev_flagged',
            'mh_transcript_examrev_attempt' => 'local_meetinghouse_transcript_examrev_attempt',
            'mh_transcript_examrev_subskill' => 'local_meetinghouse_transcript_examrev_subskill',
            'mh_transcript_examrev_commentary' => 'local_meetinghouse_transcript_examrev_commentary',
            'mh_transcript_exam_sittings' => 'local_meetinghouse_transcript_exam_sittings',
            'mh_transcript_exam_invigilators' => 'local_meetinghouse_transcript_exam_invigilators',
            'mh_transcript_exam_quizmap' => 'local_meetinghouse_transcript_exam_quizmap',
            'mh_transcript_exam_applylog' => 'local_meetinghouse_transcript_exam_applylog',
            'mh_transcript_grade_carry' => 'local_meetinghouse_transcript_grade_carry',
            'mh_transcript_extexam' => 'local_meetinghouse_transcript_extexam',
            'mh_transcript_extexam_log' => 'local_meetinghouse_transcript_extexam_log',
        ];
        foreach ($renames as $old => $new) {
            $table = new xmldb_table($old);
            if ($dbman->table_exists($table) && !$dbman->table_exists(new xmldb_table($new))) {
                $dbman->rename_table($table, $new);
            }
        }
        upgrade_plugin_savepoint(true, 2026111200, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026111301) {
        // The pass mark is 60, not 70 (Adam's ruling, 2026-07-16 and 2026-07-30).
        // The sub-skill rollup counted scores below 70, and that count cannot be
        // turned into a below-60 count, so the column is renamed and the rows
        // are dropped. The weekly refresh task, or examrev_refresh.php run by
        // hand, rebuilds them from the per-attempt cache.
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_meetinghouse_transcript_examrev_subskill');
        $field = new xmldb_field('below70', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'below50');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'below60');
        }
        $DB->delete_records('local_meetinghouse_transcript_examrev_subskill');
        // A cleared watermark makes the next run re-read every attempt, so the
        // cached commentary is also regenerated against the new bar.
        unset_config('examrev_last_refresh', 'local_meetinghouse_transcript');
        upgrade_plugin_savepoint(true, 2026111301, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026111302) {
        // The cohort report pages and the coordinator exam report now check a
        // capability as well as the coordinator mapping. Nobody who opens them
        // today may lose them, so both capabilities go to the coordinator,
        // client and lead teacher roles and to every role a mapped coordinator
        // holds in any context (these roles are often given in a course or a
        // category, and the pages accept the capability wherever the role is
        // held). The pages still filter by mapping, so a wider role gains no
        // cohorts. A role that already has a row for the capability keeps it,
        // so a site's own prevent or prohibit stands.
        update_capabilities('local_meetinghouse_transcript');
        $syscontext = context_system::instance();
        $roleids = $DB->get_fieldset_select(
            'role',
            'id',
            'shortname IN (:a, :b, :c)',
            ['a' => 'pm_coordinator', 'b' => 'pm_client', 'c' => 'pm_leadteacher']
        );
        // Student and guest type roles are left out: a coordinator who also
        // holds one would otherwise hand a staff report right to every student.
        $mapped = $DB->get_fieldset_sql(
            "SELECT DISTINCT ra.roleid
               FROM {role_assignments} ra
               JOIN {role} r ON r.id = ra.roleid
               JOIN {local_meetinghouse_transcript_cohort_coords} cc ON cc.userid = ra.userid
              WHERE r.archetype NOT IN ('student', 'guest', 'user', 'frontpage')
                AND r.shortname NOT IN ('pm_student', 'pm_formerstudent')"
        );
        $roleids = array_unique(array_map('intval', array_merge($roleids, $mapped)));
        $grants = [];
        foreach ($roleids as $roleid) {
            $grants[$roleid] = ['local/meetinghouse_transcript:viewcohortreports',
                'local/meetinghouse_transcript:viewexamreview_coordinator'];
        }
        // The dashboard blocks link the exam report to every viewall holder.
        // Viewall already opens the other cohort reports, so only the exam
        // report's capability is added for them.
        $viewall = $DB->get_fieldset_select(
            'role_capabilities',
            'DISTINCT roleid',
            'capability = :cap AND contextid = :ctx AND permission = :allow',
            ['cap' => 'local/meetinghouse_transcript:viewall', 'ctx' => $syscontext->id, 'allow' => CAP_ALLOW]
        );
        foreach ($viewall as $roleid) {
            $grants[(int) $roleid] = array_unique(array_merge(
                $grants[(int) $roleid] ?? [],
                ['local/meetinghouse_transcript:viewexamreview_coordinator']
            ));
        }
        foreach ($grants as $roleid => $caps) {
            foreach ($caps as $cap) {
                if (
                    !$DB->record_exists(
                        'role_capabilities',
                        ['roleid' => $roleid, 'contextid' => $syscontext->id, 'capability' => $cap]
                    )
                ) {
                    assign_capability($cap, CAP_ALLOW, $roleid, $syscontext->id, true);
                }
            }
        }
        upgrade_plugin_savepoint(true, 2026111302, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026111400) {
        // The two verifier settings used to default to these names; a new
        // install now leaves them empty, which means the site's own name. A
        // running site that never stored them keeps the names it shows today.
        $olddefaults = [
            'extexam_verifiername' => 'NELT',
            'extexam_verifierfullname' => 'New England Language Training',
        ];
        foreach ($olddefaults as $name => $value) {
            if (get_config('local_meetinghouse_transcript', $name) === false) {
                set_config($name, $value, 'local_meetinghouse_transcript');
            }
        }
        upgrade_plugin_savepoint(true, 2026111400, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026122400) {
        // Makeup exams: one student's own sitting of one paper.
        $table = new xmldb_table('local_meetinghouse_transcript_exam_makeups');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('examid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('part', XMLDB_TYPE_CHAR, '2', null, XMLDB_NOTNULL, null, null);
        $table->add_field('component', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('mode', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'paper');
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('sittingdate', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('starttime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('duration', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('roomid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('roomname', XMLDB_TYPE_CHAR, '100', null, null, null, null);
        $table->add_field('invigilatorid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('notes', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'scheduled');
        $table->add_field('overrideid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('overrideprior', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('overridewritten', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_exam', XMLDB_KEY_FOREIGN, ['examid'], 'local_meetinghouse_transcript_exams', ['id']);
        $table->add_key('fk_group', XMLDB_KEY_FOREIGN, ['groupid'], 'groups', ['id']);
        $table->add_key('fk_user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('ix_status_date', XMLDB_INDEX_NOTUNIQUE, ['status', 'sittingdate']);
        $table->add_index('ix_invigilator', XMLDB_INDEX_NOTUNIQUE, ['invigilatorid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122400, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026122500) {
        // Students brought back, one row per return.
        $table = new xmldb_table('local_meetinghouse_transcript_returns');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('route', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('fromcohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('tocohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('dismissalid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('leftgroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('leftclass', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('classname', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('catquizid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('grantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('extexamid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('result', XMLDB_TYPE_CHAR, '255', null, null, null, null);
        $table->add_field('changes', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('reactivated', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('placedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeplaced', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('placenote', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('ix_tocohort', XMLDB_INDEX_NOTUNIQUE, ['tocohortid', 'timeplaced']);
        $table->add_index('ix_createdby', XMLDB_INDEX_NOTUNIQUE, ['createdby']);
        $table->add_index('ix_placedby', XMLDB_INDEX_NOTUNIQUE, ['placedby']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122500, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026122801) {
        // What each document says, for the page that checks it.
        $table = new xmldb_table('local_meetinghouse_transcript_issues');
        foreach (['docname' => 'timecreated', 'docissuer' => 'docname'] as $name => $after) {
            $field = new xmldb_field($name, XMLDB_TYPE_CHAR, '255', null, null, null, null, $after);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122801, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2026123100) {
        // Intake and public registration enrolled students with pm_student
        // alone, which cannot take a quiz: they get the stock role instead.
        local_meetinghouse_transcript_stock_student_role();
        upgrade_plugin_savepoint(true, 2026123100, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010200) {
        // Where an exam score comes from, and the integrity flag on it.
        $table = new xmldb_table('local_meetinghouse_transcript_exam_grades');
        foreach (
            [
                new xmldb_field('source', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'typed', 'lockedat'),
                new xmldb_field('flagged', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'source'),
                new xmldb_field('flaggedby', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'flagged'),
                new xmldb_field('timeflagged', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'flaggedby'),
                new xmldb_field('flagnote', XMLDB_TYPE_TEXT, null, null, null, null, null, 'timeflagged'),
            ] as $field
        ) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Which class group of a transcript course stands for which class.
        $table = new xmldb_table('local_meetinghouse_transcript_course_classes');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('classgroupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('uq_class', XMLDB_KEY_UNIQUE, ['classgroupid', 'courseid']);
        $table->add_index('ix_group', XMLDB_INDEX_NOTUNIQUE, ['groupid']);
        $table->add_index('ix_cohort', XMLDB_INDEX_NOTUNIQUE, ['cohortid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2027010200, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010210) {
        // The one transcript course of each program.
        $table = new xmldb_table('local_meetinghouse_transcript_courses');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('surveysectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('uq_cohort', XMLDB_KEY_UNIQUE, ['cohortid']);
        $table->add_key('uq_course', XMLDB_KEY_UNIQUE, ['courseid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // The class groups a transcript course keeps, each with its section.
        $table = new xmldb_table('local_meetinghouse_transcript_course_groups');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('uq_group', XMLDB_KEY_UNIQUE, ['groupid']);
        $table->add_index('ix_course', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2027010210, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010220) {
        // Teachers' ratings of their students, the scale each school rates on, the office's
        // requests for them, and its own notes in the client report.
        $table = new xmldb_table('local_meetinghouse_transcript_class_rating_labels');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('label', XMLDB_TYPE_CHAR, '200', null, XMLDB_NOTNULL, null, null);
        $table->add_field('color', XMLDB_TYPE_CHAR, '6', null, null, null, null);
        $table->add_field('sortorder', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('offered', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('ix_tenant', XMLDB_INDEX_NOTUNIQUE, ['tenantid', 'sortorder']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_class_ratings');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('teacherid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('labelid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('fk_teacherid', XMLDB_KEY_FOREIGN, ['teacherid'], 'user', ['id']);
        $table->add_key(
            'fk_labelid',
            XMLDB_KEY_FOREIGN,
            ['labelid'],
            'local_meetinghouse_transcript_class_rating_labels',
            ['id']
        );
        $table->add_key('uq_group_user_teacher', XMLDB_KEY_UNIQUE, ['groupid', 'userid', 'teacherid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_class_rating_requests');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('requestedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timedue', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeclosed', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_requestedby', XMLDB_KEY_FOREIGN, ['requestedby'], 'user', ['id']);
        $table->add_index('ix_group', XMLDB_INDEX_NOTUNIQUE, ['groupid', 'timeclosed']);
        $table->add_index('ix_cohort', XMLDB_INDEX_NOTUNIQUE, ['cohortid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_class_rating_answers');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('requestid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('teacherid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_teacherid', XMLDB_KEY_FOREIGN, ['teacherid'], 'user', ['id']);
        $table->add_key('uq_request_teacher', XMLDB_KEY_UNIQUE, ['requestid', 'teacherid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_report_notes');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('cohortid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('groupid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('note', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('usermodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_usermodified', XMLDB_KEY_FOREIGN, ['usermodified'], 'user', ['id']);
        $table->add_key('uq_cohort_group', XMLDB_KEY_UNIQUE, ['cohortid', 'groupid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        local_meetinghouse_transcript_class_rating_labels();
        upgrade_plugin_savepoint(true, 2027010220, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010230) {
        // What the exam preview lock took from a role at an exam quiz.
        $table = new xmldb_table('local_meetinghouse_transcript_preview_locks');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('roleid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('capability', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('permissionbefore', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('uq_cm_role_cap', XMLDB_KEY_UNIQUE, ['cmid', 'roleid', 'capability']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2027010230, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010240) {
        // Whose a document is, what it was limited to, and what became of it.
        $table = new xmldb_table('local_meetinghouse_transcript_issues');
        foreach (
            [
                new xmldb_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'docissuer'),
                new xmldb_field('coursesjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'tenantid'),
                new xmldb_field('supersededat', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'coursesjson'),
                new xmldb_field('reissueof', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'supersededat'),
            ] as $field
        ) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        // Who gave a document again, when, and why.
        $table = new xmldb_table('local_meetinghouse_transcript_reissues');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('issueid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('newissueid', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('reason', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('doneby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_issue', XMLDB_KEY_FOREIGN, ['issueid'], 'local_meetinghouse_transcript_issues', ['id']);
        $table->add_index('ix_userid', XMLDB_INDEX_NOTUNIQUE, ['userid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        \local_meetinghouse_transcript\issued_documents::record_missing_schools();
        upgrade_plugin_savepoint(true, 2027010240, 'local', 'meetinghouse_transcript');
    }

    if ($oldversion < 2027010250) {
        // The speaking and writing scales a school marks by, and the ready-made set.
        $table = new xmldb_table('local_meetinghouse_transcript_tenants');
        $field = new xmldb_field('readyscales', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_scales');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('tenantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('skill', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('scalelevel', XMLDB_TYPE_CHAR, '50', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('ix_tenant', XMLDB_INDEX_NOTUNIQUE, ['tenantid', 'skill']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_meetinghouse_transcript_scale_versions');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('scaleid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('version', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('content', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field('createdby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('publishedby', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timepublished', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeended', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('fk_scale', XMLDB_KEY_FOREIGN, ['scaleid'], 'local_meetinghouse_transcript_scales', ['id']);
        $table->add_index('ix_createdby', XMLDB_INDEX_NOTUNIQUE, ['createdby']);
        $table->add_index('ix_publishedby', XMLDB_INDEX_NOTUNIQUE, ['publishedby']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        \local_meetinghouse_transcript\rating_scales::load_ready_made();
        upgrade_plugin_savepoint(true, 2027010250, 'local', 'meetinghouse_transcript');
    }

    return true;
}
