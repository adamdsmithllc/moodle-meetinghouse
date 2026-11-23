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
 * Placement results table: selection, group assignment, sort and column filters.
 *
 * Ticking students opens the assign bar; the bar posts the chosen students, a
 * group name and a target course, and the server checks every one of them
 * against the viewer's school again.
 *
 * @module     block_meetinghouse_admin/placement
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

const COMPONENT = 'block_meetinghouse_admin';

// Built from char codes so the source and the built file stay ASCII.
const UP = ' ' + String.fromCharCode(0x25B2);

const DOWN = ' ' + String.fromCharCode(0x25BC);

const ARROWS = new RegExp(' [' + String.fromCharCode(0x25B2) + String.fromCharCode(0x25BC) + ']', 'g');

const escapeHtml = (text) =>
    String(text).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));

const tell = (key) => {
    Notification.alert(getString('notice', 'core'), getString(key, COMPONENT)).catch(Notification.exception);
};

export const init = () => {
    const table = document.getElementById('placement-table');
    const bar = document.getElementById('assign-bar');
    if (!table || !bar) {
        return;
    }
    const countEl = document.getElementById('selected-count');
    const selectAll = document.getElementById('select-all-visible');

    const updateAssignBar = () => {
        const checked = table.querySelectorAll('.student-check:checked');
        getString('placement_selectedcount', COMPONENT, checked.length)
            .then((text) => {
                countEl.textContent = text;
                return text;
            })
            .catch(Notification.exception);
        bar.style.display = checked.length > 0 ? 'block' : 'none';
    };

    table.addEventListener('change', (e) => {
        if (e.target === selectAll) {
            table.querySelectorAll('tbody tr').forEach((row) => {
                if (row.style.display === 'none') {
                    return;
                }
                const cb = row.querySelector('.student-check');
                if (cb) {
                    cb.checked = selectAll.checked;
                }
            });
            updateAssignBar();
        } else if (e.target.classList.contains('student-check')) {
            updateAssignBar();
        }
    });

    document.getElementById('assign-btn').addEventListener('click', (e) => {
        const gname = document.getElementById('group-name-input').value.trim();
        const cid = parseInt(document.getElementById('target-course-select').value, 10);
        if (!gname) {
            tell('placement_js_entergroup');
            return;
        }
        if (!cid) {
            tell('placement_js_selectcourse');
            return;
        }
        const checked = table.querySelectorAll('.student-check:checked');
        if (checked.length === 0) {
            tell('placement_js_nostudents');
            return;
        }

        const userids = [];
        checked.forEach((cb) => userids.push(parseInt(cb.value, 10)));
        document.getElementById('groups-data-input').value = JSON.stringify([{name: gname, course: cid, users: userids}]);

        // The modal prints its question as HTML and the group name is typed text.
        Notification.saveCancelPromise(
            getString('confirm', 'core'),
            getString('placement_js_confirm', COMPONENT, {count: userids.length, group: escapeHtml(gname)}),
            getString('yes', 'core'),
            {triggerElement: e.currentTarget}
        ).then(() => {
            document.getElementById('assign-form').submit();
            return null;
        }).catch(() => null);
    });

    const thead = table.querySelector('thead');
    const tbody = table.querySelector('tbody');
    const ths = thead.querySelectorAll('th');
    let currentSort = -1;
    let currentDir = 'asc';

    const filterRow = document.createElement('tr');

    const filterTable = () => {
        const filters = {};
        filterRow.querySelectorAll('input[data-col]').forEach((inp) => {
            const v = inp.value.toLowerCase().trim();
            if (v) {
                filters[parseInt(inp.dataset.col, 10)] = v;
            }
        });
        tbody.querySelectorAll('tr').forEach((row) => {
            const show = Object.keys(filters).every((col) => {
                const cell = row.cells[col];
                return cell && cell.textContent.toLowerCase().includes(filters[col]);
            });
            row.style.display = show ? '' : 'none';
        });
        // A narrowed list no longer matches what select-all ticked.
        if (selectAll) {
            selectAll.checked = false;
        }
    };

    const inputs = [];
    filterRow.style.background = '#f8f9fa';
    for (let i = 0; i < ths.length; i++) {
        const td = document.createElement('td');
        td.style.padding = '4px';
        // The checkbox column has no filter.
        if (i > 0) {
            const inp = document.createElement('input');
            inp.type = 'text';
            inp.className = 'form-control form-control-sm';
            inp.style.fontSize = '0.75em';
            inp.dataset.col = i;
            inp.addEventListener('input', filterTable);
            td.appendChild(inp);
            inputs.push(inp);
        }
        filterRow.appendChild(td);
    }
    thead.appendChild(filterRow);
    getString('placement_filter', COMPONENT)
        .then((text) => {
            inputs.forEach((inp) => {
                inp.placeholder = text;
            });
            return text;
        })
        .catch(Notification.exception);

    const sortTable = (colIdx, sortType, dir) => {
        const rows = Array.from(tbody.querySelectorAll('tr'));
        rows.sort((a, b) => {
            const aCell = a.cells[colIdx];
            const bCell = b.cells[colIdx];
            if (!aCell || !bCell) {
                return 0;
            }
            const aVal = aCell.textContent.trim();
            const bVal = bCell.textContent.trim();
            if (sortType === 'num') {
                const aNum = parseFloat(aVal.replace(/[^0-9.-]/g, '')) || 0;
                const bNum = parseFloat(bVal.replace(/[^0-9.-]/g, '')) || 0;
                return dir === 'asc' ? aNum - bNum : bNum - aNum;
            }
            return dir === 'asc' ? aVal.localeCompare(bVal) : bVal.localeCompare(aVal);
        });
        rows.forEach((row) => tbody.appendChild(row));
    };

    // The checkbox column at index 0 does not sort.
    ths.forEach((th, idx) => {
        if (!th.dataset.sort || idx === 0) {
            return;
        }
        th.style.cursor = 'pointer';
        th.addEventListener('click', () => {
            if (currentSort === idx) {
                currentDir = currentDir === 'asc' ? 'desc' : 'asc';
            } else {
                currentSort = idx;
                currentDir = 'asc';
            }
            sortTable(idx, th.dataset.sort, currentDir);
            ths.forEach((h) => {
                h.innerHTML = h.innerHTML.replace(ARROWS, '');
            });
            th.innerHTML += (currentDir === 'asc' ? UP : DOWN);
        });
    });
};
