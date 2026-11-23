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
 * Small page behaviors shared by every plugin of the suite, driven by data attributes.
 *
 * A page marks its elements and calls init once. The listeners sit on the document,
 * so one call covers every marked element, including rows that arrive later.
 *
 * - data-mh-print: prints the page.
 * - data-mh-back: goes back in the browser history, which keeps what was typed on the
 *   page before; the element's own link is what a browser without JavaScript follows.
 * - data-mh-check="1" or "0" with data-mh-check-target="(selector)": ticks or clears the
 *   matching checkboxes and radios, only inside the element's form when
 *   data-mh-check-scope="form".
 * - data-mh-filter="(row selector)" on a text input: hides the rows whose first cell
 *   does not contain the typed text.
 *
 * @module     local_meetinghouse_core/page_actions
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

let registered = false;

const onClick = (e) => {
    if (e.target.closest('[data-mh-print]')) {
        window.print();
        return;
    }
    if (e.target.closest('[data-mh-back]')) {
        e.preventDefault();
        window.history.back();
        return;
    }
    const check = e.target.closest('[data-mh-check]');
    if (check) {
        e.preventDefault();
        const scope = (check.dataset.mhCheckScope === 'form' && check.closest('form')) || document;
        const checked = check.dataset.mhCheck === '1';
        scope.querySelectorAll(check.dataset.mhCheckTarget).forEach((input) => {
            input.checked = checked;
        });
    }
};

const onInput = (e) => {
    const box = e.target.closest('input[data-mh-filter]');
    if (!box) {
        return;
    }
    const query = box.value.toLowerCase();
    document.querySelectorAll(box.dataset.mhFilter).forEach((row) => {
        const name = (row.cells && row.cells[0]) ? row.cells[0].textContent.toLowerCase() : '';
        row.style.display = name.indexOf(query) === -1 ? 'none' : '';
    });
};

export const init = () => {
    if (registered) {
        return;
    }
    registered = true;
    document.addEventListener('click', onClick);
    document.addEventListener('input', onInput);
};
