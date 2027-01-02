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
 * Adds up the shares of an exam's parts while they are typed.
 *
 * @module     mod_mhgradebook/shares
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

/**
 * The sum of the shares on the page, without the parts that are to be removed.
 *
 * @param {HTMLElement} form
 * @return {Number|null} Null while no share is typed
 */
const sum = (form) => {
    const shares = [...form.querySelectorAll('[data-share]')]
        .filter((field) => field.value.trim() !== '' && !field.closest('tr').querySelector('[data-remove]')?.checked)
        .map((field) => parseFloat(field.value.replace(',', '.')) || 0);
    return shares.length ? shares.reduce((total, share) => total + share, 0) : null;
};

// The words come from the server the first time, so an older sentence can arrive after a newer one.
let latest = 0;

const report = async(form) => {
    const turn = ++latest;
    const total = sum(form);
    const line = form.querySelector('[data-region="mhgradebook-sum"]');
    if (total === null) {
        line.textContent = '';
        return;
    }
    // The server takes a hundredth either way for 100, so that thirds can be typed.
    const words = Math.abs(total - 100) <= 0.01
        ? await getString('sharesok', 'mhgradebook')
        : await getString('sharesbad', 'mhgradebook', String(Math.round(total * 1000) / 1000));
    if (turn === latest) {
        line.textContent = words;
    }
};

export const init = () => {
    const form = document.getElementById('mhgradebook-parts');
    if (!form || !form.querySelector('[data-share]')) {
        return;
    }
    form.addEventListener('input', () => report(form));
    form.addEventListener('change', () => report(form));
    report(form);
};
