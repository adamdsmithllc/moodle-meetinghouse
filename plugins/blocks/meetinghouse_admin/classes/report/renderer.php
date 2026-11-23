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

namespace block_meetinghouse_admin\report;

use html_writer;
use moodle_url;
use paging_bar;

/**
 * HTML output for the Activity and Reports page.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class renderer {
    /**
     * Tab bar for the report views.
     *
     * @param string $active Key of the current view
     * @return string HTML
     */
    public static function tabs(string $active): string {
        $tabs = [
            'overview' => get_string('report_tab_overview', 'block_meetinghouse_admin'),
            'engagement' => get_string('report_tab_engagement', 'block_meetinghouse_admin'),
            'browse' => get_string('report_tab_browse', 'block_meetinghouse_admin'),
        ];

        $html = html_writer::start_tag('ul', ['class' => 'nav nav-tabs mb-3']);
        foreach ($tabs as $key => $label) {
            $url = new moodle_url('/blocks/meetinghouse_admin/report.php', ['view' => $key]);
            $liclass = 'nav-item';
            $aclass = 'nav-link' . ($key === $active ? ' active' : '');
            $html .= html_writer::start_tag('li', ['class' => $liclass]);
            $html .= html_writer::link($url, $label, ['class' => $aclass]);
            $html .= html_writer::end_tag('li');
        }
        $html .= html_writer::end_tag('ul');
        return $html;
    }

    /**
     * Date range picker for a view.
     *
     * @param string $view Current view key
     * @param string $range Current range key
     * @return string HTML
     */
    public static function range_form(string $view, string $range): string {
        $ranges = [
            'today' => get_string('report_range_today', 'block_meetinghouse_admin'),
            'week' => get_string('report_range_week', 'block_meetinghouse_admin'),
            'month' => get_string('report_range_month', 'block_meetinghouse_admin'),
        ];

        $html = html_writer::start_tag(
            'form',
            ['method' => 'get', 'class' => 'form-inline mb-3']
        );
        $html .= html_writer::empty_tag(
            'input',
            ['type' => 'hidden', 'name' => 'view', 'value' => $view]
        );
        $html .= html_writer::tag(
            'label',
            get_string('report_range', 'block_meetinghouse_admin') . ':',
            ['class' => 'me-2']
        );

        $select = html_writer::start_tag(
            'select',
            ['name' => 'range', 'class' => 'form-control me-2',
            'aria-label' => get_string(
                'report_range',
                'block_meetinghouse_admin'
            )]
        );
        foreach ($ranges as $key => $label) {
            $attrs = ['value' => $key];
            if ($key === $range) {
                $attrs['selected'] = 'selected';
            }
            $select .= html_writer::tag('option', $label, $attrs);
        }
        $select .= html_writer::end_tag('select');
        $html .= $select;
        $html .= html_writer::tag(
            'button',
            get_string('report_filter', 'block_meetinghouse_admin'),
            ['type' => 'submit', 'class' => 'btn btn-secondary']
        );
        $html .= html_writer::end_tag('form');
        return $html;
    }

    /**
     * Overview view from engine::overview() data.
     *
     * @param array $data Overview data
     * @return string HTML
     */
    public static function overview(array $data): string {
        $html = html_writer::start_div('row mb-4');
        $html .= self::stat_card(
            get_string('report_total_events', 'block_meetinghouse_admin'),
            number_format($data['totalevents'])
        );
        $html .= self::stat_card(
            get_string('report_active_users', 'block_meetinghouse_admin'),
            number_format($data['activeusers'])
        );
        $c = $data['crud'];
        $html .= self::stat_card(
            get_string('report_crud', 'block_meetinghouse_admin'),
            get_string('report_crud_counts', 'block_meetinghouse_admin', $c),
            'small'
        );
        $html .= html_writer::end_div();

        $html .= html_writer::start_div('row');

        $html .= html_writer::start_div('col-md-6');
        $html .= html_writer::tag(
            'h5',
            get_string('report_top_courses', 'block_meetinghouse_admin')
        );
        if (empty($data['topcourses'])) {
            $html .= html_writer::tag(
                'p',
                get_string('report_nodata', 'block_meetinghouse_admin'),
                ['class' => 'text-muted']
            );
        } else {
            $html .= self::simple_table(
                [get_string('course'), get_string('report_events', 'block_meetinghouse_admin')],
                array_map(function ($r) {
                    return [s($r['name']), number_format($r['count'])];
                },
                $data['topcourses'])
            );
        }
        $html .= html_writer::end_div();

        $html .= html_writer::start_div('col-md-6');
        $html .= html_writer::tag(
            'h5',
            get_string('report_top_events', 'block_meetinghouse_admin')
        );
        if (empty($data['topevents'])) {
            $html .= html_writer::tag(
                'p',
                get_string('report_nodata', 'block_meetinghouse_admin'),
                ['class' => 'text-muted']
            );
        } else {
            $html .= self::simple_table(
                [get_string('report_event', 'block_meetinghouse_admin'),
                 get_string('report_events', 'block_meetinghouse_admin')],
                array_map(function ($r) {
                    return [s($r['name']), number_format($r['count'])];
                },
                $data['topevents'])
            );
        }
        $html .= html_writer::end_div();

        $html .= html_writer::end_div();
        return $html;
    }

    /**
     * Engagement view with the cohort and class tables.
     *
     * @param array $bycohort Rows from engine::engagement_by_cohort()
     * @param array $byclass Rows from engine::engagement_by_class()
     * @return string HTML
     */
    public static function engagement(array $bycohort, array $byclass): string {
        $html = html_writer::start_div('row');

        $html .= html_writer::start_div('col-md-6');
        $html .= html_writer::tag(
            'h5',
            get_string('report_by_cohort', 'block_meetinghouse_admin')
        );
        if (empty($bycohort)) {
            $html .= html_writer::tag(
                'p',
                get_string('report_nodata', 'block_meetinghouse_admin'),
                ['class' => 'text-muted']
            );
        } else {
            $html .= self::simple_table(
                [get_string('cohort', 'cohort'),
                 get_string('report_active_users', 'block_meetinghouse_admin'),
                 get_string('report_events', 'block_meetinghouse_admin')],
                array_map(function ($r) {
                    return [s($r['name']), number_format($r['activeusers']),
                            number_format($r['events'])];
                },
                $bycohort)
            );
        }
        $html .= html_writer::end_div();

        $html .= html_writer::start_div('col-md-6');
        $html .= html_writer::tag(
            'h5',
            get_string('report_by_class', 'block_meetinghouse_admin')
        );
        if (empty($byclass)) {
            $html .= html_writer::tag(
                'p',
                get_string('report_noclass', 'block_meetinghouse_admin'),
                ['class' => 'text-muted']
            );
        } else {
            $html .= self::simple_table(
                [get_string('report_class', 'block_meetinghouse_admin'),
                 get_string('report_active_users', 'block_meetinghouse_admin'),
                 get_string('report_events', 'block_meetinghouse_admin')],
                array_map(function ($r) {
                    return [s($r['name']), number_format($r['activeusers']),
                            number_format($r['events'])];
                },
                $byclass)
            );
        }
        $html .= html_writer::end_div();

        $html .= html_writer::end_div();
        return $html;
    }

    /**
     * Filter form for the browse view.
     *
     * @param int $courseid Selected course id, 0 for all
     * @param string $eventname Selected event name, empty for all
     * @param int $from Period start
     * @param int $to Period end
     * @return string HTML
     */
    public static function browse_filters(
        int $courseid,
        string $eventname,
        int $from,
        int $to
    ): string {
        $courses = engine::course_options($from, $to);
        $events = engine::event_options($from, $to);

        $html = html_writer::start_tag(
            'form',
            ['method' => 'get', 'class' => 'form-inline mb-3']
        );
        $html .= html_writer::empty_tag(
            'input',
            ['type' => 'hidden', 'name' => 'view', 'value' => 'browse']
        );

        $cselect = html_writer::start_tag(
            'select',
            ['name' => 'courseid', 'class' => 'form-control me-2']
        );
        $cselect .= html_writer::tag(
            'option',
            get_string('report_all_courses', 'block_meetinghouse_admin'),
            ['value' => 0]
        );
        foreach ($courses as $cid => $cname) {
            $attrs = ['value' => $cid];
            if ($cid == $courseid) {
                $attrs['selected'] = 'selected';
            }
            $cselect .= html_writer::tag('option', s($cname), $attrs);
        }
        $cselect .= html_writer::end_tag('select');
        $html .= $cselect;

        $eselect = html_writer::start_tag(
            'select',
            ['name' => 'eventname', 'class' => 'form-control me-2']
        );
        $eselect .= html_writer::tag(
            'option',
            get_string('report_all_events', 'block_meetinghouse_admin'),
            ['value' => '']
        );
        foreach ($events as $ev => $label) {
            $attrs = ['value' => $ev];
            if ($ev === $eventname) {
                $attrs['selected'] = 'selected';
            }
            $eselect .= html_writer::tag('option', s($label), $attrs);
        }
        $eselect .= html_writer::end_tag('select');
        $html .= $eselect;

        $html .= html_writer::tag(
            'button',
            get_string('report_filter', 'block_meetinghouse_admin'),
            ['type' => 'submit', 'class' => 'btn btn-secondary me-2']
        );

        $exporturl = new moodle_url(
            '/blocks/meetinghouse_admin/report.php',
            ['view' => 'browse', 'export' => 'csv', 'courseid' => $courseid,
            'eventname' => $eventname]
        );
        $html .= html_writer::link(
            $exporturl,
            get_string('report_export_csv', 'block_meetinghouse_admin'),
            ['class' => 'btn btn-outline-primary']
        );

        $html .= html_writer::end_tag('form');
        return $html;
    }

    /**
     * Log rows table with paging for the browse view.
     *
     * @param array $rows Decorated log rows
     * @param int $total Total matching rows
     * @param int $page Page number from 0
     * @param int $perpage Rows per page
     * @param array $extraparams URL parameters the paging links keep
     * @return string HTML
     */
    public static function browse_table(
        array $rows,
        int $total,
        int $page,
        int $perpage,
        array $extraparams
    ): string {
        if (empty($rows)) {
            return html_writer::tag(
                'p',
                get_string('report_nodata', 'block_meetinghouse_admin'),
                ['class' => 'text-muted']
            );
        }

        $data = [];
        foreach ($rows as $r) {
            $data[] = [
                userdate($r->timecreated, get_string('strftimedatetimeshort')),
                s($r->username),
                s($r->coursename),
                s($r->friendlyname),
                s($r->crud),
            ];
        }

        $html = self::simple_table(
            [get_string('time'),
             get_string('user'),
             get_string('course'),
             get_string('report_event', 'block_meetinghouse_admin'),
             get_string('report_crud', 'block_meetinghouse_admin')],
            $data
        );

        $baseurl = new moodle_url(
            '/blocks/meetinghouse_admin/report.php',
            array_merge(['view' => 'browse'], $extraparams)
        );
        $pb = new paging_bar($total, $page, $perpage, $baseurl);
        $html .= \html_writer::tag(
            'div',
            self::render_paging($pb),
            ['class' => 'mt-2']
        );

        $html .= html_writer::tag(
            'p',
            get_string('report_total_rows', 'block_meetinghouse_admin', number_format($total)),
            ['class' => 'text-muted small mt-2']
        );
        return $html;
    }

    /**
     * Render a paging bar.
     *
     * @param paging_bar $pb
     * @return string HTML
     */
    private static function render_paging(paging_bar $pb): string {
        // This class is a static helper, not a plugin renderer, so it has no $this->output.
        global $OUTPUT; // phpcs:ignore moodle.PHP.ForbiddenGlobalUse.BadGlobal -- See above.
        return $OUTPUT->render($pb); // phpcs:ignore moodle.PHP.ForbiddenGlobalUse.BadGlobal -- See above.
    }

    /**
     * One statistic card.
     *
     * @param string $label Card label
     * @param string $value Value shown
     * @param string $valueclass Extra CSS class for the value
     * @return string HTML
     */
    private static function stat_card(
        string $label,
        string $value,
        string $valueclass = ''
    ): string {
        $html = html_writer::start_div('col-md-4');
        $html .= html_writer::start_div('card');
        $html .= html_writer::start_div('card-body');
        $html .= html_writer::tag(
            'div',
            $label,
            ['class' => 'small text-uppercase text-muted']
        );
        $vc = 'h4 mb-0' . ($valueclass ? ' ' . $valueclass : '');
        $html .= html_writer::tag('div', $value, ['class' => $vc]);
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();
        $html .= html_writer::end_div();
        return $html;
    }

    /**
     * Plain striped table.
     *
     * @param array $head Header cells
     * @param array $rows Table rows
     * @return string HTML
     */
    private static function simple_table(array $head, array $rows): string {
        $table = new \html_table();
        $table->head = $head;
        $table->data = $rows;
        $table->attributes['class'] = 'table table-sm table-striped';
        return html_writer::table($table);
    }
}
