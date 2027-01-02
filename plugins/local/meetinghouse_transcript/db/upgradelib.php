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
 * Frozen helpers for upgrade step 2026100501 (English exams register).
 *
 * These carry their own copies of the IELTS rounding, the IELTS CEFR
 * table and NELT's 2026-10-05 STEP and ALCPT bands on purpose: a later
 * correction to the catalog or the estimates must never change what this
 * step wrote on a site that already ran it, and must never change what a
 * site that runs it late gets. Do not call the extexam classes from here.
 *
 * Every helper skips rows it has already copied, so the step can run twice.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/** Estimate table version written by this step. */
const LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_ESTIMATEVER = '2026-10-05';

/** Profile fields this step reads, shortname => exam code. */
const LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_FIELDS = [
    'entry_alcpt' => 'alcpt',
    'alcpt_score' => 'alcpt',
    'entry_step' => 'step',
    'step_score' => 'step',
];

/** Appended to a retired profile field's name. */
const LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_RETIRED = ' (moved to English exams)';

/**
 * Give the register's capabilities to the roles that did the same work
 * before (design 4.3). Only adds; a role that already has a capability,
 * allowed or prohibited by an admin, is left alone.
 */
function local_meetinghouse_transcript_extexam_grant_capabilities(): void {
    global $DB;
    $syscontext = context_system::instance();
    $prefix = 'local/meetinghouse_transcript:';

    $grants = [];
    // Whoever recorded IELTS results keeps doing that job in the register.
    $ieltsroles = $DB->get_fieldset_select(
        'role_capabilities',
        'DISTINCT roleid',
        'capability = :cap AND contextid = :ctx AND permission = :allow',
        ['cap' => $prefix . 'recordieltsresult', 'ctx' => $syscontext->id, 'allow' => CAP_ALLOW]
    );
    // Ruling X10 keeps teachers out of the register, so a teacher role
    // that happens to record IELTS results does not carry it over.
    foreach ($ieltsroles as $roleid) {
        $role = $DB->get_record('role', ['id' => $roleid], 'id, shortname, archetype');
        if (
            !$role || $role->shortname === 'pm_teacher'
                || (in_array($role->archetype, ['teacher', 'editingteacher'], true)
                    && !in_array($role->shortname, ['pm_coordinator', 'pm_leadteacher'], true))
        ) {
            continue;
        }
        $grants[(int)$roleid] = ['manageextexams', 'viewextexams'];
    }
    // Ruling X10: coordinators add, edit and place the center mark; lead
    // teachers and client staff view; no Meetinghouse role gets the NELT mark.
    $byname = [
        'pm_coordinator' => ['viewextexams', 'manageextexams', 'verifyextexamcenter'],
        'pm_leadteacher' => ['viewextexams'],
        'pm_client' => ['viewextexams'],
        'pm_student' => ['reportownextexam'],
    ];
    foreach ($byname as $shortname => $caps) {
        $roleid = $DB->get_field('role', 'id', ['shortname' => $shortname]);
        if ($roleid) {
            $grants[(int)$roleid] = array_unique(array_merge($grants[(int)$roleid] ?? [], $caps));
        }
    }

    foreach ($grants as $roleid => $caps) {
        foreach ($caps as $cap) {
            if (
                !$DB->record_exists('role_capabilities', [
                'roleid' => $roleid, 'contextid' => $syscontext->id, 'capability' => $prefix . $cap,
                ])
            ) {
                assign_capability($prefix . $cap, CAP_ALLOW, $roleid, $syscontext->id, true);
            }
        }
    }
}

/**
 * A stored timestamp as the register's test day: the calendar day in the
 * site time zone, kept at 12:00 UTC so every reader sees the same day.
 *
 * @param int|null $timestamp Stored timestamp
 * @return int|null
 */
function local_meetinghouse_transcript_extexam_upgrade_day(?int $timestamp): ?int {
    if (empty($timestamp)) {
        return null;
    }
    $local = new DateTime('@' . $timestamp);
    $local->setTimezone(core_date::get_server_timezone_object());
    $noon = new DateTime($local->format('Y-m-d') . ' 12:00:00', new DateTimeZone('UTC'));
    return $noon->getTimestamp();
}

/**
 * The IELTS overall as the old page displayed it: the mean of the four
 * bands, .25 up to .5 and .75 up to the next band; null unless all four.
 *
 * @param array $bands The four band scores
 * @return float|null
 */
