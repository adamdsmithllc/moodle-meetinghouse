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
use local_meetinghouse_hub\school_scope;

/**
 * Teacher absences, one absence: its type, dates and note, and who covers
 * each teaching day, with Extend and Cancel.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class absence_edit implements \renderable, \templatable {
    /** @var \stdClass the leave row */
    private \stdClass $leave;

    /** @var school_scope */
    private school_scope $scope;

    /**
     * Constructor.
     *
     * @param \stdClass $leave an approved leave row
     * @param school_scope $scope
     */
    public function __construct(\stdClass $leave, school_scope $scope) {
        $this->leave = $leave;
        $this->scope = $scope;
    }

    /**
     * Data for the absence_edit template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        global $DB;

        $leave = $this->leave;
        $uid = (int) $leave->userid;
        $id = (int) $leave->id;
        $pageurl = new \moodle_url('/local/meetinghouse_hub/absences.php');
        $coverers = absence::staff($this->scope, true);
        // The absent teacher is never offered as their own cover.
        unset($coverers[$uid]);
        $names = [];
        $nameof = function (int $userid) use ($DB, &$names): string {
            if (!isset($names[$userid])) {
                $u = $DB->get_record('user', ['id' => $userid], 'id, ' . implode(', ', \core_user\fields::get_name_fields()));
                $names[$userid] = $u ? fullname($u) : get_string('wb_unknownuser', 'local_meetinghouse_hub', $userid);
            }
            return $names[$userid];
        };

        $days = absence::teaching_days($uid, (int) $leave->startdate, (int) $leave->enddate, $this->scope);
        $covers = absence::covers($uid, (int) $leave->startdate, (int) $leave->enddate);
        $dayrows = [];
        foreach ($days as $day => $td) {
            $cur = $covers[$day] ?? null;
            $curid = $cur ? (int) $cur->coveredby : 0;
            $options = [['value' => 0, 'label' => get_string('abs_nocover', 'local_meetinghouse_hub'), 'selected' => !$cur]];
            if ($cur && !isset($coverers[$curid])) {
                $options[] = ['value' => $curid, 'selected' => true,
                    'label' => get_string('abs_notactiveopt', 'local_meetinghouse_hub', $nameof($curid))];
            }
            foreach ($coverers as $t) {
                $options[] = ['value' => (int) $t->id, 'label' => fullname($t), 'selected' => (int) $t->id === $curid];
            }
            $classes = [];
            foreach ($td->classes as $cl) {
                $classes[] = ['label' => $cl->label, 'times' => implode(', ', $cl->times)];
            }
            $origin = '';
            if ($cur && (int) ($cur->leaveid ?? 0) !== $id) {
                $origin = get_string($cur->requestid ? 'abs_fromrequest' : 'abs_frommanual', 'local_meetinghouse_hub');
            }
            $warnings = [];
            if ($cur) {
                foreach (absence::cover_warnings($curid, $td, $this->scope) as $w) {
                    $warnings[] = ['text' => get_string('abs_warnline', 'local_meetinghouse_hub', (object) [
                        'name' => s($nameof($curid)), 'warning' => $w,
                    ])];
                }
            }
            $dayrows[] = [
                'day' => $day,
                'label' => \local_meetinghouse_core\schedule_day::format($day, get_string('strftimedaydate', 'langconfig')),
                'was' => $curid,
                'classes' => $classes,
                'options' => $options,
                'origin' => $origin,
                'warnings' => $warnings,
                // The day's cover opens every class the teacher has that day, so a
                // viewer who sees only part of them leaves it to a site administrator.
                'elsewhere' => $td->elsewhere,
                'covername' => $cur ? $nameof($curid) : get_string('abs_nocover', 'local_meetinghouse_hub'),
            ];
        }
        $setall = [];
        foreach ($coverers as $t) {
            $setall[] = ['value' => (int) $t->id, 'label' => fullname($t)];
        }
        $types = [];
        foreach (absence::TYPES as $t) {
            $types[] = ['value' => $t, 'label' => absence::type_label($t), 'selected' => $t === $leave->leavetype];
        }

        return [
            'actionurl' => $pageurl->out(false),
            'listurl' => $pageurl->out(false),
            'sesskey' => sesskey(),
            'id' => $id,
            'name' => $nameof($uid),
            'types' => $types,
            'start' => absence::ymd((int) $leave->startdate),
            'end' => absence::ymd((int) $leave->enddate),
            'extendmin' => absence::ymd(\local_meetinghouse_core\schedule_day::midnight((int) $leave->enddate + DAYSECS + 3600)),
            'note' => (string) $leave->reason,
            'type' => (string) $leave->leavetype,
            'days' => $dayrows,
            'hasdays' => !empty($dayrows),
            'setall' => $setall,
            'cancelconfirm' => s(get_string('abs_cancelconfirm', 'local_meetinghouse_hub')),
        ];
    }
}
