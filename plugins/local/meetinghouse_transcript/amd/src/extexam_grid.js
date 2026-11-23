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
 * External exam bulk entry grid.
 *
 * The reason field shows only for a student who did not take the exam, and on an
 * exam whose overall is worked out from its parts the overall follows the typed
 * part scores. The server works the overall out again on save; this is a preview.
 *
 * @module     local_meetinghouse_transcript/extexam_grid
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

const sync = (row, auto) => {
    const status = row.querySelector('[data-role="status"]').value;
    row.querySelectorAll('[data-when="not_taken"]').forEach((el) => {
        el.style.display = status === 'not_taken' ? '' : 'none';
    });
    if (!auto) {
        return;
    }
    const cell = row.querySelector('[data-role="overall"]');
    const vals = [];
    row.querySelectorAll('[data-part]').forEach((input) => {
        const v = parseFloat(input.value);
        if (!isNaN(v)) {
            vals.push(v);
        }
    });
    if (status !== 'taken' || vals.length !== 4) {
        cell.textContent = status === 'taken' ? cell.textContent : '';
        return;
    }
    // IELTS rounding: .25 rounds up to .5 and .75 up to the next whole band.
    const mean = (vals[0] + vals[1] + vals[2] + vals[3]) / 4;
    cell.textContent = (Math.floor(mean * 2 + 0.5) / 2).toFixed(1);
};

/**
 * Wire every row of the grid.
 *
 * @param {Boolean} auto True when the overall is worked out from the four parts.
 */
export const init = (auto) => {
    document.querySelectorAll('.extexam-grid tbody tr').forEach((row) => {
        sync(row, auto);
        row.addEventListener('input', () => sync(row, auto));
        row.addEventListener('change', () => sync(row, auto));
    });
};
