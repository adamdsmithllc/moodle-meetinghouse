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
 * Internal library functions for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

use local_meetinghouse_core\cefr_mapper as gse_scale;

/**
 * Read IRT parameters (b, a, c) of a question bank entry's latest version.
 *
 * Kept with its old signature for other plugins; the reading itself is
 * \mod_mhcat\item_bank::read_meta() (tags first, then general feedback).
 *
 * @param int $bankentryid question_bank_entries.id
 * @return array ['b' => float, 'a' => float, 'c' => float|null]
 */
function mhcat_read_irt_tags(int $bankentryid): array {
    global $DB;
    $defaults = ['b' => 0.0, 'a' => 1.0, 'c' => null];
    $row = $DB->get_record_sql(
        'SELECT qv.questionid, qbe.questioncategoryid
           FROM {question_versions} qv
           JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
          WHERE qv.questionbankentryid = ?
       ORDER BY qv.version DESC',
        [$bankentryid],
        IGNORE_MULTIPLE
    );
    if (!$row) {
        return $defaults;
    }
    $question = $DB->get_record(
        'question',
        ['id' => $row->questionid],
        'id, name, qtype, questiontext, generalfeedback'
    );
    if (!$question) {
        return $defaults;
    }
    $tags = $DB->get_fieldset_sql(
        "SELECT t.rawname
           FROM {tag_instance} ti
           JOIN {tag} t ON t.id = ti.tagid
          WHERE ti.component = 'core_question' AND ti.itemtype = 'question' AND ti.itemid = ?",
        [$question->id]
    );
    $answers = $DB->get_records('question_answers', ['question' => $question->id], 'id', 'id, answer, fraction');
    $catname = (string) $DB->get_field('question_categories', 'name', ['id' => $row->questioncategoryid]);
    $meta = \mod_mhcat\item_bank::read_meta($question, $tags, $catname, $answers);
    return ['b' => (float) $meta->b, 'a' => (float) $meta->a, 'c' => (float) $meta->c];
}

/**
 * Get the CSS class for a CEFR level badge.
 *
 * The classes in styles.css carry the same light-to-dark ramp as
 * local_meetinghouse_core\cefr_mapper::band_colors(). An "Above" label takes
 * the class of the band after its ceiling, as its colors do.
 *
 * @param string $cefr The CEFR level string (e.g. 'A1', 'B2', 'Above B2').
 * @return string CSS class names for badge.
 */
function mhcat_cefr_css_class(string $cefr): string {
    $classes = [
        'Pre-A1' => 'mhcat-cefr-prea1',
        'A1'     => 'mhcat-cefr-a1',
        'A2'     => 'mhcat-cefr-a2',
        'B1'     => 'mhcat-cefr-b1',
        'B2'     => 'mhcat-cefr-b2',
        'C1'     => 'mhcat-cefr-c1',
        'C2'     => 'mhcat-cefr-c2',
    ];
    if (gse_scale::is_above($cefr)) {
        $band = gse_scale::next_band(substr($cefr, strlen(gse_scale::ABOVE_PREFIX))) ?? 'C2';
    } else {
        $band = gse_scale::band_of($cefr) ?? 'Pre-A1';
    }
    return $classes[$band] ?? $classes['Pre-A1'];
}

/**
 * Get inline style for a CEFR badge. Used where CSS classes may not be
 * loaded (the admin block's placement page).
 *
 * @param string $cefr The CEFR level or sub-level string.
 * @return string Inline style string.
 */
function mhcat_cefr_badge_style(string $cefr): string {
    return gse_scale::band_style($cefr);
}

/**
 * Render a CEFR badge as HTML with inline colors.
 *
 * @param string $label The text to display (e.g. 'A2+', 'Above B2').
 * @param string $cefr The CEFR level for color lookup (e.g. 'A1', 'Above B2').
 * @return string HTML span element.
 */
function mhcat_cefr_badge(string $label, string $cefr): string {
    $style = mhcat_cefr_badge_style($cefr);
    return '<span class="badge" style="' . $style . '">' . s($label) . '</span>';
}

/**
 * GSE and 95% range as staff see them: the estimate itself, past the reporting
 * ceiling too (Adam's ruling N1, 2026-10-05). Below the ceiling raw_gse is the
 * reported GSE, so nothing changes there.
 *
 * @param array $p From \mod_mhcat\cefr_mapper::get_placement() or a progress row cast to an array.
 * @return string[] [GSE, range]
 */
function mhcat_staff_gse_text(array $p): array {
    return [(string) (int) round((float) $p['raw_gse']),
        get_string('rangeto', 'mhcat', (object) [
            'lower' => (int) round((float) $p['gse_lower']),
            'upper' => (int) round((float) $p['gse_upper']),
        ])];
}

/**
 * The reported level badge for staff, with the estimate's own sub-level under
 * it past the ceiling. The badge keeps the reported label because that is what
 * the candidate sees and what placement uses.
 *
 * @param string $label Reported sub-level (e.g. 'B1+', 'Above B2').
 * @param string $cefr Reported level for the badge colors.
 * @param string|null $estsub Sub-level of the actual estimate (e.g. 'C1').
 * @return string HTML
 */
function mhcat_staff_level_html(string $label, string $cefr, ?string $estsub): string {
    $html = mhcat_cefr_badge($label, $cefr);
    if (gse_scale::is_above($label) && (string) $estsub !== '') {
        $html .= html_writer::div(s(get_string('estimatelevel', 'mhcat', $estsub)), 'small text-muted');
    }
    return $html;
}

/**
 * Render a GSE badge with color based on its CEFR level. Past the activity's
 * ceiling the number reads as the first point above it with a plus ("76+").
 *
 * @param int|float $gse The GSE score.
 * @param string|null $ceiling The activity's reportceiling.
 * @return string HTML span element.
 */
function mhcat_gse_badge($gse, ?string $ceiling = null): string {
    $level = gse_scale::gse_to_band($gse, $ceiling) ?? 'Pre-A1';
    $style = mhcat_cefr_badge_style($level);
    $text = gse_scale::is_above($level) ? gse_scale::above_gse($ceiling) . '+' : (string) (int) $gse;
    return '<span class="badge" style="' . $style . '">' . s($text) . '</span>';
}
