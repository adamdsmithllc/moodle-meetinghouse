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
 * Exportable rendering of the admin-tier exam psychometric report.
 *
 * Produces a single self-contained document covering every admin
 * subpage (dashboard, items, distractors, timing, subscales, bank,
 * cross-cohort, cut score, outliers), including any cached LLM
 * commentary for each of those scopes.
 *
 * Two flavours are supported:
 *   identified   full report, student names as stored
 *   anonymised   every student replaced by a stable per-exam code,
 *                userids stripped, and cached commentary text scrubbed
 *                of any name belonging to an attempter of this exam
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\examreview;

/**
 * Exportable rendering of the admin-tier exam psychometric report.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class report_export {
    /** @var string Prefix used for anonymised candidate codes. */
    public const CODE_PREFIX = 'C';

    /**
     * Section registry: view key => [label string key, commentary scope].
     * Order here is the order of the exported document.
     */
    public const SECTIONS = [
        'landing'     => ['examrev_exp_sec_landing', 'admin_landing'],
        'items'       => ['examrev_exp_sec_items', 'admin'],
        'distractors' => ['examrev_exp_sec_distractors', 'admin_distractors'],
        'timing'      => ['examrev_exp_sec_timing', 'admin_timing'],
        'subscales'   => ['examrev_exp_sec_subscales', 'admin_subscales'],
        'bank'        => ['examrev_exp_sec_bank', 'admin_bank'],
        'cohorts'     => ['examrev_exp_sec_cohorts', 'admin_cohorts'],
        'cutscore'    => ['examrev_exp_sec_cutscore', 'admin_cutscore'],
        'aberrant'    => ['examrev_exp_sec_aberrant', 'admin_aberrant'],
    ];

    /** @var array Cached pseudonym map per quizid. */
    private static array $codecache = [];

    // Public entry points.

    /**
     * One of this plugin's strings.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, $a = null): string {
        return get_string($key, 'local_meetinghouse_transcript', $a);
    }

    /**
     * The title of one section of the exported document.
     *
     * @param string $view a key of SECTIONS
     * @return string
     */
    public static function section_label(string $view): string {
        return isset(self::SECTIONS[$view]) ? self::str(self::SECTIONS[$view][0]) : $view;
    }

    /**
     * The per-exam code that stands for one student wherever a name must not
     * appear: the anonymized export and anything sent to the commentary service.
     *
     * @param int $quizid
     * @param int $userid
     * @return string
     */
    public static function student_code(int $quizid, int $userid): string {
        $map = self::pseudonym_map($quizid);
        return $map['codes'][$userid] ?? self::CODE_PREFIX . '-anon';
    }

    /**
     * Put students' names back where commentary refers to them by code.
     *
     * The commentary service only ever receives codes, so the cached text
     * carries codes; staff reading it on this site see the names instead.
     * The codes are read through the list saved with the text, never the
     * exam's current list: a code is a rank among the attempters, and the
     * rank of a student moves whenever an attempt is added or purged.
     *
     * @param mixed $commentary decoded commentary: object, array or string
     * @param array $codes code => userid, as saved when the text was generated
     * @return mixed a copy of the same shape
     */
    public static function restore_names($commentary, array $codes) {
        global $DB;

        if (empty($codes)) {
            return $commentary;
        }
        // Straight from the user table: a student whose attempt has since been
        // purged is still the student this text was written about.
        $namefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        $users = $DB->get_records_list('user', 'id', array_values(array_unique($codes)), '', "id, $namefields");
        $names = [];
        foreach ($codes as $code => $userid) {
            if (isset($users[$userid])) {
                $names[$code] = fullname($users[$userid]);
            }
        }
        return self::replace_codes($commentary, $names);
    }

    /**
     * Rewrite the codes a commentary was generated with into the codes the
     * anonymized export prints today, so its text and its tables agree.
     *
     * @param mixed $commentary decoded commentary: object, array or string
     * @param array $codes code => userid, as saved when the text was generated
     * @param array $map the export's pseudonym map
     * @return mixed a copy of the same shape
     */
    private static function recode($commentary, array $codes, array $map) {
        if (empty($codes)) {
            return $commentary;
        }
        $current = [];
        foreach ($codes as $code => $userid) {
            // No code today means the attempt left the report; the old code must
            // not stay, because another student may hold that number now.
            $current[$code] = $map['codes'][$userid] ?? self::str('examrev_exp_redacted');
        }
        return self::replace_codes($commentary, $current);
    }

    /**
     * Replace student codes in every string of a commentary.
     *
     * Only the codes listed are touched, and all in one pass: anything else
     * shaped like a code (a class called C101) is left as written, and a
     * replacement that is itself a code is never replaced a second time.
     *
     * @param mixed $commentary decoded commentary: object, array or string
     * @param array $replacements code => text to put in its place
     * @return mixed a copy of the same shape
     */
    private static function replace_codes($commentary, array $replacements) {
        if (empty($replacements)) {
            return $commentary;
        }
        $pattern = '/(?<![\p{L}\p{N}])' . preg_quote(self::CODE_PREFIX, '/') . '\d{3,}(?![\p{L}\p{N}])/u';
        $walk = function ($v) use (&$walk, $replacements, $pattern) {
            if (is_string($v)) {
                $res = preg_replace_callback($pattern, fn($m) => $replacements[$m[0]] ?? $m[0], $v);
                return $res ?? $v;
            }
            if (is_array($v)) {
                return array_map($walk, $v);
            }
            if (is_object($v)) {
                $copy = new \stdClass();
                foreach (get_object_vars($v) as $k => $inner) {
                    $copy->$k = $walk($inner);
                }
                return $copy;
            }
            return $v;
        };
        return $walk($commentary);
    }

    /**
     * Per-scope commentary availability, for the export options screen.
     *
     * @param int $quizid
     * @param int $cutpct
     * @return array list of ['view','label','scope','has','timegenerated','model']
     */
    public static function commentary_status(int $quizid, int $cutpct = 60): array {
        global $DB;

        $rows = $DB->get_records(
            'local_meetinghouse_transcript_examrev_commentary',
            ['quizid' => $quizid, 'tier' => commentary::TIER_ADMIN]
        );
        $byscope = [];
        foreach ($rows as $r) {
            $byscope[$r->scope . ':' . (int) $r->scopeid] = $r;
        }

        $out = [];
        foreach (self::SECTIONS as $view => $meta) {
            $scopeid = ($meta[1] === 'admin_cutscore') ? $cutpct : 0;
            $key = $meta[1] . ':' . $scopeid;
            $r = $byscope[$key] ?? null;
            $out[] = [
                'view'          => $view,
                'label'         => self::str($meta[0]),
                'scope'         => $meta[1],
                'has'           => $r !== null && !empty($r->bodyjson),
                'timegenerated' => $r ? (int) $r->timegenerated : 0,
                'time_str'      => $r && $r->timegenerated
                    ? userdate(
                        (int) $r->timegenerated,
                        get_string('strftimedatetimeshort', 'langconfig')
                    )
                    : '',
                'model'         => $r ? (string) $r->model : '',
                'gen_url'       => (new \moodle_url(
                    '/local/meetinghouse_transcript/admin_exam_psychometrics.php',
                    ['quizid' => $quizid, 'view' => $view]
                ))->out(false),
            ];
        }
        return $out;
    }

    /**
     * Build the full export as an ordered list of sections.
     *
     * @param int $quizid
     * @param float $cutpct cut score used for the cut-score section
     * @param bool $includepii false to anonymise students
     * @param array $views subset of section keys, empty for all
     * @return array list of ['key','title','html']
     */
    public static function build_sections(
        int $quizid,
        float $cutpct,
        bool $includepii,
        array $views = []
    ): array {

        $map = $includepii ? [] : self::pseudonym_map($quizid);
        $sections = [];

        foreach (self::SECTIONS as $view => $meta) {
            if (!empty($views) && !in_array($view, $views, true)) {
                continue;
            }
            $payload = self::payload_for($view, $quizid, $cutpct);
            if (empty($payload['ready'])) {
                $sections[] = [
                    'key'   => $view,
                    'title' => self::str($meta[0]),
                    'html'  => '<p class="muted">' . s(self::str('examrev_exp_nodata')) . '</p>',
                ];
                continue;
            }
            if (!$includepii) {
                $payload = self::anonymise_payload($view, $payload, $map);
            }
            $body = self::render_section($view, $payload);
            $body .= self::render_commentary($payload, $map, $includepii);
            if (!$includepii) {
                // Belt and braces over the whole assembled section: a
                // name-carrying payload field that anonymise_payload does
                // not know about must still never ship. Bare first names
                // are excluded here so passage characters in item text
                // survive; commentary already had the full scrub above.
                $body = self::scrub_text($body, $map, false);
            }
            $sections[] = [
                'key'   => $view,
                'title' => self::str($meta[0]),
                'html'  => $body,
            ];
        }
        return $sections;
    }

    /**
     * Assemble a standalone HTML document.
     *
     * @param int $quizid
     * @param float $cutpct
     * @param bool $includepii
     * @param array $views
     * @return string
     */
    public static function build_html_document(
        int $quizid,
        float $cutpct,
        bool $includepii,
        array $views = []
    ): string {
        $meta = self::exam_meta($quizid);
        $sections = self::build_sections($quizid, $cutpct, $includepii, $views);

        $title = self::str($includepii ? 'examrev_exp_title' : 'examrev_exp_title_anon', $meta['quizname']);

        $out = '<!DOCTYPE html><html' . get_html_lang() . '><head><meta charset="utf-8">'
            . '<title>' . s($title) . '</title>'
            . '<style>' . self::css() . '</style></head><body>';

        $out .= '<div class="doc">';
        $out .= '<div class="cover">';
        $out .= '<div class="brand">' . s($meta['institution']) . '</div>';
        $out .= '<h1>' . s(self::str('examrev_exp_heading')) . '</h1>';
        $out .= '<h2>' . s($meta['quizname']) . '</h2>';
        $out .= '<table class="meta">';
        $out .= self::cover_rows($meta, $cutpct, $includepii);
        $out .= '</table>';

        if (!$includepii) {
            $out .= '<div class="notice">' . s(self::str('examrev_exp_notice_anon', (object) [
                'first'  => self::CODE_PREFIX . '001',
                'second' => self::CODE_PREFIX . '002',
            ])) . '</div>';
        } else {
            $out .= '<div class="notice warn">' . s(self::str('examrev_exp_notice_ident')) . '</div>';
        }

        $out .= '<h3 class="toch">' . s(self::str('examrev_exp_contents')) . '</h3><ol class="toc">';
        foreach ($sections as $s) {
            $out .= '<li><a href="#s-' . s($s['key']) . '">'
                . s($s['title']) . '</a></li>';
        }
        $out .= '</ol></div>';

        foreach ($sections as $s) {
            $out .= '<div class="section" id="s-' . s($s['key']) . '">';
            $out .= '<h2 class="sech">' . s($s['title']) . '</h2>';
            $out .= $s['html'];
            $out .= '</div>';
        }

        $out .= '<div class="foot">' . s(self::str('examrev_exp_footer', $meta['institution'])) . '</div>';
        $out .= '</div></body></html>';

        return $out;
    }

    /**
     * The cover table rows shared by the HTML and PDF documents.
     *
     * @param array $meta from exam_meta()
     * @param float $cutpct
     * @param bool $includepii
     * @return string
     */
    private static function cover_rows(array $meta, float $cutpct, bool $includepii): string {
        global $USER;
        return self::metarow(self::str('examrev_exp_course'), $meta['coursename'])
            . self::metarow(self::str('examrev_exp_generated'), userdate(time()))
            . self::metarow(self::str('generated_by'), fullname($USER))
            . self::metarow(self::str('examrev_exp_cutused'), format_float($cutpct, 1) . '%')
            . self::metarow(
                self::str('examrev_exp_version'),
                self::str($includepii ? 'examrev_exp_version_ident' : 'examrev_exp_version_anon')
            );
    }

    /**
     * Stream the report to the browser as a downloadable HTML file.
     *
     * @param int $quizid
     * @param float $cutpct
     * @param bool $includepii
     * @param array $views
     */
    public static function stream_html(
        int $quizid,
        float $cutpct,
        bool $includepii,
        array $views = []
    ): void {
        $html = self::build_html_document($quizid, $cutpct, $includepii, $views);
        $name = self::filename($quizid, $includepii, 'html');

        \core\session\manager::write_close();
        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($html));
        header('Cache-Control: private, must-revalidate');
        echo $html;
    }

    /**
     * Stream the report as a PDF built through TCPDF's HTML writer.
     *
     * @param int $quizid
     * @param float $cutpct
     * @param bool $includepii
     * @param array $views
     */
    public static function stream_pdf(
        int $quizid,
        float $cutpct,
        bool $includepii,
        array $views = []
    ): void {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');

        $meta = self::exam_meta($quizid);
        $sections = self::build_sections($quizid, $cutpct, $includepii, $views);

        $pdf = new \pdf('P', 'mm', 'A4');
        $pdf->SetCreator(self::str('pluginname'));
        $pdf->SetAuthor($meta['institution']);
        $pdf->SetTitle(self::str('examrev_exp_title', $meta['quizname']));
        $pdf->SetMargins(12, 18, 12);
        $pdf->SetAutoPageBreak(true, 16);
        $pdf->setHeaderData(
            '',
            0,
            $meta['institution'],
            self::str($includepii ? 'examrev_exp_pdf_ident' : 'examrev_exp_pdf_anon', $meta['quizname'])
        );
        $pdf->setHeaderFont(['helvetica', '', 8]);
        $pdf->setFooterFont(['helvetica', '', 8]);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->AddPage();

        $cover = '<h1 style="color:#003366;">' . s(self::str('examrev_exp_heading')) . '</h1>'
            . '<h2>' . s($meta['quizname']) . '</h2>'
            . '<table cellpadding="3">'
            . self::cover_rows($meta, $cutpct, $includepii)
            . '</table>';
        if (!$includepii) {
            $cover .= '<p style="font-size:8pt;">' . s(self::str('examrev_exp_pdf_notice_anon')) . '</p>';
        } else {
            $cover .= '<p style="font-size:8pt;"><b>' . s(self::str('examrev_exp_internal_only')) . '</b> '
                . s(self::str('examrev_exp_pdf_notice_ident')) . '</p>';
        }
        $pdf->writeHTML($cover, true, false, true, false, '');

        foreach ($sections as $s) {
            $pdf->AddPage();
            $pdf->writeHTML(
                '<h2 style="color:#003366;">' . s($s['title']) . '</h2>'
                . self::pdf_shim($s['html']),
                true,
                false,
                true,
                false,
                ''
            );
        }

        \core\session\manager::write_close();
        $pdf->Output(self::filename($quizid, $includepii, 'pdf'), 'D');
    }

    // Payload routing.

    /**
     * The payload of one admin view.
     *
     * @param string $view
     * @param int $quizid
     * @param float $cutpct
     * @return array
     */
    private static function payload_for(
        string $view,
        int $quizid,
        float $cutpct
    ): array {
        switch ($view) {
            case 'landing':
                return report_renderer::admin_landing_payload($quizid);
            case 'distractors':
                return report_renderer::admin_distractors_payload($quizid);
            case 'timing':
                return report_renderer::admin_timing_payload($quizid);
            case 'subscales':
                return report_renderer::admin_subscales_payload($quizid);
            case 'bank':
                return report_renderer::admin_bank_payload($quizid);
            case 'cohorts':
                return report_renderer::admin_cohorts_payload($quizid);
            case 'cutscore':
                return report_renderer::admin_cutscore_payload($quizid, $cutpct);
            case 'aberrant':
                return report_renderer::admin_aberrant_payload($quizid);
            case 'items':
            default:
                return report_renderer::admin_items_payload($quizid);
        }
    }

    // Anonymization.

    /**
     * Stable userid -> code map for one exam.
     *
     * Codes are assigned by ordering attempters on a salted hash of
     * their userid, so the sequence carries no enrolment, alphabetical
     * or score information, and is identical on every re-export.
     *
     * @param int $quizid
     * @return array ['codes' => [uid => code], 'names' => [uid => fullname]]
     */
    private static function pseudonym_map(int $quizid): array {
        global $DB, $CFG;

        if (isset(self::$codecache[$quizid])) {
            return self::$codecache[$quizid];
        }

        $userids = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {local_meetinghouse_transcript_examrev_attempt}
              WHERE quizid = :qid",
            ['qid' => $quizid]
        );
        if (empty($userids)) {
            $userids = $DB->get_fieldset_sql(
                "SELECT DISTINCT userid
                   FROM {quiz_attempts}
                  WHERE quiz = :qid AND state = 'finished'",
                ['qid' => $quizid]
            );
        }

        // The scrub roster is wider than the code roster: cached commentary
        // can name students whose attempts have since been excluded from the
        // examrev tables, so anyone who ever attempted the quiz must be
        // scrubbable even if they carry no code.
        $everyone = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {quiz_attempts}
              WHERE quiz = :qid",
            ['qid' => $quizid]
        );

        $map = ['codes' => [], 'names' => []];
        if (empty($userids) && empty($everyone)) {
            self::$codecache[$quizid] = $map;
            return $map;
        }

        $salt = $CFG->siteidentifier ?? 'local_meetinghouse_transcript';
        $hashes = [];
        foreach ($userids as $uid) {
            $hashes[(int) $uid] = sha1($salt . '|' . $quizid . '|' . $uid);
        }
        asort($hashes, SORT_STRING);

        $i = 0;
        foreach (array_keys($hashes) as $uid) {
            $i++;
            $map['codes'][$uid] = self::CODE_PREFIX
                . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
        }

        $nameids = array_unique(array_merge(
            array_keys($hashes),
            array_map('intval', $everyone)
        ));
        [$insql, $inparams] = $DB->get_in_or_equal(
            $nameids,
            SQL_PARAMS_NAMED,
            'u'
        );
        // Moodle's fullname() needs the phonetic/middle/alternate name fields too.
        $namefields = \core_user\fields::for_name()->get_sql('', false, '', '', false)->selects;
        $users = $DB->get_records_sql(
            "SELECT id, $namefields FROM {user} WHERE id $insql",
            $inparams
        );
        foreach ($users as $u) {
            $map['names'][(int) $u->id] = [
                'fullname'      => fullname($u),
                'firstname'     => (string) $u->firstname,
                'lastname'      => (string) $u->lastname,
                'middlename'    => (string) ($u->middlename ?? ''),
                'alternatename' => (string) ($u->alternatename ?? ''),
            ];
        }

        self::$codecache[$quizid] = $map;
        return $map;
    }

    /**
     * Replace student identity in the payload rows that carry it.
     *
     * @param string $view
     * @param array $payload
     * @param array $map
     * @return array
     */
    private static function anonymise_payload(
        string $view,
        array $payload,
        array $map
    ): array {
        $keys = [];
        if ($view === 'timing') {
            $keys = ['rushers', 'strugglers'];
        } else if ($view === 'cutscore') {
            $keys = ['borderline_pool'];
        } else if ($view === 'aberrant') {
            $keys = ['aberrant'];
        }
        foreach ($keys as $k) {
            if (empty($payload[$k]) || !is_array($payload[$k])) {
                continue;
            }
            foreach ($payload[$k] as $idx => $row) {
                $payload[$k][$idx] = self::anonymise_row($row, $map);
            }
        }
        return $payload;
    }

    /**
     * Replace a row's name with its candidate code and drop its user id.
     *
     * @param mixed $row array or stdClass carrying userid + fullname
     * @param array $map
     * @return mixed same type as input
     */
    private static function anonymise_row($row, array $map) {
        if (is_object($row)) {
            $uid = (int) ($row->userid ?? 0);
            $row->fullname = $map['codes'][$uid] ?? 'C-anon';
            unset($row->userid);
            return $row;
        }
        if (is_array($row)) {
            $uid = (int) ($row['userid'] ?? 0);
            $row['fullname'] = $map['codes'][$uid] ?? 'C-anon';
            unset($row['userid']);
            return $row;
        }
        return $row;
    }

    /**
     * Remove attempter names from free text produced by the model.
     *
     * Commentary generated before 2026-11-13 was built from prompts that
     * named students, so cached text can still name individuals. Longest names are
     * replaced first so a full name is not partially consumed by a
     * surname match.
     *
     * Matching is by pattern, not literal substring: the model rewrites
     * name separators freely (roster "Smith-Jones" comes back as
     * "Smith Jones", "O'Brien" as "OBrien"), and a literal match on the
     * stored form is exactly the gap that leaked surnames in one
     * deployment's 2026-07-16 anonymised exports.
     *
     * @param string $text
     * @param array $map
     * @param bool $includefirst false restricts the scrub to multi-token
     *        forms (full names): the whole-document sweep uses that mode
     *        because bare first names AND bare surnames are homographs of
     *        legitimate item content, while a full name in running text
     *        is always the student. Commentary keeps the full form set.
     * @return string
     */
    private static function scrub_text(
        string $text,
        array $map,
        bool $includefirst = true
    ): string {
        if ($text === '' || empty($map['names'])) {
            return $text;
        }
        $redacted = self::str('examrev_exp_redacted');
        $pats = [];
        foreach ($map['names'] as $uid => $n) {
            $code = $map['codes'][$uid] ?? $redacted;
            $forms = [
                $n['fullname'],
                trim($n['lastname'] . ', ' . $n['firstname']),
                trim($n['lastname'] . ' ' . $n['firstname']),
            ];
            if ($includefirst) {
                $forms[] = $n['lastname'];
                $forms[] = $n['firstname'];
                $forms[] = $n['middlename'] ?? '';
                $forms[] = $n['alternatename'] ?? '';
            }
            foreach ($forms as $f) {
                // Lowercased so two spellings of a shared surname yield the
                // same pattern string and the collision branch can see it.
                $f = \core_text::strtolower(trim((string) $f));
                if (\core_text::strlen($f) < 3) {
                    continue;
                }
                $pat = self::name_pattern($f);
                if ($pat === '') {
                    continue;
                }
                if (isset($pats[$pat]) && $pats[$pat][1] !== $code) {
                    // Shared name form (sibling surnames): attributing it
                    // to either code would mislabel the other student.
                    $pats[$pat] = [\core_text::strlen($f), $redacted];
                } else {
                    $pats[$pat] = [\core_text::strlen($f), $code];
                }
            }
        }
        uasort($pats, fn($a, $b) => $b[0] <=> $a[0]);
        foreach ($pats as $pat => $info) {
            $res = preg_replace($pat, $info[1], $text);
            if ($res === null) {
                // Fail closed: shipping unscrubbed text is the one
                // unacceptable outcome for a PII gate (a truncated
                // multibyte sequence makes every /u pattern error out).
                debugging('local_meetinghouse_transcript report_export: name scrub preg failure ('
                    . preg_last_error_msg() . '); block suppressed in anonymized output.', DEBUG_DEVELOPER);
                return self::str('examrev_exp_scrubfail');
            }
            $text = $res;
        }
        return $text;
    }

    /**
     * Separator-tolerant, boundary-anchored pattern for one name form.
     *
     * The model rewrites names too freely for token-level matching:
     * roster "SmithJones" comes back as "Smith Jones", "Abdulaziz" as
     * "Abdul Aziz" - the break can land anywhere inside the stored
     * form. So the pattern allows an optional separator between EVERY
     * letter of the de-separatored form. The separator group also
     * accepts HTML-escaped apostrophes, so the whole-document sweep
     * still matches O'Brien after s() has escaped it, and the
     * typographic apostrophes SIS imports carry (U+2019, U+02BC).
     *
     * @param string $form
     * @return string pattern, or '' when the form yields nothing usable
     */
    private static function name_pattern(string $form): string {
        $letters = preg_replace(
            '/[\s\.\'\x{2018}\x{2019}\x{02BB}\x{02BC}\-\x{2010}-\x{2015}]+/u',
            '',
            $form
        );
        if ($letters === null || $letters === '') {
            return '';
        }
        $chars = preg_split('//u', $letters, -1, PREG_SPLIT_NO_EMPTY);
        if (empty($chars)) {
            return '';
        }
        $joiner = '(?:[\s\.\'\x{2018}\x{2019}\x{02BB}\x{02BC}\-\x{2010}-\x{2015}]'
            . '|&(?:amp;)?#0*39;|&(?:amp;)?#8217;|&apos;)*';
        $quoted = array_map(fn($c) => preg_quote($c, '/'), $chars);
        return '/(?<![\p{L}\p{N}])' . implode($joiner, $quoted)
            . '(?![\p{L}\p{N}])/iu';
    }

    /**
     * Safety net behind scrub_text() for anonymised commentary.
     *
     * Catches what a roster match cannot: any roster form that survives
     * the scrub means the scrub itself has drifted, and Arabic-style
     * surname shapes cover model respellings for Arabic-named cohorts.
     * Both are blanked rather than shipped, and counted in developer
     * debugging so the gap is visible without the names being logged.
     *
     * @param string $text
     * @param array $map
     * @return string
     */
    private static function redact_residue(string $text, array $map): string {
        if ($text === '') {
            return $text;
        }
        $failclosed = function (string $why): string {
            debugging('local_meetinghouse_transcript report_export: residue pass preg failure ('
                . $why . '); block suppressed in anonymized output.', DEBUG_DEVELOPER);
            return self::str('examrev_exp_scrubfail');
        };
        $redacted = self::str('examrev_exp_redacted');
        $caught = 0;
        foreach ($map['names'] as $n) {
            foreach (['lastname', 'firstname'] as $k) {
                $f = trim((string) ($n[$k] ?? ''));
                if (\core_text::strlen($f) < 3) {
                    continue;
                }
                $pat = self::name_pattern($f);
                if ($pat !== '' && preg_match($pat, $text)) {
                    $caught++;
                    $text = preg_replace($pat, $redacted, $text);
                    if ($text === null) {
                        return $failclosed(preg_last_error_msg());
                    }
                }
            }
        }
        // Case-specific shapes, deliberately not /i (caseless matching
        // would swallow prose like "also"). Covers the leak classes seen
        // on a live deployment: Al-Qahtani, AL-SHAHRANI / AL SHAHRANI,
        // Abdul Rahman fused forms, Abd al-Aziz article forms, and
        // hyphenated assimilated articles (Ash-Shahrani, An-Nasr).
        $shapes = [
            '/(?<![\p{L}\p{N}])(?:Abdul|Abdel|Abou|Abd|Abu|Al|El|Ash'
                . '|Bint|Bin|Ibn|Ba|Bou|Ben|Ould)'
                . '[\s\-\x{2010}-\x{2015}]?\p{Lu}\p{L}{2,}(?:\'s)?(?![\p{L}\p{N}])/u',
            '/(?<![\p{L}\p{N}])Abd[\s\-\x{2010}-\x{2015}](?:[Aa]l|[Ee]l)'
                . '[\s\-\x{2010}-\x{2015}]?\p{Lu}\p{L}{2,}(?:\'s)?(?![\p{L}\p{N}])/u',
            '/(?<![\p{L}\p{N}])(?:As|An|Ad|Ar|Az|At)-'
                . '\p{Lu}\p{L}{2,}(?:\'s)?(?![\p{L}\p{N}])/u',
            // ALL-CAPS needs an explicit separator: without one, ordinary
            // ALL-CAPS words (ALTERNATIVE, BINARY) would match prefix+stem.
            '/(?<![\p{L}\p{N}])(?:ABDUL|ABDEL|ABOU|ABD|ABU|AL|EL|ASH'
                . '|BINT|BIN|IBN)'
                . '[\s\-\x{2010}-\x{2015}]\p{Lu}{3,}(?:\'[Ss])?(?![\p{L}\p{N}])/u',
        ];
        foreach ($shapes as $shape) {
            if (($hits = preg_match_all($shape, $text))) {
                $caught += $hits;
                $text = preg_replace($shape, $redacted, $text);
                if ($text === null) {
                    return $failclosed(preg_last_error_msg());
                }
            }
        }
        if ($caught > 0) {
            // A count only: writing the caught text to a log would put the names back on disk.
            debugging('local_meetinghouse_transcript report_export: anonymized commentary safety pass redacted '
                . $caught . ' name-shaped match(es).', DEBUG_DEVELOPER);
        }
        return $text;
    }

    // Rendering.

    /**
     * The cached commentary of one view as HTML.
     *
     * @param array $payload
     * @param array $map
     * @param bool $includepii
     * @return string
     */
    private static function render_commentary(
        array $payload,
        array $map,
        bool $includepii
    ): string {
        // The anonymized copy starts from the text as cached, which carries student codes; the
        // payload's own commentary has had the names put back for on-site reading. Those
        // codes date from the day the text was generated, so they are brought up to the
        // codes this export prints in its tables.
        $c = $includepii
            ? ($payload['commentary'] ?? null)
            : self::recode(
                $payload['commentary_coded'] ?? ($payload['commentary'] ?? null),
                (array) ($payload['commentary_codes'] ?? []),
                $map
            );
        if (!is_object($c)) {
            return '<div class="ai empty"><b>' . s(self::str('examrev_exp_ai')) . '</b>'
                . '<p class="muted">' . s(self::str('examrev_exp_ai_none')) . '</p></div>';
        }

        $clean = function ($v) use ($map, $includepii) {
            $v = (string) $v;
            if (!$includepii) {
                $v = self::scrub_text($v, $map);
                $v = self::redact_residue($v, $map);
            }
            return s($v);
        };

        $out = '<div class="ai"><b>' . s(self::str('examrev_exp_ai')) . '</b>';

        if (!empty($c->summary) && is_string($c->summary)) {
            $out .= '<p>' . $clean($c->summary) . '</p>';
        }
        if (
            !empty($c->reliability_assessment)
                && is_string($c->reliability_assessment)
        ) {
            $out .= '<p><i>' . s(self::str('examrev_exp_reliability')) . '</i> '
                . $clean($c->reliability_assessment) . '</p>';
        }
        if (!empty($c->observations) && is_array($c->observations)) {
            $out .= '<p><i>' . s(self::str('examrev_exp_observations')) . '</i></p><ul>';
            foreach ($c->observations as $o) {
                $out .= '<li>' . $clean($o) . '</li>';
            }
            $out .= '</ul>';
        }
        if (!empty($c->flagged_items) && is_array($c->flagged_items)) {
            $out .= '<p><i>' . s(self::str('examrev_exp_flagged_items')) . '</i></p><ul>';
            foreach ($c->flagged_items as $f) {
                $name = is_object($f) ? ($f->name ?? '') : '';
                $issue = is_object($f) ? ($f->issue ?? '') : '';
                $rec = is_object($f) ? ($f->recommendation ?? '') : '';
                $out .= '<li><b>' . $clean($name) . '</b> - '
                    . $clean($issue);
                if ($rec !== '') {
                    $out .= ' <i>' . $clean($rec) . '</i>';
                }
                $out .= '</li>';
            }
            $out .= '</ul>';
        }
        if (!empty($c->recommendations) && is_array($c->recommendations)) {
            $out .= '<p><i>' . s(self::str('examrev_exp_recommendations')) . '</i></p><ul>';
            foreach ($c->recommendations as $r) {
                $out .= '<li>' . $clean($r) . '</li>';
            }
            $out .= '</ul>';
        }

        $out .= '</div>';
        return $out;
    }

    /**
     * The body of one view as HTML.
     *
     * @param string $view
     * @param array $p
     * @return string
     */
    private static function render_section(string $view, array $p): string {
        switch ($view) {
            case 'landing':
                return self::render_landing($p);
            case 'items':
                return self::render_items($p);
            case 'distractors':
                return self::render_distractors($p);
            case 'timing':
                return self::render_timing($p);
            case 'subscales':
                return self::render_subscales($p);
            case 'bank':
                return self::render_bank($p);
            case 'cohorts':
                return self::render_cohorts($p);
            case 'cutscore':
                return self::render_cutscore($p);
            case 'aberrant':
                return self::render_aberrant($p);
        }
        return '';
    }

    /**
     * The dashboard view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_landing(array $p): string {
        $o = '<table class="grid"><tbody>';
        $o .= self::kv(self::str('examrev_exp_attempters'), $p['n_attempters']);
        $o .= self::kv(self::str('examrev_exp_items'), $p['n_items']);
        $o .= self::kv(self::str('examrev_exp_mean'), $p['mean_pct'] . '% (' . $p['mean_score']
            . ' / ' . $p['max_possible'] . ')');
        $o .= self::kv(self::str('examrev_exp_sd'), $p['sd_pct'] . '%');
        $o .= self::kv(self::str('examrev_exp_kr20'), $p['kr20'] . ' (' . $p['kr20_band'] . ')');
        if (!empty($p['sem'])) {
            $o .= self::kv(self::str('examrev_exp_sem'), '+/- ' . $p['sem'] . '%');
        }
        $o .= self::kv(self::str('examrev_exp_flagged_items'), $p['n_flagged'] . ' / ' . $p['n_items']);
        $o .= self::kv(self::str('examrev_exp_miskey'), $p['n_miskey']);
        $o .= self::kv(self::str('examrev_exp_floor'), $p['n_floor']);
        $o .= self::kv(self::str('examrev_exp_ceiling'), $p['n_ceiling']);
        $o .= self::kv(self::str('examrev_exp_lowdisc'), $p['n_lowdisc']);
        $o .= '</tbody></table>';

        if (!empty($p['has_dist']) && !empty($p['distribution'])) {
            $d = $p['distribution'];
            $o .= '<h4>' . s(self::str('examrev_exp_scoredist')) . '</h4>';
            $o .= '<p class="muted">' . s(self::str('examrev_exp_distline', (object) [
                'median' => (string) ($d['median'] ?? '-'),
                'sd'     => (string) ($d['sd'] ?? '-'),
                'skew'   => (string) ($d['skew'] ?? '-'),
            ])) . '</p>';
            $o .= self::table(
                [self::str('examrev_exp_band'), self::str('examrev_exp_n'), self::str('examrev_exp_share')],
                array_map(function ($h) {
                    $h = (array) $h;
                    return [
                        ($h['lo'] ?? '') . '-' . ($h['hi'] ?? '') . '%',
                        $h['n'] ?? 0,
                        isset($h['bar_pct'])
                            ? round((float) $h['bar_pct'], 1) . '%' : '',
                    ];
                },
                (array) ($d['histogram'] ?? []))
            );
            $pc = (array) ($d['percentiles'] ?? []);
            if (!empty($pc)) {
                $o .= '<p class="muted">' . s(self::str('examrev_exp_percentiles', (object) [
                    'p5'  => (string) ($pc['p5'] ?? '-'),
                    'p25' => (string) ($pc['p25'] ?? '-'),
                    'p50' => (string) ($pc['p50'] ?? '-'),
                    'p75' => (string) ($pc['p75'] ?? '-'),
                    'p95' => (string) ($pc['p95'] ?? '-'),
                ])) . '</p>';
            }
        }

        if (!empty($p['has_sections'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_sections')) . '</h4>';
            $o .= self::table(
                self::section_head(),
                array_map(function ($s) {
                    $s = (array) $s;
                    return [$s['name'] ?? '', $s['n'] ?? '',
                        ($s['mean'] ?? '') . '%', ($s['sd'] ?? '') . '%'];
                },
                (array) $p['sections'])
            );
        }
        return $o;
    }

    /**
     * Column headings of a per-section table.
     *
     * @return string[]
     */
    private static function section_head(): array {
        return [self::str('examrev_t_section'), self::str('examrev_exp_n'),
            self::str('examrev_exp_meanpct'), self::str('examrev_exp_sdpct')];
    }

    /**
     * Column headings of a table that lists students.
     *
     * @param string[] $tailkeys string keys of the columns after the student
     * @return string[]
     */
    private static function student_head(array $tailkeys): array {
        $head = [self::str('cohort'), self::str('examrev_exp_class'), self::str('examrev_exp_student')];
        foreach ($tailkeys as $key) {
            $head[] = self::str($key);
        }
        return $head;
    }

    /**
     * The items view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_items(array $p): string {
        $timing = !empty($p['timing_available']);
        $head = [self::str('examrev_exp_item'), self::str('examrev_exp_n'), self::str('examrev_exp_facilitypct'),
            self::str('examrev_exp_discrimination'), self::str('flags_col')];
        if ($timing) {
            $head[] = self::str('examrev_exp_meansecs');
        }

        $rowmap = function ($r) use ($timing) {
            $row = [
                $r['name'] ?? '',
                $r['n'] ?? '',
                $r['facility'] ?? '',
                $r['discrimination'] ?? '',
                $r['flags_text'] ?? '',
            ];
            if ($timing) {
                $row[] = !empty($r['has_timing']) ? $r['mean_secs'] : '-';
            }
            return $row;
        };

        $o = '<p class="muted">' . s(self::str('examrev_exp_items_intro', (object) [
            'flagged' => (int) ($p['n_flagged'] ?? 0),
            'items'   => (int) ($p['n_items'] ?? 0),
        ])) . '</p>';
        $o .= '<h4>' . s(self::str('examrev_exp_flagged_items')) . '</h4>';
        if (!empty($p['has_flagged'])) {
            $o .= self::table(
                $head,
                array_map($rowmap, (array) $p['flagged_items'])
            );
        } else {
            $o .= '<p class="muted">' . s(self::str('examrev_exp_noflagged')) . '</p>';
        }
        $o .= '<h4>' . s(self::str('examrev_exp_cleanitems')) . '</h4>';
        $o .= self::table($head, array_map($rowmap, (array) $p['clean_items']));
        return $o;
    }

    /**
     * The distractors view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_distractors(array $p): string {
        if (empty($p['has_items'])) {
            return '<p class="muted">' . s(self::str('examrev_exp_nomcq')) . '</p>';
        }
        $o = '<p class="muted">' . s(self::str('examrev_exp_mcq_intro', (object) [
            'items'      => (int) ($p['n_mcq'] ?? 0),
            'attempters' => (int) ($p['n_attempters'] ?? 0),
        ])) . '</p>';

        $head = [self::str('examrev_exp_option'), self::str('examrev_exp_n'), self::str('examrev_exp_share'),
            self::str('examrev_exp_disc'), self::str('flags_col')];
        foreach ((array) $p['items'] as $it) {
            $it = (array) $it;
            $o .= '<h4>' . s((string) ($it['name'] ?? '')) . '</h4>';
            $rows = [];
            foreach ((array) ($it['options'] ?? []) as $op) {
                $op = (array) $op;
                $answer = (string) ($op['answer_short'] ?? '');
                $tags = [];
                if (!empty($op['is_dead'])) {
                    $tags[] = self::str('examrev_exp_dead');
                }
                if (!empty($op['is_reverse'])) {
                    $tags[] = self::str('examrev_exp_reverse');
                }
                $rows[] = [
                    !empty($op['iscorrect']) ? self::str('examrev_exp_keymark', $answer) : $answer,
                    $op['n'] ?? '',
                    ($op['pct'] ?? '') . '%',
                    $op['disc'] ?? '-',
                    implode(', ', $tags),
                ];
            }
            $o .= self::table($head, $rows);
        }
        return $o;
    }

    /**
     * The timing view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_timing(array $p): string {
        $o = '';
        if (isset($p['speededness_drop']) && $p['speededness_drop'] !== null) {
            $o .= '<p class="muted">' . s(self::str(
                !empty($p['speededness_drop_warn']) ? 'examrev_exp_speed_warn' : 'examrev_exp_speed',
                (string) $p['speededness_drop']
            )) . '</p>';
        }
        if (!empty($p['has_items'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_peritemtime')) . '</h4>';
            $o .= self::table(
                [self::str('examrev_exp_item'), self::str('examrev_exp_n'),
                self::str('examrev_exp_meansecs'), self::str('examrev_exp_median'), self::str('examrev_exp_p25'),
                self::str('examrev_exp_p75'), self::str('examrev_exp_facilitypct')],
                array_map(function ($i) {
                    $i = (array) $i;
                    return [$i['name'] ?? '', $i['n'] ?? '',
                        $i['mean_secs'] ?? '', $i['median_secs'] ?? '',
                        $i['p25_secs'] ?? '', $i['p75_secs'] ?? '',
                        $i['facility'] ?? ''];
                },
                (array) $p['items'])
            );
        }
        if (!empty($p['has_position'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_posfacility')) . '</h4>';
            $o .= self::table(
                [self::str('examrev_exp_position'), self::str('examrev_exp_n'),
                self::str('examrev_exp_facilitypct')],
                array_map(function ($r) {
                    $r = (array) $r;
                    return [$r['position'] ?? '', $r['n'] ?? '',
                        $r['facility'] ?? ''];
                },
                (array) $p['position_facility'])
            );
        }
        $student = function ($r) {
            $r = (array) $r;
            return [$r['cohort'] ?? '', $r['group'] ?? '',
                $r['fullname'] ?? '', $r['wall_mins'] ?? '',
                $r['score_pct'] ?? ''];
        };
        $head = self::student_head(['examrev_exp_minutes', 'examrev_exp_scorepct']);
        $o .= '<h4>' . s(self::str('examrev_exp_fastest', (int) ($p['n_rushers'] ?? 0))) . '</h4>';
        $o .= self::table($head, array_map($student, (array) ($p['rushers'] ?? [])));
        $o .= '<h4>' . s(self::str('examrev_exp_slowest', (int) ($p['n_strugglers'] ?? 0))) . '</h4>';
        $o .= self::table($head, array_map($student, (array) ($p['strugglers'] ?? [])));
        return $o;
    }

    /**
     * The subscales view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_subscales(array $p): string {
        $o = '';
        if (!empty($p['has_sections'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_sections')) . '</h4>';
            $o .= self::table(
                self::section_head(),
                array_map(function ($s) {
                    $s = (array) $s;
                    return [$s['name'] ?? '', $s['n'] ?? '',
                        ($s['mean'] ?? '') . '%', ($s['sd'] ?? '') . '%'];
                },
                (array) $p['sections'])
            );
        }
        if (!empty($p['has_correlations'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_intercorr')) . '</h4>';
            $o .= self::table(
                [self::str('examrev_exp_section_a'), self::str('examrev_exp_section_b'),
                self::str('examrev_exp_n'), self::str('examrev_exp_r')],
                array_map(function ($c) {
                    $c = (array) $c;
                    return [$c['a'] ?? '', $c['b'] ?? '', $c['n'] ?? '',
                        $c['r'] ?? ''];
                },
                (array) $p['correlations'])
            );
        }
        if (!empty($p['has_subskills'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_subskillrollup')) . '</h4>';
            $o .= self::table(
                [self::str('examrev_t_section'), self::str('examrev_exp_subskill'),
                self::str('examrev_exp_n'), self::str('examrev_exp_meanpct'), self::str('examrev_exp_sdpct')],
                array_map(function ($s) {
                    $s = (array) $s;
                    return [$s['section'] ?? '', $s['label'] ?? '',
                        $s['n'] ?? '', ($s['mean'] ?? '') . '%',
                        ($s['sd'] ?? '') . '%'];
                },
                (array) $p['subskills'])
            );
        }
        return $o !== '' ? $o
            : '<p class="muted">' . s(self::str('examrev_exp_nosections')) . '</p>';
    }

    /**
     * The bank view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_bank(array $p): string {
        if (empty($p['has_catquiz'])) {
            return '<p class="muted">' . s(self::str('examrev_exp_nobank')) . '</p>';
        }
        $o = '<p class="muted">' . s(self::str('examrev_exp_bank_intro', (object) [
            'items'   => (int) ($p['n_items'] ?? 0),
            'drifted' => (int) ($p['n_drifted'] ?? 0),
        ])) . '</p>';
        $o .= self::table(
            [self::str('examrev_exp_item'), self::str('examrev_exp_pctcorrect'),
            self::str('examrev_exp_b_bank'), self::str('examrev_exp_a_bank'),
            self::str('examrev_exp_b_implied'), self::str('examrev_exp_drift')],
            array_map(function ($i) {
                $i = (array) $i;
                return [$i['name'] ?? '', ($i['facility'] ?? '') . '%',
                    $i['b_bank'] ?? '', $i['a_bank'] ?? '',
                    $i['b_implied'] ?? '-', $i['drift'] ?? '-'];
            },
            (array) $p['items'])
        );
        return $o;
    }

    /**
     * The cross-cohort view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_cohorts(array $p): string {
        if (empty($p['has_cohorts'])) {
            return '<p class="muted">' . s(self::str('examrev_exp_nocohorts')) . '</p>';
        }
        return self::table(
            [self::str('cohort'), self::str('examrev_exp_n'), self::str('examrev_exp_meanpct')],
            array_map(function ($c) {
                $c = (array) $c;
                return [$c['name'] ?? '', $c['n'] ?? '',
                    ($c['mean_pct'] ?? '') . '%'];
            },
            (array) $p['cohorts'])
        );
    }

    /**
     * The cut score view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_cutscore(array $p): string {
        $o = '<table class="grid"><tbody>';
        $o .= self::kv(self::str('examrev_export_cut'), $p['cut_pct'] . '%');
        $o .= self::kv(self::str('examrev_exp_attempters'), $p['n_total'] ?? '');
        $o .= self::kv(self::str('examrev_exp_pass'), ($p['n_pass'] ?? '') . ' ('
            . ($p['pass_pct'] ?? '') . '%)');
        $o .= self::kv(self::str('examrev_exp_fail'), $p['n_fail'] ?? '');
        $o .= self::kv(self::str('examrev_exp_borderband'), '+/- '
            . ($p['borderline_band'] ?? '') . '%');
        $o .= self::kv(self::str('examrev_exp_borderpool'), $p['n_borderline'] ?? 0);
        $o .= '</tbody></table>';
        if (!empty($p['has_borderline'])) {
            $o .= '<h4>' . s(self::str('examrev_exp_borderpool')) . '</h4>';
            $o .= self::table(
                self::student_head(['examrev_exp_scorepct', 'examrev_exp_distcut']),
                array_map(function ($r) {
                    $r = (array) $r;
                    return [$r['cohort'] ?? '', $r['group'] ?? '',
                        $r['fullname'] ?? '', ($r['pct'] ?? '') . '%',
                        ($r['diff'] ?? '')];
                },
                (array) $p['borderline_pool'])
            );
        }
        return $o;
    }

    /**
     * The outliers view as HTML.
     *
     * @param array $p
     * @return string
     */
    private static function render_aberrant(array $p): string {
        $o = '<p class="muted">' . s(self::str('examrev_exp_aberrant_intro', (object) [
            'aberrant' => (int) ($p['n_aberrant'] ?? 0),
            'total'    => (int) ($p['n_total'] ?? 0),
        ])) . '</p>';
        if (empty($p['has_aberrant'])) {
            return $o . '<p class="muted">' . s(self::str('examrev_exp_nooutliers')) . '</p>';
        }
        $o .= self::table(
            self::student_head(['examrev_exp_score', 'examrev_exp_errors', 'examrev_exp_nge']),
            array_map(function ($r) {
                $r = (array) $r;
                return [$r['cohort'] ?? '', $r['group'] ?? '',
                    $r['fullname'] ?? '', $r['score'] ?? '',
                    $r['errs'] ?? '', $r['nge'] ?? ''];
            },
            (array) $p['aberrant'])
        );
        return $o;
    }

    // Small helpers.

    /**
     * An HTML table, or a note when there are no rows.
     *
     * @param array $head
     * @param array $rows list of scalar lists
     * @return string
     */
    private static function table(array $head, array $rows): string {
        if (empty($rows)) {
            return '<p class="muted">' . s(self::str('examrev_exp_norows')) . '</p>';
        }
        $o = '<table class="data"><thead><tr>';
        foreach ($head as $h) {
            $o .= '<th>' . s((string) $h) . '</th>';
        }
        $o .= '</tr></thead><tbody>';
        foreach ($rows as $r) {
            $o .= '<tr>';
            foreach ($r as $cell) {
                $o .= '<td>' . s((string) $cell) . '</td>';
            }
            $o .= '</tr>';
        }
        return $o . '</tbody></table>';
    }

    /**
     * A label and value table row.
     *
     * @param string $label
     * @param float|int|string|null $value
     * @return string
     */
    private static function kv($label, $value): string {
        return '<tr><th>' . s((string) $label) . '</th><td>'
            . s((string) $value) . '</td></tr>';
    }

    /**
     * A label and value row of the document header.
     *
     * @param string $label
     * @param string $value
     * @return string
     */
    private static function metarow(string $label, string $value): string {
        return '<tr><th>' . s($label) . '</th><td>' . s($value) . '</td></tr>';
    }

    /**
     * Exam name, course name and institution branding.
     *
     * @param int $quizid
     * @return array
     */
    private static function exam_meta(int $quizid): array {
        global $DB;
        $row = $DB->get_record_sql(
            "SELECT q.id, q.name, c.fullname AS coursename
               FROM {quiz} q
               JOIN {course} c ON c.id = q.course
              WHERE q.id = :qid",
            ['qid' => $quizid]
        );
        $branding = \local_meetinghouse_transcript\tenant_context::current()
            ->get_branding();
        return [
            'quizname'    => $row ? $row->name : '',
            'coursename'  => $row ? $row->coursename : '',
            'institution' => !empty($branding->institution)
                ? $branding->institution : self::str('examrev_exp_institution'),
        ];
    }

    /**
     * The download file name for the report.
     *
     * @param int $quizid
     * @param bool $includepii
     * @param string $ext
     * @return string
     */
    private static function filename(
        int $quizid,
        bool $includepii,
        string $ext
    ): string {
        $meta = self::exam_meta($quizid);
        $slug = clean_param($meta['quizname'], PARAM_FILE);
        $slug = preg_replace('/[^A-Za-z0-9]+/', '-', $slug);
        $slug = trim((string) $slug, '-');
        if ($slug === '') {
            $slug = 'exam-' . $quizid;
        }
        return 'psychometrics-' . $slug . '-'
            . ($includepii ? 'identified' : 'anonymised') . '-'
            . userdate(time(), '%Y%m%d') . '.' . $ext;
    }

    /**
     * Strip the handful of constructs TCPDF's HTML parser handles
     * badly, and inline the class-based styling it will not resolve.
     *
     * @param string $html
     * @return string
     */
    private static function pdf_shim(string $html): string {
        $html = str_replace(
            ['<p class="muted">', '<div class="ai empty">',
             '<div class="ai">', '<table class="grid">',
             '<table class="data">', '<h4>'],
            ['<p style="font-size:8pt;color:#666666;">',
             '<div style="font-size:8pt;">', '<div style="font-size:8pt;">',
             '<table cellpadding="3">',
             '<table border="0.5" cellpadding="3">',
             '<h4 style="color:#003366;">'],
            $html
        );
        return $html;
    }

    /**
     * The stylesheet of the HTML document.
     *
     * @return string
     */
    private static function css(): string {
        return <<<CSS
body { font-family: -apple-system, Segoe UI, Roboto, Helvetica, Arial,
    sans-serif; color: #222; margin: 0; padding: 0; background: #f5f5f5; }
.doc { max-width: 1000px; margin: 0 auto; background: #fff; padding: 32px 40px; }
.brand { font-size: 12px; letter-spacing: 2px; text-transform: uppercase;
    color: #666; margin-bottom: 8px; }
h1 { font-size: 26px; margin: 0 0 4px; color: #003366; }
h2 { font-size: 19px; margin: 0 0 16px; font-weight: 500; }
h2.sech { color: #003366; border-bottom: 2px solid #003366;
    padding-bottom: 4px; margin-top: 0; }
h3.toch { font-size: 15px; margin: 24px 0 8px; }
h4 { font-size: 14px; margin: 18px 0 6px; color: #003366; }
table { border-collapse: collapse; margin: 8px 0 14px; font-size: 12px; }
table.meta th, table.grid th { text-align: left; padding: 3px 16px 3px 0;
    color: #666; font-weight: 500; white-space: nowrap; }
table.meta td, table.grid td { padding: 3px 0; }
table.data { width: 100%; }
table.data th { background: #eef2f6; text-align: left; padding: 5px 6px;
    border: 1px solid #ccd6e0; font-weight: 600; }
table.data td { padding: 4px 6px; border: 1px solid #e2e8ee; }
table.data tr:nth-child(even) td { background: #fafbfc; }
.muted { color: #666; font-size: 12px; }
.notice { background: #eef5fb; border-left: 4px solid #0066CC;
    padding: 10px 14px; font-size: 12px; margin: 16px 0; }
.notice.warn { background: #fdf3e7; border-left-color: #cc7a00; }
.toc { font-size: 13px; }
.toc a { color: #0066CC; text-decoration: none; }
.section { margin-top: 40px; page-break-before: always; }
.ai { background: #f7f9fb; border: 1px solid #dde5ec; border-radius: 4px;
    padding: 12px 14px; margin: 18px 0 0; font-size: 12px; }
.ai b { color: #003366; }
.ai.empty { background: #fafafa; }
.ai ul { margin: 4px 0 8px; padding-left: 20px; }
.foot { margin-top: 40px; padding-top: 12px; border-top: 1px solid #ddd;
    font-size: 11px; color: #888; }
@media print {
    body { background: #fff; }
    .doc { max-width: none; padding: 0; }
    .toc a { color: #222; }
}
CSS;
    }
}
