<?php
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
 * Campus, buildings and rooms management.
 *
 * @package    local_meetinghouse_hub
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_login();
require_capability('local/meetinghouse_hub:manage', context_system::instance());

$action = optional_param('action', '', PARAM_ALPHANUMEXT);
$id = optional_param('id', 0, PARAM_INT);

$PAGE->set_url(new moodle_url('/local/meetinghouse_hub/locations.php'));
$PAGE->set_context(context_system::instance());
$PAGE->set_title(get_string('locations_title', 'local_meetinghouse_hub'));
$PAGE->set_heading(get_string('locations_title', 'local_meetinghouse_hub'));
$PAGE->set_pagelayout('admin');

// The stored floor value stays the English word, so rooms saved earlier keep matching; only the label is translated.
$floors = [
    'Ground' => get_string('floor_ground', 'local_meetinghouse_hub'),
    'First' => get_string('floor_first', 'local_meetinghouse_hub'),
    'Second' => get_string('floor_second', 'local_meetinghouse_hub'),
    'Third' => get_string('floor_third', 'local_meetinghouse_hub'),
];
$roomtypes = [
    'classroom' => get_string('roomtype_classroom', 'local_meetinghouse_hub'),
    'lab' => get_string('roomtype_lab', 'local_meetinghouse_hub'),
    'office' => get_string('roomtype_office', 'local_meetinghouse_hub'),
    'meeting' => get_string('roomtype_meeting', 'local_meetinghouse_hub'),
    'other' => get_string('roomtype_other', 'local_meetinghouse_hub'),
];

// Campuses carry the school that owns them and buildings and rooms follow
// their campus. A school member works on their own school's campuses and
// sees the shared ones (0) read only, so every action below resolves the
// row's campus on the server whatever the form offered.
$scope = \local_meetinghouse_hub\school_scope::for_user();
$noschool = !$scope->sees_all() && !$scope->tenant_ids();

