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
 * Teaching schedule page.
 *
 * The department filter narrows the teacher list, the time slots offered are those
 * of the shift the picked class runs in, and a teacher card's bulk delete asks
 * first, naming how many entries are ticked.
 *
 * @module     local_meetinghouse_hub/schedule
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

const initDeptFilter = () => {
    const dept = document.getElementById('dept-filter');
    const teacher = document.getElementById('sel-teacher');
    if (!dept || !teacher) {
        return;
    }
    dept.addEventListener('change', () => {
        teacher.querySelectorAll('option[data-dept]').forEach((o) => {
            o.style.display = (!dept.value || o.dataset.dept === dept.value) ? '' : 'none';
        });
        teacher.value = '';
    });
};

const initTimeslots = () => {
    const classSel = document.querySelector('select[name=classid]');
    const tsSel = document.getElementById('sel-timeslot');
    if (!classSel || !tsSel) {
        return;
    }
    const update = () => {
        const opt = classSel.options[classSel.selectedIndex];
        const shiftid = (opt && opt.dataset.shiftid) ? opt.dataset.shiftid : '';
        tsSel.querySelectorAll('option[data-shiftid]').forEach((o) => {
            const show = o.dataset.shiftid === shiftid;
            o.style.display = show ? '' : 'none';
            if (!show && o.selected) {
                tsSel.value = '';
            }
        });
    };
    classSel.addEventListener('change', update);
    update();
};

const onBulkDelete = (e) => {
    const button = e.target.closest('[data-mh-bulkdelete]');
    if (!button) {
        return;
    }
    const form = button.closest('form');
    e.preventDefault();
    if (!form) {
        return;
    }
    const count = form.querySelectorAll('.mh-delid:checked').length;
    if (count === 0) {
        Notification.alert(getString('notice', 'core'), getString('sched_selectone', 'local_meetinghouse_hub'))
            .catch(Notification.exception);
        return;
    }
    Notification.saveCancelPromise(
        getString('confirm', 'core'),
        getString('sched_bulkconfirm', 'local_meetinghouse_hub', count),
        getString('yes', 'core'),
        {triggerElement: button}
    ).then(() => {
        form.submit();
        return null;
    }).catch(() => null);
};

export const init = () => {
    initDeptFilter();
    initTimeslots();
    document.addEventListener('click', onBulkDelete);
};
