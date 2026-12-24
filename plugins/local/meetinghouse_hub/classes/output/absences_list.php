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
 * Teacher absences, the list: the new absence form and the absences recorded.
 *
 * The new absence form comes in two steps, the teacher first, so the cover
 * list never offers the absent teacher as their own cover.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class absences_list implements \renderable, \templatable {
    /** @var school_scope */
    private school_scope $scope;

    /** @var string current or all */
    private string $view;

    /** @var int the teacher chosen in the new absence form's first step, or 0 */
    private int $newuserid;

    /** @var int midnight of today */
    private int $today;

    /**
     * Constructor.
     *
     * @param school_scope $scope
     * @param string $view current or all
     * @param int $newuserid
     * @param int $today
     */
    public function __construct(school_scope $scope, string $view, int $newuserid, int $today) {
        $this->scope = $scope;
        $this->view = $view;
        $this->newuserid = $newuserid;
        $this->today = $today;
    }

    /**
     * Data for the absences_list template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        global $DB;

        $pageurl = new \moodle_url('/local/meetinghouse_hub/absences.php');
        $faculty = absence::staff($this->scope, false);
        $coverers = absence::staff($this->scope, true);
        $names = [];
        $nameof = function (int $uid) use ($DB, $faculty, &$names): string {
            if (isset($faculty[$uid])) {
                return fullname($faculty[$uid]);
            }
            if (!isset($names[$uid])) {
                $u = $DB->get_record('user', ['id' => $uid], 'id, ' . implode(', ', \core_user\fields::get_name_fields()));
                $names[$uid] = $u ? fullname($u) : get_string('wb_unknownuser', 'local_meetinghouse_hub', $uid);
            }
            return $names[$uid];
        };

        $types = array_map(
            fn($t) => ['value' => $t, 'label' => absence::type_label($t), 'selected' => $t === 'sick'],
            absence::TYPES
        );

        $teacheroptions = [];
        foreach ($faculty as $t) {
            $teacheroptions[] = [
                'value' => (int) $t->id,
                'label' => $t->rosterstatus === 'onleave'
                    ? get_string('abs_onleaveopt', 'local_meetinghouse_hub', fullname($t)) : fullname($t),
                'selected' => (int) $t->id === $this->newuserid,
            ];
        }
        $step2 = $this->newuserid && isset($faculty[$this->newuserid]);
        $coveroptions = [];
        if ($step2) {
            foreach ($coverers as $t) {
                if ((int) $t->id !== $this->newuserid) {
                    $coveroptions[] = ['value' => (int) $t->id, 'label' => fullname($t)];
                }
            }
        }

        // Leave rows of the viewer's schools only.
        [$staffsql, $params] = $this->scope->staff_sql('l.userid', 'absl');
        if ($this->view === 'all') {
            $where = "l.status IN ('approved', 'cancelled')";
            $order = 'l.startdate DESC, l.id DESC';
        } else {
            $where = "l.status = 'approved' AND l.enddate >= :since";
            $params['since'] = $this->today - \local_meetinghouse_hub\coverage::BACKDATE_DAYS * DAYSECS;
            $order = 'l.startdate ASC, l.id ASC';
        }
        $leaves = $DB->get_records_sql(
            "SELECT l.* FROM {local_meetinghouse_hub_leave} l WHERE $where AND $staffsql ORDER BY $order",
            $params
        );
        $rows = [];
        foreach ($leaves as $l) {
            $uid = (int) $l->userid;
            $approved = $l->status === 'approved';
            $days = absence::teaching_days($uid, (int) $l->startdate, (int) $l->enddate, $this->scope);
            $cov = $approved ? array_intersect_key(absence::covers($uid, (int) $l->startdate, (int) $l->enddate), $days) : [];
            $bywho = [];
            foreach ($cov as $c) {
                $bywho[(int) $c->coveredby] = ($bywho[(int) $c->coveredby] ?? 0) + 1;
            }
            $who = [];
            foreach ($bywho as $cid => $n) {
                $who[] = count($bywho) > 1
                    ? get_string('abs_whocount', 'local_meetinghouse_hub', (object) ['name' => $nameof($cid), 'count' => $n])
                    : $nameof($cid);
            }
            $rows[] = [
                'id' => (int) $l->id,
                'name' => $nameof($uid),
                'type' => absence::type_label((string) $l->leavetype),
                'cancelled' => $l->status === 'cancelled',
                'approved' => $approved,
                'from' => absence::ymd((int) $l->startdate),
                'to' => absence::ymd((int) $l->enddate),
                'extendmin' => absence::ymd(\local_meetinghouse_core\schedule_day::midnight((int) $l->enddate + DAYSECS + 3600)),
                'days' => count($days),
                'hasdays' => !empty($days),
                'cover' => $who ? get_string('abs_coversummary', 'local_meetinghouse_hub', (object) [
                    'who' => implode(', ', $who), 'covered' => count($cov), 'days' => count($days),
                ]) : '',
                'without' => $approved ? count($days) - count($cov) : 0,
                'editurl' => (new \moodle_url($pageurl, ['id' => $l->id]))->out(false),
            ];
        }

        [$pendsql, $pendparams] = $this->scope->staff_sql('l.userid', 'absp');
        $pending = $DB->count_records_sql(
            "SELECT COUNT(1) FROM {local_meetinghouse_hub_leave} l WHERE l.status = 'pending' AND $pendsql",
            $pendparams
        );

        return [
            'actionurl' => $pageurl->out(false),
            'sesskey' => sesskey(),
            'cancelconfirm' => s(get_string('abs_cancelconfirm', 'local_meetinghouse_hub')),
            'pending' => $pending,
            'leavereviewurl' => (new \moodle_url('/local/meetinghouse_hub/leave_review.php'))->out(false),
            'assigncoverageurl' => (new \moodle_url('/local/meetinghouse_hub/assign_coverage.php'))->out(false),
            'weekboardurl' => (new \moodle_url('/local/meetinghouse_hub/weekboard.php'))->out(false),
            'canweekboard' => has_capability('local/meetinghouse_hub:manageschedule', \context_system::instance()),
            'teacheroptions' => $teacheroptions,
            'step2' => $step2,
            'newuserid' => $this->newuserid,
            'newname' => $step2 ? fullname($faculty[$this->newuserid]) : '',
            'restarturl' => $pageurl->out(false),
            'types' => array_values($types),
            'today' => absence::ymd($this->today),
            'coveroptions' => $coveroptions,
            'tabs' => [
                ['label' => get_string('abs_tab_current', 'local_meetinghouse_hub'), 'active' => $this->view !== 'all',
                    'url' => (new \moodle_url($pageurl, ['view' => 'current']))->out(false)],
                ['label' => get_string('abs_tab_all', 'local_meetinghouse_hub'), 'active' => $this->view === 'all',
                    'url' => (new \moodle_url($pageurl, ['view' => 'all']))->out(false)],
            ],
            'rows' => $rows,
            'hasrows' => !empty($rows),
            'emptymessage' => $this->view === 'all' ? get_string('abs_none_all', 'local_meetinghouse_hub')
                : get_string('abs_none_current', 'local_meetinghouse_hub', \local_meetinghouse_hub\coverage::BACKDATE_DAYS),
        ];
    }
}
