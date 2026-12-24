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
 * Week Board comfort: a changed cell is marked and the changes not yet saved are counted.
 *
 * The board saves as a plain form without this module; it only shows the
 * scheduler what the save will send.
 *
 * @module     local_meetinghouse_hub/week_board
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import {getString} from 'core/str';

const SELECTORS = {
    cell: 'select.mh-wb-cell',
    counter: '[data-region="mh-wb-unsaved"]',
};

const count = async(counter) => {
    let changed = 0;
    document.querySelectorAll(SELECTORS.cell).forEach((sel) => {
        if (sel.value !== sel.dataset.was) {
            changed++;
        }
    });
    counter.textContent = changed === 0
        ? await getString('wb_nochanges', 'local_meetinghouse_hub')
        : await getString('wb_unsaved', 'local_meetinghouse_hub', changed);
    // The muted look comes from a theme class that outranks ours, so it is taken off while changes wait.
    counter.classList.toggle('text-muted', changed === 0);
    counter.classList.toggle('mh-wb-pending', changed > 0);
};

export const init = () => {
    const counter = document.querySelector(SELECTORS.counter);
    if (!counter) {
        return;
    }
    document.addEventListener('change', (e) => {
        const sel = e.target.closest(SELECTORS.cell);
        if (!sel) {
            return;
        }
        sel.closest('td').classList.toggle('mh-wb-changed', sel.value !== sel.dataset.was);
        count(counter);
    });
    count(counter);
};