function local_meetinghouse_transcript_extexam_upgrade_ielts_overall(array $bands): ?float {
    if (count($bands) !== 4) {
        return null;
    }
    $mean = array_sum($bands) / 4.0;
    return min(9.0, max(0.0, floor($mean * 2 + 0.5 + 1e-9) / 2));
}

/**
 * IELTS CEFR from the overall: C2 8.5, C1 7.0, B2 5.5, B1 4.0, else Below B1.
 *
 * @param float $overall IELTS overall band
 * @return array [cefr, cefrqual]
 */
function local_meetinghouse_transcript_extexam_upgrade_ielts_cefr(float $overall): array {
    foreach (['C2' => 8.5, 'C1' => 7.0, 'B2' => 5.5, 'B1' => 4.0] as $level => $min) {
        if ($overall >= $min) {
            return [$level, null];
        }
    }
    return ['B1', 'below'];
}

/**
 * NELT's 2026-10-05 estimate for a STEP or ALCPT score.
 *
 * @param string $code Exam code, step or alcpt
 * @param float $score The exam score
 * @return array|null [cefr, cefrqual, low, high]; null for ALCPT under 30
 */
function local_meetinghouse_transcript_extexam_upgrade_estimate(string $code, float $score): ?array {
    $bands = [
        'step' => [
            [97, 'B2', null, 'B2', 'C1'],
            [75, 'B1', null, 'B1', 'B2'],
            [60, 'B1', null, 'A2', 'B1'],
            [52, 'A2', null, 'A2', 'A2'],
            [0, 'B1', 'below', 'Pre-A1', 'A2'],
        ],
        'alcpt' => [
            [85, 'B2', null, 'B2', 'C1'],
            [78, 'B2', null, 'B1', 'B2'],
            [65, 'B1', null, 'A2', 'B1'],
            [50, 'A2', null, 'A1', 'B1'],
            [30, 'A1', null, 'Pre-A1', 'A2'],
        ],
    ];
    if (!isset($bands[$code]) || $score < 0 || $score > 100) {
        return null;
    }
    foreach ($bands[$code] as [$from, $cefr, $qual, $low, $high]) {
        if ($score >= $from) {
            return [$cefr, $qual, $low, $high];
        }
    }
    return null;
}

/**
 * Write the migration's log row for one copied result.
 *
 * @param int $examid Copied result id
 * @param int $userid Student user id
 * @param array $detail Log detail
 * @param int $time Time of the copy
 * @return void
 */
function local_meetinghouse_transcript_extexam_upgrade_log(int $examid, int $userid, array $detail, int $time): void {
    global $DB;
    $DB->insert_record('local_meetinghouse_transcript_extexam_log', (object)[
        'examid' => $examid,
        'userid' => $userid,
        'action' => 'migrate',
        'detail' => json_encode($detail),
        'actorid' => 0,
        'timecreated' => $time,
    ]);
}

/**
 * Copy every legacy IELTS row into the register (design 4.1). Every copy
 * starts with no verification mark (ruling X6): the old page kept no
 * score report to verify against.
 *
 * @return array ielts_found, ielts_copied, ielts_existing
 */
