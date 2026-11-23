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
 * Calendar events form: catch an end before the start without a round trip.
 *
 * The server checks the same and builds the timestamps itself.
 *
 * @module     block_meetinghouse_admin/calendar_events
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Notification from 'core/notification';
import {getString} from 'core/str';

export const init = () => {
    const f = document.querySelector('.pm-cal-form');
    if (!f) {
        return;
    }
    f.addEventListener('submit', (e) => {
        const sd = document.getElementById('startdate').value;
        const ed = document.getElementById('enddate').value;
        if (!sd || !ed) {
            return;
        }
        // Dates as YYYY-MM-DD compare correctly as text.
        if (ed < sd) {
            e.preventDefault();
            Notification.alert(getString('notice', 'core'), getString('cal_err_dates', 'block_meetinghouse_admin'))
                .catch(Notification.exception);
        }
    });
};
