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
 * Admin settings for local_meetinghouse_transcript.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_meetinghouse_transcript', get_string('pluginname', 'local_meetinghouse_transcript'));

    // Institutional branding.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/branding_heading',
        get_string('branding', 'local_meetinghouse_transcript'),
        get_string('branding_desc', 'local_meetinghouse_transcript')
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/institution',
        get_string('institution_name', 'local_meetinghouse_transcript'),
        get_string('institution_name_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configstoredfile(
        'local_meetinghouse_transcript/logo',
        get_string('logo', 'local_meetinghouse_transcript'),
        get_string('logo_desc', 'local_meetinghouse_transcript'),
        'logo',
        0,
        ['accepted_types' => ['.png', '.jpg', '.jpeg']]
    ));

    $settings->add(new admin_setting_configstoredfile(
        'local_meetinghouse_transcript/certlogo',
        get_string('certlogo', 'local_meetinghouse_transcript'),
        get_string('certlogo_desc', 'local_meetinghouse_transcript'),
        'certlogo',
        0,
        ['accepted_types' => ['.png', '.jpg', '.jpeg']]
    ));

    $settings->add(new admin_setting_configcolourpicker(
        'local_meetinghouse_transcript/headercolor',
        get_string('header_color', 'local_meetinghouse_transcript'),
        get_string('header_color_desc', 'local_meetinghouse_transcript'),
        '#003366'
    ));

    $settings->add(new admin_setting_configcolourpicker(
        'local_meetinghouse_transcript/accentcolor',
        get_string('accent_color', 'local_meetinghouse_transcript'),
        get_string('accent_color_desc', 'local_meetinghouse_transcript'),
        '#0066CC'
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/footertext',
        get_string('footer_text', 'local_meetinghouse_transcript'),
        get_string('footer_text_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/samebranding',
        get_string('samebranding', 'local_meetinghouse_transcript'),
        get_string('samebranding_desc', 'local_meetinghouse_transcript'),
        0
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/onepage',
        get_string('onepage', 'local_meetinghouse_transcript'),
        get_string('onepage_desc', 'local_meetinghouse_transcript'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/validyears',
        get_string('validyears', 'local_meetinghouse_transcript'),
        get_string('validyears_desc', 'local_meetinghouse_transcript'),
        0,
        PARAM_INT
    ));

    // Default fields.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/fields_heading',
        get_string('default_fields', 'local_meetinghouse_transcript'),
        get_string('default_fields_desc', 'local_meetinghouse_transcript')
    ));

    $fieldchoices = \local_meetinghouse_transcript\field_manager::get_field_menu();
    $defaults = \local_meetinghouse_transcript\field_manager::get_default_fields();

    $settings->add(new admin_setting_configmulticheckbox(
        'local_meetinghouse_transcript/default_fields',
        get_string('default_fields', 'local_meetinghouse_transcript'),
        get_string('default_fields_setting_desc', 'local_meetinghouse_transcript'),
        array_fill_keys($defaults, 1),
        $fieldchoices
    ));

    // Verification.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/verify_heading',
        get_string('verification', 'local_meetinghouse_transcript'),
        ''
    ));

    // Off unless chosen: the page shows a student's name to whoever holds the code.
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/publicverify',
        get_string('publicverify', 'local_meetinghouse_transcript'),
        get_string('publicverify_desc', 'local_meetinghouse_transcript'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/verifyurl',
        get_string('verify_url', 'local_meetinghouse_transcript'),
        get_string('verify_url_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_URL
    ));

    // Risk thresholds.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/formerrole_heading',
        get_string('formerrole_heading', 'local_meetinghouse_transcript'),
        get_string('formerrole_heading_desc', 'local_meetinghouse_transcript')
    ));

    $roleoptions = [0 => get_string('formerrole_none', 'local_meetinghouse_transcript')];
    foreach (role_get_names(null, ROLENAME_ORIGINAL) as $r) {
        $roleoptions[$r->id] = $r->localname;
    }
    $settings->add(new admin_setting_configselect(
        'local_meetinghouse_transcript/completedroleid',
        get_string('completedroleid', 'local_meetinghouse_transcript'),
        get_string('completedroleid_desc', 'local_meetinghouse_transcript'),
        0,
        $roleoptions
    ));

    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/risk_heading',
        get_string('risk_thresholds', 'local_meetinghouse_transcript'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/risk_attendance',
        get_string('risk_attendance_threshold', 'local_meetinghouse_transcript'),
        get_string('risk_attendance_threshold_desc', 'local_meetinghouse_transcript'),
        80,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/risk_grade',
        get_string('risk_grade_threshold', 'local_meetinghouse_transcript'),
        get_string('risk_grade_threshold_desc', 'local_meetinghouse_transcript'),
        60,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/risk_behavior',
        get_string('risk_behavior_threshold', 'local_meetinghouse_transcript'),
        get_string('risk_behavior_threshold_desc', 'local_meetinghouse_transcript'),
        90,
        PARAM_INT
    ));

    // One program's dismissal rules became settings; the defaults are those rules.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/dismissal_heading',
        get_string('dismissal_heading', 'local_meetinghouse_transcript'),
        get_string('dismissal_heading_desc', 'local_meetinghouse_transcript')
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/dismissal_failstreak',
        get_string('dismissal_failstreak', 'local_meetinghouse_transcript'),
        get_string('dismissal_failstreak_desc', 'local_meetinghouse_transcript'),
        \local_meetinghouse_transcript\dismissal_engine::DEFAULT_FAIL_STREAK,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/dismissal_failtotal',
        get_string('dismissal_failtotal', 'local_meetinghouse_transcript'),
        get_string('dismissal_failtotal_desc', 'local_meetinghouse_transcript'),
        \local_meetinghouse_transcript\dismissal_engine::DEFAULT_FAIL_TOTAL,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/dismissal_absencepct',
        get_string('dismissal_absencepct', 'local_meetinghouse_transcript'),
        get_string('dismissal_absencepct_desc', 'local_meetinghouse_transcript'),
        \local_meetinghouse_transcript\dismissal_engine::DEFAULT_ABSENCE_PCT,
        PARAM_INT
    ));

    // Student feedback. A smaller number is refused, not lowered: fewer than
    // three answers would let a teacher tell who said what.
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/feedback_minimum',
        get_string('feedback_minimum', 'local_meetinghouse_transcript'),
        get_string('feedback_minimum_desc', 'local_meetinghouse_transcript'),
        \local_meetinghouse_transcript\student_feedback::MIN_RESPONSES,
        '/^([3-9]|[1-9][0-9]+)$/'
    ));

    // English exams register.
    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/extexam_heading',
        get_string('extexam_settings', 'local_meetinghouse_transcript'),
        get_string('extexam_settings_desc', 'local_meetinghouse_transcript')
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/extexam_selfreport',
        get_string('extexam_selfreport', 'local_meetinghouse_transcript'),
        get_string(
            'extexam_selfreport_desc',
            'local_meetinghouse_transcript',
            \local_meetinghouse_transcript\extexam\verification::verifier_name()
        ),
        1
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/extexam_verifiername',
        get_string('extexam_verifiername', 'local_meetinghouse_transcript'),
        get_string('extexam_verifiername_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/extexam_verifierfullname',
        get_string('extexam_verifierfullname', 'local_meetinghouse_transcript'),
        get_string('extexam_verifierfullname_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_TEXT
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/extexam_windowmonths',
        get_string('extexam_windowmonths', 'local_meetinghouse_transcript'),
        get_string('extexam_windowmonths_desc', 'local_meetinghouse_transcript'),
        24,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/ieltscourse',
        get_string('ieltscourse', 'local_meetinghouse_transcript'),
        get_string('ieltscourse_extexam_desc', 'local_meetinghouse_transcript'),
        '',
        PARAM_TEXT
    ));

    // Exam review reports.

    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/examrev_heading',
        get_string('examrev_settings_heading', 'local_meetinghouse_transcript'),
        get_string('examrev_settings_desc', 'local_meetinghouse_transcript')
    ));

    // AI commentary sends exam statistics to an outside service, so it ships off and a site
    // admin turns it on with the school's own key (Adam's ruling 1, 2026-11-12).
    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/examrev_commentary_enabled',
        get_string('examrev_commentary_enabled', 'local_meetinghouse_transcript'),
        get_string('examrev_commentary_enabled_desc', 'local_meetinghouse_transcript'),
        0
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_meetinghouse_transcript/anthropic_api_key',
        get_string('examrev_api_key', 'local_meetinghouse_transcript'),
        get_string('examrev_api_key_own_desc', 'local_meetinghouse_transcript'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_meetinghouse_transcript/anthropic_model',
        get_string('examrev_model', 'local_meetinghouse_transcript'),
        get_string('examrev_model_desc', 'local_meetinghouse_transcript'),
        'claude-sonnet-4-6',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_heading(
        'local_meetinghouse_transcript/examschedule_heading',
        get_string('sched_settings_heading', 'local_meetinghouse_transcript'),
        get_string('sched_settings_heading_desc', 'local_meetinghouse_transcript')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/examschedule_published',
        get_string('sched_setting_published', 'local_meetinghouse_transcript'),
        get_string('sched_setting_published_desc', 'local_meetinghouse_transcript'),
        0
    ));

    $previewlock = new admin_setting_configcheckbox(
        'local_meetinghouse_transcript/exampreviewlock',
        get_string('previewlock', 'local_meetinghouse_transcript'),
        get_string('previewlock_desc', 'local_meetinghouse_transcript'),
        0
    );
    $previewlock->set_updatedcallback('\local_meetinghouse_transcript\exam_preview_lock::reconcile');
    $settings->add($previewlock);

    $settings->add(new \local_meetinghouse_transcript\admin\setting_examtimetable(
        'local_meetinghouse_transcript/examtimetable',
        get_string('sched_setting_timetable', 'local_meetinghouse_transcript'),
        get_string('sched_setting_timetable_desc', 'local_meetinghouse_transcript'),
        \local_meetinghouse_transcript\exam_schedule_engine::DEFAULT_TIMETABLE,
        PARAM_RAW,
        60,
        6
    ));

    $ADMIN->add('localplugins', $settings);

    // Add navigation link in the reports section for easy access.
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_index',
        get_string('pluginname', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/index.php'),
        'local/meetinghouse_transcript:generate'
    ));

    // Exam scheme system - admin pages.
    $ADMIN->add('reports', new admin_externalpage(
        'local_meetinghouse_transcript_exam_schemes',
        get_string('examschemes', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/exam_schemes.php'),
        'local/meetinghouse_transcript:manageexamschemes'
    ));
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_release_grades',
        get_string('es_rg_title', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/release_grades.php'),
        'local/meetinghouse_transcript:releaseexamgrades'
    ));

    // Exam review report system - flag quizzes as exams.
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_examrev_flag',
        get_string('examrev_flag_title', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/examrev_flag_quizzes.php'),
        'local/meetinghouse_transcript:viewexamreview_admin'
    ));

    // Exam review report system - admin psychometrics page.
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_examrev_admin',
        get_string('examrev_admin_title', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/admin_exam_psychometrics.php'),
        'local/meetinghouse_transcript:viewexamreview_admin'
    ));

    // Client report - admin-only, per-client multi-cohort PDF.
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_client_report',
        get_string('cr_client_report', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/client_report.php'),
        'local/meetinghouse_transcript:viewclientreport'
    ));

    // Asking teachers for their ratings of a class, for the client report.
    $ADMIN->add('reports', new admin_externalpage(
        'local_meetinghouse_transcript_class_rating_requests',
        get_string('crate_requests', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/class_rating_requests.php'),
        'local/meetinghouse_transcript:manageclassratings'
    ));

    // Student dismissals - coordinators / managers.
    $ADMIN->add('reports', new admin_externalpage(
        'local_meetinghouse_transcript_dismissals',
        get_string('dismiss_pagetitle', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/dismissals.php'),
        'local/meetinghouse_transcript:dismissstudent'
    ));

    // Bringing a student back, by the same people who record dismissals.
    $ADMIN->add('reports', new admin_externalpage(
        'local_meetinghouse_transcript_returns',
        get_string('return_pagetitle', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/returns.php'),
        'local/meetinghouse_transcript:dismissstudent'
    ));

    // English exams register - replaces the IELTS results entry.
    $ADMIN->add('reports', new admin_externalpage(
        'mh_transcript_extexams',
        get_string('extexam_register', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/extexams.php'),
        'local/meetinghouse_transcript:viewextexams'
    ));

    $ADMIN->add('reports', new admin_externalpage(
        'local_meetinghouse_transcript_scales',
        get_string('rscale_manage', 'local_meetinghouse_transcript'),
        new moodle_url('/local/meetinghouse_transcript/scales_manage.php'),
        'local/meetinghouse_transcript:manageexamschemes'
    ));
}
