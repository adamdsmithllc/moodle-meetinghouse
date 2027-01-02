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
 * Capability definitions for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // View own transcript. Locked to admins only as of v1.20.0; the
    // capability is retained for future role-based grants but no
    // archetype receives it by default.
    'local/meetinghouse_transcript:resetstudentpassword' => [
        'riskbitmask' => RISK_PERSONAL | RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    'local/meetinghouse_transcript:viewown' => [
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
    // View other users' transcripts. Locked to manager only as of
    // v1.20.0 (was teacher/editingteacher/manager).
    'local/meetinghouse_transcript:viewothers' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // View all transcripts site-wide (registrars, admins).
    'local/meetinghouse_transcript:viewall' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // The cohort reports a coordinator reaches from their dashboard: at-risk,
    // attendance summary, grade distribution, placement results and weekly
    // digest. Holders still see only the cohorts they are mapped to, inside
    // their school; viewall and manage holders pass without it.
    'local/meetinghouse_transcript:viewcohortreports' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Generate transcripts. Locked to manager only as of v1.20.0
    // (was teacher/editingteacher/manager).
    'local/meetinghouse_transcript:generate' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Bulk generate for groups/cohorts.
    'local/meetinghouse_transcript:bulkgenerate' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Manage branding and template settings.
    'local/meetinghouse_transcript:manage' => [
        'riskbitmask' => RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Submit absence reports (students).
    'local/meetinghouse_transcript:reportabsence' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Review and manage absence reports (coordinators+).
    'local/meetinghouse_transcript:manageabsences' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Submit info change requests (students).
    'local/meetinghouse_transcript:requestinfochange' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],
    // Review and apply info change requests (PM+).
    'local/meetinghouse_transcript:reviewinfochange' => [
        'riskbitmask' => RISK_PERSONAL | RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Exam scheme system.

    // Create, edit, delete exam schemes (admin/coordinator).
    'local/meetinghouse_transcript:manageexamschemes' => [
        'riskbitmask' => RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Arrange exam sittings: dates, times, rooms, grade entry and
    // invigilators. Viewing the schedule needs no capability once it is
    // published; this is only the builder's right.
    'local/meetinghouse_transcript:manageexamschedule' => [
        'riskbitmask' => RISK_CONFIG,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Write quiz open and close times, passwords and group access in
    // bulk. Data loss risk because a wrong window can shut students out
    // of a live exam.
    'local/meetinghouse_transcript:manageexamsettings' => [
        'riskbitmask' => RISK_CONFIG | RISK_DATALOSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Schedule a makeup exam for one student. Held on the whole site it
    // covers every class of the holder's school; held in a course, the
    // holder's own classes there. The teacher archetype is left out: the
    // client role shares it.
    'local/meetinghouse_transcript:schedulemakeups' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes' => [
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],

    // Enter scores into exam grade cells (teachers).
    'local/meetinghouse_transcript:enterexamgrades' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],

    // Unlock a locked grade cell (coordinator/admin).
    'local/meetinghouse_transcript:unlockexamgrades' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Count an exam score as zero for an academic integrity breach, and lift that.
    'local/meetinghouse_transcript:flagintegrity' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Release/un-release a scheme to students (coordinator/admin).
    'local/meetinghouse_transcript:releaseexamgrades' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // View students' exam grades (teachers see their own groups; admin sees all).
    'local/meetinghouse_transcript:viewexamgrades' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],

    // Exam review reports (post-attempt analytics).

    // View own student-tier exam review report.
    'local/meetinghouse_transcript:viewexamreview_student' => [
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'student' => CAP_ALLOW,
        ],
    ],

    // View teacher-tier class-level exam review report.
    'local/meetinghouse_transcript:viewexamreview_teacher' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager' => CAP_ALLOW,
        ],
    ],

    // View coordinator-tier cohort-level exam review report.
    'local/meetinghouse_transcript:viewexamreview_coordinator' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // View admin-tier psychometric and item-level exam review report.
    'local/meetinghouse_transcript:viewexamreview_admin' => [
        'riskbitmask' => RISK_PERSONAL | RISK_CONFIG,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Rate the students of a class one teaches, for the client report. Held in
    // the course; which classes are one's own is decided by class_ratings.
    'local/meetinghouse_transcript:giveclassratings' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes' => [
            'teacher' => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
        ],
    ],
    // The office's side of the same: ask teachers for ratings, set the scale,
    // and write the office's own notes in the client report. Apart from
    // viewclientreport, which a client's contact holds to read the report.
    'local/meetinghouse_transcript:manageclassratings' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Generate the client report (admin-only, per-client multi-cohort PDF).
    'local/meetinghouse_transcript:viewclientreport' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Dismiss / un-dismiss a student from a cohort. Manager-only by
    // default; coordinators can be given it through a role override.
    // Carries the personal-risk bit because it changes a
    // student's active status in the program.
    'local/meetinghouse_transcript:dismissstudent' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Record / amend an official IELTS test result for a student.
    // Coordinators can be given it through a role override; managers
    // get it through the manager archetype.
    'local/meetinghouse_transcript:recordieltsresult' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // English exams register. Viewing shows scores but never score report
    // files or report numbers, which carry passport numbers and photos.
    'local/meetinghouse_transcript:viewextexams' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // Entering a result never verifies it (ruling X6), so managing and
    // verifying are separate capabilities.
    'local/meetinghouse_transcript:manageextexams' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // The center mark: only effective for members of the student's own
    // school, with no site admin pass (ruling X1).
    'local/meetinghouse_transcript:verifyextexamcenter' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'manager' => CAP_ALLOW,
        ],
    ],
    // The NELT mark. Site admins pass without it; NELT grants it by hand to
    // a role of its own, so no role carries it by default. Not even the
    // manager archetype: schools hold the stock Manager role, and a
    // school's own staff placing the NELT mark would defeat ruling X1.
    'local/meetinghouse_transcript:verifyextexamnet' => [
        'riskbitmask' => RISK_PERSONAL,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
    // A student's own results page, with the score report upload. The
    // authenticated user gets it because public registrants hold only a
    // course role, yet ruling X11 asks them to upload their report after
    // signing in; the page only ever shows the viewer's own rows.
    'local/meetinghouse_transcript:reportownextexam' => [
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [
            'student' => CAP_ALLOW,
            'user' => CAP_ALLOW,
        ],
    ],
];
