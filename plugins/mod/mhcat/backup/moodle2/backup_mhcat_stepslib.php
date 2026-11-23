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
 * Backup structure steps for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Backup structure for mod_mhcat: every current field of the activity, its
 * items, and with user data its attempts, responses, strand rows and grants,
 * so a Duplicate keeps quotas, ceiling, effort and retake settings and item
 * metadata.
 *
 * The activity points at a question category and its items at questions, so
 * the backup carries them the way 5.x core expects of an activity that uses a
 * bank (quiz is the model): it annotates the bank entries of the items and of
 * the category tree, which the task's backup_calculate_question_categories
 * step turns into question categories for questions.xml. The category's stamp
 * is written too, so a restore that finds no mapping can tell the original
 * category from an unrelated one that happens to have the same id.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class backup_mhcat_activity_structure_step extends backup_activity_structure_step {
    /**
     * Define the structure.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $mhcat = new backup_nested_element('mhcat', ['id'], [
            'name', 'intro', 'introformat', 'questioncategoryid', 'categorystamp', 'includesubcategories',
            'minitems', 'maxitems', 'sethreshold', 'startingtheta', 'mintheta', 'maxtheta',
            'strandquotas', 'randomesque', 'reportceiling', 'effortscoring', 'strandcheck',
            'allowretakes', 'retakegapdays', 'attemptlabel',
            'cefr_a1', 'cefr_a2', 'cefr_b1', 'cefr_b2', 'cefr_c1',
            'quizpassword', 'timelimit', 'timeopen', 'timeclose',
            'timecreated', 'timemodified',
        ]);

        $items = new backup_nested_element('items');
        $item = new backup_nested_element('item', ['id'], [
            'questionid', 'difficulty', 'discrimination', 'guessing', 'status',
            'strand', 'gse', 'bucket', 'calibstatus', 'exposuregroup', 'passagekey', 'wordcount', 'irtsource',
            'timesadministered', 'timescorrect', 'timecreated', 'timemodified',
        ]);

        $attempts = new backup_nested_element('attempts');
        $attempt = new backup_nested_element('attempt', ['id'], [
            'userid', 'currenttheta', 'currentse', 'itemsadministered', 'itemscorrect',
            'currentitemid', 'currentoptions', 'timeserved', 'quotas', 'calibrated', 'purpose',
            'effortlevel', 'effortflags', 'rapidcount', 'grantid', 'confidence', 'integrityflags',
            'cefrlevel', 'gselevel', 'stopreason', 'status', 'timestarted', 'timefinished',
            'timecreated', 'timemodified',
        ]);

        $responses = new backup_nested_element('responses');
        $response = new backup_nested_element('response', ['id'], [
            'itemid', 'questionid', 'strand', 'correct', 'answerid', 'optionorder',
            'param_a', 'param_b', 'param_c', 'theta_before', 'se_before',
            'theta_after', 'se_after', 'info_value', 'answerposition', 'responsetime',
            'timeserved', 'rapid', 'scored', 'sequencenumber', 'timecreated',
        ]);

        $strands = new backup_nested_element('strands');
        $strand = new backup_nested_element('strand', ['id'], [
            'strand', 'answered', 'correct', 'expected', 'variance', 'zscore', 'checkflag',
            'theta', 'se', 'timecreated',
        ]);

        $grants = new backup_nested_element('grants');
        $grant = new backup_nested_element('grant', ['id'], [
            'userid', 'grantedby', 'reason', 'setaside', 'attemptid', 'timecreated',
        ]);

        $mhcat->add_child($items);
        $items->add_child($item);
        $mhcat->add_child($attempts);
        $attempts->add_child($attempt);
        $attempt->add_child($responses);
        $responses->add_child($response);
        $attempt->add_child($strands);
        $strands->add_child($strand);
        $mhcat->add_child($grants);
        $grants->add_child($grant);

        $mhcat->set_source_sql(
            'SELECT m.*, qc.stamp AS categorystamp
               FROM {mhcat} m
          LEFT JOIN {question_categories} qc ON qc.id = m.questioncategoryid
              WHERE m.id = ?',
            [backup::VAR_ACTIVITYID]
        );
        $item->set_source_table('mhcat_items', ['catquizid' => backup::VAR_PARENTID]);

        if ($this->get_setting_value('userinfo')) {
            $attempt->set_source_table('mhcat_attempts', ['catquizid' => backup::VAR_PARENTID]);
            $response->set_source_table('mhcat_responses', ['attemptid' => backup::VAR_PARENTID]);
            $strand->set_source_table('mhcat_attempt_strands', ['attemptid' => backup::VAR_PARENTID]);
            $grant->set_source_table('mhcat_grants', ['catquizid' => backup::VAR_PARENTID]);
        }

        $attempt->annotate_ids('user', 'userid');
        $grant->annotate_ids('user', 'userid');
        $grant->annotate_ids('user', 'grantedby');
        $mhcat->annotate_files('mod_mhcat', 'intro', null);

        $this->annotate_question_bank((int) $this->task->get_activityid());

        return $this->prepare_activity_structure($mhcat);
    }

    /**
     * Annotate what the activity uses from the question bank.
     *
     * Bank entries of the items' questions and of every question in the
     * category tree make their categories travel (core only reads
     * question_bank_entry annotations on 5.x). The category itself and its
     * ancestors are annotated directly, because core adds only one level of
     * parents and NELTCAT holds no questions of its own (top, NELTCAT, level,
     * strand), so without this the category the activity points at would be
     * missing whenever the bank module is not part of the backup.
     *
     * @param int $mhcatid
     */
    protected function annotate_question_bank(int $mhcatid): void {
        global $DB;
        $mhcat = $DB->get_record('mhcat', ['id' => $mhcatid], 'id, questioncategoryid, includesubcategories');
        if (!$mhcat) {
            return;
        }
        $backupid = $this->get_backupid();
        $entryids = $DB->get_fieldset_sql(
            'SELECT DISTINCT qv.questionbankentryid
               FROM {question_versions} qv
               JOIN {mhcat_items} i ON i.questionid = qv.questionid
              WHERE i.catquizid = ?',
            [$mhcatid]
        );
        $catids = \mod_mhcat\item_bank::category_ids(
            (int) $mhcat->questioncategoryid,
            !empty($mhcat->includesubcategories)
        );
        if ($catids) {
            [$insql, $params] = $DB->get_in_or_equal($catids);
            $entryids = array_merge(
                $entryids,
                $DB->get_fieldset_select('question_bank_entries', 'id', "questioncategoryid $insql", $params)
            );
        }
        foreach (array_unique(array_map('intval', $entryids)) as $entryid) {
            backup_structure_dbops::insert_backup_ids_record($backupid, 'question_bank_entry', $entryid);
        }
        $catid = (int) $mhcat->questioncategoryid;
        $seen = [];
        while ($catid > 0 && !isset($seen[$catid])) {
            $seen[$catid] = true;
            $parent = $DB->get_field('question_categories', 'parent', ['id' => $catid]);
            if ($parent === false) {
                break;
            }
            backup_structure_dbops::insert_backup_ids_record($backupid, 'question_category', $catid);
            $catid = (int) $parent;
        }
    }
}
