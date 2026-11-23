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
 * Integrity report table: detail rows, column sort and row filter.
 *
 * Each student row may own a hidden detail row (id detail-N, named by the
 * student row's data-detail); sorting carries the detail row with its student,
 * and filtering closes every detail row.
 *
 * @module     block_meetinghouse_admin/integrity_report
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

// Built from char codes so the source and the built file stay ASCII.
const UP = ' ' + String.fromCharCode(0x25B2);

const DOWN = ' ' + String.fromCharCode(0x25BC);

const ARROWS = new RegExp(' [' + String.fromCharCode(0x25B2) + String.fromCharCode(0x25BC) + ']');

export const init = () => {
    const table = document.getElementById('integrity-table');
    if (!table) {
        return;
    }
    const tbody = table.querySelector('tbody');
    const headers = table.querySelectorAll('thead th[data-sort]');
    const filterInput = document.getElementById('integrity-filter');
    const filterCount = document.getElementById('integrity-filter-count');

    const dataRows = () => Array.from(tbody.querySelectorAll('tr:not([id^=detail-])'));
    const detailOf = (row) => (row.dataset.detail ? document.getElementById(row.dataset.detail) : null);

    table.addEventListener('click', (e) => {
        const btn = e.target.closest('.integrity-details');
        if (!btn) {
            return;
        }
        const row = document.getElementById(btn.dataset.target);
        if (row) {
            row.style.display = row.style.display === 'none' ? '' : 'none';
        }
    });

    headers.forEach((th) => {
        th.addEventListener('click', () => {
            const colIdx = th.cellIndex;
            const type = th.getAttribute('data-sort');
            const dir = th.getAttribute('data-dir') === 'asc' ? 'desc' : 'asc';
            headers.forEach((h) => {
                h.removeAttribute('data-dir');
                h.innerHTML = h.innerHTML.replace(ARROWS, '');
            });
            th.setAttribute('data-dir', dir);
            th.innerHTML += (dir === 'asc' ? UP : DOWN);

            const rows = dataRows();
            rows.sort((a, b) => {
                const cellA = a.cells[colIdx] ? a.cells[colIdx].textContent.trim() : '';
                const cellB = b.cells[colIdx] ? b.cells[colIdx].textContent.trim() : '';
                if (type === 'num') {
                    const nA = parseFloat(cellA.replace(/[^0-9.-]/g, '')) || 0;
                    const nB = parseFloat(cellB.replace(/[^0-9.-]/g, '')) || 0;
                    return dir === 'asc' ? nA - nB : nB - nA;
                }
                return dir === 'asc' ? cellA.localeCompare(cellB) : cellB.localeCompare(cellA);
            });
            rows.forEach((row) => {
                const detail = detailOf(row);
                tbody.appendChild(row);
                if (detail) {
                    tbody.appendChild(detail);
                }
            });
        });
    });

    if (filterInput) {
        filterInput.addEventListener('input', () => {
            const term = filterInput.value.toLowerCase();
            let visible = 0;
            const rows = dataRows();
            rows.forEach((row) => {
                const match = !term || row.textContent.toLowerCase().indexOf(term) >= 0;
                row.style.display = match ? '' : 'none';
                const detail = detailOf(row);
                if (detail) {
                    detail.style.display = 'none';
                }
                if (match) {
                    visible++;
                }
            });
            if (!filterCount) {
                return;
            }
            if (!term) {
                filterCount.textContent = '';
                return;
            }
            getString('loginaudit_shown', 'block_meetinghouse_admin', {shown: visible, total: rows.length})
                .then((text) => {
                    filterCount.textContent = filterInput.value ? text : '';
                    return text;
                })
                .catch(Notification.exception);
        });
    }
};
