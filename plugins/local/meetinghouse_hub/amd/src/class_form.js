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
 * Linked drop-downs of the class form on the classes page.
 *
 * A cohort narrows the courses, a course offers its groups, a campus its buildings
 * and a building its rooms, each list asked of the hub's ajax.php, which keeps
 * schools apart as the page does.
 *
 * @module     local_meetinghouse_hub/class_form
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

import Config from 'core/config';
import Notification from 'core/notification';
import {getStrings} from 'core/str';

const STRINGS = {
    selectcourse: 'selectcourse',
    selectcoursefirst: 'selectcoursefirst',
    selectgroup: 'selectgroup',
    selectcampus: 'selectcampus',
    selectbuilding: 'selectbuilding',
    loading: 'loadingdots',
};

const strings = {};

let ajaxUrl = '';

const only = (sel, text) => {
    sel.innerHTML = '';
    const o = document.createElement('option');
    o.value = '';
    o.textContent = text;
    sel.appendChild(o);
};

const fill = (sel, list, selectedId = 0) => {
    list.forEach((item) => {
        const o = document.createElement('option');
        o.value = item.id;
        o.textContent = item.name;
        if (selectedId && String(item.id) === String(selectedId)) {
            o.selected = true;
        }
        sel.appendChild(o);
    });
};

const fetchList = (params) => {
    const url = new URL(ajaxUrl);
    Object.keys(params).forEach((key) => url.searchParams.set(key, params[key]));
    url.searchParams.set('sesskey', Config.sesskey);
    return fetch(url.toString()).then((r) => r.json());
};

const loadBuildings = (campusId, buildingId = 0) => {
    const bSel = document.getElementById('sel-building');
    return fetchList({action: 'getbuildings', campusid: campusId}).then((list) => {
        only(bSel, '-');
        fill(bSel, list, buildingId);
        return list;
    });
};

const loadRooms = (buildingId, roomId = 0) => {
    const rSel = document.getElementById('sel-room');
    return fetchList({action: 'getrooms', buildingid: buildingId}).then((list) => {
        only(rSel, '-');
        fill(rSel, list, roomId);
        return list;
    });
};

/**
 * Wire the class form.
 *
 * @param {String} url The hub's ajax.php.
 * @param {Number} campusId On an edit, the class's campus, whose buildings and rooms load at once; 0 otherwise.
 * @param {Number} buildingId The class's building, selected once loaded.
 * @param {Number} roomId The class's room, selected once loaded.
 */
export const init = (url, campusId, buildingId, roomId) => {
    ajaxUrl = url;
    const keys = Object.keys(STRINGS);
    const ready = getStrings(keys.map((key) => ({key: STRINGS[key], component: 'local_meetinghouse_hub'})))
        .then((values) => {
            keys.forEach((key, i) => {
                strings[key] = values[i];
            });
            return strings;
        });

    const cohortSel = document.getElementById('sel-cohort');
    const courseSel = document.getElementById('sel-course');
    const groupSel = document.getElementById('sel-group');
    const campusSel = document.getElementById('sel-campus');
    const buildingSel = document.getElementById('sel-building');
    const roomSel = document.getElementById('sel-room');
    const allCourseOpts = courseSel.innerHTML;

    const loadCourses = (cohortId) => {
        only(courseSel, strings.loading);
        return fetchList({action: 'getcohortcourses', cohortid: cohortId}).then((list) => {
            only(courseSel, strings.selectcourse);
            fill(courseSel, list);
            only(groupSel, strings.selectcoursefirst);
            return list;
        });
    };

    const loadGroups = (courseId) => {
        only(groupSel, strings.loading);
        return fetchList({action: 'getgroups', courseid: courseId, cohortid: cohortSel.value || ''}).then((list) => {
            only(groupSel, strings.selectgroup);
            fill(groupSel, list);
            return list;
        });
    };

    cohortSel.addEventListener('change', () => {
        const cohortId = cohortSel.value;
        ready.then(() => {
            if (!cohortId) {
                courseSel.innerHTML = allCourseOpts;
                only(groupSel, strings.selectcoursefirst);
                return null;
            }
            return loadCourses(cohortId);
        }).catch(Notification.exception);
    });

    courseSel.addEventListener('change', () => {
        const courseId = courseSel.value;
        ready.then(() => {
            if (!courseId) {
                only(groupSel, strings.selectcoursefirst);
                return null;
            }
            return loadGroups(courseId);
        }).catch(Notification.exception);
    });

    campusSel.addEventListener('change', () => {
        const value = campusSel.value;
        ready.then(() => {
            if (!value) {
                only(buildingSel, strings.selectcampus);
                only(roomSel, strings.selectbuilding);
                return null;
            }
            only(buildingSel, strings.loading);
            only(roomSel, strings.selectbuilding);
            return loadBuildings(value);
        }).catch(Notification.exception);
    });

    buildingSel.addEventListener('change', () => {
        const value = buildingSel.value;
        ready.then(() => {
            if (!value) {
                only(roomSel, strings.selectbuilding);
                return null;
            }
            only(roomSel, strings.loading);
            return loadRooms(value);
        }).catch(Notification.exception);
    });

    if (campusId) {
        loadBuildings(campusId, buildingId).then(() => (buildingId ? loadRooms(buildingId, roomId) : null))
            .catch(Notification.exception);
    }
};
