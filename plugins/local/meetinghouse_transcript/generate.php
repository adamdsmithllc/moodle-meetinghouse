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
 * Generate transcript page.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();

$context = context_system::instance();
require_capability('local/meetinghouse_transcript:generate', $context);

$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/meetinghouse_transcript/generate.php'));
$PAGE->set_title(get_string('generate_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_heading(get_string('generate_transcript', 'local_meetinghouse_transcript'));
$PAGE->set_pagelayout('admin');

// A school member with no cohorts to pick from gets the notice instead of
// an empty form, the same as the report pages.
if (\local_meetinghouse_transcript\school_scope::is_empty()) {
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('generate_transcript', 'local_meetinghouse_transcript'));
    echo $OUTPUT->notification(\local_meetinghouse_transcript\school_scope::empty_notice(), 'info');
    echo $OUTPUT->footer();
    exit;
}

$form = new \local_meetinghouse_transcript\form\generate_form();

if ($form->is_cancelled()) {
    redirect(new moodle_url('/local/meetinghouse_transcript/index.php'));
}

if ($data = $form->get_data()) {
    // Active fields.
    $activefields = [];
    foreach ($data->fields ?? [] as $key => $val) {
        if ($val) {
            $activefields[] = $key;
        }
    }

    // Course IDs (empty = all enrolled).
    $courseids = !empty($data->courseids) ? (array) $data->courseids : [];

    // Collect user IDs based on mode.
    $userids = [];

    switch ($data->mode) {
        case 'user':
            $userids = is_array($data->userids) ? $data->userids : [$data->userids];
            // A school member may only post students of their own school;
            // any other id is refused outright rather than silently dropped,
            // because it can only arrive by crafting the request.
            foreach ($userids as $userid) {
                if (!\local_meetinghouse_transcript\school_scope::can_see_user((int) $userid)) {
                    throw new moodle_exception(
                        'nopermissions',
                        'error',
                        '',
                        get_string('noperm_user', 'local_meetinghouse_transcript')
                    );
                }
            }
            break;
        case 'cohort':
            global $DB;
            // The posted cohort id is trusted only inside the viewer's
            // school; another school's id yields nobody, like a cohort
            // that does not exist.
            if (!\local_meetinghouse_transcript\school_scope::can_see_cohort((int) $data->cohortid)) {
                throw new moodle_exception(
                    'nopermissions',
                    'error',
                    '',
                    get_string('noperm_cohort', 'local_meetinghouse_transcript')
                );
            }
            $userids = $DB->get_fieldset_select(
                'cohort_members',
                'userid',
                'cohortid = ?',
                [$data->cohortid]
            );
            break;
        case 'group':
            global $DB;
            // A group is in reach when one of the school's students sits
            // in it; a group that spans schools yields only the viewer's
            // own students.
            [$scopesql, $params] = \local_meetinghouse_transcript\school_scope::user_in_sql('gm.userid', 'gg');
            $params['groupid'] = (int) $data->groupid;
            $userids = $DB->get_fieldset_sql(
                "SELECT gm.userid FROM {groups_members} gm WHERE gm.groupid = :groupid"
                . ($scopesql === '' ? '' : " AND $scopesql"),
                $params
            );
            if (!$userids && \local_meetinghouse_transcript\school_scope::is_scoped()) {
                throw new moodle_exception(
                    'nopermissions',
                    'error',
                    '',
                    get_string('noperm_group', 'local_meetinghouse_transcript')
                );
            }
            break;
    }

    $userids = array_filter($userids);
    if (empty($userids)) {
        redirect(
            new moodle_url('/local/meetinghouse_transcript/generate.php'),
            get_string('error_no_students', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }

    switch ($data->format) {
        case 'pdf':
            local_meetinghouse_transcript_generate_pdf($userids, $courseids, $activefields, !empty($data->individual_pdfs));
            break;
        case 'certificate':
            local_meetinghouse_transcript_generate_certificates($userids, $courseids, $activefields);
            break;
        case 'screen':
            // Recorded here once, as the PDF path does, so the view can be reloaded and
            // bookmarked without a new code and a new issue row each time.
            $codes = [];
            foreach ($userids as $userid) {
                $codes[] = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
                local_meetinghouse_transcript_record_issue((int) $userid, end($codes), 'screen', $activefields, $courseids);
            }
            $params = [
                'users' => implode(',', $userids),
                'codes' => implode(',', $codes),
                'fields' => implode(',', $activefields),
            ];
            if (!empty($courseids)) {
                $params['courses'] = implode(',', $courseids);
            }
            redirect(new moodle_url('/local/meetinghouse_transcript/view.php', $params));
            break;
        case 'csv':
            local_meetinghouse_transcript_generate_csv($userids, $courseids, $activefields);
            break;
    }
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('generate_transcript', 'local_meetinghouse_transcript'));
$form->display();
echo $OUTPUT->footer();

/**
 * Sends transcript PDFs, one file or a zip of individual files.
 *
 * @param array $userids Student user ids
 * @param array $courseids Course ids to include
 * @param array $fields Active field keys
 * @param bool $individual Whether each student gets a separate PDF
 * @return void
 */
function local_meetinghouse_transcript_generate_pdf(array $userids, array $courseids, array $fields, bool $individual): void {
    if (count($userids) === 1) {
        // Single student PDF.
        $userid = reset($userids);
        $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
        $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
        $schoolid = \local_meetinghouse_transcript\issued_documents::issuing_school((int) $userid);
        $pdf = new \local_meetinghouse_transcript\transcript_pdf($data, $fields, $verifycode, $schoolid);
        $content = $pdf->render();
        local_meetinghouse_transcript_record_issue($userid, $verifycode, 'pdf', $fields, $courseids, $content, $schoolid);

        $filename = clean_filename('transcript_' . ($data['student']->name_en ?? 'student') . '.pdf');
        local_meetinghouse_transcript_send_pdf($content, $filename);
    } else if (!$individual) {
        // One file for the whole set, each student from a fresh page.
        $pdf = null;
        foreach ($userids as $userid) {
            $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
            if (empty($data['student'])) {
                continue;
            }
            $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
            $schoolid = \local_meetinghouse_transcript\issued_documents::issuing_school((int) $userid);
            // One file for them all, and one of each student's own to keep.
            $own = new \local_meetinghouse_transcript\transcript_pdf($data, $fields, $verifycode, $schoolid);
            local_meetinghouse_transcript_record_issue($userid, $verifycode, 'pdf', $fields, $courseids, $own->render(), $schoolid);

            $pdf ??= new \local_meetinghouse_transcript\transcript_pdf($data, $fields, $verifycode, $schoolid);
            $pdf->add_student($data, $verifycode, $schoolid);
        }
        if (!$pdf) {
            redirect(
                new moodle_url('/local/meetinghouse_transcript/generate.php'),
                get_string('error_no_students', 'local_meetinghouse_transcript'),
                null,
                \core\output\notification::NOTIFY_ERROR
            );
        }
        local_meetinghouse_transcript_send_pdf($pdf->content(), clean_filename('transcripts_' . date('Y-m-d') . '.pdf'));
    } else {
        // Multiple students  -  zip of individual PDFs.
        $tmpdir = make_request_directory();

        foreach ($userids as $userid) {
            $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
            if (empty($data['student'])) {
                continue;
            }
            $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
            $schoolid = \local_meetinghouse_transcript\issued_documents::issuing_school((int) $userid);
            $pdf = new \local_meetinghouse_transcript\transcript_pdf($data, $fields, $verifycode, $schoolid);
            $content = $pdf->render();
            local_meetinghouse_transcript_record_issue($userid, $verifycode, 'pdf', $fields, $courseids, $content, $schoolid);

            $filename = local_meetinghouse_transcript_batch_filename(
                $tmpdir,
                $data['student']->name_en ?? 'student_' . $userid,
                (int) $userid,
                '_transcript.pdf'
            );
            file_put_contents($tmpdir . '/' . $filename, $content);
        }

        local_meetinghouse_transcript_deliver_zip($tmpdir, 'transcripts_' . date('Y-m-d'));
    }
}

/**
 * Sends certificate PDFs, one file or a zip.
 *
 * @param array $userids Student user ids
 * @param array $courseids Course ids to include
 * @param array $fields Active field keys
 * @return void
 */
function local_meetinghouse_transcript_generate_certificates(array $userids, array $courseids, array $fields): void {
    if (count($userids) === 1) {
        $userid = reset($userids);
        $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
        $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
        $schoolid = \local_meetinghouse_transcript\issued_documents::issuing_school((int) $userid);
        $pdf = new \local_meetinghouse_transcript\certificate_pdf($data, $verifycode, $schoolid);
        $content = $pdf->render();
        local_meetinghouse_transcript_record_issue($userid, $verifycode, 'certificate', $fields, $courseids, $content, $schoolid);

        $filename = clean_filename('certificate_' . ($data['student']->name_en ?? 'student') . '.pdf');
        local_meetinghouse_transcript_send_pdf($content, $filename);
    } else {
        $tmpdir = make_request_directory();

        foreach ($userids as $userid) {
            $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
            if (empty($data['student'])) {
                continue;
            }

            $verifycode = \local_meetinghouse_transcript\transcript_pdf::generate_verify_code();
            $schoolid = \local_meetinghouse_transcript\issued_documents::issuing_school((int) $userid);
            $pdf = new \local_meetinghouse_transcript\certificate_pdf($data, $verifycode, $schoolid);
            $content = $pdf->render();
            local_meetinghouse_transcript_record_issue(
                $userid,
                $verifycode,
                'certificate',
                $fields,
                $courseids,
                $content,
                $schoolid
            );

            $filename = local_meetinghouse_transcript_batch_filename(
                $tmpdir,
                $data['student']->name_en ?? 'student_' . $userid,
                (int) $userid,
                '_certificate.pdf'
            );
            file_put_contents($tmpdir . '/' . $filename, $content);
        }

        local_meetinghouse_transcript_deliver_zip($tmpdir, 'certificates_' . date('Y-m-d'));
    }
}

/**
 * Sends the transcripts as a CSV download.
 *
 * @param array $userids Student user ids
 * @param array $courseids Course ids to include
 * @param array $fields Active field keys
 * @return void
 */
function local_meetinghouse_transcript_generate_csv(array $userids, array $courseids, array $fields): void {
    global $CFG;
    require_once($CFG->libdir . '/csvlib.class.php');

    $writer = new \csv_export_writer();
    $writer->set_filename('transcripts_' . date('Y-m-d'));

    // Build headers.
    $headers = [get_string('csv_student_name_en', 'local_meetinghouse_transcript')];
    if (in_array('native_name', $fields)) {
        $headers[] = get_string('csv_name_native', 'local_meetinghouse_transcript');
    }
    if (in_array('id_type', $fields)) {
        $headers[] = get_string('id_type', 'local_meetinghouse_transcript');
    }
    if (in_array('id_number', $fields)) {
        $headers[] = get_string('id_number', 'local_meetinghouse_transcript');
    }
    if (in_array('group_name', $fields)) {
        $headers[] = get_string('cohort', 'local_meetinghouse_transcript');
    }
    if (in_array('program_dates', $fields)) {
        $headers[] = get_string('program_start', 'local_meetinghouse_transcript');
        $headers[] = get_string('program_end', 'local_meetinghouse_transcript');
    }
    if (in_array('placement_cefr', $fields)) {
        $headers[] = get_string('csv_placement_cefr', 'local_meetinghouse_transcript');
    }
    if (in_array('placement_gse', $fields)) {
        $headers[] = get_string('csv_placement_gse', 'local_meetinghouse_transcript');
    }
    if (in_array('placement_ielts', $fields)) {
        $headers[] = get_string('csv_placement_ielts', 'local_meetinghouse_transcript');
    }
    if (in_array('placement_toefl', $fields)) {
        $headers[] = get_string('csv_placement_toefl', 'local_meetinghouse_transcript');
    }
    if (in_array('placement_toefl_legacy', $fields)) {
        $headers[] = get_string('csv_placement_toefl_legacy', 'local_meetinghouse_transcript');
    }
    if (in_array('attendance', $fields)) {
        $headers[] = get_string('csv_attendance_pct', 'local_meetinghouse_transcript');
    }
    if (in_array('behavior', $fields)) {
        $headers[] = get_string('behavior_score', 'local_meetinghouse_transcript');
    }
    if (in_array('final_grade', $fields)) {
        $headers[] = get_string('csv_course_grade_pct', 'local_meetinghouse_transcript');
    }
    if (in_array('end_level_cefr', $fields)) {
        $headers[] = get_string('csv_end_cefr', 'local_meetinghouse_transcript');
    }

    $writer->add_data($headers);

    foreach ($userids as $userid) {
        $data = \local_meetinghouse_transcript\data_collector::collect_student_data($userid, $courseids, $fields);
        $student = $data['student'] ?? null;
        if (!$student) {
            continue;
        }

        $row = [$student->name_en];
        if (in_array('native_name', $fields)) {
            $row[] = $student->native_name;
        }
        if (in_array('id_type', $fields)) {
            $row[] = $student->id_type;
        }
        if (in_array('id_number', $fields)) {
            $row[] = $student->id_number;
        }

        if (in_array('group_name', $fields)) {
            $cohortnames = array_map(fn($c) => $c->name, $data['cohorts'] ?? []);
            $row[] = implode(', ', $cohortnames);
        }

        if (in_array('program_dates', $fields)) {
            $dates = $data['program_dates'] ?? null;
            $row[] = $dates && $dates->start_date ? userdate($dates->start_date, '%Y-%m-%d') : '';
            $row[] = $dates && $dates->end_date ? userdate($dates->end_date, '%Y-%m-%d') : '';
        }

        $initial = \local_meetinghouse_transcript\data_collector::get_initial_placement($userid);
        if (in_array('placement_cefr', $fields)) {
            $row[] = $initial ? ($initial->cefr_sub ?? $initial->cefr_computed ?? $initial->cefrlevel ?? '') : '';
        }
        if (in_array('placement_gse', $fields)) {
            $row[] = $initial ? ($initial->gse_computed ?? $initial->gselevel ?? '') : '';
        }
        $orna = fn($score) => \local_meetinghouse_transcript\transcript_pdf::score_or_na((string) $score);
        if (in_array('placement_ielts', $fields)) {
            $row[] = $orna($initial->ielts ?? '');
        }
        if (in_array('placement_toefl', $fields)) {
            $row[] = $orna($initial->toefl ?? '');
        }
        if (in_array('placement_toefl_legacy', $fields)) {
            $row[] = $orna($initial->toefl_legacy ?? '');
        }

        $overallatt = \local_meetinghouse_transcript\data_collector::get_overall_attendance($userid, $courseids);
        if (in_array('attendance', $fields)) {
            $row[] = $overallatt->attendance_pct;
        }

        // Aggregate behavior and grades across courses.
        $totalbeh = 0;
        $totalgrade = 0;
        $ccount = count($data['courses'] ?? []);
        foreach ($data['courses'] ?? [] as $c) {
            $totalbeh += $c->behavior->behavior_score ?? 100;
            $totalgrade += $c->grades->course_total->pct ?? 0;
        }
        if (in_array('behavior', $fields)) {
            $row[] = $ccount ? round($totalbeh / $ccount, 1) : '';
        }
        if (in_array('final_grade', $fields)) {
            $row[] = $ccount ? round($totalgrade / $ccount, 1) : '';
        }

        $current = \local_meetinghouse_transcript\data_collector::get_current_placement($userid);
        if (in_array('end_level_cefr', $fields)) {
            $row[] = $current ? ($current->cefr_computed ?? $current->cefrlevel ?? '') : '';
        }

        $writer->add_data($row);
        local_meetinghouse_transcript_record_issue(
            $userid,
            \local_meetinghouse_transcript\transcript_pdf::generate_verify_code(),
            'csv',
            $fields,
            $courseids
        );
    }

    $writer->download_file();
    die();
}

/**
 * Records an issued transcript and its verify code.
 *
 * @param int $userid Student user id
 * @param string $verifycode Verify code
 * @param string $format Output format
 * @param array $fields Active field keys
 * @param array $courseids Course ids it was limited to
 * @param string $content The PDF, when it is one
 * @param int|null $schoolid The school whose name is on it, when it is on paper
 * @return void
 */
function local_meetinghouse_transcript_record_issue(
    int $userid,
    string $verifycode,
    string $format,
    array $fields,
    array $courseids,
    string $content = '',
    ?int $schoolid = null
): void {
    \local_meetinghouse_transcript\issued_documents::record(
        $userid,
        $verifycode,
        $format,
        $fields,
        $content,
        ['courseids' => $courseids, 'schoolid' => $schoolid]
    );
}

/**
 * Sends a PDF to the browser and stops.
 *
 * @param string $content PDF content
 * @param string $filename Download file name
 * @return void
 */
function local_meetinghouse_transcript_send_pdf(string $content, string $filename): void {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($content));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $content;
    die();
}

/**
 * A file name in a batch folder that no other student in the batch holds:
 * two students can share a full name, and the second must not overwrite
 * the first.
 *
 * @param string $dir Batch folder
 * @param string $name Student name
 * @param int $userid Student user id
 * @param string $suffix File name suffix
 * @return string
 */
function local_meetinghouse_transcript_batch_filename(string $dir, string $name, int $userid, string $suffix): string {
    // Compared without case, since Windows and macOS unzip "Ali Hassan"
    // and "ali hassan" onto one file.
    $taken = array_map(fn($f) => \core_text::strtolower(basename($f)), glob($dir . '/*') ?: []);
    $filename = clean_filename($name . $suffix);
    if (in_array(\core_text::strtolower($filename), $taken, true)) {
        $filename = clean_filename($name . '_' . $userid . $suffix);
    }
    return $filename;
}

/**
 * Zips the PDFs in a folder, sends the zip and stops.
 *
 * @param string $dir Folder holding the PDFs
 * @param string $zipname Zip file name without extension
 * @return void
 */
function local_meetinghouse_transcript_deliver_zip(string $dir, string $zipname): void {
    if (!glob($dir . '/*.pdf')) {
        redirect(
            new moodle_url('/local/meetinghouse_transcript/generate.php'),
            get_string('error_no_students', 'local_meetinghouse_transcript'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    // Built inside the run's own folder: a shared name in the temp folder
    // let two runs on the same day swap or delete each other's archive.
    $zippath = $dir . '/' . $zipname . '.zip';
    $zip = new \ZipArchive();
    $zip->open($zippath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    foreach (glob($dir . '/*.pdf') as $file) {
        $zip->addFile($file, basename($file));
    }
    $zip->close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($zippath) . '"');
    header('Content-Length: ' . filesize($zippath));
    readfile($zippath);

    @unlink($zippath);
    array_map('unlink', glob($dir . '/*'));
    @rmdir($dir);
    die();
}
