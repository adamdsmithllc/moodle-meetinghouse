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
 * Activity settings form for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

/**
 * Activity creation/editing form for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class mod_mhcat_mod_form extends moodleform_mod {
    /**
     * Defines the activity settings form.
     */
    public function definition() {
        global $DB;

        $mform = $this->_form;

        $mform->addElement('header', 'general', get_string('general', 'form'));

        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');

        $this->standard_intro_elements();

        $mform->addElement('header', 'questionbankhdr', get_string('hdr_itembank', 'mhcat'));

        $categories = $this->get_question_categories();
        $mform->addElement(
            'select',
            'questioncategoryid',
            get_string('questioncategory', 'mhcat'),
            $categories
        );
        $mform->addHelpButton('questioncategoryid', 'questioncategory', 'mhcat');
        $mform->addRule(
            'questioncategoryid',
            get_string('err_nocategory', 'mhcat'),
            'required',
            null,
            'client'
        );

        $installedcat = (int) get_config('mod_mhcat', 'installed_categoryid');
        if ($installedcat && isset($categories[$installedcat])) {
            $mform->setDefault('questioncategoryid', $installedcat);
        }

        $mform->addElement(
            'advcheckbox',
            'includesubcategories',
            get_string('includesubcategories', 'mhcat')
        );
        $mform->setDefault('includesubcategories', 1);

        $mform->addElement('header', 'cathdr', get_string('hdr_strands', 'mhcat'));

        $mform->addElement(
            'textarea',
            'strandquotas',
            get_string('strandquotas', 'mhcat'),
            ['rows' => 2, 'cols' => 40]
        );
        $mform->setType('strandquotas', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('strandquotas', 'strandquotas', 'mhcat');

        $mform->addElement('text', 'maxitems', get_string('maxitems', 'mhcat'), ['size' => 5]);
        $mform->setType('maxitems', PARAM_INT);
        $mform->setDefault('maxitems', 40);
        $mform->addHelpButton('maxitems', 'maxitems', 'mhcat');
        // With quotas the length is their sum, set on save; the field only applies to one pool.
        $mform->disabledIf('maxitems', 'strandquotas', 'neq', '');

        $mform->addElement('text', 'minitems', get_string('minitems', 'mhcat'), ['size' => 5]);
        $mform->setType('minitems', PARAM_INT);
        $mform->setDefault('minitems', 15);
        $mform->addHelpButton('minitems', 'minitems', 'mhcat');

        $mform->addElement('text', 'sethreshold', get_string('sethreshold', 'mhcat'), ['size' => 5]);
        $mform->setType('sethreshold', PARAM_FLOAT);
        $mform->setDefault('sethreshold', 0);
        $mform->addHelpButton('sethreshold', 'sethreshold', 'mhcat');

        $mform->addElement('text', 'randomesque', get_string('randomesque', 'mhcat'), ['size' => 5]);
        $mform->setType('randomesque', PARAM_INT);
        $mform->setDefault('randomesque', 5);
        $mform->addHelpButton('randomesque', 'randomesque', 'mhcat');

        // Staff think in GSE; the engine stores theta. data_preprocessing and
        // data_postprocessing convert between the two (GSE = 50 + 10 theta).
        $mform->addElement('text', 'startinggse', get_string('startinggse', 'mhcat'), ['size' => 5]);
        $mform->setType('startinggse', PARAM_FLOAT);
        $mform->setDefault('startinggse', 50);
        $mform->addHelpButton('startinggse', 'startinggse', 'mhcat');

        $mform->addElement('header', 'reportinghdr', get_string('hdr_reporting', 'mhcat'));

        $ceilings = [
            '' => get_string('ceiling_full', 'mhcat'),
            'C1' => 'C1',
            'B2' => 'B2',
            'B1' => 'B1',
        ];
        $mform->addElement('select', 'reportceiling', get_string('reportceiling', 'mhcat'), $ceilings);
        $mform->setDefault('reportceiling', '');
        $mform->addHelpButton('reportceiling', 'reportceiling', 'mhcat');

        $mform->addElement('advcheckbox', 'effortscoring', get_string('effortscoring', 'mhcat'));
        $mform->setDefault('effortscoring', 1);
        $mform->addHelpButton('effortscoring', 'effortscoring', 'mhcat');

        $mform->addElement('advcheckbox', 'strandcheck', get_string('strandcheck', 'mhcat'));
        // On by default (Adam, 2026-10-05): staff see each strand with its range; candidates never do.
        $mform->setDefault('strandcheck', 1);
        $mform->addHelpButton('strandcheck', 'strandcheck', 'mhcat');

        $mform->addElement('header', 'timinghdr', get_string('timing', 'mhcat'));

        $mform->addElement(
            'duration',
            'timelimit',
            get_string('timelimit', 'mhcat'),
            ['optional' => true, 'defaultunit' => MINSECS, 'units' => [MINSECS, HOURSECS]]
        );
        $mform->setDefault('timelimit', 0);
        $mform->addHelpButton('timelimit', 'timelimit', 'mhcat');

        $mform->addElement(
            'date_time_selector',
            'timeopen',
            get_string('quizopen', 'mhcat'),
            ['optional' => true]
        );
        $mform->addHelpButton('timeopen', 'quizopen', 'mhcat');

        $mform->addElement(
            'date_time_selector',
            'timeclose',
            get_string('quizclose', 'mhcat'),
            ['optional' => true]
        );
        $mform->addHelpButton('timeclose', 'quizclose', 'mhcat');

        $mform->addElement(
            'passwordunmask',
            'quizpassword',
            get_string('quizpassword', 'mhcat'),
            ['size' => '20']
        );
        $mform->setType('quizpassword', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('quizpassword', 'quizpassword', 'mhcat');

        $mform->addElement('header', 'retakeshdr', get_string('hdr_retakes', 'mhcat'));

        $mform->addElement('advcheckbox', 'allowretakes', get_string('allowretakes', 'mhcat'));
        $mform->setDefault('allowretakes', 0);

        $mform->addElement('text', 'retakegapdays', get_string('retakegapdays', 'mhcat'), ['size' => 5]);
        $mform->setType('retakegapdays', PARAM_INT);
        $mform->setDefault('retakegapdays', 30);
        $mform->addHelpButton('retakegapdays', 'retakegapdays', 'mhcat');
        $mform->disabledIf('retakegapdays', 'allowretakes', 'notchecked');

        $labels = [
            '' => get_string('label_none', 'mhcat'),
            'entry' => get_string('label_entry', 'mhcat'),
            'exit' => get_string('label_exit', 'mhcat'),
        ];
        $mform->addElement('select', 'attemptlabel', get_string('attemptlabel', 'mhcat'), $labels);
        $mform->setDefault('attemptlabel', '');
        $mform->addHelpButton('attemptlabel', 'attemptlabel', 'mhcat');

        // Placement levels come from GSE through the core CEFR table since 2026-09-24, so these
        // per-activity theta cut points no longer change any result. They stay as hidden values
        // so stored settings pass through unchanged and nobody edits a field that does nothing.
        foreach (['a1', 'a2', 'b1', 'b2', 'c1'] as $level) {
            $field = 'cefr_' . $level;
            $mform->addElement('hidden', $field);
            $mform->setType($field, PARAM_FLOAT);
        }
        $mform->setDefault('cefr_a1', -2.50);
        $mform->setDefault('cefr_a2', -1.50);
        $mform->setDefault('cefr_b1', -0.50);
        $mform->setDefault('cefr_b2', 0.50);
        $mform->setDefault('cefr_c1', 1.50);

        // Standard elements.
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Build the list of available question categories.
     *
     * In Moodle 5.0+, question banks are separate activity modules (mod_qbank),
     * so categories are gathered from the course, its category, the system and
     * every module context in the course.
     *
     * @return array category id => full path with the question count of its tree.
     */
    private function get_question_categories(): array {
        global $DB;

        $courseid = $this->current->course ?? $this->_course->id ?? SITEID;
        $coursecontext = \context_course::instance($courseid);
        $categories = ['' => get_string('choosedots')];

        // Get all contexts where we might find question categories.
        // In Moodle 5, this includes mod_qbank activity contexts.
        $contextids = [$coursecontext->id];

        // Get system context categories.
        $systemcontext = \context_system::instance();
        $contextids[] = $systemcontext->id;

        // Get course category context.
        $coursecat = $DB->get_field('course', 'category', ['id' => $courseid]);
        if ($coursecat) {
            $catcontext = \context_coursecat::instance($coursecat);
            $contextids[] = $catcontext->id;
        }

        // In Moodle 5, also look for mod_qbank instances in this course.
        $qbankmodules = $DB->get_records_sql(
            "SELECT cm.id, cm.instance, ctx.id AS contextid
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'qbank'
               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = ?
              WHERE cm.course = ?",
            [CONTEXT_MODULE, $courseid]
        );
        foreach ($qbankmodules as $qbmod) {
            $contextids[] = $qbmod->contextid;
        }

        // Also check for activity-level contexts (other quiz modules etc.).
        $activitycontexts = $DB->get_records_sql(
            "SELECT DISTINCT ctx.id
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
              WHERE ctx.contextlevel = ? AND cm.course = ?",
            [CONTEXT_MODULE, $courseid]
        );
        foreach ($activitycontexts as $actx) {
            $contextids[] = $actx->id;
        }

        $contextids = array_unique($contextids);

        $cats = [];
        if (!empty($contextids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($contextids);
            $cats = $DB->get_records_select(
                'question_categories',
                "contextid $insql",
                $inparams,
                'contextid, sortorder, name',
                'id, name, parent, contextid, sortorder'
            );
        }
        if (!$cats) {
            return $categories;
        }

        // A parent's count includes its subcategories, because the activity
        // imports the whole tree when "Include subcategories" is on.
        [$insql, $inparams] = $DB->get_in_or_equal(array_keys($cats));
        $direct = $DB->get_records_sql_menu(
            "SELECT questioncategoryid, COUNT(1)
               FROM {question_bank_entries}
              WHERE questioncategoryid $insql
           GROUP BY questioncategoryid",
            $inparams
        );
        $children = [];
        foreach ($cats as $cat) {
            $children[(int) $cat->parent][] = (int) $cat->id;
        }
        $total = function (int $id) use (&$total, $children, $direct): int {
            $n = (int) ($direct[$id] ?? 0);
            foreach ($children[$id] ?? [] as $child) {
                $n += $total($child);
            }
            return $n;
        };
        // Full paths tell apart the many leaves that share a name, such as one "Reading" per level.
        $path = function (int $id) use (&$path, $cats): string {
            $cat = $cats[$id];
            $parent = (int) $cat->parent;
            $name = format_string($cat->name);
            if ($parent && isset($cats[$parent]) && (int) $cats[$parent]->parent !== 0) {
                return $path($parent) . ' / ' . $name;
            }
            return $name;
        };

        // Two banks in one course can carry the same tree, so a category in a module context
        // carries its bank's name (NET course 3, 2026-11-07).
        $banknames = [];
        $modulecontexts = $DB->get_records_sql(
            "SELECT ctx.id, m.name AS modname, cm.instance
               FROM {context} ctx
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
               JOIN {modules} m ON m.id = cm.module
              WHERE ctx.contextlevel = ? AND cm.course = ?",
            [CONTEXT_MODULE, $courseid]
        );
        foreach ($modulecontexts as $mctx) {
            $name = $DB->get_field($mctx->modname, 'name', ['id' => $mctx->instance]);
            if ($name !== false && $name !== null) {
                $banknames[(int) $mctx->id] = format_string($name);
            }
        }

        $rows = [];
        foreach ($cats as $cat) {
            // Moodle's hidden "top" category per context holds no questions of its own.
            if ((int) $cat->parent === 0 && $cat->name === 'top') {
                continue;
            }
            $label = $path((int) $cat->id) . ' (' . $total((int) $cat->id) . ')';
            if (isset($banknames[(int) $cat->contextid])) {
                $label = $banknames[(int) $cat->contextid] . ': ' . $label;
            }
            $rows[(int) $cat->id] = $label;
        }
        asort($rows, SORT_NATURAL | SORT_FLAG_CASE);
        return $categories + $rows;
    }

    /**
     * Shows the stored starting theta as a GSE value.
     *
     * @param array $defaultvalues
     */
    public function data_preprocessing(&$defaultvalues) {
        parent::data_preprocessing($defaultvalues);
        if (isset($defaultvalues['startingtheta']) && $defaultvalues['startingtheta'] !== '') {
            $defaultvalues['startinggse'] = round(50 + 10 * (float) $defaultvalues['startingtheta'], 1);
        }
    }

    /**
     * Converts the starting GSE back to theta and trims the strand quotas.
     *
     * @param stdClass $data
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        if (isset($data->startinggse)) {
            $data->startingtheta = round(((float) $data->startinggse - 50) / 10, 4);
        }
        if (isset($data->strandquotas)) {
            $data->strandquotas = trim($data->strandquotas);
        }
    }

    /**
     * Validates the activity settings.
     *
     * @param array $data
     * @param array $files
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);

        if (empty($data['questioncategoryid'])) {
            $errors['questioncategoryid'] = get_string('err_nocategory', 'mhcat');
        }

        $total = (int) ($data['maxitems'] ?? 0);
        $quotas = trim((string) ($data['strandquotas'] ?? ''));
        if ($quotas !== '') {
            try {
                $parsed = \mod_mhcat\item_bank::parse_quotas($quotas);
                $total = array_sum($parsed);
                if (!empty($data['questioncategoryid'])) {
                    $usable = \mod_mhcat\item_bank::preview_strands(
                        (int) $data['questioncategoryid'],
                        !empty($data['includesubcategories']),
                        $data['reportceiling'] ?: null
                    );
                    $short = [];
                    foreach ($parsed as $code => $n) {
                        $have = (int) ($usable[$code] ?? 0);
                        if ($have < $n) {
                            $short[] = get_string(
                                'err_strandshortone',
                                'mhcat',
                                (object) ['code' => $code, 'quota' => $n, 'usable' => $have]
                            );
                        }
                    }
                    if ($short) {
                        $errors['strandquotas'] = get_string('err_strandshort', 'mhcat', implode('; ', $short));
                    }
                }
            } catch (moodle_exception $e) {
                $errors['strandquotas'] = $e->getMessage();
            }
        } else if ($total < 1) {
            $errors['maxitems'] = get_string('err_maxitems1', 'mhcat');
        }

        $min = (int) ($data['minitems'] ?? 0);
        if ($min < 1 || ($total > 0 && $min > $total)) {
            $errors['minitems'] = get_string('err_minitemsrange', 'mhcat', max(1, $total));
        }

        $se = (float) ($data['sethreshold'] ?? 0);
        if ($se != 0 && ($se < 0.10 || $se > 2.0)) {
            $errors['sethreshold'] = get_string('err_sethreshold', 'mhcat');
        }

        $k = (int) ($data['randomesque'] ?? 0);
        if ($k < 1 || $k > 20) {
            $errors['randomesque'] = get_string('err_randomesque', 'mhcat');
        }

        $gse = (float) ($data['startinggse'] ?? 0);
        if ($gse < 10 || $gse > 90) {
            $errors['startinggse'] = get_string('err_startinggse', 'mhcat');
        }

        $gap = (int) ($data['retakegapdays'] ?? 0);
        if (!empty($data['allowretakes']) && ($gap < 0 || $gap > 365)) {
            $errors['retakegapdays'] = get_string('err_retakegapdays', 'mhcat');
        }

        if (!empty($data['timelimit']) && $data['timelimit'] < 0) {
            $errors['timelimit'] = get_string('err_timelimit', 'mhcat');
        }

        if (
            !empty($data['timeopen']) && !empty($data['timeclose'])
                && $data['timeclose'] < $data['timeopen']
        ) {
            $errors['timeclose'] = get_string('err_closebeforeopen', 'mhcat');
        }

        return $errors;
    }
}
