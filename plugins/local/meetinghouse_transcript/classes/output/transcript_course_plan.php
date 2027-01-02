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
 * What a program's transcript course has and lacks, for the page.
 *
 * @package    local_meetinghouse_transcript
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_meetinghouse_transcript\output;

use local_meetinghouse_core\schedule_day;
use local_meetinghouse_transcript\transcript_course_people;
use stdClass;

/**
 * What a program's transcript course has and lacks, for the page.
 */
class transcript_course_plan implements \renderable, \templatable {
    /** @var stdClass from transcript_course_builder::plan() */
    private stdClass $plan;

    /**
     * Take a plan.
     *
     * @param stdClass $plan from transcript_course_builder::plan()
     */
    public function __construct(stdClass $plan) {
        $this->plan = $plan;
    }

    /**
     * The plan in words and names.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $plan = $this->plan;
        $state = !$plan->courseid ? 'new' : ($plan->bound ? 'own' : 'old');
        $items = [];
        foreach (['sync', 'register', 'survey'] as $part) {
            if ($plan->$part) {
                $items[] = ['text' => self::str('add_' . $part)];
            }
        }
        if ($plan->rights) {
            $items[] = ['text' => self::str('add_rights')];
        }
        $placed = [];
        foreach ($plan->slots as $slot) {
            $placed[$slot->groupid] = true;
        }
        $people = $plan->people;
        $elsewhere = array_diff_key($people->out, $placed) + array_diff_key($people->teachersout, $placed);
        $reasons = [];
        foreach ($plan->leftout as $one) {
            $reasons[$one->why][] = ['name' => format_string($one->name)];
        }
        return [
            'intro' => self::str('intro_' . $state, $plan->coursename),
            'courseurl' => $plan->courseid ? (new \moodle_url('/course/view.php', ['id' => $plan->courseid]))->out(false) : '',
            'changes' => $plan->changes,
            'items' => $items,
            'hasitems' => (bool) $items,
            'classes' => array_values(array_map([$this, 'class_row'], array_keys($plan->slots), $plan->slots)),
            'hasclasses' => (bool) $plan->slots,
            'people' => array_values(array_filter([
                self::names('elsewhere', array_replace([], ...array_values($elsewhere))),
                self::names('former', $people->former),
                self::names('notformer', $people->notformer),
                self::names('roleoff', $people->roleoff),
            ])),
            'leftout' => array_map(
                static fn($why, $names) => ['why' => $why, 'names' => $names],
                array_keys($reasons),
                $reasons
            ),
            'hasleftout' => (bool) $reasons,
        ];
    }

    /**
     * The classes a person may put on the program's register, each with the first day it can be.
     *
     * @return array[]
     */
    public function switches(): array {
        $register = '\\local_meetinghouse_hub\\class_register';
        $out = [];
        foreach ($this->plan->courseid ? $this->plan->slots : [] as $slot) {
            foreach ($slot->own as $classgroupid) {
                $class = $slot->classes[$classgroupid];
                if ($class->over) {
                    continue;
                }
                $today = schedule_day::today();
                $earliest = max($register::first_free_day($classgroupid), $class->start);
                $day = static fn(int $when): string => schedule_day::format($when, '%Y-%m-%d', false);
                $out[] = ['classgroupid' => $classgroupid, 'name' => $class->name, 'course' => $class->course,
                    'earliest' => $day($earliest), 'day' => $day(max($earliest, $today)),
                    'last' => $class->end ? $day($class->end) : ''];
            }
        }
        return $out;
    }

    /**
     * One class group.
     *
     * @param string $key of the slot
     * @param stdClass $slot
     * @return array
     */
    private function class_row(string $key, stdClass $slot): array {
        $add = [];
        if (!$slot->groupid) {
            $add[] = self::str('add_group');
        } else if ($slot->oldname !== '') {
            $add[] = self::str('add_name', format_string($slot->oldname));
        }
        if ($slot->links && $slot->groupid) {
            $add[] = self::str('add_link');
        }
        if ($slot->addsection) {
            $add[] = self::str('add_section');
        }
        if ($slot->addgradebook) {
            $add[] = self::str('add_gradebook');
        }
        if ($slot->join) {
            $add[] = self::str('add_days');
        }
        $people = $this->plan->people;
        return [
            'name' => format_string($slot->name),
            'courses' => implode(', ', array_unique(array_column($slot->classes, 'course'))),
            'add' => $add ? array_map(static fn($text) => ['text' => $text], $add) : false,
            'people' => array_values(array_filter([
                self::names('in', $people->in[$key] ?? []),
                self::names('out', $slot->groupid ? $people->out[$slot->groupid] ?? [] : []),
                self::names('teachersin', $people->teachersin[$key] ?? []),
                self::names('teachersout', $slot->groupid ? $people->teachersout[$slot->groupid] ?? [] : []),
            ])),
        ];
    }

    /**
     * People under one heading.
     *
     * @param string $what Last part of the heading's string
     * @param string[] $names
     * @return array|null null when there is nobody
     */
    private static function names(string $what, array $names): ?array {
        return $names ? ['heading' => self::str('people_' . $what, count($names)), 'names' => implode(', ', $names)] : null;
    }

    /**
     * A string of this page.
     *
     * @param string $key
     * @param mixed $a
     * @return string
     */
    private static function str(string $key, mixed $a = null): string {
        return get_string('tcourse_' . $key, 'local_meetinghouse_transcript', $a);
    }
}
