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
 * Bulk enrol a cohort: reload the form when the course changes.
 *
 * The page lists the existing groups of the chosen course only, so a new course
 * reloads it by GET with the cohort, role and group choices carried forward.
 *
 * @module     block_meetinghouse_admin/bulk_enrol_cohort
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

export const init = () => {
    const select = document.getElementById('be-courseid');
    if (!select) {
        return;
    }
    select.addEventListener('change', () => {
        const u = new URL(window.location.href);
        const f = select.form;
        u.searchParams.set('courseid', select.value);
        if (f.cohortid && f.cohortid.value) {
            u.searchParams.set('cohortid', f.cohortid.value);
        }
        if (f.roleid && f.roleid.value) {
            u.searchParams.set('roleid', f.roleid.value);
        }
        const gc = f.querySelector('input[name=groupchoice]:checked');
        if (gc) {
            u.searchParams.set('groupchoice', gc.value);
        }
        if (f.newgroupname && f.newgroupname.value) {
            u.searchParams.set('newgroupname', f.newgroupname.value);
        }
        u.searchParams.delete('action');
        u.searchParams.delete('existinggroupid');
        window.location.href = u.toString();
    });
};