function local_meetinghouse_transcript_extexam_migrate_ielts(): array {
    global $DB;
    $report = ['ielts_found' => 0, 'ielts_copied' => 0, 'ielts_existing' => 0];
    $dbman = $DB->get_manager();
    if (!$dbman->table_exists('local_meetinghouse_transcript_ielts_results')) {
        return $report;
    }
    $done = array_flip(array_map('intval', $DB->get_fieldset_select(
        'local_meetinghouse_transcript_extexam',
        'legacyid',
        "enteredvia = 'ielts' AND legacyid IS NOT NULL"
    )));

    $rs = $DB->get_recordset('local_meetinghouse_transcript_ielts_results', null, 'id ASC');
    foreach ($rs as $old) {
        $report['ielts_found']++;
        if (isset($done[(int)$old->id])) {
            $report['ielts_existing']++;
            continue;
        }
        $bands = [];
        foreach (['listening', 'reading', 'writing', 'speaking'] as $part) {
            if ($old->$part !== null && $old->$part !== '') {
                $bands[$part] = (float)$old->$part;
            }
        }
        $overall = local_meetinghouse_transcript_extexam_upgrade_ielts_overall($bands);
        $cefr = $cefrqual = null;
        $basis = 'none';
        if ($overall !== null) {
            [$cefr, $cefrqual] = local_meetinghouse_transcript_extexam_upgrade_ielts_cefr($overall);
            $basis = 'official';
        }
        $status = in_array($old->status, ['taken', 'not_taken'], true) ? $old->status : 'taken';
        $delivery = in_array($old->format, ['paper', 'computer'], true) ? $old->format : null;
        $recordedby = (int)($old->recordedby ?? 0);

        $row = (object)[
            'userid' => (int)$old->userid,
            'cohortid' => (int)$old->cohortid,
            'groupid' => empty($old->groupid) ? null : (int)$old->groupid,
            'examcode' => 'ielts',
            'examvariant' => null,
            'examname' => null,
            'edition' => null,
            'status' => $status,
            'reason' => $old->not_taken_reason === '' ? null : $old->not_taken_reason,
            'testdate' => local_meetinghouse_transcript_extexam_upgrade_day($old->testdate === null ? null : (int)$old->testdate),
            'delivery' => $delivery,
            'center' => ($old->center === null || $old->center === '') ? null : $old->center,
            'overall' => $overall,
            'scores' => $bands ? json_encode($bands) : null,
            'cefr' => $cefr,
            'cefrqual' => $cefrqual,
            'cefrbasis' => $basis,
            'notes' => ($old->notes === null || $old->notes === '') ? null : $old->notes,
            'enteredvia' => 'ielts',
            'legacyid' => (int)$old->id,
            'enteredby' => $recordedby,
            'modifiedby' => $recordedby,
            'timecreated' => (int)$old->timecreated,
            'timemodified' => (int)$old->timemodified,
        ];
        $id = $DB->insert_record('local_meetinghouse_transcript_extexam', $row);
        local_meetinghouse_transcript_extexam_upgrade_log(
            $id,
            (int)$old->userid,
            ['from' => 'local_meetinghouse_transcript_ielts_results', 'id' => (int)$old->id],
            time()
        );
        $report['ielts_copied']++;
    }
    $rs->close();
    return $report;
}

/**
 * Copy every non-blank Entry ALCPT and Entry STEP value (and the older
 * alcpt_score and step_score) into the register (design 4.2). Text that
 * is not a score is kept word for word in the notes, so nothing is lost.
 *
 * @return array profile_found, profile_numbers, profile_text,
 *               profile_existing, profile_nocohort, profile_alcpt, profile_step
 */
function local_meetinghouse_transcript_extexam_migrate_profile_fields(): array {
    global $DB;
    $report = ['profile_found' => 0, 'profile_numbers' => 0, 'profile_text' => 0, 'profile_existing' => 0,
        'profile_nocohort' => 0, 'profile_alcpt' => 0, 'profile_step' => 0];

    $fields = $DB->get_records_list(
        'user_info_field',
        'shortname',
        array_keys(LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_FIELDS),
        '',
        'id, shortname, name'
    );
    if (!$fields) {
        return $report;
    }
    $done = array_flip(array_map('intval', $DB->get_fieldset_select(
        'local_meetinghouse_transcript_extexam',
        'legacyid',
        "enteredvia = 'profile' AND legacyid IS NOT NULL"
    )));
    $now = time();

    [$insql, $params] = $DB->get_in_or_equal(array_keys($fields), SQL_PARAMS_NAMED);
    $rs = $DB->get_recordset_select(
        'user_info_data',
        "fieldid {$insql}",
        $params,
        'id ASC',
        'id, userid, fieldid, data'
    );
    foreach ($rs as $data) {
        $text = trim((string)$data->data);
        if ($text === '') {
            continue;
        }
        $report['profile_found']++;
        if (isset($done[(int)$data->id])) {
            $report['profile_existing']++;
            continue;
        }
        $field = $fields[$data->fieldid];
        $code = LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_FIELDS[$field->shortname];
        // The name as intake made it, even when this step already retired the field.
        $fieldname = str_replace(LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_RETIRED, '', $field->name);

        $overall = null;
        $notes = null;
        if (is_numeric($text) && (float)$text >= 0 && (float)$text <= 100) {
            $overall = (float)$text;
            $report['profile_numbers']++;
            if ($code === 'alcpt' && $overall < 30) {
                $notes = "Imported from the profile field {$fieldname}: '{$text}'. DLIELC: a score from 0 to 29"
                    . " can be attributed to guessing, so it has no estimate.";
            }
        } else {
            $notes = "Imported from the profile field {$fieldname}: '{$text}'";
            $report['profile_text']++;
        }

        $cefr = $cefrqual = $low = $high = $ver = null;
        $basis = 'none';
        if ($overall !== null && ($est = local_meetinghouse_transcript_extexam_upgrade_estimate($code, $overall))) {
            [$cefr, $cefrqual, $low, $high] = $est;
            $basis = 'estimate';
            $ver = LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_ESTIMATEVER;
        }

        // Intake adds a new student to the intake cohort when it creates
        // them, so the earliest membership is the one the score came with.
        $cohortid = (int)$DB->get_field_sql(
            "SELECT cohortid FROM {cohort_members} WHERE userid = :uid ORDER BY timeadded ASC, id ASC",
            ['uid' => $data->userid],
            IGNORE_MULTIPLE
        );
        if (!$cohortid) {
            $report['profile_nocohort']++;
        }

        $id = $DB->insert_record('local_meetinghouse_transcript_extexam', (object)[
            'userid' => (int)$data->userid,
            'cohortid' => $cohortid,
            'examcode' => $code,
            'status' => 'taken',
            'testdate' => null,
            'overall' => $overall,
            'cefr' => $cefr,
            'cefrqual' => $cefrqual,
            'cefrbasis' => $basis,
            'cefrlow' => $low,
            'cefrhigh' => $high,
            'estimatever' => $ver,
            // The field name says the score was held at entry.
            'timing' => 'before',
            'timingnote' => "Entry score from the profile field {$fieldname}",
            'notes' => $notes,
            'enteredvia' => 'profile',
            'legacyid' => (int)$data->id,
            'enteredby' => 0,
            'modifiedby' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ]);
        local_meetinghouse_transcript_extexam_upgrade_log(
            $id,
            (int)$data->userid,
            ['from' => 'user_info_data', 'id' => (int)$data->id, 'field' => $field->shortname],
            $now
        );
        $report['profile_' . $code]++;
    }
    $rs->close();
    return $report;
}

