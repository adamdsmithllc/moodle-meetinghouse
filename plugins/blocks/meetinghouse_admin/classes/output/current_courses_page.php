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

namespace block_meetinghouse_admin\output;

use block_meetinghouse_admin\local\current_courses;
use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\promotion_engine;
use stdClass;

/**
 * The Current courses page: the filters, the classes and the open class.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class current_courses_page implements \renderable, \templatable {
    /** @var bool[] Rights at the system context that decide which links and panels show. */
    private array $can;

    /** @var stdClass[] The classes in view before filtering, keyed by group id. */
    private array $classes;

    /**
     * Constructor.
     *
     * @param current_courses $courses
     * @param \moodle_url $url This page with its filters
     * @param int[] $filters cohort, course, teacher and ended
     * @param int $groupid The open class, 0 for none
     * @param string $panel The open class's panel
     */
    public function __construct(
        /** @var current_courses */
        private current_courses $courses,
        /** @var \moodle_url This page with its filters. */
        private \moodle_url $url,
        /** @var int[] */
        private array $filters,
        /** @var int The open class. */
        private int $groupid,
        /** @var string The open class's panel. */
        private string $panel
    ) {
        $context = \context_system::instance();
        $this->can = [
            'move' => current_courses::can_move(),
            'classes' => has_capability(current_courses::CAP_CLASSES, $context),
            'dismiss' => has_capability(current_courses::CAP_DISMISS, $context),
            'grades' => has_all_capabilities(
                ['local/meetinghouse_transcript:enterexamgrades', 'local/meetinghouse_transcript:viewall'],
                $context
            ),
        ];
        $this->classes = $courses->classes((bool) $filters['ended']);
    }

    /**
     * Data for the current_courses template.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $shown = array_filter($this->classes, fn($class) => $this->passes($class));
        $students = [];
        foreach ($shown as $class) {
            $students += $class->students;
        }
        return [
            'actionurl' => (new \moodle_url($this->url))->out_omit_querystring(),
            'ended' => (bool) $this->filters['ended'],
            'filters' => $this->filter_menus(),
            'hasclasses' => (bool) $shown,
            'classes' => array_values(array_map(fn($class) => $this->export_class($class), $shown)),
            'classcount' => count($shown),
            'coursecount' => count(array_unique(array_map(fn($class) => $class->courseid, $shown))),
            'studentcount' => count($students),
        ];
    }

    /**
     * Whether a class passes the filters.
     *
     * @param stdClass $class
     * @return bool
     */
    private function passes(stdClass $class): bool {
        return (!$this->filters['cohort'] || $class->cohortid === $this->filters['cohort'])
            && (!$this->filters['course'] || $class->courseid === $this->filters['course'])
            && (!$this->filters['teacher'] || isset($class->teachers[$this->filters['teacher']]));
    }

    /**
     * The three drop-downs, holding only what the classes in view use.
     *
     * @return array[]
     */
    private function filter_menus(): array {
        $options = ['cohort' => [], 'course' => [], 'teacher' => []];
        foreach ($this->classes as $class) {
            if ($class->cohortid) {
                $options['cohort'][$class->cohortid] = $class->cohortname;
            }
            $options['course'][$class->courseid] = $class->coursename;
            $options['teacher'] += array_map('s', $class->teachers);
        }
        $menus = [];
        foreach ($options as $name => $values) {
            \core_collator::asort($values, \core_collator::SORT_NATURAL);
            $menus[] = [
                'name' => $name,
                'label' => get_string('cc_' . $name, 'block_meetinghouse_admin'),
                'options' => $this->options(
                    [0 => get_string('cc_all_' . $name, 'block_meetinghouse_admin')] + $values,
                    $this->filters[$name]
                ),
            ];
        }
        return $menus;
    }

    /**
     * Options of a drop-down.
     *
     * @param string[] $values value => label, already formatted
     * @param int $selected
     * @return array[]
     */
    private function options(array $values, int $selected = 0): array {
        $out = [];
        foreach ($values as $value => $label) {
            $out[] = ['value' => $value, 'label' => $label, 'selected' => (int) $value === $selected];
        }
        return $out;
    }

    /**
     * One row, and its panel when it is the open class.
     *
     * @param stdClass $class
     * @return array
     */
    private function export_class(stdClass $class): array {
        $open = $class->groupid === $this->groupid;
        $dates = schedule_day::format($class->startdate, get_string('strftimedate', 'langconfig'));
        $dates = $class->enddate
            ? $dates . ' - ' . schedule_day::format($class->enddate, get_string('strftimedate', 'langconfig'))
            : get_string('cc_dates_from', 'block_meetinghouse_admin', $dates);
        return [
            'cohort' => $class->cohortname,
            'programs' => implode(', ', $class->programs),
            'course' => $class->coursename,
            'coursefullname' => $class->coursefullname,
            'courseurl' => (new \moodle_url('/course/view.php', ['id' => $class->courseid]))->out(false),
            'group' => $class->name,
            'groupid' => $class->groupid,
            'where' => implode(', ', array_merge($class->shifts, $class->rooms)),
            'dates' => $dates,
            'ismock' => $class->ismock,
            'isended' => !$class->active,
            'overdue' => $class->overdue,
            'teachers' => implode(', ', $class->teachers),
            'students' => count($class->students),
            'url' => $this->panel_url($class, 'students'),
            'links' => $this->class_links($class),
            'open' => $open ? $this->export_panel($class) : false,
        ];
    }

    /**
     * This page with a class open on one of its panels.
     *
     * @param stdClass $class
     * @param string $panel
     * @return string
     */
    private function panel_url(stdClass $class, string $panel): string {
        $url = new \moodle_url($this->url, ['group' => $class->groupid, 'panel' => $panel]);
        $url->set_anchor('mh-cc-' . $class->groupid);
        return $url->out(false);
    }

    /**
     * The pages that already do the rest for a class, opened on that class.
     *
     * @param stdClass $class
     * @return array[]
     */
    private function class_links(stdClass $class): array {
        $context = \context_course::instance($class->courseid);
        $links = [];
        $add = function (string $string, string $path, array $params) use (&$links) {
            $links[] = [
                'label' => get_string($string, 'block_meetinghouse_admin'),
                'url' => (new \moodle_url($path, $params))->out(false),
            ];
        };
        if ($class->registercmid && has_capability('mod/mhattendance:view', \context_module::instance($class->registercmid))) {
            $add('cc_link_attendance', '/mod/mhattendance/view.php', [
                'id' => $class->registercmid, 'groupid' => $class->registergroupid]);
        }
        if ($this->can['grades']) {
            foreach ($class->schemeids as $schemeid) {
                $add('cc_link_examgrades', '/local/meetinghouse_transcript/enter_grades.php', ['schemeid' => $schemeid]);
            }
        }
        if (has_all_capabilities(['gradereport/grader:view', 'moodle/grade:viewall'], $context)) {
            $add('cc_link_gradebook', '/grade/report/grader/index.php', ['id' => $class->courseid, 'group' => $class->groupid]);
        }
        $classid = reset($class->classids);
        if ($this->can['classes']) {
            $add('cc_link_classlist', '/local/meetinghouse_hub/class_list.php', ['classid' => $classid, 'version' => 'class']);
            $add('cc_link_editclass', '/local/meetinghouse_hub/classes.php', ['edit' => $classid]);
        }
        return $links;
    }

    /**
     * The panel of the open class.
     *
     * @param stdClass $class
     * @return array
     */
    private function export_panel(stdClass $class): array {
        $panels = [
            'students' => true,
            'email' => $this->can['move'],
            'message' => current_courses::can_message($class->courseid),
            'move' => $this->can['move'],
            'promote' => $this->can['move'],
        ];
        $current = !empty($panels[$this->panel]) ? $this->panel : 'students';
        $tabs = [];
        foreach (array_keys(array_filter($panels)) as $name) {
            $tabs[] = [
                'label' => get_string('cc_panel_' . $name, 'block_meetinghouse_admin'),
                'url' => $this->panel_url($class, $name),
                'active' => $name === $current,
            ];
        }
        $students = [];
        foreach ($class->students as $student) {
            $students[] = [
                'id' => $student->id,
                'name' => $student->fullname,
                'idnumber' => $student->idnumber,
                'email' => $this->can['move'] ? $student->email : '',
                'profileurl' => (new \moodle_url('/user/view.php', [
                    'id' => $student->id, 'course' => $class->courseid]))->out(false),
                'dismissurl' => $this->can['dismiss'] && $class->cohortid
                    ? (new \moodle_url('/local/meetinghouse_transcript/dismissals.php', ['cohortid' => $class->cohortid,
                        'q' => $student->firstname . ' ' . $student->lastname]))->out(false)
                    : '',
            ];
        }
        $data = [
            'tabs' => $tabs,
            'students' => $students,
            'hasstudents' => (bool) $students,
            'studentcount' => count($students),
            'canemail' => $this->can['move'],
            'candismiss' => $this->can['dismiss'] && $class->cohortid,
            'posturl' => $this->url->out(false),
            'sesskey' => sesskey(),
            'state' => current_courses::state($class),
            'is' . $current => true,
        ];
        return $data + match ($current) {
            'email' => $this->export_email($class),
            'message' => ['token' => random_string(20)],
            'move' => $this->export_move($class),
            'promote' => $this->export_promote($class),
            default => [],
        };
    }

    /**
     * The address list.
     *
     * @param stdClass $class
     * @return array
     */
    private function export_email(stdClass $class): array {
        $emails = array_filter(array_map(fn($student) => $student->email, $class->students));
        return [
            'emails' => implode(', ', $emails),
            'mailto' => 'mailto:?bcc=' . rawurlencode(implode(',', $emails)),
        ];
    }

    /**
     * The form that moves students to another group of the same course.
     *
     * @param stdClass $class
     * @return array
     */
    private function export_move(stdClass $class): array {
        $groups = $this->courses->destination_groups([$class->courseid]);
        unset($groups[$class->groupid]);
        return [
            'togroups' => $this->options(array_map(fn($group) => format_string($group->name), $groups)),
            'hastogroups' => (bool) $groups,
            'confirm' => $this->confirm('cc_move_confirm', $class),
        ];
    }

    /**
     * The form that promotes students into another course.
     *
     * @param stdClass $class
     * @return array
     */
    private function export_promote(stdClass $class): array {
        $courses = $this->courses->destination_courses($class->courseid);
        $bycourse = [];
        foreach ($this->courses->destination_groups(array_keys($courses)) as $group) {
            $bycourse[$group->courseid][] = [
                'id' => (int) $group->id,
                'name' => format_string($group->name, true, ['escape' => false]),
                'count' => (int) $group->membercount,
            ];
        }
        return [
            'destcourses' => $this->options($courses, -1),
            'groupsjson' => json_encode((object) $bycourse),
            'hasformerrole' => promotion_engine::get_completed_roleid() > 0,
            'moreurl' => (new \moodle_url('/local/meetinghouse_transcript/groups.php', [
                'tab' => 'promote', 'sourcecourse' => $class->courseid, 'sourcegroup' => $class->groupid]))->out(false),
            'confirm' => $this->confirm('cc_promote_confirm', $class),
        ];
    }

    /**
     * Attributes that make a submit button ask first.
     *
     * @param string $string
     * @param stdClass $class
     * @return string
     */
    private function confirm(string $string, stdClass $class): string {
        return \local_meetinghouse_core\confirm_modal::html(
            get_string($string, 'block_meetinghouse_admin', $class->plainname)
        );
    }
}
