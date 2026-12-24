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
 * Teacher absences comfort: choosing the teacher of a new absence moves straight
 * to the dates and cover, and "Set every day to" fills each day's cover.
 *
 * Both forms work without this module, through their own buttons.
 *
 * @module     local_meetinghouse_hub/absences
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

const SELECTORS = {
    pickTeacher: 'form[data-region="mh-abs-pickteacher"]',
    setAll: 'select[data-region="mh-abs-setall"]',
    day: 'select[data-region="mh-abs-day"]',
};

export const init = () => {
    document.addEventListener('change', (e) => {
        const pick = e.target.closest(SELECTORS.pickTeacher);
        if (pick && e.target.name === 'userid' && e.target.value !== '') {
            pick.submit();
            return;
        }
        const all = e.target.closest(SELECTORS.setAll);
        if (!all || all.value === '') {
            return;
        }
        document.querySelectorAll(SELECTORS.day).forEach((sel) => {
            // A day keeps its choice when the teacher picked is not one it offers.
            if (sel.querySelector('option[value="' + all.value + '"]')) {
                sel.value = all.value;
            }
        });
    });
};
