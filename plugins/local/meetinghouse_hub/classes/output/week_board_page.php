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

namespace local_meetinghouse_hub\output;

use local_meetinghouse_hub\absence;
use local_meetinghouse_hub\week_board;

/**
 * The Week Board page: the date form and the board itself.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class week_board_page implements \renderable, \templatable {
    /** @var week_board */
    private week_board $board;

    /** @var int midnight of the date the board shows */
    private int $from;

    /** @var int midnight of today */
    private int $today;

    /**
     * Constructor.
     *
     * @param week_board $board
     * @param int $from midnight of the date the board shows
     * @param int $today midnight of today
     */
    public function __construct(week_board $board, int $from, int $today) {
        $this->board = $board;
        $this->from = $from;
        $this->today = $today;
    }

    /**
     * A day as the board prints it, in the timezone the schedule's days are kept in.
     *
     * @param int $day
     * @return string
     */
    private function dayname(int $day): string {
        return \local_meetinghouse_core\schedule_day::format($day, get_string('strftimedaydate', 'langconfig'));
    }

    /**
     * Data for the week_board template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        global $DB;

        $days = $this->board->days();
        $classes = $this->board->classes();
        $teachers = $this->board->teachers();
        $cells = $this->board->cells($this->from);
        $pageurl = new \moodle_url('/local/meetinghouse_hub/weekboard.php');

        // Names of everyone the board prints, chooseable or not.
        $userids = array_keys($teachers);
        foreach ($cells as $bydow) {
            foreach ($bydow as $cell) {
                foreach ($cell->rows as $r) {
                    $userids[] = (int) $r->userid;
                }
            }
        }
        $people = [];
        if ($userids) {
            $people = $DB->get_records_list(
                'user',
                'id',
                array_unique($userids),
                '',
                'id, ' . implode(', ', \core_user\fields::get_name_fields())
            );
        }
        $name = fn(int $uid): string => isset($people[$uid]) ? fullname($people[$uid])
            : get_string('wb_unknownuser', 'local_meetinghouse_hub', $uid);
        $slotnames = $DB->get_records_menu('local_meetinghouse_hub_timeslots', null, '', 'id, name');

        $groups = [];
        $current = null;
        foreach ($classes as $cid => $cl) {
            if ($current === null || $current['cohortname'] !== $cl->cohortname) {
                if ($current !== null) {
                    $groups[] = $current;
                }
                $current = ['cohortname' => $cl->cohortname, 'colspan' => count($days) + 1, 'classes' => []];
            }
            $schedurl = (new \moodle_url('/local/meetinghouse_hub/schedule.php', ['classid' => $cid]))->out(false);
            $label = format_string($cl->courseshortname) . ' - ' . format_string($cl->groupname);
            // For an attribute the template escapes once, so the text goes in unescaped.
            $plain = format_string($cl->courseshortname, true, ['escape' => false]) . ' - '
                . format_string($cl->groupname, true, ['escape' => false]);
            $row = [
                'label' => $label,
                'shift' => format_string($cl->shiftname),
                'ismock' => !empty($cl->ismock),
                'schedurl' => $schedurl,
                'cells' => [],
            ];
            foreach ($days as $dow => $dayname) {
                $cell = $cells[$cid][$dow];
                $foreign = $cell->userid && !$this->board->holder_in_scope((int) $cell->userid);
                $reason = '';
                if ($cell->state === 'ended') {
                    $reason = get_string('wb_ro_ended', 'local_meetinghouse_hub', $this->dayname((int) $cell->classend));
                } else if ($foreign) {
                    $reason = get_string('wb_ro_foreign', 'local_meetinghouse_hub');
                }
                $data = [
                    'key' => $cid . '_' . $dow,
                    'editable' => in_array($cell->state, ['simple', 'empty'], true) && !$foreign,
                    'reason' => $reason,
                    'was' => (int) $cell->userid,
                    'aria' => get_string('wb_where', 'local_meetinghouse_hub', (object) ['class' => $plain, 'day' => $dayname]),
                    'until' => $cell->until !== null ? $this->dayname((int) $cell->until) : '',
                    'schedurl' => $schedurl,
                    'options' => [],
                    'held' => [],
                    'hasrows' => !empty($cell->rows),
                ];
                if ($data['editable']) {
                    $data['options'][] = ['value' => 0, 'label' => get_string('wb_noteacher', 'local_meetinghouse_hub'),
                        'selected' => !$cell->userid];
                    if ($cell->userid && !isset($teachers[$cell->userid])) {
                        $data['options'][] = ['value' => (int) $cell->userid, 'selected' => true,
                            'label' => get_string('wb_notchoosableopt', 'local_meetinghouse_hub', $name((int) $cell->userid))];
                    }
                    foreach ($teachers as $t) {
                        $data['options'][] = ['value' => (int) $t->id, 'label' => fullname($t),
                            'selected' => (int) $t->id === (int) $cell->userid];
                    }
                } else {
                    $held = [];
                    foreach ($cell->rows as $r) {
                        $hk = $r->userid . '|' . $r->effectivefrom . '|' . ($r->effectiveto ?? '');
                        $held[$hk]['uid'] = (int) $r->userid;
                        $held[$hk]['from'] = (int) $r->effectivefrom;
                        $held[$hk]['to'] = empty($r->effectiveto) ? null : (int) $r->effectiveto;
                        $held[$hk]['slots'][] = format_string($slotnames[$r->timeslotid] ?? '');
                    }
                    foreach ($held as $h) {
                        $data['held'][] = [
                            'name' => $name($h['uid']),
                            'slots' => implode(', ', $h['slots']),
                            'when' => $h['from'] > $this->from
                                ? get_string('wb_heldfrom', 'local_meetinghouse_hub', $this->dayname($h['from']))
                                : get_string('wb_heldstarted', 'local_meetinghouse_hub'),
                            'until' => $h['to'] !== null ? $this->dayname($h['to']) : '',
                        ];
                    }
                }
                $row['cells'][] = $data;
            }
            $current['classes'][] = $row;
        }
        if ($current !== null) {
            $groups[] = $current;
        }

        return [
            'actionurl' => $pageurl->out(false),
            'sesskey' => sesskey(),
            'fromvalue' => absence::ymd($this->from),
            'minvalue' => absence::ymd($this->today),
            'fromlabel' => $this->dayname($this->from),
            'days' => array_values(array_map(fn($n) => ['name' => $n], $days)),
            'groups' => $groups,
            'hasclasses' => !empty($groups),
            'scheduleurl' => (new \moodle_url('/local/meetinghouse_hub/schedule.php'))->out(false),
            'absencesurl' => (new \moodle_url('/local/meetinghouse_hub/absences.php'))->out(false),
            'canabsences' => has_capability('local/meetinghouse_hub:manage', \context_system::instance()),
        ];
    }
}
