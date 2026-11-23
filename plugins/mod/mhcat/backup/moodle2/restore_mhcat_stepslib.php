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
 * Restore structure steps for mod_mhcat.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Restore structure for mod_mhcat.
 *
 * Attempt times are kept as backed up, because the retake gap and the
 * progress page read them.
 *
 * The category, item, response and answer ids are written as backed up and
 * settled in after_restore(). Core creates the question mappings before any
 * activity, but on 5.x the final task still moves module bank categories,
 * rewrites the mapping of an old top category and, on the same site, deletes
 * the course-level copies made for an activity whose bank module was left
 * out, so only after_restore() sees ids that are sure to exist. An id is
 * taken from the mapping when the mapped row exists. Else the original is
 * kept only where it is provably the one backed up: a category whose stamp
 * matches the backup, or, on the same site, a question whose stamp matches,
 * or, for a question the backup does not describe, one in the bank the
 * activity settled on. A backup made before 2026100800 without the bank
 * carries no category stamp; there, as core does for quiz, the original
 * category is kept on the same site when it exists and the restorer holds
 * moodle/question:useall in its context. Else the category and response ids
 * become 0 and the item is dropped, so a restore never points at an
 * unrelated category or question that happens to share the id.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class restore_mhcat_activity_structure_step extends restore_activity_structure_step {
    /**
     * Paths.
     *
     * @return restore_path_element[]
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');
        $paths[] = new restore_path_element('mhcat', '/activity/mhcat');
        $paths[] = new restore_path_element('mhcat_item', '/activity/mhcat/items/item');
        if ($userinfo) {
            $paths[] = new restore_path_element('mhcat_attempt', '/activity/mhcat/attempts/attempt');
            $paths[] = new restore_path_element('mhcat_response', '/activity/mhcat/attempts/attempt/responses/response');
            $paths[] = new restore_path_element('mhcat_strand', '/activity/mhcat/attempts/attempt/strands/strand');
            $paths[] = new restore_path_element('mhcat_grant', '/activity/mhcat/grants/grant');
        }
        return $this->prepare_activity_structure($paths);
    }

    /** @var int category id as backed up */
    protected $oldcategoryid = 0;

    /** @var string stamp of that category as backed up, empty in backups made before 2026100800 */
    protected $categorystamp = '';

    /** @var int[] settled question id => question id as backed up, for the open items' options */
    protected $oldquestion = [];

    /** @var int[] question id as backed up => settled question id */
    protected $settledquestion = [];

    /**
     * The activity.
     *
     * @param array $data
     */
    protected function process_mhcat($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $this->oldcategoryid = (int) $data->questioncategoryid;
        $this->categorystamp = isset($data->categorystamp) ? (string) $data->categorystamp : '';
        unset($data->categorystamp);
        $data->course = $this->get_courseid();
        $data->timecreated = time();
        $data->timemodified = time();
        $newitemid = $DB->insert_record('mhcat', $data);
        $this->apply_activity_instance($newitemid);

        // Back from the recycle bin with its sittings: the copy kept at deletion would double every one.
        if (
            $this->get_setting_value('userinfo') && $this->task->is_samesite()
                && $DB->record_exists('mhcat', ['id' => $oldid, 'course' => 0])
        ) {
            $kept = $DB->get_fieldset_select('mhcat_attempts', 'id', 'catquizid = ?', [$oldid]);
            foreach ($kept as $attemptid) {
                $DB->delete_records('mhcat_attempt_strands', ['attemptid' => $attemptid]);
            }
            $DB->delete_records('mhcat_attempts', ['catquizid' => $oldid]);
            $DB->delete_records('mhcat', ['id' => $oldid]);
        }
    }

    /**
     * An item.
     *
     * @param array $data
     */
    protected function process_mhcat_item($data) {
        global $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->catquizid = $this->get_new_parentid('mhcat');
        $data->timecreated = time();
        $data->timemodified = time();
        $newitemid = $DB->insert_record('mhcat_items', $data);
        $this->set_mapping('mhcat_item', $oldid, $newitemid);
    }

    /**
     * An attempt.
     *
     * @param array $data
     */
    protected function process_mhcat_attempt($data) {
        global $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->catquizid = $this->get_new_parentid('mhcat');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if (!empty($data->currentitemid)) {
            $data->currentitemid = (int) $this->get_mappingid('mhcat_item', $data->currentitemid);
        }
        $newitemid = $DB->insert_record('mhcat_attempts', $data);
        $this->set_mapping('mhcat_attempt', $oldid, $newitemid);
    }

    /**
     * A response.
     *
     * @param array $data
     */
    protected function process_mhcat_response($data) {
        global $DB;
        $data = (object) $data;
        $data->attemptid = $this->get_new_parentid('mhcat_attempt');
        $data->itemid = (int) $this->get_mappingid('mhcat_item', $data->itemid);
        $DB->insert_record('mhcat_responses', $data);
    }

    /**
     * A strand row.
     *
     * @param array $data
     */
    protected function process_mhcat_strand($data) {
        global $DB;
        $data = (object) $data;
        $data->attemptid = $this->get_new_parentid('mhcat_attempt');
        $DB->insert_record('mhcat_attempt_strands', $data);
    }

    /**
     * A grant.
     *
     * @param array $data
     */
    protected function process_mhcat_grant($data) {
        global $DB;
        $data = (object) $data;
        $oldid = $data->id;
        $data->catquizid = $this->get_new_parentid('mhcat');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->grantedby = $this->get_mappingid('user', $data->grantedby) ?: 0;
        $data->attemptid = $data->attemptid ? (int) $this->get_mappingid('mhcat_attempt', $data->attemptid) : 0;
        $data->setaside = $data->setaside ? (int) $this->get_mappingid('mhcat_attempt', $data->setaside) : 0;
        $newitemid = $DB->insert_record('mhcat_grants', $data);
        $this->set_mapping('mhcat_grant', $oldid, $newitemid);
    }

    /**
     * Files, and grant ids on attempts once the grants exist.
     */
    protected function after_execute() {
        global $DB;
        $this->add_related_files('mod_mhcat', 'intro', null);
        $newid = $this->get_new_parentid('mhcat');
        if ($newid) {
            $rows = $DB->get_records_select('mhcat_attempts', 'catquizid = ? AND grantid <> 0', [$newid], '', 'id, grantid');
            foreach ($rows as $row) {
                $DB->set_field(
                    'mhcat_attempts',
                    'grantid',
                    (int) $this->get_mappingid('mhcat_grant', $row->grantid),
                    ['id' => $row->id]
                );
            }
        }
    }

    /**
     * Point the activity, its items, responses and the open attempt's options
     * at the bank this restore settled on.
     */
    protected function after_restore() {
        global $DB;
        $mhcatid = (int) $this->task->get_activityid();
        $mhcat = $DB->get_record('mhcat', ['id' => $mhcatid], 'id, questioncategoryid');
        if (!$mhcat) {
            return;
        }
        $catid = $this->settle_category($this->oldcategoryid ?: (int) $mhcat->questioncategoryid);
        if ($catid !== (int) $mhcat->questioncategoryid) {
            $DB->set_field('mhcat', 'questioncategoryid', $catid, ['id' => $mhcatid]);
        }
        // Items outside the current tree stay live after a category change (sync never removes rows),
        // so the whole bank, not the tree, bounds which questions the restore may keep.
        $bankcontextid = $catid ? (int) $DB->get_field('question_categories', 'contextid', ['id' => $catid]) : 0;

        $items = $DB->get_records('mhcat_items', ['catquizid' => $mhcatid], '', 'id, questionid');
        $moves = [];
        foreach ($items as $item) {
            $qid = $this->settle_question((int) $item->questionid, $bankcontextid);
            if ($qid === (int) $item->questionid) {
                continue;
            }
            if (!$qid) {
                // The engine loads the question of every active item, and (catquizid, questionid) is
                // unique, so an item with no question cannot stay. Its responses keep their history,
                // as after Delete on the items page.
                $DB->delete_records('mhcat_items', ['id' => $item->id, 'catquizid' => $mhcatid]);
                continue;
            }
            $moves[(int) $item->id] = $qid;
        }
        // A new question id can equal the old id of another item of this activity, so every moving
        // row first parks on a negative id to keep (catquizid, questionid) unique along the way.
        foreach (array_keys($moves) as $itemid) {
            $DB->set_field('mhcat_items', 'questionid', -$itemid, ['id' => $itemid]);
        }
        foreach ($moves as $itemid => $qid) {
            $DB->set_field('mhcat_items', 'questionid', $qid, ['id' => $itemid]);
        }

        $attempts = $DB->get_records('mhcat_attempts', ['catquizid' => $mhcatid], '', 'id, currentitemid, currentoptions');
        if (!$attempts) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($attempts));
        $responses = $DB->get_recordset_select(
            'mhcat_responses',
            "attemptid $insql",
            $params,
            '',
            'id, questionid, answerid, optionorder'
        );
        foreach ($responses as $r) {
            $oldq = (int) $r->questionid;
            $newq = $this->settle_question($oldq, $bankcontextid);
            $upd = (object) [
                'id' => $r->id,
                'questionid' => $newq,
                'answerid' => $r->answerid ? $this->settle_answer((int) $r->answerid, $oldq, $newq) : $r->answerid,
                'optionorder' => $this->settle_answer_list((string) $r->optionorder, $oldq, $newq),
            ];
            if (
                $upd->questionid !== $oldq || (int) $upd->answerid !== (int) $r->answerid
                    || (string) $upd->optionorder !== (string) $r->optionorder
            ) {
                $DB->update_record('mhcat_responses', $upd);
            }
        }
        $responses->close();

        foreach ($attempts as $a) {
            if (empty($a->currentitemid) || $a->currentoptions === null || $a->currentoptions === '') {
                continue;
            }
            $newq = (int) $DB->get_field('mhcat_items', 'questionid', ['id' => $a->currentitemid]);
            $oldq = $this->oldquestion[$newq] ?? $newq;
            $list = $this->settle_answer_list((string) $a->currentoptions, $oldq, $newq);
            if ($list === (string) $a->currentoptions) {
                continue;
            }
            // An option the restore could not place would let a submit record an answer of another
            // question, so the open item is dropped and the engine serves a fresh one.
            $DB->update_record('mhcat_attempts', $list === ''
                ? (object) ['id' => $a->id, 'currentitemid' => 0, 'currentoptions' => null]
                : (object) ['id' => $a->id, 'currentoptions' => $list]);
        }
    }

    /**
     * The category the restored activity should use.
     *
     * @param int $oldid category id as backed up
     * @return int
     */
    protected function settle_category(int $oldid): int {
        global $DB;
        if ($oldid <= 0) {
            return 0;
        }
        $new = (int) $this->get_mappingid('question_category', $oldid);
        if ($new && $DB->record_exists('question_categories', ['id' => $new])) {
            return $new;
        }
        $stamp = $this->categorystamp;
        if ($stamp === '') {
            // Backups made before 2026100800 carry the stamp only in questions.xml, when the bank was in them.
            $rec = restore_dbops::get_backup_ids_record($this->get_restoreid(), 'question_category', $oldid);
            if ($rec && !empty($rec->info->stamp)) {
                $stamp = (string) $rec->info->stamp;
            }
        }
        if ($stamp !== '') {
            return $DB->record_exists('question_categories', ['id' => $oldid, 'stamp' => $stamp]) ? $oldid : 0;
        }
        // With no stamp anywhere the bank was left out of an old backup. Core keeps a quiz's random-slot
        // category on the same rule (category_condition::restore_filtercondition), and the plugin kept
        // the id before 2026100800; returning 0 here would empty every such restore.
        $contextid = $this->task->is_samesite()
            ? (int) $DB->get_field('question_categories', 'contextid', ['id' => $oldid]) : 0;
        $context = $contextid ? context::instance_by_id($contextid, IGNORE_MISSING) : false;
        if ($context && has_capability('moodle/question:useall', $context)) {
            return $oldid;
        }
        return 0;
    }

    /**
     * The question an item or response should use.
     *
     * @param int $oldid question id as backed up
     * @param int $bankcontextid context of the bank the activity settled on, 0 when none
     * @return int 0 when the question cannot be placed
     */
    protected function settle_question(int $oldid, int $bankcontextid): int {
        global $DB;
        if ($oldid <= 0) {
            return 0;
        }
        if (isset($this->settledquestion[$oldid])) {
            return $this->settledquestion[$oldid];
        }
        $new = (int) $this->get_mappingid('question', $oldid);
        if (!$new || !$DB->record_exists('question', ['id' => $new])) {
            $new = 0;
            $live = $this->task->is_samesite() ? $DB->get_record_sql(
                'SELECT q.stamp, qc.contextid
                   FROM {question} q
                   JOIN {question_versions} qv ON qv.questionid = q.id
                   JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                   JOIN {question_categories} qc ON qc.id = qbe.questioncategoryid
                  WHERE q.id = ?',
                [$oldid]
            ) : false;
            if ($live) {
                $rec = restore_dbops::get_backup_ids_record($this->get_restoreid(), 'question', $oldid);
                if ($rec && !empty($rec->info->stamp)) {
                    // A site can share its id with a clone, so the stamp, not the id, proves identity.
                    if ((string) $live->stamp === (string) $rec->info->stamp) {
                        $new = $oldid;
                    }
                } else if ($bankcontextid && (int) $live->contextid === $bankcontextid) {
                    // Older backups, and responses to a deleted item, carry no question record; staying
                    // inside the bank the activity already trusts is the best proof left.
                    $new = $oldid;
                }
            }
        }
        $this->settledquestion[$oldid] = $new;
        if ($new) {
            $this->oldquestion[$new] = $oldid;
        }
        return $new;
    }

    /**
     * The answer id to keep for a settled question.
     *
     * @param int $oldanswer answer id as backed up
     * @param int $oldq question id as backed up
     * @param int $newq settled question id
     * @return int 0 when the answer cannot be placed
     */
    protected function settle_answer(int $oldanswer, int $oldq, int $newq): int {
        global $DB;
        if (!$newq) {
            return 0;
        }
        $candidate = $newq === $oldq ? $oldanswer : (int) $this->get_mappingid('question_answer', $oldanswer);
        if ($candidate && $DB->record_exists('question_answers', ['id' => $candidate, 'question' => $newq])) {
            return $candidate;
        }
        return 0;
    }

    /**
     * A comma list of answer ids, settled; empty when any of them cannot be placed.
     *
     * @param string $list
     * @param int $oldq
     * @param int $newq
     * @return string
     */
    protected function settle_answer_list(string $list, int $oldq, int $newq): string {
        if (trim($list) === '') {
            return $list;
        }
        $out = [];
        foreach (explode(',', $list) as $id) {
            $new = $this->settle_answer((int) $id, $oldq, $newq);
            if (!$new) {
                return '';
            }
            $out[] = $new;
        }
        return implode(',', $out);
    }
}