/**
 * Hide and lock the old profile fields (ruling X7, default kept). Their
 * data stays as the backup of what was copied until Adam has checked the
 * register on NELT; a later step deletes them.
 */
function local_meetinghouse_transcript_extexam_retire_profile_fields(): void {
    global $DB;
    $fields = $DB->get_records_list(
        'user_info_field',
        'shortname',
        array_keys(LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_FIELDS)
    );
    foreach ($fields as $field) {
        $field->visible = 0;
        $field->locked = 1;
        if (strpos($field->name, LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_RETIRED) === false) {
            $field->name .= LOCAL_MEETINGHOUSE_TRANSCRIPT_EXTEXAM_UPGRADE_RETIRED;
        }
        $DB->update_record('user_info_field', $field);
    }
}

/**
 * Replace pm_student with Moodle's student role wherever it is somebody's
 * role in a course. Only assignments made by hand or through manual
 * enrollment: one that another enrollment method keeps is that method's.
 * pm_student at site level stays: its rights are read there.
 */
function local_meetinghouse_transcript_stock_student_role(): void {
    global $DB;
    $stock = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
    $suite = (int) $DB->get_field('role', 'id', ['shortname' => 'pm_student']);
    if (!$stock || !$suite) {
        return;
    }
    $rows = $DB->get_records_sql(
        "SELECT ra.id, ra.userid, ra.contextid
           FROM {role_assignments} ra
           JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :level
           JOIN {user} u ON u.id = ra.userid AND u.deleted = 0
          WHERE ra.roleid = :suite AND ra.component = ''",
        ['level' => CONTEXT_COURSE, 'suite' => $suite]
    );
    foreach ($rows as $row) {
        role_assign($stock, (int) $row->userid, (int) $row->contextid);
        role_unassign($suite, (int) $row->userid, (int) $row->contextid);
    }
}

/**
 * The ratings every school without a scale of its own starts with, in the
 * language of whoever installs or upgrades: a label is stored as text. Does
 * nothing where there are any.
 */
function local_meetinghouse_transcript_class_rating_labels(): void {
    global $DB;
    $table = 'local_meetinghouse_transcript_class_rating_labels';
    if ($DB->record_exists($table, ['tenantid' => 0])) {
        return;
    }
    $order = 0;
    $labels = ['excellent' => 'B7E1CD', 'good' => 'D9EAD3', 'satisfactory' => 'FCE8B2', 'improve' => 'F9CB9C', 'poor' => 'F4C7C3'];
    foreach ($labels as $key => $color) {
        $DB->insert_record($table, (object) ['tenantid' => 0, 'color' => $color, 'sortorder' => $order++,
            'label' => get_string('crate_label_' . $key, 'local_meetinghouse_transcript'), 'offered' => 1]);
    }
}
