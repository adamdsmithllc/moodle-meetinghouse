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
 * Availability grid colors.
 *
 * Each drop-down takes the color of the status picked in it, so the week reads at
 * a glance before it is saved.
 *
 * @module     local_meetinghouse_hub/availability
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

const COLORS = {available: '#d4edda', unavailable: '#f8d7da', 'overtime_only': '#fff3cd'};

export const init = () => {
    document.querySelectorAll('.avail-select').forEach((sel) => {
        sel.addEventListener('change', () => {
            sel.dataset.status = sel.value;
            sel.style.backgroundColor = COLORS[sel.value] || '';
        });
        sel.style.backgroundColor = COLORS[sel.dataset.status] || '';
    });
};
