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

namespace local_meetinghouse_hub;

use local_meetinghouse_core\schedule_day;

/**
 * The Week Board: which teacher has each active class on each teaching day,
 * changed from one screen and saved at once.
 *
 * A viewer sees the classes and the staff of their own schools (school_scope).
 * The board writes a whole shift a day, so it changes only cells where one
 * teacher holds the class's whole shift that day, or nobody does; any other
 * cell is read only and is changed on Manage schedule.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class week_board {
    /** @var school_scope */
    private school_scope $scope;

    /** @var \stdClass[]|null active classes in scope, keyed by id */
    private ?array $classes = null;

    /** @var \stdClass[]|null teachers who can be chosen, keyed by id */
    private ?array $teachers = null;

    /**
     * Constructor.
     *
     * @param school_scope $scope the viewer's school partition
     */
    public function __construct(school_scope $scope) {
        $this->scope = $scope;
    }

    /**
     * The teaching days the board shows, in week order.
     *
     * @return string[] day number => name
     */
    public function days(): array {
        return work_week::days();
    }

    /**
     * Active classes the viewer may see, by cohort, course and group, with
     * the class record's own fields and the labels the board prints.
     *
     * @return \stdClass[] keyed by id
     */
    public function classes(): array {
        global $DB;

        if ($this->classes !== null) {
            return $this->classes;
        }
        [$scopesql, $scopeparams] = $this->scope->class_sql('cl.groupid', 'wbs');
        $rows = $DB->get_records_sql(
            "SELECT cl.*, co.shortname AS courseshortname, g.name AS groupname, sh.name AS shiftname
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {course} co ON co.id = cl.courseid
               JOIN {groups} g ON g.id = cl.groupid
               JOIN {local_meetinghouse_hub_shifts} sh ON sh.id = cl.shiftid
              WHERE cl.status = 'active' AND $scopesql",
            $scopeparams
        );
        // A class is listed under the first cohort its group's members belong
        // to, the staff cohort aside, as Manage schedule lists it. Read in its
        // own query: joined to the one above as a derived table, the bench's
        // MariaDB returned no cohort at all.
        $cohorts = [];
        if ($rows) {
            [$insql, $inparams] = $DB->get_in_or_equal(array_map(fn($r) => (int) $r->groupid, $rows), SQL_PARAMS_NAMED, 'wbg');
            $cohorts = $DB->get_records_sql_menu(
                "SELECT gm.groupid, MIN(c.id) AS cohortid
                   FROM {groups_members} gm
                   JOIN {cohort_members} cm ON cm.userid = gm.userid
                   JOIN {cohort} c ON c.id = cm.cohortid AND c.name <> :staffcohort
                  WHERE gm.groupid $insql
               GROUP BY gm.groupid",
                ['staffcohort' => \local_meetinghouse_core\staff_cohort::name()] + $inparams
            );
        }
        $names = $cohorts ? $DB->get_records_list('cohort', 'id', array_unique($cohorts), '', 'id, name') : [];
        $unassigned = get_string('sched_unassigned', 'local_meetinghouse_hub');
        foreach ($rows as $row) {
            $cid = $cohorts[$row->groupid] ?? 0;
            $row->cohortname = isset($names[$cid]) ? format_string($names[$cid]->name) : $unassigned;
        }
        uasort($rows, fn($a, $b) => strnatcasecmp($a->cohortname, $b->cohortname)
            ?: strnatcasecmp($a->courseshortname, $b->courseshortname)
            ?: strnatcasecmp($a->groupname, $b->groupname));
        $this->classes = $rows;
        return $rows;
    }

    /**
     * Teachers who can be chosen: the staff cohort's members in the viewer's
     * schools, active on the roster or not on it, as Manage schedule offers them.
     *
     * @return \stdClass[] keyed by id, in name order
     */
    public function teachers(): array {
        global $DB;

        if ($this->teachers !== null) {
            return $this->teachers;
        }
        $this->teachers = [];
        $cohort = $DB->get_record('cohort', ['name' => \local_meetinghouse_core\staff_cohort::name()], 'id', IGNORE_MULTIPLE);
        if ($cohort) {
            $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
            [$staffsql, $staffparams] = $this->scope->staff_sql('u.id', 'wbt');
            $this->teachers = $DB->get_records_sql(
                "SELECT DISTINCT u.id, $namefields
                   FROM {user} u
                   JOIN {cohort_members} cm ON cm.userid = u.id AND cm.cohortid = :cohortid
              LEFT JOIN {local_meetinghouse_hub_roster} r ON r.userid = u.id
                  WHERE u.deleted = 0 AND u.suspended = 0
                    AND (r.status IS NULL OR r.status = 'active')
                    AND $staffsql",
                ['cohortid' => $cohort->id] + $staffparams
            );
            uasort($this->teachers, fn($a, $b) => strnatcasecmp(fullname($a), fullname($b)));
        }
        return $this->teachers;
    }

    /**
     * Whether a teacher holding a cell belongs to the viewer's schools. A cell
     * held by anyone else is read only: replacing them would end another
     * school's teacher.
     *
     * @param int $userid
     * @return bool
     */
    public function holder_in_scope(int $userid): bool {
        return $this->scope->can_see_staff($userid);
    }

    /**
     * What each cell shows from a date.
     *
     * @param int $from midnight
     * @param int[]|null $classids limit to these classes
     * @return array [classid][dow] => cell (schedule_writer::cells())
     */
    public function cells(int $from, ?array $classids = null): array {
        $classes = $this->classes();
        if ($classids !== null) {
            $classes = array_intersect_key($classes, array_flip($classids));
        }
        return schedule_writer::cells($classes, $from, array_keys($this->days()));
    }

    /**
     * A class and day as a notice names them.
     *
     * @param \stdClass $class
     * @param int $dow
     * @return string
     */
    public function where(\stdClass $class, int $dow): string {
        return get_string('wb_where', 'local_meetinghouse_hub', (object) [
            'class' => format_string($class->courseshortname) . ' - ' . format_string($class->groupname),
            'day' => $this->days()[$dow] ?? '',
        ]);
    }

    /**
     * Check the ids of every cell a save changes against the viewer's schools.
     * A cell posted as it was shown is not a change and is not tested, so one
     * held by a teacher who has since left the school does not block the rest.
     *
     * @param array $choices posted cell key => teacher id
     * @param array $was posted cell key => the teacher the page showed
     * @return bool false when a changed cell names a class or teacher outside the viewer's schools
     */
    public function ids_in_scope(array $choices, array $was = []): bool {
        foreach ($choices as $key => $uid) {
            if (!preg_match('/^(\d+)_(\d)$/', (string) $key, $m)) {
                continue;
            }
            if (array_key_exists($key, $was) && (int) $was[$key] === (int) $uid) {
                continue;
            }
            if (!$this->scope->can_see_class((int) $m[1])) {
                return false;
            }
            if ((int) $uid && !$this->scope->can_see_staff((int) $uid)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Save the board: the cells whose choice differs from what the page showed.
     *
     * Every incoming teacher is tested for a clash before anything is
     * removed, against the rows the save is not ending, and the test runs
     * again until no further cell drops, since a cell left as it was keeps
     * rows that can block another. One teacher chosen for two classes at the
     * same time on one day is refused in both. Then, in one transaction, the
     * outgoing rows end (the day before the start date) and the incoming
     * teachers are added, so two teachers can swap; a clash that still
     * appears inside the write throws and rolls the whole save back. Access
     * the outgoing rows held is withdrawn only after the incoming rows exist,
     * so a teacher moved within a course keeps it.
     *
     * @param array $choices cell key (classid_dow) => teacher id (0 = no teacher)
     * @param array $was cell key => the teacher the page showed
     * @param int $from midnight of the first day the change applies, today or later
     * @return array cells, added, ended, deleted, past (counts); withdrawn (lines);
     *     warnings (strings); assigned (userid => classid => true, for notices)
     */
    public function save(array $choices, array $was, int $from): array {
        global $DB;

        $out = ['cells' => 0, 'added' => 0, 'ended' => 0, 'deleted' => 0, 'past' => 0,
            'withdrawn' => [], 'warnings' => [], 'assigned' => []];
        $classes = $this->classes();
        $teachers = $this->teachers();
        $days = $this->days();
        $changes = [];
        foreach ($choices as $key => $newuid) {
            if (!preg_match('/^(\d+)_(\d)$/', (string) $key, $m) || !array_key_exists($key, $was)) {
                continue;
            }
            $cid = (int) $m[1];
            $dow = (int) $m[2];
            $newuid = (int) $newuid;
            $wasuid = (int) $was[$key];
            if ($newuid === $wasuid) {
                continue;
            }
            if (!isset($classes[$cid]) || !isset($days[$dow])) {
                $out['warnings'][] = get_string('wb_warn_notonboard', 'local_meetinghouse_hub', $cid);
                continue;
            }
            $where = $this->where($classes[$cid], $dow);
            if ($newuid && !isset($teachers[$newuid])) {
                $out['warnings'][] = get_string('wb_warn_notchoosable', 'local_meetinghouse_hub', $where);
                continue;
            }
            $changes[] = (object) ['classid' => $cid, 'dow' => $dow, 'newuid' => $newuid, 'wasuid' => $wasuid,
                'where' => $where];
        }
        if (!$changes) {
            return $out;
        }

        $tx = $DB->start_delegated_transaction();
        try {
            $this->write($changes, $from, $out);
        } catch (\Throwable $e) {
            $tx->rollback($e);
        }
        $tx->allow_commit();
        return $out;
    }

    /**
     * The part of save() that runs inside its transaction.
     *
     * @param \stdClass[] $changes the cells to change
     * @param int $from midnight
     * @param array $out the result, filled in
     * @return void
     */
    private function write(array $changes, int $from, array &$out): void {
        $classes = $this->classes();
        $teachers = $this->teachers();
        $now = $this->cells($from, array_unique(array_map(fn($c) => $c->classid, $changes)));
        $go = [];
        foreach ($changes as $c) {
            $cell = $now[$c->classid][$c->dow];
            if ($cell->state === 'ended') {
                $out['warnings'][] = get_string('wb_warn_classended', 'local_meetinghouse_hub', $c->where);
                continue;
            }
            if (!in_array($cell->state, ['simple', 'empty'], true) || (int) $cell->userid !== $c->wasuid) {
                $out['warnings'][] = get_string('wb_warn_changed', 'local_meetinghouse_hub', $c->where);
                continue;
            }
            if ($cell->userid && !$this->scope->can_see_staff((int) $cell->userid)) {
                $out['warnings'][] = get_string('wb_warn_foreignholder', 'local_meetinghouse_hub', $c->where);
                continue;
            }
            $class = $classes[$c->classid];
            $c->iscore = $cell->iscore;
            $c->first = $cell->first;
            // The teacher who takes over a cell takes its end date with it, and
            // never runs past the class's last day.
            $ends = array_filter([$cell->state === 'simple' ? $cell->until : null, $cell->classend], fn($e) => $e !== null);
            $c->to = $ends ? min($ends) : null;
            if ($c->newuid && $c->to !== null && $c->to < $c->first) {
                $out['warnings'][] = get_string('wb_warn_classended', 'local_meetinghouse_hub', $c->where);
                continue;
            }
            if ($c->newuid && !schedule_writer::can_enrol($class, $c->newuid)) {
                $out['warnings'][] = get_string('wb_warn_noenrol', 'local_meetinghouse_hub', $c->where);
                continue;
            }
            $c->outgoing = array_map(fn($r) => (int) $r->id, $cell->rows);
            $c->slots = schedule_writer::shift_slots((int) $class->shiftid);
            $go[] = $c;
        }

        do {
            $dropped = false;
            $ignore = array_merge([], ...array_map(fn($c) => $c->outgoing, $go));
            foreach ($go as $i => $c) {
                if (!$c->newuid) {
                    continue;
                }
                // Read as of the first day the cell applies: a row that ends before it is no clash.
                $clash = schedule_writer::conflicts($classes[$c->classid], $c->newuid, $c->dow, $c->first, $c->to, $ignore);
                if ($clash) {
                    $out['warnings'][] = get_string('wb_warn_clash', 'local_meetinghouse_hub', (object) [
                        'where' => $c->where, 'name' => s(fullname($teachers[$c->newuid])), 'clash' => implode('; ', $clash),
                    ]);
                    unset($go[$i]);
                    $dropped = true;
                }
            }
            // One teacher chosen for two classes that meet at the same time on
            // one day: neither is written, since the second would find the
            // first one's new rows in its way.
            $double = [];
            foreach ($go as $i => $c) {
                foreach ($go as $j => $d) {
                    if ($j <= $i || !$c->newuid || $c->newuid !== $d->newuid || $c->dow !== $d->dow) {
                        continue;
                    }
                    if ($c->classid !== $d->classid && $this->slots_meet($c->slots, $d->slots)) {
                        $double[$i] = true;
                        $double[$j] = true;
                    }
                }
            }
            foreach (array_keys($double) as $i) {
                $out['warnings'][] = get_string('wb_warn_double', 'local_meetinghouse_hub', (object) [
                    'where' => $go[$i]->where, 'name' => s(fullname($teachers[$go[$i]->newuid])),
                ]);
                unset($go[$i]);
                $dropped = true;
            }
        } while ($dropped);

        $outgoing = array_merge([], ...array_map(fn($c) => $c->outgoing, $go));
        $ended = schedule_writer::end_rows($outgoing, $from, false);
        foreach (['ended', 'deleted', 'past'] as $k) {
            $out[$k] = $ended[$k];
        }
        foreach ($go as $c) {
            $n = 0;
            if ($c->newuid) {
                $late = [];
                $n = schedule_writer::assign($classes[$c->classid], $c->newuid, $c->dow, $from, $c->to, $c->iscore, $late);
                if ($late) {
                    // The clash tests passed, so the schedule moved under this
                    // save. Thrown, this rolls the whole save back: half a board
                    // would leave a class without its teacher.
                    throw new \moodle_exception('wb_err_late', 'local_meetinghouse_hub');
                }
                if ($n > 0) {
                    $out['assigned'][$c->newuid][$c->classid] = true;
                }
                $out['added'] += $n;
            }
            if ($c->outgoing || $n > 0) {
                $out['cells']++;
            }
        }
        $out['withdrawn'] = schedule_writer::release_pairs($ended['pairs']);
    }

    /**
     * Whether any timeslot of one list meets one of the other.
     *
     * @param \stdClass[] $a
     * @param \stdClass[] $b
     * @return bool
     */
    private function slots_meet(array $a, array $b): bool {
        foreach ($a as $s) {
            foreach ($b as $t) {
                if (schedule_writer::times_meet($s->starttime, $s->endtime, $t->starttime, $t->endtime)) {
                    return true;
                }
            }
        }
        return false;
    }
}
