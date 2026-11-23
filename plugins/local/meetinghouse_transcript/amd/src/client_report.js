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
 * Client report cohort picker.
 *
 * When the client dropdown changes, fetch cohorts under that client and render
 * checkbox list grouped by portfolio. Active cohorts are pre-checked.
 *
 * @module     local_meetinghouse_transcript/client_report
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import {getStrings} from 'core/str';

const STRINGKEYS = ['nocohorts', 'noportfolio', 'activechecked', 'toggleall', 'loading', 'pickcohort'];

const strings = {};

let stringsReady = null;

const loadStrings = () => {
    if (!stringsReady) {
        stringsReady = getStrings(STRINGKEYS.map((key) => ({key: 'cr_js_' + key, component: 'local_meetinghouse_transcript'})))
            .then((values) => {
                STRINGKEYS.forEach((key, i) => {
                    strings[key] = values[i];
                });
                return strings;
            });
    }
    return stringsReady;
};

const escapeHtml = (str) =>
    String(str).replace(/[&<>"']/g, (c) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));

const renderCohorts = (cohorts) => {
    const wrap = document.getElementById('cr-cohorts');
    const wrapShell = document.getElementById('cr-cohorts-wrap');
    const submitShell = document.getElementById('cr-submit-wrap');

    if (!cohorts.length) {
        wrap.innerHTML = `<em class="text-muted">${escapeHtml(strings.nocohorts)}</em>`;
        wrapShell.style.display = '';
        submitShell.style.display = 'none';
        return;
    }

    const groups = new Map();
    cohorts.forEach((c) => {
        const key = c.portfolio || strings.noportfolio;
        if (!groups.has(key)) {
            groups.set(key, []);
        }
        groups.get(key).push(c);
    });

    let html = '';
    html += '<div class="d-flex justify-content-between align-items-center mb-2">';
    html += `<small class="text-muted">${escapeHtml(strings.activechecked)}</small>`;
    html += `<button type="button" class="btn btn-link btn-sm p-0" id="cr-toggle-all">${escapeHtml(strings.toggleall)}</button>`;
    html += '</div>';

    [...groups.keys()].sort().forEach((portfolio) => {
        html += `<div class="mb-2">`;
        html += `<div class="fw-bold small text-uppercase text-dark mt-2">${escapeHtml(portfolio)}</div>`;
        groups.get(portfolio).forEach((c) => {
            const isActive = (c.status || 'active') === 'active';
            const badgeClass = {
                'active':    'bg-success',
                'upcoming':  'bg-info',
                'completed': 'bg-secondary',
                'onhold':    'bg-warning text-dark'
            }[c.status] || 'bg-secondary';
            html += `<div class="form-check">`;
            html += `<input class="form-check-input cr-cohort-cb" type="checkbox"`
                  + ` name="cohortids[]" value="${c.id}" id="cr-co-${c.id}"`
                  + ` ${isActive ? 'checked' : ''}>`;
            html += `<label class="form-check-label" for="cr-co-${c.id}">`;
            html += `${escapeHtml(c.name)}`;
            if (c.program && c.program !== c.name) {
                html += ` <span class="text-muted small">(${escapeHtml(c.program)})</span>`;
            }
            html += ` <span class="badge ${badgeClass}">${escapeHtml(c.status || 'active')}</span>`;
            html += `</label></div>`;
        });
        html += `</div>`;
    });

    wrap.innerHTML = html;
    wrapShell.style.display = '';
    submitShell.style.display = '';

    document.getElementById('cr-toggle-all').addEventListener('click', () => {
        const boxes = wrap.querySelectorAll('.cr-cohort-cb');
        const anyUnchecked = [...boxes].some((b) => !b.checked);
        boxes.forEach((b) => {
            b.checked = anyUnchecked;
        });
    });
};

const loadCohorts = (clientid) => {
    if (!clientid) {
        document.getElementById('cr-cohorts-wrap').style.display = 'none';
        document.getElementById('cr-submit-wrap').style.display = 'none';
        return;
    }
    loadStrings().then(() => {
        document.getElementById('cr-cohorts').innerHTML = `<em class="text-muted">${escapeHtml(strings.loading)}</em>`;
        document.getElementById('cr-cohorts-wrap').style.display = '';

        return Ajax.call([{
            methodname: 'local_meetinghouse_transcript_get_cohorts_for_client',
            args: {clientid: parseInt(clientid, 10)}
        }])[0];
    })
    .then(renderCohorts)
    .catch(Notification.exception);
};

export const init = () => {
    const select = document.getElementById('cr-client');
    if (!select) {
        return;
    }
    loadStrings().catch(Notification.exception);
    select.addEventListener('change', (e) => loadCohorts(e.target.value));

    const form = document.getElementById('client-report-form');
    form.addEventListener('submit', (e) => {
        const checked = form.querySelectorAll('.cr-cohort-cb:checked');
        if (!checked.length) {
            e.preventDefault();
            loadStrings().then(() => Notification.addNotification({
                message: strings.pickcohort,
                type: 'error'
            })).catch(Notification.exception);
        }
    });
};
