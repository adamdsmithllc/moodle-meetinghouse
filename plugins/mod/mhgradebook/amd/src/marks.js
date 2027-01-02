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
 * Typing the marks of one exam: moving down a column, pasting from a spreadsheet, and what is not saved yet.
 *
 * Without this module the page is a plain form that saves the same way.
 *
 * @module     mod_mhgradebook/marks
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import {watchForm} from 'core_form/changechecker';

const FIELD = 'input.mod-mhgradebook-field';

// The words come from the server the first time, so an older sentence can arrive after a newer one.
let latest = 0;

/**
 * The rows that can be seen: what the filter hides is not typed into.
 *
 * @param {HTMLElement} form
 * @return {HTMLTableRowElement[]}
 */
const visibleRows = (form) => [...form.querySelectorAll('tbody tr')].filter((row) => row.style.display !== 'none');

/**
 * The field of a cell, if it has one.
 *
 * @param {HTMLTableRowElement|undefined} row
 * @param {Number} column
 * @return {HTMLInputElement|null}
 */
const fieldAt = (row, column) => row?.cells[column]?.querySelector(FIELD) ?? null;

/**
 * Mark the fields that differ from what the page was drawn with, and count them.
 *
 * @param {HTMLElement} form
 * @return {Number}
 */
const countChanged = (form) => {
    let changed = 0;
    form.querySelectorAll(FIELD).forEach((field) => {
        const drawn = field.parentElement.querySelector('input[type="hidden"]').value;
        const differs = field.value.trim() !== drawn;
        field.classList.toggle('mod-mhgradebook-changed', differs);
        changed += differs ? 1 : 0;
    });
    return changed;
};

/**
 * Say in the status line how many marks wait to be saved, after what just happened.
 *
 * @param {HTMLElement} form
 * @param {String} before
 */
const report = async(form, before = '') => {
    const turn = ++latest;
    const changed = countChanged(form);
    const waiting = changed ? await getString('unsaved', 'mhgradebook', changed) : '';
    if (turn === latest) {
        form.querySelector('[data-region="mhgradebook-status"]').textContent = [before, waiting].filter((text) => text).join(' ');
    }
};

/**
 * Go to the next field up or down the column, over cells that cannot be typed into.
 *
 * @param {HTMLElement} form
 * @param {HTMLInputElement} field
 * @param {Number} step 1 or -1
 */
const move = (form, field, step) => {
    const rows = visibleRows(form);
    const column = field.closest('td').cellIndex;
    for (let i = rows.indexOf(field.closest('tr')) + step; i >= 0 && i < rows.length; i += step) {
        const next = fieldAt(rows[i], column);
        if (next) {
            next.focus();
            next.select();
            return;
        }
    }
};

/**
 * Put a block of cells into the table, from a field down and to the right. Nothing shifts: a line of the block meant for
 * a student whose cell is locked is left out, and the page says how many were.
 *
 * @param {HTMLElement} form
 * @param {HTMLInputElement} field
 * @param {String} text
 */
const paste = async(form, field, text) => {
    const rows = visibleRows(form);
    const first = rows.indexOf(field.closest('tr'));
    const column = field.closest('td').cellIndex;
    let put = 0;
    let out = 0;
    text.replace(/\r\n?/g, '\n').replace(/\n+$/, '').split('\n').forEach((line, down) => {
        line.split('\t').forEach((value, right) => {
            const target = fieldAt(rows[first + down], column + right);
            if (target) {
                target.value = value.trim();
                put++;
            } else if (value.trim() !== '') {
                out++;
            }
        });
    });
    // The form's own guard against leaving the page listens for this.
    field.dispatchEvent(new Event('change', {bubbles: true}));
    const words = [await getString('pasted', 'mhgradebook', put)];
    if (out) {
        words.push(await getString('pastedout', 'mhgradebook', out));
    }
    report(form, words.join(' '));
};

export const init = () => {
    const form = document.getElementById('mhgradebook-marks');
    if (!form) {
        return;
    }
    watchForm(form);
    form.addEventListener('keydown', (e) => {
        const field = e.target.closest(FIELD);
        const step = {ArrowDown: 1, Enter: 1, ArrowUp: -1}[e.key];
        if (field && step && !e.ctrlKey && !e.altKey && !e.metaKey) {
            // Enter would send the form with the column half typed.
            e.preventDefault();
            move(form, field, e.key === 'Enter' && e.shiftKey ? -1 : step);
        }
    });
    form.addEventListener('paste', (e) => {
        const field = e.target.closest(FIELD);
        const text = e.clipboardData ? e.clipboardData.getData('text/plain') : '';
        if (field && /[\n\r\t]/.test(text)) {
            e.preventDefault();
            paste(form, field, text);
        }
    });
    form.addEventListener('input', (e) => {
        if (e.target.closest(FIELD)) {
            report(form);
        }
    });
    report(form);
};
