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
 * Intake upload: fill the portfolio list when a client is chosen.
 *
 * The list is asked of the hub's ajax_programs.php, which answers only for a
 * client the viewer's school may see.
 *
 * @module     block_meetinghouse_admin/intake_upload
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getStrings} from 'core/str';

const STRINGS = {
    first: 'intake_portfolio_selectclient',
    select: 'intake_portfolio_select',
    loading: 'intake_loading',
    error: 'intake_portfolio_error',
};

/**
 * Wire the client drop-down to the portfolio drop-down.
 *
 * @param {String} url The portfolio lookup address, with its action and sesskey.
 */
export const init = (url) => {
    const clientSel = document.getElementById('intake_clientid');
    const pfSel = document.getElementById('intake_portfolioid');
    if (!clientSel || !pfSel) {
        return;
    }
    const keys = Object.keys(STRINGS);
    const strings = {};
    const ready = getStrings(keys.map((key) => ({key: STRINGS[key], component: 'block_meetinghouse_admin'})))
        .then((values) => {
            keys.forEach((key, i) => {
                strings[key] = values[i];
            });
            return strings;
        });

    const reset = (label) => {
        pfSel.innerHTML = '';
        const o = document.createElement('option');
        o.value = '';
        o.textContent = label;
        pfSel.appendChild(o);
    };

    const loadList = (cid) => {
        reset(strings.loading);
        const lookup = new URL(url);
        lookup.searchParams.set('clientid', cid);
        return fetch(lookup.toString())
            .then((r) => r.json())
            .then((list) => {
                reset(strings.select);
                list.forEach((p) => {
                    const o = document.createElement('option');
                    o.value = p.id;
                    o.textContent = p.name;
                    pfSel.appendChild(o);
                });
                return list;
            })
            .catch(() => reset(strings.error));
    };

    clientSel.addEventListener('change', () => {
        const cid = clientSel.value;
        ready.then(() => {
            if (!cid) {
                reset(strings.first);
                return null;
            }
            return loadList(cid);
        }).catch(Notification.exception);
    });
};
