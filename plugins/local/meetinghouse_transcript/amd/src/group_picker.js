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
 * Course to group drop-downs on the groups page.
 *
 * The group drop-down carries every group the page may offer, keyed by course, in
 * its data-groups attribute; picking a course offers that course's groups. The
 * first option, "no group", is kept as the page printed it.
 *
 * @module     local_meetinghouse_transcript/group_picker
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

/**
 * Wire one course drop-down to its group drop-down.
 *
 * @param {String} courseId Id of the course drop-down.
 * @param {String} groupId Id of the group drop-down.
 * @param {Boolean} sorted True lists the groups by name, false in the order given.
 */
export const init = (courseId, groupId, sorted) => {
    const courseSelect = document.getElementById(courseId);
    const groupSelect = document.getElementById(groupId);
    if (!courseSelect || !groupSelect) {
        return;
    }
    const groupsByCourse = JSON.parse(groupSelect.dataset.groups || '{}');
    const noneLabel = groupSelect.options.length ? groupSelect.options[0].textContent : '';

    courseSelect.addEventListener('change', () => {
        groupSelect.innerHTML = '';
        const none = document.createElement('option');
        none.value = '0';
        none.textContent = noneLabel;
        groupSelect.appendChild(none);
        let groups = groupsByCourse[courseSelect.value] || [];
        if (sorted) {
            groups = groups.slice().sort((a, b) => a.name.localeCompare(b.name));
        }
        groups.forEach((g) => {
            const opt = document.createElement('option');
            opt.value = g.id;
            opt.textContent = g.name + ' (' + g.count + ')';
            groupSelect.appendChild(opt);
        });
    });
};
