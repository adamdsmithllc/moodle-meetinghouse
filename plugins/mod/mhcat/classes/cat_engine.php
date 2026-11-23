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

namespace mod_mhcat;

use mod_mhcat\irt\ability_estimator;
use mod_mhcat\irt\item_selector;
use mod_mhcat\irt\model_3pl;
use mod_mhcat\irt\stopping_rule;
use mod_mhcat\irt\strand_balancer;

/**
 * The CAT engine: access, attempts, serving, scoring and closing.
 *
 * The decision code (decide_next, final_score) is static and takes plain
 * arrays so the simulation harness runs exactly what a live sitting runs.
 * Everything that reads or writes the database goes through an instance.
 * Serve and submit run under a per-attempt lock so a double click or two tabs
 * cannot record two answers to one item or collide on the sequence index.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class cat_engine {
    /** Seconds after the deadline an answer already sent is still recorded. */
    public const GRACE = 15;

    /** Seconds past the deadline after which the close task closes a sitting. */
    public const TASK_GRACE = 60;

    /**
     * Seconds the Start guard adds to the stopping rule's time guard. The first
     * question is fetched a few seconds after Start, so a limit just over the
     * guard could pass at Start and still stop on time_guard. Start only; the
     * engine's own threshold is unchanged.
     */
    public const START_MARGIN = 30;

    /** Prior standard deviation of the estimator, in logits. */
    public const PRIOR_SD = 3.0;

    /** @var \stdClass */
    protected \stdClass $mhcat;

    /** @var \moodle_database */
    protected \moodle_database $db;

    /** @var \context_module|null */
    protected ?\context_module $context = null;

    /**
     * Constructor.
     *
     * @param object $mhcat mhcat row
     */
    public function __construct(object $mhcat) {
        global $DB;
        $this->mhcat = (object) (array) $mhcat;
        $this->db = $DB;
    }

    // Access.

    /**
     * Apply the same rules as view.php: capability, the password, open and
     * close times, and the retake rule when starting. A sitting already
     * running may finish to its own deadline after the close time.
     *
     * @param \context_module $context
     * @param bool $starting true when this request would start a new attempt
     * @throws \moodle_exception
     */
    public function check_access(\context_module $context, bool $starting): void {
        global $SESSION, $USER;
        require_capability('mod/mhcat:attempt', $context);
        if (!empty($this->mhcat->quizpassword) && empty($SESSION->mhcat_password[$this->mhcat->id])) {
            throw new \moodle_exception('err_passwordrequired', 'mhcat');
        }
        if (!$starting) {
            return;
        }
        $now = time();
        if (!empty($this->mhcat->timeopen) && $now < (int) $this->mhcat->timeopen) {
            throw new \moodle_exception('err_notopen', 'mhcat', '', userdate($this->mhcat->timeopen));
        }
        if (!empty($this->mhcat->timeclose) && $now > (int) $this->mhcat->timeclose) {
            throw new \moodle_exception('err_closed', 'mhcat', '', userdate($this->mhcat->timeclose));
        }
        $can = $this->can_start((int) $USER->id);
        if (!$can['allowed']) {
            throw new \moodle_exception(
                'err_retakewait',
                'mhcat',
                '',
                $can['from'] ? userdate($can['from'], get_string('strftimedate', 'langconfig')) : ''
            );
        }
    }

    /**
     * Whether the user may start (or resume) an attempt.
     *
     * Abandoned and superseded attempts do not start the gap.
     *
     * @param int $userid
     * @return array allowed (bool), reason (inprogress, first, granted, gap, noretakes, wait),
     *     from (timestamp a new sitting opens, 0 when not known)
     */
    public function can_start(int $userid): array {
        if ($this->get_attempt_for_user($userid)) {
            return ['allowed' => true, 'reason' => 'inprogress', 'from' => 0];
        }
        if ($this->open_grant($userid)) {
            return ['allowed' => true, 'reason' => 'granted', 'from' => 0];
        }
        $latest = $this->db->get_records(
            'mhcat_attempts',
            ['catquizid' => $this->mhcat->id, 'userid' => $userid, 'status' => 'completed'],
            'timefinished DESC, id DESC',
            '*',
            0,
            1
        );
        $latest = reset($latest);
        if (!$latest) {
            return ['allowed' => true, 'reason' => 'first', 'from' => 0];
        }
        if (empty($this->mhcat->allowretakes)) {
            return ['allowed' => false, 'reason' => 'noretakes', 'from' => 0];
        }
        $closed = (int) $latest->timefinished ?: (int) $latest->timemodified;
        $from = $closed + max(0, (int) ($this->mhcat->retakegapdays ?? 0)) * DAYSECS;
        if (time() >= $from) {
            return ['allowed' => true, 'reason' => 'gap', 'from' => $from];
        }
        return ['allowed' => false, 'reason' => 'wait', 'from' => $from];
    }

    /**
     * The staff grant the user has not used yet, if any.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    protected function open_grant(int $userid): ?\stdClass {
        $grants = $this->db->get_records(
            'mhcat_grants',
            ['catquizid' => $this->mhcat->id, 'userid' => $userid, 'attemptid' => 0],
            'id ASC',
            '*',
            0,
            1
        );
        return $grants ? reset($grants) : null;
    }

    /**
     * The user's attempt in progress, if any.
     *
     * @param int $userid
     * @return \stdClass|null
     */
    public function get_attempt_for_user(int $userid): ?\stdClass {
        $rows = $this->db->get_records(
            'mhcat_attempts',
            ['catquizid' => $this->mhcat->id, 'userid' => $userid, 'status' => 'inprogress'],
            'id DESC',
            '*',
            0,
            1
        );
        return $rows ? reset($rows) : null;
    }

    /**
     * Why a new sitting could not be served a first question, or null when it can.
     *
     * Without this a Start on an empty pool creates an attempt that closes at
     * once as pool_exhausted, or as time_guard when the time limit is shorter
     * than the guard, which uses up the one sitting when retakes are off.
     *
     * @return string|null nocategory, noactive, nostrand, ceiling or timelimit
     */
    public function first_item_problem(): ?string {
        $items = $this->db->get_records('mhcat_items', ['catquizid' => $this->mhcat->id, 'status' => 1]);
        return self::first_item_problem_for(
            $items,
            item_bank::quotas_or_empty($this->mhcat->strandquotas ?? ''),
            item_bank::pool_max_gse($this->mhcat->reportceiling ?? null),
            !empty($this->mhcat->questioncategoryid),
            (int) ($this->mhcat->timelimit ?? 0)
        );
    }

    /**
     * Pure form of first_item_problem(), on the rules decide_next() applies to
     * an attempt with no responses. The earlier-attempt filter is left out on
     * purpose: item_selector::eligible() falls back to seen items rather than
     * return nothing, so it never decides whether a first item exists.
     *
     * @param object[] $items Active item rows.
     * @param int[] $quotas Code => quota, [] for one pool.
     * @param float|null $poolmax Output of item_bank::pool_max_gse().
     * @param bool $hascategory Whether the activity names a question category.
     * @param int $timelimit Seconds, 0 for untimed.
     * @return string|null
     */
    public static function first_item_problem_for(
        array $items,
        array $quotas,
        ?float $poolmax,
        bool $hascategory,
        int $timelimit = 0
    ): ?string {
        $strands = $quotas ? array_map('strval', array_keys($quotas)) : [null];
        foreach ($strands as $strand) {
            if (item_selector::eligible($items, ['strand' => $strand, 'poolmaxgse' => $poolmax, 'k' => 1])) {
                return self::timelimit_too_short($timelimit) ? 'timelimit' : null;
            }
        }
        $active = array_filter($items, fn($i) => (int) $i->status === 1);
        if (!$active) {
            return $hascategory ? 'noactive' : 'nocategory';
        }
        if ($quotas) {
            $instrand = array_filter($active, fn($i) => in_array((string) $i->strand, $strands, true));
            if (!$instrand) {
                return 'nostrand';
            }
        }
        return 'ceiling';
    }

    /**
     * Whether stopping_rule::check() would stop a fresh sitting before its first
     * question once START_MARGIN seconds have passed. The rule itself is asked,
     * on the state decide_next() hands it at the start, so the guard follows any
     * change to the rule and differs from it only by the margin.
     *
     * @param int $timelimit Seconds, 0 for untimed.
     * @return bool
     */
    public static function timelimit_too_short(int $timelimit): bool {
        if ($timelimit <= 0) {
            return false;
        }
        $check = stopping_rule::check([
            'timelimit' => $timelimit, 'deadline' => $timelimit, 'now' => self::START_MARGIN, 'guardtimes' => [],
            'quotas_met' => false, 'nothing_left' => false,
        ]);
        return in_array($check['reason'], ['time_guard', 'time_expired'], true);
    }

    /**
     * Shortest time limit, in whole seconds, the Start guard accepts.
     *
     * @return int
     */
    public static function min_timelimit(): int {
        return (int) ceil(stopping_rule::guard_seconds([]) + self::START_MARGIN);
    }

    /**
     * The activity's module context.
     *
     * @return \context_module|null
     */
    protected function context(): ?\context_module {
        if ($this->context === null) {
            $cm = get_coursemodule_from_instance('mhcat', $this->mhcat->id, $this->mhcat->course ?? 0, false, IGNORE_MISSING);
            $this->context = $cm ? \context_module::instance($cm->id) : null;
        }
        return $this->context;
    }

    // Attempts.

    /**
     * Start an attempt, or return the one in progress.
     *
     * @param int $userid
     * @return \stdClass
     * @throws \moodle_exception err_retakewait when the retake rule says no, noitems_student
     *     when no first question could be served
     */
    public function start_attempt(int $userid): \stdClass {
        $running = $this->get_attempt_for_user($userid);
        if ($running) {
            return $running;
        }
        $can = $this->can_start($userid);
        if (!$can['allowed']) {
            throw new \moodle_exception(
                'err_retakewait',
                'mhcat',
                '',
                $can['from'] ? userdate($can['from'], get_string('strftimedate', 'langconfig')) : ''
            );
        }
        if ($this->first_item_problem() !== null) {
            throw new \moodle_exception('noitems_student', 'mhcat');
        }
        $grant = $can['reason'] === 'granted' ? $this->open_grant($userid) : null;
        $now = time();
        $quotas = item_bank::quotas_or_empty($this->mhcat->strandquotas ?? '');
        $label = (string) ($this->mhcat->attemptlabel ?? '');
        $attempt = (object) [
            'catquizid'         => $this->mhcat->id,
            'userid'            => $userid,
            'currenttheta'      => (float) $this->mhcat->startingtheta,
            'currentse'         => self::PRIOR_SD,
            'itemsadministered' => 0,
            'itemscorrect'      => 0,
            'currentitemid'     => 0,
            'timeserved'        => 0,
            'quotas'            => $quotas ? item_bank::normalize_quotas($quotas) : null,
            'calibrated'        => 0,
            'purpose'           => in_array($label, ['entry', 'exit'], true) ? $label : null,
            'rapidcount'        => 0,
            'grantid'           => $grant ? (int) $grant->id : 0,
            'status'            => 'inprogress',
            'timestarted'       => $now,
            'timefinished'      => 0,
            'timecreated'       => $now,
            'timemodified'      => $now,
        ];
        $attempt->id = $this->db->insert_record('mhcat_attempts', $attempt);
        if ($grant) {
            $this->db->set_field('mhcat_grants', 'attemptid', $attempt->id, ['id' => $grant->id]);
        }
        $attempt = $this->db->get_record('mhcat_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
        if ($context = $this->context()) {
            event\attempt_started::create_from_attempt($attempt, $context)->trigger();
        }
        return $attempt;
    }

    /**
     * Total questions of a full sitting.
     *
     * @param \stdClass $attempt
     * @return int
     */
    public function total_items(\stdClass $attempt): int {
        return integrity_analyzer::attempt_total($this->mhcat, $attempt);
    }

    /**
     * The deadline, or 0 for an untimed activity.
     *
     * @param \stdClass $attempt
     * @return int
     */
    public function deadline(\stdClass $attempt): int {
        $limit = (int) ($this->mhcat->timelimit ?? 0);
        if ($limit <= 0 || empty($attempt->timestarted)) {
            return 0;
        }
        return (int) $attempt->timestarted + $limit;
    }

    /**
     * Whether the time limit has passed (kept for older callers).
     *
     * @param object $attempt
     * @return bool
     */
    public function is_time_expired(object $attempt): bool {
        $deadline = $this->deadline((object) $attempt);
        return $deadline > 0 && time() >= $deadline;
    }

    /**
     * Seconds left, or 0 for an untimed activity.
     *
     * @param \stdClass $attempt
     * @return int
     */
    public function get_time_remaining(\stdClass $attempt): int {
        $deadline = $this->deadline($attempt);
        return $deadline ? max(0, $deadline - time()) : 0;
    }

    /**
     * Close a running timed attempt whose deadline has passed.
     *
     * @param \stdClass $attempt
     * @param int $grace seconds past the deadline to wait
     * @return bool true when the attempt is (now) closed
     */
    public function close_if_expired(\stdClass $attempt, int $grace = 0): bool {
        if ($attempt->status !== 'inprogress') {
            return true;
        }
        $deadline = $this->deadline($attempt);
        if (!$deadline || time() < $deadline + $grace) {
            return false;
        }
        return $this->with_lock((int) $attempt->id, function () use ($attempt) {
            $fresh = $this->db->get_record('mhcat_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
            if ($fresh->status === 'inprogress') {
                $this->complete_attempt($fresh, 'time_expired');
            }
            return true;
        });
    }

    /**
     * Run a callable under the per-attempt lock.
     *
     * @param int $attemptid
     * @param callable $fn
     * @return mixed
     * @throws \moodle_exception err_busy
     */
    protected function with_lock(int $attemptid, callable $fn) {
        $factory = \core\lock\lock_config::get_lock_factory('mod_mhcat');
        $lock = $factory->get_lock('attempt' . $attemptid, 5);
        if (!$lock) {
            throw new \moodle_exception('err_busy', 'mhcat');
        }
        try {
            return $fn();
        } finally {
            $lock->release();
        }
    }

    // Serving.

    /**
     * Responses of an attempt in sequence order, joined to their items.
     *
     * @param int $attemptid
     * @return \stdClass[]
     */
    public function load_responses(int $attemptid): array {
        return array_values($this->db->get_records_sql(
            "SELECT r.*, i.difficulty, i.discrimination, i.guessing, i.wordcount, i.passagekey,
                    i.calibstatus, i.strand AS itemstrand
               FROM {mhcat_responses} r
          LEFT JOIN {mhcat_items} i ON i.id = r.itemid
              WHERE r.attemptid = ?
           ORDER BY r.sequencenumber ASC",
            [$attemptid]
        ));
    }

    /**
     * Decide what happens next: stop, or which item to serve. Pure.
     *
     * @param array $s items (active rows keyed by id), quotas (code => n, [] for one pool),
     *     responses (each strand, seconds, itemid, questionid, passagekey), theta, se,
     *     earlier (questionid => true), poolmaxgse, k, timelimit, deadline, now,
     *     sethreshold, minitems, maxitems, rng (callable|null).
     * @return array stop (bool), reason, item (object|null with info_at_selection), strand
     */
    public static function decide_next(array $s): array {
        $quotas = $s['quotas'];
        $single = empty($quotas);
        $served = [];
        $passages = [];
        $answered = [];
        $times = [];
        foreach ($s['responses'] as $r) {
            $r = (object) $r;
            $served[$r->itemid] = true;
            if (!empty($r->passagekey)) {
                $passages[$r->passagekey] = true;
            }
            $code = (string) $r->strand;
            $answered[$code] = ($answered[$code] ?? 0) + 1;
            if (isset($r->seconds) && $r->seconds !== null) {
                $times[$code][] = (float) $r->seconds;
                $times['*'][] = (float) $r->seconds;
            }
        }
        $opts = [
            'served' => $served, 'passages' => $passages, 'earlier' => $s['earlier'] ?? [],
            'poolmaxgse' => $s['poolmaxgse'] ?? null, 'k' => (int) $s['k'],
        ];
        $n = count($s['responses']);
        $balancer = $single ? null : new strand_balancer($quotas);
        $due = null;
        $eligible = [];
        if ($single) {
            $eligible = item_selector::eligible($s['items'], $opts + ['strand' => null]);
            $nothing = empty($eligible);
            $quotasmet = false;
            $guardtimes = $times['*'] ?? [];
        } else {
            $bystrand = [];
            $available = [];
            foreach ($quotas as $code => $q) {
                $bystrand[$code] = item_selector::eligible($s['items'], $opts + ['strand' => (string) $code]);
                $available[$code] = !empty($bystrand[$code]);
            }
            $due = $balancer->due($answered, $available);
            $quotasmet = $balancer->quotas_met($answered);
            $nothing = $due === null && !$quotasmet;
            $eligible = $due !== null ? $bystrand[$due] : [];
            $guardtimes = $due !== null ? ($times[$due] ?? []) : [];
        }
        $check = stopping_rule::check([
            'timelimit'    => (int) $s['timelimit'],
            'deadline'     => (int) $s['deadline'],
            'now'          => (int) $s['now'],
            'guardtimes'   => $guardtimes,
            'single_pool'  => $single,
            'quotas_met'   => $quotasmet,
            'sethreshold'  => (float) $s['sethreshold'],
            'se'           => (float) $s['se'],
            'answered'     => $n,
            'minitems'     => (int) $s['minitems'],
            'shares_met'   => $single ? true : $balancer->shares_met($answered),
            'maxitems'     => (int) $s['maxitems'],
            'nothing_left' => $nothing,
        ]);
        if ($check['stop']) {
            return ['stop' => true, 'reason' => $check['reason'], 'item' => null, 'strand' => $due];
        }
        $item = (new item_selector())->select((float) $s['theta'], $eligible, (int) $s['k'], $s['rng'] ?? null);
        if (!$item) {
            return ['stop' => true, 'reason' => 'pool_exhausted', 'item' => null, 'strand' => $due];
        }
        return ['stop' => false, 'reason' => null, 'item' => $item, 'strand' => $due];
    }

    /**
     * Question ids the user answered in any earlier attempt on the site.
     *
     * @param int $userid
     * @param int $attemptid the current attempt, left out
     * @return array questionid => true
     */
    protected function earlier_questions(int $userid, int $attemptid): array {
        $ids = $this->db->get_fieldset_sql(
            "SELECT DISTINCT r.questionid
               FROM {mhcat_responses} r
               JOIN {mhcat_attempts} a ON a.id = r.attemptid
              WHERE a.userid = ? AND a.id <> ?",
            [$userid, $attemptid]
        );
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Serve the current item, or pick and store a new one, or close the sitting.
     *
     * @param \stdClass $attempt
     * @return array finished (bool), item (row), options (answer ids in order), itemnum, total, timeleft
     */
    public function serve_next(\stdClass $attempt): array {
        return $this->with_lock((int) $attempt->id, function () use ($attempt) {
            $attempt = $this->db->get_record('mhcat_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
            $total = $this->total_items($attempt);
            $done = ['finished' => true, 'item' => null, 'options' => [], 'itemnum' => 0,
                'total' => $total, 'timeleft' => 0];
            if ($attempt->status !== 'inprogress') {
                return $done;
            }
            $deadline = $this->deadline($attempt);
            if ($deadline && time() >= $deadline) {
                $this->complete_attempt($attempt, 'time_expired');
                return $done;
            }
            if (!empty($attempt->currentitemid)) {
                $item = $this->db->get_record('mhcat_items', ['id' => $attempt->currentitemid]);
                if ($item) {
                    return ['finished' => false, 'item' => $item,
                        'options' => self::split_ids($attempt->currentoptions),
                        'itemnum' => (int) $attempt->itemsadministered + 1, 'total' => $total,
                        'timeleft' => $this->get_time_remaining($attempt)];
                }
            }
            // A pool emptied under a running sitting, as Delete all does, holds it:
            // the answers so far stay, nothing is scored, and the first call after
            // an import carries on. Finishing here would place the student on the
            // items answered before the pool went.
            if (!$this->db->record_exists('mhcat_items', ['catquizid' => $this->mhcat->id, 'status' => 1])) {
                throw new \moodle_exception('err_poolempty', 'mhcat');
            }
            $decision = $this->decide($attempt);
            if ($decision['stop']) {
                $this->complete_attempt($attempt, $decision['reason']);
                return $done;
            }
            $item = $decision['item'];
            $options = $this->option_order((int) $item->questionid);
            $upd = (object) [
                'id' => $attempt->id,
                'currentitemid' => $item->id,
                'currentoptions' => implode(',', $options),
                'timeserved' => time(),
                'timemodified' => time(),
            ];
            $this->db->update_record('mhcat_attempts', $upd);
            return ['finished' => false, 'item' => $this->db->get_record('mhcat_items', ['id' => $item->id]),
                'options' => $options, 'itemnum' => (int) $attempt->itemsadministered + 1,
                'total' => $total, 'timeleft' => $this->get_time_remaining($attempt)];
        });
    }

    /**
     * Run decide_next on the database state of an attempt.
     *
     * @param \stdClass $attempt
     * @return array
     */
    protected function decide(\stdClass $attempt): array {
        $items = $this->db->get_records('mhcat_items', ['catquizid' => $this->mhcat->id, 'status' => 1]);
        $responses = [];
        foreach ($this->load_responses((int) $attempt->id) as $r) {
            $responses[] = (object) [
                'itemid' => (int) $r->itemid, 'questionid' => (int) $r->questionid,
                'strand' => (string) ($r->strand ?? $r->itemstrand), 'passagekey' => $r->passagekey,
                'seconds' => integrity_analyzer::seconds($r),
            ];
        }
        return self::decide_next([
            'items'       => $items,
            'quotas'      => item_bank::quotas_or_empty($attempt->quotas ?? ''),
            'responses'   => $responses,
            'theta'       => (float) $attempt->currenttheta,
            'se'          => (float) $attempt->currentse,
            'earlier'     => $this->earlier_questions((int) $attempt->userid, (int) $attempt->id),
            'poolmaxgse'  => item_bank::pool_max_gse($this->mhcat->reportceiling ?? null),
            'k'           => max(1, (int) ($this->mhcat->randomesque ?? 5)),
            'timelimit'   => (int) ($this->mhcat->timelimit ?? 0),
            'deadline'    => $this->deadline($attempt),
            'now'         => time(),
            'sethreshold' => (float) $this->mhcat->sethreshold,
            'minitems'    => (int) $this->mhcat->minitems,
            'maxitems'    => (int) $this->mhcat->maxitems,
            'rng'         => null,
        ]);
    }

    /**
     * Answer ids in display order: shuffled when the question says so.
     *
     * @param int $questionid
     * @return int[]
     */
    protected function option_order(int $questionid): array {
        $ids = array_map('intval', $this->db->get_fieldset_select(
            'question_answers',
            'id',
            'question = ?',
            [$questionid]
        ));
        sort($ids);
        $shuffle = $this->db->get_field('qtype_multichoice_options', 'shuffleanswers', ['questionid' => $questionid]);
        if ($shuffle === false || (int) $shuffle) {
            for ($i = count($ids) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
            }
        }
        return $ids;
    }

    /**
     * Comma list to int array.
     *
     * @param string|null $csv
     * @return int[]
     */
    public static function split_ids(?string $csv): array {
        $csv = trim((string) $csv);
        return $csv === '' ? [] : array_map('intval', explode(',', $csv));
    }

    // Answering.

    /**
     * Record the answer to the served item.
     *
     * @param \stdClass $attempt
     * @param int $itemid must be the served item
     * @param int $answerid must be one of its stored options
     * @param int $responsetime page milliseconds, stored for reference only
     * @return array finished (bool), answered (int)
     * @throws \moodle_exception err_attemptclosed, err_itemnotserved, err_answernotinitem, err_busy
     */
    public function submit(\stdClass $attempt, int $itemid, int $answerid, int $responsetime = 0): array {
        return $this->with_lock((int) $attempt->id, function () use ($attempt, $itemid, $answerid, $responsetime) {
            $attempt = $this->db->get_record('mhcat_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
            if ($attempt->status !== 'inprogress') {
                throw new \moodle_exception('err_attemptclosed', 'mhcat');
            }
            if (empty($attempt->currentitemid) || (int) $attempt->currentitemid !== $itemid) {
                throw new \moodle_exception('err_itemnotserved', 'mhcat');
            }
            $options = self::split_ids($attempt->currentoptions);
            $position = array_search($answerid, $options, true);
            if ($position === false) {
                throw new \moodle_exception('err_answernotinitem', 'mhcat');
            }
            $now = time();
            $deadline = $this->deadline($attempt);
            if ($deadline && $now > $deadline + self::GRACE) {
                $this->complete_attempt($attempt, 'time_expired');
                return ['finished' => true, 'answered' => (int) $attempt->itemsadministered];
            }

            $item = $this->db->get_record('mhcat_items', ['id' => $itemid]);
            if (!$item) {
                // The pool lost the item while it was on screen: the answer is
                // dropped and the next call serves another item.
                $this->db->update_record('mhcat_attempts', (object) ['id' => $attempt->id, 'currentitemid' => 0,
                    'currentoptions' => null, 'timeserved' => 0, 'timemodified' => $now]);
                return ['finished' => false, 'answered' => (int) $attempt->itemsadministered];
            }
            $fraction = (float) $this->db->get_field(
                'question_answers',
                'fraction',
                ['id' => $answerid, 'question' => $item->questionid]
            );
            $correct = $fraction > 0.999 ? 1 : 0;
            $a = (float) $item->discrimination;
            $b = (float) $item->difficulty;
            $c = (float) $item->guessing;
            $seq = (int) $attempt->itemsadministered + 1;

            $previous = $this->load_responses((int) $attempt->id);
            $all = [];
            foreach ($previous as $r) {
                $all[] = ['a' => (float) ($r->param_a ?? $r->discrimination), 'b' => (float) ($r->param_b ?? $r->difficulty),
                    'c' => (float) ($r->param_c ?? $r->guessing), 'response' => (int) $r->correct];
            }
            $all[] = ['a' => $a, 'b' => $b, 'c' => $c, 'response' => $correct];
            // Selection uses every answer, rapid ones included, so the test keeps
            // moving down when a candidate gives up on items that are too hard.
            $estimate = $this->estimator()->estimate($all);

            $this->db->insert_record('mhcat_responses', (object) [
                'attemptid'      => $attempt->id,
                'itemid'         => $itemid,
                'questionid'     => $item->questionid,
                'strand'         => $item->strand,
                'correct'        => $correct,
                'answerid'       => $answerid,
                'optionorder'    => (string) $attempt->currentoptions,
                'param_a'        => $a,
                'param_b'        => $b,
                'param_c'        => $c,
                'theta_before'   => (float) $attempt->currenttheta,
                'se_before'      => (float) $attempt->currentse,
                'theta_after'    => $estimate['theta'],
                'se_after'       => $estimate['se'],
                'info_value'     => model_3pl::information((float) $attempt->currenttheta, $a, $b, $c),
                'answerposition' => (int) $position,
                'responsetime'   => max(0, $responsetime),
                'timeserved'     => (int) $attempt->timeserved,
                'rapid'          => 0,
                'scored'         => 1,
                'sequencenumber' => $seq,
                'timecreated'    => $now,
            ]);
            $this->db->execute('UPDATE {mhcat_items}
                                   SET timesadministered = timesadministered + 1,
                                       timescorrect = timescorrect + ?, timemodified = ?
                                 WHERE id = ?', [$correct, $now, $itemid]);

            $attempt->currenttheta = $estimate['theta'];
            $attempt->currentse = $estimate['se'];
            $attempt->itemsadministered = $seq;
            $attempt->itemscorrect = (int) $attempt->itemscorrect + $correct;
            $attempt->currentitemid = 0;
            $attempt->currentoptions = null;
            $attempt->timeserved = 0;
            $attempt->timemodified = $now;
            $this->db->update_record('mhcat_attempts', $attempt);

            if ($deadline && $now >= $deadline) {
                $this->complete_attempt($attempt, 'time_expired');
                return ['finished' => true, 'answered' => $seq];
            }
            $decision = $this->decide($attempt);
            if ($decision['stop']) {
                $this->complete_attempt($attempt, $decision['reason']);
                return ['finished' => true, 'answered' => $seq];
            }
            return ['finished' => false, 'answered' => $seq];
        });
    }

    /**
     * The estimator with the activity's bounds.
     *
     * @return ability_estimator
     */
    protected function estimator(): ability_estimator {
        return new ability_estimator(
            (float) $this->mhcat->mintheta,
            (float) $this->mhcat->maxtheta,
            0.0,
            self::PRIOR_SD
        );
    }

    // Closing.

    /**
     * Effort-moderated final score. Pure.
     *
     * @param array $responses in sequence order, each a, b, c, correct, seconds, wordcount
     * @param bool $effortscoring
     * @param ability_estimator $estimator
     * @return array theta, se, rapid (int[]), scored (int[]), rapidcount, leftout
     */
    public static function final_score(array $responses, bool $effortscoring, ability_estimator $estimator): array {
        $flags = integrity_analyzer::rapid_flags($responses, $effortscoring);
        $ll = ability_estimator::empty_loglik();
        foreach (array_values($responses) as $i => $r) {
            $r = (object) $r;
            if ($flags['scored'][$i]) {
                ability_estimator::add_response($ll, (float) $r->a, (float) $r->b, (float) $r->c, (int) $r->correct);
            }
        }
        $est = $estimator->estimate_from_loglik($ll);
        return ['theta' => $est['theta'], 'se' => $est['se'], 'rapid' => $flags['rapid'],
            'scored' => $flags['scored'], 'rapidcount' => $flags['rapidcount'], 'leftout' => $flags['leftout']];
    }

    /**
     * Close an attempt: score, effort result, strand rows, status, grade, event.
     * Every attempt with at least one answer gets a level; one with none is
     * abandoned, has no level and does not count as a sitting.
     *
     * @param object $attempt
     * @param string $reason stop reason
     * @return array placement plus status, items, correct, stop_reason
     */
    public function complete_attempt(object $attempt, string $reason): array {
        global $CFG;
        require_once($CFG->dirroot . '/mod/mhcat/lib.php');
        $attempt = (object) (array) $attempt;
        $now = time();
        $responses = $this->load_responses((int) $attempt->id);
        $attempt->stopreason = $reason;
        $attempt->timefinished = $now;
        $attempt->timemodified = $now;

        if (empty($responses)) {
            $attempt->status = 'abandoned';
            $attempt->cefrlevel = null;
            $attempt->gselevel = null;
            $attempt->effortlevel = null;
            $attempt->effortflags = null;
            $this->db->update_record('mhcat_attempts', $attempt);
            // A sitting with no answer does not count (design 6.5), so the grant that opened it stays usable.
            $this->db->set_field(
                'mhcat_grants',
                'attemptid',
                0,
                ['catquizid' => $this->mhcat->id, 'attemptid' => $attempt->id]
            );
            $this->fire_completed($attempt);
            return ['status' => 'abandoned', 'items' => 0, 'correct' => 0, 'stop_reason' => $reason];
        }

        $plain = [];
        foreach ($responses as $r) {
            $plain[] = (object) [
                'a' => (float) ($r->param_a ?? $r->discrimination ?? 1.0),
                'b' => (float) ($r->param_b ?? $r->difficulty ?? 0.0),
                'c' => (float) ($r->param_c ?? $r->guessing ?? 0.0),
                'correct' => (int) $r->correct,
                'seconds' => integrity_analyzer::seconds($r),
                'wordcount' => (int) ($r->wordcount ?? 0),
                'strand' => (string) ($r->strand ?? $r->itemstrand),
            ];
        }
        $effortscoring = !isset($this->mhcat->effortscoring) || (int) $this->mhcat->effortscoring;
        $score = self::final_score($plain, $effortscoring, $this->estimator());
        $calibrated = 1;
        foreach ($responses as $i => $r) {
            $rapid = $score['rapid'][$i];
            $scored = $score['scored'][$i];
            if ((int) $r->rapid !== $rapid || (int) $r->scored !== $scored) {
                $this->db->update_record('mhcat_responses', (object) ['id' => $r->id, 'rapid' => $rapid, 'scored' => $scored]);
            }
            $r->rapid = $rapid;
            $r->scored = $scored;
            $plain[$i]->scored = $scored;
            if ($scored && !preg_match('/_calibrated$/', (string) ($r->calibstatus ?? ''))) {
                $calibrated = 0;
            }
        }

        $attempt->currenttheta = $score['theta'];
        $attempt->currentse = $score['se'];
        $mapper = new cefr_mapper($this->mhcat);
        $placement = $mapper->get_placement((float) $score['theta'], (float) $score['se']);
        $attempt->cefrlevel = $placement['cefr'];
        $attempt->gselevel = $placement['gse'];
        $attempt->status = 'completed';
        $attempt->calibrated = $calibrated;

        $analysis = (new integrity_analyzer($this->mhcat, $attempt, $responses))->analyze();
        $attempt->effortlevel = $analysis->effortlevel;
        $attempt->effortflags = $analysis->effortflags;
        $attempt->rapidcount = (int) $analysis->rapidcount;
        $attempt->confidence = (int) $analysis->confidence;
        $attempt->integrityflags = json_encode($analysis->flags);

        $this->db->update_record('mhcat_attempts', $attempt);
        $this->store_strands($attempt, $plain, (float) $score['theta'], $placement);

        mhcat_update_grades($this->mhcat, (int) $attempt->userid);
        $this->fire_completed($attempt);

        return array_merge($placement, [
            'status'      => 'completed',
            'items'       => (int) $attempt->itemsadministered,
            'correct'     => (int) $attempt->itemscorrect,
            'stop_reason' => $reason,
        ]);
    }

    /**
     * Write the per-strand rows.
     *
     * @param \stdClass $attempt
     * @param array $plain responses with strand, a, b, c, correct, scored
     * @param float $theta
     * @param array|null $placement
     */
    protected function store_strands(\stdClass $attempt, array $plain, float $theta, ?array $placement = null): void {
        $order = array_keys(item_bank::quotas_or_empty($attempt->quotas ?? ''));
        $min = (float) $this->mhcat->mintheta;
        $max = (float) $this->mhcat->maxtheta;
        $rows = strand_profile::compute(
            $plain,
            $theta,
            $min,
            $max,
            $order,
            strand_profile::bound($theta, $min, $max, $placement)
        );
        $this->db->delete_records('mhcat_attempt_strands', ['attemptid' => $attempt->id]);
        $now = time();
        foreach ($rows as $row) {
            if ($row['strand'] === '') {
                continue;
            }
            $row['attemptid'] = $attempt->id;
            $row['timecreated'] = $now;
            $this->db->insert_record('mhcat_attempt_strands', (object) $row);
        }
    }

    /**
     * Fire attempt_completed.
     *
     * @param \stdClass $attempt
     */
    protected function fire_completed(\stdClass $attempt): void {
        if ($context = $this->context()) {
            $fresh = $this->db->get_record('mhcat_attempts', ['id' => $attempt->id]);
            event\attempt_completed::create_from_attempt($fresh ?: $attempt, $context)->trigger();
        }
    }

    /**
     * Close every timed attempt on the site more than TASK_GRACE seconds past
     * its deadline, through the same path as a live closing.
     *
     * @return int attempts closed
     */
    public static function close_expired_all(): int {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT a.id, a.catquizid
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.status = 'inprogress' AND cq.timelimit > 0
                AND a.timestarted > 0 AND a.timestarted + cq.timelimit + :grace < :now",
            ['grace' => self::TASK_GRACE, 'now' => time()]
        );
        $closed = 0;
        $engines = [];
        foreach ($rows as $row) {
            if (!isset($engines[$row->catquizid])) {
                $mhcat = $DB->get_record('mhcat', ['id' => $row->catquizid]);
                if (!$mhcat) {
                    continue;
                }
                $engines[$row->catquizid] = new self($mhcat);
            }
            $attempt = $DB->get_record('mhcat_attempts', ['id' => $row->id]);
            try {
                if ($attempt && $engines[$row->catquizid]->close_if_expired($attempt, self::TASK_GRACE)) {
                    $closed++;
                }
            } catch (\moodle_exception $e) {
                // A sitting busy under its lock is closed on the next run.
                continue;
            }
        }
        return $closed;
    }
}
