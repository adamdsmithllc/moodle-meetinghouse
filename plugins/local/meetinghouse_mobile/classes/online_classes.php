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

namespace local_meetinghouse_mobile;

/**
 * Online class sessions, meeting rooms and the class page.
 *
 * A class is a hub class (local_meetinghouse_hub_classes) and its sessions are its
 * register's periods (mhattendance_sessions) on the register's days. The
 * teacher of a session is the person whose schedule row covers that day
 * and timeslot, or who covers for them that day; a student is a current
 * member of the class group. That is the same anchor the register and
 * My schedule use, so the app never offers a class the web does not.
 *
 * Teachers are held to their school (hub school_scope), so staff removed
 * from a school lose its classes even while a schedule row remains.
 * Students are not school members; their own group membership is the gate.
 *
 * Session ids: classid * 100000 + day of year * 100 + session number. The
 * class is recoverable from any id, and ids are unique across the nine-day
 * window the list covers. Values pass 2^31 once class ids pass 21474, so
 * the app should hold them as 64-bit integers.
 *
 * @package    local_meetinghouse_mobile
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class online_classes {
    /** @var int Multiplier that puts the class id above the day and session parts. */
    private const ID_CLASS = 100000;

    /** @var int Multiplier that puts the day of year above the session number. */
    private const ID_DAY = 100;

    /** @var int The contract's join window opens this long before a session starts. */
    public const JOIN_EARLY = 15 * MINSECS;

    /** @var string Plugin component. */
    private const C = 'local_meetinghouse_mobile';

    /**
     * Whether online classes are offered at all: a meeting server is set.
     *
     * @return bool
     */
    public static function enabled(): bool {
        return trim((string) get_config(self::C, 'meetingbaseurl')) !== '';
    }

    /**
     * The site's room salt, made once. Room names derive from it so they
     * cannot be guessed from a class id, and it is not the meeting secret so
     * rotating that secret does not move every class to a new room.
     */
    public static function room_salt(): string {
        $salt = (string) get_config(self::C, 'roomsalt');
        if ($salt === '') {
            $salt = random_string(48);
            set_config('roomsalt', $salt, self::C);
        }
        return $salt;
    }

    /**
     * One room per class, so every period and day of a class meets in the same place.
     *
     * @param int $classid Hub class id
     * @return string
     */
    public static function room_name(int $classid): string {
        return 'mh-' . substr(hash_hmac('sha256', 'class:' . $classid, self::room_salt()), 0, 24);
    }

    /**
     * The hub class id a session id was built from.
     *
     * @param int $sessionid Session id in the contract's form
     * @return int
     */
    public static function class_from_session_id(int $sessionid): int {
        return intdiv(max(0, $sessionid), self::ID_CLASS);
    }

    /**
     * The caller's sessions from yesterday through the next seven days, by start time.
     *
     * @param \stdClass $user
     * @param int $now
     * @return array[] In the contract's session shape
     */
    public static function sessions_for_user(\stdClass $user, int $now): array {
        global $DB, $CFG;

        if (!self::enabled() || !self::hub_ready()) {
            return [];
        }
        require_once($CFG->dirroot . '/mod/mhattendance/lib.php');

        $userid = (int) $user->id;
        $tz = \core_date::get_server_timezone_object();
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0);
        $days = [];
        for ($i = -1; $i <= 7; $i++) {
            $days[] = $today->modify(($i >= 0 ? '+' : '') . $i . ' day');
        }
        $windowstart = $days[0]->getTimestamp();
        $windowend = end($days)->getTimestamp() + DAYSECS - 1;

        $teaching = self::teacher_slots($userid, $userid, $windowstart, $windowend);

        // Coverage moves a teacher's slots for one day to whoever covers them.
        $coveredfor = [];
        $coveredaway = [];
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_coverage')) {
            $rows = $DB->get_records_select(
                'local_meetinghouse_hub_coverage',
                '(coveredby = :u1 OR requesterid = :u2) AND coveragedate >= :s AND coveragedate <= :e',
                ['u1' => $userid, 'u2' => $userid, 's' => $windowstart - DAYSECS, 'e' => $windowend + DAYSECS]
            );
            foreach ($rows as $cov) {
                // Stored as a midnight in the assigner's zone; noon of that day names the same date here.
                $daykey = self::day_key((int) $cov->coveragedate + 12 * HOURSECS, $tz);
                if ((int) $cov->requesterid === $userid) {
                    $coveredaway[$daykey] = true;
                }
                if ((int) $cov->coveredby === $userid && (int) $cov->requesterid !== $userid) {
                    foreach (self::teacher_slots((int) $cov->requesterid, $userid, $windowstart, $windowend) as $cid => $slots) {
                        foreach ($slots as $slot) {
                            $coveredfor[$cid][$daykey][] = $slot;
                        }
                    }
                }
            }
        }

        $studentclasses = self::student_class_ids($userid, array_keys($teaching));
        $classids = array_unique(array_merge(array_keys($teaching), array_keys($coveredfor), $studentclasses));
        if (!$classids) {
            return [];
        }

        [$insql, $params] = $DB->get_in_or_equal($classids, SQL_PARAMS_NAMED, 'cl');
        $classes = $DB->get_records_sql(
            "SELECT cl.id, cl.courseid, cl.groupid, cl.shiftid, cl.attendanceid, cl.startdate, cl.enddate,
                    c.fullname AS coursename, g.name AS groupname
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {course} c ON c.id = cl.courseid
               JOIN {groups} g ON g.id = cl.groupid
              WHERE cl.id $insql AND cl.status = 'active'",
            $params
        );

        $displayname = dashboards::text(fullname($user));
        $base = rtrim(trim((string) get_config(self::C, 'meetingbaseurl')), '/');
        $out = [];
        foreach ($classes as $cl) {
            $register = $cl->attendanceid ? $DB->get_record('mhattendance', ['id' => $cl->attendanceid]) : null;
            if ($register && \mod_mhattendance\shared_register::is_shared((int) $register->id)) {
                // On a program's shared register each day asks for the class; its own register holds the days before.
                $register = $DB->get_record(
                    'mhattendance',
                    ['course' => $cl->courseid, 'groupid' => $cl->groupid],
                    '*',
                    IGNORE_MULTIPLE
                ) ?: (object) ['id' => 0, 'course' => $cl->courseid, 'groupid' => $cl->groupid, 'days_of_week' => '',
                    'startdate' => 1, 'enddate' => 1];
            }
            if (!$register) {
                continue;
            }
            $ownsessions = \mod_mhattendance\api::get_sessions((int) $register->id);
            $slotnames = $DB->get_records_menu(
                'local_meetinghouse_hub_timeslots',
                ['shiftid' => $cl->shiftid],
                'sortorder ASC',
                'starttime, name'
            );
            $activedays = array_map('intval', explode(',', (string) $register->days_of_week));
            $holidays = mhattendance_get_holiday_set(
                $windowstart,
                $windowend,
                (int) $register->course,
                (int) $register->groupid
            );
            $classname = dashboards::fmt($cl->coursename) . ', ' . dashboards::fmt($cl->groupname);
            [$bookurl] = self::class_page($cl);
            $isstudent = in_array((int) $cl->id, $studentclasses, true);

            foreach ($days as $day) {
                $daystart = $day->getTimestamp();
                $daykey = $day->format('Y-m-d');
                $place = \mod_mhattendance\shared_register::place((int) $cl->groupid, $daystart);
                if ($place) {
                    $info = \mod_mhattendance\shared_register::day_of_class($place->instanceid, $place->groupid, $daystart);
                    $sessions = $info->active && !$info->holiday
                        ? \mod_mhattendance\shared_register::sessions($place->row) : [];
                } else if (
                    !in_array((int) $day->format('w'), $activedays, true)
                        || !self::within($daykey, (int) $register->startdate, (int) $register->enddate, $tz)
                        || isset($holidays[usergetmidnight($daystart + 12 * HOURSECS)])
                ) {
                    continue;
                } else {
                    $sessions = $ownsessions;
                }
                if (!self::within($daykey, (int) $cl->startdate, (int) $cl->enddate, $tz)) {
                    continue;
                }
                foreach ($sessions as $sess) {
                    $role = null;
                    if (
                        !isset($coveredaway[$daykey])
                            && self::slot_matches($teaching[(int) $cl->id] ?? [], $day, $sess->starttime, true)
                    ) {
                        $role = 'teacher';
                    } else if (self::slot_matches($coveredfor[(int) $cl->id][$daykey] ?? [], $day, $sess->starttime, true)) {
                        $role = 'teacher';
                    } else if ($isstudent) {
                        $role = 'student';
                    }
                    if ($role === null) {
                        continue;
                    }
                    $starts = self::at($day, (string) $sess->starttime);
                    $ends = self::at($day, (string) $sess->endtime);
                    if ($starts === null || $ends === null || $ends <= $starts) {
                        continue;
                    }
                    $room = self::room_name((int) $cl->id);
                    $canjoin = $now >= $starts - self::JOIN_EARLY && $now <= $ends;
                    // Signed only once the session can be joined: a token handed out days
                    // ahead would still open the room after its holder left the class.
                    $token = $canjoin ? self::join_token($room, $displayname, $role === 'teacher', $starts, $ends) : '';
                    $out[] = [
                        'id' => (int) $cl->id * self::ID_CLASS + (int) $day->format('z') * self::ID_DAY
                            + (int) $sess->sessionnumber,
                        'classname' => $classname,
                        'title' => dashboards::text($slotnames[$sess->starttime]
                            ?? get_string('sessiontitle', self::C, (int) $sess->sessionnumber)),
                        'starts' => $starts,
                        'ends' => $ends,
                        'role' => $role,
                        'joinurl' => $base . '/' . $room . ($token !== '' ? '?jwt=' . $token : ''),
                        'displayname' => $displayname,
                        'bookurl' => $bookurl,
                        'canjoin' => $canjoin,
                    ];
                }
            }
        }
        usort($out, static fn($a, $b) => [$a['starts'], $a['classname']] <=> [$b['starts'], $b['classname']]);
        return $out;
    }

    /**
     * The caller's role in a class right now: 'teacher', 'student' or null.
     * Teacher means a schedule row in force today, or covering today for
     * someone who has one, inside the caller's school.
     *
     * @param int $userid
     * @param int $classid Hub class id
     * @param int $now
     * @return string|null
     */
    public static function role_in_class(int $userid, int $classid, int $now): ?string {
        global $DB;

        if ($classid <= 0 || !self::hub_ready()) {
            return null;
        }
        $class = $DB->get_record('local_meetinghouse_hub_classes', ['id' => $classid, 'status' => 'active']);
        if (!$class) {
            return null;
        }
        // The schedule's days are the site's: read today as the server has it, so a
        // teacher whose own timezone is behind keeps the class through its last day.
        $midnight = \local_meetinghouse_core\schedule_day::midnight($now);
        if (self::teacher_slots($userid, $userid, $midnight, $now, $classid)) {
            return 'teacher';
        }
        if ($DB->get_manager()->table_exists('local_meetinghouse_hub_coverage')) {
            $requesters = $DB->get_fieldset_select(
                'local_meetinghouse_hub_coverage',
                'requesterid',
                'coveredby = :u AND coveragedate >= :s AND coveragedate < :e',
                ['u' => $userid, 's' => $midnight - 12 * HOURSECS, 'e' => $midnight + DAYSECS]
            );
            // Coverage hands over only the slots the requester has on this weekday.
            $dow = (int) \local_meetinghouse_core\schedule_day::format($now, '%w', false);
            foreach (array_unique($requesters) as $rid) {
                if ((int) $rid === $userid) {
                    continue;
                }
                foreach (self::teacher_slots((int) $rid, $userid, $midnight, $now, $classid)[$classid] ?? [] as $slot) {
                    if ((int) $slot->dayofweek === $dow) {
                        return 'teacher';
                    }
                }
            }
        }
        if (in_array($classid, self::student_class_ids($userid, []), true)) {
            return 'student';
        }
        return null;
    }

    /**
     * The page a class follows: what its teacher last set, else its course page.
     *
     * @param \stdClass $class Hub class with id and courseid
     * @return array [string url, int changed]
     */
    public static function class_page(\stdClass $class): array {
        global $DB;
        $row = $DB->get_record('local_meetinghouse_mobile_classpage', ['classid' => $class->id]);
        if ($row) {
            return [(string) $row->url, (int) $row->changed];
        }
        return [(new \moodle_url('/course/view.php', ['id' => $class->courseid]))->out(false), 0];
    }

    /**
     * Store the page a class is sent to, with who sent it and when.
     *
     * @param int $classid Hub class id
     * @param string $url
     * @param int $userid Sender
     * @param int $now
     * @return void
     */
    public static function set_class_page(int $classid, string $url, int $userid, int $now): void {
        global $DB;
        $row = $DB->get_record('local_meetinghouse_mobile_classpage', ['classid' => $classid]);
        if ($row) {
            $row->url = $url;
            $row->changed = $now;
            $row->changedby = $userid;
            $DB->update_record('local_meetinghouse_mobile_classpage', $row);
        } else {
            try {
                $DB->insert_record('local_meetinghouse_mobile_classpage', (object) [
                    'classid' => $classid, 'url' => $url, 'changed' => $now, 'changedby' => $userid]);
            } catch (\dml_write_exception $e) {
                // Two teachers sent the first page at once; the unique classid let one insert
                // win, so this push becomes an update of that row.
                $row = $DB->get_record('local_meetinghouse_mobile_classpage', ['classid' => $classid], '*', MUST_EXIST);
                $row->url = $url;
                $row->changed = $now;
                $row->changedby = $userid;
                $DB->update_record('local_meetinghouse_mobile_classpage', $row);
            }
        }
    }

    /**
     * The URL when it is a page on this site the class may be sent to, else null.
     * Sign-in, sign-out and app hand-off pages are refused: an autologin link a
     * teacher's app opened would sign every student in as that teacher, and a
     * tokenpluginfile.php address carries the sender's own file key.
     *
     * @param string $url
     * @return string|null
     */
    public static function site_url(string $url): ?string {
        global $CFG;
        $url = trim($url);
        if ($url === '' || \core_text::strlen($url) > 1333 || clean_param($url, PARAM_URL) !== $url) {
            return null;
        }
        $root = rtrim($CFG->wwwroot, '/');
        if ($url !== $root && strpos($url, $root . '/') !== 0 && strpos($url, $root . '?') !== 0) {
            return null;
        }
        $rootpath = (string) parse_url($root, PHP_URL_PATH);
        $path = substr((string) parse_url($url, PHP_URL_PATH), strlen($rootpath));
        // Browsers and web servers normalize dot segments, doubled slashes and
        // percent escapes, so any of them could walk past the refused prefixes.
        if (preg_match('~(^|/)\.{1,2}(/|$)|//|%|\\\\~', $path)) {
            return null;
        }
        $lower = strtolower($path);
        foreach (['/admin/tool/mobile', '/login', '/webservice', '/auth', '/tokenpluginfile.php'] as $refused) {
            // The bare folder counts too: the web server redirects /login to /login/.
            $rest = substr($lower, strlen($refused));
            if (strpos($lower, $refused) === 0 && ($rest === '' || $rest[0] === '/')) {
                return null;
            }
        }
        return $url;
    }

    /**
     * A signed join token in Jitsi's HS256 format, or '' when the site has
     * no app id and secret. Bounded to the join window so a token handed
     * out for next week's class does not open the room today.
     *
     * @param string $room
     * @param string $displayname
     * @param bool $moderator
     * @param int $starts Session start
     * @param int $ends Session end
     * @return string
     */
    public static function join_token(string $room, string $displayname, bool $moderator, int $starts, int $ends): string {
        $appid = trim((string) get_config(self::C, 'meetingappid'));
        $secret = (string) get_config(self::C, 'meetingsecret');
        if ($appid === '' || $secret === '') {
            return '';
        }
        $host = (string) parse_url((string) get_config(self::C, 'meetingbaseurl'), PHP_URL_HOST);
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $payload = [
            'aud' => $appid,
            'iss' => $appid,
            'sub' => $host,
            'room' => $room,
            'nbf' => $starts - self::JOIN_EARLY,
            'exp' => $ends,
            // Jitsi's own token_affiliation module reads the moderator claim here, not at the top level.
            'context' => ['user' => ['name' => $displayname, 'moderator' => $moderator]],
            'moderator' => $moderator,
        ];
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
        $signing = self::b64url(json_encode($header, $flags)) . '.' . self::b64url(json_encode($payload, $flags));
        return $signing . '.' . self::b64url(hash_hmac('sha256', $signing, $secret, true));
    }

    /**
     * Base64url without padding, as JWT uses.
     *
     * @param string $raw
     * @return string
     */
    private static function b64url(string $raw): string {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * Whether the hub and register tables this class reads are installed.
     *
     * @return bool
     */
    private static function hub_ready(): bool {
        global $DB;
        $dbman = $DB->get_manager();
        return $dbman->table_exists('local_meetinghouse_hub_classes') && $dbman->table_exists('local_meetinghouse_hub_schedule')
            && $dbman->table_exists('mhattendance');
    }

    /**
     * A teacher's schedule rows in force somewhere in [$from, $to], by class,
     * held to the viewer's school.
     *
     * @param int $teacherid Whose schedule
     * @param int $viewerid Whose school bounds it (the covering teacher's when covering)
     * @param int $from
     * @param int $to
     * @param int $classid Limit to one class, or 0
     * @return array classid => rows with dayofweek, effectivefrom, effectiveto, slotstart
     */
    private static function teacher_slots(int $teacherid, int $viewerid, int $from, int $to, int $classid = 0): array {
        global $DB;
        [$scopesql, $params] = \local_meetinghouse_hub\school_scope::for_user($viewerid)->class_sql('cl.groupid', 'mts');
        $params += ['uid' => $teacherid, 'wend' => $to, 'wstart' => $from];
        $classsql = '';
        if ($classid > 0) {
            $classsql = ' AND cl.id = :classid';
            $params['classid'] = $classid;
        }
        $rows = $DB->get_records_sql(
            "SELECT sc.id, sc.classid, sc.dayofweek, sc.effectivefrom, sc.effectiveto, ts.starttime AS slotstart
               FROM {local_meetinghouse_hub_schedule} sc
               JOIN {local_meetinghouse_hub_classes} cl ON cl.id = sc.classid
          LEFT JOIN {local_meetinghouse_hub_timeslots} ts ON ts.id = sc.timeslotid
              WHERE sc.userid = :uid AND cl.status = 'active'
                AND sc.effectivefrom <= :wend
                AND (sc.effectiveto IS NULL OR sc.effectiveto = 0 OR sc.effectiveto >= :wstart)
                AND $scopesql $classsql",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->classid][] = $r;
        }
        return $out;
    }

    /**
     * Whether a schedule row puts its teacher on this day and period. A row
     * with no timeslot covers the whole day, as on My schedule.
     *
     * @param array $slots Schedule rows
     * @param \DateTimeImmutable $day
     * @param string $starttime
     * @param bool $checkday Whether the row's weekday must match the day
     * @return bool
     */
    private static function slot_matches(array $slots, \DateTimeImmutable $day, string $starttime, bool $checkday): bool {
        $daystart = $day->getTimestamp();
        $dow = (int) $day->format('w');
        foreach ($slots as $s) {
            if ($checkday && (int) $s->dayofweek !== $dow) {
                continue;
            }
            if ((int) $s->effectivefrom > $daystart + DAYSECS - 1) {
                continue;
            }
            if (!empty($s->effectiveto) && (int) $s->effectiveto < $daystart) {
                continue;
            }
            if ($s->slotstart === null || $s->slotstart === '' || $s->slotstart === $starttime) {
                return true;
            }
        }
        return false;
    }

    /**
     * Active classes the user sits in as a student: in the group, not former,
     * dismissed or suspended there, and not teaching in the course.
     *
     * @param int $userid
     * @param int[] $teaching Class ids the user teaches, which are never theirs as a student
     * @return int[]
     */
    private static function student_class_ids(int $userid, array $teaching): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT cl.id, cl.courseid
               FROM {local_meetinghouse_hub_classes} cl
               JOIN {groups_members} gm ON gm.groupid = cl.groupid AND gm.userid = :uid
              WHERE cl.status = 'active'",
            ['uid' => $userid]
        );
        $out = [];
        foreach ($rows as $r) {
            if (
                in_array((int) $r->id, $teaching, true)
                    || dashboards::holds_teacher_role($userid, (int) $r->courseid)
                    || \local_meetinghouse_transcript\student_status::inactive_in_course((int) $r->courseid, [$userid])
            ) {
                continue;
            }
            $out[] = (int) $r->id;
        }
        return $out;
    }

    /**
     * Whether a Y-m-d day falls inside a start and an optional end, read as days in the site's zone.
     *
     * @param string $daykey Y-m-d
     * @param int $start
     * @param int $end
     * @param \DateTimeZone $tz
     * @return bool
     */
    private static function within(string $daykey, int $start, int $end, \DateTimeZone $tz): bool {
        if ($start > 0 && $daykey < self::day_key($start, $tz)) {
            return false;
        }
        if ($end > 0 && $daykey > self::day_key($end, $tz)) {
            return false;
        }
        return true;
    }

    /**
     * A timestamp as a Y-m-d day in the given zone.
     *
     * @param int $timestamp
     * @param \DateTimeZone $tz
     * @return string
     */
    private static function day_key(int $timestamp, \DateTimeZone $tz): string {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($tz)->format('Y-m-d');
    }

    /**
     * A register time such as 08:00 on the given day, or null when it does not parse.
     *
     * @param \DateTimeImmutable $day
     * @param string $hhmm
     * @return int|null
     */
    private static function at(\DateTimeImmutable $day, string $hhmm): ?int {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            return null;
        }
        return $day->setTime((int) $m[1], (int) $m[2])->getTimestamp();
    }
}
