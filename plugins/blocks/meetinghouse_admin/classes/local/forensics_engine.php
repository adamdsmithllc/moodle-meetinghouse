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

namespace block_meetinghouse_admin\local;

/**
 * Builds the exam login forensics report: logins, devices and addresses for chosen accounts.
 *
 * @package    block_meetinghouse_admin
 * @copyright  2026 Adam D. Smith, LLC (New England Language Training)
 * @license    https://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class forensics_engine {
    /**
     * Log event name of a login.
     */
    const LOGIN_EVENT = '\\core\\event\\user_loggedin';

    /**
     * The zone every forensics time is read and shown in: the site's own,
     * so two reviewers in different places read the same clock.
     */
    public static function zone(): string {
        return \core_date::get_server_timezone();
    }

    /**
     * Format a timestamp in the forensics zone.
     *
     * @param int $ts Unix timestamp
     * @return string
     */
    public static function fmt_ts(int $ts): string {
        return userdate($ts, '%Y-%m-%d %H:%M:%S', self::zone());
    }

    /**
     * Resolve an account entered as numeric id, username, or email. For a
     * viewer held to a school, an account outside it is not found, so every
     * page that builds a report from this lookup reads only the school's people.
     *
     * @param string $raw What was typed
     * @return int|null User id, or null when not found
     */
    public static function resolve_account(string $raw): ?int {
        global $DB;
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (ctype_digit($raw)) {
            $id = $DB->record_exists('user', ['id' => (int) $raw]) ? (int) $raw : null;
        } else {
            $u = $DB->get_record('user', ['username' => $raw], 'id');
            if (!$u) {
                $u = $DB->get_record('user', ['email' => $raw], 'id');
            }
            $id = $u ? (int) $u->id : null;
        }
        return ($id !== null && school::can_see_person($id)) ? $id : null;
    }

    /**
     * The IP address a user logged in from most often in a time window.
     *
     * @param int $uid User id
     * @param int $from Window start
     * @param int $to Window end, exclusive
     * @return string|null Null when there were no logins
     */
    private static function home_ip(int $uid, int $from, int $to): ?string {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT ip, COUNT(*) AS c
               FROM {logstore_standard_log}
              WHERE userid = :uid
                AND eventname = :ev
                AND timecreated >= :from
                AND timecreated < :to
                AND ip IS NOT NULL AND ip <> ''
           GROUP BY ip
           ORDER BY c DESC, ip ASC",
            ['uid' => $uid, 'ev' => self::LOGIN_EVENT, 'from' => $from, 'to' => $to]
        );
        return $rows ? array_key_first($rows) : null;
    }

    /**
     * Build the forensics report for a set of accounts over an exam window.
     *
     * @param array $userids User ids to compare
     * @param int $from Window start
     * @param int $to Window end
     * @param int $lookbackdays Days before the window used to find each home IP
     * @param int $courseid Course to limit attempts to, 0 for all
     * @return \stdClass Report data
     */
    public static function build(
        array $userids,
        int $from,
        int $to,
        int $lookbackdays = 30,
        int $courseid = 0
    ): \stdClass {
        global $DB;

        $userids = array_values(array_map('intval', $userids));
        $lookbackfrom = $from - ($lookbackdays * DAYSECS);

        $users = $DB->get_records_list(
            'user',
            'id',
            $userids,
            '',
            'id, firstname, lastname, username'
        );

        $labels = [];
        foreach ($userids as $i => $uid) {
            $labels[$uid] = chr(65 + $i);
        }

        $homeips = [];
        foreach ($userids as $uid) {
            $homeips[$uid] = self::home_ip($uid, $lookbackfrom, $from);
        }

        [$insql1, $inparams1] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u1');
        $loginrows = $DB->get_records_sql(
            "SELECT id, userid, ip, timecreated, eventname
               FROM {logstore_standard_log}
              WHERE userid {$insql1}
                AND eventname = :ev
                AND timecreated >= :from
                AND timecreated <= :to
           ORDER BY timecreated ASC",
            array_merge($inparams1, ['ev' => self::LOGIN_EVENT, 'from' => $from, 'to' => $to])
        );

        [$insql2, $inparams2] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u2');
        $attemptparams = array_merge($inparams2, ['from' => $from, 'to' => $to,
            'c1' => 'mod_quiz', 'c2' => 'mod_mhcat', 'c3' => 'mod_mhcat',
            't' => 'attempt']);
        $coursefilter = '';
        if ($courseid) {
            $coursefilter = ' AND courseid = :courseid';
            $attemptparams['courseid'] = $courseid;
        }
        $attemptrows = $DB->get_records_sql(
            "SELECT id, userid, ip, timecreated, eventname, component, courseid, target
               FROM {logstore_standard_log}
              WHERE userid {$insql2}
                AND timecreated >= :from
                AND timecreated <= :to
                AND (component IN (:c1, :c2, :c3) OR target = :t)
                {$coursefilter}
           ORDER BY timecreated ASC",
            $attemptparams
        );

        $ipsbyuser = [];
        foreach ($userids as $uid) {
            $ipsbyuser[$uid] = [];
        }
        foreach (array_merge(array_values($loginrows), array_values($attemptrows)) as $r) {
            if ($r->ip !== null && $r->ip !== '') {
                $ipsbyuser[(int) $r->userid][$r->ip] = true;
            }
        }

        $timeline = array_merge(array_values($loginrows), array_values($attemptrows));
        usort($timeline, fn($a, $b) => $a->timecreated <=> $b->timecreated);

        $flags = [];
        if (count($userids) === 2) {
            [$a, $b] = $userids;
            foreach ([[$a, $b], [$b, $a]] as [$self, $other]) {
                $otherhome = $homeips[$other] ?? null;
                if ($otherhome === null) {
                    continue;
                }
                foreach ($loginrows as $r) {
                    if ((int) $r->userid === $self && $r->ip === $otherhome) {
                        $flags[] = (object) ['level' => 'high', 'text' => get_string(
                            'forensics_flag_ipswap',
                            'block_meetinghouse_admin',
                            (object) [
                                'account' => $labels[$self], 'other' => $labels[$other], 'ip' => $otherhome,
                            'time' => self::fmt_ts((int) $r->timecreated)]
                        )];
                    }
                }
            }

            $shared = array_intersect_key($ipsbyuser[$a], $ipsbyuser[$b]);
            foreach (array_keys($shared) as $ip) {
                $flags[] = (object) ['level' => 'high', 'text' => get_string(
                    'forensics_flag_sharedip',
                    'block_meetinghouse_admin',
                    (object) ['ip' => $ip, 'first' => $labels[$a], 'second' => $labels[$b]]
                )];
            }

            $awin = array_filter($loginrows, fn($r) => (int) $r->userid === $a);
            $bwin = array_filter($loginrows, fn($r) => (int) $r->userid === $b);
            foreach ($awin as $ra) {
                foreach ($bwin as $rb) {
                    if (abs((int) $ra->timecreated - (int) $rb->timecreated) <= (15 * MINSECS)) {
                        $flags[] = (object) ['level' => 'high', 'text' => get_string(
                            'forensics_flag_closelogins',
                            'block_meetinghouse_admin',
                            (object) [
                                'first' => $labels[$a], 'firstip' => $ra->ip ?: '-',
                                'firsttime' => self::fmt_ts((int) $ra->timecreated),
                                'second' => $labels[$b], 'secondip' => $rb->ip ?: '-',
                            'secondtime' => self::fmt_ts((int) $rb->timecreated)]
                        )];
                    }
                }
            }
        }

        foreach ($userids as $uid) {
            $hip = $homeips[$uid] ?? null;
            foreach ($loginrows as $r) {
                if (
                    (int) $r->userid === $uid && $hip !== null
                        && $r->ip !== '' && $r->ip !== $hip
                ) {
                    $flags[] = (object) ['level' => 'info', 'text' => get_string(
                        'forensics_flag_offhome',
                        'block_meetinghouse_admin',
                        (object) [
                            'account' => $labels[$uid], 'ip' => $r->ip, 'home' => $hip,
                        'time' => self::fmt_ts((int) $r->timecreated)]
                    )];
                }
            }
        }

        return (object) [
            'userids' => $userids,
            'users' => $users,
            'labels' => $labels,
            'homeips' => $homeips,
            'loginrows' => $loginrows,
            'attemptrows' => $attemptrows,
            'timeline' => $timeline,
            'flags' => $flags,
            'from' => $from,
            'to' => $to,
            'lookbackdays' => $lookbackdays,
            'courseid' => $courseid,
        ];
    }

    /**
     * Plain text version of a report from build().
     *
     * @param \stdClass $rep Report data
     * @return string
     */
    public static function to_text(\stdClass $rep): string {
        $c = 'block_meetinghouse_admin';
        $upper = fn(string $key): string => \core_text::strtoupper(get_string($key, 'block_meetinghouse_admin'));
        $section = fn(string $title): string => "\n-- " . $title . " --\n";

        $out = '== ' . $upper('link_exam_forensics') . " ==\n";
        $out .= get_string('forensics_txt_generated', $c, self::fmt_ts(time())) . "\n";
        $out .= get_string('forensics_txt_window', $c, (object) [
            'from' => self::fmt_ts($rep->from), 'to' => self::fmt_ts($rep->to), 'zone' => self::zone()]) . "\n";
        if ($rep->courseid) {
            $out .= get_string('forensics_txt_course', $c, $rep->courseid) . "\n";
        }

        $out .= $section(get_string('forensics_accounts', $c));
        foreach ($rep->userids as $uid) {
            $u = $rep->users[$uid] ?? null;
            $out .= get_string('forensics_txt_account', $c, (object) [
                'label' => $rep->labels[$uid], 'id' => $uid,
                'name' => $u ? trim($u->firstname . ' ' . $u->lastname) : get_string('forensics_unknown', $c),
                'username' => $u ? $u->username : '?']) . "\n";
        }

        $out .= $section(get_string('forensics_txt_homeip', $c, $rep->lookbackdays));
        foreach ($rep->userids as $uid) {
            $out .= sprintf(
                "[%s] %s\n",
                $rep->labels[$uid],
                $rep->homeips[$uid] ?? get_string('forensics_none_onrecord', $c)
            );
        }

        $time = $upper('forensics_col_time');
        $account = $upper('forensics_col_account');
        $ipcol = $upper('forensics_col_ip');
        $event = $upper('forensics_col_event');

        $out .= $section(get_string('forensics_timeline', $c));
        $out .= sprintf("%-19s  %-8s  %-15s  %s\n", $time, $account, $ipcol, $event);
        foreach ($rep->timeline as $r) {
            $out .= sprintf(
                "%-19s  %-8s  %-15s  %s\n",
                self::fmt_ts((int) $r->timecreated),
                $rep->labels[(int) $r->userid],
                ($r->ip !== null && $r->ip !== '') ? $r->ip : '-',
                $r->eventname
            );
        }

        $out .= $section($upper('forensics_flags'));
        if (!$rep->flags) {
            $out .= get_string('forensics_none', $c) . "\n";
        } else {
            foreach ($rep->flags as $f) {
                $out .= ($f->level === 'high' ? '[!] ' : '[.] ') . $f->text . "\n";
            }
        }

        $out .= $section(get_string('forensics_attemptevents', $c));
        if (!$rep->attemptrows) {
            $out .= get_string('forensics_none', $c) . "\n";
        } else {
            $out .= sprintf("%-8s  %-19s  %-15s  %s\n", $account, $time, $ipcol, $event);
            foreach ($rep->attemptrows as $r) {
                $out .= sprintf(
                    "%-8s  %-19s  %-15s  %s\n",
                    $rep->labels[(int) $r->userid],
                    self::fmt_ts((int) $r->timecreated),
                    ($r->ip !== null && $r->ip !== '') ? $r->ip : '-',
                    $r->eventname
                );
            }
        }

        $out .= "\n" . wordwrap(get_string('forensics_txt_note', $c), 76) . "\n";
        return $out;
    }
}
