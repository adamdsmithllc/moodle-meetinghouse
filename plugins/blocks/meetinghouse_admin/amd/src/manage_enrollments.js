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
 * Manage enrollments: select-all boxes and the status forms.
 *
 * The status checkboxes sit in the table, outside the two small forms that set
 * students former or current, so a button copies the ticked ids into its own
 * form's hidden field before it submits (data-mh-collect names that field).
 *
 * @module     block_meetinghouse_admin/manage_enrollments
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

const linkSelectAll = (boxId, selector) => {
    const box = document.getElementById(boxId);
    if (!box) {
        return;
    }
    box.addEventListener('change', () => {
        document.querySelectorAll(selector).forEach((cb) => {
            cb.checked = box.checked;
        });
    });
};

const onCollect = (e) => {
    const button = e.target.closest('[data-mh-collect]');
    if (!button) {
        return;
    }
    const vals = [];
    document.querySelectorAll('.status-check:checked').forEach((cb) => vals.push(cb.value));
    if (vals.length === 0) {
        e.preventDefault();
        Notification.alert(getString('notice', 'core'), getString('no_users_selected', 'block_meetinghouse_admin'))
            .catch(Notification.exception);
        return;
    }
    document.getElementById(button.dataset.mhCollect).value = vals.join(',');
};

export const init = () => {
    linkSelectAll('select-all-roles', "input[name='enrolids[]']");
    linkSelectAll('select-all-status', '.status-check');
    document.addEventListener('click', onCollect);
};