// Refuses, with the reason, an action on a row the viewer may not change.
// Another school's id answers like one that does not exist.
$requireeditable = function (string $level, int $rowid) use ($scope, $PAGE): void {
    $owner = $scope->location_owner($level, $rowid);
    if ($owner === null || !$scope->can_see_owner($owner)) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    if (!$scope->can_edit_owner($owner)) {
        redirect($PAGE->url, $scope->shared_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
};

// The page itself prints the notice for a viewer in no school.
if ($action !== '' && $noschool) {
    redirect($PAGE->url);
}

// Campus actions.
if ($action === 'addcampus' && confirm_sesskey()) {
    $owner = $scope->new_owner(optional_param('tenantid', 0, PARAM_INT));
    if ($owner === null) {
        redirect(
            $PAGE->url,
            get_string('school_unknown', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $record = new stdClass();
    $record->name = required_param('campusname', PARAM_TEXT);
    $record->shortname = required_param('campusshort', PARAM_ALPHANUMEXT);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_campuses');
    $record->tenantid = $owner;
    $DB->insert_record('local_meetinghouse_hub_campuses', $record);
    redirect($PAGE->url, get_string('campus_added', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}
if ($action === 'deletecampus' && confirm_sesskey() && $id) {
    $requireeditable('campus', $id);
    if ($DB->count_records('local_meetinghouse_hub_buildings', ['campusid' => $id]) > 0) {
        redirect(
            $PAGE->url,
            get_string('campus_removebuildings', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($DB->record_exists('local_meetinghouse_hub_classes', ['campusid' => $id])) {
        redirect(
            $PAGE->url,
            get_string('location_campusinuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_campuses', ['id' => $id]);
    redirect($PAGE->url, get_string('campus_deleted', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}
// Moving a campus between schools, or making it shared, is the site
// admin's call alone: it moves every building and room under it at once.
if ($action === 'setcampusschool' && confirm_sesskey() && $id) {
    if (!$scope->sees_all() || !$DB->record_exists('local_meetinghouse_hub_campuses', ['id' => $id])) {
        redirect($PAGE->url, $scope->foreign_message(), null, \core\output\notification::NOTIFY_ERROR);
    }
    $owner = $scope->new_owner(required_param('tenantid', PARAM_INT));
    if ($owner === null) {
        redirect(
            $PAGE->url,
            get_string('school_unknown', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->set_field('local_meetinghouse_hub_campuses', 'tenantid', $owner, ['id' => $id]);
    redirect(
        $PAGE->url,
        get_string('school_saved', 'local_meetinghouse_hub'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Building actions.
if ($action === 'addbuilding' && confirm_sesskey()) {
    $record = new stdClass();
    $record->campusid = required_param('campusid', PARAM_INT);
    $requireeditable('campus', (int)$record->campusid);
    $record->name = required_param('buildingname', PARAM_TEXT);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_buildings', ['campusid' => $record->campusid]);
    $record->ismock = optional_param('ismock', 0, PARAM_INT) ? 1 : 0;
    $DB->insert_record('local_meetinghouse_hub_buildings', $record);
    redirect($PAGE->url, get_string('building_added', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}
if ($action === 'togglebuildingmock' && confirm_sesskey() && $id) {
    $requireeditable('building', $id);
    $bld = $DB->get_record('local_meetinghouse_hub_buildings', ['id' => $id], '*', MUST_EXIST);
    $bld->ismock = empty($bld->ismock) ? 1 : 0;
    $DB->update_record('local_meetinghouse_hub_buildings', $bld);
    $msg = get_string($bld->ismock ? 'building_markedmock' : 'building_unmarkedmock', 'local_meetinghouse_hub');
    redirect($PAGE->url, $msg, null, \core\output\notification::NOTIFY_SUCCESS);
}
if ($action === 'deletebuilding' && confirm_sesskey() && $id) {
    $requireeditable('building', $id);
    if ($DB->count_records('local_meetinghouse_hub_rooms', ['buildingid' => $id]) > 0) {
        redirect(
            $PAGE->url,
            get_string('building_removerooms', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    if ($DB->record_exists('local_meetinghouse_hub_classes', ['buildingid' => $id])) {
        redirect(
            $PAGE->url,
            get_string('location_buildinginuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_buildings', ['id' => $id]);
    redirect($PAGE->url, get_string('building_deleted', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// Room actions.
if ($action === 'addroom' && confirm_sesskey()) {
    $record = new stdClass();
    $record->buildingid = required_param('buildingid', PARAM_INT);
    $requireeditable('building', (int)$record->buildingid);
    $record->name = required_param('roomname', PARAM_TEXT);
    $record->floor = optional_param('roomfloor', '', PARAM_TEXT);
    $record->capacity = optional_param('roomcapacity', null, PARAM_INT);
    $record->roomtype = optional_param('roomtype', 'classroom', PARAM_ALPHA);
    $record->sortorder = $DB->count_records('local_meetinghouse_hub_rooms', ['buildingid' => $record->buildingid]);
    $DB->insert_record('local_meetinghouse_hub_rooms', $record);
    redirect($PAGE->url, get_string('room_added', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}
if ($action === 'deleteroom' && confirm_sesskey() && $id) {
    $requireeditable('room', $id);
    if ($DB->record_exists('local_meetinghouse_hub_classes', ['roomid' => $id])) {
        redirect(
            $PAGE->url,
            get_string('location_roominuse', 'local_meetinghouse_hub'),
            null,
            \core\output\notification::NOTIFY_ERROR
        );
    }
    $DB->delete_records('local_meetinghouse_hub_rooms', ['id' => $id]);
    redirect($PAGE->url, get_string('room_deleted', 'local_meetinghouse_hub'), null, \core\output\notification::NOTIFY_SUCCESS);
}

if ($noschool) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification($scope->noschool_message(), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Only the campuses the viewer may see, and what hangs off them, so the
// totals line counts what is shown.
$campuses = $scope->campuses();
$allbuildings = [];
$allrooms = [];
if ($campuses) {
    [$cinsql, $cparams] = $DB->get_in_or_equal(array_keys($campuses), SQL_PARAMS_NAMED, 'lcamp');
    $allbuildings = $DB->get_records_select(
        'local_meetinghouse_hub_buildings',
        "campusid $cinsql",
        $cparams,
        'campusid ASC, sortorder ASC'
    );
}
if ($allbuildings) {
    [$binsql, $bparams] = $DB->get_in_or_equal(array_keys($allbuildings), SQL_PARAMS_NAMED, 'lbld');
    $allrooms = $DB->get_records_select(
        'local_meetinghouse_hub_rooms',
        "buildingid $binsql",
        $bparams,
        'buildingid ASC, sortorder ASC'
    );
}
$schooloptions = $scope->school_options();

$buildingsbycampus = [];
foreach ($allbuildings as $b) {
    $buildingsbycampus[$b->campusid][] = $b;
}
$roomsbybuilding = [];
foreach ($allrooms as $r) {
    $roomsbybuilding[$r->buildingid][] = $r;
}

echo $OUTPUT->header();

// Add campus form.
echo '<h3>' . get_string('campus_add', 'local_meetinghouse_hub') . '</h3>';
echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mb-4">';
echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
echo '<input type="hidden" name="action" value="addcampus">';
echo '<div class="row g-2 align-items-end">';
echo '<div class="col-auto"><label class="form-label">' . get_string('name') . '</label>';
echo '<input type="text" name="campusname" class="form-control" placeholder="'
    . s(get_string('campus_nameexample', 'local_meetinghouse_hub')) . '" required></div>';
echo '<div class="col-auto"><label class="form-label">' . get_string('shortname', 'local_meetinghouse_hub') . '</label>';
echo '<input type="text" name="campusshort" class="form-control" placeholder="'
    . s(get_string('campus_shortexample', 'local_meetinghouse_hub')) . '" required></div>';
// A member of one school has no choice to make: the campus is theirs.
if (count($schooloptions) > 1) {
    echo '<div class="col-auto"><label class="form-label">' . get_string('school', 'local_meetinghouse_hub') . '</label>';
    echo '<select name="tenantid" class="form-select">';
    foreach ($schooloptions as $sid => $sname) {
        echo '<option value="' . (int)$sid . '">' . s($sname) . '</option>';
    }
    echo '</select></div>';
}
echo '<div class="col-auto"><button type="submit" class="btn btn-primary">'
    . get_string('campus_add', 'local_meetinghouse_hub') . '</button></div>';
echo '</div></form>';

if (empty($campuses)) {
    echo $OUTPUT->notification(get_string('campus_none', 'local_meetinghouse_hub'), 'info');
} else {
    foreach ($campuses as $campus) {
        $buildings = $buildingsbycampus[$campus->id] ?? [];
        $owner = (int)$campus->tenantid;
        $canedit = $scope->can_edit_owner($owner);

        echo '<div class="card mb-4">';
        echo '<div class="card-header d-flex justify-content-between align-items-center">';
        $ownerbadge = '';
        if ($schooloptions) {
            $ownerbadge = ' <span class="badge ' . ($owner ? 'bg-info text-dark' : 'bg-secondary') . '">'
                . s($scope->owner_label($owner)) . '</span>';
        }
        echo '<h4 class="mb-0">' . format_string($campus->name)
            . ' <small class="text-muted">(' . s($campus->shortname) . ')</small>'
            . $ownerbadge . '</h4>';
        echo '<div class="d-flex align-items-center gap-2">';
        if ($scope->sees_all() && $schooloptions) {
            echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="d-flex gap-1 align-items-center">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="setcampusschool">';
            echo '<input type="hidden" name="id" value="' . (int)$campus->id . '">';
            echo '<label class="visually-hidden" for="campusschool' . (int)$campus->id . '">'
                . get_string('school', 'local_meetinghouse_hub') . '</label>';
            echo '<select name="tenantid" id="campusschool' . (int)$campus->id
                . '" class="form-select form-select-sm" style="width:auto">';
            foreach ($schooloptions as $sid => $sname) {
                $sel = ((int)$sid === $owner) ? ' selected' : '';
                echo '<option value="' . (int)$sid . '"' . $sel . '>' . s($sname) . '</option>';
            }
            echo '</select>';
            echo '<button type="submit" class="btn btn-sm btn-outline-primary">'
                . get_string('school_save', 'local_meetinghouse_hub') . '</button>';
            echo '</form>';
        }
        if ($canedit) {
            $delurl = new moodle_url($PAGE->url, ['action' => 'deletecampus', 'id' => $campus->id, 'sesskey' => sesskey()]);
            echo '<a href="' . $delurl->out() . '" class="btn btn-sm btn-outline-danger"'
                . \local_meetinghouse_core\confirm_modal::html(get_string('campus_deleteconfirm', 'local_meetinghouse_hub'))
                . '>' . get_string('campus_delete', 'local_meetinghouse_hub') . '</a>';
        }
        echo '</div>';
        echo '</div>';
        echo '<div class="card-body">';
        if (!$canedit) {
            echo '<p class="text-muted small">' . get_string('school_sharedhelp', 'local_meetinghouse_hub') . '</p>';
        }

        foreach ($buildings as $b) {
            $rooms = $roomsbybuilding[$b->id] ?? [];
            $roomcount = count($rooms);

            echo '<div class="border rounded p-3 mb-3">';
            echo '<div class="d-flex justify-content-between align-items-center mb-2">';
            $mockbadge = !empty($b->ismock)
                ? ' <span class="badge bg-dark">' . get_string('mock', 'local_meetinghouse_hub') . '</span>' : '';
            echo '<h5 class="mb-0">' . get_string('building_heading', 'local_meetinghouse_hub', format_string($b->name))
                . $mockbadge
                . ' <span class="badge bg-secondary">' . get_string('roomscount', 'local_meetinghouse_hub', $roomcount)
                . '</span></h5>';
            $togurl = new moodle_url(
                $PAGE->url,
                ['action' => 'togglebuildingmock', 'id' => $b->id, 'sesskey' => sesskey()]
            );
            $togtext = get_string(!empty($b->ismock) ? 'building_unmarkmock' : 'building_markmock', 'local_meetinghouse_hub');
            echo '<div>';
            if ($canedit) {
                echo '<a href="' . $togurl->out() . '" class="btn btn-sm btn-outline-secondary me-1">'
                    . $togtext . '</a>';
                $delurl = new moodle_url(
                    $PAGE->url,
                    ['action' => 'deletebuilding', 'id' => $b->id, 'sesskey' => sesskey()]
                );
                echo '<a href="' . $delurl->out() . '" class="btn btn-sm btn-outline-danger"'
                    . \local_meetinghouse_core\confirm_modal::html(get_string('building_deleteconfirm', 'local_meetinghouse_hub'))
                    . '>' . get_string('delete') . '</a>';
            }
            echo '</div>';
            echo '</div>';

            // Rooms table.
            if (!empty($rooms)) {
                echo '<table class="table table-sm table-striped mb-2">';
                echo '<thead><tr><th>' . get_string('room', 'local_meetinghouse_hub') . '</th><th>'
                    . get_string('floor', 'local_meetinghouse_hub') . '</th><th>'
                    . get_string('type', 'local_meetinghouse_hub') . '</th><th>'
                    . get_string('capacity', 'local_meetinghouse_hub') . '</th><th></th></tr></thead><tbody>';
                foreach ($rooms as $rm) {
                    echo '<tr>';
                    echo '<td>' . format_string($rm->name) . '</td>';
                    echo '<td>' . s($rm->floor ? ($floors[$rm->floor] ?? $rm->floor) : '-') . '</td>';
                    echo '<td>' . s($roomtypes[$rm->roomtype] ?? $rm->roomtype) . '</td>';
                    echo '<td>' . ((int) $rm->capacity ?: '-') . '</td>';
                    echo '<td>';
                    if ($canedit) {
                        $delurl = new moodle_url($PAGE->url, ['action' => 'deleteroom', 'id' => $rm->id, 'sesskey' => sesskey()]);
                        echo '<a href="' . $delurl->out() . '" class="btn btn-sm btn-outline-danger"'
                            . \local_meetinghouse_core\confirm_modal::html(
                                get_string('room_deleteconfirm', 'local_meetinghouse_hub')
                            )
                            . '>' . get_string('delete') . '</a>';
                    }
                    echo '</td></tr>';
                }
                echo '</tbody></table>';
            }

            // Add room form.
            if ($canedit) {
                echo '<form method="post" action="' . $PAGE->url->out(false) . '">';
                echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
                echo '<input type="hidden" name="action" value="addroom">';
                echo '<input type="hidden" name="buildingid" value="' . (int) $b->id . '">';
                echo '<div class="row g-2 align-items-end">';
                echo '<div class="col-auto"><label class="form-label small">'
                    . get_string('room', 'local_meetinghouse_hub') . '</label>';
                echo '<input type="text" name="roomname" class="form-control form-control-sm" placeholder="'
                    . s(get_string('room_nameexample', 'local_meetinghouse_hub')) . '" required style="width:100px"></div>';
                echo '<div class="col-auto"><label class="form-label small">'
                    . get_string('floor', 'local_meetinghouse_hub') . '</label>';
                echo '<select name="roomfloor" class="form-select form-select-sm" style="width:auto">';
                echo '<option value="">-</option>';
                foreach ($floors as $fv => $fl) {
                    echo '<option value="' . s($fv) . '">' . s($fl) . '</option>';
                }
                echo '</select></div>';
                echo '<div class="col-auto"><label class="form-label small">'
                    . get_string('type', 'local_meetinghouse_hub') . '</label>';
                echo '<select name="roomtype" class="form-select form-select-sm" style="width:auto">';
                foreach ($roomtypes as $rv => $rl) {
                    echo '<option value="' . s($rv) . '">' . s($rl) . '</option>';
                }
                echo '</select></div>';
                echo '<div class="col-auto"><label class="form-label small">'
                    . get_string('capacity', 'local_meetinghouse_hub') . '</label>';
                echo '<input type="number" name="roomcapacity" class="form-control form-control-sm" placeholder="'
                    . s(get_string('capacity_example', 'local_meetinghouse_hub')) . '" style="width:80px"></div>';
                echo '<div class="col-auto"><button type="submit" class="btn btn-sm btn-secondary">'
                    . get_string('room_add', 'local_meetinghouse_hub') . '</button></div>';
                echo '</div></form>';
            }

            echo '</div>';
        }

        // Add building form.
        if (empty($buildings)) {
            echo '<p class="text-muted">' . get_string('building_none', 'local_meetinghouse_hub') . '</p>';
        }
        if ($canedit) {
            echo '<form method="post" action="' . $PAGE->url->out(false) . '" class="mt-2">';
            echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
            echo '<input type="hidden" name="action" value="addbuilding">';
            echo '<input type="hidden" name="campusid" value="' . (int) $campus->id . '">';
            echo '<div class="row g-2 align-items-end">';
            echo '<div class="col-auto"><label class="form-label">'
                . get_string('building_name', 'local_meetinghouse_hub') . '</label>';
            echo '<input type="text" name="buildingname" class="form-control form-control-sm" placeholder="'
                . s(get_string('building_nameexample', 'local_meetinghouse_hub')) . '" required></div>';
            echo '<div class="col-auto"><button type="submit" class="btn btn-sm btn-secondary">'
                . get_string('building_add', 'local_meetinghouse_hub') . '</button></div>';
            echo '</div></form>';
        }

        echo '</div></div>';
    }
}

// Summary.
$totalrooms = count($allrooms);
$totalbuildings = count($allbuildings);
echo '<p class="mt-3 text-muted small">' . get_string(
    'locations_summary',
    'local_meetinghouse_hub',
    (object) ['campuses' => count($campuses), 'buildings' => $totalbuildings, 'rooms' => $totalrooms]
) . '</p>';

echo $OUTPUT->footer();
