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

namespace mod_mhcat\courseformat;

use core_courseformat\activityoverviewbase;
use core_courseformat\local\overview\overviewitem;

/**
 * Activity overview page integration for Moodle 5.0+.
 *
 * Adds the viewer's own latest completed result as an extra column: the sub-level label only
 * (for example B1+ or Above B2), never a GSE or range, because students see their level and
 * nothing more. The previous version of
 * this class extended a parent that never existed in core, which made the overview page fatal
 * for any course holding a CAT quiz; the real base class is activityoverviewbase.
 *
 * @package    mod_mhcat
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class overview extends activityoverviewbase {
    /**
     * Extra overview items for the activity table.
     *
     * @return overviewitem[]
     */
    public function get_extra_overview_items(): array {
        return ['cefr' => $this->get_extra_cefr_overview()];
    }

    /**
     * The user's latest completed CEFR result, or a dash.
     *
     * @return overviewitem
     */
    private function get_extra_cefr_overview(): overviewitem {
        global $DB, $USER;

        $attempt = $DB->get_record_sql(
            'SELECT a.id, a.catquizid, a.status, a.gselevel, cq.reportceiling
               FROM {mhcat_attempts} a
               JOIN {mhcat} cq ON cq.id = a.catquizid
              WHERE a.catquizid = ? AND a.userid = ? AND a.status = ?
           ORDER BY a.timefinished DESC, a.id DESC',
            [$this->cm->instance, $USER->id, 'completed'],
            IGNORE_MULTIPLE
        );
        $name = get_string('overview_cefr', 'mod_mhcat');
        if (!$attempt || $attempt->gselevel === null) {
            return new overviewitem($name, null, '-');
        }
        $level = \local_meetinghouse_core\cefr_mapper::gse_to_level(
            (float) $attempt->gselevel,
            $attempt->reportceiling ?: null
        );
        $label = $level ? (string) $level['label'] : '-';
        return new overviewitem($name, $label, $label);
    }
}
