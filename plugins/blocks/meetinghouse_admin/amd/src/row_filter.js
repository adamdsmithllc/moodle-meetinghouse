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
 * Filter a table's rows by text typed anywhere in the row.
 *
 * A row that carries data-search is matched on that text alone, which the page
 * writes in lower case; any other row is matched on everything it shows.
 *
 * @module     block_meetinghouse_admin/row_filter
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

/**
 * Wire one filter box to its rows.
 *
 * @param {String} inputId Id of the text box.
 * @param {String} rowSelector Selector of the rows it filters.
 * @param {String} countId Id of the element that shows how many rows are shown, or an empty string for none.
 */
export const init = (inputId, rowSelector, countId) => {
    const box = document.getElementById(inputId);
    const rows = document.querySelectorAll(rowSelector);
    if (!box || !rows.length) {
        return;
    }
    const count = countId ? document.getElementById(countId) : null;

    const apply = () => {
        const query = box.value.toLowerCase();
        let shown = 0;
        rows.forEach((row) => {
            const text = row.dataset.search !== undefined ? row.dataset.search : row.textContent.toLowerCase();
            const hit = text.indexOf(query) !== -1;
            row.style.display = hit ? '' : 'none';
            if (hit) {
                shown++;
            }
        });
        if (count) {
            getString('loginaudit_shown', 'block_meetinghouse_admin', {shown: shown, total: rows.length})
                .then((text) => {
                    count.textContent = text;
                    return text;
                })
                .catch(Notification.exception);
        }
    };

    box.addEventListener('input', apply);
    if (count) {
        apply();
    }
};
